<?php

namespace App\Http\Resources\Client;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** Pedido del cliente: encabezado (folio, usuario, fecha, estado, total, observaciones) + detalle + pago (futuro). */
class PedidoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'folio' => $this->folio,
            'usuario_id' => $this->usuario_id,
            'estado' => $this->estado,
            'cancelable' => $this->esCancelable(),
            'confirmable' => $this->estado === 'pendiente',
            'pagable' => $this->esPagable(),
            'total' => (float) $this->total,
            'observaciones' => $this->notas,
            'fecha' => $this->fecha ? Carbon::parse($this->fecha)->toIso8601String() : null,
            'confirmado_en' => $this->confirmado_en ? Carbon::parse($this->confirmado_en)->toIso8601String() : null,
            'items' => $this->whenLoaded('detalles', fn () => $this->detalles->map(fn ($d) => [
                'producto' => ['id' => $d->producto_id, 'nombre' => $d->producto?->nombre, 'imagen_url' => $d->producto?->imagen ? url($d->producto->imagen) : null],
                'cantidad' => (int) $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
                'importe' => round($d->cantidad * $d->precio_unitario, 2),
            ])->values()),
            'pago' => PagoResource::make($this->resource),
        ];
    }
}
