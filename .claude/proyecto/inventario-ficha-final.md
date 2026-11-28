# Inventario de la ficha final de tour (plantilla para TODOS los tours)

Diseño: `Downloads/Lima_View_Tours_City_Tour_Ficha_Final(1).html` (versión sin base64: `scratchpad/interna/final1.stripped`, texto en `final1.txt`).
Reemplaza a: `resources/views/tours/show.blade.php` + `public/css/ficha.css` (ficha del 24-nov sobre otro diseño).
Fecha del inventario: 2026-11-28. Autor: programación (backend). La maquetación consume los datos de la sección 4.

Leyenda de origen del dato:
- EXISTE = ya hay campo/Setting/relación (se indica cuál).
- NUEVO = campo/tabla creado en esta tarea (administrable desde el panel).
- MAQUETA = dato de ejemplo del diseño, NO se publica.

---------------------------------------------------------------------------------------------------

## 0. Elementos de la maqueta que NO se publican (dato de demostración)

| Elemento del diseño | Qué se hace |
|---|---|
| Franja superior "Diseño final interactivo · Reservas de prueba" | No se publica |
| Carrito de la maqueta ("Checkout de prueba", "Esta vista es una demostración; no realiza cobros…", "Continuar al checkout de prueba") | Se usa el carrito real (`/carrito`, checkout Culqi) |
| Reseñas de ejemplo: puntuación 4.9, barras 82 % / 12 % / 4 % / 1 % / 1 %, "Calificación de ejemplo en la maqueta", Dayanne H., Walter C., Angela G., "MAQUETA VISUAL · Puntuación, opiniones y fotos de ejemplo", "Por ahora no hay opiniones de ejemplo para este filtro" | Salen de `Tour::reviewStats()` y de las reseñas publicadas del tour (Testimonial). Sin reseñas: no se pinta el bloque de puntuación |
| "5,01 reseña del tour" (cabecera) | Idem: `reviewStats()`; sin reseñas no se muestra |
| Chip "Precios de ejemplo" en la ventana de extras | No se publica |
| Precios de los extras (US$40 vehículo, US$15 persona, US$12 adulto) y textos Traslado/Almuerzo/Pisco sour | Ejemplo. NO se cargan en producción: los extras se crean a mano en el admin. Seeder SOLO local (`LocalExtrasSeeder`), con `is_active = false` salvo en local |
| Teléfono "+51 910 395 153" y `wa.me/51910395153` | Se usa el Setting `whatsapp` (fallback `contact_phone`/`LegalInfo::phone()`); en la vista, `$ficha['whatsapp_url']` |
| Precios US$30 / US$40 −25 %, y tarjetas relacionadas (Pachacámac US$30, Paracas US$70, Full Day US$150) | Precio real del tour (`price`, `price_before`) y relacionados reales |
| Textos del City Tour (itinerario, FAQ, incluye, recojo en Parque del Amor / El Beso, enlace Maps) | Contenido de ejemplo del City Tour. Cada tour carga el suyo; el City Tour se carga a mano en prod desde el admin |
| Pago "50 % / pagar después" | No existe en el diseño ni se muestra: solo 100 % (`config booking.only_full_payment = true`) |
| Foto "Jonny Green · CC BY 2.0" en la FAQ de recojo | Imagen de la maqueta; si se quiere, va en la respuesta de la FAQ del tour (texto) |
| Enlaces absolutos a `limaviewtours.com/...` dentro del diseño | Se generan con `route()` / helpers |

---------------------------------------------------------------------------------------------------

## 1. Estructura de la página (de arriba abajo)

### 1.1 Cabecera del sitio (header, idioma ES/EN/PT, carrito con contador, "Ingresar", menú móvil)
- Ya es el `layouts.app` real (idiomas, carrito, cuenta de cliente). NO forma parte de la ficha. Origen: EXISTE.

### 1.2 Migas de pan: Inicio › Tours en {región} › {tour}
- Región: `Tour->region` (`name_es/en/pt`) — EXISTE. Título: `Tour->localized('title')` — EXISTE.

### 1.3 Título (H1) y galería
- Título H1: `title_{es,en,pt}` — EXISTE.
- Foto principal grande + 2 miniaturas (`#thumb1`, `#thumb2`) con contador "1 / 5" y botón "Ver las 5 fotos ⤢": `Tour->gallery` / `gallery_urls` / `cover_url` — EXISTE. Alt de cada foto: título + n.
- Estados: sin fotos extra (solo principal), 1 miniatura, 2 miniaturas.
- **Ventana "Ver fotos"** (`<dialog id="photoModal">`): botón cerrar ×, flechas ‹ ›, foto grande, pie con descripción y contador. Origen: gallery — EXISTE.
- Valoración bajo el título: estrellas + "{n} reseña(s) del tour" + flecha → ancla a #resenas. Origen: `reviewStats()` — EXISTE. Estado: sin reseñas = no se pinta.

### 1.4 Accesos rápidos (3 chips con flecha ↘ que saltan a una sección)
Diseño: "Recojo en hotel · Ver cobertura" (→ #recojo), "Catacumbas · Entrada incluida" (→ #itinerario/#incluye), "4 horas · Tour compartido · ES/EN" (→ #reserva).
- Origen hoy: la ficha de 24-nov deducía chips de `duration`, `pickup_included`, `language`, `card_chips`.
- **NUEVO** `quick_access_{es,en,pt}` (JSON, repetidor en el admin): cada chip = título + detalle + a qué sección salta (Reserva / Itinerario / Qué incluye / Recojo y retorno / Preguntas). Hasta 3.
- Fallback (tour sin chips cargados): duración (`duration`) + "Recojo en hotel" si `pickup_included` + idioma/tipo de grupo (`language`, `group_type`). Un tour sin nada no se ve roto.

### 1.5 "¿Por qué reservar este tour?" (descripción)
- Texto: `subtitle_{l}` / `description_{l}` — EXISTE (el texto largo sigue en el HTML dentro de un `<details>` para no perder contenido indexable).
- Enlaces "Ver recorrido ↓" (→ #itinerario) y "¿Tienes dudas? Ver preguntas frecuentes ↓" (→ #preguntas; solo si hay FAQs). Origen: texto de interfaz `lang/*`.

### 1.6 Tarjeta de reserva (columna derecha en escritorio; abajo en móvil, ancla #reserva)
| Elemento | Origen |
|---|---|
| "Precio por persona" + precio + precio tachado + "−25 %" | `price`, `price_before`, `discount_percent`, `show_offer_badge` — EXISTE |
| Línea "Entrada, guía y transporte incluidos" (bajo el precio) | Sin campo nuevo: se arma con los primeros ítems de `includes_{l}` (`$ficha['includes']`); sin lista no se pinta. Decisión de maquetación si prefiere un texto fijo |
| "✓ Salidas diarias confirmadas" | Texto de interfaz; se muestra solo si el tour no tiene días bloqueados semanales (`BlockedDate::blockedWeekdaysFor`) — EXISTE |
| **Fecha del tour**: input fecha con placeholder "Selecciona una fecha" + icono calendario | `BookingCalendar::earliestDate()`, fechas bloqueadas `BlockedDate` — EXISTE. Estados: vacío (placeholder), elegida, bloqueada, error de servidor |
| **Hora de salida · Lima**: botones "9:00 a. m. · Mañana" / "2:30 p. m. · Tarde" (aria-pressed) + aviso de estado (`#slotStatus`: sin cupos hoy, etc.) | `departure_times` / `departure_time` + `BookingCalendar::availability()` — EXISTE (ya hay `tours.partials.slot-picker`) |
| **Viajeros**: Adultos (− n +) y Niños (− n +) | `adults`, `children` del carrito — EXISTE (ver sección 3.2: el niño paga igual) |
| **Añadir extras opcionales ＋** + resumen del extra elegido | NUEVO: tabla `extras` + pivote `extra_tour` (sección 2) |
| **Total de la reserva** | Calculado: (adultos + niños) × precio + extras. Servidor es la autoridad (`ExtraPricing`) |
| **Añadir al carrito →** | `POST cart.store` — EXISTE (acepta `extras[]` nuevo) |
| **✓ Cancelación gratuita** "Con más de 24 horas de anticipación. Consulta los plazos de cambio y devolución ↗" | `free_cancellation` (EXISTE); enlace a la ruta `legal.refund` (EXISTE) |
| Aviso de mismo día / hora límite (`notice`) | `BookingCalendar::nextDayCutoffLabel()`, `availability()['same_day']` — EXISTE |
| Prueba social "N viajeros reservaron esta semana" | `SocialProof::displayable()` — EXISTE (solo si es real) |
| NO existe: selector 100 % / 50 % / pagar después | No se muestra (solo 100 %) |

### 1.7 Itinerario (ancla #itinerario)
- Título, subtítulo "Estas son las paradas habituales…": texto de interfaz.
- **Grado de dificultad** (`#movilidad`): etiqueta "Bajo" + descripción. **NUEVO** `difficulty_level` (bajo/medio/alto, nullable) + `difficulty_text_{es,en,pt}`. Sin nivel y sin texto: el bloque no se pinta.
- Lista de paradas numeradas. Por parada: número, título, **tipo/etiqueta** (chip con tono: Transporte `transfer`, Parada para fotos `photo`, Visita exterior `outside`, Recorrido a pie `walk`, Entrada incluida `entry`), texto corto, **"Leer más sobre {parada}"** que despliega texto largo (estado cerrado/abierto, aria-expanded).
  - Origen hoy: `itinerary_{l}` = JSON `[{time,title,description}]` — EXISTE (la hora ya no se usa en el diseño nuevo pero se conserva si viene).
  - **NUEVO** claves dentro del mismo JSON (no requiere migración): `type` (select: transporte / foto / exterior / a pie / entrada / otro) , `type_label` (texto libre opcional que reemplaza al estándar), `detail` (texto largo para "Leer más"). Una parada sin `detail` no muestra "Leer más"; sin `type` no muestra chip.
- "Ver itinerario completo ↓" (muestra desde la parada 5 en adelante; estado plegado/desplegado): se aplica si hay más de 4 paradas — lógica de vista.
- Última parada típica "Retorno al punto de recojo" (tipo Transporte): es una parada más del itinerario del tour (dato cargado por el cliente).

### 1.8 Qué incluye tu reserva (ancla #incluye)
- Dos columnas "Incluido · Dentro del precio del tour" (✓) y "No incluido · Gastos por tu cuenta" (×).
- Origen: `includes_{l}` y `excludes_{l}` — EXISTE. Sin lista: la columna no se pinta.
- Las recomendaciones (`recommendations_{l}`) de la ficha anterior no salen en el diseño nuevo: se entregan en `$ficha['recommendations']` por si la maquetación las quiere (desplegable) — EXISTE.

### 1.9 Recojo y retorno (ancla #recojo)
Tarjeta con ícono de ubicación y párrafos con encabezado en negrita:
1. **Zona incluida** ("Miraflores y San Isidro. El recojo y retorno están incluidos…"; con enlace "consúltanos por WhatsApp" prearmado).
2. **Fuera de la zona** ("Si tu alojamiento queda fuera de la zona… te recogemos en el Parque del Amor…").
3. **Horarios de salida** ("9:00 a. m. y 2:30 p. m. (hora de Lima)") — se calcula de `departure_times`/`departure_time` (EXISTE); no se carga a mano.
4. **Confirmación de recojo** ("Te confirmaremos por WhatsApp la hora exacta el día anterior…").
5. Enlace "Ver la escultura El Beso en Google Maps ↗" (texto + URL).
- **NUEVO** (por tour, por idioma): `pickup_zone_included_{l}`, `pickup_zone_outside_{l}`, `pickup_confirmation_{l}`, `pickup_maps_label_{l}`; y global por tour `pickup_maps_url` (solo http/https).
- **Fallback obligatorio**: si el tour NO tiene ninguno de los campos nuevos, el texto actual de "Notas importantes" (`notes_{l}`, el `$notesReal` de la ficha anterior que el cliente ya cargó en prod) sigue saliendo DENTRO de la tarjeta (`$ficha['pickup']['fallback_notes']`), con los horarios de salida calculados. Con `pickup_included = false` la tarjeta no se muestra (queda solo `notes` como nota general, `$ficha['notes']`).
- Mapa de zonas del Setting `pickup_zones` (Google Maps): ya existía en la ficha anterior; el diseño nuevo no lo muestra → se entrega `$ficha['pickup']['zones']` por si se conserva. Decisión de maquetación.

### 1.10 Reseñas (ancla #resenas) — "Historias contadas por nuestros viajeros."
- Panel de puntuación: promedio + estrellas + "Ver reseñas ›" (enlace a /reseñas) + 5 barras por estrella con %. Origen: `Tour::reviewStats()` (average, total, distribution[5..1].percent) — EXISTE.
- Filtros (botones con aria-pressed): fila 1 plataforma: Todos / Google / Tripadvisor / Viator; fila 2: destino Lima / Ica / Cusco + "Con fotos".
  - Plataforma: `Testimonial.source` — EXISTE. Destino: región del tour de la reseña (`tour->region`) — EXISTE. Con fotos: `Testimonial.photos` (JSON) no vacío — EXISTE.
  - Solo se pintan los filtros que tienen al menos 1 reseña (`$ficha['reviews']['filters']`).
- Tarjetas de reseña: avatar, nombre, estrellas, "Tour · mes año", texto, foto/s (abre ventana de foto `#refPhotoDialog`). Origen: Testimonial (`name`, `rating`, `quote`, `review_date`, `photos`, `avatar`, `tour`) — EXISTE.
- Estados: lista vacía filtrada (mensaje "No hay opiniones para este filtro"), sin reseñas (bloque completo oculto; queda el formulario "Escribe tu reseña" existente `tours.review.store`).
- **Ventana de foto de reseña** (`<dialog id="refPhotoDialog">`): foto ampliada + cerrar.
- Sello Tripadvisor (Setting `tripadvisorStamp`) — EXISTE, opcional.

### 1.11 Preguntas frecuentes (ancla #preguntas)
- Acordeón `<details>` con pregunta/respuesta: `faqs_{l}` — EXISTE. Pie "¿Tienes otras preguntas? Escríbenos por WhatsApp ↗": Setting `whatsapp` con mensaje prearmado (título del tour) — EXISTE (`TourSheet::whatsappUrl`).
- Sin FAQs: la sección y los enlaces "Ver preguntas frecuentes" no se muestran.

### 1.12 Relacionados "Más experiencias desde Lima" (ancla #cruzada)
- Tarjetas: foto, título, "duración · categoría", precio + tachado "/ persona", "Ver experiencia →". Origen: `related` (misma región; completa con otros publicados) — EXISTE. Título de sección: "Más experiencias desde {región}" — se arma con `Region.name_l`.

### 1.13 Barra fija móvil (`.sticky`)
- Precio "US$30 por persona" + botón WhatsApp (ícono) + botón "Ver fechas →" (hace scroll a #reserva). Origen: `price`, Setting `whatsapp` — EXISTE. Estados: se oculta cuando la tarjeta de reserva está visible (comportamiento de maquetación).

### 1.14 Ventanas / sheets (dialog) y paneles
| Ventana | Contenido | Datos |
|---|---|---|
| Galería ("Ver las N fotos") | Foto grande, ‹ ›, cerrar, pie | gallery — EXISTE |
| Foto de reseña | Foto ampliada | Testimonial.photos — EXISTE |
| **Extras para tu {tour}** (`#extrasDialog`) | Lista de extras (checkbox + nombre, descripción, chip, precio + unidad). Al marcar un extra de traslado: select "Trayecto" (Hotel → aeropuerto / Aeropuerto → hotel), "Fecha del traslado", "Hora de Lima". "Total de extras" en vivo y "Guardar selección" | **NUEVO** extras + pivote (sección 2). Total en vivo = ayuda visual; el precio real lo recalcula el servidor |
| Carrito (cajón lateral "Tu carrito") | Filas, total, "Continuar", "Seguir explorando", "Vaciar" | Se mantiene el carrito/checkout REAL del sitio (no se implementa el cajón de la maqueta salvo que la maquetación lo pida; los datos están en `cart.summary`) |
| Checkout de prueba (`#checkoutDialog`) | Demostración | NO se publica |

### 1.15 Datos estructurados / SEO de la ficha
- JSON-LD (`TourJsonLd`), metas por idioma, hreflang, canonical: se mantienen sin cambios (EXISTE). La plantilla nueva debe seguir incluyéndolos desde el layout/`@push` actuales.

---------------------------------------------------------------------------------------------------

## 2. Campos y tablas NUEVOS (administrables)

### 2.1 Tabla `extras` (nueva) + pivote `extra_tour`
`name_{es,en,pt}`, `description_{es,en,pt}`, `tag_{es,en,pt}` (chip), `price` (USD), `unit` (`per_person` | `per_adult` | `per_vehicle`), `requires_transfer_details` (pide trayecto + fecha + hora), `is_active`, `order`. Pivote: asignación por tour.
Panel: Catálogo → "Extras (servicios opcionales)".

### 2.2 Columnas nuevas en `tours` (todas nullable, aditivas)
`quick_access_{es,en,pt}` (json), `difficulty_level` (string), `difficulty_text_{es,en,pt}`, `pickup_zone_included_{l}`, `pickup_zone_outside_{l}`, `pickup_confirmation_{l}`, `pickup_maps_label_{l}`, `pickup_maps_url`.
Más: claves `type`, `type_label`, `detail` dentro de cada parada de `itinerary_{l}` (JSON existente).

### 2.3 Columnas nuevas en `bookings`
`extras` (json, snapshot: nombre, unidad, precio, cantidad, total, datos del traslado), `extras_total` (decimal). `total_price` YA incluye extras.

---------------------------------------------------------------------------------------------------

## 3. Reglas de negocio

### 3.1 Pago: solo 100 %
`config('booking.only_full_payment')` = true por defecto (EXISTE, `PaymentPlan::onlyFull()`); el checkout ya ofrece solo `full`. La ficha no muestra 50 % ni "pagar después".

### 3.2 Niños
Estado verificado antes del cambio: el carrito guarda `adults`, `children`, `quantity = adults + children`, `subtotal = unit_price × quantity` (CartService); la reserva guarda `adults`, `children`, `unit_price`, `total_price`; Culqi cobra `cart->total()`. Es decir, el niño YA paga igual que el adulto. Se añade test de regresión y se muestra en correos/seguimiento "N adultos + M niños".

### 3.3 Extras: precio en servidor
Unidades: `per_person` = (adultos + niños) × precio; `per_adult` = adultos × precio; `per_vehicle` = 1 × precio. El cliente solo manda `id` (+ trayecto/fecha/hora); nunca el precio. Se rechaza: extra inactivo, extra no asignado al tour, id repetido, datos del traslado incompletos/invalidos. Se recalcula al cambiar pasajeros en el carrito.

---------------------------------------------------------------------------------------------------

## 4. Contrato de datos hacia la vista (para la maquetación)

La vista `tours.show` recibe, además de las variables actuales (`tour`, `related`, `tourReviews`, `reviewStats`, `bookingMinDate`, `bookingDepartureTime`, `bookingAvailability`, `blockedDates`, `blockedWeekdays`):

`$ficha` (array, construido por `App\Support\TourFichaData::build($tour, $locale, $related, $tourReviews)`):
```
quick_access: [{label, detail, target: reserva|itinerario|incluye|recojo|preguntas, anchor: '#...'}]   // con fallback
difficulty: null | {level: low|medium|high, label, text}
itinerary: [{n, time, title, short (descripcion), type: transfer|photo|outside|walk|entry|other|null, type_label, detail}]
pickup: null | {structured: bool, zone_included, outside_zone, departure_times_text, confirmation, maps_url, maps_label, fallback_notes, whatsapp_url, zones(Setting)}
includes: [string], excludes: [string], recommendations: [string], notes: string
faqs: [{question, answer}]
reviews: {total, average, distribution{5..1:{count,percent}}, filters{platforms[], destinations[], has_photos}, items:[{name, rating, tour_title, date_label, text, photos[], avatar, tags[]}]}
whatsapp_url, whatsapp_text
cancellation: {free: bool, policy_url}
extras: [{id, name, description, tag, price, unit, unit_label, per_label, requires_transfer, directions:[{value,label}]}]   // [] si el tour no tiene extras activos
```
Formulario de añadir al carrito (`POST cart.store`): `tour_id, adults (>=1), children (>=0), travel_date, departure_slot, extras[<id>][selected]=1, extras[<id>][direction], extras[<id>][date], extras[<id>][time]`.
Respuesta JSON: `{success, count, cart}`; errores 422 por campo (`extras.<id>.date`, etc.).
Carrito (`items`): cada ítem trae `extras: [{id, name, unit, unit_label, unit_price, quantity, total, details:{direction,direction_label,date,time}}]`, `extras_total`, `tour_subtotal`.
