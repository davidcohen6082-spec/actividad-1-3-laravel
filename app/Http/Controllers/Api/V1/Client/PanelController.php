<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Models\Apartado;
use App\Models\Orden;
use App\Models\Pago;
use App\Models\Reservacion;
use Illuminate\Http\Request;

/** GET /api/v1/client/panel · resumen de operaciones del usuario autenticado (5.9). */
class PanelController extends Controller
{
    use RespuestasApi;

    public function resumen(Request $request)
    {
        $usuario = $request->user();
        Apartado::expirarVencidos($usuario->id);

        $pedidos = Orden::propios($usuario->id)->selectRaw('estado, count(*) as total, sum(total) as monto')->groupBy('estado')->get()->keyBy('estado');
        $apartados = Apartado::propios($usuario->id)->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $proximas = Reservacion::propios($usuario->id)->where('estado', 'confirmada')->whereDate('fecha', '>=', now()->toDateString());
        $ultimo = Orden::propios($usuario->id)->latest('fecha')->latest('id')->first();

        return $this->ok([
            'usuario' => ['id' => $usuario->id, 'nombre' => $usuario->nombre, 'email' => $usuario->email],
            'pedidos' => [
                'total' => (int) $pedidos->sum('total'),
                'pendientes' => (int) ($pedidos['pendiente']->total ?? 0),
                'confirmados' => (int) ($pedidos['confirmada']->total ?? 0),
                'pagados' => (int) (($pedidos['pagada']->total ?? 0) + ($pedidos['en_preparacion']->total ?? 0) + ($pedidos['enviada']->total ?? 0)),
                'completados' => (int) ($pedidos['completada']->total ?? 0),
                'cancelados' => (int) ($pedidos['cancelada']->total ?? 0),
                'ultimo' => $ultimo ? ['id' => $ultimo->id, 'folio' => $ultimo->folio, 'estado' => $ultimo->estado, 'total' => (float) $ultimo->total] : null,
            ],
            'pagos' => [
                'aprobados' => (int) Pago::propios($usuario->id)->where('estado', 'aprobado')->count(),
                'monto_pagado' => round((float) Pago::propios($usuario->id)->where('estado', 'aprobado')->sum('monto'), 2),
                'rechazados' => (int) Pago::propios($usuario->id)->where('estado', 'rechazado')->count(),
            ],
            'apartados' => [
                'activos' => (int) (($apartados['pendiente'] ?? 0) + ($apartados['confirmado'] ?? 0)),
                'pendientes' => (int) ($apartados['pendiente'] ?? 0),
                'confirmados' => (int) ($apartados['confirmado'] ?? 0),
                'expirados' => (int) ($apartados['expirado'] ?? 0),
                'cancelados' => (int) ($apartados['cancelado'] ?? 0),
            ],
            'reservaciones' => [
                'proximas' => (int) (clone $proximas)->count(),
                'siguiente' => ($siguiente = (clone $proximas)->with('servicio')->orderBy('fecha')->orderBy('hora')->first())
                    ? ['id' => $siguiente->id, 'servicio' => $siguiente->servicio->nombre, 'fecha' => $siguiente->fecha->format('Y-m-d'), 'hora' => $siguiente->hora, 'codigo' => $siguiente->codigo]
                    : null,
            ],
        ]);
    }
}
