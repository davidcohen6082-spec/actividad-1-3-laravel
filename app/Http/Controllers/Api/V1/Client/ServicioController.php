<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Models\Reservacion;
use App\Models\Servicio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Servicios con cita y su disponibilidad (público: el visitante puede ver los horarios antes de iniciar sesión). */
class ServicioController extends Controller
{
    use RespuestasApi;

    public function index()
    {
        return $this->ok(
            Servicio::where('activo', true)->orderBy('nombre')
                ->get(['id', 'nombre', 'descripcion', 'duracion_minutos', 'cupo_por_horario'])
        );
    }

    /** GET servicios/{id}/disponibilidad?fecha=AAAA-MM-DD · horarios del día con su cupo. */
    public function disponibilidad(Request $request, $id)
    {
        $servicio = ctype_digit((string) $id) ? Servicio::where('activo', true)->find($id) : null;
        if (! $servicio) {
            return $this->error('El servicio solicitado no existe.', 404);
        }

        $datos = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'after:today', 'before_or_equal:+'.Reservacion::MAX_DIAS.' days'],
        ], [
            'fecha.required' => 'Indica la fecha a consultar (AAAA-MM-DD).',
            'fecha.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'fecha.after' => 'La fecha debe ser a partir de mañana.',
            'fecha.before_or_equal' => 'Solo se puede consultar con '.Reservacion::MAX_DIAS.' días de anticipación como máximo.',
        ]);

        if (! Reservacion::esDiaHabil(Carbon::parse($datos['fecha']))) {
            return response()->json(['message' => 'Los datos enviados no son válidos.', 'errors' => ['fecha' => ['Solo se atiende de lunes a viernes. Elige un día hábil.']]], 422);
        }

        return $this->ok([
            'servicio' => ['id' => $servicio->id, 'nombre' => $servicio->nombre],
            'fecha' => $datos['fecha'],
            'horarios' => Reservacion::disponibilidad($servicio, $datos['fecha']),
        ]);
    }
}
