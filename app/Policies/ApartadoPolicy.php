<?php

namespace App\Policies;

use App\Models\Apartado;
use App\Models\Usuario;

/** Actividad 5.9 · Solo el propietario puede consultar, modificar o cancelar su registro. */
class ApartadoPolicy
{
    public function view(Usuario $usuario, Apartado $registro): bool
    {
        return $registro->usuario_id === $usuario->id;
    }

    public function update(Usuario $usuario, Apartado $registro): bool
    {
        return $registro->usuario_id === $usuario->id;
    }

    public function delete(Usuario $usuario, Apartado $registro): bool
    {
        return $registro->usuario_id === $usuario->id;
    }
}
