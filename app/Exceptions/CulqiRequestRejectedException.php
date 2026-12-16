<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Culqi rechazó la petición (4xx que no es de la tarjeta: llaves, parámetros, límite de uso) o la
 * petición nunca salió (no se pudo conectar). CERTEZA de que no hubo cargo: se puede reintentar.
 */
class CulqiRequestRejectedException extends RuntimeException {}
