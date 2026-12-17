<?php

namespace App\Models;

use App\Services\CulqiReconciliationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Un intento de cobro con tarjeta (Culqi). Se guarda ANTES de mandar el cargo: si la respuesta se
 * pierde, esta fila y metadata.attempt_id permiten averiguar si hubo cobro o no.
 */
class PaymentAttempt extends Model
{
    public const STARTED = 'started';

    public const UNCERTAIN = 'uncertain';

    public const CHARGED = 'charged';

    public const DECLINED = 'declined';

    /**
     * Culqi respondió REVIEW: NO hay cargo, falta que el cliente se autentique con su banco (3DS).
     * No es un rechazo ni está "abierto" (no hay nada que buscar en Culqi): solo se reanuda con el
     * mismo token, el mismo importe y la misma sesión (ver CulqiThreeDS). 12 caracteres = ancho de la columna.
     */
    public const AWAITING_3DS = 'awaiting_3ds';

    /** Nunca se mandó a cobrar. */
    public const NO_CHARGE = 'no_charge';

    /** Una persona dijo que no se cobró y reactivó el link. Se sigue buscando por si el cargo aparece. */
    public const RELEASED = 'released';

    /** Todavía no se sabe si hubo cobro. */
    public const OPEN = [self::STARTED, self::UNCERTAIN];

    private static bool $hasTable = false;

    protected $guarded = ['id'];

    protected $casts = [
        'amount_cents' => 'integer',
        'payload' => 'array',
        'resolved_at' => 'datetime',
    ];

    /** ¿Ya corrió la migración? Sin la tabla el cobro sigue funcionando, solo que sin este registro. */
    public static function available(): bool
    {
        // Solo `true` se recuerda: la tabla puede aparecer con el código ya corriendo.
        return self::$hasTable = self::$hasTable || Schema::hasTable('payment_attempts');
    }

    public static function flushAvailability(): void
    {
        self::$hasTable = false;
    }

    public static function newId(): string
    {
        return 'PAGO-'.strtoupper(Str::random(12));
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    public static function open(string $attemptId, array $attrs): ?self
    {
        return self::available()
            ? self::create(array_merge($attrs, ['attempt_id' => $attemptId, 'status' => self::STARTED]))
            : null;
    }

    public static function findByAttemptId(?string $attemptId): ?self
    {
        return $attemptId && self::available() ? self::where('attempt_id', $attemptId)->first() : null;
    }

    /**
     * Intentos que todavía se buscan en Culqi: los de un link sin resolver, siempre; los liberados a
     * mano y las compras de la web, durante SEARCH_DAYS (después los sigue cerrando el webhook).
     */
    public function scopeReconcilable(Builder $q): void
    {
        $recent = now()->subDays(CulqiReconciliationService::SEARCH_DAYS);

        $q->where(fn ($w) => $w
            ->where(fn ($x) => $x->where('kind', 'link')->whereIn('status', self::OPEN))
            ->orWhere(fn ($x) => $x->whereIn('status', [...self::OPEN, self::RELEASED])->where('created_at', '>', $recent)));
    }

    /** El link se reactivó a mano: sus intentos abiertos pasan a "liberados" (no se borran). */
    public static function releaseForLink(int $linkId): void
    {
        if (self::available()) {
            self::where('payment_link_id', $linkId)->whereIn('status', self::OPEN)->pluck('attempt_id')
                ->each(fn (string $id) => self::mark($id, self::RELEASED));
        }
    }

    /**
     * El cargo volvió con REVIEW: el intento espera la autenticación 3DS. Guarda (solo hashes) a qué
     * token, dispositivo y sesión pertenece. Devuelve false si no se pudo dejar constancia.
     *
     * @param  array{token_hash: string, session_hash: string, device_id: ?string}  $meta
     */
    public static function awaitThreeDs(string $attemptId, array $meta): bool
    {
        $attempt = self::findByAttemptId($attemptId);

        if (! $attempt || $attempt->status !== self::STARTED) {
            return false;
        }

        return $attempt->forceFill([
            'status' => self::AWAITING_3DS,
            'payload' => array_merge($attempt->payload ?? [], ['threeds' => $meta + ['requested_at' => now()->toIso8601String()]]),
            'resolved_at' => null,
        ])->save();
    }

    /** El cliente no completó el 3DS (o empezó otro intento): ya no se puede reanudar. No hubo cargo. */
    public static function abandonAwaiting(string $attemptId, string $reason): void
    {
        if (self::available()) {
            self::where('attempt_id', $attemptId)->where('status', self::AWAITING_3DS)->update([
                'status' => self::NO_CHARGE, 'last_error' => mb_substr($reason, 0, 1000), 'resolved_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** Un solo envío puede reanudar el intento: pasa de "esperando 3DS" a "started" de forma atómica. */
    public static function resumeFromThreeDs(string $attemptId): bool
    {
        return self::available()
            && self::where('attempt_id', $attemptId)->where('status', self::AWAITING_3DS)->update(['status' => self::STARTED, 'updated_at' => now()]) === 1;
    }

    /**
     * Hay una petición cobrando ahora mismo. Cuenta desde updated_at: con 3DS el cargo sale minutos
     * después de crear el intento (resumeFromThreeDs lo actualiza).
     */
    public function inFlight(): bool
    {
        return $this->status === self::STARTED
            && (bool) ($this->updated_at ?? $this->created_at)?->gt(now()->subMinutes(CulqiReconciliationService::IN_FLIGHT_MINUTES));
    }

    /** Cambia el estado del intento. Nunca lanza: es un registro, no debe tumbar un cobro ya hecho. */
    public static function mark(?string $attemptId, string $status, ?string $chargeId = null, ?string $error = null): void
    {
        try {
            if (! $attemptId || ! self::available()) {
                return;
            }

            self::where('attempt_id', $attemptId)->update(array_filter([
                'status' => $status,
                'charge_id' => $chargeId,
                'last_error' => $error !== null ? mb_substr($error, 0, 1000) : null,
                'resolved_at' => in_array($status, [...self::OPEN, self::AWAITING_3DS], true) ? null : now(),
                'updated_at' => now(),
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('payment_attempt.mark_failed', [
                'attempt_id' => $attemptId, 'status' => $status, 'charge_id' => $chargeId, 'message' => $e->getMessage(),
            ]);
        }
    }
}
