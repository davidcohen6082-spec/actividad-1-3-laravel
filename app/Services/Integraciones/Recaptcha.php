<?php

namespace App\Services\Integraciones;

use Illuminate\Support\Facades\Http;

/**
 * Google reCAPTCHA v2 (casilla «No soy un robot»). El navegador obtiene un token con la llave PÚBLICA (site key);
 * el servidor lo valida con la llave SECRETA llamando a https://www.google.com/recaptcha/api/siteverify.
 * Un script que no pasó el desafío no tiene token válido y la petición se rechaza.
 */
class Recaptcha
{
    public const URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function activo(): bool
    {
        return (bool) config('integraciones.recaptcha.enabled');
    }

    public function verificar(?string $token, ?string $ip = null): bool
    {
        if (! $this->activo()) {
            return true;
        }
        if (! $token) {
            return false;
        }

        try {
            $r = Http::asForm()->timeout(8)->post(self::URL, array_filter([
                'secret' => config('integraciones.recaptcha.secret'),
                'response' => $token,
                'remoteip' => $ip,
            ]));
        } catch (\Throwable) {
            return false; // sin respuesta de Google no se deja pasar
        }

        return $r->ok() && $r->json('success') === true;
    }
}
