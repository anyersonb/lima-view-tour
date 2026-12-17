<?php

namespace App\Http\Controllers;

use App\Exceptions\CulqiChargeDeclinedException;
use App\Exceptions\CulqiChargeUncertainException;
use App\Models\PaymentAttempt;
use App\Services\GatewayChargeService;
use App\Services\PaymentAlertService;
use App\Exceptions\PayPalCardDeclinedException;
use App\Exceptions\UnbookableDateException;
use App\Http\Requests\ProcessPaymentRequest;
use App\Models\BlockedDate;
use App\Services\AbandonedCartService;
use App\Services\BookingCreationService;
use App\Services\BookingNotifier;
use App\Services\CartService;
use App\Services\PaymentLockService;
use App\Services\PaymentService;
use App\Services\PayPalService;
use App\Support\CulqiThreeDS;
use Illuminate\Support\Carbon;
use App\Support\BookingCalendar;
use App\Support\CheckoutPayment;
use App\Support\PaymentPlan;
use App\Support\TourLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CartService $cart,
        private readonly PaymentService $payment,
        private readonly PayPalService $paypal,
        private readonly BookingNotifier $notifier,
        private readonly AbandonedCartService $abandoned,
        private readonly PaymentLockService $paymentLock,
        private readonly BookingCreationService $bookingCreator,
    ) {}

    /**
     * The payment form now lives inside the cart page (3-step flow).
     * Redirect to cart.index, optionally jumping to the payment step via hash.
     */
    public function showPaymentForm(Request $request): View|RedirectResponse
    {
        $locale = app()->getLocale();

        try {
            $items = $this->cart->items();

            if ($items->isEmpty()) {
                return redirect()
                    ->route('cart.index', ['locale' => $locale])
                    ->with('error', __('cart.empty_checkout_redirect'));
            }

            return redirect()
                ->route('cart.index', ['locale' => $locale])
                ->with('open_step', 'pago');

        } catch (\Throwable $e) {
            Log::error('checkout.show_payment_form.error', ['message' => $e->getMessage()]);

            return redirect()
                ->route('cart.index', ['locale' => $locale])
                ->with('error', 'Ocurrió un error al cargar el formulario de pago.');
        }
    }

    /**
     * Process a "pay later" booking: creates pending bookings, sends emails,
     * clears the cart and redirects to the thanks page.
     *
     * The "pay now" flow is handled by paypalCreateOrder + paypalCaptureOrder.
     */
    public function processPayment(ProcessPaymentRequest $request): RedirectResponse|JsonResponse
    {
        $response = $this->processPaymentRedirect($request);

        // El checkout final (JS) llama por fetch con Accept: JSON: se traduce la redirección
        // (gracias = éxito; cualquier otra = error con el aviso en flash) a JSON.
        if ($request->expectsJson()) {
            $msg = $request->session()->pull('error');
            $thanks = route('checkout.thanks', ['locale' => app()->getLocale()]);
            if ($response->getTargetUrl() === $thanks) {
                return response()->json(['success' => true, 'redirect' => $thanks]);
            }

            return response()->json(['success' => false, 'message' => $msg ?: __('checkout_ui.generic_error')], 422);
        }

        return $response;
    }

    private function processPaymentRedirect(ProcessPaymentRequest $request): RedirectResponse
    {
        $locale = app()->getLocale();

        // Contrato del checkout final (nombre y apellido, recojo o "aún no tengo"); lanza
        // ValidationException (422 JSON / redirect con errores) y por eso va fuera del try.
        $this->applyCheckoutContract($request, $locale, true);

        try {
            // Puerta 3 del mismo bloqueo que paypalCreateOrder() /
            // paypalCaptureOrder(): un pago con PayPal que se cobró pero
            // cuya reserva no se creó no debe poder "resolverse" grabando en
            // su lugar una reserva pendiente por "pagar luego" sobre el
            // mismo carrito — el carrito sigue lleno porque finalizeBookings()
            // lanzó ANTES de llegar a cart->clear(). Esta ruta no responde
            // JSON: redirige con el mismo mensaje de revisión manual.
            if ($lock = $this->paymentLock->current()) {
                Log::warning('checkout.process_payment: blocked, pending manual review lock', [
                    'capture_id' => $lock['capture_id'],
                ]);

                return redirect()
                    ->route('cart.index', ['locale' => $locale])
                    ->with('error', $this->paymentLock->message($lock));
            }

            $items = $this->cart->items();

            if ($items->isEmpty()) {
                return redirect()
                    ->route('cart.index', ['locale' => $locale])
                    ->with('error', __('cart.empty_checkout_redirect'));
            }

            $validated = $request->validated();

            // Modo de pago: el checkout nuevo manda payment_mode (full|deposit|
            // later); el formulario viejo manda payment_timing (now|later).
            // Esta ruta SOLO reserva sin cobrar ("later"): cualquier modo que
            // cobre dinero (full/deposit) va por Culqi o PayPal.
            $payingNow = ($request->paymentMode() !== PaymentPlan::LATER);

            if ($payingNow) {
                return redirect()
                    ->back()
                    ->withInput()
                    ->with('error', __('checkout_payment.pay_now_via_gateway'));
            }

            // Web solo 100 %: "reservar y pagar después" ya no se ofrece ni se acepta.
            if (PaymentPlan::onlyFull()) {
                return redirect()
                    ->back()
                    ->withInput()
                    ->with('error', __('checkout_ui.cf_later_unavailable'));
            }

            // Salida en menos de 48 h: no se reserva sin pagar (solo pago 100% ahora).
            if (PaymentPlan::mustPayInFull($items)) {
                return redirect()
                    ->back()
                    ->withInput()
                    ->with('error', __('checkout_payment.full_only_required'));
            }

            $customer = [
                'customer_name' => $validated['customer_name'],
                'customer_email' => $validated['customer_email'],
                'customer_phone' => $validated['customer_phone'],
                'travel_date' => $validated['travel_date'],
                'pickup_point' => $request->input('pickup_point'),
                'pickup_detail' => $request->input('pickup_detail'),
                // B3: 'notes' viaja y se persiste igual que pickup_point/
                // pickup_detail — 'bookings.notes' existe desde la migración
                // original.
                'notes' => $validated['notes'] ?? null,
                // Código es|en|pt (ya normalizado en ProcessPaymentRequest);
                // sin dato = idioma del sitio.
                'tour_language' => TourLanguage::resolve($validated['tour_language'] ?? null, $locale),
            ];

            // Defense-in-depth: re-verify blocked dates for every cart item
            foreach ($items as $item) {
                // Cada tour va con SU fecha desde que se pueden editar por
                // separado en el carrito: comprobar solo la del formulario
                // dejaba pasar un tour cuya propia fecha sí está bloqueada.
                $travelDate = $item['travel_date'] ?? $validated['travel_date'];

                if (BlockedDate::isBlocked($travelDate, $item['tour_id'] ?? null)) {
                    Log::info('checkout.process_payment: blocked date rejected', [
                        'travel_date' => $travelDate,
                        'tour_id' => $item['tour_id'] ?? null,
                    ]);

                    return redirect()
                        ->route('cart.index', ['locale' => $locale])
                        ->with('error', __('booking.date_blocked'));
                }
            }

            // Modo later: sin cobro. El pedido queda pending/pending con el
            // total completo como saldo (payment_plan = later).
            $plan = PaymentPlan::split($this->cart->total(), PaymentPlan::LATER);

            $bookings = $this->finalizeBookings($items, $customer, 'pay_later', null, false, plan: $plan);

            $request->session()->put('last_payment', $this->lastPayment('later', $plan, null));
            $request->session()->put('last_bookings', $bookings->toArray());
            // Consumed once by thanks() via session()->pull(): a refresh of
            // /checkout/gracias must not re-fire the conversion event.
            $request->session()->put('conversion_pending', true);

            return redirect()->route('checkout.thanks', ['locale' => $locale]);

        } catch (UnbookableDateException $e) {
            // finalizeBookings() revalida la fecha de CADA ítem contra
            // BookingCalendar antes de grabar nada: ProcessPaymentRequest
            // solo valida el campo `travel_date` del formulario, nunca la
            // fecha guardada en el ítem. Un carrito abierto en una pestaña
            // días atrás llega aquí con una fecha ya pasada.
            Log::info('checkout.process_payment: item date no longer bookable', [
                'travel_date' => $e->travelDate,
                'tour_id' => $e->tourId,
            ]);

            return redirect()
                ->route('cart.index', ['locale' => $locale])
                ->with('error', $e->userMessage ?? __('booking.date_outdated'));

        } catch (\Throwable $e) {
            Log::error('checkout.process_payment.error', [
                'message' => $e->getMessage(),
                'email' => $request->input('customer_email'),
            ]);

            return redirect()
                ->back()
                ->withInput()
                ->with('error', 'No pudimos procesar la reserva. Por favor inténtalo de nuevo o contáctanos.');
        }
    }

    /**
     * Creates a PayPal order for the current cart total.
     * Returns JSON with the PayPal order ID for the JS SDK.
     */
    public function paypalCreateOrder(Request $request, string $locale): JsonResponse
    {
        // PayPal oculto por el admin (Ajustes -> "Mostrar PayPal en el checkout"):
        // no basta con esconder el botón, el servidor también rechaza la orden.
        // Capturas y webhooks de órdenes ya existentes NO pasan por aquí.
        if (! PayPalService::availableForCustomers()) {
            Log::info('checkout.paypal_create_order: rejected, PayPal hidden for customers');

            return response()->json(['code' => 'paypal_disabled', 'error' => __('checkout_payment.paypal_disabled')], 403);
        }

        try {
            // Bloqueo en servidor: si YA hay un cobro capturado en esta
            // sesión cuya reserva no se pudo crear (ver el catch de
            // paypalCaptureOrder), no se crea una orden nueva aunque el
            // cliente refresque, vuelva atrás o pulse el botón de PayPal otra
            // vez. Deshabilitar el botón en el frontend es UX y un refresco
            // lo salta; esto no. El marcador vive en sesión y caduca solo
            // (ver PaymentLockService).
            //
            // Este guard va ANTES de validar el body a propósito: si hay un
            // bloqueo activo, la respuesta tiene que seguir siendo 409 con el
            // aviso persistente que el frontend sabe interpretar
            // (showPaymentReviewPanel), nunca un 422 de validación que lo
            // taparía.
            if ($lock = $this->paymentLock->current()) {
                Log::warning('checkout.paypal_create_order: blocked, pending manual review lock', [
                    'order_id' => $lock['order_id'],
                    'capture_id' => $lock['capture_id'],
                ]);

                return response()->json($this->paymentLock->blockedResponsePayload($lock), 409);
            }

            // Contrato del checkout final (nombre y apellido, recojo o "aún no tengo"): antes de crear la orden.
            $this->applyCheckoutContract($request, $locale, true);

            // B4: aceptar términos es obligatorio para crear una orden nueva.
            // No se repite en paypalCaptureOrder(): exigirlo ahí dejaría
            // "cobrado sin reserva" si alguien manipula el payload de
            // capture DESPUÉS de haber aceptado los términos al crear la
            // orden (el dinero ya se movió en PayPal para ese momento).
            //
            // B1: customer_phone solo se valida como string acotado aquí: el
            // formato lo decide buildPayer() (lo omite del payer si no sirve).
            // Un regex estricto bloqueaba el pago por un dato de cortesía.
            // La validación de formato real vive donde el teléfono SE GUARDA
            // (ProcessPaymentRequest y paypalCaptureOrder).
            //
            // customer_name/email/phone son 'nullable' aquí (B2): si faltan
            // o no parsean, buildPayer() simplemente los omite del payer que
            // se manda a PayPal — es un enriquecimiento de UX, nunca un
            // motivo para no poder pagar.
            $validated = $request->validate([
                'customer_name' => ['nullable', 'string', 'max:255'],
                'customer_email' => ['nullable', 'email', 'max:255'],
                'customer_phone' => ['nullable', 'string', 'max:50'],
                'accept_terms' => ['required', 'accepted'],
                // Modo de cobro ahora: full (100%) o deposit (50%). 'later' no
                // cobra y no pasa por PayPal. Ausente = full (front anterior).
                'payment_mode' => ['nullable', 'string', Rule::in(PaymentPlan::PAYING_MODES)],
            ], [
                'accept_terms.required' => __('checkout_paypal.accept_terms_required'),
                'accept_terms.accepted' => __('checkout_paypal.accept_terms_required'),
                'payment_mode.in' => __('checkout_payment.mode_invalid'),
            ]);

            $items = $this->cart->items();

            if ($items->isEmpty()) {
                return response()->json(['error' => 'El carrito está vacío.'], 422);
            }

            // Salida en menos de 48 h: solo pago 100% ahora (también en el servidor,
            // no solo oculto en el front).
            $validated['payment_mode'] = PaymentPlan::webMode($validated['payment_mode'] ?? null);
            if ($validated['payment_mode'] !== PaymentPlan::FULL && PaymentPlan::mustPayInFull($items)) {
                return response()->json(['code' => 'full_payment_required', 'error' => __('checkout_payment.full_only_required')], 422);
            }

            // Reject a stale date BEFORE the buyer approves anything in the
            // PayPal popup, so they hear about it now and not after paying.
            // Each item is checked against its own tour's departure time.
            $badItems = BookingCalendar::unbookableItems($items);

            if ($badItems !== []) {
                Log::info('checkout.paypal_create_order: item date no longer bookable', [
                    'items' => array_map(fn (array $b) => ['tour_id' => $b['tour_id'], 'date' => $b['date']], $badItems),
                ]);

                return response()->json([
                    'code' => 'date_unavailable',
                    'error' => implode(' ', array_column($badItems, 'message')),
                    'items' => array_map(fn (array $b) => [
                        'row_id' => $b['row_id'],
                        'tour_id' => $b['tour_id'],
                        'first_date' => $b['first_date'],
                        'message' => $b['message'],
                    ], $badItems),
                ], 422);
            }

            // Amount always calculated server-side — never trust the client.
            // El cliente solo elige el MODO; lo que se cobra ahora (due) sale
            // del total del carrito: 100% (full) o la mitad (deposit).
            $total = $this->cart->total();
            $plan = PaymentPlan::split($total, $validated['payment_mode'] ?? PaymentPlan::FULL);

            if ($plan['due_cents'] <= 0) {
                return response()->json(['error' => __('checkout_payment.nothing_to_charge')], 422);
            }

            // B2: enriquece el formulario de invitado de PayPal con lo que
            // el cliente ya escribió (nombre, correo, teléfono) y marca la
            // orden como "sin envío, pagar ahora" — ver PayPalService::
            // createOrder() y buildPayer() más abajo. El monto y la moneda
            // siguen saliendo SIEMPRE de $total (carrito en servidor), igual
            // que antes de este cambio.
            $order = $this->paypal->createOrder($plan['due'], 'USD', [
                'locale' => $locale,
            ], $this->buildPayer($validated));

            // Snapshot de lo que había en el carrito EN ESTE MOMENTO: es lo
            // único que ata el orderID de PayPal a un importe y a unos ítems
            // concretos. Sin esto, nada impedía que entre "crear" y "capturar"
            // el cliente engordara el carrito desde otra pestaña: se cobraba
            // el importe viejo (aprobado) y se reservaba el carrito vivo (más
            // caro). Ver paypalCaptureOrder(), que es la única fuente de
            // verdad para lo que se cobra y lo que se reserva.
            // `due` es lo que PayPal cobra (y lo que paypalCaptureOrder compara);
            // `total`/`balance`/`mode` dejan constancia de qué se pagó y qué falta.
            $this->storePaypalSnapshot($order['id'], [
                'total' => $plan['total'],
                'due' => $plan['due'],
                'balance' => $plan['balance'],
                'mode' => $plan['mode'],
                'currency' => 'USD',
                'items' => $items->values()->all(),
            ]);

            return response()->json(['id' => $order['id']]);

        } catch (ValidationException $e) {
            // Deja que Laravel devuelva su 422 estándar (mismo formato que
            // cualquier FormRequest: {message, errors}) en vez de caer en el
            // catch genérico de abajo, que respondería 500 y ocultaría cuál
            // campo falló (B4: el test que postea sin accept_terms espera
            // exactamente este 422).
            throw $e;
        } catch (\Throwable $e) {
            Log::error('checkout.paypal_create_order.error', ['message' => $e->getMessage()]);

            return response()->json(['error' => 'No se pudo iniciar el pago. Inténtalo de nuevo.'], 500);
        }
    }

    /**
     * Contrato del checkout final (25-nov-2026), solo cuando el formulario manda
     * `pickup_pending` (el checkout viejo, los links de pago y los tests no lo
     * mandan, así que nada cambia para ellos):
     *
     *  - "Aún no tengo hotel ni punto de recojo" marcada: pickup_point queda con
     *    el texto "Recojo pendiente de coordinar" (en el idioma del cliente) para
     *    que la reserva, el admin y los correos lo muestren tal cual. Sin migración.
     *  - Con $enforce (antes de cobrar): nombre y apellido, y recojo obligatorio
     *    (hotel/dirección o la casilla) si algún tour del carrito ofrece recojo.
     *    En captura de PayPal NO se exige (el dinero ya se movió).
     *
     * Los errores salen como 422 por campo, el mismo formato que el resto del cobro.
     */
    private function applyCheckoutContract(Request $request, string $locale, bool $enforce): void
    {
        if (! $request->has('pickup_pending')) {
            return;
        }

        $pending = filter_var($request->input('pickup_pending'), FILTER_VALIDATE_BOOLEAN);
        $errors = [];

        if ($pending) {
            $request->merge([
                'pickup_point' => __('checkout_ui.cf_pickup_pending', [], $locale),
                'pickup_detail' => null,
            ]);
        } elseif ($enforce && trim((string) $request->input('pickup_point')) === ''
            && \App\Support\CartPageData::cartHasPickup($this->cart->items())) {
            $errors['pickup_point'] = [__('checkout_ui.cf_pickup_invalid', [], $locale)];
        }

        if ($enforce) {
            $name = trim((string) $request->input('customer_name'));
            if ($name !== '' && count(preg_split('/\s+/u', $name) ?: []) < 2) {
                $errors['customer_name'] = [__('checkout_ui.cf_name_invalid', [], $locale)];
            }
        }

        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    /**
     * B2: arma el objeto `payer` de la Orders v2 API a partir de lo que el
     * cliente ya escribió en el checkout, para que el formulario de invitado
     * de PayPal llegue prellenado (menos campos que volver a teclear). Cada
     * pieza que falta o no parsea se omite en silencio — nunca es motivo
     * para rechazar la creación de la orden.
     *
     * @param  array{customer_name?: ?string, customer_email?: ?string, customer_phone?: ?string}  $validated
     * @return array Payload `payer` listo para PayPalService::createOrder(), o [] si no hay nada que mandar.
     */
    private function buildPayer(array $validated): array
    {
        $payer = [];

        // Límites de Orders v2: given_name y surname 1-140, email 3-254 con
        // patrón ASCII, national_number 1-14 dígitos. Cada subcampo que no
        // cabe se trunca (nombre) u omite (correo/teléfono): el payer es solo
        // comodidad y nunca debe hacer fallar la creación de la orden.
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($validated['customer_name'] ?? '')));
        if ($name !== '') {
            // given_name = primera palabra, surname = el resto. Un nombre de
            // una sola palabra manda la MISMA palabra en ambos: PayPal exige
            // los dos subcampos no vacíos si se manda `name`.
            $parts = preg_split('/\s+/u', $name, 2) ?: [$name];
            $given = mb_substr($parts[0], 0, 140);
            $surname = mb_substr($parts[1] ?? $parts[0], 0, 140);
            if ($given !== '' && $surname !== '') {
                $payer['name'] = ['given_name' => $given, 'surname' => $surname];
            }
        }

        // FILTER_VALIDATE_EMAIL (sin flag unicode) es más estricto que la
        // regla `email` de Laravel: exige dominio con punto (rechaza `a@b`)
        // y solo ASCII, que es lo que el patrón de PayPal acepta.
        $email = trim((string) ($validated['customer_email'] ?? ''));
        if ($email !== '' && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $payer['email_address'] = $email;
        }

        // La Orders v2 API no tiene un campo separado para el código de país
        // en `payer.phone`: se manda todo el E.164 sin el '+' en
        // `national_number`. Se omite el teléfono completo si no quedan
        // puros dígitos en rango 8 a 14 (el tope de PayPal para
        // national_number es 14; customer_phone admite hasta 15).
        $phoneDigits = preg_replace('/\D/', '', (string) ($validated['customer_phone'] ?? ''));
        if ($phoneDigits !== '' && preg_match('/^\d{8,14}$/', $phoneDigits) === 1) {
            $payer['phone'] = [
                'phone_type' => 'MOBILE',
                'phone_number' => ['national_number' => $phoneDigits],
            ];
        }

        return $payer;
    }

    /**
     * Captures a PayPal order approved by the buyer.
     * On success, finalizes the bookings and returns a redirect URL.
     *
     * Todo lo que se cobra y lo que se reserva sale del SNAPSHOT guardado en
     * paypalCreateOrder() — nunca del carrito vivo en sesión, que pudo
     * cambiar entre que el cliente aprobó el pago en el popup de PayPal y
     * que este endpoint corre.
     */
    public function paypalCaptureOrder(Request $request, string $locale): JsonResponse
    {
        // Same contract as ProcessPaymentRequest: code es|en|pt; labels from old
        // cards are normalised, unknown text falls back to the site language.
        if ($request->has('tour_language')) {
            $request->merge(['tour_language' => is_string($request->input('tour_language')) ? TourLanguage::normalize($request->input('tour_language')) : $request->input('tour_language')]);
        }

        $this->applyCheckoutContract($request, $locale, false);
        $this->fillTravelDateFromCart($request);

        $validated = $request->validate([
            'orderID' => ['required', 'string', 'max:100'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_phone' => ['required', 'string', 'regex:/^\+?\d{7,15}$/'],
            // Format and horizon only; lead time is checked per item (assertBookableDates).
            'travel_date' => array_merge(['required'], BookingCalendar::formDateRules()),
            'pickup_point' => ['nullable', 'string', 'max:100'],
            'pickup_detail' => ['nullable', 'string', 'max:255'],
            // B3: 'notes' se persiste (ver $customer más abajo).
            'notes' => ['nullable', 'string', 'max:1000'],
            'tour_language' => ['nullable', 'string', Rule::in(TourLanguage::CODES)],
        ], array_merge(BookingCalendar::dateMessages(), [
            'customer_phone.regex' => __('checkout_paypal.phone_invalid'),
            'customer_phone.required' => __('checkout_paypal.phone_invalid'),
        ]));

        $orderId = $validated['orderID'];
        $captureId = null;

        try {
            // Puerta 2 del mismo bloqueo que paypalCreateOrder(): dos
            // pestañas pueden tener CADA UNA su propio snapshot vivo
            // (PAYPAL_SNAPSHOT_LIMIT = 10). Si la pestaña 1 ya capturó su
            // orden y falló al reservar (marcador puesto, ver el catch más
            // abajo), la pestaña 2 NO debe poder capturar su propia orden —
            // distinta, con snapshot válido — porque sería un cobro real y
            // doble. Esto es DIFERENTE del replay de la MISMA orden, que ya
            // cubre paypalSnapshot()/forgetPaypalSnapshot() más abajo. Se
            // corta ANTES de tocar PayPal (ni getOrder ni captureOrder).
            if ($lock = $this->paymentLock->current()) {
                Log::warning('checkout.paypal_capture: blocked, pending manual review lock', [
                    'order_id' => $orderId,
                    'blocking_capture_id' => $lock['capture_id'],
                ]);

                return response()->json($this->paymentLock->blockedResponsePayload($lock), 409);
            }

            // Si el orderID no tiene snapshot (nunca se creó desde acá, ya se
            // capturó antes, o expiró de la sesión) se rechaza SIN llamar a
            // PayPal. Esto también resuelve la idempotencia: tras capturar se
            // borra el snapshot (más abajo), así que un replay del mismo
            // orderID siempre cae aquí y nunca crea un segundo juego de
            // reservas.
            $snapshot = $this->paypalSnapshot($orderId);

            if (! $snapshot) {
                Log::warning('checkout.paypal_capture: unknown or already-used order snapshot', [
                    'order_id' => $orderId,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => __('booking.payment_failed'),
                ], 422);
            }

            $snapshotItems = collect($snapshot['items']);

            if ($snapshotItems->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'El carrito está vacío.'], 422);
            }

            $customer = [
                'customer_name' => $validated['customer_name'],
                'customer_email' => $validated['customer_email'],
                'customer_phone' => $validated['customer_phone'],
                'travel_date' => $validated['travel_date'],
                'pickup_point' => $validated['pickup_point'] ?? null,
                'pickup_detail' => $validated['pickup_detail'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'tour_language' => TourLanguage::resolve($validated['tour_language'] ?? null, $locale),
            ];

            // Defense-in-depth: re-verify blocked dates against the SNAPSHOT
            // (lo que de verdad se va a reservar y cobrar), no contra el
            // carrito vivo.
            foreach ($snapshotItems as $item) {
                $travelDate = $item['travel_date'] ?? $customer['travel_date'];

                if (BlockedDate::isBlocked($travelDate, $item['tour_id'] ?? null)) {
                    Log::info('checkout.paypal_capture: blocked date rejected', [
                        'travel_date' => $travelDate,
                        'tour_id' => $item['tour_id'] ?? null,
                        'order_id' => $orderId,
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => __('booking.date_blocked'),
                    ], 422);
                }
            }

            // Revalidar ANTES de capturar: acá ya se mueve dinero real, así
            // que rechazar la fecha DESPUÉS de cobrar no sirve de nada. Esta
            // comprobación NO se repite después de capturar (ver el
            // $datesAlreadyChecked=true más abajo): la llamada a PayPal (get
            // order + capture) puede tardar lo suficiente para cruzar la
            // medianoche de Lima y convertir un carrito válido en inválido a
            // mitad del proceso — repetir el chequeo ahí solo lograba cobrar
            // y NO reservar (hallazgo de seguridad, 2026-08-27).
            $this->assertBookableDates($snapshotItems, $customer);

            // GET del pedido en PayPal y comparación del importe contra el
            // snapshot ANTES de capturar. Los importes se comparan como texto
            // normalizado a 2 decimales, nunca con `==` sobre floats.
            $remoteOrder = $this->paypal->getOrder($orderId);
            $remoteAmount = $remoteOrder['purchase_units'][0]['amount']['value'] ?? null;
            $remoteCurrency = $remoteOrder['purchase_units'][0]['amount']['currency_code'] ?? null;

            // Se compara contra lo que se DEBE cobrar ahora (`due`: 100% o 50%).
            // Snapshots anteriores a los modos de pago solo traen `total`.
            $expectedAmount = $snapshot['due'] ?? $snapshot['total'];

            $amountMatches = $remoteAmount !== null
                && $this->normalizedAmount($remoteAmount) === $this->normalizedAmount($expectedAmount);
            $currencyMatches = $remoteCurrency !== null
                && strtoupper($remoteCurrency) === strtoupper($snapshot['currency']);

            if (! $amountMatches || ! $currencyMatches) {
                // Este es el ataque que motivó todo el snapshot: aprobar un
                // pedido barato, engordar el carrito, y disparar la captura
                // esperando que se cobre lo viejo y se reserve lo nuevo. Si
                // el importe en PayPal no coincide con lo que calculamos al
                // crear la orden, no se captura nada.
                Log::error('checkout.paypal_capture: amount mismatch, capture aborted', [
                    'order_id' => $orderId,
                    'expected_amount' => $expectedAmount,
                    'expected_currency' => $snapshot['currency'],
                    'received_amount' => $remoteAmount,
                    'received_currency' => $remoteCurrency,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => __('booking.payment_failed'),
                ], 422);
            }

            $captureResponse = $this->paypal->captureOrder($orderId);
            $captureId = $this->paypal->captureId($captureResponse);

            // Se borra apenas se captura el dinero, no después de crear las
            // reservas: un replay de la captura (doble clic, reintento del
            // JS) con el mismo orderID nunca vuelve a encontrar snapshot y se
            // rechaza arriba, sin cobrar ni reservar dos veces.
            $this->forgetPaypalSnapshot($orderId);

            // Las reservas se construyen desde el SNAPSHOT, no del carrito
            // vivo: es lo único que ata lo cobrado a lo reservado.
            // $datesAlreadyChecked=true: ya se verificó arriba, contra estos
            // mismos ítems — repetirlo en finalizeBookings() es el chequeo
            // que, tras capturar, podía fallar por el cruce de medianoche y
            // dejar el dinero cobrado sin reserva.
            $plan = PaymentPlan::split($snapshot['total'], $snapshot['mode'] ?? PaymentPlan::FULL);

            $bookings = $this->finalizeBookings($snapshotItems, $customer, 'paypal', $captureId, true, datesAlreadyChecked: true, plan: $plan);

            $request->session()->put('last_payment', $this->lastPayment('paypal', $plan, $captureId));
            $request->session()->put('last_bookings', $bookings->toArray());
            // Consumed once by thanks() via session()->pull(): a refresh of
            // /checkout/gracias must not re-fire the conversion event.
            $request->session()->put('conversion_pending', true);

            return response()->json([
                'success' => true,
                'redirect' => route('checkout.thanks', ['locale' => $locale]),
            ]);

        } catch (UnbookableDateException $e) {
            Log::info('checkout.paypal_capture: item date no longer bookable', [
                'travel_date' => $e->travelDate,
                'tour_id' => $e->tourId,
                'order_id' => $orderId,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->userMessage ?? __('booking.date_outdated'),
            ], 422);

        } catch (PayPalCardDeclinedException $e) {
            // El banco/emisor rechazó la tarjeta al capturar: no se movió
            // dinero (el 422 de PayPal llega ANTES de que exista capture_id)
            // y no es una falla nuestra, así que no comparte código, mensaje
            // ni status con el catch genérico de abajo. 402 Payment Required
            // es el status que mejor describe "tu instrumento de pago fue
            // rechazado" — distinto del 500 genérico (fallo de servidor) y
            // del 422 que ya usan más arriba fecha bloqueada/importe no
            // coincide (esos son rechazos de la solicitud, no del banco).
            Log::info('checkout.paypal_capture: card declined by issuer', [
                'order_id' => $orderId,
                'issue' => $e->issue,
            ]);

            return response()->json([
                'success' => false,
                'code' => 'card_declined',
                'message' => __('booking.card_declined'),
            ], 402);

        } catch (\Throwable $e) {
            // Si esto revienta DESPUÉS de capturar (captureOrder ya tuvo
            // éxito, pero p.ej. finalizeBookings falla por un error de BD),
            // el dinero quedó cobrado sin una reserva que lo respalde y sin
            // compensación automática (no hay refund acá). Por eso este log
            // SIEMPRE lleva order_id, capture_id, importe, moneda y el
            // snapshot completo: es el único rastro para que un humano lo
            // revise y decida reembolsar o crear la reserva a mano.
            Log::error('checkout.paypal_capture_order.error', [
                'message' => $e->getMessage(),
                'order_id' => $orderId,
                'capture_id' => $captureId,
                'amount' => $snapshot['due'] ?? ($snapshot['total'] ?? null),
                'payment_mode' => $snapshot['mode'] ?? null,
                'currency' => $snapshot['currency'] ?? null,
                'email' => $validated['customer_email'] ?? null,
                'snapshot' => $snapshot ?? null,
            ]);

            // $captureId solo se llena DESPUÉS de que PayPal confirmó el
            // cobro (línea 323-324 arriba): si está presente, el dinero SÍ se
            // movió y lo que falló fue crear la reserva. Son situaciones
            // opuestas y no pueden compartir mensaje ni invitar a reintentar:
            // reintentar acá cobraría una SEGUNDA vez por la misma reserva.
            if ($captureId !== null) {
                // Deja el marcador de bloqueo: mientras exista, las otras
                // dos puertas (paypalCreateOrder, paypalCaptureOrder para
                // OTRA orden, y processPayment/pay_later) se niegan a seguir
                // adelante en esta sesión (ver PaymentLockService).
                $this->paymentLock->store($orderId, $captureId, $snapshot ?? [], $validated);

                // Contrato JSON para el frontend (maquetador-frontend pinta
                // sobre esto):
                //   HTTP 200
                //   {
                //     "success": false,
                //     "code": "payment_captured_booking_pending",
                //     "message": "<texto para mostrar tal cual>",
                //     "reference": "<capture_id de PayPal>"
                //   }
                // El frontend NO debe reintentar el pago ni reactivar el
                // botón de PayPal ante este código: debe mostrar el mensaje,
                // la referencia, y retirar el flujo de pago de la pantalla.
                return response()->json([
                    'success' => false,
                    'code' => 'payment_captured_booking_pending',
                    'message' => 'Tu pago se procesó correctamente, pero tuvimos un problema al '
                        .'confirmar tu reserva. Nuestro equipo ya fue notificado y la completará '
                        .'de forma manual; te contactaremos en breve. Por favor NO vuelvas a '
                        .'intentar el pago. Guarda esta referencia para cualquier consulta: '
                        .$captureId,
                    'reference' => $captureId,
                ], 200);
            }

            return response()->json([
                'success' => false,
                'message' => __('booking.payment_failed'),
            ], 500);
        }
    }

    /**
     * Cobro con tarjeta vía Culqi Checkout v4 (token -> cargo -> reservas).
     *
     * El front solo manda el token de un solo uso que generó Culqi.js y los
     * datos del cliente; el MONTO sale SIEMPRE del carrito en servidor
     * (CartService::total()), nunca del request. Mismo orden de puertas que
     * paypalCaptureOrder(): bloqueo de revisión manual, carrito vacío, fechas
     * reservables/bloqueadas ANTES de cobrar; y si el cargo se hizo pero la
     * reserva falla, se deja el PaymentLock y no se invita a reintentar.
     */
    public function culqiCharge(Request $request, string $locale): JsonResponse
    {
        if (! config('services.culqi.enabled') || ! config('services.culqi.public_key') || ! config('services.culqi.secret_key')) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.unavailable')], 503);
        }

        if ($request->has('customer_phone') && is_string($request->input('customer_phone'))) {
            $request->merge(['customer_phone' => preg_replace('/\s+/', '', $request->input('customer_phone'))]);
        }
        if ($request->has('tour_language')) {
            $request->merge(['tour_language' => is_string($request->input('tour_language')) ? TourLanguage::normalize($request->input('tour_language')) : $request->input('tour_language')]);
        }

        $this->applyCheckoutContract($request, $locale, true);
        $this->fillTravelDateFromCart($request);

        $validated = $request->validate([
            'payment_mode' => ['nullable', 'string', Rule::in(PaymentPlan::PAYING_MODES)],
            'culqi_token' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_]+$/'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['required', 'email', 'max:255'],
            'customer_phone' => ['required', 'string', 'regex:/^\+?\d{7,15}$/'],
            'travel_date' => array_merge(['required'], BookingCalendar::formDateRules()),
            'pickup_point' => ['nullable', 'string', 'max:100'],
            'pickup_detail' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'tour_language' => ['nullable', 'string', Rule::in(TourLanguage::CODES)],
            'accept_terms' => ['required', 'accepted'],
            'device_id' => CulqiThreeDS::deviceRule(),
        ], array_merge(BookingCalendar::dateMessages(), [
            'customer_phone.regex' => __('checkout_paypal.phone_invalid'),
            'customer_phone.required' => __('checkout_paypal.phone_invalid'),
            'accept_terms.required' => __('checkout_paypal.accept_terms_required'),
            'accept_terms.accepted' => __('checkout_paypal.accept_terms_required'),
            'culqi_token.required' => __('checkout_culqi.token_missing'),
            'culqi_token.regex' => __('checkout_culqi.token_missing'),
            'payment_mode.in' => __('checkout_payment.mode_invalid'),
        ]));

        // Anti doble cobro por doble clic / dos pestañas de la misma sesión:
        // un solo cargo en vuelo por sesión (el token de Culqi además es de
        // un solo uso, pero esto evita dos tokens distintos sobre un carrito).
        $mutex = Cache::lock('culqi-charge:'.$request->session()->getId(), 90);
        if (! $mutex->get()) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.in_progress')], 409);
        }

        $attemptId = PaymentAttempt::newId();
        $submitted = false;

        try {
            if ($lock = $this->paymentLock->current()) {
                Log::warning('checkout.culqi_charge: blocked, pending manual review lock', [
                    'capture_id' => $lock['capture_id'],
                ]);

                return response()->json($this->paymentLock->blockedResponsePayload($lock), 409);
            }

            $items = $this->cart->items();

            if ($items->isEmpty()) {
                return response()->json(['success' => false, 'message' => __('cart.empty_checkout_redirect')], 422);
            }

            // Salida en menos de 48 h: solo pago 100% ahora.
            $validated['payment_mode'] = PaymentPlan::webMode($validated['payment_mode'] ?? null);
            if ($validated['payment_mode'] !== PaymentPlan::FULL && PaymentPlan::mustPayInFull($items)) {
                return response()->json(['success' => false, 'code' => 'full_payment_required', 'message' => __('checkout_payment.full_only_required')], 422);
            }

            $customer = [
                'customer_name' => $validated['customer_name'],
                'customer_email' => $validated['customer_email'],
                'customer_phone' => $validated['customer_phone'],
                'travel_date' => $validated['travel_date'],
                'pickup_point' => $validated['pickup_point'] ?? null,
                'pickup_detail' => $validated['pickup_detail'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'tour_language' => TourLanguage::resolve($validated['tour_language'] ?? null, $locale),
            ];

            foreach ($items as $item) {
                $travelDate = $item['travel_date'] ?? $customer['travel_date'];

                if (BlockedDate::isBlocked($travelDate, $item['tour_id'] ?? null)) {
                    return response()->json(['success' => false, 'message' => __('booking.date_blocked')], 422);
                }
            }

            // Antes de cobrar: rechaza fechas vencidas con el mismo contrato
            // que paypalCreateOrder (code=date_unavailable + items).
            $badItems = BookingCalendar::unbookableItems($items, $customer['travel_date']);

            if ($badItems !== []) {
                return response()->json([
                    'success' => false,
                    'code' => 'date_unavailable',
                    'message' => implode(' ', array_column($badItems, 'message')),
                    'items' => array_map(fn (array $b) => [
                        'row_id' => $b['row_id'],
                        'tour_id' => $b['tour_id'],
                        'first_date' => $b['first_date'],
                        'message' => $b['message'],
                    ], $badItems),
                ], 422);
            }

            // Monto y moneda: SIEMPRE del servidor. Se cobra `due`: el total
            // (full) o su mitad (deposit); el cliente solo elige el modo.
            $total = $this->cart->total();
            $plan = PaymentPlan::split($total, $validated['payment_mode'] ?? PaymentPlan::FULL);
            $amountCents = $plan['due_cents'];

            if ($amountCents <= 0) {
                return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 422);
            }

            // Constancia ANTES de cobrar, en BD y en la sesión (guardada ya mismo): si el proceso muere
            // o la respuesta se pierde, este mismo comprador no puede volver a cobrarse a ciegas.
            $purchase = [
                'items' => $items->values()->all(),
                'customer' => $customer,
                'mode' => $plan['mode'],
                'total' => $plan['total'],
                'balance' => $plan['balance'],
                'locale' => $locale,
                'cart_signature' => self::cartSignature($items),
            ];
            // Un intento anterior de esta sesión que quedó esperando 3DS ya no se puede reanudar.
            if ($previous = $request->session()->pull(CulqiThreeDS::SESSION_KEY)) {
                PaymentAttempt::abandonAwaiting((string) $previous, 'reemplazado por un intento nuevo');
            }
            PaymentAttempt::open($attemptId, [
                'kind' => 'checkout',
                'amount_cents' => $amountCents,
                'currency' => 'USD',
                'buyer_name' => $customer['customer_name'],
                'buyer_email' => $customer['customer_email'],
                'buyer_phone' => $customer['customer_phone'],
                'payload' => $purchase,
            ]);
            $this->paymentLock->storeUncertain($attemptId, $plan, $customer);
            $request->session()->save();

            $submitted = true;

            return $this->submitCulqiCharge($request, $locale, $attemptId, [
                'items' => $items,
                'customer' => $customer,
                'plan' => $plan,
                'purchase' => $purchase,
                'token' => $validated['culqi_token'],
                'device_id' => $validated['device_id'] ?? null,
                'auth' => null,
            ]);

        } catch (\Throwable $e) {
            Log::error('checkout.culqi_charge.error', ['message' => CulqiThreeDS::scrub($e->getMessage(), 300), 'attempt_id' => $attemptId]);
            // Ya se mandó a Culqi: pudo cobrarse. No se libera nada ni se invita a reintentar; el cron lo concilia.
            if ($submitted) {
                return response()->json([
                    'success' => false, 'code' => 'payment_verifying', 'reference' => $attemptId,
                    'message' => __('checkout_culqi.verifying', ['reference' => $attemptId]),
                ], 202);
            }

            $this->closeRejectedAttempt($attemptId);

            return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 500);

        } finally {
            $mutex->release();
        }
    }

    /**
     * Segundo envío del cobro con tarjeta, tras la autenticación 3DS. Solo reanuda un intento que
     * quedó "esperando 3DS": el importe, el comprador y lo comprado salen del intento guardado (no del
     * request), y el token, el dispositivo y la sesión deben ser los del primer envío.
     */
    public function culqiChargeThreeDs(Request $request, string $locale): JsonResponse
    {
        if (! config('services.culqi.enabled') || ! config('services.culqi.public_key') || ! config('services.culqi.secret_key')) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.unavailable')], 503);
        }

        $validated = $request->validate(array_merge(CulqiThreeDS::rules(), [
            'culqi_token' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_]+$/'],
        ]), [
            'culqi_token.required' => __('checkout_culqi.token_missing'),
            'culqi_token.regex' => __('checkout_culqi.token_missing'),
        ]);

        $mutex = Cache::lock('culqi-charge:'.$request->session()->getId(), 90);
        if (! $mutex->get()) {
            return response()->json(['success' => false, 'message' => __('checkout_culqi.in_progress')], 409);
        }

        $attemptId = $validated['attempt_id'];
        $resumed = false;
        $submitted = false;

        try {
            if ($lock = $this->paymentLock->current()) {
                return response()->json($this->paymentLock->blockedResponsePayload($lock), 409);
            }

            $attempt = PaymentAttempt::findByAttemptId($attemptId);
            $meta = is_array($attempt?->payload['threeds'] ?? null) ? $attempt->payload['threeds'] : [];

            $fresh = ! empty($meta['requested_at']) && Carbon::parse($meta['requested_at'])->gt(now()->subMinutes(CulqiThreeDS::TTL_MINUTES));
            $owner = $attempt && $attempt->kind === 'checkout'
                && hash_equals((string) ($meta['session_hash'] ?? ''), CulqiThreeDS::hash($request->session()->getId()))
                && hash_equals((string) ($meta['token_hash'] ?? ''), CulqiThreeDS::hash($validated['culqi_token']));
            $mine = $owner && $attempt->status === PaymentAttempt::AWAITING_3DS;

            // Reenvío de un 3DS que ya se mandó a cobrar: nunca decir "no se te ha cobrado".
            if ($owner && in_array($attempt->status, [PaymentAttempt::STARTED, PaymentAttempt::UNCERTAIN, PaymentAttempt::CHARGED], true)) {
                return response()->json(['success' => false, 'code' => 'payment_verifying', 'reference' => $attemptId, 'message' => __('checkout_culqi.verifying', ['reference' => $attemptId])], 202);
            }

            if (! $mine || ! $fresh) {
                if ($mine) {
                    PaymentAttempt::abandonAwaiting($attemptId, '3DS vencido');
                }
                Log::error('culqi.3ds_resume_rejected', ['flow' => 'checkout', 'attempt_id' => $attemptId, 'status' => $attempt?->status, 'expired' => $mine && ! $fresh]);

                return response()->json(['success' => false, 'code' => '3ds_invalid', 'message' => __('checkout_culqi.three_ds_expired')], 409);
            }

            $purchase = (array) $attempt->payload;
            $items = collect((array) ($purchase['items'] ?? []));
            $customer = (array) ($purchase['customer'] ?? []);
            $plan = PaymentPlan::split($purchase['total'] ?? 0, (string) ($purchase['mode'] ?? ''));

            // Mismo importe que se guardó al empezar, y el carrito sigue siendo esta compra.
            $cartNow = $this->cart->items();
            $sameCart = $cartNow->isNotEmpty()
                && ($purchase['cart_signature'] ?? null) === self::cartSignature($cartNow)
                && PaymentPlan::split($this->cart->total(), (string) $purchase['mode'])['due_cents'] === $plan['due_cents'];

            if ($items->isEmpty() || $plan['due_cents'] <= 0 || $plan['due_cents'] !== (int) $attempt->amount_cents || ! $sameCart) {
                PaymentAttempt::abandonAwaiting($attemptId, 'el carrito cambió durante el 3DS');

                return response()->json(['success' => false, 'code' => 'cart_changed', 'message' => __('checkout_culqi.three_ds_cart_changed')], 409);
            }

            // La fecha pudo vencer o bloquearse mientras el cliente se autenticaba.
            $blocked = $items->contains(fn ($i) => BlockedDate::isBlocked($i['travel_date'] ?? $customer['travel_date'], $i['tour_id'] ?? null));
            if ($blocked || BookingCalendar::unbookableItems($items, $customer['travel_date']) !== []) {
                PaymentAttempt::abandonAwaiting($attemptId, 'fecha no disponible tras el 3DS');

                return response()->json(['success' => false, 'code' => 'date_unavailable', 'message' => __('booking.date_blocked')], 422);
            }

            // Una sola reanudación posible (atómico): un reenvío del mismo 3DS no cobra dos veces.
            if (! PaymentAttempt::resumeFromThreeDs($attemptId)) {
                return response()->json(['success' => false, 'message' => __('checkout_culqi.in_progress')], 409);
            }
            $resumed = true;
            $request->session()->forget(CulqiThreeDS::SESSION_KEY);

            $this->paymentLock->storeUncertain($attemptId, $plan, $customer);
            $request->session()->save();

            $submitted = true;

            return $this->submitCulqiCharge($request, $locale, $attemptId, [
                'items' => $items,
                'customer' => $customer,
                'plan' => $plan,
                'purchase' => $purchase,
                'token' => $validated['culqi_token'],
                'device_id' => $meta['device_id'] ?? null,
                'auth' => CulqiThreeDS::authentication($validated),
            ]);

        } catch (\Throwable $e) {
            Log::error('checkout.culqi_charge_3ds.error', ['message' => CulqiThreeDS::scrub($e->getMessage(), 300), 'attempt_id' => $attemptId]);
            // Ya se mandó a Culqi: pudo cobrarse. No se libera nada ni se invita a reintentar; el cron lo concilia.
            if ($submitted) {
                return response()->json([
                    'success' => false, 'code' => 'payment_verifying', 'reference' => $attemptId,
                    'message' => __('checkout_culqi.verifying', ['reference' => $attemptId]),
                ], 202);
            }

            if ($resumed) {
                $this->closeRejectedAttempt($attemptId);
            }

            return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 500);

        } finally {
            $mutex->release();
        }
    }

    /** Huella de lo que hay en el carrito: si cambia entre el primer y el segundo envío, no se cobra. */
    private static function cartSignature(Collection $items): string
    {
        return CulqiThreeDS::hash((string) json_encode($items->map(fn ($i) => [
            $i['tour_id'] ?? null, $i['travel_date'] ?? null, (int) ($i['adults'] ?? 0), (int) ($i['children'] ?? 0), round((float) ($i['subtotal'] ?? 0), 2),
        ])->values()->all()));
    }

    /**
     * Manda el cargo a Culqi (primer envío o segundo, con authentication_3DS) y cierra el intento según
     * lo que responda. Se llama con el mutex de la sesión tomado y el bloqueo "incierto" ya puesto.
     *
     * @param  array{items: Collection, customer: array, plan: array, purchase: array, token: string, device_id: ?string, auth: ?array}  $c
     */
    private function submitCulqiCharge(Request $request, string $locale, string $attemptId, array $c): JsonResponse
    {
        $items = $c['items'];
        $customer = $c['customer'];
        $plan = $c['plan'];
        $purchase = $c['purchase'];
        $amountCents = $plan['due_cents'];
        $chargeId = null;

        try {
            $body = [
                'amount' => $amountCents,
                'currency_code' => 'USD',
                'email' => $customer['customer_email'],
                'source_id' => $c['token'],
                'capture' => true,
                'description' => mb_substr('Lima View Tours - '.$items->count().' tour(s)', 0, 80),
                'metadata' => [
                    'attempt_id' => $attemptId,
                    'locale' => $locale,
                    'travel_date' => (string) $customer['travel_date'],
                    'tour_ids' => mb_substr($items->pluck('tour_id')->filter()->implode(','), 0, 190),
                    'customer_name' => mb_substr($customer['customer_name'], 0, 100),
                    // Culqi exige metadata string => string.
                    'payment_mode' => $plan['mode'],
                    'order_total' => number_format($plan['total'], 2, '.', ''),
                    'charged_now' => number_format($plan['due'], 2, '.', ''),
                    'balance' => number_format($plan['balance'], 2, '.', ''),
                ],
            ];
            // Datos reales del comprador (sin inventar dirección/ciudad/país) y el MISMO device id en los dos envíos.
            if ($antifraud = CulqiThreeDS::antifraud($customer['customer_name'], $customer['customer_phone'], $c['device_id'])) {
                $body['antifraud_details'] = $antifraud;
            }
            if ($c['auth']) {
                $body['authentication_3DS'] = $c['auth'];
            }

            $charge = $this->payment->createCharge($body);

            // Sin id no hay cargo: null, para que un fallo posterior no se tome como dinero cobrado.
            $chargeId = ((string) ($charge['id'] ?? '')) ?: null;
            $outcome = $charge['outcome']['type'] ?? null;

            // REVIEW sin cargo (Culqi no devuelve id) = el banco pide autenticar (3DS): NO hay cargo. Primer envío: se guarda el intento
            // como "esperando 3DS" y el navegador lanza Culqi3DS. (El registro de error ya lo dejó PaymentService.)
            if (($charge['action_code'] ?? null) === 'REVIEW' && $chargeId === null && $c['auth'] === null && $this->awaitThreeDs($request, $attemptId, $c)) {
                return response()->json([
                    'success' => false,
                    'code' => '3ds_required',
                    'attempt_id' => $attemptId,
                    'amount_cents' => $amountCents,
                    'message' => __('checkout_culqi.three_ds_required'),
                ]);
            }

            // Cargo no aprobado (REVIEW sin poder autenticar, o rechazado con HTTP 200/201): no se reserva.
            if ($chargeId === null || $outcome !== PaymentService::OUTCOME_OK || ($charge['action_code'] ?? null) === 'REVIEW') {
                $review = ($charge['action_code'] ?? null) === 'REVIEW';
                $chargeId = null;
                $this->closeRejectedAttempt($attemptId);

                return response()->json([
                    'success' => false,
                    'code' => 'card_declined',
                    'message' => $review ? __('checkout_culqi.three_ds_failed') : CulqiThreeDS::declineMessageForCharge($charge),
                ], 402);
            }

            PaymentAttempt::mark($attemptId, PaymentAttempt::CHARGED, $chargeId);
            $bookings = $this->finalizeBookings($items, $customer, 'culqi', $chargeId, true, datesAlreadyChecked: true, plan: $plan);
            $this->paymentLock->forget();

            $request->session()->put('last_payment', $this->lastPayment('culqi', $plan, $chargeId));
            $request->session()->put('last_bookings', $bookings->toArray());
            $request->session()->put('conversion_pending', true);

            return response()->json([
                'success' => true,
                'redirect' => route('checkout.thanks', ['locale' => $locale]),
            ]);

        } catch (CulqiChargeUncertainException $e) {
            // Pudo cobrarse: queda el bloqueo de sesión puesto arriba; el cron averigua qué pasó.
            PaymentAttempt::mark($attemptId, PaymentAttempt::UNCERTAIN, $e->chargeId, $e->getMessage());
            app(PaymentAlertService::class)->uncertainCharge($attemptId, 'compra en la web', (float) $plan['due'], [
                'name' => $customer['customer_name'],
                'email' => $customer['customer_email'],
                'phone' => $customer['customer_phone'],
            ], GatewayChargeService::describePurchase($purchase));

            return response()->json([
                'success' => false,
                'code' => 'payment_verifying',
                'message' => __('checkout_culqi.verifying', ['reference' => $attemptId]),
                'reference' => $attemptId,
            ], 202);

        } catch (CulqiChargeDeclinedException $e) {
            $this->closeRejectedAttempt($attemptId);

            return response()->json([
                'success' => false,
                'code' => 'card_declined',
                'message' => CulqiThreeDS::declineMessage($e->declineCode, $e->culqiType),
            ], 402);

        } catch (\Throwable $e) {
            Log::error('checkout.culqi_charge.error', [
                'message' => CulqiThreeDS::scrub($e->getMessage(), 300),
                'attempt_id' => $attemptId,
                'charge_id' => $chargeId,
                'amount' => $plan['due'],
                'payment_mode' => $plan['mode'],
                'currency' => 'USD',
            ]);

            if ($chargeId !== null) {
                // Dinero cobrado sin reserva: bloqueo y revisión manual (igual
                // que PayPal). No invita a reintentar: cobraría dos veces.
                $this->paymentLock->store($chargeId, $chargeId, [
                    'total' => $plan['total'],
                    'due' => $plan['due'],
                    'balance' => $plan['balance'] ?? 0.0,
                    'mode' => $plan['mode'] ?? PaymentPlan::FULL,
                    'currency' => 'USD',
                    'items' => $items->values()->all(),
                ], $customer);
                PaymentAttempt::mark($attemptId, PaymentAttempt::CHARGED, $chargeId);
                app(GatewayChargeService::class)->alertCheckoutChargeWithoutBooking(null, $chargeId, (float) $plan['due'], $purchase);

                return response()->json([
                    'success' => false,
                    'code' => 'payment_captured_booking_pending',
                    'message' => __('checkout_culqi.captured_booking_pending', ['reference' => $chargeId]),
                    'reference' => $chargeId,
                ], 200);
            }

            // Sin cobro con certeza: lo dudoso llega como CulqiChargeUncertainException.
            $this->closeRejectedAttempt($attemptId);

            return response()->json(['success' => false, 'message' => __('checkout_culqi.charge_failed')], 500);
        }
    }

    /** Deja el intento "esperando 3DS" ligado a token, dispositivo y sesión, y suelta el bloqueo (no hay cargo). */
    private function awaitThreeDs(Request $request, string $attemptId, array $c): bool
    {
        $saved = PaymentAttempt::awaitThreeDs($attemptId, [
            'token_hash' => CulqiThreeDS::hash($c['token']),
            'session_hash' => CulqiThreeDS::hash($request->session()->getId()),
            'device_id' => $c['device_id'],
        ]);

        if ($saved) {
            $this->paymentLock->forget();
            $request->session()->put(CulqiThreeDS::SESSION_KEY, $attemptId);
        }

        return $saved;
    }

    /** No se cobró (rechazo cierto): se quita el bloqueo para que pueda intentar con otra tarjeta. */
    private function closeRejectedAttempt(string $attemptId): void
    {
        PaymentAttempt::mark($attemptId, PaymentAttempt::DECLINED);

        if (($this->paymentLock->current()['capture_id'] ?? null) === $attemptId) {
            $this->paymentLock->forget();
        }
    }

    /**
     * "Pagar ahora" de la página de gracias: lleva al link de pago de una reserva de ESTA sesión. Así el
     * código del link (la credencial) no aparece en una página donde corre GTM.
     */
    public function payBooking(Request $request, string $locale, string $reference): RedirectResponse
    {
        $mine = collect($request->session()->get('last_bookings', []))->contains(fn ($b) => ($b['reference'] ?? null) === $reference);
        $booking = $mine ? \App\Models\Booking::where('reference', $reference)->where('payment_status', 'pending')->first() : null;
        $link = $booking ? \App\Support\BookingTracking::payLink($booking) : null;

        return $link
            ? redirect()->to($link->url.'?lang='.$locale)
            : redirect()->route('checkout.thanks', ['locale' => $locale]);
    }

    /**
     * Show the thank-you page after a successful payment.
     *
     * `last_bookings` stays in session across refreshes on purpose (so the
     * page keeps showing the booking detail if the visitor reloads it).
     * `conversion_pending`, however, is pulled (read + removed) here: it is
     * the one-time flag that lets the view decide whether to render the
     * purchase / reserva_pagar_despues conversion payload. A second visit
     * to /checkout/gracias (refresh, back button) finds the flag already
     * gone and renders no conversion event.
     */
    public function thanks(Request $request): View
    {
        $bookings = collect($request->session()->get('last_bookings', []));
        $conversionPending = $request->session()->pull('conversion_pending', false);
        // Horario elegido por reserva (la sesión guarda arrays sin relaciones).
        $ids = $bookings->pluck('id')->filter()->all();
        $models = $ids === [] ? collect() : \App\Models\Booking::with('tour')->whereIn('id', $ids)->get()->keyBy('id');
        $bookings = $bookings->map(function ($b) use ($models) {
            $m = $models->get($b['id'] ?? null);
            if ($m !== null && ! empty($b['travel_date'])) {
                $b['departure_time_label'] = $m->departureTimeLabel();
            }

            return $b;
        });


        // Lo realmente cobrado en ESTA compra (tipo, modo, monto, saldo). Se
        // conserva en sesión como last_bookings (la página sobrevive a un F5);
        // el evento de conversión sí es de un solo disparo (conversion_pending).
        $payment = $request->session()->get('last_payment');

        // Enlace de seguimiento permanente de la compra (la sesión caduca; el token no).
        $firstModel = $models->first();
        $trackingUrl = $firstModel ? \App\Support\BookingTracking::url($firstModel, app()->getLocale()) : null;

        // Reservas que quedaron SIN pagar: cada una trae su link de pago (se crea o reutiliza solo).
        // Se lee el estado ACTUAL de la BD, no la foto de la sesión (puede haberse pagado entre tanto).
        $payLinks = $models
            ->filter(fn (\App\Models\Booking $m) => $m->payment_status === 'pending')
            ->map(fn (\App\Models\Booking $m) => \App\Support\BookingTracking::payLink($m))
            ->filter();

        return view('checkout.thanks', [
            'payLinks' => $payLinks,
            'bookings' => $bookings,
            'trackingUrl' => $trackingUrl,
            'payment' => $payment,
            'conversionPayload' => $conversionPending ? $this->buildConversionPayload($bookings, $payment) : null,
        ]);
    }

    /**
     * Resumen de pago en JSON: montos por modo (full/deposit/later), métodos
     * disponibles, endpoints y payloads GA4. Sirve para que el front refresque
     * los importes tras editar el carrito (cantidad de pasajeros, quitar tour,
     * cupón previo en sesión) sin recargar la página.
     */
    public function summary(string $locale): JsonResponse
    {
        $items = $this->cart->items();

        return response()->json(CheckoutPayment::build(
            $items,
            $this->cart->subtotal(),
            $this->cart->couponDiscount(),
            $this->cart->total(),
            $locale,
        ) + ['items_count' => $items->count()]);
    }

    /**
     * Builds the ecommerce payload for window.lvtTrack() on the thanks page.
     * event = 'purchase' when the booking(s) were paid at checkout (PayPal),
     * 'reserva_pagar_despues' when confirmed with payment pending
     * ('pay_later') — the latter is NOT a purchase, per the agreed contract.
     *
     * @return array{event: string, fb: string, data: array}|null
     */
    private function buildConversionPayload(Collection $bookings, ?array $payment = null): ?array
    {
        if ($bookings->isEmpty()) {
            return null;
        }

        $first = $bookings->first();
        // Hay compra si se cobró dinero: pagado (full) o adelanto (partial).
        $isPaid = in_array($first['payment_status'] ?? 'pending', ['paid', 'partial'], true);

        // purchase.value = lo REALMENTE cobrado, no el total de la reserva:
        // con 50% de adelanto el ingreso del día es la mitad. Sin dato de
        // cobro (sesiones anteriores a este cambio) se cae al total histórico.
        $value = $isPaid && $payment && isset($payment['amount'])
            ? (float) $payment['amount']
            : (float) $bookings->sum('total_price');

        // Pago del SALDO (link de pago): la compra ya se midió con el adelanto.
        // Un segundo `purchase` con el mismo transaction_id lo descarta GA4 (y
        // con otro id duplicaría la conversión), así que es un evento propio con
        // el importe cobrado: el ingreso total (adelanto + saldo) queda correcto.
        if (($payment['kind'] ?? null) === 'balance') {
            return [
                'event' => 'balance_payment',
                'fb' => null,
                'data' => [
                    'transaction_id' => ($first['reference'] ?? '').'-saldo',
                    'booking_reference' => $first['reference'] ?? '',
                    'currency' => $first['currency'] ?? 'USD',
                    'value' => (float) ($payment['amount'] ?? 0),
                    'payment_type' => $payment['type'] ?? null,
                    'payment_mode' => 'balance',
                ],
            ];
        }

        return [
            'event' => $isPaid ? 'purchase' : 'reserva_pagar_despues',
            'fb' => $isPaid ? 'Purchase' : 'Lead',
            'data' => [
                'transaction_id' => $first['reference'] ?? '',
                'currency' => $first['currency'] ?? 'USD',
                'value' => $value,
                'payment_type' => $payment['type'] ?? null,
                'payment_mode' => $payment['mode'] ?? ($first['payment_plan'] ?? null),
                'balance_pending' => (float) ($payment['balance'] ?? 0),
                'items' => $bookings->map(fn (array $b) => [
                    'item_id' => (string) ($b['tour_id'] ?? ''),
                    'item_name' => $b['tour_title_snapshot'] ?? '',
                    'price' => (float) ($b['unit_price'] ?? 0),
                    'quantity' => (int) ($b['adults'] ?? 0) + (int) ($b['children'] ?? 0),
                ])->values()->all(),
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Creates one Booking per item, sends confirmation emails,
     * clears the LIVE cart and returns the collection of created bookings.
     *
     * @param  Collection  $items  Ítems a reservar. Para 'pay_later' son el
     *                             carrito vivo; para 'paypal' son el
     *                             SNAPSHOT capturado en paypalCreateOrder(),
     *                             nunca el carrito vivo (ver
     *                             paypalCaptureOrder).
     * @param  array  $customer  Keys: customer_name, customer_email,
     *                           customer_phone, travel_date,
     *                           pickup_point, pickup_detail
     * @param  string  $method  'paypal' | 'pay_later'
     * @param  string|null  $paymentReference  PayPal capture ID (null for pay_later)
     * @param  bool  $paid  true = mark as paid & confirmed
     * @param  bool  $datesAlreadyChecked  true si el llamador ya corrió
     *                                     assertBookableDates() sobre estos
     *                                     MISMOS $items justo antes (caso
     *                                     PayPal: repetirlo tras capturar el
     *                                     pago solo servía para cobrar y no
     *                                     reservar si la fecha dejaba de ser
     *                                     válida a mitad de la llamada a
     *                                     PayPal). 'pay_later' no toca este
     *                                     flag: sigue siendo su última línea
     *                                     de defensa.
     * @param  array|null  $plan  PaymentPlan::split(): modo (full|deposit|later),
     *                            total, due (cobrado ahora) y balance (saldo).
     * @return Collection<Booking>
     */
    private function finalizeBookings(
        Collection $items,
        array $customer,
        string $method,
        ?string $paymentReference,
        bool $paid,
        bool $datesAlreadyChecked = false,
        ?array $plan = null,
    ): Collection {
        $locale = app()->getLocale();

        if (! $datesAlreadyChecked) {
            // Última línea de defensa: revalida la fecha de CADA ítem antes
            // de grabar un solo Booking. ProcessPaymentRequest solo mira el
            // campo `travel_date` del FORMULARIO, nunca el de cada ítem del
            // carrito, así que un carrito abierto en una pestaña días atrás
            // se grababa con una fecha en el pasado. Ver assertBookableDates().
            $this->assertBookableDates($items, $customer);
        }

        // Resolve customer_id y crear los Bookings dentro de UNA transacción
        // (todo o nada: un carrito de 3 tours donde el segundo revienta no
        // debe dejar 1 reserva pagada y 2 sin crear) — extraído a
        // BookingCreationService el 2026-09-24 para que PaymentLinkController
        // pueda crear una reserva con el MISMO contrato de datos. El correo
        // de credenciales de invitado se dispara ahí mismo, DESPUÉS del
        // commit (un rollback no puede des-enviar un correo).
        $bookings = $this->bookingCreator->createBookings(
            $items, $customer, $method, $paymentReference, $paid, $locale, $plan, \App\Support\SaleSource::WEB_DIRECT
        );

        Log::info('checkout.finalize_bookings', [
            'method' => $method,
            'paid' => $paid,
            'payment_mode' => $plan['mode'] ?? null,
            'charged_now' => $plan['due'] ?? null,
            'reference' => $paymentReference,
            'email' => $customer['customer_email'],
            'customer_id' => $bookings->first()?->customer_id,
            'bookings' => $bookings->pluck('reference')->all(),
        ]);

        // Reservas que quedan SIN pagar: su link de pago sale en los correos (nunca lanza).
        if (! $paid) {
            app(\App\Services\BalancePaymentService::class)->ensureLinks($bookings);
        }

        // Send customer confirmation + internal admin notification (non-blocking).
        // Shared with the Filament admin "create booking" flow via BookingNotifier.
        $this->notifier->send($bookings, $paid, $customer['customer_email']);

        // Cierra el carrito abandonado asociado (por sesión y/o email)
        $this->abandoned->markConverted(session()->getId(), $customer['customer_email']);

        $this->cart->clear();

        return $bookings;
    }

    /**
     * Qué se cobró en esta compra, para la página de gracias y GA4.
     *
     * @param  string  $type  culqi | paypal | later
     * @param  array  $plan  PaymentPlan::split()
     * @return array{type: string, mode: string, amount: float, balance: float, total: float, currency: string, reference: ?string}
     */
    private function lastPayment(string $type, array $plan, ?string $reference): array
    {
        return [
            'type' => $type,
            'mode' => $plan['mode'],
            'amount' => $plan['due'],
            'balance' => $plan['balance'],
            'total' => $plan['total'],
            'currency' => 'USD',
            'reference' => $reference,
        ];
    }

    /**
     * El checkout nuevo no tiene un campo de fecha único: cada tour trae SU
     * fecha (y se edita en el carrito). `travel_date` del formulario pasa a
     * ser opcional: si no llega, se usa la más temprana de las del carrito.
     * Cada ítem se revalida contra su propia fecha de todos modos.
     */
    private function fillTravelDateFromCart(Request $request): void
    {
        if ($request->filled('travel_date')) {
            return;
        }

        $earliest = $this->cart->items()->pluck('travel_date')->filter()->sort()->first();

        if ($earliest) {
            $request->merge(['travel_date' => $earliest]);
        }
    }

    /**
     * Revalida la fecha de CADA ítem del carrito contra
     * App\Support\BookingCalendar justo antes de comprometer la reserva
     * (grabar Bookings o capturar el pago de PayPal).
     *
     * Se rechaza el carrito COMPLETO ante el primer ítem con fecha inválida,
     * en vez de grabar unos tours sí y otros no: una reserva a medias (parte
     * de un mismo carrito, un mismo email, un mismo pago) confunde más de lo
     * que ayuda — el cliente no sabría cuáles de sus tours sí quedaron
     * reservados sin leer con cuidado el correo. Rechazar entero deja el
     * carrito intacto (nada se limpia) y el cliente solo tiene que corregir
     * la fecha marcada y reenviar.
     *
     * @throws UnbookableDateException con la fecha y el tour_id del primer
     *                                 ítem que ya no es reservable
     */
    private function assertBookableDates(Collection $items, array $customer): void
    {
        // Each item is checked against ITS tour's departure time.
        $bad = BookingCalendar::unbookableItems($items, $customer['travel_date'] ?? null);

        if ($bad !== []) {
            throw new UnbookableDateException(
                $bad[0]['date'],
                $bad[0]['tour_id'],
                implode(' ', array_column($bad, 'message')),
            );
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PayPal order snapshots (session)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Tope de snapshots de pedidos PayPal en vuelo por sesión. Crear una
     * orden sin nunca capturarla (el cliente cierra el popup, carrito
     * abandonado a mitad del botón) deja un snapshot huérfano para siempre;
     * un cliente real nunca tiene más de un pedido en vuelo a la vez.
     */
    private const PAYPAL_SNAPSHOT_LIMIT = 10;

    /**
     * Compara importes sin `==` sobre floats: normaliza a texto con 2
     * decimales fijos y compara como cadenas.
     */
    private function normalizedAmount(string|float $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * Guarda, bajo el orderID de PayPal, el total y los ítems calculados en
     * servidor en el momento de crear la orden (paypalCreateOrder). Es la
     * única fuente de verdad que consume paypalCaptureOrder() para verificar
     * el importe y construir las reservas.
     */
    private function storePaypalSnapshot(string $orderId, array $snapshot): void
    {
        $orders = session()->get('paypal_orders', []);
        $orders[$orderId] = $snapshot;

        if (count($orders) > self::PAYPAL_SNAPSHOT_LIMIT) {
            $orders = array_slice($orders, -self::PAYPAL_SNAPSHOT_LIMIT, null, true);
        }

        session()->put('paypal_orders', $orders);
    }

    /**
     * @return array{total: float, currency: string, items: array}|null
     */
    private function paypalSnapshot(string $orderId): ?array
    {
        return session()->get('paypal_orders', [])[$orderId] ?? null;
    }

    /**
     * Borra el snapshot de un orderID ya capturado. Sin esto, un replay de
     * la captura (doble clic, reintento del JS) con el mismo orderID podría
     * volver a encontrar el snapshot y crear un segundo juego de reservas.
     */
    private function forgetPaypalSnapshot(string $orderId): void
    {
        $orders = session()->get('paypal_orders', []);
        unset($orders[$orderId]);
        session()->put('paypal_orders', $orders);
    }

    // Nota: la resolución de customer_id (cuenta invitada + correo de
    // credenciales) vive ahora en BookingCreationService::resolveCustomerId(),
    // compartida con PaymentLinkController — ver createBookings() arriba.
}
