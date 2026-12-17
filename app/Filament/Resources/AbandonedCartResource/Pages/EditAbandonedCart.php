<?php

namespace App\Filament\Resources\AbandonedCartResource\Pages;

use App\Exceptions\CartConversionException;
use App\Filament\Resources\AbandonedCartResource;
use App\Models\AbandonedCart;
use App\Services\AbandonedCartEditor;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class EditAbandonedCart extends EditRecord
{
    protected static string $resource = AbandonedCartResource::class;

    /** Cómo estaba el carrito al abrir la pantalla (ver AbandonedCartEditor::fingerprint). */
    #[Locked]
    public string $fingerprint = '';

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var AbandonedCart $record */
        $record = $this->record;
        $editor = app(AbandonedCartEditor::class);
        $this->fingerprint = $editor->fingerprint($record);

        return [
            'name' => $record->name,
            'email' => $record->email,
            'phone' => $record->phone,
            'locale' => $record->locale,
            'rows' => $editor->formRows($record),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(AbandonedCartEditor::class)->save($record->getKey(), $data, $this->fingerprint);
        } catch (CartConversionException $e) {
            Notification::make()->danger()->persistent()->title('No se guardó el carrito')->body($e->getMessage())->send();

            throw new Halt;
        }
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Carrito actualizado';
    }

    protected function getRedirectUrl(): string
    {
        return AbandonedCartResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()->label('Volver al carrito'),
        ];
    }
}
