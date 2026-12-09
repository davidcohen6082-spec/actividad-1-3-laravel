<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Exceptions\ConflictoNegocioException;
use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\Client\TransaccionResource;
use App\Models\Orden;
use App\Models\Pago;
use App\Services\Integraciones\StripeApi;
use App\Services\Pagos\StripePagos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Pago con Stripe (Proyecto Final). Cliente → API REST → Stripe. Reglas idénticas a las de /pagos (5.10): token, pedido existente,
 * del usuario, pendiente de pago, monto calculado por el servidor. La tarjeta nunca pasa por este servidor.
 */
class PagoStripeController extends Controller
{
    use RespuestasApi;

    public function __construct(private StripeApi $stripe, private StripePagos $pagos)
    {
    }

    /** POST /pagos/stripe/intencion {pedido_id, captcha_token}  → client_secret para Stripe Elements. */
    public function intencion(Request $request): JsonResponse
    {
        if (! $this->stripe->configurado()) {
            return $this->error('Stripe no está configurado en el servidor (STRIPE_SECRET y STRIPE_PUBLISHABLE_KEY).', 503);
        }
        $datos = $request->validate(['pedido_id' => ['required', 'integer', 'min:1']], [
            'pedido_id.required' => 'Indica el pedido que vas a pagar.', 'pedido_id.integer' => 'El pedido indicado no es válido.',
        ]);

        $pedido = Orden::find($datos['pedido_id']);
        if (! $pedido) {
            return $this->error('El pedido solicitado no existe.', 404);
        }
        $permiso = Gate::forUser($request->user())->inspect('pagar', $pedido);
        abort_unless($permiso->allowed(), 403, $permiso->message());

        $pago = DB::transaction(function () use ($pedido, $request) {
            $pedido = Orden::lockForUpdate()->find($pedido->id);
            if ($pedido->estado === 'cancelada') {
                throw new ConflictoNegocioException('El pedido está cancelado: no se puede pagar.');
            }
            if ($pedido->estado_pago === 'pagado' || ! $pedido->esPagable()) {
                throw new ConflictoNegocioException('Este pedido ya fue pagado.');
            }

            return Pago::where('orden_id', $pedido->id)->where('pasarela', StripePagos::PASARELA)->where('estado', 'procesando')->latest('id')->first()
                ?? Pago::create([
                    'usuario_id' => $request->user()->id, 'tipo_operacion' => 'pedido', 'orden_id' => $pedido->id, 'metodo' => 'tarjeta',
                    'monto' => $pedido->total, 'moneda' => strtoupper(config('integraciones.stripe.currency')), 'estado' => 'procesando',
                    'pasarela' => StripePagos::PASARELA, 'clave_idempotencia' => 'stripe-'.Str::uuid(),
                ]);
        });

        // Reutiliza el PaymentIntent si el usuario recargó la página; si ya no sirve, crea uno nuevo.
        $intent = null;
        if ($pago->referencia_pasarela) {
            $intent = $this->stripe->obtenerIntencion($pago->referencia_pasarela);
            if ($intent['status'] === 'succeeded') {
                $this->pagos->aprobar($pago, $intent);

                return $this->error('Este pedido ya fue pagado.', 409);
            }
            if ($intent['status'] !== 'requires_payment_method') {
                $this->stripe->cancelarIntencion($pago->referencia_pasarela);
                $intent = null;
            }
        }
        if (! $intent) {
            $intent = $this->stripe->crearIntencion((int) round($pago->monto * 100), [
                'pedido_id' => $pago->orden_id, 'folio' => $pedido->folio, 'usuario_id' => $pago->usuario_id, 'pago_id' => $pago->id,
            ], "Pedido {$pedido->folio}", $pago->clave_idempotencia.'-'.Str::random(6));
            $pago->update(['referencia_pasarela' => $intent['id']]);
        }

        return $this->ok([
            'pago_id' => $pago->id,
            'client_secret' => $intent['client_secret'],
            'publishable_key' => config('integraciones.stripe.publishable'),
            'monto' => (float) $pago->monto,
            'moneda' => $pago->moneda,
        ], 'Pago iniciado. Confirma con tu tarjeta.');
    }

    /** POST /pagos/stripe/confirmar {pago_id}: consulta a Stripe (fuente de verdad), registra la transacción y actualiza el pedido. */
    public function confirmar(Request $request): JsonResponse
    {
        $datos = $request->validate(['pago_id' => ['required', 'integer', 'min:1']]);
        $pago = Pago::with('orden')->where('pasarela', StripePagos::PASARELA)->find($datos['pago_id']);
        if (! $pago) {
            return $this->error('El pago solicitado no existe.', 404);
        }
        $this->permitirSobre($request, 'view', $pago, 'No tienes autorización para confirmar un pago que pertenece a otro usuario.');

        if ($pago->estado !== 'procesando') {
            $r = $pago->estado === 'aprobado' ? 200 : 409;

            return $this->respuesta($pago, $pago->estado === 'aprobado' ? 'Pago aprobado.' : "El pago ya fue registrado como {$pago->estado}.", $r);
        }

        [$resultado, $mensaje] = $this->pagos->conciliar($pago);
        $pago->refresh()->load('orden');

        return match ($resultado) {
            'aprobado' => $this->respuesta($pago, "Pago aprobado. Tu pedido {$pago->orden->folio} quedó pagado.", 201),
            'procesando' => $this->respuesta($pago, $mensaje, 202),
            default => $this->respuesta($pago, "Pago rechazado: {$mensaje} El pedido sigue pendiente de pago.", 402),
        };
    }

    /** POST /webhooks/stripe (sin token: lo firma Stripe). Confirma el pago aunque el navegador se haya cerrado. */
    public function webhook(Request $request): JsonResponse
    {
        $secreto = config('integraciones.stripe.webhook_secret');
        $cabecera = (string) $request->header('Stripe-Signature');
        if (! $secreto || ! preg_match('/t=(\d+)/', $cabecera, $t) || ! preg_match_all('/v1=([a-f0-9]+)/', $cabecera, $v)) {
            return $this->error('Firma de webhook ausente o webhook no configurado.', 400);
        }
        $esperada = hash_hmac('sha256', $t[1].'.'.$request->getContent(), $secreto);
        $valida = collect($v[1])->contains(fn ($f) => hash_equals($esperada, $f)) && abs(time() - (int) $t[1]) <= 300;
        if (! $valida) {
            return $this->error('Firma de webhook inválida.', 400);
        }

        $evento = $request->json()->all();
        $id = $evento['data']['object']['id'] ?? null;
        $pago = $id ? Pago::where('referencia_pasarela', $id)->where('pasarela', StripePagos::PASARELA)->first() : null;
        if ($pago && $pago->estado === 'procesando' && in_array($evento['type'] ?? '', ['payment_intent.succeeded', 'payment_intent.payment_failed'], true)) {
            $this->pagos->conciliar($pago);
        }

        return $this->ok(['recibido' => true]);
    }

    private function respuesta(Pago $pago, string $mensaje, int $estado): JsonResponse
    {
        return (new TransaccionResource($pago->load('orden')))->additional(['message' => $mensaje])->response()->setStatusCode($estado);
    }
}
