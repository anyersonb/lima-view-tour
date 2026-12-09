<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasEditableSlugField;
use App\Filament\Concerns\HasLocalizedSeoFields;
use App\Filament\Concerns\RoutesRecordsByKey;
use App\Filament\Resources\TourResource\Pages;
use App\Models\Tour;
use App\Support\ImageOptimizer;
use App\Support\ImagePath;
use Filament\Forms;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class TourResource extends Resource
{
    use HasEditableSlugField, HasLocalizedSeoFields, RoutesRecordsByKey;

    protected static ?string $model = Tour::class;

    /**
     * El panel direcciona por id, no por slug.
     *
     * Tour::getRouteKeyName() devuelve 'slug', así que la URL de edición era
     * /admin/tours/{slug}/edit. Con el slug bloqueado eso daba igual; desde
     * que se puede editar (2026-08-25) significaría que renombrar un tour
     * invalida su propia URL de administración y cualquier enlace guardado
     * hacia ella — incluido el que este mismo formulario ofrece para ir a
     * resolver un choque de rutas.
     */
    protected static ?string $recordRouteKeyName = 'id';

    protected static ?string $navigationIcon = 'heroicon-o-globe-americas';

    protected static ?string $navigationGroup = 'Catálogo';

    protected static ?string $navigationLabel = 'Tours';

    protected static ?string $modelLabel = 'Tour';

    protected static ?string $pluralModelLabel = 'Tours';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Tabs::make('Tour')
                    ->columnSpanFull()
                    ->tabs([
                        Tabs\Tab::make('General')
                            ->icon('heroicon-o-information-circle')
                            ->schema([
                                Forms\Components\Grid::make(2)->schema([
                                    Forms\Components\Select::make('region_id')
                                        ->relationship('region', 'name_es')
                                        ->searchable()->preload()
                                        ->label('Región')
                                        ->helperText('Es el "¿Dónde?" del buscador del home. Solo aparecen en el buscador las regiones que tengan al menos un tour publicado.'),
                                    Forms\Components\Select::make('category_id')
                                        ->relationship('category', 'name_es')
                                        ->searchable()->preload()
                                        ->label('Categoría')
                                        ->helperText('Es el "¿Qué quieres vivir?" del buscador del home (cultural, aventura, etc.). Solo aparecen las categorías con al menos un tour publicado.'),
                                ]),
                                Forms\Components\Grid::make(3)->schema([
                                    Forms\Components\TextInput::make('duration')->label('Duración')->placeholder('Full Day')
                                        ->helperText('Escríbela así: "4 horas", "Full Day" o "2 Días". El buscador del home la usa para agrupar: medio día (hasta 5 horas), 1 día o 2 días o más. Si escribes otra cosa, el tour no saldrá al filtrar por duración.'),
                                    Forms\Components\TextInput::make('language')->label('Idiomas')->default('Español / Inglés'),
                                    Forms\Components\TextInput::make('group_type')->label('Tipo de grupo')->default('Grupal'),
                                ]),
                                Forms\Components\Grid::make(2)->schema([
                                    Forms\Components\TagsInput::make('departure_times')
                                        ->label('Varios horarios de salida (opcional)')
                                        ->placeholder('Escribe 09:00 y pulsa Enter')
                                        ->splitKeys([',', ';'])
                                        ->nestedRecursiveRules([
                                            fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                                if (! is_string($value) || \App\Support\DepartureTime::normalizePickerState($value) === null) {
                                                    $fail('Horario inválido. Usa el formato HH:MM en 24 h (por ejemplo 09:00 o 14:30).');
                                                }
                                            },
                                        ])
                                        ->helperText('Solo para tours con más de una salida al día (por ejemplo 09:00 y 14:30). El cliente elegirá uno al reservar. Déjalo VACÍO si el tour sale a una sola hora: entonces se usa "Hora salida".'),
                                    Forms\Components\Toggle::make('allows_same_day')
                                        ->label('Permite reservar para el mismo día')
                                        ->helperText('Permite reservar para el mismo día — solo tours cortos en Lima. Se puede reservar hoy si faltan al menos las horas de margen para el inicio del horario elegido.')
                                        ->default(false)
                                        ->live(),
                                    Forms\Components\TextInput::make('same_day_min_hours')
                                        ->label('Horas de margen para el mismo día (opcional)')
                                        ->numeric()->minValue(0)->maxValue(24)->integer()
                                        ->placeholder((string) \App\Support\BookingCalendar::sameDayMinHours())
                                        ->visible(fn (Forms\Get $get): bool => (bool) $get('allows_same_day'))
                                        ->helperText('Vacío = se usa el margen general (' . \App\Support\BookingCalendar::sameDayMinHours() . ' horas). Escribe otro número solo si este tour necesita más o menos tiempo.'),
                                ]),
                                Forms\Components\Grid::make(3)->schema([
                                    Forms\Components\TimePicker::make('departure_time')
                                        ->label('Hora salida')
                                        ->seconds(false)
                                        ->format('H:i')
                                        ->displayFormat('H:i')
                                        ->native(false)
                                        ->dehydrateStateUsing(fn (mixed $state): ?string => \App\Support\DepartureTime::normalizePickerState($state))
                                        ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                            // Validate what really arrives (H:i, H:i:s or a full datetime from the picker), not a fixed format.
                                            if ($value === null || $value === '') {
                                                return;
                                            }

                                            if (! is_string($value) || \App\Support\DepartureTime::normalizePickerState($value) === null) {
                                                $fail('Hora inválida. Usa el formato HH:MM (24 h).');
                                            }
                                        })
                                        ->helperText('Hora de Lima (24 h). Si se deja vacío se usa '.\App\Support\BookingCalendar::defaultDepartureTime().' para calcular la antelación.'),
                                    Forms\Components\TextInput::make('return_time')->label('Hora retorno')->placeholder('10:30 PM'),
                                    Forms\Components\TextInput::make('max_capacity')->numeric()->label('Capacidad máxima'),
                                ]),
                                Forms\Components\Section::make('Precios y oferta')
                                    ->description('Configura el precio y, opcionalmente, activa una oferta especial.')
                                    ->icon('heroicon-o-tag')
                                    ->schema([
                                        Forms\Components\Grid::make(3)->schema([
                                            Forms\Components\TextInput::make('price')
                                                ->required()
                                                ->numeric()
                                                ->prefix('$')
                                                ->label('Precio actual (AHORA)')
                                                ->helperText('Es el precio que paga el cliente.')
                                                ->reactive(),
                                            Forms\Components\TextInput::make('price_before')
                                                ->numeric()
                                                ->prefix('$')
                                                ->label('Precio antes (oferta)')
                                                ->helperText('Escribe aquí el precio original (más alto que el actual) para activar la OFERTA ESPECIAL con su % de descuento automático. Déjalo VACÍO si el tour NO tiene oferta.')
                                                ->reactive(),
                                            Forms\Components\TextInput::make('currency')
                                                ->required()
                                                ->maxLength(3)
                                                ->default('USD')
                                                ->label('Moneda'),
                                        ]),
                                        Forms\Components\Placeholder::make('discount_preview')
                                            ->label('Vista previa del descuento')
                                            ->content(function (Forms\Get $get): string {
                                                $price = (float) $get('price');
                                                $priceBefore = (float) $get('price_before');

                                                if ($priceBefore <= 0 || $price <= 0) {
                                                    return '— Sin oferta activa (precio antes vacío).';
                                                }

                                                if ($priceBefore <= $price) {
                                                    return '⚠ Sin oferta: el precio antes debe ser MAYOR que el precio actual.';
                                                }

                                                $discount = round((1 - $price / $priceBefore) * 100);

                                                return "✔ OFERTA ESPECIAL -{$discount}% activa — el card mostrará \"ANTES US\${$priceBefore}\" tachado y \"AHORA US\${$price}\".";
                                            }),
                                    ]),
                                Forms\Components\Grid::make(2)->schema([
                                    Forms\Components\TextInput::make('badge_text')->label('Texto del badge (Español)')->placeholder('CUPOS LIMITADOS'),
                                    Forms\Components\TextInput::make('badge_text_en')->label('Texto del badge (Inglés)')->placeholder('LIMITED SPOTS')
                                        ->helperText('Si lo dejas vacío, en la web en inglés se muestra el texto en español.'),
                                    Forms\Components\TextInput::make('badge_text_pt')->label('Texto del badge (Portugués)')->placeholder('VAGAS LIMITADAS')
                                        ->helperText('Si lo dejas vacío, en la web en portugués se muestra el texto en español.'),
                                    Forms\Components\Select::make('badge_type')->label('Tipo de badge')->options([
                                        'warn' => 'Naranja (advertencia)',
                                        'error' => 'Rojo (urgencia)',
                                        'success' => 'Verde (éxito)',
                                    ]),
                                ]),
                                Forms\Components\Section::make('Tarjeta del tour en el Inicio')
                                    ->description('Opcional. Cómo se ve este tour en la tarjeta de "Elige tu experiencia" del Inicio. Si dejas un campo vacío, la tarjeta usa lo de siempre (el título del tour, sus datos y su región). La página del tour no cambia.')
                                    ->icon('heroicon-o-rectangle-stack')
                                    ->collapsible()
                                    ->collapsed()
                                    ->visible(fn () => \App\Support\TourFlags::has('card_title_es'))
                                    ->schema([
                                        Tabs::make('card_langs')->tabs(array_map(
                                            static fn (string $l, string $n): Tabs\Tab => Tabs\Tab::make($n)->schema([
                                                Forms\Components\TextInput::make("card_title_{$l}")
                                                    ->label("Título corto de la tarjeta ({$n})")
                                                    ->maxLength(90)
                                                    ->placeholder($l === 'es' ? 'City Tour Lima + Catacumbas' : null)
                                                    ->helperText($l === 'es'
                                                        ? 'Versión corta del título, solo para la tarjeta. Vacío = se usa el título completo del tour.'
                                                        : 'Vacío = se usa el de español.'),
                                                Forms\Components\TextInput::make("card_location_{$l}")
                                                    ->label("Etiqueta de ubicación ({$n})")
                                                    ->maxLength(60)
                                                    ->placeholder($l === 'es' ? 'ICA + PARACAS' : null)
                                                    ->helperText($l === 'es'
                                                        ? 'Texto que sale sobre la foto (ej.: PACHACÁMAC). Vacío = se usa el nombre de la región del tour.'
                                                        : 'Vacío = se usa el de español.'),
                                                Forms\Components\Repeater::make("card_chips_{$l}")
                                                    ->label("Etiquetas de la tarjeta ({$n}) — máximo 4")
                                                    ->schema([
                                                        Forms\Components\TextInput::make('text')->label('Etiqueta')->required()->maxLength(30)
                                                            ->placeholder('Ej.: 4 horas'),
                                                        Forms\Components\Toggle::make('accent')->label('Resaltar en naranja')->default(false),
                                                    ])
                                                    ->columns(2)
                                                    ->maxItems(4)
                                                    ->defaultItems(0)
                                                    ->reorderable()
                                                    ->addActionLabel('Añadir etiqueta')
                                                    // Blindado: un chip con 'text' no-string (dato viejo/importado) tumbaba la edición del tour (500).
                                                    ->itemLabel(fn (array $state): ?string => is_scalar($state['text'] ?? null) ? (string) $state['text'] : null)
                                                    ->helperText($l === 'es'
                                                        ? 'Palabras cortas bajo el título (4 horas, Recojo, ES / EN, Catacumbas...). Sin etiquetas = se muestran las automáticas (duración, idioma, recojo).'
                                                        : 'Sin etiquetas en este idioma = se usan las de español.'),
                                            ]),
                                            ['es', 'en', 'pt'],
                                            ['Español', 'English', 'Português'],
                                        )),
                                    ]),
                                Forms\Components\Grid::make(3)->schema([
                                    Forms\Components\TextInput::make('rating')->numeric()->step(0.1)->minValue(0)->maxValue(5)->default(0)
                                        ->dehydrateStateUsing(fn ($state) => ($state === null || $state === '') ? 0 : $state)
                                        ->label('Calificación (interna)')
                                        ->helperText('Opcional (0 = sin nota). Ya no se muestra en el sitio: las tarjetas y la ficha usan solo las reseñas reales.'),
                                    Forms\Components\TextInput::make('reviews_count')->numeric()->default(0)->label('# reseñas'),
                                    Forms\Components\TextInput::make('order')->numeric()->default(0)->label('Orden'),
                                    Forms\Components\TextInput::make('featured_order')
                                        ->numeric()
                                        ->minValue(1)
                                        ->nullable()
                                        ->label('Orden en "Más Comprados"')
                                        ->helperText('Posición manual en la sección "Tours más Comprados" del home (1 = primero). Vacío = se ordena solo por número de reservas. Aplica a tours con "Destacado" activo.'),
                                ]),
                                Forms\Components\Grid::make(2)->schema([
                                    Forms\Components\Toggle::make('is_published')->label('Publicado')->default(true),
                                    Forms\Components\Toggle::make('is_featured')->label('Destacado'),
                                    Forms\Components\Toggle::make('show_best_seller')
                                        ->label('Sello "Más reservado" de la ficha')
                                        ->helperText('Muestra u oculta el sello de más reservado en la página del tour (solo si el tour está Destacado).')
                                        ->default(true),
                                    Forms\Components\Toggle::make('show_most_sold')
                                        ->label('Badge "Más vendido"')
                                        ->visible(fn () => \App\Support\TourFlags::has('show_most_sold'))
                                        ->helperText('Muestra el badge "Más vendido" en las tarjetas del home. Apagado por defecto: solo sale en los tours que lo marques.')
                                        ->default(false),
                                    Forms\Components\Toggle::make('show_in_day_trips')
                                        ->label('Mostrar en "Tours de un día desde Lima"')
                                        ->visible(fn () => \App\Support\TourFlags::has('show_in_day_trips'))
                                        ->helperText('Si marcas al menos un tour, en esa sección del home se muestran SOLO los marcados. Si no marcas ninguno, se muestran automáticamente tours de Lima que no estén en «Más vendidos».')
                                        ->default(false),
                                    Forms\Components\Toggle::make('show_top_rated')
                                        ->label('Badge "Mejor valorado"')
                                        ->visible(fn () => \App\Support\TourFlags::has('show_top_rated'))
                                        ->helperText('Muestra el badge "Mejor valorado" en las tarjetas del tour. Apagado por defecto: actívalo solo en los tours que lo merecen.')
                                        ->default(false),
                                    Forms\Components\Toggle::make('show_offer_badge')
                                        ->label('Badge "Oferta especial"')
                                        ->helperText('Muestra u oculta la pastilla OFERTA ESPECIAL −N% (solo aplica si hay precio antes).')
                                        ->default(true),
                                    Forms\Components\Toggle::make('pickup_included')
                                        ->label('Incluye recojo')
                                        ->visible(fn () => \App\Support\TourFlags::has('pickup_included'))
                                        ->helperText('Apagado: ni la tarjeta del listado ni la ficha prometen "Recojo incluido", el checkout no pide hotel de recojo para este tour y los correos omiten el aviso de horario de recojo.')
                                        ->default(true),
                                    Forms\Components\Toggle::make('free_cancellation')
                                        ->label('Cancelación gratuita (hasta 24 h antes)')
                                        ->visible(fn () => \App\Support\TourFlags::has('free_cancellation'))
                                        ->helperText('Apagado: ni la tarjeta del listado ni la ficha ni el checkout prometen "Cancelación gratuita".')
                                        ->default(true),
                                ]),
                            ]),

                        Tabs\Tab::make('Español')
                            ->icon('heroicon-o-language')
                            ->schema([
                                Forms\Components\TextInput::make('title_es')->required()->maxLength(255)->label('Título'),
                                Forms\Components\TextInput::make('subtitle_es')->maxLength(255)->label('Subtítulo'),
                                Forms\Components\Textarea::make('description_es')->rows(6)->label('Descripción')->helperText('Escribe **así** para poner una frase en negrita.'),
                                Forms\Components\Repeater::make('itinerary_es')->label('Itinerario')->schema([
                                    Forms\Components\TextInput::make('time')->label('Hora'),
                                    Forms\Components\TextInput::make('title')->label('Título'),
                                    Forms\Components\Textarea::make('description')->label('Descripción corta')->rows(2),
                                    ...self::itineraryFichaFields(),
                                ])->columns(3)->collapsible()->reorderable(),
                                Forms\Components\TagsInput::make('includes_es')->label('Incluye')->placeholder('Agregar item'),
                                Forms\Components\TagsInput::make('excludes_es')->label('No incluye')->placeholder('Agregar item'),
                                Forms\Components\Textarea::make('recommendations_es')->rows(3)->label('Recomendaciones'),
                                Forms\Components\Textarea::make('notes_es')->rows(3)->label('Notas importantes'),
                                Forms\Components\Repeater::make('faqs_es')->label('Preguntas frecuentes')->schema([
                                    Forms\Components\TextInput::make('question')->label('Pregunta')->required(),
                                    Forms\Components\Textarea::make('answer')->label('Respuesta')->rows(3)->required()->helperText('Escribe **así** para poner en negrita.'),
                                    ...self::faqImageFields(),
                                ])->collapsible()->reorderable()->defaultItems(0)
                                    ->itemLabel(fn (array $state): ?string => $state['question'] ?? null)
                                    ->helperText('Se muestran como acordeón en la página del tour. Déjalo vacío si el tour no lleva FAQs.'),

                                Forms\Components\Section::make('SEO — Español')
                                    ->icon('heroicon-o-magnifying-glass')
                                    ->collapsible()
                                    ->schema([
                                        // Editable desde el 2026-08-25. Estuvo bloqueado en edición
                                        // desde el 2026-07-02 porque renombrarlo dejaba la URL
                                        // indexada en 404; ahora HasLocalizedSlug guarda el slug
                                        // anterior en `slug_redirects` y la dirección vieja responde
                                        // con un 301 sola, así que el motivo del bloqueo ya no existe.
                                        // El choque de rutas lo vigila RouteRegistry en vivo.
                                        static::slugField(Tour::class, 'es', 'slug', 'URL del tour (slug)', required: true),
                                        Forms\Components\TextInput::make('meta_title_es')
                                            ->label('Meta título — Español')
                                            ->maxLength(70)
                                            ->live()
                                            ->helperText(fn (Forms\Get $get): string => static::seoCharHelper($get('meta_title_es'), 50, 60)),
                                        Forms\Components\Textarea::make('meta_description_es')
                                            ->label('Meta descripción — Español')
                                            ->rows(3)
                                            ->maxLength(160)
                                            ->live()
                                            ->helperText(fn (Forms\Get $get): string => static::seoCharHelper($get('meta_description_es'), 150, 160)),
                                        Forms\Components\Textarea::make('schema_jsonld_es')
                                            ->label('Datos estructurados (JSON-LD) — Español')
                                            ->rows(6)
                                            ->helperText('Opcional. Pega solo el objeto JSON (empieza en { y termina en }), sin las etiquetas <script>. Se valida antes de guardar. Si lo dejas vacío, esta página no emite ningún JSON-LD en español.')
                                            ->rules([static::seoJsonLdRule()]),
                                    ]),
                            ]),

                        Tabs\Tab::make('English')
                            ->icon('heroicon-o-language')
                            ->schema([
                                Forms\Components\TextInput::make('title_en')->maxLength(255)->label('Title'),
                                Forms\Components\TextInput::make('subtitle_en')->maxLength(255)->label('Subtitle'),
                                Forms\Components\Textarea::make('description_en')->rows(6)->label('Description'),
                                Forms\Components\Repeater::make('itinerary_en')->label('Itinerary')->schema([
                                    Forms\Components\TextInput::make('time')->label('Time'),
                                    Forms\Components\TextInput::make('title')->label('Title'),
                                    Forms\Components\Textarea::make('description')->label('Short description')->rows(2),
                                    ...self::itineraryFichaFields(),
                                ])->columns(3)->collapsible(),
                                Forms\Components\TagsInput::make('includes_en')->label('Includes'),
                                Forms\Components\TagsInput::make('excludes_en')->label('Excludes'),
                                Forms\Components\Textarea::make('recommendations_en')->rows(3)->label('Recommendations'),
                                Forms\Components\Textarea::make('notes_en')->rows(3)->label('Important notes'),
                                Forms\Components\Repeater::make('faqs_en')->label('Frequently asked questions')->schema([
                                    Forms\Components\TextInput::make('question')->label('Question')->required(),
                                    Forms\Components\Textarea::make('answer')->label('Answer')->rows(3)->required(),
                                    ...self::faqImageFields(),
                                ])->collapsible()->reorderable()->defaultItems(0)
                                    ->itemLabel(fn (array $state): ?string => $state['question'] ?? null)
                                    ->helperText('Shown as an accordion on the tour page. Falls back to Spanish if empty.'),

                                Forms\Components\Section::make('SEO — English')
                                    ->icon('heroicon-o-magnifying-glass')
                                    ->collapsible()
                                    ->schema([
                                        static::slugField(Tour::class, 'en', 'slug_en', 'URL del tour (slug) — English', titleField: 'title_en')
                                            ->unique(ignoreRecord: true),
                                        Forms\Components\TextInput::make('meta_title_en')
                                            ->label('Meta title — English')
                                            ->maxLength(70)
                                            ->live()
                                            ->helperText(fn (Forms\Get $get): string => static::seoCharHelper($get('meta_title_en'), 50, 60)),
                                        Forms\Components\Textarea::make('meta_description_en')
                                            ->label('Meta description — English')
                                            ->rows(3)
                                            ->maxLength(160)
                                            ->live()
                                            ->helperText(fn (Forms\Get $get): string => static::seoCharHelper($get('meta_description_en'), 150, 160)),
                                        Forms\Components\Textarea::make('schema_jsonld_en')
                                            ->label('Structured data (JSON-LD) — English')
                                            ->rows(6)
                                            ->helperText('Optional. Paste only the JSON object, without <script> tags. Validated before saving. If left empty, this page falls back to the Spanish JSON-LD.')
                                            ->rules([static::seoJsonLdRule()]),
                                    ]),
                            ]),

                        Tabs\Tab::make('Português')
                            ->icon('heroicon-o-language')
                            ->schema([
                                Forms\Components\TextInput::make('title_pt')->maxLength(255)->label('Título'),
                                Forms\Components\TextInput::make('subtitle_pt')->maxLength(255)->label('Subtítulo'),
                                Forms\Components\Textarea::make('description_pt')->rows(6)->label('Descrição'),
                                Forms\Components\Repeater::make('itinerary_pt')->label('Roteiro')->schema([
                                    Forms\Components\TextInput::make('time')->label('Hora'),
                                    Forms\Components\TextInput::make('title')->label('Título'),
                                    Forms\Components\Textarea::make('description')->label('Descrição curta')->rows(2),
                                    ...self::itineraryFichaFields(),
                                ])->columns(3)->collapsible(),
                                Forms\Components\TagsInput::make('includes_pt')->label('Inclui')->placeholder('Adicionar item'),
                                Forms\Components\TagsInput::make('excludes_pt')->label('Não inclui')->placeholder('Adicionar item'),
                                Forms\Components\Textarea::make('recommendations_pt')->rows(3)->label('Recomendações'),
                                Forms\Components\Textarea::make('notes_pt')->rows(3)->label('Notas importantes'),
                                Forms\Components\Repeater::make('faqs_pt')->label('Perguntas frequentes')->schema([
                                    Forms\Components\TextInput::make('question')->label('Pergunta')->required(),
                                    Forms\Components\Textarea::make('answer')->label('Resposta')->rows(3)->required(),
                                    ...self::faqImageFields(),
                                ])->collapsible()->reorderable()->defaultItems(0)
                                    ->itemLabel(fn (array $state): ?string => $state['question'] ?? null)
                                    ->helperText('Exibido como acordeão na página do tour. Se vazio, usa o espanhol.'),

                                Forms\Components\Section::make('SEO — Português')
                                    ->icon('heroicon-o-magnifying-glass')
                                    ->collapsible()
                                    ->schema([
                                        static::slugField(Tour::class, 'pt', 'slug_pt', 'URL do tour (slug) — Português', titleField: 'title_pt')
                                            ->unique(ignoreRecord: true),
                                        Forms\Components\TextInput::make('meta_title_pt')
                                            ->label('Meta título — Português')
                                            ->maxLength(70)
                                            ->live()
                                            ->helperText(fn (Forms\Get $get): string => static::seoCharHelper($get('meta_title_pt'), 50, 60)),
                                        Forms\Components\Textarea::make('meta_description_pt')
                                            ->label('Meta descrição — Português')
                                            ->rows(3)
                                            ->maxLength(160)
                                            ->live()
                                            ->helperText(fn (Forms\Get $get): string => static::seoCharHelper($get('meta_description_pt'), 150, 160)),
                                        Forms\Components\Textarea::make('schema_jsonld_pt')
                                            ->label('Dados estruturados (JSON-LD) — Português')
                                            ->rows(6)
                                            ->helperText('Opcional. Cole apenas o objeto JSON, sem as tags <script>. É validado antes de salvar. Se vazio, usa o JSON-LD do espanhol.')
                                            ->rules([static::seoJsonLdRule()]),
                                    ]),
                            ]),

                        Tabs\Tab::make('Comparativa')
                            ->icon('heroicon-o-scale')
                            ->schema([
                                Forms\Components\Toggle::make('comparison.enabled')
                                    ->label('Mostrar bloque comparativo en la página del tour')
                                    ->helperText('Compara este tour ("experiencia premium") contra un tour convencional parecido, para que el visitante entienda la diferencia.')
                                    ->default(false)
                                    ->live(),
                                Forms\Components\Group::make()
                                    ->visible(fn (Forms\Get $get): bool => (bool) $get('comparison.enabled'))
                                    ->schema([
                                        Forms\Components\Select::make('comparison.color')
                                            ->label('Color del fondo')
                                            ->options([
                                                'teal' => 'Teal oscuro + acento naranja (recomendado)',
                                                'orange' => 'Naranja cálido (atardecer)',
                                            ])
                                            ->default('teal')
                                            ->native(false),
                                        Forms\Components\Tabs::make('comparison_lang')
                                            ->tabs([
                                                Forms\Components\Tabs\Tab::make('Español')->schema(
                                                    static::comparisonLocaleFields('es', true)
                                                ),
                                                Forms\Components\Tabs\Tab::make('English')->schema(
                                                    static::comparisonLocaleFields('en', false)
                                                ),
                                                Forms\Components\Tabs\Tab::make('Português')->schema(
                                                    static::comparisonLocaleFields('pt', false)
                                                ),
                                            ]),
                                    ]),
                            ]),

                        Tabs\Tab::make('Imágenes')
                            ->icon('heroicon-o-photo')
                            ->schema([
                                Forms\Components\FileUpload::make('cover_image')
                                    ->image()
                                    ->disk('public')
                                    ->directory('tours/covers')
                                    ->imageEditor()
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    ->validationMessages(['mimetypes' => ImageOptimizer::UPLOAD_TYPE_MESSAGE])
                                    ->saveUploadedFileUsing(ImageOptimizer::saver('tours/covers', 1600, deletePrevious: true, maxSide: 1600))
                                    ->fetchFileInformation(false)
                                    ->helperText(ImageOptimizer::UPLOAD_HELP)
                                    ->label('Imagen de portada'),
                                Forms\Components\FileUpload::make('gallery')
                                    ->multiple()
                                    ->image()
                                    ->disk('public')
                                    ->directory('tours/gallery')
                                    ->reorderable()
                                    ->panelLayout('grid')
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                    ->validationMessages(['mimetypes' => ImageOptimizer::UPLOAD_TYPE_MESSAGE])
                                    ->saveUploadedFileUsing(ImageOptimizer::saver('tours/gallery', 1600, maxSide: 1600))
                                    ->fetchFileInformation(false)
                                    ->helperText(ImageOptimizer::UPLOAD_HELP)
                                    ->label('Galería'),

                                Forms\Components\Section::make('SEO — Imagen y keywords (global, sin idioma)')
                                    ->description('El título/descripción SEO ahora viven por idioma en cada pestaña de idioma (bloque "SEO — [idioma]"). Aquí solo queda lo que se comparte entre los 3 idiomas.')
                                    ->collapsible()
                                    ->schema([
                                        Forms\Components\TagsInput::make('seo_keywords')->label('Keywords'),
                                        Forms\Components\FileUpload::make('seo_image')
                                            ->image()
                                            ->disk('public')
                                            ->directory('tours/seo')
                                            ->imageEditor()
                                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                            ->validationMessages(['mimetypes' => ImageOptimizer::UPLOAD_TYPE_MESSAGE])
                                            ->saveUploadedFileUsing(ImageOptimizer::saver('tours/seo', 1200, deletePrevious: true))
                                            ->fetchFileInformation(false)
                                            ->helperText('Imagen Open Graph — se optimiza a WebP (máx. 1200px). Sube JPG, PNG o WebP; los HEIC/HEIF de iPhone no funcionan: expórtalo a JPG antes.')
                                            ->label('OG Image'),
                                    ]),
                            ]),

                        Tabs\Tab::make('Ficha del tour')
                            ->icon('heroicon-o-clipboard-document-list')
                            ->visible(fn (): bool => \App\Support\TourFlags::has('difficulty_level'))
                            ->schema(self::fichaTabSchema()),
                    ]),
            ]);
    }

    /** Foto opcional de una pregunta frecuente (por ejemplo, el punto de encuentro) con su crédito. Solo JPG, PNG o WebP. */
    protected static function faqImageFields(): array
    {
        return [
            Forms\Components\FileUpload::make('image')
                ->label('Foto de la respuesta (opcional)')
                ->image()
                ->disk('public')
                ->directory('tours/faq')
                ->maxSize(4096)
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->rules([fn (): \Closure => function (string $attribute, $value, \Closure $fail): void {
                    if (is_object($value) && method_exists($value, 'getClientOriginalExtension')) {
                        $ext = strtolower($value->getClientOriginalExtension());
                        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                            $fail("Extensión de archivo no permitida ({$ext}). Solo se aceptan: jpg, jpeg, png, webp.");
                        }
                    }
                }])
                ->saveUploadedFileUsing(ImageOptimizer::saver('tours/faq', 960))
                ->fetchFileInformation(false)
                ->helperText('Se optimiza a WebP. Si la foto tiene licencia (por ejemplo Creative Commons), escribe el crédito abajo: es obligatorio mostrarlo.')
                ->columnSpanFull(),
            Forms\Components\TextInput::make('image_credit')
                ->label('Crédito de la foto')
                ->maxLength(160)
                ->placeholder('Foto de Nombre Apellido · CC BY 2.0')
                ->columnSpanFull(),
            Forms\Components\TextInput::make('image_alt')
                ->label('Descripción de la foto (para lectores de pantalla)')
                ->maxLength(160)
                ->columnSpanFull(),
        ];
    }

    /** Campos extra de cada parada del itinerario (se guardan dentro del mismo JSON del itinerario). */
    protected static function itineraryFichaFields(): array
    {
        return [
            Forms\Components\Select::make('type')
                ->label('Tipo de parada')
                ->options([
                    'transfer' => 'Transporte',
                    'photo' => 'Parada para fotos',
                    'outside' => 'Visita exterior',
                    'walk' => 'Recorrido a pie',
                    'entry' => 'Entrada incluida',
                    'other' => 'Otro (escribe el texto abajo)',
                ])
                ->placeholder('Sin etiqueta')
                ->native(false)
                ->helperText('Etiqueta de color que sale junto a la parada.'),
            Forms\Components\TextInput::make('type_label')
                ->label('Texto de la etiqueta (opcional)')
                ->maxLength(40)
                ->helperText('Si lo escribes, reemplaza al texto estándar del tipo elegido.'),
            Forms\Components\Textarea::make('detail')
                ->label('Texto largo ("Leer más")')
                ->hint('Escribe **así** para poner en negrita')
                ->rows(3)
                ->maxLength(1500)
                ->columnSpanFull()
                ->helperText('Se muestra al pulsar "Leer más" en esa parada. Si lo dejas vacío, la parada no lleva "Leer más".'),
        ];
    }

    /** Pestaña "Ficha del tour": accesos rápidos, dificultad y recojo y retorno. Todo opcional. */
    protected static function fichaTabSchema(): array
    {
        $langs = ['es' => 'Español', 'en' => 'Inglés', 'pt' => 'Portugués'];
        $blocks = [];

        $blocks[] = Forms\Components\Section::make('Extras de este tour')
            ->description('Servicios opcionales que el cliente puede añadir al reservar este tour (traslado, almuerzo...). Se crean y se editan en Catálogo → Extras.')
            ->visible(fn (): bool => \Illuminate\Support\Facades\Schema::hasTable('extras'))
            ->schema([
                Forms\Components\Select::make('extras')
                    ->label('Extras que ofrece este tour')
                    ->relationship('extras', 'name_es')
                    ->multiple()->preload()->searchable(),
            ])->collapsible();

        $difficulty = [Forms\Components\Select::make('difficulty_level')
            ->label('Grado de dificultad')
            ->options(['low' => 'Bajo', 'medium' => 'Medio', 'high' => 'Alto'])
            ->placeholder('Sin indicar')
            ->native(false)];
        foreach ($langs as $l => $n) {
            $difficulty[] = Forms\Components\Textarea::make("difficulty_text_{$l}")
                ->label("Explicación ({$n})")->rows(2)->maxLength(600)
                ->helperText($l === 'es' ? 'Ejemplo: El recorrido incluye una caminata corta por el Centro Histórico. Apta para la mayoría de las personas.' : 'Si lo dejas vacío se muestra el texto en español.');
        }
        $blocks[] = Forms\Components\Section::make('Dificultad del tour')
            ->description('Opcional. Si no eliges un nivel ni escribes texto, el bloque no aparece en la ficha.')
            ->schema($difficulty)->columns(1)->collapsible();

        $quick = [];
        foreach ($langs as $l => $n) {
            $quick[] = Forms\Components\Repeater::make("quick_access_{$l}")
                ->label("Accesos rápidos ({$n})")
                ->schema([
                    Forms\Components\TextInput::make('label')->label('Texto principal')->required()->maxLength(40)->placeholder('Recojo en hotel'),
                    Forms\Components\TextInput::make('detail')->label('Texto secundario')->maxLength(60)->placeholder('Ver cobertura'),
                    Forms\Components\Select::make('target')->label('Lleva a')->required()->native(false)->options([
                        'reserva' => 'Tarjeta de reserva',
                        'itinerario' => 'Itinerario',
                        'incluye' => 'Qué incluye',
                        'recojo' => 'Recojo y retorno',
                        'preguntas' => 'Preguntas frecuentes',
                    ])->default('itinerario'),
                ])->columns(3)->maxItems(3)->defaultItems(0)->collapsible()->reorderable()
                ->itemLabel(fn (array $state): ?string => $state['label'] ?? null);
        }
        $blocks[] = Forms\Components\Section::make('Accesos rápidos (debajo de las fotos)')
            ->description('Hasta 3 botones que llevan a una parte de la ficha (por ejemplo "Recojo en hotel · Ver cobertura"). Si no cargas ninguno, la ficha muestra la duración, el recojo y el idioma automáticamente.')
            ->schema($quick)->collapsible()->collapsed();

        $pickup = [];
        foreach ($langs as $l => $n) {
            $pickup[] = Forms\Components\TextInput::make("pickup_zone_name_{$l}")->label("Nombre de la zona ({$n})")->maxLength(120)
                ->helperText($l === 'es' ? 'Es el título en negrita con el que empieza el primer párrafo. Ejemplo: Miraflores y San Isidro. Si lo dejas vacío se toma la primera frase corta (hasta 40 letras) de "Zona incluida".' : null);
            $pickup[] = Forms\Components\Textarea::make("pickup_zone_included_{$l}")->label("Zona incluida ({$n})")->rows(3)
                ->helperText($l === 'es' ? 'Ejemplo: El recojo y retorno están incluidos para hoteles en Miraflores y San Isidro. Si te alojas en Barranco, consúltanos por WhatsApp. (Escribe **así** para poner en negrita.)' : null);
            $pickup[] = Forms\Components\Textarea::make("pickup_zone_outside_{$l}")->label("Fuera de la zona ({$n})")->rows(3)
                ->helperText($l === 'es' ? 'Ejemplo: Si tu alojamiento queda fuera de la zona, te recogemos en el Parque del Amor, debajo de **El Beso**. (Escribe **así** para poner en negrita.)' : null);
            $pickup[] = Forms\Components\Textarea::make("pickup_confirmation_{$l}")->label("Confirmación de recojo ({$n})")->rows(3)
                ->helperText($l === 'es' ? 'Ejemplo: Te confirmaremos por WhatsApp la hora exacta de recojo el día anterior.' : null);
            $pickup[] = Forms\Components\TextInput::make("pickup_maps_label_{$l}")->label("Texto del enlace a Google Maps ({$n})")->maxLength(120)
                ->helperText($l === 'es' ? 'Ejemplo: Ver la escultura El Beso en Google Maps' : null);
        }
        $pickup[] = Forms\Components\TextInput::make('pickup_maps_url')->label('Enlace de Google Maps (punto de encuentro)')
            ->url()->maxLength(500)->columnSpanFull()
            ->helperText('Pega el enlace completo (https://...). Es el mismo para todos los idiomas.');
        $blocks[] = Forms\Components\Section::make('Recojo y retorno')
            ->description('Opcional. Si no completas nada aquí, la ficha sigue mostrando el texto de "Notas importantes" dentro de la tarjeta "Recojo y retorno". Los horarios de salida se toman solos de "Varios horarios de salida" / "Hora salida".')
            ->schema($pickup)->columns(1)->collapsible();

        return $blocks;
    }

    /**
     * Campos del bloque comparativo para un idioma. Solo español es obligatorio;
     * inglés y portugués caen a español si se dejan vacíos.
     */
    protected static function comparisonLocaleFields(string $loc, bool $primary): array
    {
        $hint = $primary ? null : 'Opcional. Si lo dejas vacío se usa el español.';

        return [
            Forms\Components\TextInput::make("comparison.badge_{$loc}")
                ->label('Etiqueta superior')
                ->placeholder('EXPERIENCIA EXCLUSIVA')
                ->maxLength(60)
                ->helperText($hint),
            Forms\Components\Grid::make(2)->schema([
                Forms\Components\TextInput::make("comparison.title_{$loc}")
                    ->label('Título (parte en blanco)')
                    ->placeholder('La única experiencia que incluye')
                    ->maxLength(120),
                Forms\Components\TextInput::make("comparison.title_hl_{$loc}")
                    ->label('Título (parte resaltada en naranja)')
                    ->placeholder('atardecer y picnic en el desierto')
                    ->maxLength(120),
            ]),
            Forms\Components\Textarea::make("comparison.intro_{$loc}")
                ->label('Párrafo introductorio')
                ->placeholder('No todos los tours se quedan para vivir el momento más mágico del día...')
                ->rows(3),
            Forms\Components\Grid::make(2)->schema([
                Forms\Components\TextInput::make("comparison.conv_title_{$loc}")
                    ->label('Título columna izquierda')
                    ->placeholder('TOUR CONVENCIONAL')
                    ->maxLength(60),
                Forms\Components\TextInput::make("comparison.prem_title_{$loc}")
                    ->label('Título columna derecha')
                    ->placeholder('NUESTRA EXPERIENCIA PREMIUM')
                    ->maxLength(60),
            ]),
            Forms\Components\Grid::make(2)->schema([
                Forms\Components\TagsInput::make("comparison.conv_{$loc}")
                    ->label('Ítems tour convencional (❌)')
                    ->placeholder('Agregar ítem')
                    ->helperText('Lo que ofrece el tour parecido/genérico.'),
                Forms\Components\TagsInput::make("comparison.prem_{$loc}")
                    ->label('Ítems experiencia premium (✓)')
                    ->placeholder('Agregar ítem')
                    ->helperText('Lo que hace único a ESTE tour.'),
            ]),
            Forms\Components\Textarea::make("comparison.footer_{$loc}")
                ->label('Frase destacada final')
                ->placeholder('El 95% de los viajeros se pierde el atardecer en Huacachina. Tú no seas uno de ellos.')
                ->rows(2),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('order')
            ->columns([
                Tables\Columns\ImageColumn::make('cover_image')
                    ->getStateUsing(fn ($record) => ImagePath::url($record->cover_image))
                    ->square()
                    ->size(60)
                    ->label(''),
                Tables\Columns\TextColumn::make('title_es')
                    ->searchable()->limit(40)
                    ->label('Título'),
                Tables\Columns\TextColumn::make('region.name_es')
                    ->badge()->color('info')
                    ->label('Región'),
                Tables\Columns\TextColumn::make('category.name_es')
                    ->badge()->color('gray')
                    ->label('Categoría'),
                Tables\Columns\TextColumn::make('price')
                    ->money('USD')->sortable()
                    ->label('Precio'),
                Tables\Columns\IconColumn::make('has_offer')
                    ->label('Oferta')
                    ->getStateUsing(fn ($record): bool => filled($record->price_before) && (float) $record->price_before > (float) $record->price)
                    ->boolean()
                    ->trueIcon('heroicon-o-tag')
                    ->falseIcon('heroicon-o-minus')
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->tooltip(fn ($record): string => filled($record->price_before) && (float) $record->price_before > (float) $record->price
                        ? 'OFERTA ESPECIAL -'.round((1 - (float) $record->price / (float) $record->price_before) * 100).'%'
                        : 'Sin oferta'
                    ),
                Tables\Columns\TextColumn::make('rating')
                    ->numeric(decimalPlaces: 1)->sortable()
                    ->label('★'),
                Tables\Columns\IconColumn::make('is_featured')
                    ->boolean()
                    ->label('Destacado'),
                Tables\Columns\IconColumn::make('is_published')
                    ->boolean()
                    ->label('Publicado'),
                Tables\Columns\TextColumn::make('order')
                    ->sortable()
                    ->label('#'),
                Tables\Columns\TextInputColumn::make('featured_order')
                    ->type('number')
                    ->rules(['nullable', 'integer', 'min:1'])
                    ->sortable()
                    ->label('# Más Comprados')
                    ->tooltip('Posición en "Más Comprados" del home: 1 = primero, 2 = segundo… Deja vacío para que se ordene solo por número de reservas.'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('region_id')
                    ->relationship('region', 'name_es')
                    ->label('Región'),
                Tables\Filters\SelectFilter::make('category_id')
                    ->relationship('category', 'name_es')
                    ->label('Categoría'),
                Tables\Filters\TernaryFilter::make('is_published')->label('Publicado'),
                Tables\Filters\TernaryFilter::make('is_featured')->label('Destacado'),
                Tables\Filters\TrashedFilter::make(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\ForceDeleteBulkAction::make(),
                    Tables\Actions\RestoreBulkAction::make(),
                ]),
            ])
            ->reorderable('order');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTours::route('/'),
            'create' => Pages\CreateTour::route('/create'),
            'edit' => Pages\EditTour::route('/{record}/edit'),
        ];
    }
}
