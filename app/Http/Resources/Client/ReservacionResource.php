<?php

namespace App\Http\Resources\Client;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReservacionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'usuario_id' => $this->usuario_id,
            'codigo' => $this->codigo,
            'servicio' => $this->whenLoaded('servicio', fn () => [
                'id' => $this->servicio->id,
                'nombre' => $this->servicio->nombre,
                'duracion_minutos' => $this->servicio->duracion_minutos,
            ]),
            'fecha' => $this->fecha?->format('Y-m-d'),
            'hora' => $this->hora,
            'estado' => $this->estado,
            'cancelable' => $this->esCancelable(),
            'observaciones' => $this->observaciones,
            'creado_en' => $this->created_at?->toIso8601String(),
            'pago' => PagoResource::make($this->resource),
        ];
    }
}
