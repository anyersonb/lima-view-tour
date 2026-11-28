<?php

namespace App\Http\Controllers;

use App\Mail\BookingTrackingLink;
use App\Models\Booking;
use App\Models\Setting;
use App\Services\BookingNotifier;
use App\Support\BookingTracking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Página de seguimiento de la compra, sin login: /{locale}/mi-reserva/{token}.
 * La autorización es la posesión del token (ver BookingTracking). Solo LEE,
 * salvo el recojo (2 columnas, asignación explícita) y el formulario de recuperación.
 */
class BookingTrackingController extends Controller
{
    /** Respuesta idéntica para token inexistente, malformado o rotado. */
    private function notFound(): Response
    {
        return response()->view('tracking.not-found', [], 404);
    }

    public function show(Request $request, string $locale, string $token): View|Response
    {
        $bookings = BookingTracking::findPurchase($token);

        if ($bookings === null) {
            return $this->notFound();
        }

        $now = now(\App\Support\BookingCalendar::timezone());
        $items = $bookings->map(fn (Booking $b) => [
            'booking' => $b,
            'timeline' => BookingTracking::timeline($b, $now),
            'canEditPickup' => BookingTracking::canEditPickup($b, $now),
            'pickupPending' => BookingTracking::pickupPending($b),
            'hasPickup' => BookingTracking::tourHasPickup($b),
            'balanceLink' => BookingTracking::balanceLink($b),
            'timeKnown' => BookingTracking::timeKnown($b),
        ]);

        $first = $bookings->first();
        $wa = preg_replace('/\D/', '', (string) (Setting::get('whatsapp') ?: '51925886725'));

        return view('tracking.show', [
            'token' => $token,
            'items' => $items,
            'first' => $first,
            'currency' => $first->currency ?: 'USD',
            'grandTotal' => (float) $bookings->sum('total_price'),
            'grandPaid' => (float) $bookings->sum('amount_paid'),
            'grandBalance' => (float) $bookings->sum('balance_due'),
            'waNumber' => $wa,
            'maskedEmail' => BookingTracking::maskEmail($first->customer_email),
            'maskedPhone' => BookingTracking::maskPhone($first->customer_phone),
            'pickupMinHours' => BookingTracking::pickupEditMinHours(),
        ]);
    }

    public function recoverForm(string $locale): View
    {
        return view('tracking.recover');
    }

    /**
     * "Perdí mi enlace": referencia + correo. La respuesta es SIEMPRE la misma
     * (existan o no); si coinciden, el correo se envía DESPUÉS de responder
     * para que el tiempo tampoco delate. No abre la reserva: solo reenvía el enlace.
     */
    public function recover(Request $request, string $locale): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9\-]+$/'],
            'email' => ['required', 'string', 'email', 'max:190'],
        ]);

        $reference = strtoupper(trim($data['reference']));
        $email = mb_strtolower(trim($data['email']));

        // Tope por correo: evita usar el formulario para bombardear a un cliente.
        $limiterKey = 'tracking-recover:'.sha1($email);

        if (BookingTracking::hasColumns() && RateLimiter::attempt($limiterKey, 3, fn () => true, 3600)) {
            // Tras enviar la respuesta (el tiempo no delata si hubo coincidencia). `$ran` evita repetirlo si el
            // proceso atiende varias peticiones (tests): los callbacks de terminate() se acumulan.
            $ran = false;
            app()->terminating(function () use ($reference, $email, &$ran): void {
                if ($ran) {
                    return;
                }
                $ran = true;

                $booking = Booking::query()
                    ->where('reference', $reference)
                    ->whereRaw('LOWER(customer_email) = ?', [$email])
                    ->first();

                if ($booking === null) {
                    return;
                }

                $url = BookingTracking::url($booking);

                if ($url === null) {
                    return;
                }

                try {
                    $booking->loadMissing('tour');
                    Mail::to($booking->customer_email)->send(new BookingTrackingLink($booking, $url));
                } catch (\Throwable $e) {
                    Log::warning('booking_tracking.recover_mail_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
                }
            });
        }

        return redirect()
            ->route('tracking.recover', ['locale' => $locale])
            ->with('tracking_recover_done', true);
    }

    /** El turista completa o corrige SOLO hotel (pickup_point) y detalle (pickup_detail). */
    public function pickup(Request $request, string $locale, string $token, string $reference): RedirectResponse|Response
    {
        $bookings = BookingTracking::findPurchase($token);

        if ($bookings === null) {
            return $this->notFound();
        }

        $booking = $bookings->first(fn (Booking $b) => strcasecmp((string) $b->reference, $reference) === 0);

        if ($booking === null) {
            return $this->notFound();
        }

        $back = redirect()->route('tracking.show', ['locale' => $locale, 'token' => $token]);

        if (! BookingTracking::canEditPickup($booking)) {
            return $back->with('tracking_error', __('tracking.pickup_locked'));
        }

        // Solo estas dos claves se leen del request; nunca all().
        $clean = fn (mixed $v): string => trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', strip_tags((string) $v)));
        $input = [
            'pickup_point' => $clean($request->input('pickup_point')),
            'pickup_detail' => $clean($request->input('pickup_detail')),
        ];

        $validator = Validator::make($input, [
            'pickup_point' => ['required', 'string', 'max:100'],
            'pickup_detail' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails() || in_array($input['pickup_point'], BookingTracking::pendingPickupLabels(), true)) {
            return $back->with('tracking_error', __('tracking.pickup_error'));
        }

        // Asignación explícita (Booking usa $guarded = ['id']).
        $booking->pickup_point = $input['pickup_point'];
        $booking->pickup_detail = $input['pickup_detail'] !== '' ? $input['pickup_detail'] : null;
        $booking->logistics_confirmed_at = null; // vuelve a "coordinando": falta que operaciones lo confirme
        if (\Illuminate\Support\Facades\Schema::hasColumn('bookings', 'pickup_customer_updated_at')) {
            $booking->pickup_customer_updated_at = now();
        }
        $booking->save();

        $this->notifyOperator($booking);

        return $back->with('tracking_status', __('tracking.pickup_saved'));
    }

    public function ics(Request $request, string $locale, string $token, string $reference): Response
    {
        $bookings = BookingTracking::findPurchase($token);
        $booking = $bookings?->first(fn (Booking $b) => strcasecmp((string) $b->reference, $reference) === 0);

        if ($booking === null || ! $booking->travel_date || $booking->status === 'cancelled') {
            return $this->notFound();
        }

        return response(BookingTracking::ics($booking), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="lima-view-tours-'.preg_replace('/[^A-Za-z0-9\-]/', '', $booking->reference).'.ics"',
        ]);
    }

    /** Aviso interno de texto plano: el operador debe confirmar el recojo. Best-effort. */
    private function notifyOperator(Booking $booking): void
    {
        try {
            $recipients = app(BookingNotifier::class)->adminRecipients();

            if ($recipients === []) {
                return;
            }

            $date = $booking->travel_date?->format('d/m/Y') ?? 'sin fecha';
            $body = "El turista completó su recojo desde la página de seguimiento.\n\n"
                ."Reserva: {$booking->reference}\n"
                ."Cliente: {$booking->customer_name}\n"
                ."Tour: {$booking->tour_title_snapshot} ({$date})\n"
                ."Hotel de recojo: {$booking->pickup_point}\n"
                .'Detalle: '.($booking->pickup_detail ?: '—')."\n\n"
                .'Confírmalo en el panel con "Recojo y horario confirmados".';

            Mail::raw($body, fn ($m) => $m->to($recipients)->subject("[Recojo actualizado] {$booking->reference} — Lima View Tours"));
        } catch (\Throwable $e) {
            Log::warning('booking_tracking.operator_notice_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
        }
    }
}
