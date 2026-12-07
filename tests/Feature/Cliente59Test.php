<?php

namespace Tests\Feature;

use App\Models\Apartado;
use App\Models\Carrito;
use App\Models\Orden;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Servicio;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Actividad 5.9 · Pedidos, apartados y reservaciones del usuario final autenticado.
 * Cubre: acceso sin token (401), dueño tomado del token, propiedad de datos (403), validaciones,
 * disponibilidad y conflictos, expiración, sincronización de datos temporales y campos de pago.
 */
class Cliente59Test extends TestCase
{
    use RefreshDatabase;

    private Usuario $ana;
    private Usuario $luis;
    private Producto $p1;
    private Producto $p2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->ana = Usuario::where('email', 'cliente1@example.com')->firstOrFail();
        $this->luis = Usuario::where('email', 'cliente2@example.com')->firstOrFail();
        [$this->p1, $this->p2] = Producto::orderBy('id')->skip(2)->take(2)->get()->all();
        $this->p1->update(['stock' => 5, 'precio' => 100.50]);
        $this->p2->update(['stock' => 3, 'precio' => 40.00]);
    }

    private function como(Usuario $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u, ['cliente']);

        return $this;
    }

    private function diaHabil(int $minimo = 1): string
    {
        $f = Carbon::today()->addDays($minimo);
        while ($f->isWeekend()) {
            $f->addDay();
        }

        return $f->toDateString();
    }

    private function sabado(): string
    {
        return Carbon::today()->next(Carbon::SATURDAY)->toDateString();
    }

    // ------------------------------------------------------------------- acceso y token
    public function test_rutas_privadas_sin_token_responden_401(): void
    {
        $this->app['auth']->forgetGuards();
        foreach ([
            ['get', 'panel'], ['post', 'sincronizar'], ['get', 'pedidos'], ['post', 'pedidos'], ['get', 'pedidos/usuario/1'],
            ['get', 'pedidos/1'], ['patch', 'pedidos/1/confirmar'], ['delete', 'pedidos/1'], ['get', 'apartados'], ['post', 'apartados'],
            ['get', 'reservaciones'], ['post', 'reservaciones'], ['delete', 'reservaciones/1'],
        ] as [$metodo, $ruta]) {
            $this->json($metodo, "/api/v1/client/{$ruta}")->assertStatus(401);
        }
    }

    public function test_token_de_administrador_no_sirve_en_el_area_de_clientes(): void
    {
        $this->app['auth']->forgetGuards();
        $admin = \App\Models\Administrador::first();
        Sanctum::actingAs($admin, ['admin']);
        $this->getJson('/api/v1/client/pedidos')->assertStatus(403);
    }

    public function test_token_expirado_responde_401(): void
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/client/login', ['email' => 'cliente1@example.com', 'password' => 'cliente123'])->assertOk()->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/client/pedidos')->assertOk();

        \Laravel\Sanctum\PersonalAccessToken::query()->update(['created_at' => now()->subDays(2)]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/client/pedidos')->assertStatus(401);
    }

    public function test_perfil_devuelve_id_nombre_y_correo_del_token(): void
    {
        $this->como($this->ana)->getJson('/api/v1/client/perfil')
            ->assertOk()->assertJsonPath('data.id', $this->ana->id)->assertJsonPath('data.email', 'cliente1@example.com');
    }

    // ------------------------------------------------------------------- pedidos
    public function test_crea_pedido_a_nombre_del_usuario_del_token_con_precios_de_la_bd(): void
    {
        $r = $this->como($this->ana)->postJson('/api/v1/client/pedidos', [
            'usuario_id' => $this->luis->id,                        // se ignora
            'items' => [
                ['producto_id' => $this->p1->id, 'cantidad' => 2, 'precio' => 1],   // el precio enviado se ignora
                ['producto_id' => $this->p2->id, 'cantidad' => 1],
            ],
            'observaciones' => 'Paso el viernes',
        ])->assertCreated();

        $r->assertJsonPath('data.usuario_id', $this->ana->id)
            ->assertJsonPath('data.estado', 'pendiente')
            ->assertJsonPath('data.total', 241)                       // 2 × 100.50 + 40.00
            ->assertJsonPath('data.observaciones', 'Paso el viernes')
            ->assertJsonPath('data.items.0.precio_unitario', 100.5)
            ->assertJsonPath('data.items.0.importe', 201)
            ->assertJsonPath('data.pago.estado', 'sin_pago');
        $this->assertStringStartsWith('PED-', $r->json('data.folio'));

        $this->assertSame(3, $this->p1->fresh()->stock);
        $this->assertSame(2, $this->p2->fresh()->stock);
        $this->assertDatabaseHas('ordenes', ['id' => $r->json('data.id'), 'usuario_id' => $this->ana->id]);
    }

    public function test_pedido_vacio_o_invalido_responde_422(): void
    {
        $this->como($this->ana);
        $this->postJson('/api/v1/client/pedidos', ['items' => []])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson('/api/v1/client/pedidos', [])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => 999999, 'cantidad' => 1]]])->assertStatus(422)->assertJsonValidationErrors('items.0.producto_id');
        $this->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 0]]])->assertStatus(422)->assertJsonValidationErrors('items.0.cantidad');
        $this->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 1.5]]])->assertStatus(422);
        $this->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 1]], 'observaciones' => str_repeat('x', 256)])->assertStatus(422)->assertJsonValidationErrors('observaciones');
        $this->assertSame(5, $this->p1->fresh()->stock);
    }

    public function test_pedido_sin_stock_suficiente_responde_422_y_no_descuenta(): void
    {
        $this->como($this->ana)->postJson('/api/v1/client/pedidos', ['items' => [
            ['producto_id' => $this->p2->id, 'cantidad' => 1],
            ['producto_id' => $this->p1->id, 'cantidad' => 6],
        ]])->assertStatus(422)->assertJsonValidationErrors('items.1.cantidad');

        $this->assertSame(3, $this->p2->fresh()->stock);
        $this->assertSame(5, $this->p1->fresh()->stock);
    }

    public function test_cada_usuario_solo_consulta_sus_pedidos(): void
    {
        $this->como($this->ana)->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 1]]])->assertCreated();
        $idLuis = Orden::propios($this->luis->id)->first()->id;
        $idAna = Orden::propios($this->ana->id)->latest('id')->first()->id;

        $lista = $this->como($this->ana)->getJson('/api/v1/client/pedidos')->assertOk();
        $this->assertNotContains($idLuis, collect($lista->json('data'))->pluck('id')->all());
        $this->assertContains($idAna, collect($lista->json('data'))->pluck('id')->all());

        $this->como($this->ana)->getJson("/api/v1/client/pedidos/{$idAna}")->assertOk();
        $this->como($this->ana)->getJson("/api/v1/client/pedidos/{$idLuis}")->assertStatus(403);
        $this->como($this->ana)->getJson('/api/v1/client/pedidos/999999')->assertStatus(404);
    }

    public function test_pedidos_por_usuario_exige_que_el_id_sea_el_del_token(): void
    {
        $this->como($this->ana)->getJson("/api/v1/client/pedidos/usuario/{$this->ana->id}")->assertOk()->assertJsonStructure(['data', 'links', 'meta']);
        $this->como($this->ana)->getJson("/api/v1/client/pedidos/usuario/{$this->luis->id}")
            ->assertStatus(403)->assertJsonPath('message', 'No tienes autorización para consultar los pedidos de otro usuario.');
    }

    public function test_confirmar_pedido_deja_el_pago_en_espera_y_solo_aplica_a_pendientes(): void
    {
        $id = $this->como($this->ana)->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 1]]])->json('data.id');

        $this->como($this->luis)->patchJson("/api/v1/client/pedidos/{$id}/confirmar")->assertStatus(403);
        $this->como($this->ana)->patchJson("/api/v1/client/pedidos/{$id}/confirmar")
            ->assertOk()->assertJsonPath('data.estado', 'confirmada')->assertJsonPath('data.pago.estado', 'pendiente')->assertJsonPath('data.cancelable', true);
        $this->como($this->ana)->patchJson("/api/v1/client/pedidos/{$id}/confirmar")->assertStatus(409);
        $this->como($this->ana)->patchJson('/api/v1/client/pedidos/999999/confirmar')->assertStatus(404);
    }

    public function test_cancelar_pedido_devuelve_stock_y_respeta_la_propiedad(): void
    {
        $id = $this->como($this->ana)->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 2]]])->json('data.id');
        $this->assertSame(3, $this->p1->fresh()->stock);

        $this->como($this->luis)->deleteJson("/api/v1/client/pedidos/{$id}")->assertStatus(403);
        $this->como($this->ana)->deleteJson("/api/v1/client/pedidos/{$id}")->assertOk()->assertJsonPath('data.estado', 'cancelada');
        $this->assertSame(5, $this->p1->fresh()->stock);
        $this->como($this->ana)->deleteJson("/api/v1/client/pedidos/{$id}")->assertStatus(403); // ya no es cancelable
    }

    public function test_generar_pedido_quita_esos_productos_del_carrito_guardado(): void
    {
        $carrito = Carrito::firstOrCreate(['usuario_id' => $this->ana->id]);
        $carrito->items()->create(['producto_id' => $this->p1->id, 'cantidad' => 2]);
        $carrito->items()->create(['producto_id' => $this->p2->id, 'cantidad' => 1]);

        $this->como($this->ana)->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 2]]])->assertCreated();

        $this->assertDatabaseMissing('carrito_items', ['carrito_id' => $carrito->id, 'producto_id' => $this->p1->id]);
        $this->assertDatabaseHas('carrito_items', ['carrito_id' => $carrito->id, 'producto_id' => $this->p2->id]);
    }

    public function test_el_administrador_puede_completar_un_pedido_confirmado(): void
    {
        $id = $this->como($this->ana)->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 1]]])->json('data.id');
        $this->como($this->ana)->patchJson("/api/v1/client/pedidos/{$id}/confirmar")->assertOk();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(\App\Models\Administrador::first(), ['admin']);
        $this->patchJson("/api/v1/admin/pedidos/{$id}", ['estado' => 'completada'])->assertOk();
        $this->assertSame('completada', Orden::find($id)->estado);
    }

    // ------------------------------------------------------------------- apartados
    private function apartar(array $extra = [])
    {
        return $this->postJson('/api/v1/client/apartados', array_merge([
            'producto_id' => $this->p1->id, 'cantidad' => 2, 'fecha_limite' => $this->diaHabil(3), 'notas' => 'Lo recojo yo',
        ], $extra));
    }

    public function test_crea_apartado_asociado_al_usuario_y_descuenta_stock(): void
    {
        $r = $this->como($this->ana)->apartar()->assertCreated();
        $r->assertJsonPath('data.usuario_id', $this->ana->id)
            ->assertJsonPath('data.estado', 'pendiente')
            ->assertJsonPath('data.cantidad', 2)
            ->assertJsonPath('data.vigente', true)
            ->assertJsonPath('data.importe', 201)
            ->assertJsonPath('data.pago.estado', 'sin_pago');
        $this->assertSame(3, $this->p1->fresh()->stock);
    }

    public function test_apartado_valida_fecha_cantidad_y_producto(): void
    {
        $this->como($this->ana);
        $this->apartar(['fecha_limite' => Carbon::yesterday()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('fecha_limite');
        $this->apartar(['fecha_limite' => Carbon::today()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('fecha_limite');
        $this->apartar(['fecha_limite' => Carbon::today()->addDays(20)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('fecha_limite');
        $this->apartar(['fecha_limite' => 'mañana'])->assertStatus(422)->assertJsonValidationErrors('fecha_limite');
        $this->apartar(['cantidad' => 0])->assertStatus(422)->assertJsonValidationErrors('cantidad');
        $this->apartar(['cantidad' => 11])->assertStatus(422)->assertJsonValidationErrors('cantidad');
        $this->apartar(['producto_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('producto_id');
        $this->postJson('/api/v1/client/apartados', [])->assertStatus(422)->assertJsonValidationErrors(['producto_id', 'cantidad', 'fecha_limite']);
        $this->assertSame(5, $this->p1->fresh()->stock);
    }

    public function test_apartado_sin_disponibilidad_o_duplicado_responde_409(): void
    {
        $this->como($this->ana);
        $this->apartar(['cantidad' => 6])->assertStatus(409);                       // solo hay 5
        $this->p2->update(['stock' => 0]);
        $this->apartar(['producto_id' => $this->p2->id, 'cantidad' => 1])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'agotado'));

        $this->apartar()->assertCreated();
        $this->apartar(['cantidad' => 1])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'apartado vigente'));
        $this->assertSame(3, $this->p1->fresh()->stock);
    }

    public function test_confirmar_y_cancelar_apartado_con_propiedad_de_datos(): void
    {
        $id = $this->como($this->ana)->apartar()->json('data.id');

        $this->como($this->luis)->getJson("/api/v1/client/apartados/{$id}")->assertStatus(403);
        $this->como($this->luis)->patchJson("/api/v1/client/apartados/{$id}/confirmar")->assertStatus(403);
        $this->como($this->luis)->deleteJson("/api/v1/client/apartados/{$id}")->assertStatus(403);
        $this->como($this->luis)->getJson('/api/v1/client/apartados/999999')->assertStatus(404);
        $this->assertEmpty($this->como($this->luis)->getJson('/api/v1/client/apartados')->assertOk()->json('data'));

        $this->como($this->ana)->patchJson("/api/v1/client/apartados/{$id}/confirmar")->assertOk()->assertJsonPath('data.estado', 'confirmado');
        $this->como($this->ana)->patchJson("/api/v1/client/apartados/{$id}/confirmar")->assertStatus(409);

        $this->como($this->ana)->deleteJson("/api/v1/client/apartados/{$id}")->assertOk()->assertJsonPath('data.estado', 'cancelado');
        $this->assertSame(5, $this->p1->fresh()->stock);
        $this->como($this->ana)->deleteJson("/api/v1/client/apartados/{$id}")->assertStatus(409);
    }

    public function test_apartado_vencido_se_marca_expirado_y_devuelve_el_stock(): void
    {
        $id = $this->como($this->ana)->apartar()->json('data.id');
        $this->assertSame(3, $this->p1->fresh()->stock);

        Apartado::whereKey($id)->update(['fecha_limite' => now()->subHour()]);

        $this->como($this->ana)->getJson('/api/v1/client/apartados')->assertOk()->assertJsonPath('data.0.estado', 'expirado')->assertJsonPath('data.0.vigente', false);
        $this->assertSame(5, $this->p1->fresh()->stock);
        $this->como($this->ana)->patchJson("/api/v1/client/apartados/{$id}/confirmar")->assertStatus(409);
        $this->como($this->ana)->apartar()->assertCreated(); // ya puede volver a apartar el producto
    }

    public function test_comando_expirar_apartados(): void
    {
        $id = $this->como($this->ana)->apartar()->json('data.id');
        Apartado::whereKey($id)->update(['fecha_limite' => now()->subMinute()]);

        $this->artisan('apartados:expirar')->expectsOutput('Apartados expirados: 1')->assertExitCode(0);
        $this->assertSame('expirado', Apartado::find($id)->estado);
        $this->assertSame(5, $this->p1->fresh()->stock);
    }

    // ------------------------------------------------------------------- servicios y reservaciones
    private function servicio(string $nombre = 'Recolección de pedido'): Servicio
    {
        return Servicio::where('nombre', $nombre)->firstOrFail();
    }

    private function reservar(array $extra = [])
    {
        return $this->postJson('/api/v1/client/reservaciones', array_merge([
            'servicio_id' => $this->servicio()->id, 'fecha' => $this->diaHabil(2), 'hora' => '10:00', 'observaciones' => 'Voy con mi mamá',
        ], $extra));
    }

    public function test_servicios_y_disponibilidad_son_publicos(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/client/servicios')->assertOk()->assertJsonCount(3, 'data');

        $s = $this->servicio();
        $this->getJson("/api/v1/client/servicios/{$s->id}/disponibilidad?fecha={$this->diaHabil(2)}")
            ->assertOk()->assertJsonCount(7, 'data.horarios')->assertJsonPath('data.horarios.0.disponibles', $s->cupo_por_horario);
        $this->getJson("/api/v1/client/servicios/{$s->id}/disponibilidad?fecha={$this->sabado()}")->assertStatus(422)->assertJsonValidationErrors('fecha');
        $this->getJson("/api/v1/client/servicios/{$s->id}/disponibilidad")->assertStatus(422);
        $this->getJson('/api/v1/client/servicios/999/disponibilidad?fecha='.$this->diaHabil(2))->assertStatus(404);
    }

    public function test_crea_reservacion_confirmada_con_codigo(): void
    {
        $r = $this->como($this->ana)->reservar()->assertCreated();
        $r->assertJsonPath('data.usuario_id', $this->ana->id)->assertJsonPath('data.estado', 'confirmada')
            ->assertJsonPath('data.hora', '10:00')->assertJsonPath('data.servicio.nombre', 'Recolección de pedido')
            ->assertJsonPath('data.observaciones', 'Voy con mi mamá')->assertJsonPath('data.pago.estado', 'sin_pago');
        $this->assertSame('RES-'.str_pad((string) $r->json('data.id'), 6, '0', STR_PAD_LEFT), $r->json('data.codigo'));
    }

    public function test_reservacion_valida_datos_obligatorios_fecha_y_horario(): void
    {
        $this->como($this->ana);
        $this->postJson('/api/v1/client/reservaciones', [])->assertStatus(422)->assertJsonValidationErrors(['servicio_id', 'fecha', 'hora']);
        $this->reservar(['fecha' => Carbon::yesterday()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('fecha');
        $this->reservar(['fecha' => Carbon::today()->addDays(60)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('fecha');
        $this->reservar(['fecha' => $this->sabado()])->assertStatus(422)->assertJsonValidationErrors('fecha');
        $this->reservar(['hora' => '03:00'])->assertStatus(422)->assertJsonValidationErrors('hora');
        $this->reservar(['servicio_id' => 999])->assertStatus(422)->assertJsonValidationErrors('servicio_id');
        $this->reservar(['observaciones' => str_repeat('x', 256)])->assertStatus(422)->assertJsonValidationErrors('observaciones');
    }

    public function test_reservacion_duplicada_y_conflicto_de_horario_responden_409(): void
    {
        $this->como($this->ana)->reservar()->assertCreated();
        $this->como($this->ana)->reservar()->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'duplicada'));
        $otro = $this->servicio('Asesoría de tallas');
        $this->como($this->ana)->reservar(['servicio_id' => $otro->id])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Conflicto de horario'));
        $this->como($this->ana)->reservar(['hora' => '11:00'])->assertCreated(); // otro horario sí
    }

    public function test_reservacion_sin_disponibilidad_cuando_el_horario_llega_al_cupo(): void
    {
        $s = $this->servicio('Entrega de donativos');         // cupo 2
        $fecha = $this->diaHabil(2);
        $this->como($this->ana)->reservar(['servicio_id' => $s->id, 'fecha' => $fecha, 'hora' => '12:00'])->assertCreated();
        $this->como($this->luis)->reservar(['servicio_id' => $s->id, 'fecha' => $fecha, 'hora' => '12:00'])->assertCreated();

        $tercero = Usuario::create(['rol_id' => Rol::firstOrCreate(['nombre' => 'cliente'])->id, 'nombre' => 'Tercero', 'email' => 'tercero@example.com', 'password_hash' => bcrypt('x'), 'fecha_registro' => now()]);
        $this->como($tercero)->reservar(['servicio_id' => $s->id, 'fecha' => $fecha, 'hora' => '12:00'])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'disponibilidad'));

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/client/servicios/{$s->id}/disponibilidad?fecha={$fecha}")->assertOk()
            ->assertJsonPath('data.horarios.3.hora', '12:00')->assertJsonPath('data.horarios.3.disponible', false)->assertJsonPath('data.horarios.3.disponibles', 0);
    }

    public function test_consultar_y_cancelar_reservaciones_respeta_la_propiedad(): void
    {
        $id = $this->como($this->ana)->reservar()->json('data.id');

        $this->como($this->luis)->getJson("/api/v1/client/reservaciones/{$id}")->assertStatus(403);
        $this->como($this->luis)->deleteJson("/api/v1/client/reservaciones/{$id}")->assertStatus(403);
        $this->assertEmpty($this->como($this->luis)->getJson('/api/v1/client/reservaciones')->assertOk()->json('data'));
        $this->como($this->ana)->getJson('/api/v1/client/reservaciones')->assertOk()->assertJsonPath('data.0.id', $id);

        $this->como($this->ana)->deleteJson("/api/v1/client/reservaciones/{$id}")->assertOk()->assertJsonPath('data.estado', 'cancelada');
        $this->como($this->ana)->deleteJson("/api/v1/client/reservaciones/{$id}")->assertStatus(409);
        $this->como($this->ana)->reservar()->assertCreated(); // el horario quedó libre otra vez
    }

    // ------------------------------------------------------------------- panel y sincronización
    public function test_panel_resume_las_operaciones_del_usuario(): void
    {
        $this->como($this->ana);
        $this->postJson('/api/v1/client/pedidos', ['items' => [['producto_id' => $this->p1->id, 'cantidad' => 1]]])->assertCreated();
        $this->apartar(['producto_id' => $this->p2->id, 'cantidad' => 1])->assertCreated();
        $this->reservar()->assertCreated();

        $this->getJson('/api/v1/client/panel')->assertOk()
            ->assertJsonPath('data.usuario.id', $this->ana->id)
            ->assertJsonPath('data.pedidos.total', 2)           // el del seeder + el nuevo
            ->assertJsonPath('data.pedidos.pendientes', 2)
            ->assertJsonPath('data.apartados.activos', 1)
            ->assertJsonPath('data.reservaciones.proximas', 1)
            ->assertJsonPath('data.reservaciones.siguiente.hora', '10:00');
    }

    public function test_sincronizar_asocia_carrito_favoritos_y_apartados_al_usuario(): void
    {
        $this->como($this->ana);
        $cuerpo = [
            'carrito' => [['producto_id' => $this->p1->id, 'cantidad' => 2], ['producto_id' => 999999, 'cantidad' => 1]],
            'favoritos' => [$this->p1->id, $this->p2->id, 999999],
            'apartados' => [
                ['producto_id' => $this->p2->id, 'cantidad' => 1, 'fecha_limite' => $this->diaHabil(3)],
                ['producto_id' => $this->p1->id, 'cantidad' => 1, 'fecha_limite' => Carbon::yesterday()->toDateString()],
            ],
        ];

        $r = $this->postJson('/api/v1/client/sincronizar', $cuerpo)->assertOk();
        $r->assertJsonPath('data.carrito.0.producto_id', $this->p1->id)->assertJsonPath('data.carrito.0.cantidad', 2)
            ->assertJsonCount(1, 'data.carrito')->assertJsonCount(1, 'data.carrito_descartados')
            ->assertJsonCount(2, 'data.favoritos')
            ->assertJsonPath('data.apartados.creados', 1)->assertJsonCount(1, 'data.apartados.omitidos');

        // Idempotente: repetir la llamada no duplica nada y el apartado repetido se informa como omitido.
        $r2 = $this->postJson('/api/v1/client/sincronizar', $cuerpo)->assertOk();
        $r2->assertJsonCount(1, 'data.carrito')->assertJsonPath('data.carrito.0.cantidad', 2)->assertJsonCount(2, 'data.favoritos')->assertJsonPath('data.apartados.creados', 0);
        $this->assertSame(1, Apartado::propios($this->ana->id)->count());

        // Gana la cantidad mayor y nunca se supera la existencia (5).
        $r3 = $this->postJson('/api/v1/client/sincronizar', ['carrito' => [['producto_id' => $this->p1->id, 'cantidad' => 9]]])->assertOk();
        $r3->assertJsonPath('data.carrito.0.cantidad', 5);
    }

    public function test_sincronizar_valida_el_formato(): void
    {
        $this->como($this->ana)->postJson('/api/v1/client/sincronizar', ['carrito' => [['producto_id' => 1, 'cantidad' => 0]], 'apartados' => [['producto_id' => 1, 'cantidad' => 1, 'fecha_limite' => 'x']]])
            ->assertStatus(422)->assertJsonValidationErrors(['carrito.0.cantidad', 'apartados.0.fecha_limite']);
    }
}
