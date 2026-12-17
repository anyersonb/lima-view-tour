<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentLinkUnavailableException;
use App\Exceptions\PayPalCardDeclinedException;
use App\Exceptions\UnbookableDateException;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Exceptions\CulqiChargeDeclinedException;
use App\Exceptions\CulqiChargeUncertainException;
use App\Models\PaymentAttempt;
use App\Services\BalancePaymentService;
use App\Services\BookingCreationService;
use App\Services\BookingNotifier;
use App\Services\CulqiReconciliationService;
use App\Services\PaymentAlertService;
use App\Services\PaymentLinkBookingService;
use App\Services\PaymentService;
use App\Services\PayPalService;
use App\Support\CheckoutInfo;
use App\Support\CulqiThreeDS;
use Illuminate\Support\Carbon;
use App\Support\PaymentPlan;
use App\Support\BookingTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Flujo público de "Links de pago": el admin crea un PaymentLink desde el
 * panel para un tour + monto concretos, y el cliente lo abre en
 * /pagar/{code} y paga con el mismo botón PayPal JS SDK del checkout, sin
 * pasar por el carrito.
 *
 * El monto y la moneda SIEMPRE salen de PaymentLink (BD), nunca del
 * request — createOrder()/captureOrder() no leen ningún campo de importe
 * del body. La reserva se crea con el mismo contrato de datos que el
 * checkout normal vía BookingCreationService (ver
 * docs/payment-links/INFORME.md).
 *
 * PII del comprador (2026-09-25, ver docs/payment-links/SECURITY.md A-1):
 * `customer_*` es SOLO el prefill que el admin escribe al crear el link —
 * nunca lo toca el flujo de pago. `buyer_*` es SOLO lo que de verdad pagó
 * (escrito acá y por WebhookController), y es lo único que se usa para
 * crear la Booking / reconciliar.
 *
 * Un solo uso, siempre (N-1, docs/payment-links/SECURITY.md, decisión del
 * coordinador 2026-09-25): los links "multiuso" se eliminaron —
 * `PaymentLink::saving()` fuerza `single_use = true` sin excepción. El
 * re-chequeo anti-duplicado de este controller y del webhook confirma
 * "¿existe ya una Booking con `payment_reference = $captureId`?", no solo
 * `link->booking_id`, como red de seguridad adicional.
 */
class PaymentLinkController extends Controller
{
    public function __construct(
        private readonly PayPalService $paypal,
        private readonly BookingCreationService $bookingCreator,
        private readonly BookingNotifier $notifier,
        private readonly BalancePaymentService $balance,
        private readonly PaymentService $culqi,
        private readonly PaymentLinkBookingService $linkBookings,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * Página pública del link. Muestra el tour + el botón PayPal si el link
     * es usable; si no (pagado/vencido/anulado/no existe) muestra un
     * mensaje claro sin ofrecer el botón. noindex,nofollow SIEMPRE, tanto en
     * el <meta> (ver la vista, que ahora usa $forceNoindex en vez de su
     * propio @push('head') para no duplicar la etiqueta del layout) como en
     * la cabecera X-Robots-Tag. Código inexistente responde 404 real.
     */
    public function show(Request $request, string $code): Response
    {
        $link = PaymentLink::with(['tour', 'booking'])->where('code', $code)->first();

        $this->resolveLocale($request, $link);

        if ($link) {
            $this->tryToResolveUncertainCharge($link);
            $link->checkAndExpire();
            $link->refresh();
        }

        $booking = $link?->isBalance() ? $link->booking : null;

        return response()
            ->view('payment-links.show', [
                'link' => $link,
                'tour' => $link?->tour,
                'locale' => app()->getLocale(),
                // Link de SALDO: la reserva ligada y si todavía se puede cobrar.
                'isBalance' => (bool) $link?->isBalance(),
                'booking' => $booking,
                'balancePayable' => $link ? $link->balanceIsPayable() : false,
                'beingVerified' => (bool) $link?->isBeingVerified(),
                // Reserva existente: el link circula por WhatsApp y correo, así que la página solo
                // muestra los datos del cliente enmascarados. El pago usa los de la reserva.
                'maskedCustomer' => $booking ? [
                    'name' => BookingTracking::maskName($booking->customer_name),
                    'email' => BookingTracking::maskEmail($booking->customer_email),
                    'phone' => BookingTracking::maskPhone($booking->customer_phone),
                ] : null,
                // Tarjeta (Culqi): link suelto y de saldo; el front la pinta si está activa.
                'culqiEnabled' => $link !== null && CheckoutInfo::paymentMethods()['culqi'],
                'culqiPublicKey' => config('services.culqi.public_key'),
                'culqiChargeUrl' => $link ? route('payment-links.culqi.charge', ['code' => $link->code, 'lang' => app()->getLocale()]) : null,
                'culqiCharge3dsUrl' => $link ? route('payment-links.culqi.charge-3ds', ['code' => $link->code, 'lang' => app()->getLocale()]) : null,
                'culqiClientErrorUrl' => route('culqi.client-error'),
            ], $link ? 200 : 404)
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Crea la orden PayPal para el importe del link (nunca del request).
     * Mismo contrato de respuesta que CheckoutController::paypalCreateOrder().
     */
    public function createOrder(Request $request, string $code): JsonResponse
    {
        $this->resolveLocale($request);

        $link = PaymentLink::where('code', $code)->first();

        if (! $link) {
            return response()->json(['error' => __('payment_links.not_found')], 404);
        }

        $link->checkAndExpire();
        $link->refresh();

        if (! $link->isUsable()) {
            return response()->json(['error' => $this->unavailableMessage($link)], 422);
        }

        // PayPal oculto por el admin: no se crea ninguna orden nueva desde /pagar (el servidor
        // rechaza, no solo se esconde el botón). La captura de órdenes ya creadas NO se toca.
        if (! PayPalService::offeredForLink($link)) {
            Log::info('payment_link.create_order: rejected, PayPal hidden for customers', ['link' => $link->id]);

            return response()->json(['code' => 'paypal_disabled', 'error' => __('checkout_payment.paypal_disabled')], 403);
        }

        // Link de saldo: la reserva ya no debe tener ESE saldo pendiente => no se crea la orden.
        if (! $link->balanceIsPayable()) {
            return response()->json(['error' => $this->unavailableMessage($link, 'balance_changed')], 422);
        }

        if ($changed = $this->amountChangedResponse($request, $link)) {
            return $changed;
        }

        // B-6: si ya hay una orden PayPal VIVA (CREATED/APPROVED) para este
        // link, se reutiliza en vez de pisarla. Un link de pago es un enlace
        // compartible: sin esto, cualquier otro poseedor del mismo link (o
        // el propio comprador recargando la página) podía invalidar, con
        // solo volver a golpear este endpoint, la orden que el comprador
        // legítimo ya tenía abierta en su botón de PayPal.
        if ($link->paypal_order_id) {
            try {
                $existing = $this->paypal->getOrder($link->paypal_order_id);
                $existingStatus = $existing['status'] ?? null;

                if (in_array($existingStatus, ['CREATED', 'APPROVED'], true)) {
                    // N-4: reutilizar la orden viva SOLO si su importe y
                    // moneda siguen siendo los del link. Si el admin editó
                    // el monto después de crearla (normalmente esto ya no
                    // debería pasar: PaymentLink::saving() limpia
                    // paypal_order_id cuando cambia el amount de un link
                    // pending — esto es la segunda capa, por si la orden
                    // sobrevivió por otra vía), reutilizarla capturaría el
                    // importe VIEJO o PayPal la rechazaría en el capture.
                    $existingAmount = $existing['purchase_units'][0]['amount']['value'] ?? null;
                    $existingCurrency = $existing['purchase_units'][0]['amount']['currency_code'] ?? null;

                    $stillMatchesLink = $existingAmount !== null
                        && number_format((float) $existingAmount, 2, '.', '') === number_format((float) $link->amount, 2, '.', '')
                        && strtoupper((string) $existingCurrency) === 'USD';

                    if ($stillMatchesLink) {
                        return response()->json(['id' => $link->paypal_order_id]);
                    }

                    Log::info('payment_link.create_order.previous_order_amount_mismatch', [
                        'code' => $this->maskCode($code),
                        'order_id' => $link->paypal_order_id,
                    ]);
                } elseif ($existingStatus === 'COMPLETED') {
                    // N-2: la orden anterior YA se capturó en PayPal — un
                    // timeout o corte de red nos impidió enterarnos cuando
                    // ocurrió (ver captureOrder()). Crear una orden NUEVA
                    // cobraría una segunda vez. Se deja constancia del cobro
                    // (mismo patrón forense que M-3) y se responde "ya está
                    // pagado", nunca un id de orden nuevo.
                    $recoveredCaptureId = $existing['purchase_units'][0]['payments']['captures'][0]['id'] ?? null;

                    if ($recoveredCaptureId) {
                        $this->persistOrphanCapture($code, $recoveredCaptureId);

                        return response()->json([
                            'error' => __('payment_links.captured_booking_pending', ['reference' => $recoveredCaptureId]),
                        ], 422);
                    }
                }
            } catch (\Throwable $e) {
                // No se pudo confirmar el estado de la orden anterior
                // (vencida en PayPal, error de red, etc.) — se continúa y
                // se crea una nueva; no es un motivo para bloquear el pago.
                Log::info('payment_link.create_order.previous_order_check_failed', [
                    'code' => $this->maskCode($code),
                    'message' => $e->getMessage(),
                ]);
            }
        }

        try {
            $order = $this->paypal->createOrder((float) $link->amount, 'USD', [
                // B-1: nunca el código completo en logs/analítica — solo el
                // prefijo, suficiente para correlacionar sin exponer la
                // credencial completa del link si el log se filtra.
                'payment_link_code' => $this->maskCode($link->code),
            ]);
        } catch (\Throwable $e) {
            Log::error('payment_link.create_order.error', [
                'code' => $this->maskCode($code),
                'message' => $e->getMessage(),
            ]);

            return response()->json(['error' => __('booking.payment_failed')], 500);
        }

        // Guarda el orderID bajo lock: si dos pestañas crean orden casi a la
        // vez, la última en escribir gana, y captureOrder() exige que el
        // orderID recibido coincida con el guardado — así solo UNA de las
        // dos órdenes creadas podrá capturarse contra este link.
        DB::transaction(function () use ($code, $order) {
            $fresh = PaymentLink::where('code', $code)->lockForUpdate()->first();
            if ($fresh && $fresh->isUsable()) {
                $fresh->forceFill(['paypal_order_id' => $order['id']])->save();
            }
        });

        return response()->json(['id' => $order['id']]);
    }

    /**
     * Captura la orden aprobada y crea la reserva. Idempotente:
     *  - lockForUpdate() sobre la fila del link evita que un doble clic o
     *    dos pestañas capturen la MISMA orden dos veces en paralelo.
     *  - Si el link YA quedó 'paid' con este mismo orderID (replay tras
     *    éxito), responde el mismo resultado sin volver a cobrar ni crear
     *    una segunda reserva.
     *  - El orderID debe coincidir con el que createOrder() guardó para
     *    ESTE código — evita que una captura destinada a otro link "preste"
     *    su dinero a este.
     *  - El importe se re-verifica contra PayPal (getOrder) ANTES de
     *    capturar, comparado siempre contra $link->amount, nunca contra el
     *    request.
     *  - M-2: la creación de la Booking (paso 2) vuelve a tomar el lock del
     *    link y re-chequea booking_id ANTES de crear — si el webhook ganó
     *    la carrera mientras tanto, se reutiliza SU reserva en vez de crear
     *    una segunda. WebhookController hace el mismo compare-and-set sobre
     *    la misma fila.
     */
    public function captureOrder(Request $request, string $code): JsonResponse
    {
        $locale = $this->resolveLocale($request);

        // En un link de SALDO el pagador es el cliente de la reserva: sus datos
        // vienen de la reserva y el formulario no es obligatorio.
        $isBalanceLink = PaymentLink::where('code', $code)->where('purpose', PaymentLink::PURPOSE_BALANCE)->exists();
        $personRule = $isBalanceLink ? 'nullable' : 'required';

        $validated = $request->validate([
            'orderID' => ['required', 'string', 'max:100'],
            'customer_name' => [$personRule, 'string', 'max:255'],
            'customer_email' => [$personRule, 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'regex:/^\+?\d{7,15}$/'],
        ]);

        // Candado compartido con Culqi (por reserva, o por link si es suelto): nunca dos cobros a la vez.
        $link = PaymentLink::where('code', $code)->first();
        $mutex = $link ? Cache::lock($link->chargeLockKey(), 120) : null;

        if ($mutex && ! $mutex->get()) {
            return response()->json(['success' => false, 'code' => 'in_progress', 'message' => __('checkout_culqi.in_progress')], 409);
        }

        try {
            return $this->captureApprovedOrder($code, $validated, $locale);
        } finally {
            $mutex?->release();
        }
    }

    /** Cuerpo de captureOrder(), ya con el candado de cobro tomado. */
    private function captureApprovedOrder(string $code, array $validated, string $locale): JsonResponse
    {
        $orderId = $validated['orderID'];
        // M-3: referencia POR VALOR (&) — si el forceFill()->save() de más
        // abajo revienta DESPUÉS de que PayPal ya capturó el dinero, el
        // catch de abajo necesita saber que el cobro SÍ ocurrió para no
        // decirle al comprador "pago fallido" (ver docs/payment-links/
        // SECURITY.md M-3).
        $captureId = null;

        try {
            $step1 = DB::transaction(function () use ($code, $orderId, $validated, &$captureId) {
                /** @var PaymentLink|null $link */
                $link = PaymentLink::where('code', $code)->lockForUpdate()->first();

                if (! $link) {
                    throw new PaymentLinkUnavailableException('not_found');
                }

                // Replay idempotente: ya se pagó con ESTE mismo orderID.
                if ($link->status === 'paid' && $link->paypal_order_id === $orderId && $link->paypal_capture_id) {
                    return ['already_paid' => true, 'link' => $link, 'capture_id' => $link->paypal_capture_id];
                }

                if (! $link->isUsable()) {
                    throw new PaymentLinkUnavailableException('not_usable');
                }

                if ($link->paypal_order_id !== $orderId) {
                    throw new PaymentLinkUnavailableException('order_mismatch');
                }

                // Link de saldo: antes de mover dinero, la reserva debe seguir
                // con ESE saldo pendiente (si se pagó por otra vía, no se cobra de nuevo).
                if (! $link->balanceIsPayable()) {
                    throw new PaymentLinkUnavailableException('balance_changed');
                }

                // Revalida la fecha (si el link tiene una fija) ANTES de
                // capturar dinero real — mismo principio que
                // CheckoutController::assertBookableDates().
                // (Los links del operador están exentos del corte diario; solo una salida ya
                // ocurrida o un día bloqueado se rechaza.)
                if (! PaymentLinkBookingService::dateIsBookable($link)) {
                    throw new UnbookableDateException($link->travel_date->toDateString(), $link->tour_id);
                }

                // GET del pedido en PayPal y comparación del importe contra
                // el link — NUNCA contra el request. Comparado como texto
                // normalizado a 2 decimales, nunca con `==` sobre floats.
                $remoteOrder = $this->paypal->getOrder($orderId);
                $remoteAmount = $remoteOrder['purchase_units'][0]['amount']['value'] ?? null;
                $remoteCurrency = $remoteOrder['purchase_units'][0]['amount']['currency_code'] ?? null;

                $amountMatches = $remoteAmount !== null
                    && number_format((float) $remoteAmount, 2, '.', '') === number_format((float) $link->amount, 2, '.', '');
                $currencyMatches = $remoteCurrency !== null && strtoupper($remoteCurrency) === 'USD';

                if (! $amountMatches || ! $currencyMatches) {
                    Log::error('payment_link.capture.amount_mismatch', [
                        'code' => $this->maskCode($code),
                        'order_id' => $orderId,
                        'expected_amount' => (string) $link->amount,
                        'received_amount' => $remoteAmount,
                        'received_currency' => $remoteCurrency,
                    ]);

                    throw new PaymentLinkUnavailableException('amount_mismatch');
                }

                $captureResponse = $this->paypal->captureOrder($orderId);
                // Asignación INMEDIATA a la variable por referencia: a
                // partir de esta línea, el dinero YA está cobrado en
                // PayPal, pase lo que pase después.
                $captureId = $this->paypal->captureId($captureResponse);

                // Escritura durable AHORA, en esta misma transacción corta:
                // aunque la creación del Booking (paso 2, fuera de aquí)
                // falle después, el link queda con constancia de que
                // PayPal SÍ cobró — rastro para revisión manual, igual que
                // el marcador de sesión de PaymentLockService en el
                // checkout normal, pero persistente en BD. `buyer_*` (no
                // `customer_*`, ver docs/payment-links/SECURITY.md A-1)
                // guarda los datos REALES del comprador (los del
                // formulario, no el prefill del admin): si el paso 2
                // falla, es lo único que le queda al webhook / a un humano
                // para poder armar la reserva después.
                $link->forceFill([
                    'paypal_capture_id' => $captureId,
                    'paid_at' => now(),
                    // N-1: siempre 'paid' — ya no existe el link multiuso
                    // que se quedaba 'pending' después de cobrar.
                    'status' => 'paid',
                    'buyer_name' => $validated['customer_name'] ?? $link->booking?->customer_name,
                    'buyer_email' => $validated['customer_email'] ?? $link->booking?->customer_email,
                    'buyer_phone' => $validated['customer_phone'] ?? $link->booking?->customer_phone,
                ])->save();

                return ['already_paid' => false, 'link' => $link, 'capture_id' => $captureId];
            });
        } catch (PaymentLinkUnavailableException $e) {
            return response()->json(['error' => $this->unavailableMessage(
                PaymentLink::where('code', $code)->first(), $e->reason
            )], 422);
        } catch (UnbookableDateException $e) {
            return response()->json(['success' => false, 'message' => __('booking.date_outdated')], 422);
        } catch (PayPalCardDeclinedException $e) {
            return response()->json([
                'success' => false,
                'code' => 'card_declined',
                'message' => __('booking.card_declined'),
            ], 402);
        } catch (\Throwable $e) {
            if ($captureId) {
                // M-3: PayPal YA capturó el dinero, pero la escritura en BD
                // (forceFill()->save() de arriba) falló DESPUÉS — la
                // transacción completa de ese paso se revirtió, así que el
                // link sigue 'pending' sin rastro del cobro. No es seguro
                // decirle al comprador "pago fallido" (reintentaría y
                // pagaría dos veces): se deja constancia del cobro en un
                // escritura AISLADA (fuera de la tx que reventó) para que
                // createOrder()/captureOrder() ya no vuelvan a aceptar un
                // nuevo intento sobre este link, y se avisa al admin.
                Log::error('payment_link.capture.db_write_failed_after_paypal_capture', [
                    'code' => $this->maskCode($code),
                    'order_id' => $orderId,
                    'capture_id' => $captureId,
                    'message' => $e->getMessage(),
                ]);

                $this->persistOrphanCapture($code, $captureId);
                $this->notifyAdminOfCaptureWriteFailure($code, $orderId, $captureId, $e);

                return response()->json([
                    'success' => false,
                    'code' => 'payment_captured_booking_pending',
                    'message' => __('payment_links.captured_booking_pending', ['reference' => $captureId]),
                    'reference' => $captureId,
                ], 200);
            }

            // N-2: acá $captureId sigue null — no sabemos con CERTEZA si el
            // fallo pasó ANTES de que PayPal cobrara (seguro decir "pago
            // fallido") o DESPUÉS (p.ej. un timeout justo tras el capture,
            // en cuyo caso decirle "pago fallido" al comprador lo empuja a
            // reintentar y pagar dos veces). Se confirma el estado REAL en
            // PayPal con un getOrder() antes de decidir la respuesta.
            $recoveredCaptureId = $this->recoverCaptureIdFromPaypal($orderId);

            if ($recoveredCaptureId) {
                Log::warning('payment_link.capture.recovered_via_get_order_after_exception', [
                    'code' => $this->maskCode($code),
                    'order_id' => $orderId,
                    'capture_id' => $recoveredCaptureId,
                    'original_message' => $e->getMessage(),
                ]);

                $this->persistOrphanCapture($code, $recoveredCaptureId);
                $this->notifyAdminOfCaptureWriteFailure($code, $orderId, $recoveredCaptureId, $e);

                return response()->json([
                    'success' => false,
                    'code' => 'payment_captured_booking_pending',
                    'message' => __('payment_links.captured_booking_pending', ['reference' => $recoveredCaptureId]),
                    'reference' => $recoveredCaptureId,
                ], 200);
            }

            Log::error('payment_link.capture.error', [
                'code' => $this->maskCode($code),
                'order_id' => $orderId,
                'message' => $e->getMessage(),
            ]);

            return response()->json(['success' => false, 'message' => __('booking.payment_failed')], 500);
        }

        /** @var PaymentLink $link */
        $link = $step1['link'];
        $captureId = $step1['capture_id'];

        // BUG CORREGIDO (2026-11-21): un link LIGADO a una reserva (booking_id)
        // se trataba como "reserva ya creada" (más abajo: `$link->booking_id`
        // => success sin hacer nada). Con links de saldo eso devolvía éxito
        // SIN marcar la reserva como pagada. Un link de saldo tiene su propia
        // rama: nunca crea reserva, liquida la existente.
        if ($link->isBalance()) {
            return $this->finishBalancePayment($link, 'paypal', $captureId, (string) ($validated['customer_email'] ?? ''), $locale, $step1['already_paid']);
        }

        return $this->finishStandalonePayment($link, 'PayPal', $captureId, $validated, $locale, $step1['already_paid']);
    }

    /**
     * Paga con tarjeta (Culqi): token de un solo uso -> cargo -> reserva.
     *
     * - Link de SALDO / de pago de una reserva existente (purpose=balance): liquida la reserva
     *   ligada, nunca crea una nueva. El monto sale del link, que debe coincidir con lo que se
     *   cobraría hoy por esa reserva.
     * - Link SUELTO (purpose=standalone): cobra el monto del link y crea la reserva UNA sola vez,
     *   con los datos del comprador validados aquí (mismas reglas que captureOrder()).
     *
     * El monto sale SIEMPRE del link, nunca del request.
     */
    public function culqiCharge(Request $request, string $code): JsonResponse
    {
        $locale = $this->resolveLocale($request);

        if (! CheckoutInfo::paymentMethods()['culqi']) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.unavailable')], 503);
        }

        $link = PaymentLink::with(['booking', 'tour'])->where('code', $code)->first();

        if (! $link) {
            return response()->json(['success' => false, 'message' => __('payment_links.not_found')], 404);
        }

        // En un link de SALDO el pagador es el cliente de la reserva: sus datos vienen de la reserva.
        // En uno suelto, nombre y correo son obligatorios (con ellos se crea la reserva).
        $personRule = $link->isBalance() ? 'nullable' : 'required';

        $validated = $request->validate([
            'culqi_token' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_]+$/'],
            'customer_name' => [$personRule, 'string', 'max:255'],
            'customer_email' => [$personRule, 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'regex:/^\+?\d{7,15}$/'],
            'device_id' => CulqiThreeDS::deviceRule(),
        ], [
            'culqi_token.required' => __('checkout_culqi.token_missing'),
            'culqi_token.regex' => __('checkout_culqi.token_missing'),
        ]);

        $link->checkAndExpire();
        $link->refresh();

        if (! $link->isUsable()) {
            return response()->json(['success' => false, 'message' => $this->unavailableMessage($link)], 422);
        }

        if (! $link->balanceIsPayable()) {
            return response()->json(['success' => false, 'message' => $this->unavailableMessage($link, 'balance_changed')], 422);
        }

        // Fecha ya no reservable: se rechaza ANTES de cobrar (igual que en PayPal).
        if (! $link->isBalance() && ! PaymentLinkBookingService::dateIsBookable($link)) {
            return response()->json(['success' => false, 'message' => __('booking.date_outdated')], 422);
        }

        if ($changed = $this->amountChangedResponse($request, $link)) {
            return $changed;
        }

        // Un solo cobro en vuelo por reserva (o por link suelto): doble clic, dos pestañas, dos links
        // de la misma reserva o Culqi y PayPal a la vez.
        $mutex = Cache::lock($link->chargeLockKey(), 120);
        if (! $mutex->get()) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.in_progress')], 409);
        }

        $chargeId = null;
        $buyer = [];
        $attemptId = PaymentAttempt::newId();
        $submitted = false;

        try {
            // Re-lectura bajo el mutex: otra request pudo pagarlo mientras esperaba.
            $link->refresh();
            $link->load('booking');

            if (! $link->isUsable() || ! $link->balanceIsPayable()) {
                return response()->json(['success' => false, 'message' => $this->unavailableMessage($link, 'balance_changed')], 422);
            }

            if (! $link->isBalance() && ! PaymentLinkBookingService::dateIsBookable($link)) {
                return response()->json(['success' => false, 'message' => __('booking.date_outdated')], 422);
            }

            if ($changed = $this->amountChangedResponse($request, $link)) {
                return $changed;
            }

            $booking = $link->isBalance() ? $link->booking : null;

            $buyer = [
                'name' => $booking?->customer_name ?? ($validated['customer_name'] ?? null),
                'email' => $booking?->customer_email ?: ($validated['customer_email'] ?? null),
                'phone' => $booking?->customer_phone ?? ($validated['customer_phone'] ?? null),
            ];

            $amountCents = PaymentPlan::toCents($link->amount);

            if ($amountCents <= 0 || ! $buyer['email']) {
                return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 422);
            }

            [$kind, $description] = $this->linkChargeKind($link, $booking);

            // Un intento anterior de este link que quedó esperando 3DS ya no se puede reanudar.
            if (PaymentAttempt::available()) {
                PaymentAttempt::where('payment_link_id', $link->id)->where('status', PaymentAttempt::AWAITING_3DS)->pluck('attempt_id')
                    ->each(fn (string $id) => PaymentAttempt::abandonAwaiting($id, 'reemplazado por un intento nuevo'));
            }

            // Constancia ANTES de mandar el cobro: si el proceso muere o la respuesta se pierde, el link
            // queda "verificando" (nadie puede volver a pagarlo) y el cron averigua qué pasó. El importe
            // en el WHERE: si el operador lo cambió en este instante, no se cobra el viejo.
            PaymentAttempt::open($attemptId, [
                'kind' => 'link',
                'payment_link_id' => $link->id,
                'booking_id' => $booking?->id,
                'amount_cents' => $amountCents,
                'currency' => 'USD',
                'buyer_name' => $buyer['name'],
                'buyer_email' => $buyer['email'],
                'buyer_phone' => $buyer['phone'],
            ]);

            $reserved = PaymentLink::whereKey($link->id)->where('status', 'pending')->where('amount', $link->amount)->update([
                'status' => PaymentLink::VERIFYING,
                'buyer_name' => $buyer['name'],
                'buyer_email' => $buyer['email'],
                'buyer_phone' => $buyer['phone'],
            ]);

            if ($reserved !== 1) {
                PaymentAttempt::mark($attemptId, PaymentAttempt::NO_CHARGE);

                return response()->json(['success' => false, 'code' => 'amount_changed', 'message' => __('payment_links.amount_changed')], 409);
            }

            $submitted = true;

            return $this->submitLinkCharge($request, $link, $code, $attemptId, $buyer, [
                'amount_cents' => $amountCents,
                'kind' => $kind,
                'description' => $description,
                'booking' => $booking,
                'locale' => $locale,
                'token' => $validated['culqi_token'],
                'device_id' => $validated['device_id'] ?? null,
                'auth' => null,
            ]);

        } catch (\Throwable $e) {
            Log::error('payment_link.culqi_charge.error', ['code' => $this->maskCode($code), 'attempt_id' => $attemptId, 'message' => CulqiThreeDS::scrub($e->getMessage(), 300)]);
            // Ya se mandó a Culqi: pudo cobrarse. No se libera nada ni se invita a reintentar; el cron lo concilia.
            if ($submitted) {
                return response()->json([
                    'success' => false, 'code' => 'payment_verifying', 'reference' => $attemptId,
                    'message' => __('payment_links.verifying'),
                ], 202);
            }

            $this->reopenAfterRejection($link, $attemptId);

            return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 500);

        } finally {
            $mutex->release();
        }
    }

    /**
     * Segundo envío del cobro de un link, tras la autenticación 3DS. Importe y comprador salen del
     * intento guardado y deben seguir siendo los del link; token, dispositivo y sesión, los del primer
     * envío. El link se vuelve a reservar ("verificando") igual que en el primero: si mientras tanto se
     * pagó por otra vía o cambió el importe, no se cobra.
     */
    public function culqiChargeThreeDs(Request $request, string $code): JsonResponse
    {
        $locale = $this->resolveLocale($request);

        if (! CheckoutInfo::paymentMethods()['culqi']) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.unavailable')], 503);
        }

        $link = PaymentLink::with(['booking', 'tour'])->where('code', $code)->first();

        if (! $link) {
            return response()->json(['success' => false, 'message' => __('payment_links.not_found')], 404);
        }

        $validated = $request->validate(array_merge(CulqiThreeDS::rules(), [
            'culqi_token' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_]+$/'],
        ]), [
            'culqi_token.required' => __('checkout_culqi.token_missing'),
            'culqi_token.regex' => __('checkout_culqi.token_missing'),
        ]);

        $mutex = Cache::lock($link->chargeLockKey(), 120);
        if (! $mutex->get()) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.in_progress')], 409);
        }

        $attemptId = $validated['attempt_id'];
        $resumed = false;
        $submitted = false;

        try {
            $link->refresh();
            $link->load('booking');

            $attempt = PaymentAttempt::findByAttemptId($attemptId);
            $meta = is_array($attempt?->payload['threeds'] ?? null) ? $attempt->payload['threeds'] : [];

            $fresh = ! empty($meta['requested_at']) && Carbon::parse($meta['requested_at'])->gt(now()->subMinutes(CulqiThreeDS::TTL_MINUTES));
            $owner = $attempt && $attempt->kind === 'link' && (int) $attempt->payment_link_id === (int) $link->id
                && hash_equals((string) ($meta['session_hash'] ?? ''), CulqiThreeDS::hash($request->session()->getId()))
                && hash_equals((string) ($meta['token_hash'] ?? ''), CulqiThreeDS::hash($validated['culqi_token']));
            $mine = $owner && $attempt->status === PaymentAttempt::AWAITING_3DS;

            // Reenvío de un 3DS que ya se mandó a cobrar: nunca decir "no se te ha cobrado".
            if ($owner && in_array($attempt->status, [PaymentAttempt::STARTED, PaymentAttempt::UNCERTAIN, PaymentAttempt::CHARGED], true)) {
                return response()->json(['success' => false, 'code' => 'payment_verifying', 'reference' => $attemptId, 'message' => __('payment_links.verifying')], 202);
            }

            if (! $mine || ! $fresh) {
                if ($mine) {
                    PaymentAttempt::abandonAwaiting($attemptId, '3DS vencido');
                }
                Log::error('culqi.3ds_resume_rejected', ['flow' => 'link', 'attempt_id' => $attemptId, 'status' => $attempt?->status, 'expired' => $mine && ! $fresh]);

                return response()->json(['success' => false, 'code' => '3ds_invalid', 'message' => __('checkout_culqi.three_ds_expired')], 409);
            }

            $booking = $link->isBalance() ? $link->booking : null;
            $amountCents = PaymentPlan::toCents($link->amount);

            if (! $link->isUsable() || ! $link->balanceIsPayable() || $amountCents <= 0 || $amountCents !== (int) $attempt->amount_cents
                || (! $link->isBalance() && ! PaymentLinkBookingService::dateIsBookable($link))) {
                PaymentAttempt::abandonAwaiting($attemptId, 'el link cambió durante el 3DS');

                return response()->json(['success' => false, 'code' => 'amount_changed', 'message' => __('payment_links.amount_changed')], 409);
            }

            // Mismo comprador que en el primer envío (los datos del request no cuentan).
            $buyer = ['name' => $attempt->buyer_name, 'email' => $attempt->buyer_email, 'phone' => $attempt->buyer_phone];

            if (! PaymentAttempt::resumeFromThreeDs($attemptId)) {
                return response()->json(['success' => false, 'message' => __('checkout_culqi.in_progress')], 409);
            }
            $resumed = true;

            $reserved = PaymentLink::whereKey($link->id)->where('status', 'pending')->where('amount', $link->amount)->update([
                'status' => PaymentLink::VERIFYING,
                'buyer_name' => $buyer['name'],
                'buyer_email' => $buyer['email'],
                'buyer_phone' => $buyer['phone'],
            ]);

            if ($reserved !== 1) {
                PaymentAttempt::mark($attemptId, PaymentAttempt::NO_CHARGE, null, 'el link ya no estaba disponible tras el 3DS');

                return response()->json(['success' => false, 'code' => 'amount_changed', 'message' => __('payment_links.amount_changed')], 409);
            }

            [$kind, $description] = $this->linkChargeKind($link, $booking);

            $submitted = true;

            return $this->submitLinkCharge($request, $link, $code, $attemptId, $buyer, [
                'amount_cents' => $amountCents,
                'kind' => $kind,
                'description' => $description,
                'booking' => $booking,
                'locale' => $locale,
                'token' => $validated['culqi_token'],
                'device_id' => $meta['device_id'] ?? null,
                'auth' => CulqiThreeDS::authentication($validated),
            ]);

        } catch (\Throwable $e) {
            Log::error('payment_link.culqi_charge_3ds.error', ['code' => $this->maskCode($code), 'attempt_id' => $attemptId, 'message' => CulqiThreeDS::scrub($e->getMessage(), 300)]);
            // Ya se mandó a Culqi: pudo cobrarse. No se libera nada ni se invita a reintentar; el cron lo concilia.
            if ($submitted) {
                return response()->json([
                    'success' => false, 'code' => 'payment_verifying', 'reference' => $attemptId,
                    'message' => __('payment_links.verifying'),
                ], 202);
            }

            if ($resumed) {
                $this->reopenAfterRejection($link, $attemptId);
            }

            return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 500);

        } finally {
            $mutex->release();
        }
    }

    /** @return array{0: string, 1: string} [kind de la metadata, descripción del cargo] */
    private function linkChargeKind(PaymentLink $link, ?Booking $booking): array
    {
        return match (true) {
            ! $link->isBalance() => ['payment_link', 'Lima View Tours - link de pago'],
            $booking->payment_status === 'pending' => ['booking_payment', 'Lima View Tours - pago '.$booking->reference],
            default => ['balance', 'Lima View Tours - saldo '.$booking->reference],
        };
    }

    /**
     * Manda el cargo del link (primer envío o segundo, con authentication_3DS) y lo cierra según la
     * respuesta. Se llama con el mutex del link tomado y el link ya en "verificando".
     *
     * @param  array{amount_cents: int, kind: string, description: string, booking: ?Booking, locale: string, token: string, device_id: ?string, auth: ?array}  $c
     */
    private function submitLinkCharge(Request $request, PaymentLink $link, string $code, string $attemptId, array $buyer, array $c): JsonResponse
    {
        $locale = $c['locale'];
        $amountCents = $c['amount_cents'];
        $chargeId = null;

        try {
            $body = [
                'amount' => $amountCents,
                'currency_code' => 'USD',
                'email' => $buyer['email'],
                'source_id' => $c['token'],
                'capture' => true,
                'description' => mb_substr($c['description'], 0, 80),
                'metadata' => array_filter([
                    'locale' => $locale,
                    'kind' => $c['kind'],
                    'booking' => $c['booking']?->reference,
                    'attempt_id' => $attemptId,
                    'payment_link_id' => (string) $link->id,
                    'payment_link' => $this->maskCode($link->code),
                    'charged_now' => number_format(PaymentPlan::fromCents($amountCents), 2, '.', ''),
                ]),
            ];
            // Datos reales del comprador (sin inventar dirección/ciudad/país) y el MISMO device id en los dos envíos.
            if ($antifraud = CulqiThreeDS::antifraud($buyer['name'] ?? null, $buyer['phone'] ?? null, $c['device_id'])) {
                $body['antifraud_details'] = $antifraud;
            }
            if ($c['auth']) {
                $body['authentication_3DS'] = $c['auth'];
            }

            $charge = $this->culqi->createCharge($body);

            // Sin id no hay cargo: null, para que un fallo posterior no se tome como dinero cobrado.
            $chargeId = ((string) ($charge['id'] ?? '')) ?: null;
            $outcome = $charge['outcome']['type'] ?? null;
            $review = ($charge['action_code'] ?? null) === 'REVIEW';

            // REVIEW = el banco pide autenticar (3DS): NO hay cargo. Se guarda el intento como "esperando
            // 3DS" y el link vuelve a "pendiente" (no hay nada cobrado ni por conciliar); el segundo envío
            // lo vuelve a reservar con el mismo importe. (El registro de error ya lo dejó PaymentService.)
            if ($review && $chargeId === null && $c['auth'] === null && PaymentAttempt::awaitThreeDs($attemptId, [
                'token_hash' => CulqiThreeDS::hash($c['token']),
                'session_hash' => CulqiThreeDS::hash($request->session()->getId()),
                'device_id' => $c['device_id'],
            ])) {
                PaymentLink::whereKey($link->id)->where('status', PaymentLink::VERIFYING)->update(['status' => 'pending']);

                return response()->json([
                    'success' => false,
                    'code' => '3ds_required',
                    'attempt_id' => $attemptId,
                    'amount_cents' => $amountCents,
                    'message' => __('checkout_culqi.three_ds_required'),
                ]);
            }

            // Cargo no aprobado (REVIEW sin poder autenticar, o rechazado con HTTP 200/201).
            if ($chargeId === null || $outcome !== PaymentService::OUTCOME_OK || $review) {
                $chargeId = null;
                $this->reopenAfterRejection($link, $attemptId);

                return response()->json([
                    'success' => false,
                    'code' => 'card_declined',
                    'message' => $review ? __('checkout_culqi.three_ds_failed') : CulqiThreeDS::declineMessageForCharge($charge),
                ], 402);
            }

            // Dinero cobrado: constancia durable AHORA (mismo patrón M-3 que PayPal). `buyer_*` guarda
            // los datos REALES del comprador: si crear la reserva falla después, es lo único que le
            // queda al webhook / a un humano para armarla.
            DB::transaction(function () use ($link, $chargeId, $buyer) {
                $fresh = PaymentLink::where('id', $link->id)->lockForUpdate()->first();
                $fresh->forceFill([
                    'culqi_charge_id' => $chargeId,
                    'paid_at' => now(),
                    'status' => 'paid',
                    'buyer_name' => $buyer['name'],
                    'buyer_email' => $buyer['email'],
                    'buyer_phone' => $buyer['phone'],
                ])->save();
            });
            PaymentAttempt::mark($attemptId, PaymentAttempt::CHARGED, $chargeId);

            $link->refresh();

            if ($link->isBalance()) {
                return $this->finishBalancePayment($link, 'culqi', $chargeId, (string) $buyer['email'], $locale, false);
            }

            return $this->finishStandalonePayment($link, 'Culqi', $chargeId, [
                'customer_name' => $buyer['name'],
                'customer_email' => $buyer['email'],
                'customer_phone' => $buyer['phone'],
            ], $locale, false);

        } catch (CulqiChargeUncertainException $e) {
            // Pudo cobrarse: el link se queda "verificando" y no se invita a reintentar.
            PaymentAttempt::mark($attemptId, PaymentAttempt::UNCERTAIN, $e->chargeId, $e->getMessage());
            $what = $link->isBalance() ? 'reserva '.$link->booking?->reference : 'link de pago n.º '.$link->id;
            $this->alerts->uncertainCharge($attemptId, $what, (float) $link->amount, $buyer, '', $link);

            return response()->json([
                'success' => false,
                'code' => 'payment_verifying',
                'message' => __('payment_links.verifying'),
                'reference' => $attemptId,
            ], 202);

        } catch (CulqiChargeDeclinedException $e) {
            $this->reopenAfterRejection($link, $attemptId);

            return response()->json(['success' => false, 'code' => 'card_declined', 'message' => CulqiThreeDS::declineMessage($e->declineCode, $e->culqiType)], 402);

        } catch (\Throwable $e) {
            Log::error('payment_link.culqi_charge.error', [
                'code' => $this->maskCode($code),
                'attempt_id' => $attemptId,
                'charge_id' => $chargeId,
                'message' => CulqiThreeDS::scrub($e->getMessage(), 300),
            ]);

            if ($chargeId !== null) {
                // Cobrado pero no registrado: rastro aislado (con los datos del comprador, para que el
                // webhook pueda completar la reserva) + aviso al admin. NO invita a reintentar.
                PaymentLink::where('id', $link->id)->update(array_filter([
                    'culqi_charge_id' => $chargeId,
                    'paid_at' => $link->paid_at ?? now(),
                    'status' => 'paid',
                    'buyer_name' => $link->buyer_name ?? ($buyer['name'] ?? null),
                    'buyer_email' => $link->buyer_email ?? ($buyer['email'] ?? null),
                    'buyer_phone' => $link->buyer_phone ?? ($buyer['phone'] ?? null),
                ], fn ($v) => $v !== null));
                PaymentAttempt::mark($attemptId, PaymentAttempt::CHARGED, $chargeId);
                $this->notifyAdminOfCaptureWriteFailure($link->code, null, $chargeId, $e, 'Culqi');

                return response()->json([
                    'success' => false,
                    'code' => 'payment_captured_booking_pending',
                    'message' => __('payment_links.captured_booking_pending', ['reference' => $chargeId]),
                    'reference' => $chargeId,
                ], 200);
            }

            // Acá NO hubo cobro con certeza: todo lo dudoso llega como CulqiChargeUncertainException.
            $this->reopenAfterRejection($link, $attemptId);

            return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 500);
        }
    }

    /**
     * Rechazo cierto (no se cobró): el link vuelve a estar disponible para otro intento. Los datos del
     * comprador quedan: puede haber un intento anterior, liberado a mano, cuyo cargo aparezca después.
     */
    private function reopenAfterRejection(PaymentLink $link, string $attemptId): void
    {
        PaymentAttempt::mark($attemptId, PaymentAttempt::DECLINED);
        PaymentLink::whereKey($link->id)->where('status', PaymentLink::VERIFYING)->update(['status' => 'pending']);
    }

    /**
     * La página manda el importe que está mostrando SOLO para compararlo (el cobro sale siempre de la
     * BD). Si el operador lo cambió con la página abierta, no se cobra: 409 y que recargue.
     */
    private function amountChangedResponse(Request $request, PaymentLink $link): ?JsonResponse
    {
        $shown = $request->input('shown_amount_cents');

        if ($shown === null || (is_numeric($shown) && (int) $shown === PaymentPlan::toCents($link->amount))) {
            return null;
        }

        $message = __('payment_links.amount_changed');

        return response()->json(['success' => false, 'code' => 'amount_changed', 'message' => $message, 'error' => $message], 409);
    }

    /**
     * El cliente vuelve a abrir un link "verificando": se le pregunta a Culqi ahora (máx. 1 vez por
     * minuto), así no depende solo del cron.
     */
    private function tryToResolveUncertainCharge(PaymentLink $link): void
    {
        if (! $link->isBeingVerified()) {
            return;
        }

        $pending = $link->status === PaymentLink::VERIFYING
            ? $link
            : PaymentLink::where('booking_id', $link->booking_id)->where('status', PaymentLink::VERIFYING)->first();

        if ($pending && Cache::add('culqi-reconcile:'.$pending->id, 1, 60)) {
            app(CulqiReconciliationService::class)->reconcileLink($pending);
            $link->unsetRelation('booking');
        }
    }

    /** Entró un segundo cobro por algo ya pagado: nada de página de éxito normal. El aviso al admin ya salió. */
    private function duplicateChargeResponse(string $reference): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'duplicate_charge',
            'message' => __('payment_links.duplicate_charge', ['reference' => $reference]),
            'reference' => $reference,
        ], 200);
    }

    /**
     * Cierre común (PayPal y Culqi) del pago de un link SUELTO: crea la reserva UNA sola vez
     * (PaymentLinkBookingService, bajo el lock del link), avisa y deja la sesión lista para la
     * página de gracias. Idempotente: un replay no crea una segunda reserva ni re-dispara la conversión.
     *
     * @param  string  $gateway  nombre para el aviso al admin: PayPal | Culqi
     * @param  array{customer_name: string, customer_email: string, customer_phone?: ?string}  $validated
     */
    private function finishStandalonePayment(PaymentLink $link, string $gateway, string $reference, array $validated, string $locale, bool $alreadyPaid): JsonResponse
    {
        if ($alreadyPaid) {
            $booking = $link->booking_id ? Booking::find($link->booking_id) : null;

            if (! $booking) {
                // Ventana minúscula: el paso 2 (creación de la reserva) de OTRA request concurrente
                // todavía no terminó. No es un error del comprador — pedirle que espere, nunca
                // que reintente el pago (ya se cobró).
                return response()->json([
                    'success' => false,
                    'code' => 'payment_captured_booking_pending',
                    'message' => __('payment_links.processing_wait'),
                    'reference' => $reference,
                ], 200);
            }

            // B-7: un replay con el code+orderID de OTRA persona no debe cargar la reserva ajena en
            // la sesión de quien pregunta (la página de gracias mostraría su PII) ni disparar de nuevo
            // el evento de conversión. Solo se rellena la sesión cuando el correo de ESTE request
            // coincide con el de la reserva.
            if (strcasecmp(trim((string) ($validated['customer_email'] ?? '')), (string) $booking->customer_email) === 0) {
                session()->put('last_bookings', collect([$booking])->toArray());
                session()->put('conversion_pending', true);
            } else {
                Log::warning('payment_link.capture.replay_email_mismatch', [
                    'code' => $this->maskCode($link->code),
                    'booking_id' => $booking->id,
                ]);
            }

            return response()->json([
                'success' => true,
                'redirect' => route('checkout.thanks', ['locale' => $locale]),
            ]);
        }

        // M-2: el lock de la MISMA fila que usa el webhook y el re-chequeo de booking_id dentro del
        // servicio: si el webhook ya creó la reserva mientras este request hacía el cobro, se reutiliza.
        try {
            $result = $this->linkBookings->createForPaidLink($link->id, $reference, $validated, $locale);
            $booking = $result['booking'];

            if ($result['duplicate'] ?? false) {
                return $this->duplicateChargeResponse($reference);
            }

            if ($result['created']) {
                Log::info('payment_link.paid', [
                    'code' => $this->maskCode($link->code),
                    'gateway' => $gateway,
                    'reference' => $reference,
                    'booking_id' => $booking->id,
                ]);

                $this->notifier->send($result['bookings'], true, $result['customer']['customer_email']);
            } else {
                Log::info('payment_link.capture.booking_already_created_by_webhook', [
                    'code' => $this->maskCode($link->code),
                    'booking_id' => $booking->id,
                ]);
            }

            session()->put('last_bookings', collect([$booking])->toArray());
            session()->put('conversion_pending', true);

            return response()->json([
                'success' => true,
                'redirect' => route('checkout.thanks', ['locale' => $locale]),
            ]);

        } catch (\Throwable $e) {
            // El dinero YA se cobró (constancia durable dejada en el link) y la reserva no se pudo
            // crear. No hay reintento seguro: mismo contrato que CheckoutController.
            Log::error('payment_link.capture_succeeded_booking_failed', [
                'code' => $this->maskCode($link->code),
                'gateway' => $gateway,
                'reference' => $reference,
                'message' => $e->getMessage(),
            ]);

            $this->notifyAdminOfCaptureWriteFailure($link->code, $link->paypal_order_id, $reference, $e, $gateway);

            return response()->json([
                'success' => false,
                'code' => 'payment_captured_booking_pending',
                'message' => __('payment_links.captured_booking_pending', ['reference' => $reference]),
                'reference' => $reference,
            ], 200);
        }
    }

    /**
     * Cierre común (PayPal y Culqi) del pago de un link de SALDO: liquida la
     * reserva LIGADA — nunca crea una reserva nueva. Idempotente: un replay
     * (doble clic, reintento de red) no vuelve a registrar ni a notificar.
     *
     * @param  string  $type  paypal | culqi
     */
    private function finishBalancePayment(PaymentLink $link, string $type, string $reference, string $payerEmail, string $locale, bool $alreadyPaid): JsonResponse
    {
        $booking = $link->booking_id ? Booking::find($link->booking_id) : null;

        if (! $booking) {
            // El link dice pagado pero no hay reserva a la que aplicarlo: revisión manual.
            Log::error('payment_link.balance.booking_missing', ['code' => $this->maskCode($link->code), 'reference' => $reference]);
            $this->notifyAdminOfCaptureWriteFailure($link->code, $link->paypal_order_id, $reference, new \RuntimeException('El link de saldo no tiene reserva asociada.'));

            return response()->json([
                'success' => false,
                'code' => 'payment_captured_booking_pending',
                'message' => __('payment_links.captured_booking_pending', ['reference' => $reference]),
                'reference' => $reference,
            ], 200);
        }

        // Reserva que estaba pendiente de pago (nunca pagó nada): esto es el PAGO completo, no un saldo.
        // (Si el webhook la liquidó un instante antes, payment_reference ya es este mismo cobro.)
        $wasPending = $booking->payment_status === 'pending' || $booking->payment_reference === $reference;

        try {
            $settledNow = $this->balance->settle($booking, $type, $reference, (float) $link->amount, $link);
        } catch (\Throwable $e) {
            // El dinero YA se cobró y no se pudo registrar: sin reintento seguro.
            Log::error('payment_link.balance.settle_failed_after_charge', [
                'code' => $this->maskCode($link->code),
                'booking' => $booking->reference,
                'reference' => $reference,
                'message' => $e->getMessage(),
            ]);
            $this->notifyAdminOfCaptureWriteFailure($link->code, $link->paypal_order_id, $reference, $e);

            return response()->json([
                'success' => false,
                'code' => 'payment_captured_booking_pending',
                'message' => __('payment_links.captured_booking_pending', ['reference' => $reference]),
                'reference' => $reference,
            ], 200);
        }

        if (! $settledNow && ! $this->balance->hasRecorded($booking->fresh() ?? $booking, $reference)) {
            return $this->duplicateChargeResponse($reference);
        }

        if ($settledNow) {
            Log::info('payment_link.balance_paid', [
                'code' => $this->maskCode($link->code),
                'booking' => $booking->reference,
                'reference' => $reference,
                'type' => $type,
            ]);

            $this->balance->notifyBalancePaid($booking, $wasPending);
        }

        // B-7: un replay con el code de OTRA persona no debe cargar la reserva
        // ajena en la sesión de quien pregunta (la página de gracias muestra PII).
        // Quien acaba de pagar (paidHere, aunque el webhook lo registrara antes) es el dueño de la sesión; en un replay se exige el correo de la reserva.
        $paidHere = $settledNow || ! $alreadyPaid;
        $sameOwner = $paidHere || ($payerEmail !== '' && strcasecmp(trim($payerEmail), (string) $booking->customer_email) === 0);

        if ($sameOwner) {
            session()->put('last_bookings', collect([$booking->fresh()])->toArray());
            // Pago de una reserva que estaba pendiente = compra normal pagada al 100% (evento purchase);
            // pago de un saldo = evento balance_payment, como siempre.
            session()->put('last_payment', [
                'kind' => $wasPending ? 'booking' : 'balance',
                'type' => $type,
                'mode' => $wasPending ? 'full' : 'balance',
                'amount' => (float) $link->amount,
                'balance' => 0.0,
                'total' => (float) $booking->total_price,
                'currency' => 'USD',
                'reference' => $reference,
            ]);
            // Un replay no re-dispara el evento de conversión.
            session()->put('conversion_pending', $paidHere);
        } else {
            Log::warning('payment_link.capture.replay_email_mismatch', [
                'code' => $this->maskCode($link->code),
                'booking_id' => $booking->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'redirect' => route('checkout.thanks', ['locale' => $locale]),
        ]);
    }

    /**
     * Texto claro para cada motivo de "no disponible", compartido por
     * show() (render) y create/captureOrder() (JSON). $link puede ser null
     * (código inexistente).
     */
    private function unavailableMessage(?PaymentLink $link, ?string $reason = null): string
    {
        if (! $link) {
            return __('payment_links.not_found');
        }

        return match (true) {
            $link->isBeingVerified() => __('payment_links.verifying'),
            $reason === 'order_mismatch', $reason === 'amount_mismatch' => __('booking.payment_failed'),
            // Link de saldo cuya reserva ya está pagada => "ya pagado"; si solo cambió el monto => aviso de saldo cambiado.
            $reason === 'balance_changed' && $link->booking?->payment_status === 'paid' => __('payment_links.already_paid'),
            $reason === 'balance_changed' => __('payment_links.balance_changed'),
            in_array($link->status, ['paid', PaymentLink::BOOKING_DELETED], true) => __('payment_links.already_paid'),
            $link->status === 'cancelled' => __('payment_links.cancelled'),
            $link->status === 'expired' || $link->isPastExpiry() => __('payment_links.expired'),
            default => __('payment_links.not_available'),
        };
    }

    /**
     * Detecta el idioma preferido del navegador, igual que la redirección
     * de '/' en routes/web.php — esta ruta vive FUERA del grupo {locale}
     * (un link de pago es un único enlace compartible, no traducido por URL).
     */
    private function resolveLocale(Request $request, ?PaymentLink $link = null): string
    {
        $supported = config('app.supported_locales', ['es', 'en', 'pt']);

        // 1) ?lang= explícito (solo valores soportados). La página lo añade a
        //    las URLs de createOrder/captureOrder para que el POST use el
        //    MISMO idioma que se mostró, sin recalcularlo por navegador.
        $lang = $request->query('lang');
        if (is_string($lang) && in_array($lang, $supported, true)) {
            app()->setLocale($lang);

            return $lang;
        }

        // 2) Idioma fijado por el admin en el link.
        if ($link === null) {
            $code = $request->route('code');
            $link = is_string($code) ? PaymentLink::where('code', $code)->first() : null;
        }
        if ($link && is_string($link->locale) && in_array($link->locale, $supported, true)) {
            app()->setLocale($link->locale);

            return $link->locale;
        }

        // 3) Accept-Language del navegador, 4) fallback.
        $preferred = $request->getPreferredLanguage($supported);

        if (! $preferred) {
            $rawLang = substr($request->server('HTTP_ACCEPT_LANGUAGE', ''), 0, 2);
            $preferred = ($rawLang === 'pt') ? 'pt' : config('app.locale', 'es');
        }

        app()->setLocale($preferred);

        return $preferred;
    }

    /**
     * B-1: nunca el código completo del link en logs/analítica — ver
     * PaymentLink::maskCode().
     */
    private function maskCode(string $code): string
    {
        return PaymentLink::maskCode($code);
    }

    /**
     * N-2: deja constancia AISLADA (bajo lock, en su propia transacción) de
     * que PayPal capturó un pago que nuestro flujo síncrono no llegó a
     * registrar a tiempo — mismo patrón forense que M-3, reutilizado tanto
     * desde createOrder() (orden anterior encontrada ya COMPLETED) como
     * desde el catch de captureOrder() (getOrder() de recuperación).
     * Idempotente: si el link YA tiene ESTE mismo capture_id, no hace nada.
     */
    private function persistOrphanCapture(string $code, string $captureId): void
    {
        try {
            DB::transaction(function () use ($code, $captureId) {
                $link = PaymentLink::where('code', $code)->lockForUpdate()->first();

                if (! $link || $link->paypal_capture_id === $captureId) {
                    return;
                }

                // Query builder (update()), NO $link->save(): igual que el
                // escrito forense original de M-3, esta escritura tiene que
                // sobrevivir aunque el guardado NORMAL del modelo esté
                // fallando — que es justamente el escenario que la dispara.
                // ->save() dispararía 'saving' y heredaría cualquier motivo
                // por el que el guardado normal ya está fallando.
                PaymentLink::where('id', $link->id)->update([
                    'paypal_capture_id' => $captureId,
                    'paid_at' => $link->paid_at ?? now(),
                    // Conservador a propósito: es un camino de recuperación
                    // ante ambigüedad, no el flujo normal — se bloquea el
                    // link a que un humano lo revise, en vez de arriesgar un
                    // segundo cobro.
                    'status' => 'paid',
                ]);

                Log::warning('payment_link.orphan_capture_persisted', [
                    'code' => $this->maskCode($code),
                    'capture_id' => $captureId,
                ]);
            });
        } catch (\Throwable $inner) {
            Log::critical('payment_link.orphan_capture_persist_failed', [
                'code' => $this->maskCode($code),
                'capture_id' => $captureId,
                'message' => $inner->getMessage(),
            ]);
        }
    }

    /**
     * N-2: cuando captureOrder() revienta SIN haber llegado a asignar
     * $captureId (la llamada a PayPal::captureOrder() en sí falló o el
     * cliente nunca recibió la respuesta), no es seguro asumir que el cobro
     * NO ocurrió — un timeout puede ocurrir justo DESPUÉS de que PayPal ya
     * capturó. Se confirma el estado real con un getOrder() antes de decidir
     * "pago fallido". Devuelve null si la orden sigue sin estar COMPLETED, o
     * si el propio getOrder() también falla (red caída, etc. — en ese caso
     * "pago fallido" sigue siendo la respuesta más segura, no se asume éxito).
     */
    private function recoverCaptureIdFromPaypal(string $orderId): ?string
    {
        try {
            $order = $this->paypal->getOrder($orderId);
        } catch (\Throwable $e) {
            return null;
        }

        if (($order['status'] ?? null) !== 'COMPLETED') {
            return null;
        }

        return $order['purchase_units'][0]['payments']['captures'][0]['id'] ?? null;
    }

    /**
     * M-3: aviso al admin cuando PayPal ya cobró pero algo falló después
     * (escritura en BD o creación de la reserva). Reutiliza la misma
     * resolución de destinatarios que BookingNotifier usa para el aviso
     * normal de reserva nueva (Setting::get('booking_notification_email')).
     * Best-effort: un fallo de correo se loguea pero no cambia la respuesta
     * ya decidida al comprador.
     */
    private function notifyAdminOfCaptureWriteFailure(string $code, ?string $orderId, ?string $captureId, \Throwable $e, string $gateway = 'PayPal'): void
    {
        try {
            $recipients = $this->notifier->adminRecipients();

            if (empty($recipients)) {
                return;
            }

            Mail::raw(
                "Un cobro de {$gateway} para el link de pago {$this->maskCode($code)} se capturó correctamente "
                ."(id del cobro: {$captureId}, order_id: {$orderId}), pero la reserva no se pudo confirmar "
                ."automáticamente. Motivo técnico: {$e->getMessage()}\n\n"
                .'Revisa el link en /admin/payment-links y, si hace falta, crea la reserva a mano desde el panel. '
                ."NO se debe volver a cobrar: el pago ya está registrado en {$gateway}.",
                function ($m) use ($recipients) {
                    $m->to($recipients)->subject('[Acción requerida] Cobro capturado sin reserva — Lima View Tours');
                }
            );
        } catch (\Throwable $mailException) {
            Log::warning('payment_link.capture.admin_alert_failed', [
                'code' => $this->maskCode($code),
                'message' => $mailException->getMessage(),
            ]);
        }
    }
}
