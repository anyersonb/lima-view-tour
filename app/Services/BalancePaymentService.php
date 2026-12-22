<?php

namespace App\Services;

use App\Exceptions\BalanceLinkException;
use App\Mail\BookingBalanceLink;
use App\Mail\BookingBalancePaid;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Support\PaymentPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Cobro del SALDO de una reserva con adelanto (payment_status = partial) y, desde
 * el 21-dic, del PAGO de una reserva pendiente (payment_status = pending: "pagar
 * después" o creada a mano en el panel). Ver Booking::hasPayableAmount().
 *
 * El admin (o el recordatorio automático) genera un PaymentLink con
 * purpose = 'balance' ligado a la reserva por booking_id. Pagar ese link NUNCA
 * crea una reserva nueva: marca la existente como pagada (settle()).
 *
 * El link vence 48 h antes de la salida del tour (PaymentPlan::
 * BALANCE_LINK_EXPIRES_HOURS_BEFORE): pasado ese punto el saldo se cobra a mano.
 */
class BalancePaymentService
{
    /** Límite de cobro del saldo: salida del tour - 48 h (null si la reserva no tiene fecha). */
    public function deadline(Booking $booking): ?Carbon
    {
        return $booking->balanceDeadline();
    }

    /** Link de saldo VIGENTE de la reserva (pendiente, sin vencer y con el monto actual), si existe. */
    public function activeLink(Booking $booking): ?PaymentLink
    {
        return PaymentLink::query()
            ->where('booking_id', $booking->id)
            ->where('purpose', 'balance')
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->get()
            ->first(fn (PaymentLink $l) => PaymentPlan::toCents($l->amount) === $booking->payableCents()
                // Reserva pendiente: si cambió la fecha del viaje el vencimiento del link quedó viejo; no se reutiliza.
                && ($booking->payment_status !== 'pending' || $this->sameInstant($l->expires_at, $booking->paymentLinkDeadline())));
    }

    private function sameInstant(?Carbon $a, ?Carbon $b): bool
    {
        return $a === null || $b === null ? $a === $b : $a->getTimestamp() === $b->getTimestamp();
    }

    /**
     * Genera el link de pago del saldo (o reutiliza el vigente) y, si
     * $send, lo envía por correo al cliente.
     *
     * @throws BalanceLinkException si no hay saldo, es menor al mínimo o el
     *                              plazo (tour - 48 h) ya pasó
     */
    public function createLink(Booking $booking, ?int $createdBy = null, bool $send = true): PaymentLink
    {
        $link = DB::transaction(function () use ($booking, $createdBy): PaymentLink {
            // Lock de la reserva: dos clics / admin + cron no crean dos links.
            $fresh = Booking::query()->whereKey($booking->id)->lockForUpdate()->first();

            if (! $fresh) {
                throw new BalanceLinkException('La reserva ya no existe.');
            }

            // Mismo tour ya cargado por el llamador: evita una consulta extra por reserva.
            if ($booking->relationLoaded('tour') && $booking->tour_id === $fresh->tour_id) {
                $fresh->setRelation('tour', $booking->tour);
            }

            $pending = $fresh->payment_status === 'pending';

            if ($pending && trim((string) $fresh->payment_reference) !== '') {
                throw new BalanceLinkException('Esta reserva ya tiene una referencia de cobro: puede haber un pago en curso. Revísalo en Culqi/PayPal antes de generar un link.');
            }

            if (! $fresh->hasPayableAmount()) {
                throw new BalanceLinkException('Esta reserva no tiene un pago pendiente por cobrar.');
            }

            if (PaymentLink::verifyingForBooking($fresh->id)) {
                throw new BalanceLinkException('El cliente intentó pagar y no sabemos si se cobró. Antes de enviarle otro link, resuélvelo en Links de pago > "Verificando cobro".');
            }

            $amount = PaymentPlan::fromCents($fresh->payableCents());

            if ($amount < PaymentLink::MIN_AMOUNT) {
                throw new BalanceLinkException('El importe es menor a US$'.number_format(PaymentLink::MIN_AMOUNT, 2).': cóbralo directamente y márcalo como pagado.');
            }

            $deadline = $fresh->paymentLinkDeadline();

            if ($deadline !== null && $deadline->lte(now())) {
                throw new BalanceLinkException(
                    $deadline->ne($fresh->departureAt())
                        ? 'El tour sale en menos de '.PaymentPlan::BALANCE_LINK_EXPIRES_HOURS_BEFORE.' horas: el link de pago ya no puede generarse. Cobra directamente y márcalo como pagado.'
                        : 'El tour ya salió: el link de pago ya no puede generarse.'
                );
            }

            $existing = $this->activeLink($fresh);

            if ($existing) {
                return $existing;
            }

            // Cualquier link de saldo anterior que siga abierto (monto viejo) se anula.
            PaymentLink::query()
                ->where('booking_id', $fresh->id)
                ->where('purpose', 'balance')
                ->where('status', 'pending')
                ->get()
                ->each(fn (PaymentLink $l) => $l->forceFill(['status' => 'cancelled'])->save());

            return PaymentLink::create([
                'purpose' => 'balance',
                'booking_id' => $fresh->id,
                'tour_id' => $fresh->tour_id,
                'amount' => $amount,
                'adults' => max(1, (int) $fresh->adults),
                'children' => (int) $fresh->children,
                'travel_date' => $fresh->travel_date?->toDateString(),
                'customer_name' => $fresh->customer_name,
                'customer_email' => $fresh->customer_email,
                'customer_phone' => $fresh->customer_phone,
                'note' => ($pending ? ($fresh->isDepositRequested() ? 'Adelanto de la reserva ' : 'Pago de la reserva ') : 'Saldo de la reserva ').$fresh->reference,
                'locale' => in_array($fresh->locale, ['es', 'en', 'pt'], true) ? $fresh->locale : 'es',
                // Saldo/later/deposit: 48 h antes del tour (= balance_due_at). Reserva del operador: hora de salida.
                'expires_at' => $deadline?->copy()->utc(),
                'status' => 'pending',
                'created_by' => $createdBy,
            ]);
        });

        if ($send) {
            $this->sendLink($booking->fresh(), $link);
        }

        return $link;
    }

    /**
     * Envía por correo el link de saldo. Lanza si el correo falla (el panel
     * muestra el error real); el comando de recordatorios lo captura.
     *
     * @throws BalanceLinkException si la reserva no tiene correo
     */
    public function sendLink(Booking $booking, PaymentLink $link, bool $isReminder = false): void
    {
        if (! $booking->customer_email) {
            throw new BalanceLinkException('La reserva no tiene un correo de cliente.');
        }

        $booking->loadMissing('tour');

        Mail::to($booking->customer_email)
            ->locale($this->safeLocale($booking->locale))
            ->send(new BookingBalanceLink($booking, $link, $isReminder));

        Log::info('booking.balance_link.sent', [
            'booking' => $booking->reference,
            'payment_link_id' => $link->id,
            'reminder' => $isReminder,
            'by' => auth()->id(),
        ]);
    }

    /**
     * Registra el pago del saldo. Idempotente y a prueba de carreras: toma
     * lock de la reserva; si el saldo ya estaba pagado devuelve false sin
     * tocar nada.
     *
     * Si lo pagado cubre el saldo: payment_status = paid, balance_due = 0.
     * Si es menor (cobro parcial manual): sigue 'partial' con el saldo reducido.
     *
     * @param  string  $method  paypal | culqi | cash | transfer | ...
     * @return bool true = se registró AHORA; false = ya estaba registrado
     *
     * @throws BalanceLinkException si la reserva no está en un estado que admita el pago del saldo
     */
    public function settle(Booking $booking, string $method, string $reference, float $amount, ?PaymentLink $link = null): bool
    {
        return DB::transaction(function () use ($booking, $method, $reference, $amount, $link): bool {
            $fresh = Booking::query()->whereKey($booking->id)->lockForUpdate()->first();

            if (! $fresh) {
                throw new BalanceLinkException('La reserva ya no existe.');
            }

            // Ya registrado (mismo cobro, doble clic, webhook tras el flujo síncrono). Una reserva 'partial' con
            // balance_paid_at es una reserva que ya pagó su saldo y luego subió de precio (ver
            // Booking::isPriceIncreaseDue()): su nueva diferencia SÍ se puede cobrar.
            if (($fresh->balance_paid_at !== null && $fresh->payment_status !== 'partial')
                || ($fresh->payment_status === 'paid' && (float) $fresh->balance_due <= 0)
                // El mismo cobro repetido nunca se aplica dos veces (p. ej. el aviso del primer saldo cuando ya hay una diferencia nueva).
                || ($reference !== '' && $this->hasRecorded($fresh, $reference))) {
                Log::info('booking.balance.settle_idempotent', ['booking' => $fresh->reference, 'reference' => $reference]);
                $this->closeBalanceLinks($fresh, $link);

                // Mismo cobro repetido: nada que hacer. Un cobro DISTINTO de una pasarela sobre algo ya
                // pagado es dinero de más: hay que devolverlo (el aviso sale fuera de la transacción).
                if (in_array($method, ['paypal', 'culqi'], true) && ! $this->hasRecorded($fresh, $reference)) {
                    DB::afterCommit(fn () => app(PaymentAlertService::class)->duplicateCharge($fresh, $reference, $amount, $link));
                }

                return false;
            }

            // Reserva pendiente ("pagar después" / creada en el panel): el cobro es el PAGO completo,
            // no un saldo. Sin referencia de cobro previa (si la hay puede haber un pago en curso).
            $wasPending = $fresh->payment_status === 'pending';

            if ($wasPending ? ! $fresh->isPendingPayable() : $fresh->payment_status !== 'partial') {
                throw new BalanceLinkException('La reserva '.$fresh->reference.' no tiene un saldo pendiente (estado: '.$fresh->payment_status.').');
            }

            $paidCents = PaymentPlan::toCents($amount);
            // Pendiente con adelanto pedido por el operador: lo cobrado se descuenta de TODO lo que debe, y el
            // resto queda como saldo (partial). Sin adelanto pedido es lo mismo que payableCents().
            $balanceCents = $wasPending ? $fresh->pendingFullCents() : $fresh->payableCents();
            $remaining = max(0, $balanceCents - $paidCents);
            $settled = $remaining === 0;

            $attrs = [
                'amount_paid' => PaymentPlan::fromCents(PaymentPlan::toCents($fresh->amount_paid) + $paidCents),
                'balance_due' => PaymentPlan::fromCents($remaining),
                'payment_status' => $settled ? 'paid' : 'partial',
                'status' => $fresh->status === 'cancelled' ? 'cancelled' : 'confirmed',
                'balance_paid_at' => $settled && ! $wasPending ? now() : $fresh->balance_paid_at,
                'balance_payment_method' => $method,
                'balance_payment_reference' => $reference,
            ];

            // La diferencia por una subida de precio ya se cobró entera: se quita la marca.
            if ($settled && Booking::hasPriceIncreaseColumn()) {
                $attrs['price_increase_at'] = null;
            }

            if ($wasPending && Booking::hasRequestedDepositColumn()) {
                $attrs['requested_deposit'] = null;
            }

            if ($wasPending) {
                // Queda como un pago normal de la compra: método y referencia reales
                // (el panel ya no dice "Pagar luego" y los webhooks de la pasarela la encuentran).
                $attrs['payment_method'] = $method;
                $attrs['payment_reference'] = $reference;
            }

            $fresh->forceFill($attrs)->save();

            if ($settled) {
                $this->closeBalanceLinks($fresh, $link);
            }

            Log::info('booking.balance.settled', [
                'booking' => $fresh->reference,
                'method' => $method,
                'reference' => $reference,
                'amount' => PaymentPlan::fromCents($paidCents),
                'remaining' => PaymentPlan::fromCents($remaining),
            ]);

            // Reflejar en el objeto del llamador (notificaciones, sesión).
            $booking->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    /** ¿Este cobro es el que pagó la reserva (o su saldo)? */
    public function hasRecorded(Booking $booking, string $reference): bool
    {
        return in_array($reference, [(string) $booking->payment_reference, (string) ($booking->balance_payment_reference ?? '')], true);
    }

    /**
     * Link de pago VIGENTE de una reserva, creándolo si hace falta. NUNCA lanza ni envía correo:
     * si no se puede (sin método de cobro, sin importe, plazo vencido, error), devuelve null.
     *
     * - pending: crea o reutiliza el link ligado ("pagar después", reservas del panel).
     * - partial: solo reutiliza el link de saldo que ya exista (el de saldo lo genera el panel o el
     *   recordatorio de 3 días, como siempre); no se crean links de saldo por visitar una página.
     * - cualquier otro estado: null.
     */
    public function ensureLink(Booking $booking): ?PaymentLink
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasColumn('payment_links', 'purpose')) {
                return null;
            }

            // Sin ningún método de cobro disponible no se toca nada (no hay nada que ofrecer).
            if (! \App\Support\CheckoutInfo::paymentMethods()['any']) {
                return null;
            }

            if ($booking->payment_status === 'partial') {
                return $booking->hasPendingBalance() ? $this->activeLink($booking) : null;
            }

            if ($booking->payment_status !== 'pending') {
                return null;
            }

            // Barato y sin lock: si no es cobrable ni se abre transacción.
            if (! $booking->isPendingPayable()) {
                return null;
            }

            return $this->createLink($booking, null, false);
        } catch (\Throwable $e) {
            // BalanceLinkException = plazo vencido / importe menor al mínimo: esperado, sin ruido.
            if (! $e instanceof BalanceLinkException) {
                Log::warning('booking.ensure_link.failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
            }

            return null;
        }
    }

    /**
     * Asegura el link de pago de cada reserva SIN PAGAR de la lista (las demás se ignoran). Se llama
     * justo antes de enviar un correo que lo muestra. Nunca lanza.
     *
     * @param  iterable<int, Booking>  $bookings
     */
    public function ensureLinks(iterable $bookings): void
    {
        foreach ($bookings as $booking) {
            if ($booking instanceof Booking && $booking->payment_status === 'pending') {
                $this->ensureLink($booking);
            }
        }
    }

    /** Cobro manual (efectivo / transferencia / Yape): el admin lo registra desde el panel. */
    public function markPaidManually(Booking $booking, string $method, string $reference): bool
    {
        return $this->settle($booking, $method, $reference, (float) $booking->balance_due, null);
    }

    /** Recibo al cliente + aviso interno. Best-effort: un fallo de correo no revierte el pago. */
    public function notifyBalancePaid(Booking $booking, bool $fullPayment = false): void
    {
        $booking->loadMissing('tour');

        // Pagó el ADELANTO que pidió el operador: no está pagada al 100 %. Va la confirmación de siempre (que ya
        // explica adelanto + saldo) y el aviso interno dice cuánto falta.
        if ($booking->payment_status === 'partial' && (float) $booking->balance_due > 0) {
            $this->notifyDepositPaid($booking);

            return;
        }

        if ($booking->customer_email) {
            try {
                Mail::to($booking->customer_email)
                    ->locale($this->safeLocale($booking->locale))
                    ->send(new BookingBalancePaid($booking, $fullPayment));
            } catch (\Throwable $e) {
                Log::warning('booking.balance_paid.email_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
            }
        }

        try {
            $recipients = app(BookingNotifier::class)->adminRecipients();

            if ($recipients !== []) {
                $what = $fullPayment ? 'Pago cobrado' : 'Saldo cobrado';
                Mail::raw(
                    "{$what} de la reserva {$booking->reference} ({$booking->customer_name}): US$"
                    .number_format((float) $booking->amount_paid, 2)." pagados en total, vía {$booking->balance_payment_method}"
                    ." (ref. {$booking->balance_payment_reference}). La reserva quedó PAGADA.",
                    fn ($m) => $m->to($recipients)->subject(($fullPayment ? '[Pago recibido] ' : '[Saldo pagado] ')."{$booking->reference} — Lima View Tours")
                );
            }
        } catch (\Throwable $e) {
            Log::warning('booking.balance_paid.admin_email_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
        }
    }

    /** Adelanto cobrado con el link de una reserva pendiente: confirmación al cliente + aviso interno. Best-effort. */
    private function notifyDepositPaid(Booking $booking): void
    {
        if ($booking->customer_email) {
            try {
                app(BookingNotifier::class)->resendCustomerConfirmation(collect([$booking]));
            } catch (\Throwable $e) {
                Log::warning('booking.deposit_paid.email_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
            }
        }

        try {
            $recipients = app(BookingNotifier::class)->adminRecipients();

            if ($recipients !== []) {
                Mail::raw(
                    "Adelanto cobrado de la reserva {$booking->reference} ({$booking->customer_name}): US$"
                    .number_format((float) $booking->amount_paid, 2)." pagados vía {$booking->balance_payment_method}"
                    ." (ref. {$booking->balance_payment_reference}). Falta el saldo: US$".number_format((float) $booking->balance_due, 2).".",
                    fn ($m) => $m->to($recipients)->subject("[Adelanto recibido] {$booking->reference} — Lima View Tours")
                );
            }
        } catch (\Throwable $e) {
            Log::warning('booking.deposit_paid.admin_email_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Cierra los links de saldo de una reserva ya saldada: cualquier otro link
     * pendiente se anula (no se puede pagar dos veces el mismo saldo). El link
     * que se pagó lo marca 'paid' el flujo de captura.
     */
    private function closeBalanceLinks(Booking $booking, ?PaymentLink $paid): void
    {
        PaymentLink::query()
            ->where('booking_id', $booking->id)
            ->where('purpose', 'balance')
            ->where('status', 'pending')
            ->when($paid, fn ($q) => $q->where('id', '!=', $paid->id))
            ->get()
            ->each(fn (PaymentLink $l) => $l->forceFill(['status' => 'cancelled'])->save());
    }

    private function safeLocale(?string $locale): string
    {
        return in_array($locale, config('app.supported_locales', ['es', 'en', 'pt']), true) ? $locale : 'es';
    }
}
