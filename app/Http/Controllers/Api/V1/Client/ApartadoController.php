<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ApartadoRequest;
use App\Http\Resources\Client\ApartadoResource;
use App\Models\Apartado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * /api/v1/client/apartados · Actividad 5.9. Apartados del usuario autenticado.
 * Scope Apartado::propios + ApartadoPolicy (403 si el apartado es de otro usuario).
 * Los vencidos se marcan «expirado» (y devuelven su stock) antes de cada consulta.
 */
class ApartadoController extends Controller
{
    use RespuestasApi;

    private function consulta()
    {
        return Apartado::with('producto');
    }

    public function index(Request $request)
    {
        $request->validate(['estado' => ['nullable', 'in:'.implode(',', Apartado::ESTADOS)]]);
        Apartado::expirarVencidos($request->user()->id);

        $apartados = $this->consulta()
            ->propios($request->user()->id)
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->query('estado')))
            ->orderByDesc('id')
            ->paginate($this->porPagina($request, 20))
            ->withQueryString();

        return ApartadoResource::collection($apartados);
    }

    /** El dueño es el usuario del token. La fecha límite se toma al final del día elegido. */
    public function store(ApartadoRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $apartado = Apartado::crearPara(
            $request->user(),
            (int) $datos['producto_id'],
            (int) $datos['cantidad'],
            Carbon::parse($datos['fecha_limite'])->endOfDay(),
            $datos['notas'] ?? null,
        );

        return $this->respuesta($apartado->id, 'Apartado creado correctamente.', 201);
    }

    public function show(Request $request, $id): JsonResponse|ApartadoResource
    {
        Apartado::expirarVencidos($request->user()->id);
        $apartado = $this->buscar($id);
        if (! $apartado) {
            return $this->error('El apartado solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'view', $apartado, 'No tienes autorización para consultar un apartado que pertenece a otro usuario.');

        return new ApartadoResource($apartado);
    }

    /** PATCH /apartados/{id}/confirmar · pendiente → confirmado. */
    public function confirmar(Request $request, $id): JsonResponse
    {
        Apartado::expirarVencidos($request->user()->id);
        $apartado = $this->buscar($id);
        if (! $apartado) {
            return $this->error('El apartado solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'update', $apartado, 'No tienes autorización para confirmar un apartado que pertenece a otro usuario.');

        if ($apartado->estado !== 'pendiente') {
            return $this->error("Solo se puede confirmar un apartado pendiente (estado actual: {$apartado->estado}).", 409);
        }
        $apartado->confirmar();

        return $this->respuesta($apartado->id, 'Apartado confirmado correctamente.');
    }

    /** DELETE /apartados/{id} · cancela un apartado activo y devuelve el stock. */
    public function destroy(Request $request, $id): JsonResponse
    {
        Apartado::expirarVencidos($request->user()->id);
        $apartado = $this->buscar($id);
        if (! $apartado) {
            return $this->error('El apartado solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'delete', $apartado, 'No tienes autorización para cancelar un apartado que pertenece a otro usuario.');

        if (! $apartado->esActivo()) {
            return $this->error("Este apartado ya no se puede cancelar (estado actual: {$apartado->estado}).", 409);
        }
        $apartado->cancelar();

        return $this->respuesta($apartado->id, 'Apartado cancelado correctamente.');
    }

    private function buscar($id): ?Apartado
    {
        return ctype_digit((string) $id) ? $this->consulta()->find($id) : null;
    }

    private function respuesta(int $id, string $mensaje, int $estado = 200): JsonResponse
    {
        return (new ApartadoResource($this->consulta()->find($id)))
            ->additional(['message' => $mensaje])->response()->setStatusCode($estado);
    }
}
