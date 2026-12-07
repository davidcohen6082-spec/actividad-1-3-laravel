<?php

namespace App\Services\Pagos;

use RuntimeException;

/** Falla de comunicación con la pasarela (tiempo agotado, servicio caído). */
class PasarelaNoDisponibleException extends RuntimeException
{
}
