<?php

namespace App\Policies;

use App\Models\Orden;
use App\Models\Pago;
use App\Models\Usuario;
use Illuminate\Auth\Access\Response;

/** Actividad 5.10 · Control de permisos del pago. */
class PagoPolicy
{
    /** Consultar una transacción: solo su propietario. */
    public function view(Usuario $usuario, Pago $pago): bool
    {
        return $pago->usuario_id === $usuario->id;
    }

    /** Pagar un pedido: debe ser del usuario y estar pendiente de pago. */
    public function pagar(Usuario $usuario, Orden $pedido): Response
    {
        if ($pedido->usuario_id !== $usuario->id) {
            return Response::deny('No tienes autorización para pagar un pedido que pertenece a otro usuario.');
        }

        return Response::allow();
    }
}
