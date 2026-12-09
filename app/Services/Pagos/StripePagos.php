<?php

namespace App\Services\Pagos;

use App\Models\Pago;
use App\Services\Integraciones\StripeApi;
use Illuminate\Support\Facades\DB;

/**
 * Pagos con Stripe (modo Sandbox). Los datos de la tarjeta se capturan con Stripe Elements y viajan DIRECTO del navegador a Stripe:
 * nuestro servidor solo ve el PaymentIntent (id y estado), por lo que nunca toca el número de tarjeta ni el CVV.
 *
 *  1) API  → Stripe : crea el PaymentIntent con el monto del pedido (calculado en el servidor) y devuelve el client_secret.
 *  2) Navegador → Stripe : confirma el pago con la tarjeta (stripe.confirmCardPayment).
 *  3) API  → Stripe : consulta el PaymentIntent (fuente de verdad), registra la transacción y actualiza el pedido.
 *  (Opcional) Stripe → API : el webhook payment_intent.succeeded confirma aunque el navegador se cierre.
 */
class StripePagos
{
    public const PASARELA = 'Stripe (Sandbox)';

    public function __construct(private StripeApi $stripe)
    {
    }

    /** @return array{0:string,1:string,2:?string} [resultado: aprobado|rechazado|procesando, mensaje, estado de Stripe] */
    public function conciliar(Pago $pago): array
    {
        $intent = $this->stripe->obtenerIntencion($pago->referencia_pasarela);
        $estado = $intent['status'] ?? '';

        if ($estado === 'succeeded') {
            return [$this->aprobar($pago, $intent) ? 'aprobado' : 'rechazado', $pago->fresh()->mensaje, $estado];
        }
        if (in_array($estado, ['processing', 'requires_action', 'requires_confirmation'], true)) {
            return ['procesando', 'Stripe todavía está procesando el pago. Consulta de nuevo en unos segundos.', $estado];
        }

        // requires_payment_method / canceled: el pago no se completó.
        $mensaje = $intent['last_payment_error']['message'] ?? 'El pago no se completó.';
        $this->rechazar($pago, $intent, $mensaje);
        $this->stripe->cancelarIntencion($pago->referencia_pasarela);

        return ['rechazado', $mensaje, $estado];
    }

    public function aprobar(Pago $pago, array $intent): bool
    {
        return DB::transaction(function () use ($pago, $intent) {
            $pago = Pago::lockForUpdate()->find($pago->id);
            if ($pago->estado === 'aprobado') {
                return true;
            }

            $coincide = ($intent['amount'] ?? null) === (int) round($pago->monto * 100)
                && strtolower($intent['currency'] ?? '') === strtolower($pago->moneda)
                && (string) ($intent['metadata']['pedido_id'] ?? '') === (string) $pago->orden_id;
            if (! $coincide) {
                $pago->update(['estado' => 'rechazado', 'codigo_respuesta' => 'amount_mismatch', 'mensaje' => 'El monto cobrado no coincide con el pedido.']);

                return false;
            }

            $cargo = is_array($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : [];
            $tarjeta = $cargo['payment_method_details']['card'] ?? [];
            $ahora = now();

            $pago->update([
                'estado' => 'aprobado',
                'numero_transaccion' => $intent['id'],
                'referencia_pasarela' => $intent['id'],
                'codigo_respuesta' => 'succeeded',
                'mensaje' => 'Pago aprobado.',
                'fecha_pago' => $ahora->toDateString(),
                'hora_pago' => $ahora->format('H:i:s'),
                'tarjeta_marca' => $tarjeta['brand'] ?? null,
                'tarjeta_ultimos4' => $tarjeta['last4'] ?? null,
                'respuesta_pasarela' => [
                    'id' => $intent['id'], 'object' => 'payment_intent', 'status' => $intent['status'],
                    'amount' => $intent['amount'], 'currency' => $intent['currency'],
                    'charge' => $cargo['id'] ?? null, 'receipt_url' => $cargo['receipt_url'] ?? null,
                    'payment_method_details' => ['type' => 'card', 'card' => ['brand' => $tarjeta['brand'] ?? null, 'last4' => $tarjeta['last4'] ?? null]],
                    'livemode' => (bool) ($intent['livemode'] ?? false),
                ],
            ]);

            $pago->orden->update([
                'estado' => 'pagada',
                'estado_pago' => 'pagado',
                'metodo_pago' => 'tarjeta',
                'fecha_pago' => $ahora,
                'referencia_bancaria' => $cargo['id'] ?? $intent['id'],
                'confirmacion_transaccion' => $intent['id'],
                'confirmado_en' => $pago->orden->confirmado_en ?? $ahora,
            ]);

            return true;
        });
    }

    public function rechazar(Pago $pago, array $intent, string $mensaje): void
    {
        if ($pago->estado === 'procesando') {
            $pago->update([
                'estado' => 'rechazado',
                'codigo_respuesta' => $intent['last_payment_error']['code'] ?? ($intent['status'] ?? 'failed'),
                'mensaje' => $mensaje,
                'respuesta_pasarela' => ['id' => $intent['id'] ?? null, 'status' => $intent['status'] ?? null, 'last_payment_error' => ['code' => $intent['last_payment_error']['code'] ?? null, 'message' => $mensaje]],
            ]);
        }
    }
}
