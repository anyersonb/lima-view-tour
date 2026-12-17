<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AbandonedCartResource\Pages;
use App\Mail\AbandonedCartReminder;
use App\Models\AbandonedCart;
use App\Models\Booking;
use App\Models\Tour;
use App\Services\AbandonedCartConversionService;
use App\Support\BookingCalendar;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section as InfolistSection;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;

class AbandonedCartResource extends Resource
{
    protected static ?string $model = AbandonedCart::class;

    protected static ?string $navigationIcon = 'heroicon-o-archive-box-x-mark';

    protected static ?string $navigationGroup = 'Marketing';

    protected static ?string $navigationLabel = 'Carritos abandonados';

    protected static ?string $modelLabel = 'Carrito abandonado';

    protected static ?string $pluralModelLabel = 'Carritos abandonados';

    protected static ?int $navigationSort = 9;

    public static function getNavigationBadge(): ?string
    {
        // Defensa: si la tabla aún no existe (migración pendiente en prod)
        // no romper el panel entero con la consulta del badge.
        if (! Schema::hasTable('abandoned_carts')) {
            return null;
        }

        return static::getModel()::where('status', 'active')
            ->whereNotNull('email')
            ->count() ?: null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return Schema::hasTable('abandoned_carts');
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** Con reserva ya creada, los cambios se hacen en la reserva, no en el carrito. */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof AbandonedCart && $record->canConvert() && parent::canEdit($record);
    }

    /** Pantalla "Editar". El guardado y las validaciones de fondo están en App\Services\AbandonedCartEditor. */
    public static function form(Form $form): Form
    {
        $tour = fn (Forms\Get $get): ?Tour => $get('tour_id') ? Tour::query()->find($get('tour_id')) : null;

        return $form->schema([
            Forms\Components\Section::make('Contacto')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')->label('Nombre')->maxLength(255),
                    Forms\Components\TextInput::make('email')->label('Correo')->email()->maxLength(255)
                        ->helperText('A este correo llegan los recordatorios del carrito.'),
                    Forms\Components\TextInput::make('phone')->label('Teléfono')->tel()->maxLength(255)
                        ->helperText('Con código de país si no es de Perú.'),
                    Forms\Components\Select::make('locale')->label('Idioma del cliente')
                        ->options(['es' => 'Español', 'en' => 'Inglés', 'pt' => 'Portugués'])
                        ->required()->native(false)->selectablePlaceholder(false),
                ]),

            Forms\Components\Section::make('Tours en el carrito')
                ->description('Guardar no envía correos ni crea reservas. El cliente verá estos cambios si abre su enlace de recuperación. El precio sale del catálogo: para dar un descuento, hazlo al convertir en reserva. Los tours que ya tienen reserva no aparecen aquí.')
                ->schema([
                    Forms\Components\Repeater::make('rows')
                        ->hiddenLabel()
                        ->addActionLabel('Agregar tour')
                        ->reorderable(false)
                        ->minItems(1)
                        ->maxItems(20)
                        ->columns(4)
                        ->schema([
                            Forms\Components\Hidden::make('key'),
                            Forms\Components\Hidden::make('missing_tour'),
                            Forms\Components\Select::make('tour_id')
                                ->label('Tour')
                                ->options(fn (): array => Tour::query()->orderBy('title_es')->get(['id', 'title_es', 'price'])
                                    ->mapWithKeys(fn (Tour $t): array => [$t->id => $t->title_es.' — US$'.number_format((float) $t->price, 2)])->all())
                                ->searchable()
                                ->live()
                                ->afterStateUpdated(fn (Forms\Set $set) => $set('departure_slot', null))
                                ->required(fn (Forms\Get $get): bool => blank($get('missing_tour')))
                                ->helperText(fn (Forms\Get $get): ?string => filled($get('missing_tour'))
                                    ? '«'.$get('missing_tour').'» ya no está en el catálogo. Déjalo vacío para conservarlo o elige otro.'
                                    : null)
                                ->columnSpanFull(),
                            Forms\Components\DatePicker::make('travel_date')->label('Fecha del tour')->required()->native(false)->displayFormat('d/m/Y'),
                            Forms\Components\Select::make('departure_slot')
                                ->label('Horario de salida')
                                ->options(fn (Forms\Get $get): array => collect(BookingCalendar::slots($tour($get)))
                                    ->mapWithKeys(fn (string $t): array => [$t => BookingCalendar::timeLabel($t, 'es')])->all())
                                ->visible(fn (Forms\Get $get): bool => BookingCalendar::hasMultipleSlots($tour($get)))
                                ->required()
                                ->native(false),
                            Forms\Components\TextInput::make('adults')->label('Adultos')->integer()->minValue(1)->maxValue(20)->default(1)->required(),
                            Forms\Components\TextInput::make('children')->label('Niños')->integer()->minValue(0)->maxValue(19)->default(0)->required(),
                        ]),
                ]),
        ]);
    }

    /**
     * Vista de detalle (página View): todo lo necesario para contactar y
     * entender el carrito en una sola pantalla, sin volcar el JSON crudo.
     */
    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                InfolistSection::make('Contacto')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')
                            ->label('Nombre')
                            ->placeholder('(sin nombre)'),
                        TextEntry::make('email')
                            ->label('Correo')
                            ->placeholder('(sin correo)')
                            ->copyable()
                            ->copyMessage('Correo copiado')
                            ->url(fn (AbandonedCart $record): ?string => $record->mailto_url)
                            ->color(fn (AbandonedCart $record) => $record->mailto_url ? 'primary' : null),
                        TextEntry::make('phone')
                            ->label('Teléfono')
                            ->placeholder('(sin teléfono)')
                            ->copyable()
                            ->copyMessage('Teléfono copiado')
                            ->url(fn (AbandonedCart $record): ?string => $record->whatsapp_url)
                            ->openUrlInNewTab()
                            ->color(fn (AbandonedCart $record) => $record->whatsapp_url ? 'success' : null)
                            ->helperText(fn (AbandonedCart $record) => $record->whatsapp_url ? 'Clic para abrir WhatsApp' : null),
                        TextEntry::make('locale')
                            ->label('Idioma en que navegaba')
                            ->formatStateUsing(fn (string $state) => match ($state) {
                                'en' => 'Inglés',
                                'pt' => 'Portugués',
                                default => 'Español',
                            }),
                        TextEntry::make('customer_id')
                            ->label('Cliente registrado')
                            ->formatStateUsing(fn (?int $state) => $state ? 'Sí' : 'No (invitado)')
                            ->badge()
                            ->color(fn (?int $state) => $state ? 'success' : 'gray'),
                        TextEntry::make('recovery_url')
                            ->label('Enlace de recuperación')
                            ->placeholder('—')
                            ->copyable()
                            ->copyMessage('Enlace copiado')
                            ->url(fn (AbandonedCart $record): ?string => $record->recovery_url)
                            ->openUrlInNewTab(),
                    ]),

                InfolistSection::make('Cliente registrado')
                    ->description('Datos de su perfil de cliente — puede tener teléfono aunque el carrito no lo haya capturado.')
                    ->columns(3)
                    ->visible(fn (AbandonedCart $record) => $record->customer_id !== null)
                    ->schema([
                        TextEntry::make('customer.name')->label('Nombre (perfil)')->placeholder('—'),
                        TextEntry::make('customer.email')->label('Correo (perfil)')->placeholder('—'),
                        TextEntry::make('customer.phone')
                            ->label('Teléfono (perfil)')
                            ->placeholder('—')
                            ->copyable(),
                    ]),

                InfolistSection::make('Estado del carrito')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('status')
                            ->label('Estado')
                            ->badge()
                            ->formatStateUsing(fn (string $state) => match ($state) {
                                'active' => 'Activo',
                                'converted' => 'Convertido',
                                'expired' => 'Caducado',
                                default => $state,
                            })
                            ->color(fn (string $state) => match ($state) {
                                'converted' => 'success',
                                'expired' => 'gray',
                                default => 'warning',
                            }),
                        TextEntry::make('subtotal')->label('Subtotal')->money('USD'),
                        TextEntry::make('total')->label('Total')->money('USD'),
                        TextEntry::make('coupon_code')->label('Cupón usado')->placeholder('—'),
                        TextEntry::make('reminders_sent')->label('Recordatorios enviados'),
                        TextEntry::make('last_activity_at')->label('Última actividad')->dateTime('d/m/Y H:i', BookingCalendar::timezone()),
                        TextEntry::make('last_reminder_at')->label('Último recordatorio')->dateTime('d/m/Y H:i', BookingCalendar::timezone())->placeholder('—'),
                        TextEntry::make('converted_at')->label('Convertido el')->dateTime('d/m/Y H:i', BookingCalendar::timezone())->placeholder('—'),
                        TextEntry::make('converted_via')
                            ->label('Cómo se cerró')
                            ->visible(fn (AbandonedCart $record) => AbandonedCart::hasConversionColumns() && $record->isConverted())
                            ->formatStateUsing(fn (?string $state, AbandonedCart $record) => match ($state) {
                                'panel' => 'Se convirtió en reserva desde el panel',
                                'manual_sale' => $record->canConvert()
                                    ? 'Marcado como vendido a mano. Falta crear la reserva: usa "Convertir en reserva".'
                                    : 'Marcado como vendido a mano',
                                default => 'Por la web (el cliente compró)',
                            })
                            ->placeholder('—'),
                        TextEntry::make('booking.reference')
                            ->label('Reserva enlazada')
                            ->visible(fn () => AbandonedCart::hasConversionColumns())
                            // Un carrito con varios tours tiene una reserva por tour: se listan todas.
                            ->state(fn (AbandonedCart $record): ?HtmlString => static::linkedBookingsHtml($record))
                            ->placeholder('—'),
                        TextEntry::make('tours_with_booking')
                            ->label('Tours con reserva')
                            ->visible(fn (AbandonedCart $record) => AbandonedCart::hasConversionColumns() && ($record->converted_via !== 'manual_sale' || $record->canConvert()))
                            ->state(fn (AbandonedCart $record): string => count($record->convertedRows()).' de '.count($record->rows())),
                    ]),

                InfolistSection::make('Tours en el carrito')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('title_snapshot')->label('Tour')->columnSpan(2),
                                TextEntry::make('travel_date')->label('Fecha')
                                    ->formatStateUsing(fn (?string $state) => $state ? Carbon::parse($state)->format('d/m/Y') : '—'),
                                TextEntry::make('adults')->label('Adultos'),
                                TextEntry::make('children')->label('Niños'),
                                TextEntry::make('unit_price')->label('Precio unit.')->money('USD'),
                                TextEntry::make('subtotal')->label('Subtotal')->money('USD'),
                                TextEntry::make('extras')
                                    ->label('Extras (incluidos en el subtotal)')
                                    ->columnSpanFull()
                                    // Cada extra es un array con datos anidados: se pasa a texto antes de que Filament lo recorra.
                                    ->state(fn (TextEntry $component, AbandonedCart $record): array => collect((array) data_get($record, $component->getStatePath()))
                                        ->filter(fn ($e): bool => is_array($e))
                                        ->map(fn (array $e): string => ($e['name'] ?? 'Extra').' · US$'.number_format((float) ($e['total'] ?? 0), 2))
                                        ->values()->all())
                                    ->visible(fn ($state): bool => filled($state))
                                    ->listWithLineBreaks(),
                            ])
                            ->columns(7),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer:id,name,email,phone')
                ->when(AbandonedCart::hasConversionColumns(), fn (Builder $q) => $q->with('booking:id,reference')))
            ->defaultSort('last_activity_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->placeholder('(sin nombre)'),
                Tables\Columns\TextColumn::make('email')
                    ->label('Correo')
                    ->searchable()
                    ->placeholder('(sin correo)')
                    ->url(fn (AbandonedCart $r) => $r->mailto_url)
                    ->icon('heroicon-o-envelope'),
                Tables\Columns\TextColumn::make('phone')
                    ->label('Teléfono')
                    ->searchable()
                    ->getStateUsing(fn (AbandonedCart $r) => $r->effective_phone)
                    ->placeholder('(sin teléfono)')
                    ->description(fn (AbandonedCart $r) => (! $r->phone && $r->customer?->phone) ? 'Del perfil del cliente' : null),
                Tables\Columns\TextColumn::make('items_count')
                    ->label('Personas')
                    ->badge(),
                Tables\Columns\TextColumn::make('total')
                    ->label('Total')
                    ->money('USD')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'active' => 'Activo',
                        'converted' => 'Convertido',
                        'expired' => 'Caducado',
                        default => $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'converted' => 'success',
                        'expired' => 'gray',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('reminders_sent')
                    ->label('Recordatorios')
                    ->badge(),
                Tables\Columns\TextColumn::make('locale')
                    ->label('Idioma')
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'en' => 'Inglés',
                        'pt' => 'Portugués',
                        default => 'Español',
                    })
                    ->toggleable(),
                Tables\Columns\TextColumn::make('last_activity_at')
                    ->label('Última actividad')
                    ->dateTime('d/m/Y H:i', BookingCalendar::timezone())
                    ->sortable(),
                Tables\Columns\TextColumn::make('last_reminder_at')
                    ->label('Último recordatorio')
                    ->dateTime('d/m/Y H:i', BookingCalendar::timezone())
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Estado')
                    ->options([
                        'active' => 'Activo',
                        'converted' => 'Convertido',
                        'expired' => 'Caducado',
                    ]),
                Tables\Filters\TernaryFilter::make('has_phone')
                    ->label('Teléfono')
                    ->trueLabel('Con teléfono')
                    ->falseLabel('Sin teléfono')
                    ->placeholder('Todos')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('phone'),
                        false: fn (Builder $q) => $q->whereNull('phone'),
                    ),
                Tables\Filters\TernaryFilter::make('has_email')
                    ->label('Correo')
                    ->trueLabel('Con correo')
                    ->falseLabel('Sin correo')
                    ->placeholder('Todos')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('email'),
                        false: fn (Builder $q) => $q->whereNull('email'),
                    ),
                Tables\Filters\TernaryFilter::make('has_reminders')
                    ->label('Recordatorios')
                    ->trueLabel('Ya se le envió alguno')
                    ->falseLabel('Ninguno enviado')
                    ->placeholder('Todos')
                    ->queries(
                        true: fn (Builder $q) => $q->where('reminders_sent', '>', 0),
                        false: fn (Builder $q) => $q->where('reminders_sent', 0),
                    ),
                Tables\Filters\Filter::make('last_activity_range')
                    ->label('Última actividad')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Desde'),
                        Forms\Components\DatePicker::make('until')->label('Hasta'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('last_activity_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('last_activity_at', '<=', $date));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['from'] ?? null) {
                            $indicators[] = 'Desde '.Carbon::parse($data['from'])->format('d/m/Y');
                        }
                        if ($data['until'] ?? null) {
                            $indicators[] = 'Hasta '.Carbon::parse($data['until'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),
                Tables\Filters\Filter::make('total_range')
                    ->label('Monto del carrito')
                    ->form([
                        Forms\Components\TextInput::make('min')->label('Mínimo')->numeric()->prefix('$'),
                        Forms\Components\TextInput::make('max')->label('Máximo')->numeric()->prefix('$'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['min'] ?? null, fn (Builder $q, $min) => $q->where('total', '>=', $min))
                            ->when($data['max'] ?? null, fn (Builder $q, $max) => $q->where('total', '<=', $max));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['min'] ?? null) {
                            $indicators[] = 'Desde $'.$data['min'];
                        }
                        if ($data['max'] ?? null) {
                            $indicators[] = 'Hasta $'.$data['max'];
                        }

                        return $indicators;
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('whatsapp')
                    ->label('WhatsApp')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('success')
                    ->url(fn (AbandonedCart $r) => $r->whatsapp_url)
                    ->openUrlInNewTab()
                    ->visible(fn (AbandonedCart $r) => filled($r->whatsapp_url)),
                Tables\Actions\Action::make('call')
                    ->label('Llamar')
                    ->icon('heroicon-o-phone')
                    ->url(fn (AbandonedCart $r) => $r->tel_url)
                    ->visible(fn (AbandonedCart $r) => filled($r->tel_url)),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                ...static::conversionActions(Tables\Actions\Action::class),
                Tables\Actions\Action::make('resend')
                    ->label('Reenviar recordatorio')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (AbandonedCart $r) => $r->isRecoverable() && ! static::hasStartedConversion($r))
                    ->action(function (AbandonedCart $r) {
                        $next = min($r->reminders_sent + 1, 2);
                        Mail::to($r->email)->send(new AbandonedCartReminder($r, $next));
                        $r->forceFill([
                            'reminders_sent' => $next,
                            'last_reminder_at' => now(),
                        ])->save();

                        \Filament\Notifications\Notification::make()
                            ->title('Recordatorio enviado a '.$r->email)
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** ¿Ya se convirtió algún tour de este carrito? Entonces no se le mandan más recordatorios. */
    public static function hasStartedConversion(AbandonedCart $cart): bool
    {
        return AbandonedCart::hasConversionColumns() && $cart->convertedRows() !== [];
    }

    /** Pantalla "Nueva reserva" con los datos de ese tour del carrito. Solo lleva ids: todo se lee del servidor. */
    public static function convertUrl(AbandonedCart $cart, ?string $rowKey): ?string
    {
        if ($rowKey === null || $rowKey === '') {
            return null;
        }

        return BookingResource::getUrl('create', ['cart' => $cart->getKey(), 'row' => $rowKey]);
    }

    /**
     * "Convertir en reserva", "Ver reserva" y "Cerrar sin crear reserva": las mismas en la tabla y en la vista.
     *
     * @param  class-string<\Filament\Actions\Action|Tables\Actions\Action>  $actionClass
     * @return list<\Filament\Actions\Action|Tables\Actions\Action>
     */
    public static function conversionActions(string $actionClass): array
    {
        $open = fn (AbandonedCart $r): bool => $r->canConvert();

        return [
            // Un solo tour pendiente: va directo al formulario.
            $actionClass::make('convert')
                ->label('Convertir en reserva')
                ->icon('heroicon-o-ticket')
                ->color('primary')
                ->visible(fn (AbandonedCart $record): bool => $open($record) && count($record->pendingRows()) === 1)
                ->url(fn (AbandonedCart $record): ?string => static::convertUrl($record, array_key_first($record->pendingRows()))),

            // Varios tours: se elige cuál (se convierten de a uno; el carrito sigue activo hasta terminar).
            $actionClass::make('convertPick')
                ->label('Convertir en reserva')
                ->icon('heroicon-o-ticket')
                ->color('primary')
                ->visible(fn (AbandonedCart $record): bool => $open($record) && count($record->pendingRows()) > 1)
                ->modalHeading('¿Qué tour quieres convertir en reserva?')
                ->modalDescription('Este carrito tiene varios tours. Se convierten de uno en uno: repite este paso hasta que todos tengan su reserva.')
                ->modalSubmitActionLabel('Abrir la reserva')
                ->form(fn (AbandonedCart $record): array => [
                    Forms\Components\Select::make('row')
                        ->label('Tour del carrito')
                        ->options(collect($record->pendingRows())->map(fn (array $i): string => ($i['title_snapshot'] ?? 'Tour')
                            .(! empty($i['travel_date']) ? ' · '.Carbon::parse($i['travel_date'])->format('d/m/Y') : '')
                            .' · '.((int) ($i['adults'] ?? 0) + (int) ($i['children'] ?? 0)).' persona(s)')->all())
                        ->required()
                        ->native(false),
                ])
                ->action(function (array $data, AbandonedCart $record, $livewire): void {
                    try {
                        app(AbandonedCartConversionService::class)->assertConvertible($record, (string) ($data['row'] ?? ''));
                    } catch (\App\Exceptions\CartConversionException $e) {
                        \Filament\Notifications\Notification::make()->warning()->title('No se puede convertir')->body($e->getMessage())->send();

                        return;
                    }

                    $livewire->redirect(static::convertUrl($record, (string) $data['row']));
                }),

            // Carrito ya cerrado con una reserva enlazada.
            $actionClass::make('viewBooking')
                ->label('Ver reserva')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('success')
                ->visible(fn (AbandonedCart $record): bool => AbandonedCart::hasConversionColumns() && $record->booking !== null)
                ->url(fn (AbandonedCart $record): ?string => $record->booking ? BookingResource::getUrl('edit', ['record' => $record->booking]) : null),

            // Venta cerrada por otra vía (WhatsApp, oficina...): cierra el carrito sin crear reserva ni cobro.
            $actionClass::make('markSold')
                ->label('Cerrar sin crear reserva')
                ->icon('heroicon-o-check-badge')
                ->color('gray')
                ->visible(fn (AbandonedCart $record): bool => ! $record->isConverted())
                ->requiresConfirmation()
                ->modalHeading('Cerrar el carrito SIN crear la reserva')
                ->modalDescription('Esta venta NO va a aparecer en Reservas. Si quieres que pase a Reservas con los datos del cliente, cancela y usa "Convertir en reserva". Usa esta opción solo si la reserva ya está cargada o no hace falta: el carrito se cierra y deja de recibir recordatorios.')
                ->modalSubmitActionLabel('Sí, cerrar sin reserva')
                ->form([
                    Forms\Components\Select::make('booking_id')
                        ->label('Reserva que ya existe (opcional)')
                        ->helperText('Si ya cargaste la reserva, búscala por referencia, nombre o correo para enlazarla. Si no, déjalo vacío.')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => static::searchBookings($search))
                        ->getOptionLabelUsing(fn ($value): ?string => ($b = Booking::query()->find($value)) ? static::bookingLabel($b) : null),
                ])
                ->action(function (array $data, AbandonedCart $record): void {
                    try {
                        $done = app(AbandonedCartConversionService::class)
                            ->markSold($record->getKey(), filled($data['booking_id'] ?? null) ? (int) $data['booking_id'] : null);
                    } catch (\App\Exceptions\CartConversionException $e) {
                        \Filament\Notifications\Notification::make()->danger()->title('No se pudo marcar')->body($e->getMessage())->send();

                        return;
                    }

                    $record->refresh(); // que la pantalla muestre ya "Convertido"

                    $done
                        ? \Filament\Notifications\Notification::make()->success()->title('Carrito cerrado')->body($record->canConvert() ? 'No se creó ninguna reserva. Si la necesitas, usa "Convertir en reserva" en este mismo carrito.' : 'No se creó ninguna reserva ni cobro nuevo.')->send()
                        : \Filament\Notifications\Notification::make()->warning()->title('Este carrito ya estaba convertido')->body('No cambiamos nada.')->send();
                }),
        ];
    }

    private static function linkedBookingsHtml(AbandonedCart $cart): ?HtmlString
    {
        $ids = array_filter([$cart->booking_id, ...array_values($cart->convertedRows())]);
        $links = Booking::query()->whereIn('id', $ids)->orderBy('id')->get()
            ->map(fn (Booking $b): string => '<a class="text-primary-600 underline" href="'.e(BookingResource::getUrl('edit', ['record' => $b])).'">'.e($b->reference).'</a>');

        return $links->isEmpty() ? null : new HtmlString($links->implode('<br>'));
    }

    /** @return array<int|string, string> */
    public static function searchBookings(string $search): array
    {
        $term = trim(str_replace(['%', '_'], ['\%', '\_'], $search));

        if (mb_strlen($term) < 2) {
            return [];
        }

        return Booking::query()
            ->where(fn (Builder $q) => $q
                ->where('reference', 'like', "%{$term}%")
                ->orWhere('customer_name', 'like', "%{$term}%")
                ->orWhere('customer_email', 'like', "%{$term}%"))
            ->latest('id')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (Booking $b): array => [$b->id => static::bookingLabel($b)])
            ->all();
    }

    public static function bookingLabel(Booking $b): string
    {
        return $b->reference.' · '.$b->customer_name.' · '.($b->travel_date?->format('d/m/Y') ?? 'sin fecha');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAbandonedCarts::route('/'),
            'view' => Pages\ViewAbandonedCart::route('/{record}'),
            'edit' => Pages\EditAbandonedCart::route('/{record}/edit'),
        ];
    }
}
