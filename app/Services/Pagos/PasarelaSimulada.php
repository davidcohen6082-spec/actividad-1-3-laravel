<?php

namespace App\Services\Pagos;

use Illuminate\Support\Str;

/**
 * Pasarela de pago SIMULADA (modo prueba). Imita el comportamiento de Stripe: recibe el monto en centavos,
 * el método y los datos de la tarjeta, y responde con un objeto "payment_intent" y un resultado.
 *
 * Tarjetas de prueba (todas pasan el algoritmo de Luhn):
 *   4242 4242 4242 4242  -> aprobada
 *   5555 5555 5555 4444  -> aprobada (Mastercard)
 *   4000 0000 0000 0002  -> rechazada por el banco emisor (card_declined)
 *   4000 0000 0000 9995  -> fondos insuficientes (insufficient_funds)
 *   4000 0000 0000 0119  -> error de comunicación con la pasarela (timeout)
 * PayPal: aprobado, salvo cuentas que empiecen con "rechazo@". Transferencia: siempre aprobada.
 */
class PasarelaSimulada implements PasarelaPago
{
    public function nombre(): string
    {
        return config('pagos.nombre');
    }

    public function cobrar(array $solicitud): RespuestaPasarela
    {
        $metodo = $solicitud['metodo'];
        [$codigo, $mensaje] = ['approved', 'Pago aprobado.'];
        $detalleMetodo = ['type' => $metodo];

        if ($metodo === 'tarjeta') {
            $numero = preg_replace('/\D/', '', $solicitud['tarjeta']['numero']);
            $detalleMetodo['card'] = ['brand' => self::marca($numero), 'last4' => substr($numero, -4)];

            [$codigo, $mensaje] = match (true) {
                $numero === '4000000000000119' => throw new PasarelaNoDisponibleException('La pasarela no respondió a tiempo.'),
                $numero === '4000000000000002' => ['card_declined', 'La tarjeta fue rechazada por el banco emisor.'],
                $numero === '4000000000009995' => ['insufficient_funds', 'Fondos insuficientes en la tarjeta.'],
                default => ['approved', 'Pago aprobado.'],
            };
        } elseif ($metodo === 'paypal') {
            $detalleMetodo['paypal'] = ['payer_email' => $solicitud['cuenta']];
            if (str_starts_with(strtolower($solicitud['cuenta']), 'rechazo@')) {
                [$codigo, $mensaje] = ['card_declined', 'PayPal rechazó el pago de esta cuenta.'];
            }
        }

        $aprobado = $codigo === 'approved';
        $idTransaccion = 'TXN-'.random_int(100000000, 999999999);
        $referencia = $aprobado ? 'REF-'.strtoupper(Str::random(10)) : null;

        return new RespuestaPasarela($aprobado, $codigo, $mensaje, $idTransaccion, $referencia, [
            'id' => 'pi_'.Str::lower(Str::random(24)),
            'object' => 'payment_intent',
            'status' => $aprobado ? 'succeeded' : 'requires_payment_method',
            'amount' => $solicitud['monto_centavos'],
            'currency' => strtolower($solicitud['moneda']),
            'transaction_id' => $idTransaccion,
            'reference' => $referencia,
            'payment_method_details' => $detalleMetodo,
            'idempotency_key' => $solicitud['clave_idempotencia'],
            'metadata' => $solicitud['metadata'],
            'last_payment_error' => $aprobado ? null : ['code' => $codigo, 'message' => $mensaje],
            'livemode' => false,
            'created' => now()->timestamp,
        ]);
    }

    public static function marca(string $numero): string
    {
        return match (true) {
            str_starts_with($numero, '4') => 'visa',
            (bool) preg_match('/^(5[1-5]|2[2-7])/', $numero) => 'mastercard',
            (bool) preg_match('/^3[47]/', $numero) => 'amex',
            default => 'tarjeta',
        };
    }
}
