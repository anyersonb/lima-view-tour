<?php

namespace App\Services;

use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Averigua en Culqi si un cobro con respuesta perdida existió o no, y cierra el caso:
 *
 *  - aparece el cargo            => se registra como cualquier pago (GatewayChargeService);
 *  - Culqi responde y no aparece => pasado un margen, se libera: el cliente puede volver a pagar;
 *  - Culqi no responde / dudoso  => todo sigue igual ("verificando") y se reintenta luego.
 *
 * La disparan el cron (payments:reconcile-culqi), la propia página del link y el botón del panel.
 */
class CulqiReconciliationService
{
    public const CHARGED = 'charged';

    public const NO_CHARGE = 'no_charge';

    public const PENDING = 'pending';

    /** Antes de esto la petición de cobro puede seguir viva (timeout 40 s + margen). */
    public const IN_FLIGHT_MINUTES = 3;

    /** Antes de esto no se da por bueno un "no aparece": el cargo podría tardar en listarse. */
    public const RELEASE_AFTER_MINUTES = 15;

    private const PAGE = 100;

    private const MAX_PAGES = 10;

    public function __construct(
        private readonly PaymentService $culqi,
        private readonly GatewayChargeService $charges,
    ) {}

    /**
     * Todos los links y compras sin resolver.
     *
     * @return array{charged: int, no_charge: int, pending: int}
     */
    public function reconcileAll(int $limit = 30): array
    {
        $out = [self::CHARGED => 0, self::NO_CHARGE => 0, self::PENDING => 0];

        foreach (PaymentLink::where('status', PaymentLink::VERIFYING)->orderBy('id')->limit($limit)->get() as $link) {
            $out[$this->reconcileLink($link)]++;
        }

        if (PaymentAttempt::available()) {
            $attempts = PaymentAttempt::where('kind', 'checkout')->whereIn('status', PaymentAttempt::OPEN)->orderBy('id')->limit($limit)->get();
            foreach ($attempts as $attempt) {
                $out[$this->reconcileCheckout($attempt)]++;
            }
        }

        return $out;
    }

    public function reconcileLink(PaymentLink $link): string
    {
        $lock = Cache::lock($link->chargeLockKey(), 120);

        if (! $lock->get()) {
            return self::PENDING; // hay un cobro en curso ahora mismo
        }

        try {
            $link->refresh();

            if ($link->status !== PaymentLink::VERIFYING) {
                return $link->status === 'paid' ? self::CHARGED : self::NO_CHARGE;
            }

            $attempt = PaymentAttempt::available()
                ? PaymentAttempt::where('payment_link_id', $link->id)->whereIn('status', PaymentAttempt::OPEN)->latest('id')->first()
                : null;
            // Sin la tabla de intentos, updated_at es el momento en que quedó "verificando".
            $since = $attempt?->created_at ?? $link->updated_at;

            $charge = $this->find(
                fn (array $meta) => GatewayChargeService::metadataMatchesLink($meta, $link),
                (int) round(((float) $link->amount) * 100),
                (string) $link->buyer_email,
                $since,
                $attempt?->charge_id,
            );

            if ($charge) {
                $this->charges->applyCulqiCharge($charge);

                return self::CHARGED;
            }

            if ($since->gt(now()->subMinutes(self::RELEASE_AFTER_MINUTES))) {
                return self::PENDING;
            }

            $this->releaseLink($link, 'sin cargo en Culqi');

            return self::NO_CHARGE;
        } catch (\Throwable $e) {
            Log::warning('culqi.reconcile.link_unresolved', ['payment_link_id' => $link->id, 'message' => $e->getMessage()]);

            return self::PENDING;
        } finally {
            $lock->release();
        }
    }

    public function reconcileCheckout(PaymentAttempt $attempt): string
    {
        if ($attempt->created_at->gt(now()->subMinutes(self::IN_FLIGHT_MINUTES))) {
            return self::PENDING;
        }

        try {
            $charge = $this->find(
                fn (array $meta) => ($meta['attempt_id'] ?? null) === $attempt->attempt_id,
                (int) $attempt->amount_cents,
                (string) $attempt->buyer_email,
                $attempt->created_at,
                $attempt->charge_id,
            );

            if ($charge) {
                $this->charges->applyCulqiCharge($charge);
                PaymentAttempt::mark($attempt->attempt_id, PaymentAttempt::CHARGED, (string) $charge['id']);

                return self::CHARGED;
            }

            if ($attempt->created_at->gt(now()->subMinutes(self::RELEASE_AFTER_MINUTES))) {
                return self::PENDING;
            }

            PaymentAttempt::mark($attempt->attempt_id, PaymentAttempt::NO_CHARGE);

            return self::NO_CHARGE;
        } catch (\Throwable $e) {
            Log::warning('culqi.reconcile.checkout_unresolved', ['attempt_id' => $attempt->attempt_id, 'message' => $e->getMessage()]);

            return self::PENDING;
        }
    }

    /** No hubo cobro: el link vuelve a poder pagarse (si venció mientras tanto, se marca al abrirlo). */
    public function releaseLink(PaymentLink $link, string $why): bool
    {
        $released = PaymentLink::whereKey($link->id)->where('status', PaymentLink::VERIFYING)->update([
            'status' => 'pending', 'buyer_name' => null, 'buyer_email' => null, 'buyer_phone' => null,
        ]) === 1;

        if ($released) {
            PaymentAttempt::closeForLink($link->id, PaymentAttempt::NO_CHARGE);
            Log::warning('payment_link.verifying_released', ['payment_link_id' => $link->id, 'why' => $why, 'by' => auth()->id()]);
        }
        $link->refresh();

        return $released;
    }

    /**
     * Busca el cargo. Null SOLO si Culqi respondió y se revisó toda la ventana desde el intento; ante
     * cualquier duda lanza (y el llamador lo deja "verificando").
     *
     * Se lista sin filtros y se compara acá a propósito: un filtro mal interpretado devolvería una
     * lista vacía, que se leería como "no hubo cobro" y haría cobrar dos veces.
     *
     * @param  \Closure(array): bool  $matches
     * @return array<string, mixed>|null
     */
    private function find(\Closure $matches, int $cents, string $email, Carbon $since, ?string $knownId): ?array
    {
        if ($knownId) {
            $charge = $this->culqi->retrieveCharge($knownId);

            return PaymentService::isCollected($charge) ? $charge : null;
        }

        $from = $since->copy()->subMinutes(5)->getTimestamp();
        $after = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $rows = $this->culqi->listCharges($after, self::PAGE);

            foreach ($rows as $row) {
                if (self::seconds($row['creation_date'] ?? null) < $from) {
                    return null; // más viejo que el intento: ya se vio todo lo posible
                }

                $meta = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];

                // La lista no trajo nuestra metadata: se pide el cargo completo antes de descartarlo.
                if ($meta === [] && (int) ($row['amount'] ?? 0) === $cents) {
                    $row = $this->culqi->retrieveCharge((string) ($row['id'] ?? ''));
                    $meta = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];

                    if ($meta === [] && strcasecmp((string) ($row['email'] ?? ''), $email) === 0 && PaymentService::isCollected($row)) {
                        throw new \RuntimeException('Hay un cargo del mismo importe y correo sin metadata: '.$row['id']);
                    }
                }

                if ($matches($meta) && PaymentService::isCollected($row)) {
                    return $row;
                }
            }

            if (count($rows) < self::PAGE) {
                return null;
            }

            $next = (string) (end($rows)['id'] ?? '');
            if ($next === '' || $next === $after) {
                throw new \RuntimeException('La paginación de cargos no avanza.');
            }
            $after = $next;
        }

        throw new \RuntimeException('Demasiados cargos para revisar.');
    }

    /** creation_date viene en milisegundos (la documentación también muestra segundos). */
    private static function seconds(mixed $date): int
    {
        if (! is_numeric($date)) {
            throw new \RuntimeException('Cargo sin creation_date legible.');
        }

        return (int) ($date > 99999999999 ? $date / 1000 : $date);
    }
}
