<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PedidoRequest;
use App\Http\Resources\Client\PedidoResource;
use App\Models\CarritoItem;
use App\Models\Orden;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/client/pedidos · Actividad 5.9. Pedidos del cliente autenticado (previos al pago).
 *
 * El dueño SIEMPRE sale del token (auth:sanctum), nunca del cuerpo de la petición. Propiedad de datos:
 *  1) Scope Orden::propios(id)  -> las listas solo traen filas del usuario.
 *  2) Policy OrdenPolicy        -> ver / confirmar / cancelar un pedido concreto solo si es suyo (403 si no).
 *  3) GET pedidos/usuario/{id}  -> el {id} de la URL debe ser el del token; otro id responde 403.
 */
class PedidoController extends Controller
{
    use RespuestasApi;

    private function consulta()
    {
        return Orden::with(['detalles.producto' => fn ($q) => $q->withTrashed()]);
    }

    /** GET /pedidos · pedidos del usuario autenticado. */
    public function index(Request $request)
    {
        return $this->listado($request, $request->user()->id);
    }

    /** GET /pedidos/usuario/{id} · solo si {id} es el del usuario autenticado. */
    public function porUsuario(Request $request, $id)
    {
        abort_unless((int) $id === $request->user()->id, 403, 'No tienes autorización para consultar los pedidos de otro usuario.');

        return $this->listado($request, (int) $id);
    }

    private function listado(Request $request, int $usuarioId)
    {
        $request->validate(['estado' => ['nullable', 'in:'.implode(',', Orden::ESTADOS)]]);

        $pedidos = $this->consulta()
            ->propios($usuarioId)
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->query('estado')))
            ->orderByDesc('fecha')->orderByDesc('id')
            ->paginate($this->porPagina($request))
            ->withQueryString();

        return PedidoResource::collection($pedidos);
    }

    /** POST /pedidos · genera el pedido (precios y total salen de la base de datos; descuenta el stock). */
    public function store(PedidoRequest $request): JsonResponse
    {
        $usuario = $request->user();
        $items = collect($request->validated('items'))->values();

        $pedido = DB::transaction(function () use ($usuario, $items, $request) {
            $pedido = Orden::registrarPara($usuario, $items, $request->validated('observaciones'));

            // "Convertir selección en pedido": esos productos salen del carrito guardado del usuario.
            CarritoItem::whereIn('producto_id', $items->pluck('producto_id'))
                ->whereHas('carrito', fn ($q) => $q->where('usuario_id', $usuario->id))
                ->delete();

            return $pedido;
        });

        return $this->respuesta($pedido->id, 'Pedido generado correctamente.', 201);
    }

    public function show(Request $request, $id): JsonResponse|PedidoResource
    {
        $pedido = $this->buscar($id);
        if (! $pedido) {
            return $this->error('El pedido solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'view', $pedido, 'No tienes autorización para consultar un pedido que pertenece a otro usuario.');

        return new PedidoResource($pedido);
    }

    /** PATCH /pedidos/{id}/confirmar · confirmación previa al pago (pendiente → confirmada). */
    public function confirmar(Request $request, $id): JsonResponse
    {
        $pedido = $this->buscar($id);
        if (! $pedido) {
            return $this->error('El pedido solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'update', $pedido, 'No tienes autorización para confirmar un pedido que pertenece a otro usuario.');

        if ($pedido->estado !== 'pendiente') {
            return $this->error("Solo se puede confirmar un pedido pendiente (estado actual: {$pedido->estado}).", 409);
        }
        $pedido->confirmar();

        return $this->respuesta($pedido->id, 'Pedido confirmado. Quedó listo para el pago.');
    }

    /** DELETE /pedidos/{id} · cancela el pedido propio (devuelve el stock). */
    public function destroy(Request $request, $id): JsonResponse
    {
        $pedido = $this->buscar($id);
        if (! $pedido) {
            return $this->error('El pedido solicitado no existe.', 404);
        }
        $respuesta = Gate::forUser($request->user())->inspect('delete', $pedido);
        abort_unless($respuesta->allowed(), 403, $respuesta->message());

        $pedido->cancelar();

        return $this->respuesta($pedido->id, 'Pedido cancelado correctamente.');
    }

    private function buscar($id): ?Orden
    {
        return ctype_digit((string) $id) ? $this->consulta()->find($id) : null;
    }

    private function respuesta(int $id, string $mensaje, int $estado = 200): JsonResponse
    {
        return (new PedidoResource($this->consulta()->find($id)))
            ->additional(['message' => $mensaje])->response()->setStatusCode($estado);
    }
}
