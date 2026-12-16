{{--
    Contenido del modal "Enviar link por WhatsApp" (Reservas). Todo va escapado con {{ }}.
    El botón de WhatsApp es un <a> real (clic del operador): no lo bloquea el navegador.
    "Copiar" usa el listener global del panel (data-copy-text), que funciona también sin https.
--}}
@if ($error)
    <p class="text-sm text-danger-600">{{ $error }}</p>
@elseif ($link)
    @php
        $url = \App\Support\PayLinkMessage::linkUrl($booking, $link);
        $text = \App\Support\PayLinkMessage::text($booking, $link);
        $wa = \App\Support\PayLinkMessage::whatsappUrl($booking, $link);
    @endphp
    <div class="space-y-4 text-sm">
        <p>
            Cliente: <b>{{ $booking->customer_name }}</b> · Reserva <b>{{ $booking->reference }}</b> ·
            Importe <b>US${{ number_format((float) $link->amount, 2) }}</b>
        </p>

        <div>
            <p class="mb-1 font-medium">Mensaje que se enviará (en el idioma de la reserva)</p>
            <div class="whitespace-pre-line rounded-lg border border-gray-300 bg-gray-50 p-3 dark:border-gray-600 dark:bg-gray-800">{{ $text }}</div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($wa)
                <a href="{{ $wa }}" target="_blank" rel="noopener noreferrer"
                   class="fi-btn fi-btn-size-md fi-color-success fi-btn-color-success inline-flex items-center justify-center gap-1 rounded-lg px-4 py-2 text-sm font-semibold text-white"
                   style="background:#153f32">
                    Abrir WhatsApp
                </a>
            @endif
            <button type="button" data-copy-text="{{ $url }}" data-copy-message="Link copiado"
                    class="fi-btn fi-btn-size-md inline-flex items-center justify-center gap-1 rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-700">
                Copiar solo el link
            </button>
            <button type="button" data-copy-text="{{ $text }}" data-copy-message="Mensaje copiado"
                    class="fi-btn fi-btn-size-md inline-flex items-center justify-center gap-1 rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-700">
                Copiar el mensaje
            </button>
        </div>

        @if ($link->expires_at)
            <p class="text-xs text-gray-500">
                El link vence el {{ $link->expires_at->copy()->setTimezone(\App\Support\BookingCalendar::timezone())->format('d/m/Y H:i') }} (hora de Lima).
            </p>
        @endif
    </div>
@endif
