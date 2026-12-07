<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Actividad 5.9 · Servicio con cita que ofrece el banco de ropa. */
class Servicio extends Model
{
    protected $table = 'servicios';

    protected $fillable = ['nombre', 'descripcion', 'duracion_minutos', 'cupo_por_horario', 'activo'];

    protected $casts = ['activo' => 'boolean'];

    public function reservaciones()
    {
        return $this->hasMany(Reservacion::class);
    }
}
