<?php

namespace App\Http\Middleware;

use App\Services\Integraciones\Recaptcha;
use Closure;
use Illuminate\Http\Request;

/** Protege formularios críticos (registro, confirmación de pago): exige un token reCAPTCHA válido en `captcha_token`. */
class VerificarRecaptcha
{
    public function __construct(private Recaptcha $recaptcha)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $token = $request->input('captcha_token') ?? $request->header('X-Captcha-Token');

        if (! $this->recaptcha->verificar($token, $request->ip())) {
            return response()->json([
                'message' => 'No pudimos verificar que eres una persona. Marca la casilla «No soy un robot» e inténtalo de nuevo.',
                'errors' => ['captcha_token' => ['La verificación reCAPTCHA es obligatoria o expiró.']],
            ], 422);
        }

        return $next($request);
    }
}
