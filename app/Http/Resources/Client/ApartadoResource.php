<?php

namespace App\Http\Resources\Client;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApartadoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $producto = $this->producto;

        return [
            'id' => $this->id,
            'usuario_id' => $this->usuario_id,
            'producto' => $this->whenLoaded('producto', fn () => [
                'id' => $producto->id,
                'nombre' => $producto->nombre,
                'precio' => (float) $producto->precio,
                'imagen_url' => $producto->imagen ? url($producto->imagen) : null,
            ]),
            'cantidad' => (int) $this->cantidad,
            'importe' => $this->whenLoaded('producto', fn () => round($this->cantidad * $producto->precio, 2)),
            'fecha_limite' => $this->fecha_limite?->toIso8601String(),
            'estado' => $this->estado,
            'vigente' => $this->esActivo(),
            'confirmable' => $this->estado === 'pendiente',
            'cancelable' => $this->esActivo(),
            'notas' => $this->notas,
            'creado_en' => $this->created_at?->toIso8601String(),
            'confirmado_en' => $this->confirmado_en?->toIso8601String(),
            'pago' => PagoResource::make($this->resource),
        ];
    }
}
