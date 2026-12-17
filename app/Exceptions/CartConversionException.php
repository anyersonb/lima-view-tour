<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * No se puede convertir un carrito abandonado en reserva (ya convertido, tour que no existe...).
 * El mensaje está pensado para mostrarse tal cual al operador en el panel.
 */
class CartConversionException extends RuntimeException {}
