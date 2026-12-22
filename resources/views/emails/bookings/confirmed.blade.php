@php
    $locale = $locale ?? ($bookings->first()?->locale ?? app()->getLocale());
    $L = fn (string $es, string $en, ?string $pt = null): string => match ($locale) {
        'en'    => $en,
        'pt'    => $pt ?? $es,
        default => $es,
    };
    $first      = $bookings->first();
    $anyPickup  = $bookings->contains(fn ($b) => $b->tour?->pickup_included ?? true);
    // El horario exacto de recojo se envía por WhatsApp la víspera del tour a las 7:30 p. m. (Lima). Si ese momento
    // ya pasó (reserva para hoy, o para mañana hecha después de las 7:30 p. m.) se avisa que lo coordinamos en breve.
    $soonPickup = $bookings->contains(function ($b) {
        if ($b->isSameDay() || ! $b->travel_date) {
            return (bool) $b->isSameDay();
        }
        $tz = \App\Support\BookingCalendar::timezone();
        $notice = \Illuminate\Support\Carbon::parse($b->travel_date->toDateString()." 19:30", $tz)->subDay();

        return now($tz)->gte($notice);
    });
    // Adelanto cobrado (partial) tambien es reserva CONFIRMADA: solo falta el saldo.
    $payingNow  = in_array($first?->payment_status, ['paid', 'partial'], true);
    // 'partial' también lo usa una reserva YA PAGADA cuyo total subió: ahí NO hay adelanto del 50 %, hay una diferencia.
    $isIncrease = (bool) $first?->isPriceIncreaseDue();
    $isDeposit  = ($first?->payment_status === 'partial') && ! $isIncrease;
    $amountPaid = (float) $bookings->sum('amount_paid');
    $balanceDue = (float) $bookings->sum('balance_due');
    // Si el total cambió después del adelanto, lo cobrado ya no es la mitad: no se dice "50%".
    $isHalf     = abs($amountPaid - $balanceDue) < 0.05;
    $balanceBy  = $first?->balance_due_at
        ? \Carbon\Carbon::parse($first->balance_due_at)->setTimezone(\App\Support\BookingCalendar::timezone())->locale(in_array($locale, ['en', 'pt'], true) ? $locale : 'es')->isoFormat('D MMM YYYY, HH:mm')
        : null;
    $grandTotal = (float) $bookings->sum('total_price');
    $currency   = $first?->currency ?? 'USD';
    $cur        = $currency === 'USD' ? 'US$' : $currency . ' ';
    $contactPhone = \App\Models\Setting::get('contact_phone') ?: '+51 925 886 725';
    $wa  = preg_replace('/\D/', '', \App\Models\Setting::get('whatsapp') ?: $contactPhone);
    $contactEmail = \App\Models\Setting::get('contact_email') ?: 'limaviewtours@gmail.com';
    $urlLocale = in_array($locale, ['en', 'pt'], true) ? $locale : 'es';
    $toursUrl = url('/' . $urlLocale . '/tours');
    $fallbackImg = asset('assets/banners/banner-hero.jpg');
    // Link de pago por reserva (id => PaymentLink): pendiente de pago = el suyo; con adelanto = el del saldo si ya existe.
    $payLinks   = $payLinks ?? [];
    $hasPayLink = ! empty($payLinks);
    $multiPay   = count($payLinks) > 1;
    // Reserva sin pagar pero sin link (no se pudo crear): el botón "Pagar ahora" lleva a la página de
    // seguimiento, que crea el link y muestra el cobro. Así el correo NUNCA sale sin forma de pagar.
    $payFallbackUrl = (! $hasPayLink && ! $payingNow && ! empty($trackingUrl)
        && $bookings->contains(fn ($b) => $b->payment_status === 'pending')) ? $trackingUrl : null;
    $showPayBox = $hasPayLink || $payFallbackUrl !== null;
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $payingNow ? $L('Reserva confirmada', 'Booking confirmed', 'Reserva confirmada') : $L('Reserva recibida', 'Booking received', 'Reserva recebida') }} — Lima View Tours</title>
</head>
<body style="margin:0;padding:0;background:#e9edf1;font-family:Arial,Helvetica,sans-serif;color:#0d2f3b;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">
    {{ $L('Tu reserva fue recibida correctamente', 'Your booking was received successfully', 'Sua reserva foi recebida com sucesso') }} · {{ $first?->reference }}
</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9edf1;padding:22px 10px;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:100%;background:#fffdf9;border-radius:18px;overflow:hidden;border:1px solid #eee3d4;">

    {{-- Marca --}}
    <tr><td style="background:linear-gradient(135deg,#052f32,#0a4a4d);background-color:#0a4a4d;padding:22px;text-align:center;color:#fff;font-family:Georgia,serif;font-size:22px;letter-spacing:6px;font-weight:bold;">
        <img src="{{ asset('assets/logos/logo-gold.png') }}" alt="Lima View Tours" width="200" height="80" style="width:200px;height:auto;display:inline-block;border:0;">

    </td></tr>

    {{-- Hero --}}
    <tr><td style="padding:26px 28px 6px;">
        <span style="display:inline-block;background:#f6eee3;color:#9a631e;border-radius:999px;padding:6px 12px;font-weight:bold;font-size:11px;letter-spacing:.5px;">{{ $payingNow ? $L('RESERVA CONFIRMADA', 'BOOKING CONFIRMED', 'RESERVA CONFIRMADA') : $L('RESERVA RECIBIDA · PAGO PENDIENTE', 'BOOKING RECEIVED · PAYMENT PENDING', 'RESERVA RECEBIDA · PAGAMENTO PENDENTE') }}</span>
        <h1 style="font-family:Georgia,serif;font-size:26px;line-height:1.15;margin:12px 0 6px;color:#092f35;">
            {{ $L('¡Gracias, ', 'Thank you, ', 'Obrigado, ') }}{{ $first?->customer_name }}!
        </h1>
        <p style="margin:0;color:#5f6f78;font-size:15px;line-height:1.5;">
            @if ($payingNow)
                {{ $L('Tu pago fue confirmado y tu reserva está lista. Aquí tienes el detalle.', 'Your payment was confirmed and your booking is ready. Here are the details.', 'Seu pagamento foi confirmado e sua reserva está pronta. Aqui estão os detalhes.') }}
            @elseif ($showPayBox && $bookings->contains(fn ($b) => $b->isDepositRequested()))
                {{ $L('Recibimos tu reserva. Se confirma cuando pagues el adelanto: usa el botón "Pagar adelanto" de este correo para pagar con tarjeta en un minuto.', 'We received your booking. It is confirmed once you pay the deposit: use the "Pay deposit" button in this email to pay by card in a minute.', 'Recebemos sua reserva. Ela é confirmada quando você pagar o sinal: use o botão "Pagar sinal" deste e-mail para pagar com cartão em um minuto.') }}
            @elseif ($showPayBox)
                {{ $L('Recibimos tu reserva. Se confirma cuando completes el pago: usa el botón "Pagar ahora" de este correo para pagar con tarjeta en un minuto.', 'We received your booking. It is confirmed once you complete payment: use the "Pay now" button in this email to pay by card in a minute.', 'Recebemos sua reserva. Ela é confirmada quando você concluir o pagamento: use o botão "Pagar agora" deste e-mail para pagar com cartão em um minuto.') }}
            @else
                {{ $L('Recibimos tu reserva. Se confirma cuando completes el pago: te enviaremos el link de pago por correo y WhatsApp antes de la fecha del tour.', 'We received your booking. It is confirmed once you complete payment: we will send you the payment link by email and WhatsApp before your tour date.', 'Recebemos sua reserva. Ela é confirmada quando você concluir o pagamento: enviaremos o link de pagamento por e-mail e WhatsApp antes da data do passeio.') }}
            @endif
        </p>
    </td></tr>

    {{-- Banner confirmación --}}
    <tr><td style="padding:16px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0b4b4d;border-radius:16px;">
            <tr>
                <td style="padding:15px 18px;color:#fff;font-size:16px;font-weight:bold;">
                    {{ $payingNow ? $L('¡Tu reserva está confirmada!', 'Your booking is confirmed!', 'Sua reserva está confirmada!') : $L('¡Tu reserva fue recibida!', 'Your booking was received!', 'Sua reserva foi recebida!') }}
                </td>
                <td align="right" style="padding:15px 18px;">
                    <span style="display:inline-block;background:{{ $payingNow ? '#e9922a' : '#557' }};background-color:#e9922a;color:#fff;border-radius:999px;padding:8px 13px;font-weight:bold;font-size:12px;white-space:nowrap;">
                        {{ $isDeposit ? ($isHalf ? $L('Adelanto 50%', '50% deposit', 'Sinal 50%') : $L('Adelanto', 'Deposit', 'Sinal')) : ($payingNow ? $L('Pagado', 'Paid', 'Pago') : $L('Pendiente', 'Pending', 'Pendente')) }} · {{ $cur }}{{ number_format(($isDeposit || $isIncrease) ? $amountPaid : $grandTotal, 2) }}
                    </span>
                </td>
            </tr>
        </table>
    </td></tr>

    {{-- PAGO: recuadro destacado arriba del todo (antes iba al final y los clientes no lo veían) --}}
    @if ($showPayBox)
    <tr><td style="padding:16px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" data-pay-box style="background:#fff4e2;border:2px solid #e9922a;border-radius:16px;">
            <tr><td style="padding:18px 18px 6px;">
                <div style="font-family:Georgia,serif;font-size:19px;color:#6b3a06;font-weight:bold;">{{ $payingNow ? $L('Paga el saldo de tu reserva', 'Pay your booking balance', 'Pague o saldo da sua reserva') : $L('Falta pagar tu reserva', 'Your booking is not paid yet', 'Falta pagar sua reserva') }}</div>
                <div style="font-size:14px;color:#5a3d12;line-height:1.55;margin-top:6px;">{{ $L('Tu reserva y tus datos ya están registrados: solo ingresas los datos de tu tarjeta. No necesitas volver a reservar en la web.', 'Your booking and details are already saved: you only enter your card details. You do not need to book again on the website.', 'Sua reserva e seus dados já estão registrados: você só informa os dados do cartão. Não precisa reservar de novo no site.') }}</div>
                @php $depositAsked = $bookings->first(fn ($b) => $b->isDepositRequested()); @endphp
                @if ($depositAsked)
                <div data-deposit-asked style="font-size:14px;color:#5a3d12;line-height:1.55;margin-top:6px;">{{ $L('Para confirmar tu reserva solo pagas ahora un adelanto de', 'To confirm your booking you only pay a deposit of', 'Para confirmar sua reserva você paga agora apenas um sinal de') }} <b>{{ $cur }}{{ number_format($depositAsked->payableCents() / 100, 2) }}</b>. {{ $L('El saldo de', 'The balance of', 'O saldo de') }} <b>{{ $cur }}{{ number_format(($depositAsked->pendingFullCents() - $depositAsked->payableCents()) / 100, 2) }}</b> {{ $L('lo pagas después con otro enlace que te enviaremos.', 'is paid later with another link we will send you.', 'você paga depois com outro link que enviaremos.') }}</div>
                @endif
            </td></tr>
            <tr><td style="padding:10px 18px 16px;">
                @if ($hasPayLink)
                    @foreach ($bookings as $payBooking)
                        @php $payLink = $payLinks[$payBooking->id] ?? null; @endphp
                        @if ($payLink)
                            <a href="{{ $payLink->url }}?lang={{ $urlLocale }}" data-pay-now style="display:block;text-align:center;background:#e9922a;color:#fff;text-decoration:none;border-radius:999px;padding:17px;font-weight:bold;font-size:17px;margin-bottom:10px;">{{ $payBooking->payment_status === 'pending' ? ($payBooking->isDepositRequested() ? $L('Pagar adelanto', 'Pay deposit', 'Pagar sinal') : $L('Pagar ahora', 'Pay now', 'Pagar agora')) : $L('Pagar saldo', 'Pay balance', 'Pagar saldo') }} · {{ $cur }}{{ number_format((float) $payLink->amount, 2) }}@if ($multiPay) · {{ $payBooking->reference }}@endif</a>
                        @endif
                    @endforeach
                    @php $firstLink = collect($payLinks)->first(); @endphp
                    @if ($firstLink && $firstLink->expires_at)
                    <p style="margin:0;text-align:center;font-size:13px;color:#6b2c14;line-height:1.5;">{{ $L('Este enlace vence el', 'This link expires on', 'Este link expira em') }} <b>{{ $firstLink->expires_at->copy()->setTimezone(\App\Support\BookingCalendar::timezone())->locale($urlLocale)->isoFormat('D MMM YYYY, HH:mm') }}</b>.</p>
                    @endif
                @else
                    <a href="{{ $payFallbackUrl }}" data-pay-now style="display:block;text-align:center;background:#e9922a;color:#fff;text-decoration:none;border-radius:999px;padding:17px;font-weight:bold;font-size:17px;">{{ $L('Pagar ahora', 'Pay now', 'Pagar agora') }} · {{ $cur }}{{ number_format($grandTotal, 2) }}</a>
                @endif
                <p style="margin:8px 0 0;text-align:center;font-size:12px;color:#7a5a2e;">{{ $L('Pago seguro con tarjeta de crédito o débito.', 'Secure payment by credit or debit card.', 'Pagamento seguro com cartão de crédito ou débito.') }}</p>
            </td></tr>
        </table>
    </td></tr>
    @endif

    {{-- Reserva ya pagada cuyo total subió: lo pagado y la diferencia (sin regla de cancelación del adelanto) --}}
    @if ($isIncrease && $balanceDue > 0)
    <tr><td style="padding:14px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fff7ea;border:1px solid #f1dfbf;border-left:4px solid #e9922a;border-radius:12px;font-size:14px;color:#5a3d12;">
            <tr><td style="padding:14px 16px 4px;"><b>{{ $L('Ya pagado', 'Already paid', 'Já pago') }}:</b> {{ $cur }}{{ number_format($amountPaid, 2) }}</td></tr>
            <tr><td style="padding:0 16px 4px;"><b>{{ $L('Diferencia por pagar', 'Difference to pay', 'Diferença a pagar') }}:</b> {{ $cur }}{{ number_format($balanceDue, 2) }}</td></tr>
            <tr><td style="padding:6px 16px 14px;line-height:1.55;">
                {{ $L('Se modificó el precio de tu reserva. Lo que ya pagaste no cambia; solo falta la diferencia.', 'The price of your booking was modified. What you already paid does not change; only the difference is left.', 'O preço da sua reserva foi alterado. O que você já pagou não muda; falta apenas a diferença.') }}
                @if ($hasPayLink)
                    {{ $L('Puedes pagarla con el botón "Pagar saldo" de este correo.', 'You can pay it with the "Pay balance" button in this email.', 'Você pode pagá-la com o botão "Pagar saldo" deste e-mail.') }}
                @else
                    {{ $L('Te enviaremos un enlace de pago seguro por correo.', 'We will email you a secure payment link.', 'Enviaremos um link de pagamento seguro por e-mail.') }}
                @endif
            </td></tr>
        </table>
    </td></tr>
    @endif

    {{-- Adelanto: lo pagado, el saldo y como pagarlo --}}
    @if ($isDeposit && $balanceDue > 0)
    <tr><td style="padding:14px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fff7ea;border:1px solid #f1dfbf;border-left:4px solid #e9922a;border-radius:12px;font-size:14px;color:#5a3d12;">
            <tr><td style="padding:14px 16px 4px;"><b>{{ $L('Pagado ahora', 'Paid now', 'Pago agora') }}:</b> {{ $cur }}{{ number_format($amountPaid, 2) }}</td></tr>
            <tr><td style="padding:0 16px 4px;"><b>{{ $L('Saldo pendiente', 'Remaining balance', 'Saldo pendente') }}:</b> {{ $cur }}{{ number_format($balanceDue, 2) }}</td></tr>
            <tr><td style="padding:6px 16px 14px;line-height:1.55;">
                @if ($hasPayLink)
                    {{ $L('Paga el saldo cuando quieras con el botón "Pagar saldo" de este correo; también te lo recordaremos 3 días antes del tour.', 'Pay the balance whenever you like with the "Pay balance" button in this email; we will also remind you 3 days before the tour.', 'Pague o saldo quando quiser com o botão "Pagar saldo" deste e-mail; também lembraremos você 3 dias antes do passeio.') }}
                @else
                    {{ $L('Te enviaremos por correo un enlace de pago seguro para el saldo y te lo recordaremos 3 días antes del tour.', 'We will email you a secure payment link for the balance and remind you 3 days before the tour.', 'Enviaremos por e-mail um link de pagamento seguro para o saldo e lembraremos você 3 dias antes do passeio.') }}
                @endif
                @if ($balanceBy)
                    {{ $L('El enlace vence el', 'The link expires on', 'O link expira em') }} <b>{{ $balanceBy }}</b>.
                @endif
                {{ __('checkout_payment.cancellation_deposit') }}
            </td></tr>
        </table>
    </td></tr>
    @endif

    {{-- Una tarjeta por reserva --}}
    @foreach ($bookings as $booking)
        @php
            $img = optional($booking->tour)->cover_url ?: $fallbackImg;
            $pax = (int) $booking->adults + (int) $booking->children;
        @endphp
        <tr><td style="padding:18px 28px 0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ece6dc;border-radius:16px;overflow:hidden;">
                {{-- Cabecera de tarjeta: foto + título --}}
                <tr>
                    <td width="120" style="padding:14px 0 14px 14px;vertical-align:top;">
                        <img src="{{ $img }}" alt="" width="110" height="80" style="width:110px;height:80px;border-radius:12px;object-fit:cover;display:block;">
                    </td>
                    <td style="padding:14px;vertical-align:top;">
                        <div style="font-size:11px;color:#9a631e;font-weight:bold;letter-spacing:.4px;">{{ $L('TOUR RESERVADO', 'BOOKED TOUR', 'PASSEIO RESERVADO') }}</div>
                        <div style="font-family:Georgia,serif;font-size:17px;color:#0b3035;margin-top:3px;line-height:1.2;">{{ $booking->tour_title_snapshot }}</div>
                        <div style="margin-top:6px;font-size:13px;color:#0b7c56;font-weight:bold;">{{ $L('Código', 'Code', 'Código') }}: {{ $booking->reference }}</div>
                    </td>
                </tr>
                {{-- Filas de detalle --}}
                <tr><td colspan="2" style="padding:0 14px;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#153d46;">
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Fecha del tour', 'Tour date', 'Data do passeio') }}</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $booking->travel_date ? \Carbon\Carbon::parse($booking->travel_date)->locale($locale)->isoFormat('D MMM YYYY') : __('payment_links.date_to_be_arranged') }}</td></tr>
                        @if ($booking->departure_slot)
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Horario', 'Time', 'Horário') }}</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $booking->departureTimeLabel($locale) }}</td></tr>
                        @endif
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Pasajeros', 'Passengers', 'Passageiros') }}</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $booking->adults }} {{ $L('adulto(s)', 'adult(s)', 'adulto(s)') }}@if($booking->children > 0) · {{ $booking->children }} {{ $L('niño(s)', 'child(ren)', 'criança(s)') }}@endif</td></tr>
                        @if ($booking->tour_language_label)
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Idioma del tour', 'Tour language', 'Idioma do passeio') }}</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $booking->tour_language_label }}</td></tr>
                        @endif
                        @if ($booking->pickup_point)
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Hotel de recojo', 'Pickup hotel', 'Hotel de embarque') }}</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $booking->pickup_point }}@if($booking->pickup_detail)<br><span style="font-weight:normal;color:#71808a;font-size:12px;">{{ $booking->pickup_detail }}</span>@endif</td></tr>
                        @endif
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Precio por persona', 'Price per person', 'Preço por pessoa') }}</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $cur }}{{ number_format($booking->unit_price, 2) }}</td></tr>
                        @foreach ($booking->extrasLines($locale) as $extraLine)
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Extra', 'Extra', 'Extra') }}: {{ $extraLine['name'] }} <span style="font-size:12px;">({{ $extraLine['quantity'] }} × {{ $cur }}{{ number_format($extraLine['unit_price'], 2) }} {{ $extraLine['unit_label'] }})</span>@if($extraLine['detail'])<br><span style="font-size:12px;">{{ $extraLine['detail'] }}</span>@endif</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;">{{ $cur }}{{ number_format($extraLine['total'], 2) }}</td></tr>
                        @endforeach
                        @if ($booking->hasDiscount())
                        <tr><td style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;">{{ $L('Descuento aplicado', 'Discount applied', 'Desconto aplicado') }}@if($booking->discount_type === 'percent') ({{ rtrim(rtrim(number_format($booking->discount_value, 2), '0'), '.') }}%)@endif</td><td align="right" style="padding:9px 0;border-top:1px solid #ece6dc;font-weight:bold;color:#b0560d;">− {{ $cur }}{{ number_format($booking->discount_amount, 2) }}</td></tr>
                        @endif
                        <tr><td style="padding:11px 0;border-top:1px solid #ece6dc;color:#0b3035;font-weight:bold;">{{ $L('Subtotal', 'Subtotal', 'Subtotal') }} ({{ $pax }})</td><td align="right" style="padding:11px 0;border-top:1px solid #ece6dc;color:#0b7c56;font-weight:bold;font-size:16px;">{{ $cur }}{{ number_format($booking->total_price, 2) }}</td></tr>
                        @if ($booking->custom_tour_details)
                        <tr><td colspan="2" style="padding:9px 0;border-top:1px solid #ece6dc;color:#71808a;font-size:13px;line-height:1.5;"><b style="color:#0b3035;">{{ $L('Detalle del tour', 'Tour details', 'Detalhes do passeio') }}:</b> {{ $booking->custom_tour_details }}</td></tr>
                        @endif
                    </table>
                </td></tr>
            </table>
        </td></tr>
    @endforeach

    {{-- Datos del cliente --}}
    <tr><td style="padding:18px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f4ed;border:1px solid #eadfce;border-radius:14px;">
            <tr><td style="padding:14px 16px;font-size:13px;color:#53646b;line-height:1.6;">
                <b style="color:#0b3035;">{{ $L('A nombre de', 'Booked by', 'Em nome de') }}:</b> {{ $first?->customer_name }}<br>
                <b style="color:#0b3035;">{{ $L('Correo', 'Email', 'E-mail') }}:</b> {{ $first?->customer_email }}<br>
                <b style="color:#0b3035;">{{ $L('Teléfono', 'Phone', 'Telefone') }}:</b> {{ $first?->customer_phone ?: '—' }}
            </td></tr>
        </table>
    </td></tr>

    {{-- Total general (si hay más de 1) --}}
    @if ($bookings->count() > 1)
    <tr><td style="padding:14px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0b4b4d;border-radius:14px;">
            <tr>
                <td style="padding:14px 18px;color:#fff;font-weight:bold;font-size:14px;">{{ $L('Total de tu reserva', 'Booking total', 'Total da sua reserva') }}</td>
                <td align="right" style="padding:14px 18px;color:#f2b95c;font-weight:bold;font-size:20px;">{{ $cur }}{{ number_format($grandTotal, 2) }}</td>
            </tr>
        </table>
    </td></tr>
    @endif

@if ($anyPickup)
    {{-- ¿Qué sigue? --}}
    <tr><td style="padding:18px 28px 4px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#edf7f1;border:1px solid #e4eadf;border-radius:16px;">
            <tr>
                <td width="48" style="padding:18px 0 18px 18px;vertical-align:top;font-size:30px;color:#0c7354;">&#9742;</td>
                <td style="padding:18px;">
                    <div style="font-family:Georgia,serif;font-size:18px;color:#0b3035;margin-bottom:5px;">{{ $L('¿Qué sigue?', "What's next?", 'O que vem a seguir?') }}</div>
                    <div style="font-size:14px;color:#344b52;line-height:1.55;">{{ $soonPickup ? $L('Te contactaremos por WhatsApp en breve para coordinar tu recojo.', 'We will contact you on WhatsApp shortly to arrange your pickup.', 'Entraremos em contato por WhatsApp em breve para combinar o seu embarque.') : $L('El día anterior a tu tour, a las 7:30 p. m. (hora de Perú), te enviaremos por WhatsApp la hora exacta en que te recogeremos en tu hotel.', 'The day before your tour, at 7:30 p.m. (Peru time), we will send you on WhatsApp the exact time we will pick you up at your hotel.', 'No dia anterior ao seu passeio, às 19h30 (horário do Peru), enviaremos pelo WhatsApp o horário exato em que buscaremos você no seu hotel.') }}</div>
                </td>
            </tr>
        </table>
    </td></tr>
@endif

    {{-- Seguimiento de la compra: UN enlace aunque haya varias reservas --}}
    @include('emails.partials.tracking-button', ['trackingUrl' => $trackingUrl ?? null, 'locale' => $locale])

    {{-- Botones --}}
    <tr><td style="padding:18px 28px 24px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
            <tr>
                <td style="padding-right:7px;">
                    <a href="https://wa.me/{{ $wa }}" style="display:block;text-align:center;background:#dd8523;color:#fff;text-decoration:none;border-radius:999px;padding:14px;font-weight:bold;font-size:14px;">{{ $L('Escríbenos por WhatsApp', 'Message us on WhatsApp', 'Fale conosco pelo WhatsApp') }}</a>
                </td>
                <td style="padding-left:7px;">
                    <a href="{{ $toursUrl }}" style="display:block;text-align:center;background:#073b3d;color:#fff;text-decoration:none;border-radius:999px;padding:14px;font-weight:bold;font-size:14px;">{{ $L('Ver más tours', 'Explore more tours', 'Ver mais passeios') }}</a>
                </td>
            </tr>
        </table>
    </td></tr>

    {{-- Footer --}}
    <tr><td style="background:#073b3d;color:#fff;padding:18px;text-align:center;font-size:13px;">
        <a href="{{ url('/') }}" style="color:#fff;text-decoration:none;">limaviewtours.com</a>
        <span style="color:#dca03a;margin:0 10px;">|</span>{{ $contactEmail }}
        <span style="color:#dca03a;margin:0 10px;">|</span>{{ $contactPhone }}
    </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
