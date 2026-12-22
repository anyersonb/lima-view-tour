<?php

namespace App\Models;

use App\Support\BookingCalendar;
use App\Support\BookingTracking;
use App\Support\PaymentPlan;
use App\Support\TourLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Booking extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'travel_date' => 'date',
        'same_day' => 'boolean',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'payment_reminder_sent_at' => 'datetime',
        'extras' => 'array',
        'extras_total' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'balance_due_at' => 'datetime',
        'balance_paid_at' => 'datetime',
        'paid_at' => 'datetime',
        'cross_sell_sent_at' => 'datetime',
        'balance_reminder_sent_at' => 'datetime',
        'price_increase_at' => 'datetime',
        'customer_credit' => 'decimal:2',
        // Seguimiento de la compra (27-nov-2026)
        'operator_confirmed_at' => 'datetime',
        'logistics_confirmed_at' => 'datetime',
        'pickup_customer_updated_at' => 'datetime',
    ];

    /** URL pública de seguimiento (/{locale}/mi-reserva/{token}); genera el token si falta. */
    public function trackingUrl(?string $locale = null): ?string
    {
        return BookingTracking::url($this, $locale);
    }

    /**
     * Mensaje visible al turista en su página de seguimiento. Sin HTML venga de donde venga
     * (formulario de edición del panel, acción "Recojo y horario confirmados", tinker...):
     * pentest 28-nov-2026 F9 — el formulario de edición lo guardaba tal cual. La salida ya
     * se escapa (Blade/correo/Filament); esto es defensa en profundidad.
     */
    public function setPublicNoteAttribute(?string $value): void
    {
        $note = $value === null ? '' : trim(strip_tags($value));
        $this->attributes['public_note'] = $note !== '' ? mb_substr($note, 0, 1000) : null;
    }

    /**
     * Readable language of the tour ("Español", "English", "Português") or null.
     * Reads through getAttributes() so it is safe while bookings.tour_language
     * has not been migrated yet.
     */
    public function getTourLanguageLabelAttribute(): ?string
    {
        return TourLanguage::label($this->getAttributes()['tour_language'] ?? null);
    }

    /**
     * Extras contratados (snapshot), listos para pintar en correos, seguimiento y panel.
     * Cada fila: name, quantity, unit_label, unit_price, total, detail (trayecto · fecha · hora, o null).
     * Lee por getAttributes() para ser seguro mientras bookings.extras no esté migrada.
     *
     * @return list<array{name: string, quantity: int, unit_label: string, unit_price: float, total: float, detail: ?string}>
     */
    public function extrasLines(?string $locale = null): array
    {
        $raw = $this->getAttributes()['extras'] ?? null;
        $rows = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $locale = $locale ?: app()->getLocale();
        $out = [];

        foreach ($rows as $r) {
            if (! is_array($r) || ! isset($r['name'])) {
                continue;
            }
            $d = is_array($r['details'] ?? null) ? $r['details'] : null;
            $detail = null;
            if ($d) {
                $parts = array_filter([
                    isset($d['direction']) ? __('extras.direction.'.$d['direction'], [], $locale) : null,
                    $d['date'] ?? null,
                    $d['time'] ?? null,
                    // Dato libre que pidió el extra (p. ej. talla): "pregunta: respuesta".
                    isset($d['note']) && is_string($d['note']) && $d['note'] !== ''
                        ? (! empty($d['note_label']) && is_string($d['note_label']) ? $d['note_label'].': ' : '').$d['note']
                        : null,
                ]);
                $detail = $parts ? implode(' · ', $parts) : null;
            }
            $out[] = [
                'name' => (string) $r['name'],
                'quantity' => (int) ($r['quantity'] ?? 1),
                'unit_label' => __('extras.unit.'.($r['unit'] ?? 'per_person'), [], $locale),
                'unit_price' => (float) ($r['unit_price'] ?? 0),
                'total' => (float) ($r['total'] ?? 0),
                'detail' => $detail,
            ];
        }

        return $out;
    }

    public function hasDiscount(): bool
    {
        return $this->discount_type !== null && (float) $this->discount_amount > 0;
    }

    protected static function booted(): void
    {
        // paid_at = primer dinero recibido. UN solo lugar: cualquier camino Eloquent
        // (checkout, webhooks, saldo, admin) que deje la reserva en paid/partial lo fija
        // si está vacío. Nunca lo sobrescribe ni lo borra (un reembolso no lo limpia).
        static::saving(function (self $b) {
            if (! static::hasPaidAtColumn()) {
                return;
            }
            if ($b->paid_at === null && in_array($b->payment_status, ['paid', 'partial'], true)) {
                $b->paid_at = now();
            }
        });

        static::creating(function (self $b) {
            if (empty($b->reference)) {
                $b->reference = 'LVT-'.strtoupper(Str::random(8));
            }

            // Reservas creadas fuera del checkout (admin, links de pago): su propio token.
            // BookingCreationService ya asigna UNO compartido por compra antes de llegar aquí.
            if (empty($b->tracking_token) && BookingTracking::hasColumns()) {
                $b->tracking_token = BookingTracking::newToken();
            }
        });

        // Los links pagados de una reserva borrada quedan marcados: si la pasarela repite su aviso,
        // no se vuelve a crear la reserva (se avisa al admin).
        static::deleting(function (self $b) {
            if (\Illuminate\Support\Facades\Schema::hasTable('payment_links')) {
                PaymentLink::where('booking_id', $b->id)->where('status', 'paid')->update(['status' => PaymentLink::BOOKING_DELETED]);
            }
        });
    }

    /** Seguro mientras la migración de bookings.paid_at no haya corrido (deploy en 2 pasos). */
    public static function hasPaidAtColumn(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'paid_at');
    }

    /** Seguro mientras la migración de bookings.price_increase_at no haya corrido. */
    public static function hasPriceIncreaseColumn(): bool
    {
        static $has = null;

        // Solo `true` es estable: un `false` se reevalúa (tests / migración en caliente).
        if ($has !== true) {
            $has = \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'price_increase_at');
        }

        return $has;
    }

    /** Seguro mientras la migración de bookings.customer_credit no haya corrido. */
    public static function hasCustomerCreditColumn(): bool
    {
        static $has = null;

        if ($has !== true) {
            $has = \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'customer_credit');
        }

        return $has;
    }

    /**
     * Dinero a favor del cliente (en centavos): pagó más que el total actual. Si no está guardado se deduce
     * de los importes, que no ve el cupón del checkout (allí el total es bruto y lo pagado neto).
     */
    public function customerCreditCents(): int
    {
        $stored = $this->getAttributes()['customer_credit'] ?? null;

        return $stored !== null
            ? PaymentPlan::toCents($stored)
            : max(0, PaymentPlan::toCents($this->amount_paid) - PaymentPlan::toCents($this->total_price));
    }

    /** Momento del primer pago: paid_at, o created_at si aún no existe la columna / el dato. */
    public function firstPaymentAt(): ?Carbon
    {
        return (static::hasPaidAtColumn() ? $this->paid_at : null) ?? $this->created_at;
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function getTotalPaxAttribute(): int
    {
        return (int) $this->adults + (int) $this->children;
    }

    // ── Pago por modos (full | deposit | later) ─────────────────────────────

    /**
     * Adelanto cobrado y saldo aún por cobrar: payment_status = partial con
     * saldo > 0 en una reserva no cancelada.
     */
    public function hasPendingBalance(): bool
    {
        return $this->payment_status === 'partial'
            && (float) $this->balance_due > 0
            && $this->status !== 'cancelled';
    }

    /**
     * Reserva que YA estaba pagada y cuyo total subió: queda 'partial' y lo que debe (balance_due) es solo
     * la diferencia, no el resto de un adelanto del 50 %. Distinto de hasPendingBalance() a propósito:
     * ese cubre los dos casos; este los separa para los correos, el recordatorio automático y el panel.
     */
    public function isPriceIncreaseDue(): bool
    {
        return $this->payment_status === 'partial'
            && ($this->getAttributes()['price_increase_at'] ?? null) !== null
            && (float) $this->balance_due > 0
            && $this->status !== 'cancelled';
    }

    /**
     * Reserva SIN pago registrado que se puede cobrar con un link ligado
     * (21-dic: "pagar después" y reservas creadas a mano en el panel).
     * payment_status = pending, no cancelada ni completada, con importe > 0 y
     * SIN payment_reference (con referencia puede haber un cobro en curso).
     *
     * Método aparte de hasPendingBalance() a propósito: ese tiene otros
     * consumidores (comando de saldos, "Marcar saldo pagado", scopes) que
     * hablan SOLO de adelanto + saldo y no deben cambiar de significado.
     */
    public function isPendingPayable(): bool
    {
        return $this->payment_status === 'pending'
            && ! in_array($this->status, ['cancelled', 'completed'], true)
            && trim((string) $this->payment_reference) === ''
            && $this->payableCents() > 0;
    }

    /** ¿Se puede cobrar algo con un link ligado? Saldo de un adelanto O reserva pendiente de pago. */
    public function hasPayableAmount(): bool
    {
        return $this->hasPendingBalance() || $this->isPendingPayable();
    }

    /**
     * Importe a cobrar con el link ligado, en centavos.
     *
     * - partial: el saldo (balance_due), igual que siempre.
     * - pending: balance_due si hay (el checkout "pagar después" lo guarda NETO del
     *   cupón, mientras total_price queda bruto); si no (reservas a mano o antiguas,
     *   balance_due = 0) el total_price, que en el panel ya se guarda NETO del
     *   descuento (total = bruto - descuento + extras). Nunca más que el total
     *   menos lo ya pagado: si el operador bajó el precio después, no se cobra de más.
     */
    public function payableCents(): int
    {
        if ($this->payment_status === 'partial') {
            return max(0, PaymentPlan::toCents($this->balance_due ?? 0));
        }

        $full = $this->pendingFullCents();
        $deposit = $this->requestedDepositCents();

        // Adelanto pedido por el operador: el link cobra solo eso (nunca más que lo que se debe).
        return $deposit > 0 ? min($deposit, $full) : $full;
    }

    /** Todo lo que debe una reserva pendiente (sin el adelanto pedido), en centavos. */
    public function pendingFullCents(): int
    {
        $balance = PaymentPlan::toCents($this->balance_due ?? 0);
        $net = max(0, PaymentPlan::toCents($this->total_price ?? 0) - PaymentPlan::toCents($this->amount_paid ?? 0));

        return $balance > 0 ? min($balance, $net) : $net;
    }

    /** Adelanto que el operador pidió cobrar con el link (solo reservas pendientes), en centavos; 0 = el total. */
    public function requestedDepositCents(): int
    {
        if ($this->payment_status !== 'pending' || ! self::hasRequestedDepositColumn()) {
            return 0;
        }

        return max(0, PaymentPlan::toCents($this->getAttributes()['requested_deposit'] ?? 0));
    }

    /** ¿El link de esta reserva pendiente cobra un adelanto (y no el total)? */
    public function isDepositRequested(): bool
    {
        $deposit = $this->requestedDepositCents();

        return $deposit > 0 && $deposit < $this->pendingFullCents();
    }

    public static function hasRequestedDepositColumn(): bool
    {
        static $has = null;

        if ($has !== true) {
            $has = \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'requested_deposit');
        }

        return $has;
    }

    /**
     * Lo que el cliente todavía debe, para MOSTRAR en el panel (US$). Las reservas a mano
     * guardan balance_due = 0 aunque no hayan pagado nada: ahí se muestra lo que cobraría su link.
     */
    public function outstandingAmount(): float
    {
        return $this->isPendingPayable() ? $this->payableCents() / 100 : (float) ($this->balance_due ?? 0);
    }

    /**
     * Instante límite del link de pago ligado a esta reserva:
     * - reserva de la web con plan later/deposit (lo que publican las condiciones):
     *   48 h antes de la salida;
     * - reserva del operador (sin plan), pendiente o con un adelanto que él marcó o pidió
     *   (22-dic), o antigua: hasta la hora de salida.
     * Null si la reserva no tiene fecha (sin vencimiento).
     */
    public function paymentLinkDeadline(): ?Carbon
    {
        $departure = $this->departureAt();

        if ($departure === null) {
            return null;
        }

        // La diferencia por una subida de precio la cobra el operador cuando quiere: hasta la hora de salida.
        if ($this->isPriceIncreaseDue()) {
            return $departure->copy();
        }

        $plan = $this->getAttributes()['payment_plan'] ?? null;

        // Lo que publican las condiciones de la web (adelanto o pagar después): 48 h antes de la salida.
        // Reserva del operador (sin plan), también si el adelanto lo marcó o lo pidió él: hasta la salida.
        return in_array($plan, [PaymentPlan::LATER, PaymentPlan::DEPOSIT], true)
            ? $departure->copy()->subHours(PaymentPlan::BALANCE_LINK_EXPIRES_HOURS_BEFORE)
            : $departure->copy();
    }

    /**
     * payment_status que corresponde cuando una pasarela (webhook) confirma
     * el cobro de la compra ORIGINAL: si queda saldo es 'partial', nunca
     * 'paid', sea cual sea el plan (el saldo también puede venir de un pago
     * parcial registrado a mano).
     */
    public function gatewayConfirmedPaymentStatus(): string
    {
        return (float) ($this->balance_due ?? 0) > 0 ? 'partial' : 'paid';
    }

    /** Momento de salida del tour (hora de Lima) o null si la reserva no tiene fecha. */
    public function departureAt(): ?Carbon
    {
        if (! $this->travel_date) {
            return null;
        }

        return BookingCalendar::departureAt($this->travel_date->toDateString(), $this->tour, $this->departure_slot);
    }

    /**
     * Horario de salida de ESTA reserva, 'HH:MM': el elegido por el cliente si
     * existe; si no, el del tour (o el de config). Los correos, el admin, los
     * links de pago y los recordatorios leen esto, no tour->departure_time.
     */
    public function departureTime(): string
    {
        return BookingCalendar::departureTime($this->tour, $this->departure_slot);
    }

    /** Horario en el idioma indicado ("2:30 p. m." / "2:30 PM" / "14:30"). */
    public function departureTimeLabel(?string $locale = null): string
    {
        return BookingCalendar::timeLabel($this->departureTime(), $locale);
    }

    /** ¿Se reservó el mismo día de la salida? (marca `same_day`, fijada al crear). */
    public function isSameDay(): bool
    {
        return (bool) ($this->same_day ?? false);
    }

    /**
     * Límite para cobrar el saldo = vencimiento del link de pago del saldo:
     * 48 h antes de la salida. Null si no hay fecha de viaje.
     */
    public function balanceDeadline(): ?Carbon
    {
        return $this->departureAt()?->copy()->subHours(PaymentPlan::BALANCE_LINK_EXPIRES_HOURS_BEFORE);
    }

    /**
     * Regla de cancelación del adelanto: reembolsable con MÁS de 24 h de
     * antelación a la salida; no reembolsable con 24 h o menos.
     */
    public function isDepositRefundable(?Carbon $now = null): bool
    {
        $departure = $this->departureAt();

        if ($departure === null) {
            return false;
        }

        $now ??= Carbon::now(BookingCalendar::timezone());

        return $departure->greaterThan($now->copy()->addHours(PaymentPlan::REFUND_HOURS));
    }

    /** Reservas con adelanto cobrado y saldo pendiente (base de recordatorios y panel). */
    public function scopeWithPendingBalance(Builder $query): Builder
    {
        return $query
            ->where('payment_status', 'partial')
            ->where('balance_due', '>', 0)
            ->where('status', '!=', 'cancelled');
    }

    // ── Scopes usados por los filtros del admin (BookingResource) ──────────

    /**
     * Reservas con pago pendiente cuyo viaje ya está encima: es plata a
     * punto de perderse si no se cobra a tiempo.
     */
    public function scopePaymentAtRisk(Builder $query, int $withinDays = 3): Builder
    {
        // Cota INFERIOR obligatoria: sin ella entra toda reserva pendiente del
        // pasado (viaje ya ocurrido) y el filtro degenera en un duplicado de
        // "Pago pendiente". Lo que interesa es la ventana [hoy, hoy+N].
        return $query
            ->where('payment_status', 'pending')
            ->whereDate('travel_date', '>=', now()->toDateString())
            ->whereDate('travel_date', '<=', now()->addDays($withinDays)->toDateString());
    }

    /**
     * Pago pendiente y todavía no se le envió ningún recordatorio: nadie las
     * ha vuelto a contactar.
     */
    public function scopeWithoutPaymentReminder(Builder $query): Builder
    {
        return $query
            ->where('payment_status', 'pending')
            ->whereNull('payment_reminder_sent_at');
    }

    /**
     * Reservas de "tour personalizado / ninguno de los anteriores": no
     * tienen tour_id ni, por lo tanto, categoría.
     */
    public function scopeCustomTour(Builder $query): Builder
    {
        return $query->whereNull('tour_id');
    }

    public function scopeTravelingBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($from, fn (Builder $q, string $date) => $q->whereDate('travel_date', '>=', $date))
            ->when($to, fn (Builder $q, string $date) => $q->whereDate('travel_date', '<=', $date));
    }

    public function scopeBookedBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($from, fn (Builder $q, string $date) => $q->whereDate('created_at', '>=', $date))
            ->when($to, fn (Builder $q, string $date) => $q->whereDate('created_at', '<=', $date));
    }

    /**
     * Reservas cuyo primer pago cae entre dos fechas (días de Lima, inclusive).
     * paid_at se guarda en UTC: los límites del día se convierten desde la zona de Lima.
     */
    public function scopePaidBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        $tz = BookingCalendar::timezone();

        return $query
            ->when($from, fn (Builder $q, string $d) => $q->where('paid_at', '>=', Carbon::parse($d, $tz)->startOfDay()->utc()))
            ->when($to, fn (Builder $q, string $d) => $q->where('paid_at', '<=', Carbon::parse($d, $tz)->endOfDay()->utc()));
    }

    /**
     * Reservas cuyo tour pertenece a alguna de las categorías dadas.
     * Las reservas de tour personalizado (tour_id null) quedan FUERA a
     * propósito: no tienen categoría, así que no pueden pertenecer a
     * ninguna. Usa scopeCustomTour() para verlas.
     */
    public function scopeForCategories(Builder $query, array $categoryIds): Builder
    {
        $categoryIds = array_filter($categoryIds);

        if (empty($categoryIds)) {
            return $query;
        }

        return $query->whereHas('tour', fn (Builder $q) => $q->whereIn('category_id', $categoryIds));
    }
}
