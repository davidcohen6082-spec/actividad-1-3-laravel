<?php

namespace App\Http\Resources\Client;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Perfil del cliente. Whitelist explícita: password_hash, social_id,
 * rol_id, deleted_at y demás columnas internas nunca salen en la API.
 */
class ClienteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'email' => $this->email,
            'rol' => $this->whenLoaded('rol', fn () => $this->rol?->nombre),
            // Avatar: URL de Cloudinary/Google (https) o ruta local; la miniatura usa una transformación dinámica de Cloudinary.
            'foto_url' => $this->foto ? (str_starts_with($this->foto, 'http') ? $this->foto : url($this->foto)) : null,
            'foto_miniatura_url' => $this->foto && str_contains($this->foto, 'res.cloudinary.com') ? \App\Services\Integraciones\Cloudinary::transformar($this->foto) : null,
            'proveedor_social' => $this->proveedor_social,
            'registrado_en' => $this->fecha_registro ? \Illuminate\Support\Carbon::parse($this->fecha_registro)->toIso8601String() : null,
        ];
    }
}
