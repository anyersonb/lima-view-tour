<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\PaymentLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Seguimiento de la compra (27-nov-2026): enlace por token sin login.
 *
 * - UN token por COMPRA (lo comparten todas las reservas del mismo pago). No es
 *   único por fila a propósito: el índice es normal, no unique.
 * - El token se genera al crear la compra (BookingCreationService) o, para
 *   reservas anteriores a esta función, de forma perezosa (ensureToken):
 *   las reservas con el mismo payment_reference Y el mismo correo son una
 *   compra; sin referencia de pago, cada reserva va sola.
 * - La autorización es la POSESIÓN del token (48 caracteres aleatorios).
 *   Ningún endpoint acepta id numérico ni referencia como credencial.
 */
final class BookingTracking
{
    public const TOKEN_LENGTH = 48;

    /** @var array<int, string> pasos de la línea de tiempo, en orden */
    public const STEPS = ['paid', 'operator', 'logistics', 'done'];

    public static function hasColumns(): bool
    {
        static $has = null;

        // Solo `true` es estable (migración en caliente / tests).
        if ($has !== true) {
            $has = Schema::hasColumn('bookings', 'tracking_token')
                && Schema::hasColumn('bookings', 'operator_confirmed_at')
                && Schema::hasColumn('bookings', 'logistics_confirmed_at');
        }

        return $has;
    }

    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    /** Forma válida de token (alfanumérico 40–64). Filtra basura antes de tocar la BD. */
    public static function isValidToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[A-Za-z0-9]{40,64}$/', $token) === 1;
    }

    /** Horas mínimas antes de la salida para que el turista edite su recojo. */
    public static function pickupEditMinHours(): int
    {
        return max(0, (int) config('booking.pickup_edit_min_hours', 12));
    }

    /**
     * Reservas de la compra identificada por el token, o null si no existe.
     * La comparación final es en tiempo constante (hash_equals) sobre cada fila.
     *
     * @return Collection<int, Booking>|null
     */
    public static function findPurchase(mixed $token): ?Collection
    {
        if (! self::hasColumns() || ! self::isValidToken($token)) {
            return null;
        }

        $bookings = Booking::query()
            ->with('tour')
            ->where('tracking_token', $token)
            ->orderBy('id')
            ->get()
            ->filter(fn (Booking $b) => is_string($b->tracking_token) && hash_equals($b->tracking_token, $token))
            ->values();

        return $bookings->isEmpty() ? null : $bookings;
    }

    /**
     * Token de la compra de esta reserva; lo crea si falta (reservas antiguas
     * o creadas a mano en el admin). Devuelve null si la migración no corrió.
     */
    public static function ensureToken(Booking $booking): ?string
    {
        if (! self::hasColumns()) {
            return null;
        }

        $current = $booking->getAttributes()['tracking_token'] ?? null;

        if (is_string($current) && $current !== '') {
            return $current;
        }

        $siblings = collect([$booking]);
        $ref = trim((string) $booking->payment_reference);

        if ($ref !== '' && $booking->customer_email) {
            $siblings = Booking::query()
                ->where('payment_reference', $ref)
                ->whereRaw('LOWER(customer_email) = ?', [mb_strtolower((string) $booking->customer_email)])
                ->get();
        }

        $token = $siblings->pluck('tracking_token')->filter()->first() ?: self::newToken();

        Booking::query()
            ->whereIn('id', $siblings->pluck('id')->push($booking->id)->unique()->all())
            ->whereNull('tracking_token')
            ->update(['tracking_token' => $token]);

        $booking->setAttribute('tracking_token', $token);
        $booking->syncOriginalAttribute('tracking_token');

        return $token;
    }

    /** Rota el token de TODA la compra (el enlace anterior deja de funcionar). */
    public static function regenerate(Booking $booking): ?string
    {
        if (! self::hasColumns()) {
            return null;
        }

        $old = self::ensureToken($booking);
        $new = self::newToken();

        Booking::query()->where('tracking_token', $old)->update(['tracking_token' => $new]);

        $booking->setAttribute('tracking_token', $new);
        $booking->syncOriginalAttribute('tracking_token');

        return $new;
    }

    public static function urlLocale(?string $locale): string
    {
        return in_array($locale, ['es', 'en', 'pt'], true) ? $locale : 'es';
    }

    /** URL pública del seguimiento (absoluta, con APP_URL) o null si no hay token posible. */
    public static function url(Booking $booking, ?string $locale = null): ?string
    {
        $token = self::ensureToken($booking);

        if ($token === null) {
            return null;
        }

        return route('tracking.show', [
            'locale' => self::urlLocale($locale ?? $booking->locale),
            'token' => $token,
        ]);
    }

    // ── Acciones del operador (admin) ───────────────────────────────────────

    /** "Confirmar reserva": el operador revisó y confirma. Idempotente (conserva la 1ª fecha). */
    public static function confirmOperator(Booking $booking): void
    {
        if (! self::hasColumns()) {
            throw new \RuntimeException('Falta correr la migración de seguimiento.');
        }

        if ($booking->operator_confirmed_at === null) {
            $booking->operator_confirmed_at = now();
            $booking->save();
        }
    }

    /**
     * "Recojo y horario confirmados". También da por confirmada la reserva si
     * faltaba. Con $notify envía el correo de logística al turista (lanza si falla).
     */
    public static function confirmLogistics(Booking $booking, ?string $publicNote = null, bool $notify = true): void
    {
        if (! self::hasColumns()) {
            throw new \RuntimeException('Falta correr la migración de seguimiento.');
        }

        $booking->operator_confirmed_at ??= now();
        $booking->logistics_confirmed_at = now();

        if ($publicNote !== null && Schema::hasColumn('bookings', 'public_note')) {
            $note = trim(strip_tags($publicNote));
            $booking->public_note = $note !== '' ? mb_substr($note, 0, 1000) : null;
        }

        $booking->save();

        if ($notify) {
            if (! $booking->customer_email) {
                throw new \RuntimeException('La reserva no tiene un correo de cliente.');
            }

            $booking->loadMissing('tour');

            \Illuminate\Support\Facades\Mail::to($booking->customer_email)
                ->locale(self::urlLocale($booking->locale))
                ->send(new \App\Mail\BookingLogisticsConfirmed($booking));
        }
    }

    // ── Recojo ──────────────────────────────────────────────────────────────

    /** Textos que representan "recojo pendiente" (checkout "Aún no tengo hotel"), en los 3 idiomas. */
    public static function pendingPickupLabels(): array
    {
        return collect(['es', 'en', 'pt'])
            ->map(fn (string $l) => (string) __('checkout_ui.cf_pickup_pending', [], $l))
            ->filter()
            ->all();
    }

    public static function tourHasPickup(Booking $booking): bool
    {
        return $booking->tour?->pickup_included ?? true;
    }

    /** Recojo sin definir: sin hotel o con el texto "Recojo pendiente de coordinar". */
    public static function pickupPending(Booking $booking): bool
    {
        if (! self::tourHasPickup($booking)) {
            return false;
        }

        $point = trim((string) $booking->pickup_point);

        return $point === '' || in_array($point, self::pendingPickupLabels(), true);
    }

    /** ¿El turista puede completar/cambiar su recojo desde la página? */
    public static function canEditPickup(Booking $booking, ?Carbon $now = null): bool
    {
        if (! self::hasColumns() || ! Schema::hasColumn('bookings', 'pickup_point')) {
            return false;
        }

        if (in_array($booking->status, ['cancelled', 'completed'], true) || ! self::tourHasPickup($booking)) {
            return false;
        }

        if (! in_array($booking->payment_status, ['paid', 'partial'], true)) {
            return false;
        }

        $departure = $booking->departureAt();

        if ($departure === null) {
            return false;
        }

        $now ??= Carbon::now(BookingCalendar::timezone());

        if ($departure->lte($now->copy()->addHours(self::pickupEditMinHours()))) {
            return false;
        }

        // Pendiente de definir, o ya enviado por el turista pero sin confirmar por logística.
        return self::pickupPending($booking) || $booking->logistics_confirmed_at === null;
    }

    // ── Línea de tiempo ─────────────────────────────────────────────────────

    /**
     * @return array{cancelled: bool, completed: bool, steps: array<int, array{key: string, state: string, at: ?Carbon}>, now: string}
     *   state: done | current | waiting. now = sufijo de la clave tracking.now_*
     */
    public static function timeline(Booking $booking, ?Carbon $now = null): array
    {
        $now ??= Carbon::now(BookingCalendar::timezone());
        $paid = in_array($booking->payment_status, ['paid', 'partial'], true);

        if ($booking->status === 'cancelled') {
            return [
                'cancelled' => true,
                'completed' => false,
                'steps' => [
                    ['key' => $paid ? 'paid' : 'paid_pending', 'state' => $paid ? 'done' : 'waiting', 'at' => $paid ? $booking->firstPaymentAt() : null],
                    ['key' => 'cancelled', 'state' => 'done', 'at' => null],
                ],
                'now' => 'cancelled',
            ];
        }

        $departure = $booking->departureAt();
        $completed = $booking->status === 'completed'
            || ($paid && $departure !== null && $departure->lt($now));

        $done = [
            'paid' => $paid,
            'operator' => $completed || $booking->operator_confirmed_at !== null,
            'logistics' => $completed || $booking->logistics_confirmed_at !== null,
            'done' => $completed,
        ];

        $steps = [];
        $currentSet = false;
        $nowKey = 'payment_pending';

        foreach (self::STEPS as $key) {
            $state = 'waiting';

            if ($done[$key]) {
                $state = 'done';
            } elseif (! $currentSet) {
                $state = 'current';
                $currentSet = true;
                $nowKey = match ($key) {
                    'paid' => 'payment_pending',
                    'operator' => 'operator',
                    'logistics' => self::pickupPending($booking) ? 'logistics_pickup' : 'logistics',
                    default => 'ready',
                };
            }

            $at = match ($key) {
                'paid' => $paid ? $booking->firstPaymentAt() : null,
                'operator' => $booking->operator_confirmed_at,
                'logistics' => $booking->logistics_confirmed_at,
                default => null,
            };

            $steps[] = [
                'key' => $key === 'paid' && ! $paid ? 'paid_pending' : $key,
                'state' => $state,
                'at' => $done[$key] ? $at : null,
            ];
        }

        if ($completed) {
            $nowKey = 'completed';
        }

        return ['cancelled' => false, 'completed' => $completed, 'steps' => $steps, 'now' => $nowKey];
    }

    // ── Enmascarado de datos personales ─────────────────────────────────────

    /** "Ana María Pérez" => "Ana P***" */
    public static function maskName(?string $name): string
    {
        $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return match (count($parts)) {
            0 => '',
            1 => mb_substr($parts[0], 0, 1).'***',
            default => $parts[0].' '.mb_substr(end($parts), 0, 1).'***',
        };
    }

    public static function maskEmail(?string $email): string
    {
        $email = trim((string) $email);

        if (! str_contains($email, '@')) {
            return '';
        }

        [$local, $domain] = explode('@', $email, 2);
        $dot = strrpos($domain, '.');
        $host = $dot === false ? $domain : substr($domain, 0, $dot);
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1).'***@'.mb_substr($host, 0, 1).'***'.$tld;
    }

    public static function maskPhone(?string $phone): string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        if ($digits === '') {
            return '';
        }

        return '••• ••• '.substr($digits, -3);
    }

    // ── Saldo ───────────────────────────────────────────────────────────────

    /** Link de pago del saldo, solo si la reserva debe saldo y el link está vigente. */
    public static function balanceLink(Booking $booking): ?PaymentLink
    {
        if (! $booking->hasPendingBalance() || ! Schema::hasColumn('payment_links', 'purpose')) {
            return null;
        }

        $link = PaymentLink::query()
            ->where('booking_id', $booking->id)
            ->where('purpose', 'balance')
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        return $link && $link->isUsable() ? $link : null;
    }

    /**
     * Link de pago que se le ofrece al turista, o null:
     * - reserva pendiente de pago: su link ligado (se crea o reutiliza solo, ver BalancePaymentService::ensureLink());
     * - con adelanto cobrado (partial): el link del saldo vigente, si existe (como siempre).
     */
    public static function payLink(Booking $booking): ?PaymentLink
    {
        if (! Schema::hasColumn('payment_links', 'purpose')) {
            return null;
        }

        if ($booking->payment_status === 'pending') {
            return app(\App\Services\BalancePaymentService::class)->ensureLink($booking);
        }

        return self::balanceLink($booking);
    }

    /**
     * Link de pago por reserva para los correos: [id de la reserva => PaymentLink]. SOLO LEE (una
     * consulta para todas las reservas, no crea nada: los correos no pueden costar una consulta por
     * reserva ni fallar por esto). Los links se crean antes de enviar, en quien envía el correo
     * (checkout, panel, recordatorios): ver BalancePaymentService::ensureLinks().
     * Solo cuenta un link vigente y con el importe de hoy.
     *
     * @param  iterable<int, Booking>  $bookings
     * @return array<int, PaymentLink>
     */
    public static function payLinksFor(iterable $bookings): array
    {
        $byId = [];
        foreach ($bookings as $booking) {
            if ($booking instanceof Booking && in_array($booking->payment_status, ['pending', 'partial'], true)) {
                $byId[$booking->id] = $booking;
            }
        }

        if ($byId === [] || ! Schema::hasColumn('payment_links', 'purpose')) {
            return [];
        }

        try {
            $links = PaymentLink::query()
                ->whereIn('booking_id', array_keys($byId))
                ->where('purpose', PaymentLink::PURPOSE_BALANCE)
                ->where('status', 'pending')
                ->orderBy('id')
                ->get();
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($links as $link) {
            $booking = $byId[$link->booking_id] ?? null;

            if ($booking && $link->isUsable() && $booking->hasPayableAmount()
                && $booking->payableCents() === PaymentPlan::toCents($link->amount)) {
                $out[$booking->id] = $link; // el más reciente gana (orden por id ascendente)
            }
        }

        return $out;
    }
    // ── Calendario (.ics) ───────────────────────────────────────────────────

    /** ¿El horario es conocido (elegido o propio del tour)? Si no: evento de día completo. */
    public static function timeKnown(Booking $booking): bool
    {
        return ! empty($booking->departure_slot) || BookingCalendar::hasOwnDepartureTime($booking->tour);
    }

    public static function ics(Booking $booking): string
    {
        $esc = fn (string $s): string => str_replace(
            ["\\", ';', ',', "\r\n", "\n", "\r"],
            ["\\\\", '\;', '\,', '\n', '\n', ''],
            $s
        );

        $summary = 'Lima View Tours: '.($booking->tour_title_snapshot ?: 'Tour');
        $descr = ($booking->reference).' · '.($booking->adults + $booking->children).' pax';
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Lima View Tours//Seguimiento//ES',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.sha1('lvt-'.$booking->reference).'@limaviewtours.com',
            'DTSTAMP:'.Carbon::now('UTC')->format('Ymd\THis\Z'),
        ];

        if (self::timeKnown($booking)) {
            $start = $booking->departureAt();
            $lines[] = 'DTSTART:'.$start->copy()->utc()->format('Ymd\THis\Z');
            $lines[] = 'DTEND:'.$start->copy()->addHours(8)->utc()->format('Ymd\THis\Z');
        } else {
            $day = $booking->travel_date->copy();
            $lines[] = 'DTSTART;VALUE=DATE:'.$day->format('Ymd');
            $lines[] = 'DTEND;VALUE=DATE:'.$day->copy()->addDay()->format('Ymd');
        }

        $lines[] = 'SUMMARY:'.$esc($summary);
        $lines[] = 'DESCRIPTION:'.$esc($descr);

        if (self::tourHasPickup($booking) && ! self::pickupPending($booking) && $booking->pickup_point) {
            $lines[] = 'LOCATION:'.$esc((string) $booking->pickup_point);
        }

        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines)."\r\n";
    }
}
