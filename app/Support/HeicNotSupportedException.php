<?php

namespace App\Support;

use RuntimeException;

/** Se lanza cuando se sube un HEIC/HEIF (fotos de iPhone): los navegadores no lo muestran. */
class HeicNotSupportedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Las fotos HEIC/HEIF de iPhone no funcionan en la web. Expórtala a JPG (o PNG/WebP) y vuelve a subirla.');
    }
}
