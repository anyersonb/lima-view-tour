<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BookingResource\Pages;
use App\Models\Booking;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BookingResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $navigationGroup = 'Marketing';

    protected static ?string $navigationLabel = 'Reservas';

    protected static ?string $modelLabel = 'Reserva';

    protected static ?string $pluralModelLabel = 'Reservas';

    protected static ?int $navigationSort = 8;

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::where('status', 'pending')->count() ?: null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return [
            'pending' => 'Pendiente',
            'confirmed' => 'Confirmada',
            'cancelled' => 'Cancelada',
            'completed' => 'Completada',
        ];
    }

    /** @return array<string, string> */
    public static function paymentStatusOptions(): array
    {
        return [
            'pending' => 'Sin pagar',
            'partial' => 'Adelanto pagado (falta el saldo)',
            'paid' => 'Pagado',
            'refunded' => 'Reembolsado',
        ];
    }

    /** @return array<string, string> */
    public static function paymentMethodOptions(): array
    {
        return [
            'pay_later' => 'Pagar luego',
            'paypal' => 'PayPal',
            'card' => 'Pago con tarjeta',
            'culqi' => 'Culqi (tarjeta)',
            'payment_link' => 'Link de pago',
            'cash' => 'Efectivo',
            'transfer' => 'Transferencia',
        ];
    }

    /** Envía el link del saldo tras marcar un adelanto a mano. Nunca lanza: avisa en el panel qué pasó. */
    public static function sendBalanceLinkAfterManualDeposit(Booking $booking): void
    {
        if (! $booking->hasPendingBalance()) {
            return;
        }

        try {
            app(\App\Services\BalancePaymentService::class)->createLink($booking, auth()->id(), true);
            \Filament\Notifications\Notification::make()->success()
                ->title('Link del saldo enviado')
                ->body('Le enviamos al cliente el link para pagar US$'.number_format((float) $booking->balance_due, 2).'.')
                ->send();
        } catch (\App\Exceptions\BalanceLinkException $e) {
            \Filament\Notifications\Notification::make()->warning()->persistent()
                ->title('Guardado, pero no se envió el link del saldo')->body($e->getMessage())->send();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('booking.manual_deposit.link_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
            \Filament\Notifications\Notification::make()->warning()->persistent()
                ->title('Guardado, pero no se pudo enviar el correo')
                ->body('Puedes reenviarlo con el botón "Link de pago" de la lista de reservas.')->send();
        }
    }

    /** ¿El formulario está marcando a mano un adelanto en una reserva que todavía no tenía uno? */
    public static function marksManualDeposit(?string $paymentStatus, ?Booking $record): bool
    {
        return $paymentStatus === 'partial' && \App\Services\BookingCreationService::hasPlanColumns()
            && ($record === null || $record->payment_status === 'pending');
    }

    /**
     * Opciones de cobro del formulario que no son columnas (22-dic, pedido de Leo):
     * - link_charge (reserva pendiente): el link cobra el total o un adelanto del 50 % (requested_deposit).
     * - manual_deposit (pendiente -> "Adelanto pagado"): lo cobrado queda en amount_paid y el resto como
     *   saldo, para que el link del saldo y su recordatorio funcionen.
     * Quita del array las claves que no son columnas (también send_balance_link, que lee la página).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyPaymentChoices(array $data, ?Booking $record = null): array
    {
        $linkCharge = $data['link_charge'] ?? null;
        $deposit = $data['manual_deposit'] ?? null;
        unset($data['link_charge'], $data['manual_deposit'], $data['send_balance_link']);

        $status = $data['payment_status'] ?? $record?->payment_status;
        $total = \App\Support\PaymentPlan::toCents($data['total_price'] ?? $record?->total_price ?? 0);
        $money = fn (int $cents): string => number_format(\App\Support\PaymentPlan::fromCents($cents), 2, '.', '');

        if (Booking::hasRequestedDepositColumn()) {
            // 50 % de lo que se debe (con un cupón del checkout, el saldo neto; si no, el total).
            $owed = (new Booking)->forceFill([
                'payment_status' => 'pending',
                'total_price' => $data['total_price'] ?? $record?->total_price ?? 0,
                'amount_paid' => $record?->amount_paid ?? 0,
                'balance_due' => $data['balance_due'] ?? $record?->balance_due ?? 0,
            ])->pendingFullCents();
            $data['requested_deposit'] = $status === 'pending' && $linkCharge === 'deposit' && $owed > 0
                ? $money(intdiv($owed * \App\Support\PaymentPlan::DEPOSIT_PERCENT + 99, 100))
                : null;
        }

        if (self::marksManualDeposit($status, $record) && $deposit !== null && $deposit !== '') {
            $paid = min($total, \App\Support\PaymentPlan::toCents($deposit));
            $data['amount_paid'] = $money($paid);
            $data['balance_due'] = $money($total - $paid);
        }

        return $data;
    }

    /**
     * Marcar "Pagado" a mano en el formulario del admin (crear o editar) debe dejar los montos
     * coherentes: pagado = total, saldo = 0 (y saldo pagado hoy si venía de un adelanto).
     * Solo el formulario: los caminos automáticos (Culqi/PayPal/webhook/saldo) ya fijan sus montos.
     * Pasar a otro estado no inventa montos.
     *
     * @param  array<string, mixed>  $data  datos del formulario
     * @return array<string, mixed>
     */
    public static function applyManualPaidAmounts(array $data, ?Booking $record = null): array
    {
        if (! \App\Services\BookingCreationService::hasPlanColumns() || ($data['payment_status'] ?? null) !== 'paid') {
            return $data;
        }

        $wasPaid = $record && $record->payment_status === 'paid' && (float) $record->balance_due <= 0;
        if ($wasPaid) {
            return $data;
        }

        $total = (float) ($data['total_price'] ?? $record?->total_price ?? 0);
        $data['amount_paid'] = number_format($total, 2, '.', '');
        $data['balance_due'] = '0.00';
        if ($record && $record->payment_status === 'partial' && $record->balance_paid_at === null) {
            $data['balance_paid_at'] = now();
        }

        return $data;
    }

    /** Línea de tiempo legible (todo valor va escapado con e()). */
    public static function timelineHtml(Booking $b): \Illuminate\Support\HtmlString
    {
        $tz = \App\Support\BookingCalendar::timezone();
        $fmt = fn ($d): string => $d->copy()->timezone($tz)->format('d/m/Y H:i');
        $steps = [];
        $steps[] = ['Reservó el', $b->created_at ? $fmt($b->created_at) : '—', false];
        // Sin la columna (código antes de migrar) no se inventa "Sin pago aún": se omite el paso.
        if (Booking::hasPaidAtColumn()) {
            $paidAt = $b->paid_at;
            $paidLabel = $b->payment_status === 'partial' ? 'Pagó el adelanto el' : 'Pagó el';
            $steps[] = $paidAt ? [$paidLabel, $fmt($paidAt), false] : ['Pagó el', 'Sin pago aún', true];
        }
        if ($b->balance_paid_at) {
            $steps[] = ['Saldo pagado el', $fmt($b->balance_paid_at), false];
        }
        $steps[] = ['Fecha del tour', $b->travel_date ? $b->travel_date->format('d/m/Y') : '—', false];

        $html = '<ol style="display:flex;flex-wrap:wrap;gap:.5rem 1.5rem;margin:0;padding:0;list-style:none">';
        foreach ($steps as $i => [$label, $value, $warn]) {
            $color = $warn ? 'color:#b45309;' : '';
            $html .= '<li><div style="font-size:.75rem;opacity:.7">'.($i + 1).'. '.e($label).'</div>'
                .'<div style="font-weight:600;'.$color.'">'.e($value).'</div></li>';
        }

        return new \Illuminate\Support\HtmlString($html.'</ol>');
    }

    /** Estado del correo de venta cruzada de la reserva, en palabras simples. */
    public static function crossSellStatus(Booking $b): string
    {
        if ($b->cross_sell_sent_at) {
            $when = $b->cross_sell_sent_at->copy()->timezone(\App\Support\BookingCalendar::timezone())->format('d/m/Y H:i');

            $optout = \App\Models\MarketingOptout::where('email', \App\Models\MarketingOptout::normalize($b->customer_email))->first();

            if ($optout && $optout->created_at && $optout->created_at->lte($b->cross_sell_sent_at)) {
                return "No se envió: el cliente ya había pedido no recibir recomendaciones ({$when}).";
            }

            return $optout
                ? "Enviado el {$when}. Después el cliente pidió no recibir más recomendaciones."
                : "Enviado el {$when}.";
        }

        if (\App\Models\MarketingOptout::has($b->customer_email)) {
            return 'No se enviará: el cliente pidió no recibir recomendaciones.';
        }

        return in_array($b->payment_status, ['paid', 'partial'], true) && $b->status !== 'cancelled'
            ? 'Pendiente: sale a la 1 pm del día siguiente a la reserva, si su tour tiene tours para recomendar.'
            : 'No aplica: solo se envía a reservas pagadas o con adelanto.';
    }

    /**
     * Cuadro de PAGO destacado al editar una reserva (21-dic-2026): de un vistazo, cuánto se cobró,
     * cuánto falta y el link vigente. SOLO LEE (no crea links). Todo valor va escapado con e().
     */
    public static function paymentHtml(Booking $b): \Illuminate\Support\HtmlString
    {
        $usd = fn ($n): string => 'US$'.number_format((float) $n, 2);
        $tz = \App\Support\BookingCalendar::timezone();
        $total = (float) $b->total_price;
        $paid = (float) ($b->amount_paid ?? 0);
        $due = $b->payment_status === 'pending' ? $b->payableCents() / 100 : (float) $b->balance_due;
        $cancelled = $b->status === 'cancelled';

        [$label, $bg, $fg] = match (true) {
            $cancelled => ['Reserva anulada', '#f3f4f6', '#4b5563'],
            $b->payment_status === 'paid' => ['Pagada completa', '#dcfce7', '#166534'],
            $b->payment_status === 'partial' && $due > 0 => ['Adelanto pagado · falta el saldo', '#fef3c7', '#92400e'],
            $b->payment_status === 'refunded' => ['Reembolsada', '#f3f4f6', '#4b5563'],
            default => ['SIN PAGAR', '#fee2e2', '#991b1b'],
        };

        $cell = fn (string $k, string $v, string $color = 'inherit'): string => '<div><div style="font-size:.75rem;opacity:.7">'.e($k).'</div>'
            .'<div style="font-size:1.25rem;font-weight:700;color:'.$color.'">'.e($v).'</div></div>';

        $html = '<div style="display:flex;flex-direction:column;gap:.75rem">'
            .'<div><span style="display:inline-block;padding:.35rem .8rem;border-radius:999px;font-weight:700;background:'.$bg.';color:'.$fg.'">'.e($label).'</span></div>'
            .'<div style="display:flex;flex-wrap:wrap;gap:.5rem 2rem">'
            .$cell('Total', $usd($total))
            .$cell('Cobrado', $usd($paid), '#166534')
            .$cell('Falta cobrar', $usd($cancelled ? 0 : max(0, $due)), (! $cancelled && $due > 0) ? '#b91c1c' : 'inherit')
            .'</div>';

        if (! $cancelled && $due > 0) {
            $link = \App\Models\PaymentLink::query()
                ->where('booking_id', $b->id)
                ->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->latest('id')
                ->first();

            if ($link) {
                $html .= '<div style="border:1px dashed #d97706;border-radius:.5rem;padding:.6rem .8rem">'
                    .'<div style="font-size:.75rem;opacity:.7">Link de pago vigente (US$'.e(number_format((float) $link->amount, 2)).')'
                    .($link->expires_at ? ' · vence el '.e($link->expires_at->copy()->timezone($tz)->format('d/m/Y H:i')) : '').'</div>'
                    .'<div style="font-family:monospace;word-break:break-all;user-select:all">'.e($link->url).'</div>'
                    .'<div style="font-size:.75rem;opacity:.7;margin-top:.25rem">Al pagar con este link, ESTA reserva queda pagada sola: el cliente solo pone su tarjeta. No le mandes la web para que reserve de nuevo.</div>'
                    .'</div>';
            } else {
                $html .= '<div style="font-size:.85rem;color:#92400e">No hay un link de pago vigente. Créalo con el botón "Link de pago" de la lista de reservas'
                    .(($d = $b->paymentLinkDeadline()) && $d->lte(now()) ? ' (ya pasó el plazo del link: cobra directo y márcalo como pagado)' : '').'.</div>';
            }
        }

        return new \Illuminate\Support\HtmlString($html.'</div>');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                // ── Cronología (solo al editar) ─────────────────────────────
                Forms\Components\Section::make('Cronología de la reserva')
                    ->description('Cuándo reservó, cuándo pagó y cuándo es el tour. Son fechas distintas.')
                    ->visibleOn('edit')
                    ->schema([
                        Forms\Components\Placeholder::make('timeline')
                            ->label('Cronología')
                            ->hiddenLabel()
                            ->content(fn (?Booking $record) => $record ? self::timelineHtml($record) : ''),
                    ]),

                // ── Pago (solo al editar): cuánto se cobró, cuánto falta y el link vigente ──
                Forms\Components\Section::make('Pago')
                    ->description('Lo cobrado y lo que falta. El cliente paga con el link: solo pone su tarjeta.')
                    ->icon('heroicon-o-credit-card')
                    ->visibleOn('edit')
                    ->schema([
                        Forms\Components\Placeholder::make('payment_box')
                            ->hiddenLabel()
                            ->content(fn (?Booking $record) => $record ? self::paymentHtml($record) : ''),
                        Forms\Components\Placeholder::make('cross_sell_status')
                            ->label('Correo de tours recomendados')
                            ->visible(fn (): bool => \App\Support\CrossSell::ready())
                            ->content(fn (?Booking $record) => $record ? self::crossSellStatus($record) : ''),
                    ]),

                // ── Tour ────────────────────────────────────────────────────
                Forms\Components\Section::make('Tour')
                    ->columns(2)
                    ->schema([
                        Forms\Components\Toggle::make('use_custom_tour')
                            ->label('Tour personalizado / "ninguno de los anteriores"')
                            ->helperText('Actívalo si el cliente necesita un tour especializado que no está en el catálogo. Podrás escribir el nombre, la descripción y el precio manualmente.')
                            ->default(false)
                            ->dehydrated(false)
                            ->live()
                            ->columnSpanFull(),

                        // Tour del catálogo (por NOMBRE, no por id)
                        Forms\Components\Select::make('tour_id')
                            ->label('Tour del catálogo')
                            ->relationship('tour', 'title_es')
                            ->getOptionLabelFromRecordUsing(fn (\App\Models\Tour $record) => $record->title_es
                                .' — US$'.number_format((float) $record->price, 2)
                                .' · cap. '.($record->max_capacity ?: '∞'))
                            ->searchable()
                            ->preload()
                            ->required(fn (Forms\Get $get) => ! $get('use_custom_tour'))
                            ->visible(fn (Forms\Get $get) => ! $get('use_custom_tour'))
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                if (! $state) {
                                    return;
                                }
                                $tour = \App\Models\Tour::find($state);
                                if ($tour) {
                                    $set('tour_title_snapshot', $tour->title_es);
                                    $set('unit_price', number_format((float) $tour->price, 2, '.', ''));
                                    self::recalcTotals($set, $get);
                                }
                            })
                            ->helperText('El nombre y el precio se completan solos al elegir el tour.')
                            ->columnSpanFull(),

                        // Nombre del tour (snapshot). Auto para catálogo; editable si es personalizado.
                        Forms\Components\TextInput::make('tour_title_snapshot')
                            ->label(fn (Forms\Get $get) => $get('use_custom_tour') ? 'Nombre del tour personalizado' : 'Nombre del tour (automático)')
                            ->required()
                            ->maxLength(255)
                            ->readOnly(fn (Forms\Get $get) => ! $get('use_custom_tour'))
                            ->columnSpanFull(),

                        // Descripción del tour personalizado
                        Forms\Components\Textarea::make('custom_tour_details')
                            ->label('Descripción del tour personalizado')
                            ->placeholder('Describe qué tipo de tour necesita el cliente: destinos, duración, servicios, requerimientos especiales, etc.')
                            ->rows(4)
                            ->visible(fn (Forms\Get $get) => (bool) $get('use_custom_tour'))
                            ->required(fn (Forms\Get $get) => (bool) $get('use_custom_tour'))
                            ->columnSpanFull(),
                    ]),

                // ── Cliente ─────────────────────────────────────────────────
                Forms\Components\Section::make('Cliente')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('customer_name')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('customer_email')
                            ->label('Correo')
                            ->email()
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('customer_phone')
                            ->label('Teléfono')
                            ->tel()
                            ->maxLength(255),
                        Forms\Components\DatePicker::make('travel_date')
                            ->label('Fecha del tour')
                            ->required()
                            ->native(false),
                        // Solo para tours con más de un horario de salida.
                        Forms\Components\Select::make('departure_slot')
                            ->label('Horario de salida')
                            ->options(fn (Forms\Get $get): array => collect(\App\Support\BookingCalendar::slots(\App\Models\Tour::find($get('tour_id'))))
                                ->mapWithKeys(fn (string $t): array => [$t => \App\Support\BookingCalendar::timeLabel($t, 'es')])
                                ->all())
                            ->visible(fn (Forms\Get $get): bool => \App\Support\BookingCalendar::hasMultipleSlots(\App\Models\Tour::find($get('tour_id'))))
                            ->helperText('El tour tiene varias salidas al día: elige a cuál pertenece esta reserva.'),
                    ]),

                // ── Pasajeros y precio ──────────────────────────────────────
                Forms\Components\Section::make('Pasajeros y precio')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('adults')
                            ->label('Adultos')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recalcTotals($set, $get)),
                        Forms\Components\TextInput::make('children')
                            ->label('Niños')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recalcTotals($set, $get)),

                        Forms\Components\TextInput::make('unit_price')
                            ->label('Precio por persona')
                            ->prefix('US$')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->readOnly(fn (Forms\Get $get) => ! $get('use_custom_tour'))
                            ->helperText(fn (Forms\Get $get) => $get('use_custom_tour')
                                ? 'Ingresa el precio por persona del tour personalizado.'
                                : 'Se completa automáticamente según el tour del catálogo.')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recalcTotals($set, $get)),

                        Forms\Components\Placeholder::make('pax_hint')
                            ->label('Total de pasajeros')
                            ->content(fn (Forms\Get $get) => ((int) $get('adults') + (int) $get('children')).' persona(s)'),

                        // Oferta / descuento especial (manual)
                        Forms\Components\Select::make('discount_type')
                            ->label('Oferta / descuento especial')
                            ->options([
                                'percent' => 'Porcentaje (%)',
                                'fixed' => 'Monto fijo (US$)',
                            ])
                            ->placeholder('Sin descuento')
                            ->live()
                            ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recalcTotals($set, $get)),
                        Forms\Components\TextInput::make('discount_value')
                            ->label(fn (Forms\Get $get) => $get('discount_type') === 'percent' ? 'Porcentaje a descontar (%)' : 'Monto a descontar (US$)')
                            ->numeric()
                            ->minValue(0)
                            ->prefix(fn (Forms\Get $get) => $get('discount_type') === 'fixed' ? 'US$' : null)
                            ->suffix(fn (Forms\Get $get) => $get('discount_type') === 'percent' ? '%' : null)
                            ->visible(fn (Forms\Get $get) => filled($get('discount_type')))
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get) => self::recalcTotals($set, $get)),

                        Forms\Components\Placeholder::make('discount_amount_hint')
                            ->label('Descuento aplicado')
                            ->visible(fn (Forms\Get $get) => filled($get('discount_type')))
                            ->content(fn (Forms\Get $get) => 'US$'.number_format((float) $get('discount_amount'), 2)),

                        // Extras contratados por el cliente (solo lectura: snapshot de nombre y precio al momento de reservar).
                        Forms\Components\Placeholder::make('extras_summary')
                            ->label('Extras contratados')
                            ->visible(fn (?\App\Models\Booking $record) => $record !== null && $record->extrasLines('es') !== [])
                            ->content(function (?\App\Models\Booking $record) {
                                $lines = collect($record?->extrasLines('es') ?? [])->map(fn (array $l) => '+ '.$l['name']
                                    .' ('.$l['quantity'].' × US$'.number_format($l['unit_price'], 2).' '.$l['unit_label'].')'
                                    .($l['detail'] ? ' — '.$l['detail'] : '')
                                    .' = US$'.number_format($l['total'], 2))->all();

                                return new \Illuminate\Support\HtmlString(nl2br(e(implode("
", $lines))));
                            })
                            ->helperText('Ya están sumados al total. Si cambias el número de pasajeros, el importe de los extras se mantiene.')
                            ->columnSpanFull(),
                        Forms\Components\Hidden::make('extras_total')
                            ->visible(fn () => \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'extras_total'))
                            ->dehydrated(fn () => \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'extras_total')),

                        Forms\Components\TextInput::make('total_price')
                            ->label('TOTAL a cobrar')
                            ->prefix('US$')
                            ->required()
                            ->numeric()
                            ->readOnly()
                            ->helperText('Se calcula solo: (precio × pasajeros) + extras − descuento. Los niños pagan igual que los adultos.')
                            ->columnSpanFull(),

                        Forms\Components\Hidden::make('discount_amount')->default(0),
                        Forms\Components\TextInput::make('currency')
                            ->label('Moneda')
                            ->required()
                            ->maxLength(3)
                            ->default('USD'),
                    ]),

                // ── Estado y pago ───────────────────────────────────────────
                Forms\Components\Section::make('Estado y pago')
                    ->columns(2)
                    ->schema([
                        Forms\Components\Select::make('status')
                            ->label('Estado de la reserva')
                            ->options(self::statusOptions())
                            ->default('pending')
                            ->required()
                            ->native(false),
                        Forms\Components\Select::make('payment_status')
                            ->label('Estado del pago')
                            ->options(self::paymentStatusOptions())
                            ->default('pending')
                            ->required()
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                // Al marcar pagado, confirma la reserva automáticamente.
                                if ($state === 'paid') {
                                    $set('status', 'confirmed');
                                }
                                // Adelanto cobrado a mano: se propone el 50 % del total (el operador lo puede cambiar).
                                if ($state === 'partial') {
                                    $set('status', 'confirmed');
                                    if (blank($get('manual_deposit'))) {
                                        $set('manual_deposit', number_format(round(((float) $get('total_price')) / 2, 2), 2, '.', ''));
                                    }
                                }
                            }),
                        Forms\Components\Select::make('payment_method')
                            ->label('Método de pago')
                            ->options(self::paymentMethodOptions())
                            ->default('pay_later')
                            ->native(false)
                            ->live(),
                        ...(Booking::hasRequestedDepositColumn() ? [
                            Forms\Components\Radio::make('link_charge')
                                ->label('¿Cuánto cobra el link de pago?')
                                ->options([
                                    'full' => 'El total de la reserva',
                                    'deposit' => 'Un adelanto del 50 % (el resto queda como saldo)',
                                ])
                                ->default('full')
                                ->helperText('El link de pago (el del correo y el del botón "Link de pago" de la lista) cobra este importe. Si el cliente paga el adelanto, la reserva pasa sola a "Adelanto pagado" y el saldo se cobra después con otro link.')
                                ->formatStateUsing(fn ($state, ?Booking $record): string => $record && $record->requestedDepositCents() > 0 ? 'deposit' : 'full')
                                ->visible(fn (Forms\Get $get): bool => $get('payment_status') === 'pending')
                                ->columnSpanFull(),
                        ] : []),
                        Forms\Components\TextInput::make('manual_deposit')
                            ->label('¿Cuánto pagó de adelanto? (US$)')
                            ->numeric()
                            ->minValue(0.01)
                            ->required(fn (Forms\Get $get, ?Booking $record): bool => self::marksManualDeposit($get('payment_status'), $record))
                            ->visible(fn (Forms\Get $get, ?Booking $record): bool => self::marksManualDeposit($get('payment_status'), $record))
                            ->helperText(fn (Forms\Get $get): string => 'Total de la reserva: US$'.number_format((float) $get('total_price'), 2).'. Lo que falte queda como saldo pendiente.')
                            ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                                if ((float) $value >= (float) $get('total_price')) {
                                    $fail('El adelanto debe ser menor que el total. Si pagó todo, elige "Pagado".');
                                }
                            }),
                        Forms\Components\Toggle::make('send_balance_link')
                            ->label('Enviar ahora al cliente el link para pagar el saldo')
                            ->helperText('Le llega por correo, en su idioma, con el botón para pagar con tarjeta lo que falta.')
                            ->default(true)
                            ->visible(fn (Forms\Get $get, ?Booking $record): bool => self::marksManualDeposit($get('payment_status'), $record))
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('payment_link_url')
                            ->label('Link de pago (opcional)')
                            ->url()
                            ->maxLength(500)
                            ->placeholder('https://...')
                            ->helperText('Opcional. Si lo dejas vacío no pasa nada: cada reserva sin pagar ya tiene su link de pago automático (botón "Link de pago" en la lista). Si pegas uno aquí, el recordatorio de pago usa este.')
                            ->visible(fn (Forms\Get $get) => $get('payment_method') === 'payment_link')
                            ->columnSpanFull(),
                        Forms\Components\Placeholder::make('increase_notice')
                            ->label('Falta cobrar una diferencia')
                            ->visibleOn('edit')
                            ->visible(fn (?Booking $record): bool => $record !== null && $record->isPriceIncreaseDue())
                            ->content(fn (?Booking $record): string => 'Esta reserva ya estaba pagada y su total subió. Falta cobrar US$'
                                .number_format((float) ($record?->balance_due ?? 0), 2)
                                .' (solo la diferencia; lo ya pagado no cambia). Para cobrarla usa el botón "Link de pago" de la lista de reservas: no se envía nada solo.')
                            ->columnSpanFull(),
                        ...(\App\Services\BookingCreationService::hasPlanColumns() ? [
                            Forms\Components\TextInput::make('amount_paid')
                                ->label('Pagado hasta hoy (US$)')
                                ->helperText('Lo cobrado por la web (adelanto y/o saldo). Lo calcula el sistema.')
                                ->disabled()
                                ->dehydrated(false)
                                ->visibleOn('edit'),
                            Forms\Components\TextInput::make('balance_due')
                                ->label('Saldo pendiente (US$)')
                                ->helperText('Se paga con el link de pago (botón "Link de pago" en la lista de reservas).')
                                ->formatStateUsing(fn ($state, ?Booking $record) => number_format($record?->outstandingAmount() ?? (float) $state, 2, '.', ''))
                                ->disabled()
                                ->dehydrated(false)
                                ->visibleOn('edit'),
                        ] : []),
                        Forms\Components\TextInput::make('payment_reference')
                            ->label('Referencia de pago (automática)')
                            ->helperText('Se genera automáticamente (ej. ID de captura de PayPal). No se edita a mano.')
                            ->disabled()
                            ->dehydrated(false)
                            ->visibleOn('edit'),
                    ]),

                // ── Origen de la venta ──────────────────────────────────────
                ...(\App\Support\SaleSource::hasColumn() ? [
                    Forms\Components\Section::make('Origen de la venta')
                        ->schema([
                            Forms\Components\Select::make('sale_source')
                                ->label('¿De dónde llegó este cliente?')
                                ->options(\App\Support\SaleSource::options())
                                ->in(\App\Support\SaleSource::values())
                                ->placeholder(\App\Support\SaleSource::UNREGISTERED_LABEL)
                                ->native(false)
                                ->helperText('Sirve para saber qué canal vende más. Las compras que el cliente hace solo en la web quedan como "Web directa" (puedes cambiarlo). Si no lo sabes, déjalo en "Sin registrar".'),
                        ]),
                ] : []),

                // ── Seguimiento del turista (página /mi-reserva/{token}) ─────
                ...(\App\Support\BookingTracking::hasColumns() ? [
                    Forms\Components\Section::make('Seguimiento del turista')
                        ->description('Lo que ve el cliente en su página de seguimiento. Las marcas "Reserva confirmada" y "Recojo y horario confirmados" se mueven con los botones de la fila (menú Seguimiento) en la lista de reservas.')
                        ->columns(2)
                        ->visibleOn('edit')
                        ->schema([
                            Forms\Components\Placeholder::make('tracking_url_view')
                                ->label('Enlace de seguimiento')
                                ->content(fn (?Booking $record): string => $record ? (string) $record->trackingUrl() : '')
                                ->columnSpanFull(),
                            Forms\Components\Textarea::make('public_note')
                                ->label('Mensaje visible al turista (opcional)')
                                ->helperText('Aparece destacado en la página de seguimiento de esta reserva. No pongas datos internos.')
                                ->maxLength(1000)
                                ->rows(3)
                                ->columnSpanFull(),
                        ]),
                ] : []),

                // ── Recojo y notas ──────────────────────────────────────────
                Forms\Components\Section::make('Recojo y notas')
                    ->columns(2)
                    ->schema([
                        ...(\Illuminate\Support\Facades\Schema::hasColumn('bookings', 'pickup_point') ? [
                            Forms\Components\TextInput::make('pickup_point')
                                ->label('Punto de recogida (zona)')
                                ->maxLength(100),
                            Forms\Components\TextInput::make('pickup_detail')
                                ->label('Detalle de recogida (hotel/dirección)')
                                ->maxLength(255),
                        ] : []),
                        Forms\Components\Textarea::make('notes')
                            ->label('Notas internas')
                            ->columnSpanFull(),
                        ...(\App\Support\TourLanguage::hasColumn() ? [
                            Forms\Components\Select::make('tour_language')
                                ->label('Idioma del tour')
                                ->helperText('Idioma en el que el cliente quiere recibir el tour (guía).')
                                ->options(\App\Support\TourLanguage::options())
                                ->native(false),
                        ] : []),
                        Forms\Components\Select::make('locale')
                            ->label('Idioma del cliente')
                            ->options(['es' => 'Español', 'en' => 'English', 'pt' => 'Português'])
                            ->in(['es', 'en', 'pt'])
                            ->default('es')
                            ->required()
                            ->native(false),
                        Forms\Components\Toggle::make('send_emails')
                            ->label('Enviar correos de confirmación (cliente + administrador)')
                            ->helperText('Envía el correo de confirmación al cliente y la notificación interna. Desactívalo para cargar reservas históricas sin notificar.')
                            ->default(true)
                            ->dehydrated(false)
                            ->visibleOn('create')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Recalcula el descuento y el total en vivo:
     *   bruto = precio_por_persona × (adultos + niños)
     *   descuento = % del bruto  ó  monto fijo (tope: el bruto)
     *   total = bruto − descuento
     */
    public static function recalcTotals(Forms\Set $set, Forms\Get $get): void
    {
        $unit = (float) $get('unit_price');
        $pax = max(0, (int) $get('adults') + (int) $get('children'));
        // Extras ya contratados (importe fijo del snapshot de la reserva): se suman, no se pierden al editar.
        $extras = max(0, (float) $get('extras_total'));
        $gross = round($unit * $pax, 2);

        $type = $get('discount_type');
        $val = (float) $get('discount_value');
        $discount = 0.0;

        if ($type === 'percent') {
            $discount = round($gross * min(max($val, 0), 100) / 100, 2);
        } elseif ($type === 'fixed') {
            $discount = min(round(max($val, 0), 2), $gross);
        }

        $set('discount_amount', number_format($discount, 2, '.', ''));
        $set('total_price', number_format(max(0, $gross - $discount + $extras), 2, '.', ''));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reference')
                    ->label('Referencia')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                Tables\Columns\TextColumn::make('customer_name')
                    ->label('Cliente')
                    ->searchable(),
                Tables\Columns\TextColumn::make('customer_email')
                    ->label('Correo')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('customer_phone')
                    ->label('Teléfono')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                // Cuándo se hizo la reserva (hora de Lima). No es la fecha del tour.
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Reservó el')
                    ->dateTime('d/m/Y H:i', \App\Support\BookingCalendar::timezone())
                    ->description(fn (Booking $record): ?string => $record->created_at?->copy()->locale('es')->diffForHumans())
                    ->sortable(),
                // Cuándo entró el primer dinero (adelanto o pago total). Vacío = todavía no pagó.
                ...(Booking::hasPaidAtColumn() ? [
                    Tables\Columns\TextColumn::make('paid_at')
                        ->label('Pagó el')
                        ->state(function (Booking $record): string {
                            if (! $record->paid_at) {
                                return 'Sin pago aún';
                            }
                            $when = $record->paid_at->copy()->timezone(\App\Support\BookingCalendar::timezone())->format('d/m/Y H:i');

                            return ($record->getAttributes()['payment_plan'] ?? null) === 'deposit' ? 'Adelanto: '.$when : $when;
                        })
                        ->color(fn (Booking $record): ?string => $record->paid_at ? null : 'warning')
                        ->weight(fn (Booking $record) => $record->paid_at ? null : \Filament\Support\Enums\FontWeight::Medium)
                        ->description(function (Booking $record): ?string {
                            if ($record->balance_paid_at) {
                                return 'Saldo pagado: '.$record->balance_paid_at->copy()->timezone(\App\Support\BookingCalendar::timezone())->format('d/m H:i');
                            }

                            return $record->payment_status === 'partial'
                                ? ($record->isPriceIncreaseDue() ? 'Diferencia por cobrar' : 'Saldo pendiente')
                                : null;
                        })
                        // Las sin pago van siempre juntas al final; dentro de cada grupo, lo más reciente primero a igualdad.
                        ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                            ->orderByRaw('paid_at IS NULL ASC')
                            ->orderBy('paid_at', $direction)
                            ->orderBy('created_at', 'desc')),
                ] : []),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Estado de pago')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Booking $record) => match (true) {
                        $state === 'partial' && $record->isPriceIncreaseDue() => 'Pagada · falta una diferencia',
                        $state === 'partial' => 'Adelanto pagado',
                        $state === 'failed' => 'Fallido',
                        default => self::paymentStatusOptions()[$state] ?? $state,
                    })
                    ->color(fn (string $state) => match ($state) {
                        'paid' => 'success',
                        'partial' => 'info',
                        'refunded' => 'gray',
                        'failed' => 'danger',
                        default => 'warning',
                    }),
                ...(\App\Support\SaleSource::hasColumn() ? [
                    Tables\Columns\TextColumn::make('sale_source')
                        ->label('Origen')
                        ->badge()
                        ->color(fn (?string $state): string => filled($state) ? 'info' : 'gray')
                        ->formatStateUsing(fn (?string $state): string => \App\Support\SaleSource::label($state))
                        ->placeholder('Sin registrar'),
                ] : []),
                Tables\Columns\TextColumn::make('tour_title_snapshot')
                    ->label('Tour')
                    ->limit(34)
                    ->tooltip(fn ($record): string => (string) $record->tour_title_snapshot)
                    ->description(fn ($record) => $record->tour_id ? null : 'Personalizado')
                    ->searchable(),
                Tables\Columns\TextColumn::make('travel_date')
                    ->label('Fecha del tour')
                    ->date('d/m/Y')
                    ->sortable(),
                // Horario elegido por el cliente (o el del tour si no eligió).
                Tables\Columns\TextColumn::make('departure_slot')
                    ->label('Horario')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (\App\Models\Booking $record): string => $record->departureTimeLabel('es'))
                    ->sortable(),
                // Reserva hecha el mismo día de la salida: el operador debe confirmarla hoy.
                Tables\Columns\TextColumn::make('same_day')
                    ->label('Mismo día')
                    ->badge()
                    ->state(fn (\App\Models\Booking $record): ?string => $record->isSameDay() ? 'MISMO DÍA' : null)
                    ->color('danger'),
                Tables\Columns\TextColumn::make('adults')
                    ->label('Adultos')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('children')
                    ->label('Niños')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('unit_price')
                    ->label('P. unitario')
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                Tables\Columns\TextColumn::make('discount_amount')
                    ->label('Descuento')
                    ->money('USD')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                Tables\Columns\TextColumn::make('total_price')
                    ->label('Total')
                    ->money('USD')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::statusOptions()[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'confirmed', 'completed' => 'success',
                        'cancelled' => 'danger',
                        default => 'warning',
                    }),
                // Paso de la línea de tiempo que ve el turista (seguimiento de la compra).
                Tables\Columns\TextColumn::make('tracking_step')
                    ->label('Seguimiento')
                    ->badge()
                    ->visible(fn (): bool => \App\Support\BookingTracking::hasColumns())
                    ->state(function (Booking $record): string {
                        $tl = \App\Support\BookingTracking::timeline($record);

                        return match (true) {
                            $tl['cancelled'] => 'Cancelada',
                            $tl['completed'] => 'Realizado',
                            $record->logistics_confirmed_at !== null => 'Recojo y horario OK',
                            $record->operator_confirmed_at !== null => 'Confirmada · falta recojo/horario',
                            default => 'Por confirmar',
                        };
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Cancelada' => 'danger',
                        'Realizado', 'Recojo y horario OK' => 'success',
                        'Por confirmar' => 'warning',
                        default => 'info',
                    }),
                ...(\App\Services\BookingCreationService::hasPlanColumns() ? [
                    Tables\Columns\TextColumn::make('amount_paid')
                        ->label('Pagado')
                        ->money('USD')
                        ->sortable(),
                    Tables\Columns\TextColumn::make('balance_due')
                        ->label('Saldo')
                        ->state(fn (Booking $record): float => $record->outstandingAmount())
                        ->money('USD')
                        ->color(fn ($state) => (float) $state > 0 ? 'warning' : 'gray')
                        ->sortable(),
                    Tables\Columns\TextColumn::make('balance_due_at')
                        ->label('Pagar saldo antes de')
                        ->dateTime('d/m/Y H:i', \App\Support\BookingCalendar::timezone())
                        ->placeholder('—')
                        ->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                Tables\Columns\TextColumn::make('payment_method')
                    ->label('Método')
                    ->formatStateUsing(fn (?string $state) => self::paymentMethodOptions()[(string) $state] ?? ($state ?: '—'))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('payment_reference')
                    ->label('Ref. pago')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('payment_link_url')
                    ->label('Link de pago')
                    ->url(fn ($record) => $record->payment_link_url, shouldOpenInNewTab: true)
                    ->limit(30)
                    ->toggleable(isToggledHiddenByDefault: true),
                ...(\Illuminate\Support\Facades\Schema::hasColumn('bookings', 'pickup_point') ? [
                    Tables\Columns\TextColumn::make('pickup_point')
                        ->label('Recogida')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                Tables\Columns\TextColumn::make('locale')
                    ->label('Idioma del cliente')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn (?string $state): string => ['es' => 'Español', 'en' => 'English', 'pt' => 'Português'][$state] ?? (string) $state)
                    ->searchable(),
                ...(\App\Support\TourLanguage::hasColumn() ? [
                    Tables\Columns\TextColumn::make('tour_language')
                        ->label('Idioma del tour')
                        ->formatStateUsing(fn (?string $state): ?string => \App\Support\TourLanguage::label($state))
                        ->placeholder('—')
                        ->toggleable(isToggledHiddenByDefault: true),
                ] : []),
                Tables\Columns\TextColumn::make('payment_reminder_sent_at')
                    ->label('Recordatorio enviado')
                    ->dateTime('d/m/Y H:i', \App\Support\BookingCalendar::timezone())
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Actualizada el')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // ── Estado de pago / estado de la reserva ───────────────────
                Tables\Filters\SelectFilter::make('payment_status')
                    ->label('Estado del pago')
                    ->options([
                        'paid' => 'Pagado',
                        'partial' => 'Adelanto pagado (falta saldo)',
                        'pending' => 'Sin pagar',
                        'failed' => 'Fallido',
                        'refunded' => 'Reembolsado',
                    ])
                    ->multiple(),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Estado de la reserva')
                    ->options(self::statusOptions())
                    ->multiple(),

                ...(\App\Support\SaleSource::hasColumn() ? [
                    Tables\Filters\SelectFilter::make('sale_source')
                        ->label('Origen de la venta')
                        ->options(\App\Support\SaleSource::options() + [\App\Support\SaleSource::UNREGISTERED_FILTER => \App\Support\SaleSource::UNREGISTERED_LABEL])
                        ->multiple()
                        ->query(function (Builder $query, array $data): Builder {
                            $values = array_values(array_filter((array) ($data['values'] ?? [])));

                            if ($values === []) {
                                return $query;
                            }

                            $none = in_array(\App\Support\SaleSource::UNREGISTERED_FILTER, $values, true);
                            $real = array_values(array_intersect($values, \App\Support\SaleSource::values()));

                            return $query->where(function (Builder $q) use ($none, $real) {
                                if ($real !== []) {
                                    $q->whereIn('sale_source', $real);
                                }
                                if ($none) {
                                    $q->orWhereNull('sale_source');
                                }
                            });
                        }),
                ] : []),

                // ── Fechas ───────────────────────────────────────────────────
                Tables\Filters\Filter::make('travel_date_range')
                    ->label('Fecha del viaje')
                    ->form([
                        Forms\Components\DatePicker::make('travel_from')->label('Desde')->native(false),
                        Forms\Components\DatePicker::make('travel_until')->label('Hasta')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->travelingBetween(
                        $data['travel_from'] ?? null,
                        $data['travel_until'] ?? null,
                    ))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['travel_from'] ?? null) {
                            $indicators[] = 'Viaje desde '.\Carbon\Carbon::parse($data['travel_from'])->format('d/m/Y');
                        }
                        if ($data['travel_until'] ?? null) {
                            $indicators[] = 'Viaje hasta '.\Carbon\Carbon::parse($data['travel_until'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),

                Tables\Filters\Filter::make('booked_date_range')
                    ->label('Fecha de la reserva')
                    ->form([
                        Forms\Components\DatePicker::make('booked_from')->label('Desde')->native(false),
                        Forms\Components\DatePicker::make('booked_until')->label('Hasta')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->bookedBetween(
                        $data['booked_from'] ?? null,
                        $data['booked_until'] ?? null,
                    ))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['booked_from'] ?? null) {
                            $indicators[] = 'Reservado desde '.\Carbon\Carbon::parse($data['booked_from'])->format('d/m/Y');
                        }
                        if ($data['booked_until'] ?? null) {
                            $indicators[] = 'Reservado hasta '.\Carbon\Carbon::parse($data['booked_until'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),

                // Cuándo pagó (primer dinero recibido), hora de Lima.
                ...(Booking::hasPaidAtColumn() ? [
                    Tables\Filters\Filter::make('paid_date_range')
                        ->label('Pagado entre fechas')
                        ->form([
                            Forms\Components\DatePicker::make('paid_from')->label('Pagó desde')->native(false),
                            Forms\Components\DatePicker::make('paid_until')->label('Pagó hasta')->native(false),
                        ])
                        ->query(fn (Builder $query, array $data): Builder => $query->paidBetween(
                            $data['paid_from'] ?? null,
                            $data['paid_until'] ?? null,
                        ))
                        ->indicateUsing(function (array $data): array {
                            $indicators = [];
                            if ($data['paid_from'] ?? null) {
                                $indicators[] = 'Pagó desde '.\Carbon\Carbon::parse($data['paid_from'])->format('d/m/Y');
                            }
                            if ($data['paid_until'] ?? null) {
                                $indicators[] = 'Pagó hasta '.\Carbon\Carbon::parse($data['paid_until'])->format('d/m/Y');
                            }

                            return $indicators;
                        }),
                ] : []),
                Tables\Filters\Filter::make('unpaid')
                    ->label('Sin pagar (todavía no entró dinero)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('payment_status', 'pending'))
                    ->indicateUsing(fn (array $data): array => ($data['isActive'] ?? false)
                        ? ['Solo reservas sin pagar']
                        : []),

                // ── Tour / categoría ─────────────────────────────────────────
                // Las reservas de "tour personalizado" (tour_id null) no tienen
                // categoría y por lo tanto NUNCA aparecen al filtrar por
                // categoría — se ven con el toggle "Solo personalizados" de
                // más abajo. Se documenta también en el indicador.
                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Categoría del tour')
                    ->options(fn () => \App\Models\Category::query()->orderBy('name_es')->pluck('name_es', 'id')->toArray())
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => $query->forCategories($data['values'] ?? []))
                    ->indicateUsing(function (array $data): array {
                        $values = array_filter($data['values'] ?? []);
                        if (empty($values)) {
                            return [];
                        }
                        $names = \App\Models\Category::query()->whereIn('id', $values)->orderBy('name_es')->pluck('name_es')->implode(', ');

                        return ["Categoría: {$names} (no incluye tours personalizados)"];
                    }),

                // Selector buscable, sin precargar el catálogo completo
                // (importante con muchos tours: nunca cargar todos al navegador).
                Tables\Filters\SelectFilter::make('tour_id')
                    ->label('Tour específico')
                    ->relationship('tour', 'title_es')
                    ->searchable()
                    ->preload(false)
                    ->multiple(),

                // ── Monto ────────────────────────────────────────────────────
                Tables\Filters\Filter::make('amount_range')
                    ->label('Monto total (US$)')
                    ->form([
                        Forms\Components\TextInput::make('amount_from')->label('Desde')->numeric()->prefix('US$'),
                        Forms\Components\TextInput::make('amount_until')->label('Hasta')->numeric()->prefix('US$'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['amount_from'] ?? null, fn (Builder $q, $v) => $q->where('total_price', '>=', $v))
                            ->when($data['amount_until'] ?? null, fn (Builder $q, $v) => $q->where('total_price', '<=', $v));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['amount_from'] ?? null) {
                            $indicators[] = 'Monto desde US$'.number_format((float) $data['amount_from'], 2);
                        }
                        if ($data['amount_until'] ?? null) {
                            $indicators[] = 'Monto hasta US$'.number_format((float) $data['amount_until'], 2);
                        }

                        return $indicators;
                    }),

                // Reservas hechas para salir el mismo día (hay que confirmarlas hoy).
                Tables\Filters\Filter::make('same_day')
                    ->label('Mismo día (salen hoy, reservadas hoy)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => \Illuminate\Support\Facades\Schema::hasColumn('bookings', 'same_day')
                        ? $query->where('same_day', true)
                        : $query)
                    ->indicateUsing(fn (array $data): array => ($data['isActive'] ?? false)
                        ? ['Solo reservas del mismo día']
                        : []),

                // ── Plata en riesgo / seguimiento de cobro ──────────────────
                Tables\Filters\Filter::make('payment_at_risk')
                    ->label('Pago pendiente con viaje próximo (riesgo de perder la venta)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->paymentAtRisk())
                    ->indicateUsing(fn (array $data): array => ($data['isActive'] ?? false)
                        ? ['Pago pendiente y viaje en 3 días o menos']
                        : []),

                Tables\Filters\Filter::make('no_reminder_sent')
                    ->label('Pago pendiente sin recordatorio enviado')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->withoutPaymentReminder())
                    ->indicateUsing(fn (array $data): array => ($data['isActive'] ?? false)
                        ? ['Pendientes de contactar (sin recordatorio)']
                        : []),

                // ── Otros atributos (agrupados para no saturar el panel) ────
                Tables\Filters\Filter::make('booking_attributes')
                    ->label('Otros atributos')
                    ->form([
                        Forms\Components\Select::make('pickup')
                            ->label('Recojo')
                            ->options(['with' => 'Con recojo', 'without' => 'Sin recojo'])
                            ->placeholder('Todas'),
                        Forms\Components\Select::make('discount')
                            ->label('Descuento')
                            ->options(['with' => 'Con descuento', 'without' => 'Sin descuento'])
                            ->placeholder('Todas'),
                        Forms\Components\Toggle::make('only_custom')
                            ->label('Solo tours personalizados'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['pickup'] ?? null, fn (Builder $q, $v) => $v === 'with'
                                ? $q->whereNotNull('pickup_point')
                                : $q->whereNull('pickup_point'))
                            ->when($data['discount'] ?? null, fn (Builder $q, $v) => $v === 'with'
                                ? $q->where('discount_amount', '>', 0)
                                : $q->where(fn (Builder $q2) => $q2->whereNull('discount_amount')->orWhere('discount_amount', 0)))
                            ->when($data['only_custom'] ?? false, fn (Builder $q) => $q->customTour());
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (($data['pickup'] ?? null) === 'with') {
                            $indicators[] = 'Con recojo';
                        }
                        if (($data['pickup'] ?? null) === 'without') {
                            $indicators[] = 'Sin recojo';
                        }
                        if (($data['discount'] ?? null) === 'with') {
                            $indicators[] = 'Con descuento';
                        }
                        if (($data['discount'] ?? null) === 'without') {
                            $indicators[] = 'Sin descuento';
                        }
                        if ($data['only_custom'] ?? false) {
                            $indicators[] = 'Solo tours personalizados';
                        }

                        return $indicators;
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->actions([
                Tables\Actions\Action::make('resendConfirmation')
                    ->label('Reenviar correo')
                    ->icon('heroicon-o-envelope')
                    ->color('warning')
                    ->modalHeading('Reenviar correo de confirmación al cliente')
                    ->modalSubmitActionLabel('Enviar')
                    ->form([
                        Forms\Components\TextInput::make('email')
                            ->label('Correo del cliente')
                            ->email()
                            ->required()
                            ->helperText('Puedes corregirlo si quieres enviarlo a otra dirección.')
                            ->default(fn (Booking $record): ?string => $record->customer_email),
                    ])
                    ->action(function (Booking $record, array $data): void {
                        try {
                            app(\App\Services\BookingNotifier::class)
                                ->resendCustomerConfirmation(collect([$record]), $data['email']);

                            \Filament\Notifications\Notification::make()
                                ->success()
                                ->title('Correo reenviado')
                                ->body('Se envió la confirmación a '.$data['email'])
                                ->send();
                        } catch (\Throwable $e) {
                            \Filament\Notifications\Notification::make()
                                ->danger()
                                ->title('No se pudo enviar el correo')
                                ->body($e->getMessage())
                                ->send();
                        }
                    }),
                Tables\Actions\Action::make('balanceLink')
                    ->label('Link de pago')
                    ->icon('heroicon-o-link')
                    ->color('success')
                    ->visible(fn (Booking $record): bool => $record->hasPayableAmount())
                    ->modalHeading('Link de pago de la reserva')
                    ->modalDescription(fn (Booking $record): string => ($record->payment_status === 'pending'
                            ? ''
                            : ($record->isPriceIncreaseDue() ? 'Diferencia por cobrar (el total subió después de pagar): US$' : 'Saldo pendiente: US$').number_format($record->payableCents() / 100, 2).'. ')
                        .'El cliente paga con tarjeta y la reserva se marca como pagada sola. El link vence '
                        .(($deadline = $record->paymentLinkDeadline())
                            ? 'el '.$deadline->format('d/m/Y H:i').' (hora de Lima)'
                            : 'cuando se paga o se anula')
                        .'.')
                    ->modalSubmitActionLabel('Generar')
                    ->form([
                        Forms\Components\Radio::make('charge')
                            ->label('¿Cuánto cobra el link?')
                            ->options(fn (Booking $record): array => [
                                'full' => 'El total: US$'.number_format($record->pendingFullCents() / 100, 2),
                                'deposit' => 'Adelanto del 50 %: US$'.number_format(intdiv($record->pendingFullCents() * \App\Support\PaymentPlan::DEPOSIT_PERCENT + 99, 100) / 100, 2).' (el resto queda como saldo)',
                            ])
                            ->default(fn (Booking $record): string => $record->requestedDepositCents() > 0 ? 'deposit' : 'full')
                            ->required()
                            ->visible(fn (Booking $record): bool => $record->payment_status === 'pending' && Booking::hasRequestedDepositColumn()),
                        Forms\Components\Toggle::make('send_email')
                            ->label('Enviar el link por correo al cliente')
                            ->default(true),
                    ])
                    ->action(function (Booking $record, array $data): void {
                        // Defensa en servidor: la visibilidad no basta si la acción se monta a mano.
                        abort_unless(auth()->check(), 403);

                        try {
                            // Reserva sin pagar: el link cobra el total o el adelanto del 50 % que elija el operador.
                            if (isset($data['charge']) && $record->payment_status === 'pending' && Booking::hasRequestedDepositColumn()) {
                                $full = $record->pendingFullCents();
                                $record->forceFill(['requested_deposit' => $data['charge'] === 'deposit' && $full > 0
                                    ? \App\Support\PaymentPlan::fromCents(intdiv($full * \App\Support\PaymentPlan::DEPOSIT_PERCENT + 99, 100))
                                    : null])->save();
                            }

                            $service = app(\App\Services\BalancePaymentService::class);
                            $link = $service->createLink($record, auth()->id(), false);

                            if ($data['send_email'] ?? true) {
                                $service->sendLink($record->fresh(), $link);
                            }

                            $notification = \Filament\Notifications\Notification::make()
                                ->success()
                                ->title(($data['send_email'] ?? true) ? 'Link de pago enviado' : 'Link de pago generado')
                                ->body(\App\Support\PayLinkMessage::linkUrl($record, $link))
                                ->persistent();

                            // Copiar con un clic (el script global del panel escucha data-copy-text) y, si hay
                            // teléfono, abrir WhatsApp con el mensaje ya escrito.
                            $actions = [
                                \Filament\Notifications\Actions\Action::make('copy')
                                    ->label('Copiar link')
                                    ->button()
                                    ->extraAttributes([
                                        'data-copy-text' => \App\Support\PayLinkMessage::linkUrl($record, $link),
                                        'data-copy-message' => 'Link copiado',
                                    ]),
                            ];

                            if ($wa = \App\Support\PayLinkMessage::whatsappUrl($record, $link)) {
                                $actions[] = \Filament\Notifications\Actions\Action::make('whatsapp')
                                    ->label('Enviar por WhatsApp')
                                    ->button()
                                    ->color('gray')
                                    ->url($wa, shouldOpenInNewTab: true);
                            }

                            $notification->actions($actions)->send();
                        } catch (\App\Exceptions\BalanceLinkException $e) {
                            \Filament\Notifications\Notification::make()->danger()->title('No se pudo generar el link')->body($e->getMessage())->send();
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning('booking.balance_link.admin_failed', [
                                'by' => auth()->id(),
                                'booking' => $record->reference,
                                'message' => $e->getMessage(),
                            ]);
                            \Filament\Notifications\Notification::make()->danger()->title('No se pudo enviar el correo')->body('El link se generó; revisa la dirección del cliente o reinténtalo. El detalle quedó en el registro.')->send();
                        }
                    }),
                Tables\Actions\Action::make('payLinkWhatsapp')
                    ->label('Enviar link por WhatsApp')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('success')
                    ->visible(fn (Booking $record): bool => $record->hasPayableAmount()
                        && \App\Support\PayLinkMessage::phoneDigits($record->customer_phone) !== null)
                    ->modalHeading('Enviar el link de pago por WhatsApp')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (Booking $record): \Illuminate\Contracts\View\View {
                        abort_unless(auth()->check(), 403);

                        $link = null;
                        $error = null;

                        try {
                            $link = app(\App\Services\BalancePaymentService::class)->createLink($record, auth()->id(), false);
                        } catch (\App\Exceptions\BalanceLinkException $e) {
                            $error = $e->getMessage();
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning('booking.pay_link_whatsapp.failed', ['booking' => $record->reference, 'message' => $e->getMessage()]);
                            $error = 'No se pudo preparar el link. Inténtalo de nuevo.';
                        }

                        return view('filament.partials.pay-link-whatsapp', [
                            'booking' => $record,
                            'link' => $link,
                            'error' => $error,
                        ]);
                    }),
                Tables\Actions\Action::make('markBalancePaid')
                    ->label('Marcar saldo pagado')
                    ->icon('heroicon-o-check-circle')
                    ->color('gray')
                    ->visible(fn (Booking $record): bool => $record->hasPendingBalance())
                    ->requiresConfirmation()
                    ->modalHeading('Registrar el cobro del saldo')
                    ->modalDescription(fn (Booking $record): string => 'Úsalo si cobraste US$'.number_format((float) $record->balance_due, 2).' fuera de la web (efectivo, transferencia, Yape). La reserva pasará a Pagado y se anulan los links de saldo abiertos.')
                    ->form([
                        Forms\Components\Select::make('method')
                            ->label('Cómo se cobró')
                            ->options(['cash' => 'Efectivo', 'transfer' => 'Transferencia / Yape / Plin', 'card' => 'Tarjeta (POS)'])
                            ->required()
                            ->native(false),
                        Forms\Components\TextInput::make('reference')
                            ->label('Referencia (n.º de operación, recibo)')
                            ->maxLength(120),
                    ])
                    ->action(function (Booking $record, array $data): void {
                        abort_unless(auth()->check(), 403);

                        try {
                            $service = app(\App\Services\BalancePaymentService::class);
                            $reference = trim((string) ($data['reference'] ?? '')) ?: 'manual-'.now()->format('YmdHis');

                            if ($service->markPaidManually($record, $data['method'], $reference)) {
                                $service->notifyBalancePaid($record);
                            }

                            \Filament\Notifications\Notification::make()->success()->title('Saldo registrado: reserva pagada')->send();
                        } catch (\Throwable $e) {
                            \Filament\Notifications\Notification::make()->danger()->title('No se pudo registrar el saldo')->body($e->getMessage())->send();
                        }
                    }),
                Tables\Actions\Action::make('resendPaymentReminder')
                    ->label('Reenviar recordatorio de pago')
                    ->icon('heroicon-o-banknotes')
                    ->color('info')
                    ->visible(fn (Booking $record): bool => $record->payment_status === 'pending'
                        && $record->status !== 'cancelled')
                    ->modalHeading('Reenviar recordatorio de pago')
                    ->modalDescription('Se enviará el recordatorio de pago al cliente, en el idioma de su reserva. Solo incluye esta reserva.')
                    ->modalSubmitActionLabel('Enviar')
                    ->form([
                        Forms\Components\TextInput::make('email')
                            ->label('Correo del cliente')
                            ->email()
                            ->required()
                            ->helperText('Puedes corregirlo si quieres enviarlo a otra dirección.')
                            ->default(fn (Booking $record): ?string => $record->customer_email),
                    ])
                    ->action(function (Booking $record, array $data): void {
                        // Defensa en servidor: la visibilidad no basta si la acción se monta a mano.
                        if ($record->payment_status !== 'pending' || $record->status === 'cancelled') {
                            \Filament\Notifications\Notification::make()
                                ->danger()
                                ->title('Esta reserva no está pendiente de pago')
                                ->send();

                            return;
                        }

                        try {
                            app(\App\Services\BookingNotifier::class)
                                ->resendPaymentReminder($record, $data['email']);

                            \Filament\Notifications\Notification::make()
                                ->success()
                                ->title('Recordatorio enviado')
                                ->body('Se envió el recordatorio de pago a '.$data['email'])
                                ->send();
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning('booking.payment_reminder.manual_failed', [
                                'by' => auth()->id(),
                                'booking' => $record->reference,
                                'message' => $e->getMessage(),
                            ]);
                            \Filament\Notifications\Notification::make()
                                ->danger()
                                ->title('No se pudo enviar el recordatorio')
                                ->body('Revisa la dirección o inténtalo de nuevo. El detalle quedó en el registro.')
                                ->send();
                        }
                    }),
                // ── Seguimiento del turista (página /mi-reserva/{token}) ─────
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('trackingLink')
                        ->label('Ver enlace de seguimiento')
                        ->icon('heroicon-o-link')
                        ->modalHeading('Enlace de seguimiento del turista')
                        ->modalDescription('Compartido por todas las reservas de la misma compra. Selecciónalo y cópialo (Ctrl+C).')
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Cerrar')
                        ->fillForm(fn (Booking $record): array => ['url' => (string) $record->trackingUrl()])
                        ->form([
                            Forms\Components\TextInput::make('url')
                                ->label('Enlace')
                                ->readOnly()
                                ->extraInputAttributes(['onfocus' => 'this.select()']),
                        ])
                        ->action(fn () => null),
                    Tables\Actions\Action::make('confirmBooking')
                        ->label('Confirmar reserva')
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        ->visible(fn (Booking $record): bool => $record->operator_confirmed_at === null
                            && $record->status !== 'cancelled'
                            && in_array($record->payment_status, ['paid', 'partial'], true))
                        ->requiresConfirmation()
                        ->modalHeading('Confirmar reserva')
                        ->modalDescription('Marca "Reserva confirmada por el operador" en la página de seguimiento del turista.')
                        ->action(function (Booking $record): void {
                            abort_unless(auth()->check(), 403);

                            \App\Support\BookingTracking::confirmOperator($record);

                            \Filament\Notifications\Notification::make()->success()->title('Reserva confirmada')->send();
                        }),
                    Tables\Actions\Action::make('confirmLogistics')
                        ->label('Recojo y horario confirmados')
                        ->icon('heroicon-o-clock')
                        ->color('success')
                        ->visible(fn (Booking $record): bool => $record->logistics_confirmed_at === null
                            && $record->status !== 'cancelled'
                            && in_array($record->payment_status, ['paid', 'partial'], true))
                        ->modalHeading('Recojo y horario confirmados')
                        ->modalDescription('Marca "Horario y recojo coordinados" en la página de seguimiento del turista. Revisa antes el hotel de recojo y el horario.')
                        ->modalSubmitActionLabel('Confirmar')
                        ->form([
                            Forms\Components\Toggle::make('notify')
                                ->label('Avisar al turista por correo')
                                ->helperText('Envía el correo "Horario y recojo confirmados" con el enlace de seguimiento.')
                                ->default(true),
                            Forms\Components\Textarea::make('public_note')
                                ->label('Mensaje para el turista (opcional)')
                                ->helperText('Se muestra en su página de seguimiento y en el correo (por ejemplo: "Te recogemos a las 7:10 en el lobby").')
                                ->maxLength(1000)
                                ->rows(3)
                                ->default(fn (Booking $record): ?string => $record->public_note),
                        ])
                        ->action(function (Booking $record, array $data): void {
                            abort_unless(auth()->check(), 403);

                            try {
                                \App\Support\BookingTracking::confirmLogistics(
                                    $record,
                                    $data['public_note'] ?? null,
                                    (bool) ($data['notify'] ?? false),
                                );

                                \Filament\Notifications\Notification::make()
                                    ->success()
                                    ->title(($data['notify'] ?? false) ? 'Confirmado y turista avisado' : 'Recojo y horario confirmados')
                                    ->send();
                            } catch (\Throwable $e) {
                                \Illuminate\Support\Facades\Log::warning('booking.logistics_confirm.failed', [
                                    'by' => auth()->id(),
                                    'booking' => $record->reference,
                                    'message' => $e->getMessage(),
                                ]);
                                \Filament\Notifications\Notification::make()
                                    ->warning()
                                    ->title('Quedó confirmado, pero no se pudo enviar el correo')
                                    ->body('Revisa la dirección del cliente o avísale por WhatsApp. El detalle quedó en el registro.')
                                    ->send();
                            }
                        }),
                    Tables\Actions\Action::make('regenerateTrackingLink')
                        ->label('Regenerar enlace')
                        ->icon('heroicon-o-arrow-path')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Regenerar enlace de seguimiento')
                        ->modalDescription('El enlace actual dejará de funcionar para TODAS las reservas de esta compra. Úsalo si el enlace se filtró. Luego puedes reenviar el correo de confirmación para que el cliente reciba el nuevo.')
                        ->action(function (Booking $record): void {
                            abort_unless(auth()->check(), 403);

                            $new = \App\Support\BookingTracking::regenerate($record);

                            \Filament\Notifications\Notification::make()
                                ->success()
                                ->title('Enlace regenerado')
                                ->body($new ? (string) $record->trackingUrl() : 'Falta correr la migración de seguimiento.')
                                ->persistent()
                                ->send();
                        }),
                ])
                    ->label('Seguimiento')
                    ->icon('heroicon-o-map-pin')
                    ->visible(fn (): bool => \App\Support\BookingTracking::hasColumns()),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookings::route('/'),
            'create' => Pages\CreateBooking::route('/create'),
            'edit' => Pages\EditBooking::route('/{record}/edit'),
        ];
    }
}
