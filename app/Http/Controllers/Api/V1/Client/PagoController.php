<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Exceptions\ConflictoNegocioException;
use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PagoRequest;
use App\Http\Resources\Client\TransaccionResource;
use App\Models\Orden;
use App\Models\Pago;
use App\Services\Pagos\PasarelaNoDisponibleException;
use App\Services\Pagos\PasarelaPago;
use App\Services\Pagos\PasarelaSimulada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/client/pagos · Actividad 5.10. Arquitectura: Cliente -> API REST -> Pasarela.
 * El cliente NUNCA habla con la pasarela: aquí se valida, se cobra, se registra y se actualiza el pedido.
 *
 *  - El usuario sale del token; el monto lo calcula el servidor (el pedido); el estado y el número de
 *    transacción los fija la pasarela. Enviarlos en la petición responde 422.
 *  - clave_idempotencia evita cobrar dos veces la misma solicitud (409 "Transacción duplicada").
 */
class PagoController extends Controller
{
    use RespuestasApi;

    public function __construct(private PasarelaPago $pasarela)
    {
    }

    private function consulta()
    {
        return Pago::with('orden');
    }

    /** GET /pagos · historial del usuario autenticado. */
    public function index(Request $request)
    {
        return $this->listado($request, $request->user()->id);
    }

    /** GET /pagos/usuario/{id} · solo si {id} es el del usuario autenticado. */
    public function porUsuario(Request $request, $id)
    {
        abort_unless((int) $id === $request->user()->id, 403, 'No tienes autorización para consultar los pagos de otro usuario.');

        return $this->listado($request, (int) $id);
    }

    private function listado(Request $request, int $usuarioId)
    {
        $request->validate(['estado' => ['nullable', 'in:'.implode(',', Pago::ESTADOS)]]);

        $pagos = $this->consulta()->propios($usuarioId)
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->query('estado')))
            ->orderByDesc('id')
            ->paginate($this->porPagina($request))->withQueryString();

        return TransaccionResource::collection($pagos);
    }

    /** GET /pagos/{id} */
    public function show(Request $request, $id)
    {
        $pago = ctype_digit((string) $id) ? $this->consulta()->find($id) : null;
        if (! $pago) {
            return $this->error('El pago solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'view', $pago, 'No tienes autorización para consultar un pago que pertenece a otro usuario.');

        return new TransaccionResource($pago);
    }

    /** POST /pagos · paga un pedido. */
    public function store(PagoRequest $request): JsonResponse
    {
        $usuario = $request->user();
        $datos = $request->validated();

        // 1) El pedido existe y es del usuario autenticado.
        $pedido = Orden::find($datos['pedido_id']);
        if (! $pedido) {
            return $this->error('El pedido solicitado no existe.', 404);
        }
        $permiso = Gate::forUser($usuario)->inspect('pagar', $pedido);
        abort_unless($permiso->allowed(), 403, $permiso->message());

        // 2) Solicitud repetida (mismo envío dos veces / doble clic).
        if (Pago::where('clave_idempotencia', $datos['clave_idempotencia'])->exists()) {
            return $this->error('Transacción duplicada: esta solicitud de pago ya fue recibida. No se realizó otro cobro.', 409);
        }

        // 3) Reglas de negocio y reserva del intento (bloquea el pedido para evitar doble pago simultáneo).
        $pago = DB::transaction(function () use ($datos, $usuario, $request) {
            $pedido = Orden::lockForUpdate()->find($datos['pedido_id']);

            if ($pedido->estado === 'cancelada') {
                throw new ConflictoNegocioException('El pedido está cancelado: no se puede pagar.');
            }
            if ($pedido->estado_pago === 'pagado' || ! $pedido->esPagable()) {
                throw new ConflictoNegocioException('Este pedido ya fue pagado.');
            }
            if ($pedido->pagos()->where('estado', 'procesando')->where('created_at', '>=', now()->subSeconds(config('pagos.bloqueo_segundos')))->exists()) {
                throw new ConflictoNegocioException('Ya hay un pago en proceso para este pedido. Espera unos segundos.');
            }
            if (isset($datos['monto']) && round((float) $datos['monto'], 2) !== round((float) $pedido->total, 2)) {
                abort(422, 'El monto enviado no coincide con el total del pedido ($'.number_format($pedido->total, 2).').');
            }

            $numero = preg_replace('/\D/', '', $datos['tarjeta']['numero'] ?? '');

            return Pago::create([
                'usuario_id' => $usuario->id,
                'tipo_operacion' => 'pedido',
                'orden_id' => $pedido->id,
                'metodo' => $datos['metodo'],
                'monto' => $pedido->total,              // el monto lo fija el servidor
                'moneda' => config('pagos.moneda'),
                'estado' => 'procesando',
                'pasarela' => $this->pasarela->nombre(),
                'clave_idempotencia' => $datos['clave_idempotencia'],
                'tarjeta_marca' => $numero ? PasarelaSimulada::marca($numero) : null,
                'tarjeta_ultimos4' => $numero ? substr($numero, -4) : null,
            ]);
        });

        // 4) Comunicación con la pasarela (fuera de la transacción de bloqueo).
        try {
            $respuesta = $this->pasarela->cobrar([
                'monto_centavos' => (int) round($pago->monto * 100),
                'moneda' => $pago->moneda,
                'metodo' => $pago->metodo,
                'descripcion' => "Pedido {$pago->orden->folio}",
                'clave_idempotencia' => $pago->clave_idempotencia,
                'metadata' => ['pedido_id' => $pago->orden_id, 'folio' => $pago->orden->folio, 'usuario_id' => $usuario->id],
                'tarjeta' => $datos['tarjeta'] ?? null,
                'cuenta' => $datos['cuenta'] ?? null,
            ]);
        } catch (PasarelaNoDisponibleException $e) {
            $pago->update([
                'estado' => 'rechazado',
                'codigo_respuesta' => 'gateway_unavailable',
                'mensaje' => 'Error de comunicación con la pasarela de pago. No se realizó ningún cargo; intenta de nuevo.',
                'respuesta_pasarela' => ['error' => 'gateway_unavailable', 'detail' => $e->getMessage()],
            ]);

            return $this->resultado($pago, $pago->mensaje, 503);
        }

        // 5) Registro de la transacción y actualización del pedido (atómico).
        DB::transaction(function () use ($pago, $respuesta) {
            $ahora = now();
            $pago->update([
                'estado' => $respuesta->aprobado ? 'aprobado' : 'rechazado',
                'numero_transaccion' => $respuesta->idTransaccion,
                'referencia_pasarela' => $respuesta->referencia,
                'codigo_respuesta' => $respuesta->codigo,
                'mensaje' => $respuesta->mensaje,
                'respuesta_pasarela' => $respuesta->cruda,
                'fecha_pago' => $respuesta->aprobado ? $ahora->toDateString() : null,
                'hora_pago' => $respuesta->aprobado ? $ahora->format('H:i:s') : null,
            ]);

            if ($respuesta->aprobado) {
                $pago->orden->update([
                    'estado' => 'pagada',
                    'estado_pago' => 'pagado',
                    'metodo_pago' => $pago->metodo,
                    'fecha_pago' => $ahora,
                    'referencia_bancaria' => $respuesta->referencia,
                    'confirmacion_transaccion' => $respuesta->idTransaccion,
                    'confirmado_en' => $pago->orden->confirmado_en ?? $ahora,
                ]);
            }
        });

        return $respuesta->aprobado
            ? $this->resultado($pago->refresh(), "Pago aprobado. Tu pedido {$pago->orden->folio} quedó pagado.", 201)
            : $this->resultado($pago->refresh(), "Pago rechazado: {$respuesta->mensaje} El pedido sigue pendiente de pago.", 402);
    }

    private function resultado(Pago $pago, string $mensaje, int $estado): JsonResponse
    {
        return (new TransaccionResource($pago->load('orden')))->additional(['message' => $mensaje])->response()->setStatusCode($estado);
    }
}
