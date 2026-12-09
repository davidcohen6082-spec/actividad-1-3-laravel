<?php

namespace App\Services\Integraciones;

use Illuminate\Support\Facades\Http;

/**
 * Google Sign-In (OAuth 2.0 / OpenID Connect). El navegador obtiene un ID token firmado por Google (credential);
 * el servidor lo valida con Google (tokeninfo) y comprueba: audiencia = nuestro Client ID, emisor de Google,
 * correo verificado y vigencia. Solo entonces crea/entra a la cuenta y emite el token de Laravel Sanctum.
 */
class GoogleAuth
{
    public const URL = 'https://oauth2.googleapis.com/tokeninfo';

    /** @return array{sub:string,email:string,nombre:string,foto:?string}|null  null si la credencial no es válida */
    public function verificar(string $credencial): ?array
    {
        $clientId = config('integraciones.google.client_id');
        if (! $clientId) {
            return null;
        }

        try {
            $r = Http::timeout(8)->get(self::URL, ['id_token' => $credencial]);
        } catch (\Throwable) {
            return null;
        }
        if (! $r->ok()) {
            return null;
        }

        $d = $r->json();
        $emisorOk = in_array($d['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true);
        $verificado = filter_var($d['email_verified'] ?? false, FILTER_VALIDATE_BOOL);
        $vigente = (int) ($d['exp'] ?? 0) > time();

        if (($d['aud'] ?? null) !== $clientId || ! $emisorOk || ! $verificado || ! $vigente || empty($d['sub']) || empty($d['email'])) {
            return null;
        }

        return [
            'sub' => (string) $d['sub'],
            'email' => strtolower($d['email']),
            'nombre' => $d['name'] ?? strstr($d['email'], '@', true),
            'foto' => $d['picture'] ?? null,
        ];
    }
}
