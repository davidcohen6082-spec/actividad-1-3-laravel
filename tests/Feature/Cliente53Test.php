<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Actividad 5.3 · Lo que necesita el cliente público (sin token): catálogo, detalle y secciones
 * informativas abiertas, con imágenes en URL absoluta, estados 200/404 y CORS para el cliente.
 */
class Cliente53Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function publico(string $uri)
    {
        $this->app['auth']->forgetGuards();

        // Sin ningún encabezado Authorization: así consume la API el visitante.
        return $this->getJson("/api/v1/client/{$uri}");
    }

    public function test_las_rutas_publicas_no_estan_bajo_auth_sanctum(): void
    {
        foreach (['v1.client.catalogo', 'v1.client.catalogo.show', 'v1.client.categorias', 'v1.client.informacion'] as $nombre) {
            $ruta = Route::getRoutes()->getByName($nombre);
            $this->assertNotNull($ruta, "Falta la ruta {$nombre}");
            $this->assertNotContains('auth:sanctum', $ruta->gatherMiddleware(), "{$nombre} no debe exigir token");
        }
    }

    public function test_catalogo_y_detalle_responden_200_sin_token_con_imagen_absoluta(): void
    {
        $producto = Producto::first();
        $producto->update(['imagen' => 'images/productos/prueba.jpg']);

        $lista = $this->publico('catalogo?per_page=5')->assertOk()->assertJsonStructure(['data', 'links', 'meta']);
        $this->assertNotEmpty($lista->json('data'));

        $detalle = $this->publico("catalogo/{$producto->id}")->assertOk();
        $detalle->assertJsonPath('data.id', $producto->id);
        $detalle->assertJsonPath('data.imagen_url', url('images/productos/prueba.jpg'));
        $detalle->assertJsonPath('data.imagenes.0', url('images/productos/prueba.jpg'));
        $this->assertStringStartsWith('http', $detalle->json('data.imagen_url'));
    }

    public function test_producto_sin_imagen_devuelve_galeria_vacia(): void
    {
        $producto = Producto::first();
        $producto->update(['imagen' => null]);

        $this->publico("catalogo/{$producto->id}")->assertOk()
            ->assertJsonPath('data.imagen_url', null)
            ->assertJsonPath('data.imagenes', []);
    }

    public function test_detalle_inexistente_responde_404_con_mensaje(): void
    {
        $this->publico('catalogo/999999')->assertStatus(404)->assertJsonStructure(['message']);
    }

    public function test_informacion_publica_trae_contadores_categorias_y_destacados(): void
    {
        $r = $this->publico('informacion')->assertOk();
        $r->assertJsonStructure(['data' => [
            'totales' => ['productos', 'disponibles', 'categorias', 'nuevos', 'usados'],
            'precios' => ['minimo', 'maximo', 'promedio'],
            'categorias' => [['id', 'nombre', 'total']],
            'destacados',
            'avisos',
        ]]);

        $this->assertSame(Producto::count(), $r->json('data.totales.productos'));
        $this->assertSame(
            $r->json('data.totales.productos'),
            $r->json('data.totales.nuevos') + $r->json('data.totales.usados')
        );
        $this->assertSame(
            $r->json('data.totales.productos'),
            collect($r->json('data.categorias'))->sum('total')
        );
        $this->assertLessThanOrEqual(3, count($r->json('data.destacados')));
    }

    public function test_informacion_con_catalogo_vacio_no_falla(): void
    {
        Producto::query()->delete(); // borrado lógico: el catálogo público solo muestra activos

        $r = $this->publico('informacion')->assertOk();
        $r->assertJsonPath('data.totales.productos', 0)->assertJsonPath('data.destacados', []);
        $this->assertNotEmpty($r->json('data.avisos'));

        $this->publico('catalogo')->assertOk()->assertJsonPath('data', []);
    }

    public function test_categorias_publicas_sin_token(): void
    {
        $this->publico('categorias')->assertOk()->assertJsonStructure(['data' => [['id', 'nombre']]]);
    }

    public function test_cors_permite_el_cliente_publico_en_el_puerto_3000(): void
    {
        $this->app['auth']->forgetGuards();

        $this->call('OPTIONS', '/api/v1/client/catalogo', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ])->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');
    }
}
