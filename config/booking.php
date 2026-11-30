<?php

/*
|--------------------------------------------------------------------------
| Calendario de reservas (2026-08-27)
|--------------------------------------------------------------------------
|
| `app.timezone` es UTC y NO se toca: Laravel guarda los timestamps en esa
| zona y cambiarla reinterpretaría en 5 horas todo lo ya grabado.
|
| Pero las FECHAS DE TOUR no son timestamps, son días del calendario de un
| operador que está en Lima. Calculadas en UTC, entre las 19:00 y la
| medianoche de Lima el servidor ya está en el día siguiente: "mañana" para
| el cliente es "hoy" para la validación, y el checkout rechazaba la reserva
| con "La fecha de viaje debe ser posterior a hoy". Cinco horas cada noche en
| las que no se podía reservar para el día siguiente.
|
| Todo lo que decida qué día se puede reservar tiene que pasar por
| App\Support\BookingCalendar, que lee esta config.
|
*/

return [

    /*
     | Zona horaria del operador. Es la que define qué día es "hoy" a efectos
     | de reservas, independientemente de dónde esté el servidor o el visitante.
     */
    'timezone' => env('BOOKING_TIMEZONE', 'America/Lima'),

    /*
     | Días de antelación mínima. 1 = desde mañana; 0 permitiría el mismo día.
     | Es el valor que ya aplicaban de hecho el calendario (minDate: tomorrow) y
     | la validación del checkout (after:today), ahora en un solo sitio.
     */
    'min_days_ahead' => (int) env('BOOKING_MIN_DAYS_AHEAD', 1),

    /*
     | Corte diario (HH:MM, 24 h, hora de Lima) para reservar el día
     | siguiente. Antes del corte la primera fecha reservable es MAÑANA; desde
     | el corte, PASADO MAÑANA. Hoy nunca. Reemplaza la antigua regla de 24 h
     | antes de la salida (BOOKING_MIN_HOURS_AHEAD ya no se lee). Vacío o
     | inválido => '19:00' (ver BookingCalendar::nextDayCutoff()).
     | min_days_ahead sigue actuando como piso.
     */
    'next_day_cutoff' => env('BOOKING_NEXT_DAY_CUTOFF', '19:00'),

    /*
     | Hora de salida (HH:MM, 24 h, Lima) que se asume cuando el tour no tiene
     | hora propia. Vacía o inválida => 06:00 (ver
     | BookingCalendar::defaultDepartureTime()).
     */
    'default_departure_time' => env('BOOKING_DEFAULT_DEPARTURE_TIME', '06:00'),

    /*
     | Reserva el MISMO DÍA (solo tours con `allows_same_day`): se puede reservar
     | hoy si faltan al menos N horas para el inicio del horario elegido.
     | Cada tour puede tener su propio margen (`same_day_min_hours`). Vacío o
     | inválido => 4 (ver BookingCalendar::sameDayMinHours()).
     */
    'same_day_min_hours' => env('BOOKING_SAME_DAY_MIN_HOURS', 4),

    /*
     | Horizonte máximo de reserva, en meses desde hoy (hora de Lima). Sin
     | esto, `dateRules()` solo comprobaba el mínimo y una fecha como
     | 9999-12-31 pasaba la validación igual que una razonable.
     */
    'max_months_ahead' => (int) env('BOOKING_MAX_MONTHS_AHEAD', 18),

    /*
     | Prueba social honesta (ficha de tour, 2026-11-18). Solo se muestra el
     | contador "N viajeros reservaron..." si hay al menos `min` personas
     | (adultos + niños) en reservas confirmadas/pagadas de los últimos
     | `days` días. Resultado cacheado `cache_ttl` segundos por tour.
     */
    'social_proof' => [
        'min' => (int) env('BOOKING_SOCIAL_PROOF_MIN', 5),
        'days' => (int) env('BOOKING_SOCIAL_PROOF_DAYS', 30),
        'cache_ttl' => (int) env('BOOKING_SOCIAL_PROOF_TTL', 3600),
    ],

    /*
     | Formas de pago de la web (decisión del cliente, 30-nov-2026): 100 %, 50 %
     | hoy o reservar y pagar después (si alguna salida es en < 48 h, solo 100 %).
     | true = INTERRUPTOR DE EMERGENCIA: el checkout solo ofrece/acepta pago
     | completo (como entre el 25 y el 30-nov). Default false.
     | El backend de saldos y links de pago NO se toca.
     */
    'only_full_payment' => (bool) env('BOOKING_ONLY_FULL_PAYMENT', false),

    /*
     | Seguimiento de la compra (27-nov-2026): horas mínimas antes de la salida
     | para que el turista complete/cambie su hotel de recojo desde la página.
     */
    'pickup_edit_min_hours' => (int) env('BOOKING_PICKUP_EDIT_MIN_HOURS', 12),

];
