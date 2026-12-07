<?php

namespace App\Services\Pagos;

/** Contrato que cumple cualquier pasarela. Solo la API REST (nunca el cliente) usa esta clase. */
interface PasarelaPago
{
    public function nombre(): string;

    /**
     * Envía la solicitud de cobro.
     *
     * @param  array{monto_centavos:int, moneda:string, metodo:string, descripcion:string, clave_idempotencia:string, metadata:array, tarjeta?:array, cuenta?:string}  $solicitud
     * @throws PasarelaNoDisponibleException si no hay comunicación con la pasarela
     */
    public function cobrar(array $solicitud): RespuestaPasarela;
}
