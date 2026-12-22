<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use App\Services\BookingCreationService;
use App\Support\PaymentPlan;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

class EditBooking extends EditRecord
{
    protected static string $resource = BookingResource::class;

    /** Cobro tal como estaba al abrir el formulario (ver guardAgainstNewerPayment()). */
    #[Locked]
    public string $paymentSeen = '';

    /** "Adelanto pagado" marcado a mano con "Enviar ahora el link del saldo": se envía tras guardar. */
    private bool $sendBalanceLink = false;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->paymentSeen = self::paymentFingerprint($this->getRecord());
    }

    /** En transacción: la comprobación del cobro y el guardado ven la misma fila, bloqueada. */
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        DB::transaction(fn () => parent::save($shouldRedirect, $shouldSendSavedNotification));
    }

    protected function afterSave(): void
    {
        $saved = $this->getRecord()->fresh();

        if ($this->sendBalanceLink) {
            $this->sendBalanceLink = false;
            BookingResource::sendBalanceLinkAfterManualDeposit($saved);
        }
        $this->paymentSeen = self::paymentFingerprint($saved);

        // El guardado pudo cambiar el estado del pago (p. ej. Pagada -> falta una diferencia). Si el formulario
        // siguiera mostrando "Pagado", pulsar "Guardar" otra vez borraría la deuda como si se hubiera cobrado.
        foreach (['payment_status', 'amount_paid', 'balance_due'] as $field) {
            if (array_key_exists($field, $saved->getAttributes())) {
                $this->data[$field] = $saved->getAttributes()[$field];
            }
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $current = $this->guardAgainstNewerPayment();

        // Primero lo que el operador marcó a mano en el formulario ("Pagado"); después los cambios de total
        // de una reserva ya cobrada, que dejan sus propios montos y no deben pisarse.
        $this->sendBalanceLink = BookingResource::marksManualDeposit($data['payment_status'] ?? null, $current)
            && (bool) ($data['send_balance_link'] ?? false);
        $data = BookingResource::applyPaymentChoices($this->syncPendingBalance($data, $current), $current);
        $data = BookingResource::applyManualPaidAmounts($data, $this->record);

        return $this->syncPaidTotal($data, $current);
    }

    /**
     * El cliente (o un compañero) pudo pagar mientras este formulario estaba abierto: guardarlo pisaría
     * el cobro con los datos viejos. Si el cobro cambió, no se guarda nada y se explica qué hacer.
     */
    private function guardAgainstNewerPayment(): Booking
    {
        $current = Booking::query()->whereKey($this->getRecord()->getKey())->lockForUpdate()->firstOrFail();

        if (self::paymentFingerprint($current) === $this->paymentSeen) {
            return $current;
        }

        $label = match ($current->payment_status) {
            'paid' => 'PAGADA',
            'partial' => 'con el ADELANTO PAGADO',
            'refunded' => 'REEMBOLSADA',
            default => 'con otros datos de pago',
        };

        Notification::make()
            ->warning()
            ->persistent()
            ->title('No se guardó: esta reserva cambió mientras la tenías abierta')
            ->body("Ahora está {$label}. Para no borrar ese cambio, no guardamos nada. Recarga la página (F5), revisa los datos y vuelve a hacer tu cambio.")
            ->send();

        throw new Halt;
    }

    private static function paymentFingerprint(Booking $b): string
    {
        $a = $b->getAttributes();
        $money = fn (string $k) => isset($a[$k]) ? PaymentPlan::toCents($a[$k]) : null;

        return sha1(json_encode([
            $a['status'] ?? null, $a['payment_status'] ?? null, $a['payment_method'] ?? null, $a['payment_reference'] ?? null,
            $money('total_price'), $money('amount_paid'), $money('balance_due'),
        ]));
    }

    /**
     * Reserva pendiente con saldo guardado ("pagar después"): si el total cambia, lo que cobra su link
     * cambia lo mismo. La diferencia entre total y saldo era el cupón del checkout (allí el total queda
     * bruto y el saldo neto): se conserva como importe fijo. Las `partial` las resuelve syncPaidTotal().
     */
    private function syncPendingBalance(array $data, Booking $current): array
    {
        if (! BookingCreationService::hasPlanColumns() || $current->payment_status !== 'pending'
            || ($data['payment_status'] ?? 'pending') !== 'pending' || ! isset($data['total_price'])) {
            return $data;
        }

        $oldTotal = PaymentPlan::toCents($current->total_price);
        $newTotal = PaymentPlan::toCents($data['total_price']);
        $oldBalance = PaymentPlan::toCents($current->balance_due);
        $paid = PaymentPlan::toCents($current->amount_paid);

        if ($oldBalance <= 0 || $newTotal === $oldTotal) {
            return $data;
        }

        $coupon = max(0, $oldTotal - $paid - $oldBalance);
        $balance = max(0, $newTotal - $paid - $coupon);
        $data['balance_due'] = number_format(PaymentPlan::fromCents($balance), 2, '.', '');

        Notification::make()
            ->info()
            ->title('Por cobrar: US$'.number_format(PaymentPlan::fromCents($balance), 2))
            ->body('Cambiaste el total, así que actualizamos lo que falta cobrar'
                .($coupon > 0 ? ' (mantiene el descuento de US$'.number_format(PaymentPlan::fromCents($coupon), 2).' del cupón)' : '')
                .'. Si ya le enviaste un link de pago, envíale uno nuevo: el anterior dejó de funcionar.')
            ->send();

        return $data;
    }

    /**
     * Cambio de total en una reserva que YA cobró dinero (pagada o con adelanto):
     *
     *  - El total SUBE: queda registrada la diferencia por cobrar (payment_status = 'partial', balance_due =
     *    diferencia, price_increase_at = ahora). No se envía nada: el operador pulsa "Link de pago".
     *  - El total BAJA: no se devuelve nada solo ni se toca amount_paid; se avisa cuánto le corresponde al
     *    cliente. Si ya había una diferencia sin cobrar, esa diferencia baja (o se cierra) primero.
     *
     * Un adelanto con saldo abierto: el saldo sube o baja lo mismo que el total (decisión del 17-dic) y sigue
     * siendo un adelanto, sin price_increase_at, para que conserve su recordatorio automático.
     * Solo si el operador no cambió a mano el estado del pago en este mismo guardado. El saldo se mueve por la
     * DIFERENCIA de total (nuevo - anterior): así sirve igual con cupón, con adelanto del 50 % y con importes
     * antiguos sin amount_paid.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function syncPaidTotal(array $data, Booking $current): array
    {
        if (! BookingCreationService::hasPlanColumns() || ! isset($data['total_price'])) {
            return $data;
        }

        // La marca de "diferencia por una subida de precio" no sobrevive a un cambio manual del estado del pago.
        if (Booking::hasPriceIncreaseColumn() && ($current->getAttributes()['price_increase_at'] ?? null) !== null
            && ($data['payment_status'] ?? $current->payment_status) !== 'partial') {
            $data['price_increase_at'] = null;
        }

        $wasPaidMoney = in_array($current->payment_status, ['paid', 'partial'], true);
        $stateUntouched = ($data['payment_status'] ?? $current->payment_status) === $current->payment_status;
        $open = $current->status !== 'cancelled' && ($data['status'] ?? $current->status) !== 'cancelled';

        // Un cambio manual del estado del pago redefine lo cobrado: lo que había a favor deja de valer.
        if (! $stateUntouched && Booking::hasCustomerCreditColumn()) {
            $data['customer_credit'] = null;
        }

        if (! $wasPaidMoney || ! $stateUntouched || ! $open) {
            return $data;
        }

        $delta = PaymentPlan::toCents($data['total_price']) - PaymentPlan::toCents($current->total_price);

        if ($delta === 0) {
            return $data;
        }

        $usd = fn (int $cents): string => 'US$'.number_format(PaymentPlan::fromCents(abs($cents)), 2);
        $balance = PaymentPlan::toCents($current->balance_due);
        $credit = $current->customerCreditCents();
        $keepCredit = function (int $cents) use (&$data): void {
            if (Booking::hasCustomerCreditColumn()) {
                $data['customer_credit'] = number_format(PaymentPlan::fromCents($cents), 2, '.', '');
            }
        };

        $this->guardAgainstChargeInFlight($current);

        if ($current->payment_status === 'paid' || $balance <= 0) {
            if ($delta > 0) {
                // Dinero que el cliente ya tenía a favor (el total bajó antes por debajo de lo cobrado): cubre
                // primero la subida. Sin esto, bajar y volver a subir le cobraría dos veces lo mismo.
                $used = min($credit, $delta);
                $delta -= $used;

                if ($delta === 0) {
                    $keepCredit($credit - $used);

                    Notification::make()->warning()->persistent()
                        ->title('El cliente ya tenía pagado este total')
                        ->body('La reserva sigue Pagada: usamos '.$usd($used).' que el cliente tenía a favor. Si ya le habías devuelto ese dinero, cóbraselo aparte.')
                        ->send();

                    return $data;
                }

                if (! Booking::hasPriceIncreaseColumn()) {
                    Notification::make()->warning()->persistent()
                        ->title('El total subió, pero no pudimos registrar la diferencia')
                        ->body('Falta aplicar una actualización de la base de datos. Avisa al equipo técnico. Mientras tanto, la reserva sigue como Pagada: cobra la diferencia de '.$usd($delta).' a mano.')
                        ->send();

                    return $data;
                }

                $data['payment_status'] = 'partial';
                $data['balance_due'] = number_format(PaymentPlan::fromCents($delta), 2, '.', '');
                $data['price_increase_at'] = now();
                $keepCredit(0);

                Notification::make()->warning()->persistent()
                    ->title('Falta cobrar '.$usd($delta).' de esta reserva')
                    ->body('La reserva ya estaba pagada y el total subió. Quedó registrada la diferencia por cobrar.'.($used > 0 ? ' Ya descontamos '.$usd($used).' que tenía a favor; si se los habías devuelto, cóbralos aparte.' : '').' No le enviamos nada al cliente: cuando quieras cobrársela, usa "Link de pago" en la lista de reservas.')
                    ->send();

                return $data;
            }

            $keepCredit($credit - $delta);

            Notification::make()->warning()->persistent()
                ->title('El total bajó '.$usd($delta).': ese dinero le corresponde al cliente')
                ->body('La reserva ya estaba pagada. No devolvemos nada automáticamente ni cambiamos lo cobrado: si corresponde devolverle '.$usd($delta).', hazlo tú desde Culqi, PayPal o en efectivo.')
                ->send();

            return $data;
        }

        // Con saldo abierto (adelanto o diferencia anterior sin cobrar): el saldo se mueve lo mismo que el total.
        $newBalance = $balance + $delta;

        if ($newBalance > 0) {
            $data['balance_due'] = number_format(PaymentPlan::fromCents($newBalance), 2, '.', '');

            Notification::make()->info()
                ->title('Ahora falta cobrar '.$usd($newBalance))
                ->body('Cambiaste el total, así que actualizamos el saldo. Si ya le enviaste un link de pago, envíale uno nuevo: el anterior dejó de funcionar.')
                ->send();

            return $data;
        }

        // El nuevo total ya está cubierto con lo cobrado: la reserva queda pagada, sin inventar un cobro.
        $data['payment_status'] = 'paid';
        $data['balance_due'] = '0.00';
        if (Booking::hasPriceIncreaseColumn()) {
            $data['price_increase_at'] = null;
        }

        $keepCredit($credit - $newBalance);

        if ($newBalance < 0) {
            Notification::make()->warning()->persistent()
                ->title('Al cliente le corresponden '.$usd($newBalance).' a favor')
                ->body('El total bajó por debajo de lo que ya pagó. No devolvemos nada automáticamente ni cambiamos lo cobrado: si corresponde, devuélvele esa diferencia tú.')
                ->send();
        } else {
            Notification::make()->info()
                ->title('La reserva quedó pagada')
                ->body('El nuevo total es justo lo que el cliente ya pagó; no falta cobrar nada.')
                ->send();
        }

        return $data;
    }

    /**
     * No se cambia el total mientras el cliente está pagando o hay un cobro sin resolver: el cobro en curso
     * llevaría el importe viejo. Se explica qué hacer; no se guarda nada.
     */
    private function guardAgainstChargeInFlight(Booking $current): void
    {
        $verifying = PaymentLink::verifyingForBooking($current->id);
        $attempt = PaymentAttempt::available() && PaymentAttempt::query()
            ->where('booking_id', $current->id)
            ->whereIn('status', [...PaymentAttempt::OPEN, PaymentAttempt::AWAITING_3DS])
            ->exists();

        if (! $verifying && ! $attempt) {
            return;
        }

        Notification::make()->warning()->persistent()
            ->title('No se guardó: hay un cobro en curso de esta reserva')
            ->body($verifying
                ? 'El cliente intentó pagar y todavía no sabemos si se cobró. Resuélvelo en Links de pago > "Verificando cobro" y luego vuelve a cambiar el total.'
                : 'El cliente está pagando en este momento. Espera unos minutos, recarga la página (F5) y vuelve a cambiar el total.')
            ->send();

        throw new Halt;
    }

    /**
     * Reconstruye el toggle "tour personalizado" al abrir una reserva:
     * si no tiene tour del catálogo (tour_id null), es un tour manual.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['use_custom_tour'] = empty($data['tour_id']);

        return $data;
    }
}
