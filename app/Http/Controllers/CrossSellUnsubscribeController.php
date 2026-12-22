<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\MarketingOptout;
use App\Support\CrossSell;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Baja del correo de tours recomendados. El enlace va firmado (sin correo ni token en la URL).
 * GET muestra la confirmación; la baja se hace con POST para que los antivirus del correo,
 * que abren los enlaces solos, no den de baja a nadie.
 */
class CrossSellUnsubscribeController extends Controller
{
    public function show(Request $request, string $locale, int $booking): View
    {
        abort_unless(CrossSell::ready() && Booking::whereKey($booking)->exists(), 404);

        return view('cross-sell.unsubscribe', ['done' => false, 'action' => $request->fullUrl()]);
    }

    public function confirm(Request $request, string $locale, int $booking): View
    {
        abort_unless(CrossSell::ready(), 404);
        $b = Booking::find($booking);
        abort_unless($b, 404);

        MarketingOptout::add($b->customer_email);

        return view('cross-sell.unsubscribe', ['done' => true, 'action' => null]);
    }
}
