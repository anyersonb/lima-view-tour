<?php

namespace App\Services;

use App\Exceptions\CulqiChargeDeclinedException;
use App\Exceptions\CulqiChargeUncertainException;
use App\Exceptions\CulqiRequestRejectedException;
use App\Support\CulqiThreeDS;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    /** outcome.type de un cargo aprobado. */
    public const OUTCOME_OK = 'venta_exitosa';

    private string $secretKey;
    private string $publicKey;
    private string $webhookSecret;
    private string $apiUrl;

    public function __construct()
    {
        $this->secretKey     = (string) config('services.culqi.secret_key', '');
        $this->publicKey     = (string) config('services.culqi.public_key', '');
        $this->webhookSecret = (string) config('services.culqi.webhook_secret', '');
        $this->apiUrl        = rtrim(config('services.culqi.api_url', 'https://api.culqi.com/v2'), '/');
    }

    /**
     * Create a charge in Culqi. Tres resultados posibles, nunca mezclados:
     *
     *  - devuelve el cargo (o `action_code: REVIEW` = pide 3DS, no cobró);
     *  - CERTEZA de que no se cobró: CulqiChargeDeclinedException (tarjeta) o
     *    CulqiRequestRejectedException (otro 4xx, o la petición nunca salió);
     *  - CulqiChargeUncertainException: timeout, corte, 5xx o respuesta ilegible. El cargo PUDO hacerse.
     *
     * Culqi no documenta una clave de idempotencia (apidocs.culqi.com, dic-2026): reintentar a ciegas
     * cobra otra vez. Por eso el llamador manda su propio id en metadata.attempt_id y luego concilia.
     *
     * @param  array{
     *   amount: int,
     *   currency_code: string,
     *   email: string,
     *   source_id: string,
     *   antifraud_details?: array,
     *   authentication_3DS?: array,
     *   metadata?: array
     * } $data
     * @return array<string, mixed>
     *
     * @throws CulqiChargeDeclinedException|CulqiRequestRejectedException|CulqiChargeUncertainException
     */
    public function createCharge(array $data): array
    {
        // El registro lleva solo el id del intento: la metadata trae nombre del comprador y fechas (PII).
        $attemptId = is_string($data['metadata']['attempt_id'] ?? null) ? $data['metadata']['attempt_id'] : null;
        $flow = isset($data['metadata']['payment_link_id']) ? 'link' : 'checkout';

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(40)
                ->connectTimeout(10)
                ->post("{$this->apiUrl}/charges", $data);
        } catch (\Throwable $e) {
            Log::error('culqi.create_charge.exception', ['message' => CulqiThreeDS::scrub($e->getMessage(), 300), 'attempt_id' => $attemptId]);

            // cURL 5/6/7: no se resolvió el DNS o no se abrió la conexión => el cargo nunca se mandó.
            if ($e instanceof ConnectionException && preg_match('/cURL error (5|6|7):/', $e->getMessage())) {
                throw new CulqiRequestRejectedException('Culqi unreachable: '.$e->getMessage(), 0, $e);
            }

            throw new CulqiChargeUncertainException('Culqi connection error: '.$e->getMessage(), null, $e);
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $status = $response->status();

        // 4xx = Culqi rechazó la petición: no hay cargo. (408 = la petición caducó: no se sabe.)
        if ($status >= 400 && $status < 500 && $status !== 408) {
            Log::error('culqi.create_charge.failed', CulqiThreeDS::chargeContext($flow, $attemptId, $body, $status));

            // Rechazo de tarjeta: excepción tipada para que el checkout
            // muestre un mensaje claro y deje reintentar. Culqi usa
            // type=card_error (datos de tarjeta) y type=operacion_denegada
            // (banco: fondos insuficientes, tarjeta robada, etc.; verificado
            // contra el sandbox real con la tarjeta de fondos insuficientes).
            if (in_array($body['type'] ?? null, ['card_error', 'operacion_denegada'], true)) {
                throw new CulqiChargeDeclinedException(
                    'Culqi charge declined: '.($body['user_message'] ?? $body['code'] ?? 'card_error'),
                    $body['decline_code'] ?? null,
                    $body['code'] ?? null,
                    $body['type'] ?? null,
                );
            }

            throw new CulqiRequestRejectedException('Culqi charge rejected: '.($body['user_message'] ?? 'HTTP '.$status));
        }

        $id = is_string($body['id'] ?? null) ? $body['id'] : '';
        $outcome = is_string($body['outcome']['type'] ?? null) ? $body['outcome']['type'] : '';

        // Legible = pide 3DS (HTTP 200, sin cobrar) o un cargo con id y resultado.
        if (! $response->successful() || (($body['action_code'] ?? null) !== 'REVIEW' && ($id === '' || $outcome === ''))) {
            Log::error('culqi.create_charge.uncertain', ['status' => $status, 'charge_id' => $id, 'attempt_id' => $attemptId]);

            throw new CulqiChargeUncertainException('Culqi answered HTTP '.$status.' without a readable result', $id !== '' ? $id : null);
        }

        // REVIEW (pide 3DS) o un cargo creado pero NO aprobado (HTTP 200/201 con otro outcome): en PROD
        // (LOG_LEVEL=error) tiene que verse. Antes solo salía un warning y quedaba invisible.
        if (($body['action_code'] ?? null) === 'REVIEW' || $outcome !== self::OUTCOME_OK) {
            CulqiThreeDS::logNotApproved($flow, $attemptId, $body, $status);

            return $body;
        }

        Log::info('culqi.create_charge.success', ['charge_id' => $id, 'attempt_id' => $attemptId]);

        return $body;
    }

    /** ¿Este cargo (tal como lo devuelve la API) es dinero cobrado y no devuelto? */
    public static function isCollected(array $charge): bool
    {
        return ($charge['outcome']['type'] ?? null) === self::OUTCOME_OK
            && ($charge['action_code'] ?? null) !== 'REVIEW'
            && (int) ($charge['amount_refunded'] ?? 0) === 0;
    }

    /**
     * Retrieve a charge by ID.
     *
     * @throws \RuntimeException on non-2xx response (código 404 = ese cargo no existe)
     */
    public function retrieveCharge(string $id): array
    {
        // Va en la ruta de la URL y puede venir de un webhook: solo la forma de un id.
        if (! self::isChargeId($id)) {
            throw new \RuntimeException('Invalid Culqi charge id.', 404);
        }

        $charge = $this->get("charges/{$id}", [], 'retrieve_charge');

        if (($charge['id'] ?? null) !== $id) {
            throw new \RuntimeException('Culqi returned an unexpected charge.');
        }

        return $charge;
    }

    /**
     * Cargos del comercio, cobrados y rechazados. Comprobado con la API de prueba (16-dic-2026): NO
     * vienen ordenados por fecha y `after` repite filas, así que una lista sin el cargo no prueba que
     * no exista. Los filtros `email`, `creation_date_from` y `creation_date_to` (milisegundos) sí
     * funcionan. No hay filtro por metadata.
     *
     * @param  array<string, scalar>  $filters
     * @return list<array<string, mixed>>
     */
    public function listCharges(array $filters = [], ?string $after = null, int $limit = 100): array
    {
        $data = $this->get('charges', array_filter($filters + ['limit' => $limit, 'after' => $after]), 'list_charges')['data'] ?? null;

        if (! is_array($data) || ! array_is_list($data)) {
            throw new \RuntimeException('Culqi list charges: unreadable response.');
        }

        return array_values(array_filter($data, 'is_array'));
    }

    public static function isChargeId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_]{5,64}$/', $id) === 1;
    }

    /** GET a la API de Culqi. Lanza si no hubo una respuesta 2xx con JSON legible. */
    private function get(string $path, array $query, string $what): array
    {
        try {
            $response = Http::withToken($this->secretKey)->acceptJson()->timeout(12)->connectTimeout(6)
                ->get("{$this->apiUrl}/{$path}", $query);
        } catch (\Throwable $e) {
            Log::error("culqi.{$what}.exception", ['path' => $path, 'message' => $e->getMessage()]);

            throw new \RuntimeException('Culqi connection error: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful() || ! is_array($response->json())) {
            Log::error("culqi.{$what}.failed", ['path' => $path, 'status' => $response->status()]);

            throw new \RuntimeException("Culqi {$what} failed: HTTP ".$response->status(), $response->status());
        }

        return $response->json();
    }

    /**
     * ¿La notificación viene de Culqi? Vale cualquiera de las dos credenciales configuradas:
     *
     *  - Basic Auth (services.culqi.webhook_user / webhook_password): lo que Culqi ofrece al crear el
     *    webhook en su panel ("Activar autenticación") y lo que valida su módulo oficial de Magento.
     *  - La firma HMAC histórica de este proyecto (X-Culqi-Signature). Culqi NO la documenta.
     *
     * Aun autenticada, la notificación no se cree: el controlador confirma el cargo con la API.
     */
    public function webhookIsAuthentic(string $payload, string $signature, ?string $user, ?string $password): bool
    {
        $expectedUser = (string) config('services.culqi.webhook_user', '');
        $expectedPassword = (string) config('services.culqi.webhook_password', '');

        if (self::usableSecret($expectedUser) && self::usableSecret($expectedPassword) && $user !== null && $password !== null) {
            $userOk = hash_equals($expectedUser, $user);
            $passwordOk = hash_equals($expectedPassword, $password);

            if ($userOk && $passwordOk) {
                return true;
            }
        }

        return $signature !== '' && $this->verifyWebhookSignature($payload, $signature);
    }

    /** Un secreto vacío, o el texto de ejemplo de .env.example (público en el repo), no protege nada. */
    private static function usableSecret(string $secret): bool
    {
        return trim($secret) !== '' && stripos($secret, 'REPLACE_ME') === false;
    }

    /**
     * Verify that an incoming webhook payload matches the expected HMAC signature.
     *
     * Culqi signs the raw JSON body with HMAC-SHA256 using the webhook secret.
     */
    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        if (! self::usableSecret($this->webhookSecret)) {
            Log::warning('culqi.webhook.secret_not_configured');
            return false;
        }

        $expected = hash_hmac('sha256', $payload, $this->webhookSecret);

        return hash_equals($expected, $signature);
    }
}
