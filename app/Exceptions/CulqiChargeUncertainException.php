<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * No se sabe si Culqi cobró: timeout, corte de red, 5xx o respuesta ilegible DESPUÉS de mandar el
 * cargo. Nunca se le puede decir al comprador "no se te ha cobrado" ni dejarlo reintentar: hay que
 * conciliar primero (CulqiReconciliationService).
 */
class CulqiChargeUncertainException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $chargeId = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
