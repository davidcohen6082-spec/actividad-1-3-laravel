<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Actividad 5.2 · Lo que necesita el cliente frontend con sesión: auth:sanctum re-habilitado en TODAS
 * las rutas administrativas (401 sin token), login/logout con revocación real, imágenes y CORS con el
 * encabezado Authorization.
 */
class Cliente52Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function api(string $metodo, string $uri, array $datos = [], ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $cabeceras = $token ? ['Authorization' => "Bearer {$token}"] : [];

        return $this->json($metodo, "/api/v1/{$uri}", $datos, $cabeceras);
    }

    private function tokenAdmin(): string
    {
        return $this->api('POST', 'admin/login', ['usuario' => 'admin', 'password' => 'admin1234'])->assertOk()->json('data.token');
    }

    public function test_sin_token_todas_las_rutas_administrativas_responden_401(): void
    {
        foreach (['recursos', 'recursos/1', 'usuarios', 'pedidos', 'categorias', 'roles', 'logs', 'reportes/resumen', 'perfil'] as $ruta) {
            $this->api('GET', "admin/{$ruta}")->assertStatus(401);
        }

        $this->api('POST', 'admin/recursos', ['nombre' => 'x'])->assertStatus(401);
        $this->api('POST', 'admin/logout')->assertStatus(401);
    }

    public function test_un_token_alterado_o_inventado_responde_401(): void
    {
        $this->api('GET', 'admin/recursos', [], '999|tokenFalsoInventado')->assertStatus(401);
        $this->api('GET', 'admin/recursos', [], $this->tokenAdmin().'x')->assertStatus(401);
    }

    public function test_login_valido_devuelve_token_bearer_y_perfil(): void
    {
        $r = $this->api('POST', 'admin/login', ['usuario' => 'admin', 'password' => 'admin1234'])->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['token', 'administrador' => ['id', 'nombre_completo', 'usuario', 'nivel']]]);

        $this->assertArrayNotHasKey('password', $r->json('data.administrador'));
    }

    public function test_login_incorrecto_401_deshabilitado_403_y_validacion_422(): void
    {
        $this->api('POST', 'admin/login', ['usuario' => 'admin', 'password' => 'incorrecta'])->assertStatus(401);
        $this->api('POST', 'admin/login', ['usuario' => 'inactivo', 'password' => 'inactivo1234'])->assertStatus(403);
        $this->api('POST', 'admin/login', [])->assertStatus(422)->assertJsonValidationErrors(['usuario', 'password']);
    }

    public function test_con_el_token_el_listado_y_el_detalle_cargan_datos_e_imagenes(): void
    {
        $token = $this->tokenAdmin();
        $p = Producto::first();
        $p->update(['imagen' => 'images/productos/ejemplo.jpg']);

        $this->api('GET', 'admin/recursos?per_page=5', [], $token)->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta' => ['total', 'current_page', 'last_page']]);

        $r = $this->api('GET', "admin/recursos/{$p->id}", [], $token)->assertOk();
        $this->assertStringEndsWith('/images/productos/ejemplo.jpg', $r->json('data.imagen_url'));
        $this->assertSame([$r->json('data.imagen_url')], $r->json('data.imagenes'));

        $this->api('GET', 'admin/recursos/999999', [], $token)->assertStatus(404);
    }

    public function test_un_token_de_cliente_no_abre_el_area_administrativa(): void
    {
        $this->app['auth']->forgetGuards();
        $cliente = $this->json('POST', '/api/v1/cliente/login', ['email' => 'cliente1@example.com', 'password' => 'cliente123'])->assertOk()->json('data.token');

        $this->assertContains($this->api('GET', 'admin/recursos', [], $cliente)->getStatusCode(), [401, 403]);
    }

    public function test_logout_revoca_el_token_en_la_base_de_datos(): void
    {
        $token = $this->tokenAdmin();
        $this->api('GET', 'admin/perfil', [], $token)->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->api('POST', 'admin/logout', [], $token)->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->api('GET', 'admin/recursos', [], $token)->assertStatus(401);
        $this->api('GET', 'admin/perfil', [], $token)->assertStatus(401);
    }

    public function test_cors_permite_el_origen_del_cliente_y_el_encabezado_authorization(): void
    {
        $r = $this->call('OPTIONS', '/api/v1/admin/recursos', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,accept,content-type',
        ]);
        $this->assertContains($r->getStatusCode(), [200, 204]);
        $this->assertSame('http://localhost:5173', $r->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsStringIgnoringCase('authorization', (string) $r->headers->get('Access-Control-Allow-Headers'));

        $login = $this->call('POST', '/api/v1/admin/login', ['usuario' => 'x', 'password' => 'y'], [], [], ['HTTP_ORIGIN' => 'http://localhost:5173', 'HTTP_ACCEPT' => 'application/json']);
        $this->assertSame('http://localhost:5173', $login->headers->get('Access-Control-Allow-Origin'));

        $otro = $this->call('GET', '/api/v1/admin/recursos', [], [], [], ['HTTP_ORIGIN' => 'http://sitio-malicioso.test', 'HTTP_ACCEPT' => 'application/json']);
        $this->assertNull($otro->headers->get('Access-Control-Allow-Origin'));
    }
}
