<?php

namespace App\Services\Integraciones;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Cliente mínimo de la API REST de Stripe (modo Test/Sandbox: llaves sk_test_… / pk_test_…). */
class StripeApi
{
    public const BASE = 'https://api.stripe.com/v1';

    public function configurado(): bool
    {
        return (bool) (config('integraciones.stripe.secret') && config('integraciones.stripe.publishable'));
    }

    private function http(): PendingRequest
    {
        return Http::withBasicAuth((string) config('integraciones.stripe.secret'), '')->asForm()->timeout(12);
    }

    public function crearIntencion(int $montoCentavos, array $metadata, string $descripcion, string $claveIdempotencia): array
    {
        $r = $this->http()->withHeaders(['Idempotency-Key' => $claveIdempotencia])->post(self::BASE.'/payment_intents', [
            'amount' => $montoCentavos,
            'currency' => config('integraciones.stripe.currency'),
            'automatic_payment_methods' => ['enabled' => 'true', 'allow_redirects' => 'never'],
            'description' => $descripcion,
            'metadata' => $metadata,
        ]);

        return $r->throw()->json();
    }

    public function obtenerIntencion(string $id): array
    {
        return $this->http()->get(self::BASE."/payment_intents/{$id}", ['expand' => ['latest_charge']])->throw()->json();
    }

    public function cancelarIntencion(string $id): void
    {
        try {
            $this->http()->post(self::BASE."/payment_intents/{$id}/cancel");
        } catch (\Throwable) {
        }
    }
}
