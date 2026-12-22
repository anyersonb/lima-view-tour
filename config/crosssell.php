<?php

return [
    // Venta cruzada: correo con tours recomendados al día siguiente de reservar (13:00 Lima).
    'enabled' => env('CROSS_SELL_ENABLED', true),
    'send_at' => '13:00',
];
