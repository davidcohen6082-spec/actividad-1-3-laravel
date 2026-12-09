<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\Client\ClienteResource;
use App\Models\Rol;
use App\Models\Usuario;
use App\Services\Integraciones\GoogleAuth;
use Illuminate\Http\Request;

/**
 * POST /api/v1/client/auth/google {credential}: inicio de sesión / registro con Google (OAuth 2.0).
 * El token de Google SOLO se usa para identificar a la persona: la sesión de la aplicación es un token de Laravel Sanctum nuevo.
 */
class SocialAuthController extends Controller
{
    use RespuestasApi;

    public function google(Request $request, GoogleAuth $google)
    {
        $request->validate(['credential' => ['required', 'string', 'max:4096']], ['credential.required' => 'Falta la credencial de Google.']);

        if (! config('integraciones.google.client_id')) {
            return $this->error('El inicio de sesión con Google no está configurado en el servidor (GOOGLE_CLIENT_ID).', 503);
        }
        $perfil = $google->verificar($request->input('credential'));
        if (! $perfil) {
            return $this->error('No se pudo validar tu cuenta de Google. Intenta de nuevo.', 401);
        }

        $cliente = Usuario::with('rol')->where('proveedor_social', 'google')->where('social_id', $perfil['sub'])->first()
            ?? Usuario::with('rol')->where('email', $perfil['email'])->first();
        $nuevo = false;

        if ($cliente) {
            // Una cuenta de personal (administrador) nunca entra por el área de clientes.
            if (! $cliente->esCliente()) {
                return $this->error('Esta cuenta no pertenece al área de clientes.', 403);
            }
            if ($cliente->activo === false) {
                return $this->error('Esta cuenta se encuentra deshabilitada.', 403);
            }
            // Vincula la cuenta existente (correo verificado por Google) con su identidad social.
            if (! $cliente->social_id) {
                $cliente->forceFill(['proveedor_social' => 'google', 'social_id' => $perfil['sub']])->save();
            } elseif ($cliente->social_id !== $perfil['sub']) {
                return $this->error('Ese correo ya está vinculado a otra cuenta de Google.', 409);
            }
        } else {
            $cliente = Usuario::create([
                'rol_id' => Rol::firstOrCreate(['nombre' => 'cliente'])->id,
                'nombre' => $perfil['nombre'],
                'email' => $perfil['email'],
                'password_hash' => null,
                'proveedor_social' => 'google',
                'social_id' => $perfil['sub'],
                'foto' => $perfil['foto'],
                'fecha_registro' => now(),
            ])->load('rol');
            $nuevo = true;
        }

        return $this->ok([
            'token_type' => 'Bearer',
            'token' => $cliente->createToken('client-token-google', ['cliente'])->plainTextToken,
            'cliente' => new ClienteResource($cliente),
            'nuevo' => $nuevo,
        ], $nuevo ? 'Cuenta creada con Google.' : 'Inicio de sesión con Google exitoso.', $nuevo ? 201 : 200);
    }
}
