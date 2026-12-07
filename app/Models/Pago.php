<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Transacción de pago (Actividad 5.10). */
class Pago extends Model
{
    public const ESTADOS = ['pendiente', 'procesando', 'aprobado', 'rechazado', 'cancelado', 'reembolsado'];
    public const METODOS = ['tarjeta' => 'Tarjeta', 'paypal' => 'PayPal', 'transferencia' => 'Transferencia'];

    protected $table = 'pagos';

    // Los campos sensibles (usuario, monto, estado, transacción) los asigna SIEMPRE el servidor.
    protected $guarded = [];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'respuesta_pasarela' => 'array'];
    }

    public function scopePropios(Builder $consulta, int $usuarioId): Builder
    {
        return $consulta->where('usuario_id', $usuarioId);
    }

    public function usuario() { return $this->belongsTo(Usuario::class); }
    public function orden() { return $this->belongsTo(Orden::class); }
}
