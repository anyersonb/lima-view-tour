<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RegionResource\Pages;
use App\Filament\Resources\RegionResource\RelationManagers;
use App\Models\Region;
use App\Support\ImageOptimizer;
use App\Support\ImagePath;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class RegionResource extends Resource
{
    protected static ?string $model = Region::class;

    protected static ?string $navigationIcon = 'heroicon-o-map';
    protected static ?string $navigationGroup = 'Catálogo';
    protected static ?string $navigationLabel = 'Regiones';
    protected static ?string $modelLabel = 'Región';
    protected static ?string $pluralModelLabel = 'Regiones';
    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('slug')
                    ->required()
                    ->maxLength(255),
                Forms\Components\TextInput::make('name_es')
                    ->required()
                    ->maxLength(255)
                    ->label('Nombre (Español)'),
                Forms\Components\TextInput::make('name_en')
                    ->maxLength(255)
                    ->label('Name (English)'),
                Forms\Components\TextInput::make('name_pt')
                    ->maxLength(255)
                    ->label('Nome (Português)'),
                Forms\Components\Textarea::make('description_es')
                    ->label('Descripción (Español)')
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('description_en')
                    ->label('Description (English)')
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('description_pt')
                    ->label('Descrição (Português)')
                    ->columnSpanFull(),
                Forms\Components\FileUpload::make('hero_image')->label('Imagen principal')
                    ->disk('public')
                    ->directory('regions/hero')
                    ->fetchFileInformation(false)
                    ->image()
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->validationMessages(['mimetypes' => ImageOptimizer::UPLOAD_TYPE_MESSAGE])
                    ->helperText(ImageOptimizer::UPLOAD_HELP)
                    // Se convierte a WebP (máx. 1600 px de lado largo, calidad 82). No toca las imágenes ya guardadas.
                    ->saveUploadedFileUsing(ImageOptimizer::saver('regions/hero', 1600, 82, 'public', false, 1600)),
                Forms\Components\TextInput::make('image_alt_es')
                    ->maxLength(255)
                    ->label('Descripción de la imagen (Español)')
                    ->helperText('Texto que leen los buscadores y los lectores de pantalla. Ejemplo: "Tours en Lima – Plaza Mayor y Catedral de Lima". Si lo dejas vacío se genera solo: "Tours en {nombre de la región}".'),
                Forms\Components\TextInput::make('image_alt_en')
                    ->maxLength(255)
                    ->label('Descripción de la imagen (English)')
                    ->helperText('Ejemplo: "Tours in Lima – Main Square and Lima Cathedral". Si lo dejas vacío se genera solo: "Tours in {region name}".'),
                Forms\Components\TextInput::make('image_alt_pt')
                    ->maxLength(255)
                    ->label('Descripción de la imagem (Português)')
                    ->helperText('Ejemplo: "Tours em Lima – Praça Maior e Catedral de Lima". Si lo dejas vacío se genera solo: "Tours em {nome da região}".'),
                Forms\Components\TextInput::make('eyebrow_es')
                    ->maxLength(255)
                    ->label('Eyebrow (Español)'),
                Forms\Components\TextInput::make('eyebrow_en')
                    ->maxLength(255)
                    ->label('Eyebrow (English)'),
                Forms\Components\TextInput::make('eyebrow_pt')
                    ->maxLength(255)
                    ->label('Eyebrow (Português)'),
                Forms\Components\Toggle::make('is_active')
                    ->required(),
                Forms\Components\TextInput::make('order')
                    ->required()
                    ->numeric()
                    ->default(0),
                Forms\Components\TextInput::make('seo_title')
                    ->label('Meta title (los 3 idiomas)')
                    ->maxLength(255)
                    ->helperText('Se aplica al listado de esta región en los tres idiomas por igual. Para un title distinto por idioma usa Configuración → SEO → Metas por página, que tiene prioridad sobre este campo.'),
                Forms\Components\TextInput::make('seo_description')
                    ->label('Meta description (los 3 idiomas)')
                    ->maxLength(320)
                    ->helperText('Mismo criterio que el title: la meta por idioma de Configuración → SEO manda sobre esto.'),
                Forms\Components\FileUpload::make('seo_image')->label('Imagen para redes (SEO)')
                    ->disk('public')
                    ->directory('regions/seo')
                    ->fetchFileInformation(false)
                    ->image()
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->validationMessages(['mimetypes' => ImageOptimizer::UPLOAD_TYPE_MESSAGE])
                    ->helperText('Es la imagen que aparece al compartir esta categoría en WhatsApp, Facebook, etc. Si no subes ninguna se usa la imagen genérica del sitio. '.ImageOptimizer::UPLOAD_HELP)
                    ->saveUploadedFileUsing(ImageOptimizer::saver('regions/seo', 1600, 82, 'public', false, 1600)),
                Forms\Components\Section::make('Contenido SEO')
                    ->description('Texto que se muestra debajo de las tarjetas de tours de esta categoría. Ayuda a posicionar en Google. Si lo dejas vacío no se muestra nada.')
                    ->collapsible()
                    ->columnSpanFull()
                    ->schema([
                        Forms\Components\Tabs::make('Idiomas')->tabs([
                            self::seoContentTab('es', 'Español'),
                            self::seoContentTab('en', 'English'),
                            self::seoContentTab('pt', 'Português'),
                        ]),
                    ]),
            ]);
    }

    private static function seoContentTab(string $locale, string $label): Forms\Components\Tabs\Tab
    {
        return Forms\Components\Tabs\Tab::make($label)->schema([
            Forms\Components\RichEditor::make("seo_content_{$locale}")
                ->label("Contenido SEO ({$label})")
                ->toolbarButtons(['h2', 'h3', 'bold', 'italic', 'link', 'bulletList', 'orderedList', 'undo', 'redo'])
                ->helperText('Texto que se muestra debajo de las tarjetas de tours de esta categoría. Ayuda a posicionar en Google. Si lo dejas vacío no se muestra nada. Usa Título (H2) para los apartados y Subtítulo (H3) dentro de ellos; el título principal de la página ya existe. Si en este idioma lo dejas vacío, se muestra el de español.')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('slug')
                    ->label('Enlace (slug)')
                    ->searchable(),
                Tables\Columns\TextColumn::make('name_es')
                    ->label('Nombre (ES)')
                    ->searchable(),
                Tables\Columns\TextColumn::make('name_en')
                    ->label('Nombre (EN)')
                    ->searchable(),
                Tables\Columns\ImageColumn::make('hero_image')
                    ->label('Imagen principal')
                    ->getStateUsing(fn ($record) => ImagePath::url($record->hero_image)),
                Tables\Columns\TextColumn::make('eyebrow_es')
                    ->label('Antetítulo (ES)')
                    ->searchable(),
                Tables\Columns\TextColumn::make('eyebrow_en')
                    ->label('Antetítulo (EN)')
                    ->searchable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Activo')
                    ->boolean(),
                Tables\Columns\TextColumn::make('order')
                    ->label('Orden')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('seo_title')
                    ->label('Título SEO')
                    ->searchable(),
                Tables\Columns\TextColumn::make('seo_description')
                    ->label('Descripción SEO')
                    ->searchable(),
                Tables\Columns\ImageColumn::make('seo_image')
                    ->label('Imagen SEO')
                    ->getStateUsing(fn ($record) => ImagePath::url($record->seo_image)),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Creado el')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Actualizado el')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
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
            'index' => Pages\ListRegions::route('/'),
            'create' => Pages\CreateRegion::route('/create'),
            'edit' => Pages\EditRegion::route('/{record}/edit'),
        ];
    }
}
