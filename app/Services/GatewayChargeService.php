<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use App\Support\PaymentPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Qué hacer cuando la PASARELA confirma un cobro fuera del flujo normal (webhook o conciliación).
 *
 * Reglas comunes: repetir la misma notificación no cambia nada; una reserva reembolsada o cancelada
 * nunca revive; una reserva borrada no se vuelve a crear; y todo dinero que no encaje avisa a una
 * persona en vez de decidir solo.
 */
class GatewayChargeService
{
    /** Pasado este plazo, un cobro sin reserva ya no se completa solo: lo mira una persona. */
    private const AUTO_CREATE_DAYS = 3;

    public function __construct(
        private readonly BalancePaymentService $balance,
        private readonly PaymentLinkBookingService $linkBookings,
        private readonly BookingNotifier $notifier,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * Cobro YA confirmado con la API de Culqi (GET /charges/{id}).
     *
     * @param  array<string, mixed>  $charge
     * @return string applied | ignored | alerted | busy | no_match
     */
    public function applyCulqiCharge(array $charge): string
    {
        $chargeId = (string) ($charge['id'] ?? '');
        $metadata = is_array($charge['metadata'] ?? null) ? $charge['metadata'] : [];
        $cents = (int) ($charge['amount'] ?? 0);
        $currency = strtoupper((string) ($charge['currency_code'] ?? ''));

        $attempt = PaymentAttempt::findByAttemptId(is_string($metadata['attempt_id'] ?? null) ? $metadata['attempt_id'] : null);
        $bookings = Booking::where('payment_reference', $chargeId)->get();

        if ($bookings->isNotEmpty()) {
            PaymentAttempt::mark($attempt?->attempt_id, PaymentAttempt::CHARGED, $chargeId);

            return $this->confirmBookings($bookings, $chargeId, $currency === 'USD' ? $cents : 0);
        }

        if ($link = $this->linkForCharge($chargeId, $metadata)) {
            $result = $this->applyCulqiToLink($link, $chargeId, $cents, $currency, [
                'name' => $attempt?->buyer_name,
                'email' => $attempt?->buyer_email ?: ($link->buyer_email ?: ($charge['email'] ?? null)),
                'phone' => $attempt?->buyer_phone,
            ]);
            // Al final: si algo falla antes, el cron lo vuelve a intentar.
            PaymentAttempt::mark($attempt?->attempt_id, PaymentAttempt::CHARGED, $chargeId);

            return $result;
        }

        if ($attempt && $attempt->kind === 'checkout') {
            // El cobro sigue en curso en otra petición (o acaba de morir): lo cierra ella o el cron.
            if ($attempt->status === PaymentAttempt::STARTED && $attempt->created_at?->gt(now()->subMinutes(CulqiReconciliationService::IN_FLIGHT_MINUTES))) {
                return 'busy';
            }

            PaymentAttempt::mark($attempt->attempt_id, PaymentAttempt::CHARGED, $chargeId);
            $this->alertCheckoutChargeWithoutBooking($attempt, $chargeId, $cents / 100);

            return 'alerted';
        }

        Log::warning('gateway.culqi.no_match', ['charge_id' => $chargeId]);

        return 'no_match';
    }

    /**
     * Cobro hecho en el checkout de la web que no tiene reserva: hay que crearla a mano.
     *
     * @param  array<string, mixed>  $payload  lo que se compraba, si no hay intento guardado
     */
    public function alertCheckoutChargeWithoutBooking(?PaymentAttempt $attempt, string $chargeId, float $amount, array $payload = []): void
    {
        $payload = $attempt?->payload ?? $payload;
        $c = (array) ($payload['customer'] ?? []);

        $this->alerts->notify('charge_without_booking', $chargeId,
            '[URGENTE] Cobro de US$'.number_format($amount, 2).' sin reserva',
            "Culqi cobró una compra de la web, pero la reserva no existe en el panel.\n\n"
            ."Cobro en Culqi: {$chargeId}\n"
            .'Cliente: '.PaymentAlertService::person($c['customer_name'] ?? null, $c['customer_email'] ?? null, $c['customer_phone'] ?? null)."\n"
            .self::describePurchase($payload)
            ."\nQué hacer: crea la reserva a mano en el panel (pagada, con esa referencia) y escríbele al cliente. Si la borraste a propósito, devuelve el dinero desde Culqi. NO le vuelvas a cobrar.",
            ['charge_id' => $chargeId, 'attempt' => $attempt?->attempt_id]);
    }

    /** Lo que se estaba comprando, en texto, para los avisos al equipo. */
    public static function describePurchase(array $payload): string
    {
        $out = '';
        foreach ((array) ($payload['items'] ?? []) as $i) {
            $out .= '- '.($i['title_snapshot'] ?? 'Tour').' · '.($i['travel_date'] ?? 'sin fecha').' · '
                .(int) ($i['adults'] ?? 0).' adultos, '.(int) ($i['children'] ?? 0).' niños · US$'.number_format((float) ($i['subtotal'] ?? 0), 2)."\n";
        }
        $c = (array) ($payload['customer'] ?? []);

        return ($out !== '' ? "Compró:\n".$out : '')
            .(! empty($c['pickup_point']) ? 'Recojo: '.trim($c['pickup_point'].' '.($c['pickup_detail'] ?? ''))."\n" : '')
            .(! empty($payload['balance']) ? 'Era un adelanto: quedarían por cobrar US$'.number_format((float) $payload['balance'], 2)."\n" : '');
    }

    /**
     * Reservas cuya compra original se pagó con esta referencia. Solo pasa de "sin pagar" a pagado;
     * una cancelada, reembolsada o ya pagada no se toca.
     *
     * @param  Collection<int, Booking>  $bookings
     * @param  int|null  $chargedCents  lo cobrado según la pasarela (null = no comparar)
     */
    public function confirmBookings(Collection $bookings, string $reference, ?int $chargedCents = null): string
    {
        $todo = $bookings->filter(function (Booking $b) use ($reference) {
            if ($b->status === 'cancelled' || $b->payment_status === 'refunded') {
                Log::warning('gateway.confirm.skipped_closed_booking', [
                    'booking' => $b->reference, 'reference' => $reference, 'status' => $b->status, 'payment_status' => $b->payment_status,
                ]);

                // Cancelada SIN pago registrado y con dinero: alguien tiene que decidir.
                if (in_array($b->payment_status, ['pending', 'failed'], true)) {
                    $this->alertClosedBooking($b, $reference, (float) $b->total_price);
                }

                return false;
            }

            return $b->payment_status !== 'paid' && $b->payment_status !== $b->gatewayConfirmedPaymentStatus();
        });

        if ($todo->isEmpty()) {
            Log::info('gateway.confirm.skipped_idempotent', ['reference' => $reference]);

            return 'ignored';
        }

        $expected = $bookings->sum(fn (Booking $b) => PaymentPlan::toCents($b->amount_paid ?? 0)
            ?: PaymentPlan::toCents($b->total_price) - PaymentPlan::toCents($b->balance_due ?? 0));

        if ($chargedCents !== null && $chargedCents !== (int) $expected) {
            $this->alertAmountMismatch($reference, $chargedCents / 100, $expected / 100, 'la reserva '.$bookings->pluck('reference')->implode(', '));

            return 'alerted';
        }

        foreach ($todo as $b) {
            $b->update(['payment_status' => $b->gatewayConfirmedPaymentStatus(), 'status' => 'confirmed']);
            Log::info('gateway.confirm.booking_updated', ['booking' => $b->reference, 'reference' => $reference, 'payment_status' => $b->payment_status]);
        }

        return 'applied';
    }

    /**
     * ¿La reserva de este link admite este cobro? Si no (reembolsada, cancelada, borrada), avisa y
     * devuelve false.
     */
    public function bookingAcceptsMoney(?Booking $booking, PaymentLink $link, string $reference): bool
    {
        if (! $booking) {
            $this->alertDeletedBooking($link, $reference);

            return false;
        }

        if ($booking->payment_status !== 'refunded' && $booking->status !== 'cancelled') {
            return true;
        }

        Log::warning('gateway.skipped_closed_booking', ['booking' => $booking->reference, 'reference' => $reference]);

        // Si es el cobro que la reserva ya tenía registrado, es solo un aviso repetido.
        if (! $this->balance->hasRecorded($booking, $reference)) {
            $this->alertClosedBooking($booking, $reference, (float) $link->amount);
        }

        return false;
    }

    public function alertDeletedBooking(PaymentLink $link, string $reference): void
    {
        $this->alerts->notify('booking_deleted', $reference,
            '[Revisar] Llegó un cobro de una reserva que no existe',
            PaymentAlertService::gatewayName($reference)." avisó de un cobro cuya reserva fue eliminada o no se pudo crear.\n\n"
            ."Cobro: {$reference}, US$".number_format((float) $link->amount, 2)."\n"
            .'Cliente: '.PaymentAlertService::person($link->buyer_name, $link->buyer_email, $link->buyer_phone)."\n"
            ."Link de pago n.º {$link->id}\n\n"
            .'No se creó ninguna reserva. Si el tour sigue en pie, créala a mano (pagada, con esa referencia). Si no, revisa que el dinero se haya devuelto.',
            ['payment_link_id' => $link->id, 'reference' => $reference]);
    }

    private function alertClosedBooking(Booking $booking, string $reference, float $amount): void
    {
        $what = match (true) {
            $booking->payment_status === 'refunded' => 'reembolsada',
            $booking->status === 'cancelled' => 'cancelada',
            default => 'en un estado que no admite este pago',
        };

        $this->alerts->notify('closed_booking_charge', $reference,
            '[Revisar] Entró un cobro a la reserva '.$booking->reference.', que está '.$what,
            'La reserva '.$booking->reference.' ('.$booking->customer_name.") está {$what} y "
            .PaymentAlertService::gatewayName($reference)." confirmó este cobro: {$reference}, US$".number_format($amount, 2).".\n\n"
            .'La reserva NO se cambió. Decide: si el cliente viajará, actualízala en el panel; si no, devuelve el dinero desde la pasarela.',
            ['booking' => $booking->reference, 'reference' => $reference]);
    }

    private function alertAmountMismatch(string $reference, float $charged, float $expected, string $what): void
    {
        $this->alerts->notify('amount_mismatch', $reference,
            '[Revisar] Un cobro no coincide con lo esperado',
            "El cobro {$reference} es de US$".number_format($charged, 2).", pero para {$what} se esperaban US$".number_format($expected, 2).".\n\n"
            .'No se registró el pago. Compara el cobro en el panel de la pasarela con la reserva y corrígela a mano. No le pidas al cliente que vuelva a pagar.',
            ['reference' => $reference, 'charged' => $charged, 'expected' => $expected]);
    }

    /** Link al que pertenece un cargo: por su id ya guardado o por la metadata que mandamos al cobrar. */
    private function linkForCharge(string $chargeId, array $metadata): ?PaymentLink
    {
        if ($link = PaymentLink::where('culqi_charge_id', $chargeId)->first()) {
            return $link;
        }

        $id = $metadata['payment_link_id'] ?? null;
        $link = is_scalar($id) && ctype_digit((string) $id) ? PaymentLink::find((int) $id) : null;

        return $link && self::metadataMatchesLink($metadata, $link) ? $link : null;
    }

    /** El id solo no basta: dos entornos con la misma cuenta de Culqi podrían repetirlo. */
    public static function metadataMatchesLink(array $metadata, PaymentLink $link): bool
    {
        return (string) ($metadata['payment_link_id'] ?? '') === (string) $link->id
            && (string) ($metadata['payment_link'] ?? '') === $link->maskedCode();
    }

    /**
     * @param  array{name: ?string, email: ?string, phone: ?string}  $buyer  quien hizo ESE cobro (otro
     *                                                                       pudo intentar pagar el mismo link después)
     */
    private function applyCulqiToLink(PaymentLink $link, string $chargeId, int $cents, string $currency, array $buyer): string
    {
        // Link ya reembolsado: aviso repetido del cobro original.
        if ($link->culqi_charge_id === $chargeId && $link->status === 'refunded') {
            return 'ignored';
        }

        if ($link->status === PaymentLink::BOOKING_DELETED) {
            $this->alertDeletedBooking($link, $chargeId);

            return 'alerted';
        }

        if ($cents !== PaymentPlan::toCents($link->amount) || $currency !== 'USD') {
            // Reactivado y con el importe cambiado: nadie más paga este link hasta que alguien lo mire.
            PaymentLink::whereKey($link->id)->where('status', 'pending')->update(['status' => PaymentLink::VERIFYING]);

            $this->alertAmountMismatch($chargeId, $cents / 100, (float) $link->amount, 'el link de pago n.º '.$link->id.' (moneda del cobro: '.($currency ?: 'desconocida').')');

            return 'alerted';
        }

        // Constancia en el link, si el flujo normal no llegó a dejarla.
        DB::transaction(function () use ($link, $chargeId, $buyer) {
            $fresh = PaymentLink::whereKey($link->id)->lockForUpdate()->first();
            if ($fresh && $fresh->culqi_charge_id === null) {
                $alreadyPaid = $fresh->paid_at !== null; // por PayPal: sus datos no se pisan
                $fresh->forceFill(['culqi_charge_id' => $chargeId, 'status' => 'paid', 'paid_at' => $fresh->paid_at ?? now()]
                    + ($alreadyPaid || ! $buyer['email'] ? [] : [
                        'buyer_name' => $buyer['name'] ?? $fresh->buyer_name,
                        'buyer_email' => $buyer['email'],
                        'buyer_phone' => $buyer['phone'] ?? $fresh->buyer_phone,
                    ]))->save();
            }
        });
        $link->refresh();

        return $link->isBalance() ? $this->settleLink($link, $chargeId) : $this->completeStandalone($link, $chargeId);
    }

    private function settleLink(PaymentLink $link, string $chargeId): string
    {
        $booking = $link->booking_id ? Booking::find($link->booking_id) : null;

        if (! $this->bookingAcceptsMoney($booking, $link, $chargeId)) {
            return 'alerted';
        }

        // Reserva que estaba pendiente (nunca pagó nada): es el pago completo, no un saldo.
        $wasPending = $booking->payment_status === 'pending';

        try {
            $settled = $this->balance->settle($booking, 'culqi', $chargeId, (float) $link->amount, $link);
        } catch (\Throwable $e) {
            Log::error('gateway.settle_failed', ['booking' => $booking->reference, 'charge_id' => $chargeId, 'message' => $e->getMessage()]);
            $this->alertClosedBooking($booking, $chargeId, (float) $link->amount);

            return 'alerted';
        }

        if ($settled) {
            $this->balance->notifyBalancePaid($booking, $wasPending);
        }

        return $settled ? 'applied' : 'ignored';
    }

    private function completeStandalone(PaymentLink $link, string $chargeId): string
    {
        // Sin datos del comprador, o cobro viejo sin reserva (casi seguro la borraron antes de que
        // existiera la marca BOOKING_DELETED): no se crea otra por un aviso repetido.
        if (! $link->booking_id && (! $link->buyer_email || $link->paid_at?->lt(now()->subDays(self::AUTO_CREATE_DAYS)))) {
            $this->alertDeletedBooking($link, $chargeId);

            return 'alerted';
        }

        $locale = in_array($link->locale, config('app.supported_locales', ['es', 'en', 'pt']), true) ? $link->locale : 'es';

        try {
            $result = $this->linkBookings->createForPaidLink($link->id, $chargeId, [
                'customer_name' => $link->buyer_name ?: (string) $link->buyer_email,
                'customer_email' => (string) $link->buyer_email,
                'customer_phone' => $link->buyer_phone,
            ], $locale);
        } catch (\Throwable $e) {
            Log::error('gateway.link_booking_failed', ['payment_link_id' => $link->id, 'charge_id' => $chargeId, 'message' => $e->getMessage()]);
            $this->alertDeletedBooking($link, $chargeId);

            return 'alerted';
        }

        if (! $result['created']) {
            return 'ignored'; // si era un segundo cobro, createForPaidLink() ya avisó
        }

        // Fuera del lock (mismo criterio N-3 del flujo de PayPal).
        $this->notifier->send($result['bookings'], true, $result['customer']['customer_email']);

        return 'applied';
    }
}
