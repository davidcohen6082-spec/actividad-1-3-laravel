<?php

namespace App\Http\Resources\Client;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Datos reservados para la futura integración de pagos (5.9: aún no se cobra nada).
 * Los usan pedidos, apartados y reservaciones: método, estado, fecha, referencia bancaria y confirmación.
 */
class PagoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'metodo' => $this->metodo_pago,
            'estado' => $this->estado_pago,
            'fecha' => $this->fecha_pago ? Carbon::parse($this->fecha_pago)->toIso8601String() : null,
            'referencia_bancaria' => $this->referencia_bancaria,
            'confirmacion_transaccion' => $this->confirmacion_transaccion,
        ];
    }
}
