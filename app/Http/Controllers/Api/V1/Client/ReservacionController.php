<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ReservacionRequest;
use App\Http\Resources\Client\ReservacionResource;
use App\Models\Reservacion;
use App\Models\Servicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/client/reservaciones · Actividad 5.9. Reservaciones del usuario autenticado. */
class ReservacionController extends Controller
{
    use RespuestasApi;

    private function consulta()
    {
        return Reservacion::with('servicio');
    }

    public function index(Request $request)
    {
        $request->validate(['estado' => ['nullable', 'in:'.implode(',', Reservacion::ESTADOS)]]);

        $reservaciones = $this->consulta()
            ->propios($request->user()->id)
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->query('estado')))
            ->orderByDesc('fecha')->orderByDesc('hora')
            ->paginate($this->porPagina($request, 20))
            ->withQueryString();

        return ReservacionResource::collection($reservaciones);
    }

    public function store(ReservacionRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $reservacion = Reservacion::crearPara(
            $request->user(),
            Servicio::findOrFail($datos['servicio_id']),
            $datos['fecha'],
            $datos['hora'],
            $datos['observaciones'] ?? null,
        );

        return $this->respuesta($reservacion->id, 'Reservación confirmada correctamente.', 201);
    }

    public function show(Request $request, $id): JsonResponse|ReservacionResource
    {
        $reservacion = $this->buscar($id);
        if (! $reservacion) {
            return $this->error('La reservación solicitada no existe.', 404);
        }
        $this->permitirSobre($request, 'view', $reservacion, 'No tienes autorización para consultar una reservación que pertenece a otro usuario.');

        return new ReservacionResource($reservacion);
    }

    /** DELETE /reservaciones/{id} · cancela una reservación confirmada que aún no llega. */
    public function destroy(Request $request, $id): JsonResponse
    {
        $reservacion = $this->buscar($id);
        if (! $reservacion) {
            return $this->error('La reservación solicitada no existe.', 404);
        }
        $this->permitirSobre($request, 'delete', $reservacion, 'No tienes autorización para cancelar una reservación que pertenece a otro usuario.');

        if (! $reservacion->esCancelable()) {
            return $this->error("Esta reservación ya no se puede cancelar (estado actual: {$reservacion->estado}).", 409);
        }
        $reservacion->cancelar();

        return $this->respuesta($reservacion->id, 'Reservación cancelada correctamente.');
    }

    private function buscar($id): ?Reservacion
    {
        return ctype_digit((string) $id) ? $this->consulta()->find($id) : null;
    }

    private function respuesta(int $id, string $mensaje, int $estado = 200): JsonResponse
    {
        return (new ReservacionResource($this->consulta()->find($id)))
            ->additional(['message' => $mensaje])->response()->setStatusCode($estado);
    }
}
