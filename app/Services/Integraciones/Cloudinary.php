<?php

namespace App\Services\Integraciones;

use Illuminate\Support\Facades\Http;

/**
 * Cloudinary (almacenamiento, optimización y transformación de imágenes en la nube).
 * Flujo de subida FIRMADA: el servidor firma los parámetros con el API Secret (que nunca sale del servidor) y el navegador
 * sube la imagen directo a Cloudinary; el archivo no pasa por nuestro servidor. Luego se verifica la firma de la respuesta.
 */
class Cloudinary
{
    public function configurado(): bool
    {
        return config('integraciones.cloudinary.cloud_name') && config('integraciones.cloudinary.api_key') && config('integraciones.cloudinary.api_secret');
    }

    private function firmar(array $parametros): string
    {
        ksort($parametros);
        $cadena = collect($parametros)->map(fn ($v, $k) => "{$k}={$v}")->implode('&');

        return sha1($cadena.config('integraciones.cloudinary.api_secret'));
    }

    public function publicIdDe(int $usuarioId): string
    {
        return config('integraciones.cloudinary.folder').'/usuario_'.$usuarioId;
    }

    /** Parámetros que el navegador necesita para subir el avatar del usuario. */
    public function firmaDeSubida(int $usuarioId): array
    {
        $p = [
            'folder' => config('integraciones.cloudinary.folder'),
            'invalidate' => 'true',
            'overwrite' => 'true',
            'public_id' => 'usuario_'.$usuarioId,
            'timestamp' => time(),
        ];
        $nube = config('integraciones.cloudinary.cloud_name');

        return $p + [
            'api_key' => config('integraciones.cloudinary.api_key'),
            'signature' => $this->firmar($p),
            'cloud_name' => $nube,
            'upload_url' => "https://api.cloudinary.com/v1_1/{$nube}/image/upload",
        ];
    }

    /** La respuesta de subida trae signature = sha1("public_id=…&version=…" + secret): confirma que la imagen es de Cloudinary. */
    public function respuestaValida(string $publicId, string|int $version, string $firma): bool
    {
        return hash_equals($this->firmar(['public_id' => $publicId, 'version' => $version]), $firma);
    }

    public function urlPermitida(string $url, string $publicId): bool
    {
        $nube = config('integraciones.cloudinary.cloud_name');

        return str_starts_with($url, "https://res.cloudinary.com/{$nube}/image/upload/") && str_contains($url, $publicId);
    }

    /** Inserta una transformación dinámica en la URL: recorte 1:1 centrado en el rostro, calidad y formato automáticos. */
    public static function transformar(string $url, string $transformacion = 'c_fill,w_160,h_160,g_face,q_auto,f_auto'): string
    {
        return str_contains($url, '/image/upload/') ? str_replace('/image/upload/', "/image/upload/{$transformacion}/", $url) : $url;
    }

    /** Borra la imagen en Cloudinary (mejor esfuerzo). */
    public function eliminar(string $publicId): void
    {
        $nube = config('integraciones.cloudinary.cloud_name');
        $p = ['invalidate' => 'true', 'public_id' => $publicId, 'timestamp' => time()];
        try {
            Http::asForm()->timeout(8)->post("https://api.cloudinary.com/v1_1/{$nube}/image/destroy", $p + [
                'api_key' => config('integraciones.cloudinary.api_key'), 'signature' => $this->firmar($p),
            ]);
        } catch (\Throwable) {
        }
    }
}
