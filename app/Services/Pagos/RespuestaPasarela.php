<?php

namespace App\Services\Pagos;

/** Respuesta normalizada de la pasarela. `cruda` es el JSON recibido (sin número de tarjeta ni CVV). */
final class RespuestaPasarela
{
    public function __construct(
        public readonly bool $aprobado,
        public readonly string $codigo,
        public readonly string $mensaje,
        public readonly string $idTransaccion,
        public readonly ?string $referencia,
        public readonly array $cruda,
    ) {
    }
}
