<?php

namespace App\Services;

use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Busca en Culqi los cobros cuya respuesta se perdió.
 *
 * Regla principal: solo un cargo ENCONTRADO y confirmado cierra el caso. No encontrarlo nunca prueba
 * que no se cobró (la lista de Culqi no viene por fecha y su paginación repite filas), así que el
 * link sigue "verificando", se avisa UNA vez al admin y una persona decide desde el panel.
 *
 * Se trabaja por INTENTO y no por link: un link liberado a mano puede volver a cobrarse, y si luego
 * aparece el primer cargo hay que registrarlo (o avisar que está duplicado).
 *
 * La disparan el cron (payments:reconcile-culqi), la propia página del link y el botón del panel.
 */
class CulqiReconciliationService
{
    public const CHARGED = 'charged';

    public const PENDING = 'pending';

    /** Antes de esto la petición de cobro puede seguir viva (timeout 40 s + margen). */
    public const IN_FLIGHT_MINUTES = 3;

    /** Pasado esto sin encontrar el cargo, se le pide al admin que lo mire en CulqiPanel. */
    public const ALERT_AFTER_MINUTES = 15;

    /** Un intento liberado (o una compra de la web) se sigue buscando estos días; después, solo por webhook. */
    public const SEARCH_DAYS = 7;

    private const PAGE = 100;

    private const MAX_PAGES = 5;

    public function __construct(
        private readonly PaymentService $culqi,
        private readonly GatewayChargeService $charges,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * @return array{charged: int, pending: int}
     */
    public function reconcileAll(int $limit = 50): array
    {
        $out = [self::CHARGED => 0, self::PENDING => 0];

        if (PaymentAttempt::available()) {
            $attempts = PaymentAttempt::reconcilable()->latest('id')->limit(500)->get()
                // Los de más de un día se miran una vez por hora, no cada 5 minutos.
                ->filter(fn (PaymentAttempt $a) => $a->created_at->gt(now()->subDay()) || Cache::add('culqi-reconcile-old:'.$a->id, 1, now()->addMinutes(55)))
                ->take($limit);

            foreach ($attempts as $attempt) {
                $out[$this->reconcileAttempt($attempt)]++;
            }
        }

        foreach (PaymentLink::where('status', PaymentLink::VERIFYING)->latest('id')->limit($limit)->get() as $link) {
            if (! $this->hasOpenAttempt($link)) {
                $out[$this->reconcileLinkWithoutAttempt($link)]++;
            }
        }

        return $out;
    }

    /** Busca los cobros pendientes de ESTE link. */
    public function reconcileLink(PaymentLink $link): string
    {
        $result = self::PENDING;

        $attempts = PaymentAttempt::available()
            ? PaymentAttempt::reconcilable()->where('payment_link_id', $link->id)->latest('id')->get()
            : collect();

        foreach ($attempts as $attempt) {
            if ($this->reconcileAttempt($attempt) === self::CHARGED) {
                $result = self::CHARGED;
            }
        }

        $link->refresh();

        if ($link->status === PaymentLink::VERIFYING && ! $this->hasOpenAttempt($link)) {
            $result = $this->reconcileLinkWithoutAttempt($link);
            $link->refresh();
        }

        return $result;
    }

    public function reconcileAttempt(PaymentAttempt $attempt): string
    {
        $link = $attempt->kind === 'link' ? PaymentLink::find($attempt->payment_link_id) : null;

        // La compra de la web no tiene candado: se espera a que su petición termine.
        if (! $link && ($attempt->inFlight() || $attempt->created_at->gt(now()->subMinutes(self::IN_FLIGHT_MINUTES)))) {
            return self::PENDING;
        }

        return $this->locked($link, function () use ($attempt, $link) {
            $attempt->refresh();

            if ($attempt->status === PaymentAttempt::CHARGED) {
                return self::CHARGED;
            }

            return $this->resolve(
                fn (array $meta) => ($meta['attempt_id'] ?? null) === $attempt->attempt_id,
                (string) $attempt->buyer_email,
                $attempt->created_at,
                $attempt->charge_id,
                // Ya liberado por una persona: se sigue buscando, sin volver a molestarla.
                fn (string $hint) => $attempt->status === PaymentAttempt::RELEASED ? null : $this->alertNotFound($attempt, $link?->refresh(), $hint),
            );
        });
    }

    /** Link "verificando" sin fila de intento (tabla sin migrar todavía): se reconoce por su metadata. */
    private function reconcileLinkWithoutAttempt(PaymentLink $link): string
    {
        return $this->locked($link, function () use ($link) {
            $link->refresh();

            if ($link->status !== PaymentLink::VERIFYING) {
                return $link->status === 'paid' ? self::CHARGED : self::PENDING;
            }

            return $this->resolve(
                fn (array $meta) => GatewayChargeService::metadataMatchesLink($meta, $link),
                (string) $link->buyer_email,
                // updated_at se mueve con cualquier edición; created_at seguro es anterior al cobro.
                $link->created_at,
                null,
                fn (string $hint) => $this->alertNotFound(null, $link, $hint),
            );
        });
    }

    /**
     * Una persona revisó CulqiPanel y confirma que no se cobró: el link vuelve a poder pagarse. Los
     * datos del comprador y el intento se conservan: si el cargo aparece después, se registra igual.
     */
    public function releaseLink(PaymentLink $link, string $why): bool
    {
        $released = PaymentLink::whereKey($link->id)->where('status', PaymentLink::VERIFYING)->update(['status' => 'pending']) === 1;

        if ($released) {
            PaymentAttempt::releaseForLink($link->id);
            Log::warning('payment_link.verifying_released', ['payment_link_id' => $link->id, 'why' => $why, 'by' => auth()->id()]);
        }
        $link->refresh();

        return $released;
    }

    private function locked(?PaymentLink $link, \Closure $work): string
    {
        $lock = $link ? Cache::lock($link->chargeLockKey(), 120) : null;

        if ($lock && ! $lock->get()) {
            return self::PENDING; // hay un cobro en curso ahora mismo
        }

        try {
            return $work();
        } finally {
            $lock?->release();
        }
    }

    /** @param  \Closure(array): bool  $matches */
    private function resolve(\Closure $matches, string $email, Carbon $since, ?string $knownId, \Closure $notFound): string
    {
        $hint = '';

        try {
            [$charge, $hint] = $this->find($matches, $email, $since, $knownId);

            if ($charge) {
                $this->charges->applyCulqiCharge($charge);

                return self::CHARGED;
            }
        } catch (\Throwable $e) {
            Log::warning('culqi.reconcile.unresolved', ['message' => $e->getMessage()]);
            $hint = 'Culqi no respondió bien a la búsqueda.';
        }

        $notFound($hint);

        return self::PENDING;
    }

    /**
     * Primero por correo y fecha; si no sale, solo por fecha. Se compara por nuestra metadata, sin
     * confiar en el orden, y el cargo se vuelve a pedir por su id antes de darlo por bueno.
     *
     * @param  \Closure(array): bool  $matches
     * @return array{0: array<string, mixed>|null, 1: string} cargo cobrado (o null) y una pista para el aviso
     */
    private function find(\Closure $matches, string $email, Carbon $since, ?string $knownId): array
    {
        if ($knownId) {
            $charge = $this->culqi->retrieveCharge($knownId);

            return PaymentService::isCollected($charge) ? [$charge, ''] : [null, self::notCollectedHint($knownId)];
        }

        // Milisegundos, con 10 min de holgura por diferencias de reloj.
        $window = ['creation_date_from' => ($since->getTimestamp() - 600) * 1000];
        $hint = '';

        foreach (array_filter([$email !== '' ? $window + ['email' => $email] : null, $window]) as $filters) {
            foreach ($this->candidates($filters, $matches) as $id) {
                $charge = $this->culqi->retrieveCharge($id);

                if ($matches(self::metadata($charge)) && PaymentService::isCollected($charge)) {
                    return [$charge, ''];
                }
                $hint = self::notCollectedHint($id);
            }
        }

        return [null, $hint];
    }

    /**
     * Ids de los cargos con nuestra metadata. `after` puede repetir filas: se descartan por id y se
     * deja de pedir cuando una página no trae nada nuevo.
     *
     * @return list<string>
     */
    private function candidates(array $filters, \Closure $matches): array
    {
        $seen = [];
        $found = [];
        $after = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $rows = $this->culqi->listCharges($filters, $after, self::PAGE);
            $new = 0;

            foreach ($rows as $row) {
                $id = (string) ($row['id'] ?? '');

                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $new++;

                if ($matches(self::metadata($row))) {
                    $found[] = $id;
                }
            }

            if ($found !== [] || $new === 0 || count($rows) < self::PAGE) {
                break;
            }
            $after = (string) (end($rows)['id'] ?? '');
        }

        return $found;
    }

    private static function metadata(array $charge): array
    {
        return is_array($charge['metadata'] ?? null) ? $charge['metadata'] : [];
    }

    private static function notCollectedHint(string $chargeId): string
    {
        return "Pista: en Culqi está el cobro {$chargeId}, pero figura como rechazado, en revisión o devuelto. Compruébalo ahí.";
    }

    private function hasOpenAttempt(PaymentLink $link): bool
    {
        return PaymentAttempt::available()
            && PaymentAttempt::where('payment_link_id', $link->id)->whereIn('status', PaymentAttempt::OPEN)->exists();
    }

    private function alertNotFound(?PaymentAttempt $attempt, ?PaymentLink $link, string $hint): void
    {
        $since = $attempt?->created_at ?? $link->updated_at;

        if ($since->gt(now()->subMinutes(self::ALERT_AFTER_MINUTES)) || ($link && $link->status !== PaymentLink::VERIFYING)) {
            return;
        }

        $this->alerts->chargeNotFound($attempt, $link, $since, $hint);
    }
}
