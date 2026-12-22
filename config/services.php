<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'culqi' => [
        'public_key'     => env('CULQI_PUBLIC_KEY'),
        'secret_key'     => env('CULQI_SECRET_KEY'),
        'webhook_secret' => env('CULQI_WEBHOOK_SECRET'),
        // Usuario y contraseña puestos en CulqiPanel > Eventos > Webhooks > "Activar autenticación".
        'webhook_user' => env('CULQI_WEBHOOK_USER'),
        'webhook_password' => env('CULQI_WEBHOOK_PASSWORD'),
        'api_url'        => env('CULQI_API_URL', 'https://api.culqi.com/v2'),
        'env'            => env('CULQI_ENV', 'sandbox'),
        // Ventana de pago: 'custom' (Checkout Custom, recibe el correo de la reserva) o 'v4' (la anterior).
        'checkout'       => env('CULQI_CHECKOUT', 'custom'),
        // Interruptor explícito: el bloque de tarjeta solo aparece con CULQI_ENABLED=true.
        // Prod tiene llaves pk_test en .env: sin este flag se mostraría un cobro de sandbox a clientes reales.
        'enabled'        => (bool) env('CULQI_ENABLED', false),
    ],

    'paypal' => [
        'client_id'  => env('PAYPAL_CLIENT_ID'),
        'secret'     => env('PAYPAL_SECRET'),
        'mode'       => env('PAYPAL_MODE', 'sandbox'), // sandbox|live
        'webhook_id' => env('PAYPAL_WEBHOOK_ID'),
        // Valor por defecto de "Mostrar PayPal en el checkout" cuando el admin aún no lo guardó. En
        // producción NO se define (=> apagado); solo phpunit.xml lo enciende para las pruebas de PayPal.
        'visible_default' => (bool) env('PAYPAL_VISIBLE_DEFAULT', false),
    ],

    'google' => [
        'maps_api_key' => env('GOOGLE_MAPS_API_KEY'),
        'place_id'     => env('GOOGLE_PLACE_ID'),
    ],

    'tripadvisor' => [
        'api_key'     => env('TRIPADVISOR_API_KEY'),
        'location_id' => env('TRIPADVISOR_LOCATION_ID'),
    ],

    'recaptcha' => [
        'site_key'   => env('RECAPTCHA_SITE_KEY'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY'),
        'version'    => env('RECAPTCHA_VERSION', 'v3'),   // v2 | v3
        'threshold'  => env('RECAPTCHA_V3_THRESHOLD', 0.5),
        'enabled'    => env('RECAPTCHA_ENABLED', false),
    ],

];
