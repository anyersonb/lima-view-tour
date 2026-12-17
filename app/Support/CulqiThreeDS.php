<?php

namespace App\Support;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;

/**
 * Piezas comunes del cobro con tarjeta + 3DS (Culqi3DS) para el carrito y el link de pago.
 *
 * Flujo (https://docs.culqi.com/es/documentacion/culqi-3ds/flujo-con-3ds):
 *  1. el navegador genera el device_finger_print_id (Culqi3DS.generateDevice) y manda el token;
 *  2. el servidor cobra con antifraud_details; si Culqi responde action_code=REVIEW, NO hubo cargo:
 *     el intento queda "awaiting_3ds" y el navegador lanza la autenticación 3DS;
 *  3. segundo envío: mismo token, mismo device id, mismo importe, más authentication_3DS.
 *
 * Los registros de esta clase son nivel error (PROD corre con LOG_LEVEL=error) y nunca llevan token,
 * tarjeta ni datos personales.
 */
final class CulqiThreeDS
{
    /** Minutos que vale un intento esperando la autenticación 3DS. */
    public const TTL_MINUTES = 20;

    public const SESSION_KEY = 'culqi_3ds_attempt';

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    /** Reglas del device id que genera Culqi3DS.generateDevice() (UUID). */
    public static function deviceRule(): array
    {
        return ['nullable', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'];
    }

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'attempt_id' => ['required', 'string', 'regex:/^PAGO-[A-Z0-9]{12}$/'],
            'authentication_3DS' => ['required', 'array'],
            'authentication_3DS.eci' => ['required', 'string', 'regex:/^\d{1,2}$/'],
            'authentication_3DS.cavv' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9+\/=_-]+$/'],
            'authentication_3DS.protocolVersion' => ['required', 'string', 'regex:/^\d{1,2}\.\d{1,2}\.\d{1,2}$/'],
            'authentication_3DS.xid' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9+\/=_-]+$/'],
            'authentication_3DS.directoryServerTransactionId' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ];
    }

    /**
     * Solo los cinco campos que Culqi documenta, ya validados.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string>
     */
    public static function authentication(array $validated): array
    {
        $a = (array) ($validated['authentication_3DS'] ?? []);

        return array_filter([
            'eci' => $a['eci'] ?? null,
            'xid' => $a['xid'] ?? null,
            'cavv' => $a['cavv'] ?? null,
            'protocolVersion' => $a['protocolVersion'] ?? null,
            'directoryServerTransactionId' => $a['directoryServerTransactionId'] ?? null,
        ], fn ($v) => is_string($v) && $v !== '');
    }

    /**
     * antifraud_details con lo que de verdad tenemos del comprador. No se inventa dirección, ciudad
     * ni país. Cada campo respeta los límites del API; el que no cabe se omite (un campo inválido
     * haría que Culqi rechace TODO el cargo).
     *
     * @return array<string, string>
     */
    public static function antifraud(?string $name, ?string $phone, ?string $deviceId): array
    {
        $out = [];
        $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = array_map(fn ($p) => preg_replace('/[^\p{L}\p{M}\'.-]/u', '', $p), $parts);
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));

        if ($parts !== []) {
            $split = count($parts) >= 4 ? 2 : 1;
            $first = mb_substr(implode(' ', array_slice($parts, 0, $split)), 0, 50);
            $last = mb_substr(implode(' ', array_slice($parts, $split)), 0, 50);

            if (mb_strlen($first) >= 2) {
                $out['first_name'] = $first;
            }
            if (mb_strlen($last) >= 2) {
                $out['last_name'] = $last;
            }
        }

        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($digits) >= 5 && strlen($digits) <= 15) {
            $out['phone_number'] = $digits;
        }

        if (is_string($deviceId) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $deviceId)) {
            $out['device_finger_print_id'] = $deviceId;
        }

        return $out;
    }

    /** Texto para el comprador según el decline_code de Culqi (o su categoría operacion_denegada). */
    public static function declineMessage(?string $declineCode, ?string $type = null): string
    {
        if ($declineCode && preg_match('/^[a-z_]{3,40}$/', $declineCode) && Lang::has('checkout_culqi.declined.'.$declineCode)) {
            return __('checkout_culqi.declined.'.$declineCode);
        }

        return $type === 'operacion_denegada'
            ? __('checkout_culqi.declined.operation_denied')
            : __('checkout_culqi.declined.generic');
    }

    /**
     * Cargo creado pero no aprobado (HTTP 200/201 con outcome rechazado): decline_code y categoría.
     *
     * @param  array<string, mixed>  $charge
     */
    public static function declineMessageForCharge(array $charge): string
    {
        $o = is_array($charge['outcome'] ?? null) ? $charge['outcome'] : [];
        $code = $o['decline_code'] ?? $charge['decline_code'] ?? null;
        $type = $o['type'] ?? $charge['type'] ?? null;

        return self::declineMessage(is_string($code) ? $code : null, is_string($type) ? $type : null);
    }

    /** Quita de un texto libre lo que pudiera ser dato personal o de pago. */
    public static function scrub(?string $text, int $max = 160): string
    {
        $text = (string) $text;
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', '[email]', $text);
        $text = preg_replace('/\b(?:tkn|chr|crd|ord|ype|cus)_(?:test|live)_\w+/i', '[id]', $text);
        $text = preg_replace('/\d(?:[ -]?\d){5,}/', '#', $text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return mb_substr(trim($text), 0, $max);
    }

    /**
     * Cargo que Culqi devolvió sin aprobar (REVIEW u otro outcome). Nivel error, sin token ni PII.
     *
     * @param  array<string, mixed>  $charge
     */
    public static function logNotApproved(string $flow, ?string $attemptId, array $charge, ?int $httpStatus = null): void
    {
        $review = ($charge['action_code'] ?? null) === 'REVIEW';

        Log::error($review ? 'culqi.charge_review' : 'culqi.charge_not_approved', self::chargeContext($flow, $attemptId, $charge, $httpStatus));
    }

    /**
     * @param  array<string, mixed>  $body  cuerpo de Culqi (cargo o error)
     * @return array<string, mixed>
     */
    public static function chargeContext(string $flow, ?string $attemptId, array $body, ?int $httpStatus = null): array
    {
        $outcome = is_array($body['outcome'] ?? null) ? $body['outcome'] : [];
        $s = fn ($v) => is_scalar($v) ? self::scrub((string) $v, 80) : null;

        return [
            'flow' => $flow,
            'attempt_id' => $attemptId,
            'http_status' => $httpStatus,
            'charge_id' => $s($body['id'] ?? $body['charge_id'] ?? null),
            'type' => $s($body['type'] ?? null),
            'code' => $s($body['code'] ?? null),
            'decline_code' => $s($body['decline_code'] ?? $outcome['decline_code'] ?? null),
            'outcome_type' => $s($outcome['type'] ?? null),
            'outcome_code' => $s($outcome['code'] ?? null),
            'action_code' => $s($body['action_code'] ?? null),
            'merchant_message' => self::scrub((string) ($body['merchant_message'] ?? $outcome['merchant_message'] ?? ''), 160) ?: null,
        ];
    }
}
