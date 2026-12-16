<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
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
        $this->paymentSeen = self::paymentFingerprint($this->getRecord()->fresh());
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

        return BookingResource::applyManualPaidAmounts($this->syncPendingBalance($data, $current), $this->record);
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
     * bruto y el saldo neto): se conserva como importe fijo. Las `partial` no se tocan: su saldo es un
     * acuerdo con el cliente sobre un adelanto ya cobrado.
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
     * Reconstruye el toggle "tour personalizado" al abrir una reserva:
     * si no tiene tour del catálogo (tour_id null), es un tour manual.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['use_custom_tour'] = empty($data['tour_id']);

        return $data;
    }
}
