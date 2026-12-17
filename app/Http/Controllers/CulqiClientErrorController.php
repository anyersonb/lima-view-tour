<?php

namespace App\Http\Controllers;

use App\Models\PaymentAttempt;
use App\Support\CulqiThreeDS;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Aviso mínimo del navegador cuando falla la ventana de Culqi (token) o la autenticación 3DS. Esos
 * errores solo existían en console.error del cliente, así que en el servidor no quedaba rastro.
 *
 * Whitelist de campos y largos topados; el texto libre se limpia (correos, ids de Culqi, números
 * largos). No acepta tarjeta, token ni datos personales y solo escribe una línea de log.
 */
class CulqiClientErrorController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'flow' => ['required', 'string', 'in:checkout,link'],
            'stage' => ['required', 'string', 'in:token,device,3ds_script,3ds_auth,3ds_closed,3ds_timeout,3ds_charge'],
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_. -]*$/'],
            'message' => ['nullable', 'string', 'max:160'],
            'attempt_id' => ['nullable', 'string', 'regex:/^PAGO-[A-Z0-9]{12}$/'],
        ]);

        $attemptId = $data['attempt_id'] ?? null;

        Log::error('culqi.client_error', [
            'flow' => $data['flow'],
            'stage' => $data['stage'],
            'code' => isset($data['code']) ? CulqiThreeDS::scrub($data['code']) : null,
            'message' => CulqiThreeDS::scrub($data['message'] ?? null),
            'attempt_id' => $attemptId,
        ]);

        // Si el 3DS no se completó, ese intento ya no se reanuda (solo si es de esta misma sesión).
        if ($attemptId && str_starts_with($data['stage'], '3ds_')) {
            $attempt = PaymentAttempt::findByAttemptId($attemptId);
            $mine = $attempt && $attempt->status === PaymentAttempt::AWAITING_3DS
                && hash_equals((string) ($attempt->payload['threeds']['session_hash'] ?? ''), CulqiThreeDS::hash($request->session()->getId()));

            if ($mine) {
                PaymentAttempt::abandonAwaiting($attemptId, '3DS no completado: '.$data['stage']);
            }
        }

        return response()->json(['ok' => true]);
    }
}
