<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Services\Integraciones\Cloudinary;
use App\Services\Integraciones\StripeApi;

/** GET /api/v1/client/integraciones: llaves PÚBLICAS de las APIs de terceros (nunca secretos) para que el cliente las configure solo. */
class IntegracionesController extends Controller
{
    use RespuestasApi;

    public function __invoke(StripeApi $stripe, Cloudinary $cloudinary)
    {
        return $this->ok([
            'google_client_id' => config('integraciones.google.client_id'),
            'recaptcha_site_key' => config('integraciones.recaptcha.enabled') ? config('integraciones.recaptcha.site_key') : null,
            'stripe_publishable_key' => $stripe->configurado() ? config('integraciones.stripe.publishable') : null,
            'cloudinary_habilitado' => (bool) $cloudinary->configurado(),
        ]);
    }
}
