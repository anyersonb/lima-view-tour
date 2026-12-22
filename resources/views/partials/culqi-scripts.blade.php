{{-- Ventana de pago con tarjeta de Culqi + Culqi3DS. CULQI_CHECKOUT=v4 en .env vuelve a la ventana anterior. --}}
@if (config('services.culqi.checkout') === 'v4')
<script src="https://checkout.culqi.com/js/v4" defer></script>
@else
{{-- Checkout Custom (https://docs.culqi.com/es/documentacion/checkout/checkout-custom) --}}
<script src="https://js.culqi.com/checkout-js" defer></script>
@endif
<script src="{{ asset('js/culqi-checkout.js') }}?v=20261222a" defer></script>
{{-- Culqi3DS (https://docs.culqi.com/es/documentacion/culqi-3ds/v1/configuracion): autenticación 3DS + device id --}}
<script src="https://3ds.culqi.com" defer></script>
<script src="{{ asset('js/culqi-3ds.js') }}?v=20261217a" defer></script>
