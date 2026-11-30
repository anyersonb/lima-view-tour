<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExtraResource\Pages;
use App\Models\Extra;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Schema;

/**
 * Extras opcionales de la ficha del tour (traslado, almuerzo, taller...).
 * Textos en español llano: lo administra personal no técnico.
 */
class ExtraResource extends Resource
{
    protected static ?string $model = Extra::class;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationGroup = 'Catálogo';

    protected static ?string $navigationLabel = 'Extras (servicios opcionales)';

    protected static ?string $modelLabel = 'Extra';

    protected static ?string $pluralModelLabel = 'Extras';

    protected static ?int $navigationSort = 3;

    /** Antes de correr la migración no se ofrece (evita un error 500 en el panel). */
    public static function shouldRegisterNavigation(): bool
    {
        return Schema::hasTable('extras');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Qué es este extra')
                ->description('Es un servicio que el cliente puede añadir a su reserva, por ejemplo un traslado al aeropuerto o un almuerzo. Aparece en la ventana "Añadir extras opcionales" de la ficha del tour.')
                ->schema([
                    Forms\Components\TextInput::make('name_es')->label('Nombre (Español)')->required()->maxLength(120)
                        ->placeholder('Almuerzo peruano'),
                    Forms\Components\TextInput::make('name_en')->label('Nombre (Inglés)')->maxLength(120)
                        ->helperText('Si lo dejas vacío, se muestra el nombre en español.'),
                    Forms\Components\TextInput::make('name_pt')->label('Nombre (Portugués)')->maxLength(120)
                        ->helperText('Si lo dejas vacío, se muestra el nombre en español.'),
                    Forms\Components\Textarea::make('description_es')->label('Descripción corta (Español)')->rows(2)->maxLength(300)
                        ->placeholder('Completa tu día en Lima con un almuerzo de cocina peruana.'),
                    Forms\Components\Textarea::make('description_en')->label('Descripción corta (Inglés)')->rows(2)->maxLength(300),
                    Forms\Components\Textarea::make('description_pt')->label('Descripción corta (Portugués)')->rows(2)->maxLength(300),
                    Forms\Components\TextInput::make('tag_es')->label('Etiqueta (Español)')->maxLength(60)
                        ->placeholder('Cocina local')
                        ->helperText('Palabra o frase breve que sale como "chip" junto al extra. Opcional.'),
                    Forms\Components\TextInput::make('tag_en')->label('Etiqueta (Inglés)')->maxLength(60),
                    Forms\Components\TextInput::make('tag_pt')->label('Etiqueta (Portugués)')->maxLength(60),
                ])->columns(3),

            Forms\Components\Section::make('Precio')
                ->schema([
                    Forms\Components\TextInput::make('price')->label('Precio (US$)')->numeric()->prefix('US$')
                        ->required()->minValue(0)->maxValue(100000),
                    Forms\Components\Select::make('unit')->label('Cómo se cobra')
                        ->options(Extra::unitLabels())
                        ->default(Extra::UNIT_PERSON)->required()->native(false)->in(Extra::UNITS)
                        ->helperText('"Por persona" cobra el precio por cada adulto y cada niño. "Por adulto" solo cuenta a los adultos. "Por vehículo" es un precio fijo por reserva, sin importar cuántas personas viajen. "Por unidad" deja que el cliente elija la cantidad (por ejemplo 2 pares de zapatos o 1 bastón), hasta el número de viajeros.'),
                ])->columns(2),

            Forms\Components\Section::make('Datos que pide al cliente')
                ->schema([
                    Forms\Components\Toggle::make('requires_transfer_details')
                        ->label('Es un traslado (pedir trayecto, fecha y hora)')
                        ->helperText('Actívalo para el traslado hotel y aeropuerto: el cliente elegirá el trayecto (hotel a aeropuerto o aeropuerto a hotel), la fecha y la hora. Para extras normales déjalo apagado.'),
                    Forms\Components\Toggle::make('requires_note')->live()
                        ->label('Pide un dato al cliente')
                        ->helperText('Actívalo si necesitas una respuesta del cliente, por ejemplo la talla de los zapatos. Aparece un campo de texto obligatorio cuando marca el extra, y su respuesta sale en la reserva y en los correos.'),
                    Forms\Components\TextInput::make('note_label_es')->label('Texto de la pregunta (Español)')->maxLength(160)
                        ->placeholder('Talla de cada par (ej.: 40 y 42)')
                        ->required(fn (Forms\Get $get) => (bool) $get('requires_note'))
                        ->visible(fn (Forms\Get $get) => (bool) $get('requires_note')),
                    Forms\Components\TextInput::make('note_label_en')->label('Texto de la pregunta (Inglés)')->maxLength(160)
                        ->helperText('Si lo dejas vacío, se muestra la pregunta en español.')
                        ->visible(fn (Forms\Get $get) => (bool) $get('requires_note')),
                    Forms\Components\TextInput::make('note_label_pt')->label('Texto de la pregunta (Portugués)')->maxLength(160)
                        ->helperText('Si lo dejas vacío, se muestra la pregunta en español.')
                        ->visible(fn (Forms\Get $get) => (bool) $get('requires_note')),
                ]),

            Forms\Components\Section::make('Dónde se ofrece')
                ->schema([
                    Forms\Components\Select::make('tours')->label('Tours que lo ofrecen')
                        ->relationship('tours', 'title_es')
                        ->multiple()->searchable()->preload()
                        ->helperText('Solo aparecerá en la ficha de los tours que marques aquí.'),
                    Forms\Components\Toggle::make('is_active')->label('Activo (visible para los clientes)')->default(true)
                        ->helperText('Apágalo para ocultar el extra sin borrarlo. Las reservas ya hechas no cambian.'),
                    Forms\Components\TextInput::make('order')->label('Orden')->numeric()->default(0)->minValue(0)
                        ->helperText('Número menor = sale primero.'),
                ])->columns(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('order')
            ->columns([
                Tables\Columns\TextColumn::make('name_es')->label('Extra')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('price')->label('Precio')->money('USD')->sortable(),
                Tables\Columns\TextColumn::make('unit')->label('Se cobra')
                    ->formatStateUsing(fn (?string $state) => Extra::unitLabels()[$state] ?? $state),
                Tables\Columns\TextColumn::make('tours_count')->label('Tours')->counts('tours'),
                Tables\Columns\IconColumn::make('is_active')->label('Activo')->boolean(),
                Tables\Columns\TextColumn::make('order')->label('Orden')->sortable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExtras::route('/'),
            'create' => Pages\CreateExtra::route('/create'),
            'edit' => Pages\EditExtra::route('/{record}/edit'),
        ];
    }
}
