<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\Client\ClienteResource;
use App\Services\Integraciones\Cloudinary;
use Illuminate\Http\Request;

/** Avatar del usuario en Cloudinary: GET perfil/avatar/firma · PUT perfil/avatar · DELETE perfil/avatar. */
class AvatarController extends Controller
{
    use RespuestasApi;

    public function __construct(private Cloudinary $cloudinary)
    {
    }

    private function sinConfigurar()
    {
        return $this->error('Cloudinary no está configurado en el servidor (CLOUDINARY_*).', 503);
    }

    /** Firma de subida: el navegador sube la imagen directo a Cloudinary con estos parámetros. */
    public function firma(Request $request)
    {
        return $this->cloudinary->configurado() ? $this->ok($this->cloudinary->firmaDeSubida($request->user()->id)) : $this->sinConfigurar();
    }

    /** Guarda la URL de la imagen ya subida, tras verificar la firma de Cloudinary y que la imagen sea del propio usuario. */
    public function guardar(Request $request)
    {
        if (! $this->cloudinary->configurado()) {
            return $this->sinConfigurar();
        }
        $datos = $request->validate([
            'public_id' => ['required', 'string', 'max:200'],
            'version' => ['required', 'integer'],
            'signature' => ['required', 'string', 'size:40'],
            'secure_url' => ['required', 'url', 'max:500'],
        ], ['signature.size' => 'La firma de Cloudinary no es válida.', 'secure_url.url' => 'La URL de la imagen no es válida.']);

        $usuario = $request->user();
        $esperado = $this->cloudinary->publicIdDe($usuario->id);

        if ($datos['public_id'] !== $esperado) {
            return $this->error('Solo puedes cambiar tu propia foto de perfil.', 403);
        }
        if (! $this->cloudinary->respuestaValida($datos['public_id'], $datos['version'], $datos['signature'])
            || ! $this->cloudinary->urlPermitida($datos['secure_url'], $esperado)) {
            return $this->error('La imagen no proviene de Cloudinary o su firma no coincide.', 422);
        }

        $usuario->update(['foto' => $datos['secure_url']]);

        return (new ClienteResource($usuario->load('rol')))->additional(['message' => 'Foto de perfil actualizada.']);
    }

    public function eliminar(Request $request)
    {
        $usuario = $request->user();
        if ($usuario->foto && str_contains($usuario->foto, 'res.cloudinary.com') && $this->cloudinary->configurado()) {
            $this->cloudinary->eliminar($this->cloudinary->publicIdDe($usuario->id));
        }
        $usuario->update(['foto' => null]);

        return (new ClienteResource($usuario->load('rol')))->additional(['message' => 'Foto de perfil eliminada.']);
    }
}
