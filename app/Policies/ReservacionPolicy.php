<?php

namespace App\Policies;

use App\Models\Reservacion;
use App\Models\Usuario;

/** Actividad 5.9 · Solo el propietario puede consultar, modificar o cancelar su registro. */
class ReservacionPolicy
{
    public function view(Usuario $usuario, Reservacion $registro): bool
    {
        return $registro->usuario_id === $usuario->id;
    }

    public function update(Usuario $usuario, Reservacion $registro): bool
    {
        return $registro->usuario_id === $usuario->id;
    }

    public function delete(Usuario $usuario, Reservacion $registro): bool
    {
        return $registro->usuario_id === $usuario->id;
    }
}
