<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Actividad 5.10 · Pasarela de pago y confirmación de transacciones del usuario final.
 * Cubre: pago sin token (401), pedido válido, pedido ajeno (403), inexistente (404), cancelado/pagado (409),
 * monto verificado por el servidor, campos prohibidos, pago aprobado/rechazado/fondos/error de comunicación,
 * transacción duplicada, registro de la transacción, estado del pedido, historial propio y ajeno (403).
 */
class Cliente510Test extends TestCase
{
    use RefreshDatabase;

    private Usuario $ana;
    private Usuario $luis;
    private Producto $p1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->ana = Usuario::where('email', 'cliente1@example.com')->firstOrFail();
        $this->luis = Usuario::where('email', 'cliente2@example.com')->firstOrFail();
        $this->p1 = Producto::orderBy('id')->skip(2)->first();
        $this->p1->update(['stock' => 20, 'precio' => 100.50]);
    }

    private function como(Usuario $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u, ['cliente']);

        return $this;
    }

    private function pedidoDe(Usuario $u, int $cantidad = 2): Orden
    {
        return Orden::registrarPara($u, collect([['producto_id' => $this->p1->id, 'cantidad' => $cantidad]]), 'prueba de pago');
    }

    private function tarjeta(string $numero = '4242 4242 4242 4242'): array
    {
        return ['numero' => $numero, 'titular' => 'ANA LOPEZ', 'vencimiento' => '12/'.(now()->year % 100 + 2), 'cvv' => '123'];
    }

    private function pagar(Orden $pedido, array $extra = [], ?string $numero = null)
    {
        $cuerpo = array_merge([
            'pedido_id' => $pedido->id,
            'metodo' => 'tarjeta',
            'clave_idempotencia' => bin2hex(random_bytes(12)),
            'tarjeta' => $this->tarjeta($numero ?? '4242 4242 4242 4242'),
        ], $extra);

        return $this->postJson('/api/v1/client/pagos', $cuerpo);
    }

    // ------------------------------------------------------------------- autenticación
    public function test_pagar_sin_token_responde_401_y_no_registra_nada(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/client/pagos', ['pedido_id' => $pedido->id])->assertStatus(401);
        foreach (['pagos', 'pagos/usuario/'.$this->ana->id, 'pagos/1'] as $ruta) {
            $this->getJson("/api/v1/client/{$ruta}")->assertStatus(401);
        }
        $this->assertSame(0, Pago::count());
        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_token_invalido_responde_401(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer 999|tokeninventado')->postJson('/api/v1/client/pagos', [])->assertStatus(401);
    }

    // ------------------------------------------------------------------- pago aprobado
    public function test_pago_aprobado_registra_transaccion_y_actualiza_el_pedido(): void
    {
        $pedido = $this->pedidoDe($this->ana);   // total 201.00
        $this->assertTrue($pedido->esPagable());

        $r = $this->como($this->ana)->pagar($pedido, ['monto' => 201.00]);
        $r->assertStatus(201)
            ->assertJsonPath('data.estado', 'aprobado')
            ->assertJsonPath('data.usuario_id', $this->ana->id)
            ->assertJsonPath('data.pedido_id', $pedido->id)
            ->assertJsonPath('data.monto', 201)
            ->assertJsonPath('data.metodo', 'tarjeta')
            ->assertJsonPath('data.tarjeta.ultimos4', '4242')
            ->assertJsonPath('data.tarjeta.marca', 'visa')
            ->assertJsonPath('data.pedido.estado', 'pagada')
            ->assertJsonPath('message', "Pago aprobado. Tu pedido {$pedido->folio} quedó pagado.");
        $this->assertMatchesRegularExpression('/^TXN-\d{9}$/', $r->json('data.numero_transaccion'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $r->json('data.fecha'));
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2}$/', $r->json('data.hora'));
        $this->assertSame('succeeded', $r->json('data.respuesta_pasarela.status'));

        $pago = Pago::firstOrFail();
        $this->assertSame($this->ana->id, $pago->usuario_id);
        $this->assertSame($pedido->id, $pago->orden_id);
        $this->assertSame('aprobado', $pago->estado);
        $this->assertNotNull($pago->fecha_pago);
        $this->assertNotNull($pago->hora_pago);
        $this->assertSame(config('pagos.nombre'), $pago->pasarela);

        $p = $pedido->fresh();
        $this->assertSame('pagada', $p->estado);
        $this->assertSame('pagado', $p->estado_pago);
        $this->assertSame('tarjeta', $p->metodo_pago);
        $this->assertSame($pago->numero_transaccion, $p->confirmacion_transaccion);
        $this->assertSame($pago->referencia_pasarela, $p->referencia_bancaria);
        $this->assertNotNull($p->fecha_pago);
        $this->assertFalse($p->esCancelable());
    }

    public function test_nunca_se_guarda_el_numero_completo_ni_el_cvv(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->pagar($pedido, [], '4242424242424242')->assertStatus(201);

        $volcado = json_encode(Pago::firstOrFail()->getAttributes());
        $this->assertStringNotContainsString('4242424242424242', $volcado);
        $this->assertStringNotContainsString('"cvv"', $volcado);
        $this->assertStringNotContainsString('123', json_encode(Pago::first()->respuesta_pasarela['payment_method_details']));
    }

    public function test_paypal_y_transferencia_se_aprueban(): void
    {
        $this->como($this->ana);
        $a = $this->pedidoDe($this->ana, 1);
        $this->postJson('/api/v1/client/pagos', ['pedido_id' => $a->id, 'metodo' => 'paypal', 'cuenta' => 'ana@correo.mx', 'clave_idempotencia' => 'paypal-clave-0000001'])
            ->assertStatus(201)->assertJsonPath('data.metodo', 'paypal')->assertJsonPath('data.metodo_etiqueta', 'PayPal');

        $b = $this->pedidoDe($this->ana, 1);
        $this->postJson('/api/v1/client/pagos', ['pedido_id' => $b->id, 'metodo' => 'transferencia', 'clave_idempotencia' => 'transf-clave-0000001'])
            ->assertStatus(201)->assertJsonPath('data.metodo', 'transferencia')->assertJsonPath('data.tarjeta', null);

        $this->assertSame(['pagada', 'pagada'], [$a->fresh()->estado, $b->fresh()->estado]);
    }

    public function test_paypal_rechazado_por_la_cuenta(): void
    {
        $pedido = $this->pedidoDe($this->ana, 1);
        $this->como($this->ana)->postJson('/api/v1/client/pagos', ['pedido_id' => $pedido->id, 'metodo' => 'paypal', 'cuenta' => 'rechazo@correo.mx', 'clave_idempotencia' => 'paypal-clave-0000002'])
            ->assertStatus(402)->assertJsonPath('data.estado', 'rechazado');
        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    // ------------------------------------------------------------------- rechazos y errores
    public function test_pago_rechazado_deja_registro_y_el_pedido_sigue_pendiente(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $r = $this->como($this->ana)->pagar($pedido, [], '4000 0000 0000 0002');
        $r->assertStatus(402)->assertJsonPath('data.estado', 'rechazado')->assertJsonPath('data.codigo_respuesta', 'card_declined')
            ->assertJsonPath('data.fecha', null);
        $this->assertStringContainsString('Pago rechazado', $r->json('message'));
        $this->assertStringContainsString('rechazada por el banco', $r->json('message'));

        $this->assertSame('rechazado', Pago::firstOrFail()->estado);
        $this->assertSame('pendiente', $pedido->fresh()->estado);
        $this->assertSame('sin_pago', $pedido->fresh()->estado_pago);

        // se puede reintentar con otra tarjeta
        $this->pagar($pedido)->assertStatus(201);
        $this->assertSame('pagada', $pedido->fresh()->estado);
        $this->assertSame(2, Pago::count());
    }

    public function test_fondos_insuficientes(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $r = $this->como($this->ana)->pagar($pedido, [], '4000000000009995');
        $r->assertStatus(402)->assertJsonPath('data.codigo_respuesta', 'insufficient_funds');
        $this->assertStringContainsString('Fondos insuficientes', $r->json('message'));
        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_error_de_comunicacion_con_la_pasarela(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $r = $this->como($this->ana)->pagar($pedido, [], '4000000000000119');
        $r->assertStatus(503)->assertJsonPath('data.codigo_respuesta', 'gateway_unavailable');
        $this->assertStringContainsString('Error de comunicación', $r->json('message'));
        $this->assertSame('pendiente', $pedido->fresh()->estado);
        $this->assertSame('rechazado', Pago::firstOrFail()->estado);
        $this->pagar($pedido)->assertStatus(201);   // reintento posible
    }

    public function test_transaccion_duplicada_no_cobra_dos_veces(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana);
        $clave = 'clave-unica-123456789';
        $this->pagar($pedido, ['clave_idempotencia' => $clave])->assertStatus(201);

        $r = $this->pagar($pedido, ['clave_idempotencia' => $clave]);
        $r->assertStatus(409);
        $this->assertStringContainsString('Transacción duplicada', $r->json('message'));
        $this->assertSame(1, Pago::count());

        // la misma clave de otro usuario tampoco procede ni revela datos
        $otro = $this->pedidoDe($this->luis);
        $this->como($this->luis)->pagar($otro, ['clave_idempotencia' => $clave])->assertStatus(409)->assertJsonMissingPath('data');
        $this->assertSame(1, Pago::count());
    }

    public function test_pedido_ya_pagado_no_se_vuelve_a_pagar(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->pagar($pedido)->assertStatus(201);

        $r = $this->pagar($pedido);
        $r->assertStatus(409)->assertJsonPath('message', 'Este pedido ya fue pagado.');
        $this->assertSame(1, Pago::count());
    }

    public function test_pedido_cancelado_no_se_puede_pagar(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $pedido->cancelar();

        $this->como($this->ana)->pagar($pedido)->assertStatus(409)->assertJsonPath('message', 'El pedido está cancelado: no se puede pagar.');
        $this->assertSame(0, Pago::count());
    }

    public function test_pedido_pagado_ya_no_se_puede_cancelar(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->pagar($pedido)->assertStatus(201);
        $this->deleteJson("/api/v1/client/pedidos/{$pedido->id}")->assertStatus(403);
        $this->assertSame('pagada', $pedido->fresh()->estado);
    }

    public function test_pedido_confirmado_tambien_se_puede_pagar(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->patchJson("/api/v1/client/pedidos/{$pedido->id}/confirmar")->assertOk();
        $this->pagar($pedido)->assertStatus(201);
        $this->assertSame('pagada', $pedido->fresh()->estado);
    }

    // ------------------------------------------------------------------- propiedad y existencia
    public function test_pedido_inexistente_responde_404(): void
    {
        $this->como($this->ana)->postJson('/api/v1/client/pagos', ['pedido_id' => 99999, 'metodo' => 'transferencia', 'clave_idempotencia' => 'inexistente-0000001'])
            ->assertStatus(404)->assertJsonPath('message', 'El pedido solicitado no existe.');
        $this->assertSame(0, Pago::count());
    }

    public function test_no_se_puede_pagar_el_pedido_de_otro_usuario(): void
    {
        $ajeno = $this->pedidoDe($this->luis);
        $r = $this->como($this->ana)->pagar($ajeno);
        $r->assertStatus(403)->assertJsonPath('message', 'No tienes autorización para pagar un pedido que pertenece a otro usuario.');
        $this->assertSame(0, Pago::count());
        $this->assertSame('pendiente', $ajeno->fresh()->estado);
    }

    // ------------------------------------------------------------------- validaciones
    public function test_monto_distinto_al_total_del_pedido_se_rechaza(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $r = $this->como($this->ana)->pagar($pedido, ['monto' => 1.00]);
        $r->assertStatus(422);
        $this->assertStringContainsString('no coincide con el total', $r->json('message'));
        $this->assertSame(0, Pago::count());
    }

    public function test_el_monto_cobrado_siempre_es_el_total_del_pedido(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->pagar($pedido)->assertStatus(201)->assertJsonPath('data.monto', 201);
        $this->assertSame('201.00', (string) Pago::first()->monto);
    }

    public function test_campos_que_el_usuario_no_puede_modificar_se_rechazan(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->pagar($pedido, [
            'usuario_id' => $this->luis->id, 'estado' => 'aprobado', 'numero_transaccion' => 'TXN-000000001',
            'fecha_pago' => '2020-01-01', 'referencia' => 'MIA',
        ])->assertStatus(422)->assertJsonValidationErrors(['usuario_id', 'estado', 'numero_transaccion', 'fecha_pago', 'referencia']);
        $this->assertSame(0, Pago::count());
    }

    public function test_validaciones_de_datos_de_pago(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana);

        $this->postJson('/api/v1/client/pagos', [])->assertStatus(422)->assertJsonValidationErrors(['pedido_id', 'metodo', 'clave_idempotencia']);
        $this->postJson('/api/v1/client/pagos', ['pedido_id' => $pedido->id, 'metodo' => 'bitcoin', 'clave_idempotencia' => 'abcdefghijklmnop12'])->assertStatus(422)->assertJsonValidationErrors(['metodo']);
        $this->postJson('/api/v1/client/pagos', ['pedido_id' => $pedido->id, 'metodo' => 'tarjeta', 'clave_idempotencia' => 'abcdefghijklmnop12'])->assertStatus(422)->assertJsonValidationErrors(['tarjeta']);
        $this->postJson('/api/v1/client/pagos', ['pedido_id' => $pedido->id, 'metodo' => 'paypal', 'clave_idempotencia' => 'abcdefghijklmnop12'])->assertStatus(422)->assertJsonValidationErrors(['cuenta']);

        $malo = fn (array $t) => $this->postJson('/api/v1/client/pagos', ['pedido_id' => $pedido->id, 'metodo' => 'tarjeta', 'clave_idempotencia' => 'abcdefghijklmnop12', 'tarjeta' => array_merge($this->tarjeta(), $t)]);
        $malo(['numero' => '1234 5678 9012 3456'])->assertStatus(422)->assertJsonValidationErrors(['tarjeta.numero']);   // Luhn
        $malo(['numero' => 'abcd'])->assertStatus(422)->assertJsonValidationErrors(['tarjeta.numero']);
        $malo(['vencimiento' => '01/20'])->assertStatus(422)->assertJsonValidationErrors(['tarjeta.vencimiento']);          // vencida
        $malo(['vencimiento' => '13/30'])->assertStatus(422)->assertJsonValidationErrors(['tarjeta.vencimiento']);
        $malo(['cvv' => '12'])->assertStatus(422)->assertJsonValidationErrors(['tarjeta.cvv']);
        $malo(['titular' => ''])->assertStatus(422)->assertJsonValidationErrors(['tarjeta.titular']);
        $this->assertSame(0, Pago::count());
    }

    // ------------------------------------------------------------------- historial
    public function test_historial_propio_y_bloqueo_de_historial_ajeno(): void
    {
        $a1 = $this->pedidoDe($this->ana);
        $a2 = $this->pedidoDe($this->ana);
        $l1 = $this->pedidoDe($this->luis);
        $this->como($this->ana)->pagar($a1)->assertStatus(201);
        $this->pagar($a2, [], '4000000000000002')->assertStatus(402);
        $this->como($this->luis)->pagar($l1)->assertStatus(201);

        $this->como($this->ana);
        $r = $this->getJson("/api/v1/client/pagos/usuario/{$this->ana->id}")->assertOk();
        $this->assertCount(2, $r->json('data'));
        $this->assertSame([$this->ana->id], array_values(array_unique(array_column($r->json('data'), 'usuario_id'))));
        $r->assertJsonStructure(['data' => [['id', 'pedido' => ['folio'], 'numero_transaccion', 'metodo', 'monto', 'estado', 'fecha', 'hora']], 'links', 'meta']);

        $this->getJson("/api/v1/client/pagos/usuario/{$this->ana->id}?estado=aprobado")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/client/pagos?estado=inventado')->assertStatus(422);
        $this->getJson('/api/v1/client/pagos')->assertOk()->assertJsonCount(2, 'data');

        // historial y pago de otro usuario
        $this->getJson("/api/v1/client/pagos/usuario/{$this->luis->id}")->assertStatus(403)
            ->assertJsonPath('message', 'No tienes autorización para consultar los pagos de otro usuario.');
        $ajeno = Pago::where('usuario_id', $this->luis->id)->firstOrFail();
        $this->getJson("/api/v1/client/pagos/{$ajeno->id}")->assertStatus(403);
        $propio = Pago::where('usuario_id', $this->ana->id)->where('estado', 'aprobado')->firstOrFail();
        $this->getJson("/api/v1/client/pagos/{$propio->id}")->assertOk()->assertJsonPath('data.numero_transaccion', $propio->numero_transaccion);
        $this->getJson('/api/v1/client/pagos/99999')->assertStatus(404);
    }

    public function test_pedido_y_panel_reflejan_el_pago(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana);
        $this->getJson("/api/v1/client/pedidos/{$pedido->id}")->assertOk()->assertJsonPath('data.pagable', true)->assertJsonPath('data.pago.estado', 'sin_pago');

        $this->pagar($pedido)->assertStatus(201);
        $d = $this->getJson("/api/v1/client/pedidos/{$pedido->id}")->assertOk()
            ->assertJsonPath('data.estado', 'pagada')->assertJsonPath('data.pagable', false)
            ->assertJsonPath('data.pago.estado', 'pagado')->assertJsonPath('data.pago.metodo', 'tarjeta');
        $this->assertStringStartsWith('TXN-', $d->json('data.pago.confirmacion_transaccion'));

        $this->getJson('/api/v1/client/panel')->assertOk()
            ->assertJsonPath('data.pagos.aprobados', 1)->assertJsonPath('data.pagos.monto_pagado', 201)->assertJsonPath('data.pedidos.pagados', 1);
        $this->getJson('/api/v1/client/pedidos?estado=pagada')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_la_respuesta_nunca_expone_datos_de_tarjeta(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $r = $this->como($this->ana)->pagar($pedido);
        $texto = $r->getContent();
        $this->assertStringNotContainsString('4242424242424242', $texto);
        $this->assertStringNotContainsString('4242 4242', $texto);
        $this->assertStringNotContainsString('cvv', strtolower($texto));
    }

    // ------------------------------------------------------------------- administrador
    public function test_admin_avanza_un_pedido_pagado_pero_no_lo_marca_pagado_a_mano(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->como($this->ana)->pagar($pedido)->assertStatus(201);

        $admin = \App\Models\Administrador::where('nivel', '>=', 2)->firstOrFail();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($admin, ['admin']);

        $this->patchJson("/api/v1/admin/pedidos/{$pedido->id}", ['estado' => 'cancelada'])->assertStatus(409);        // pagado: no se cancela
        $this->patchJson("/api/v1/admin/pedidos/{$pedido->id}", ['estado' => 'enviada'])->assertOk();
        $this->assertSame('enviada', $pedido->fresh()->estado);
        $this->patchJson("/api/v1/admin/pedidos/{$pedido->id}", ['estado' => 'en_preparacion'])->assertStatus(409);     // no retrocede
        $this->patchJson("/api/v1/admin/pedidos/{$pedido->id}", ['estado' => 'completada'])->assertOk();

        $otro = $this->pedidoDe($this->luis);
        $this->patchJson("/api/v1/admin/pedidos/{$otro->id}", ['estado' => 'pagada'])->assertStatus(422);               // solo la pasarela
        $this->patchJson("/api/v1/admin/pedidos/{$otro->id}", ['estado' => 'enviada'])->assertStatus(409);              // sin pago
        $this->assertSame('pendiente', $otro->fresh()->estado);
    }
}
