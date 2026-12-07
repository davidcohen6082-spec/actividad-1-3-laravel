<?php

namespace App\Http\Resources\Client;

use App\Models\Pago;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** Transacción de pago (Actividad 5.10). Nunca incluye número de tarjeta ni CVV. */
class TransaccionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'usuario_id' => $this->usuario_id,
            'tipo_operacion' => $this->tipo_operacion,
            'pedido' => $this->whenLoaded('orden', fn () => [
                'id' => $this->orden->id, 'folio' => $this->orden->folio, 'estado' => $this->orden->estado,
            ]),
            'pedido_id' => $this->orden_id,
            'numero_transaccion' => $this->numero_transaccion,
            'metodo' => $this->metodo,
            'metodo_etiqueta' => Pago::METODOS[$this->metodo] ?? $this->metodo,
            'monto' => (float) $this->monto,
            'moneda' => $this->moneda,
            'estado' => $this->estado,
            'fecha' => $this->fecha_pago ? Carbon::parse($this->fecha_pago)->format('Y-m-d') : null,
            'hora' => $this->hora_pago ? substr((string) $this->hora_pago, 0, 8) : null,
            'pasarela' => $this->pasarela,
            'referencia' => $this->referencia_pasarela,
            'codigo_respuesta' => $this->codigo_respuesta,
            'mensaje' => $this->mensaje,
            'tarjeta' => $this->tarjeta_ultimos4 ? ['marca' => $this->tarjeta_marca, 'ultimos4' => $this->tarjeta_ultimos4] : null,
            'respuesta_pasarela' => $this->respuesta_pasarela,
            'creado_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
