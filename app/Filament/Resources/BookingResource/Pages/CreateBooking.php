<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Exceptions\CartConversionException;
use App\Filament\Resources\AbandonedCartResource;
use App\Filament\Resources\BookingResource;
use App\Models\AbandonedCart;
use App\Services\AbandonedCartConversionService;
use App\Services\AbandonedCartService;
use App\Services\BookingNotifier;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;

class CreateBooking extends CreateRecord
{
    protected static string $resource = BookingResource::class;

    /**
     * Carrito abandonado del que viene esta reserva ("Convertir en reserva") y tour del carrito que se
     * convierte. Se fijan SOLO en mount() desde la URL y quedan bloqueados: la petición del formulario no
     * puede cambiarlos. Todo lo demás (extras, total) se vuelve a leer del carrito en el servidor.
     */
    #[Locked]
    public ?int $cartId = null;

    #[Locked]
    public ?string $cartRow = null;

    public function mount(): void
    {
        parent::mount();

        if (request()->query('cart') !== null) {
            $this->loadCartContext((int) request()->query('cart'), (string) request()->query('row', ''));
        }
    }

    /** Precarga el formulario con el carrito. Abrirlo NO cambia nada en la base de datos. */
    private function loadCartContext(int $cartId, string $rowKey): void
    {
        $service = app(AbandonedCartConversionService::class);
        $cart = AbandonedCart::query()->find($cartId);

        try {
            if (! $cart) {
                throw new CartConversionException('Ese carrito ya no existe.');
            }

            // Un carrito con un solo tour no necesita ?row=: se toma el único pendiente.
            if ($rowKey === '' && count($cart->pendingRows()) === 1) {
                $rowKey = (string) array_key_first($cart->pendingRows());
            }

            $prefill = $service->prefill($cart, $rowKey);
        } catch (CartConversionException $e) {
            $this->warnAndLeave($cart, $e->getMessage());

            return;
        }

        $this->cartId = $cart->id;
        $this->cartRow = $rowKey;
        $this->form->fill(array_merge($this->form->getRawState(), $prefill['state']));

        foreach ($prefill['notices'] as $n) {
            Notification::make()
                ->{$n['type'] === 'warning' ? 'warning' : 'info'}()
                ->title($n['title'])
                ->body($n['body'])
                ->persistent()
                ->send();
        }
    }

    /** Carrito ya convertido o inválido: se avisa y se ofrece abrir su reserva (o el carrito). */
    private function warnAndLeave(?AbandonedCart $cart, string $message): void
    {
        $booking = $cart?->booking_id ? \App\Models\Booking::query()->find($cart->booking_id) : null;

        $notification = Notification::make()->warning()->persistent()->title('No se puede convertir este carrito')->body($message);

        if ($booking) {
            $notification->actions([
                NotificationAction::make('open')->label('Abrir la reserva '.$booking->reference)->button()
                    ->url(BookingResource::getUrl('edit', ['record' => $booking])),
            ]);
        }

        $notification->send();

        $this->redirect($cart ? AbandonedCartResource::getUrl('view', ['record' => $cart]) : AbandonedCartResource::getUrl('index'));
    }

    /** "Crear y crear otra" no tiene sentido con un carrito: cada tour se convierte aparte. */
    protected function getCreateAnotherFormAction(): \Filament\Actions\Action
    {
        return parent::getCreateAnotherFormAction()->visible(fn (): bool => $this->cartId === null);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if ($this->cartId !== null) {
            $cart = AbandonedCart::query()->find($this->cartId);
            if ($cart) {
                $data = app(AbandonedCartConversionService::class)->serverSideFields($cart, (string) $this->cartRow, $data);
            }
        }

        $this->sendBalanceLink = BookingResource::marksManualDeposit($data['payment_status'] ?? null, null)
            && (bool) ($data['send_balance_link'] ?? false);

        return BookingResource::applyManualPaidAmounts(BookingResource::applyPaymentChoices($data));
    }

    /** "Adelanto pagado" marcado al crear con "Enviar ahora el link del saldo": se envía ya creada. */
    private bool $sendBalanceLink = false;


    /**
     * Reserva desde un carrito: se crea y se cierra el tour del carrito en UNA transacción, con el carrito
     * bloqueado. Si otro operador (o un doble clic) ya lo convirtió, no se crea nada y se le avisa.
     */
    protected function handleRecordCreation(array $data): Model
    {
        if ($this->cartId === null) {
            return parent::handleRecordCreation($data);
        }

        $service = app(AbandonedCartConversionService::class);

        try {
            return DB::transaction(function () use ($service, $data): Model {
                $cart = $service->lockConvertible($this->cartId, (string) $this->cartRow);
                $booking = parent::handleRecordCreation($data);
                $service->recordConversion($cart, (string) $this->cartRow, $booking);

                return $booking;
            });
        } catch (CartConversionException $e) {
            $this->warnAndHalt($e->getMessage());
        }
    }

    private function warnAndHalt(string $message): never
    {
        $cart = AbandonedCart::query()->find($this->cartId);
        $booking = $cart?->booking_id ? \App\Models\Booking::query()->find($cart->booking_id) : null;

        $notification = Notification::make()->warning()->persistent()
            ->title('No se creó la reserva: el carrito ya fue convertido')
            ->body($message.' Otra persona (o un doble clic) ya lo hizo, así que no se duplicó nada.');

        if ($booking) {
            $notification->actions([
                NotificationAction::make('open')->label('Abrir la reserva '.$booking->reference)->button()
                    ->url(BookingResource::getUrl('edit', ['record' => $booking])),
            ]);
        }

        $notification->send();

        throw new Halt;
    }

    /**
     * Tras crear la reserva desde el panel, envía el correo de confirmación
     * al cliente y la notificación al administrador (salvo que se haya
     * desmarcado "Enviar correos" en el formulario).
     */
    protected function afterCreate(): void
    {
        // cartId se conserva a propósito: un segundo envío del mismo formulario (doble clic) choca con el
        // carrito ya convertido en vez de crear otra reserva.
        $fromCart = $this->cartId !== null;

        if (($this->data['send_emails'] ?? true) === false) {
            // Sin correo de confirmación: si pidió enviar el link del saldo, va solo ese correo.
            if ($this->sendBalanceLink) {
                BookingResource::sendBalanceLinkAfterManualDeposit($this->record->fresh());
            }

            return;
        }

        // Adelanto marcado a mano + "Enviar el link del saldo": el link se crea antes del correo de confirmación,
        // que así trae el botón "Pagar saldo" (un solo correo). Nunca lanza.
        if ($this->sendBalanceLink && $this->record->hasPendingBalance()) {
            try {
                app(\App\Services\BalancePaymentService::class)->createLink($this->record, auth()->id(), false);
            } catch (\Throwable $e) {
                Notification::make()->warning()->persistent()->title('No se pudo crear el link del saldo')->body($e->getMessage())->send();
            }
        }

        try {
            $paid = in_array($this->record->payment_status, ['paid', 'partial'], true)
                || ($this->record->status === 'confirmed');

            // Reserva sin pagar: su link de pago sale en los correos (nunca lanza).
            app(\App\Services\BalancePaymentService::class)->ensureLinks([$this->record]);

            app(BookingNotifier::class)->send(
                collect([$this->record]),
                $paid,
                $this->record->customer_email,
            );

            // Cierra cualquier carrito abandonado activo de este cliente. Si la reserva viene de un carrito
            // concreto NO se hace: ese carrito ya se actualizó (un carrito con varios tours sigue activo
            // hasta convertir todos) y no se deben cerrar otros del mismo correo.
            if ($this->record->customer_email && ! $fromCart) {
                app(AbandonedCartService::class)
                    ->markConverted(null, $this->record->customer_email);
            }
        } catch (\Throwable $e) {
            Log::warning('admin.create_booking.notify_failed', [
                'reference' => $this->record->reference ?? null,
                'message'   => $e->getMessage(),
            ]);
        }
    }
}
