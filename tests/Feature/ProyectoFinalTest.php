<?php

namespace Tests\Feature;

use App\Models\Orden;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Usuario;
use App\Services\Integraciones\Cloudinary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Proyecto Final · APIs de terceros (todas simuladas con Http::fake; no se llama a Internet):
 * reCAPTCHA, Google Sign-In (OAuth 2.0), Cloudinary (avatar) y Stripe (modo Sandbox) + seguridad de cada flujo.
 */
class ProyectoFinalTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $ana;
    private Usuario $luis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->ana = Usuario::where('email', 'cliente1@example.com')->firstOrFail();
        $this->luis = Usuario::where('email', 'cliente2@example.com')->firstOrFail();
        Producto::orderBy('id')->skip(2)->first()->update(['stock' => 20, 'precio' => 100.50]);
        config([
            'integraciones.google.client_id' => 'cliente-google.apps.googleusercontent.com',
            'integraciones.cloudinary' => ['cloud_name' => 'demo-nube', 'api_key' => '123456', 'api_secret' => 'secreto-cloud', 'folder' => 'bancoropa/avatares'],
            'integraciones.stripe.secret' => 'sk_test_123', 'integraciones.stripe.publishable' => 'pk_test_123', 'integraciones.stripe.webhook_secret' => 'whsec_test',
        ]);
    }

    /** Cada simulación reemplaza a la anterior (Http::fake acumula y gana la primera que coincide). */
    private function fakeHttp(array|callable|null $reglas = null): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($reglas);
    }

    private function como(Usuario $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u, ['cliente']);

        return $this;
    }

    private function pedidoDe(Usuario $u): Orden
    {
        return Orden::registrarPara($u, collect([['producto_id' => Producto::orderBy('id')->skip(2)->first()->id, 'cantidad' => 2]]), 'final'); // total 201.00
    }

    // =================================================================== reCAPTCHA
    private function recaptchaActivo(): void
    {
        config(['integraciones.recaptcha' => ['secret' => 'secreto-recaptcha', 'site_key' => 'sitio-recaptcha', 'enabled' => true]]);
    }

    private function registro(array $extra = [])
    {
        return $this->postJson('/api/v1/client/register', array_merge(['nombre' => 'Nuevo Cliente', 'email' => 'nuevo@correo.mx', 'password' => 'clave12345', 'password_confirmation' => 'clave12345'], $extra));
    }

    public function test_recaptcha_apagado_no_estorba_al_registro(): void
    {
        $this->fakeHttp();
        $this->registro()->assertStatus(201);
        Http::assertNothingSent();
    }

    public function test_recaptcha_exige_token_en_el_registro(): void
    {
        $this->recaptchaActivo();
        $this->fakeHttp();
        $this->registro()->assertStatus(422)->assertJsonValidationErrors(['captcha_token']);
        $this->assertNull(Usuario::where('email', 'nuevo@correo.mx')->first());
        Http::assertNothingSent();
    }

    public function test_recaptcha_valido_deja_registrar_y_se_valida_con_la_llave_secreta(): void
    {
        $this->recaptchaActivo();
        $this->fakeHttp(['www.google.com/recaptcha/api/siteverify' => Http::response(['success' => true])]);
        $this->registro(['captcha_token' => 'token-humano'])->assertStatus(201);
        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://www.google.com/recaptcha/api/siteverify'
            && $r['secret'] === 'secreto-recaptcha' && $r['response'] === 'token-humano');
    }

    public function test_recaptcha_rechaza_bots_y_fallas_de_google(): void
    {
        $this->recaptchaActivo();
        $this->fakeHttp(['www.google.com/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);
        $this->registro(['captcha_token' => 'token-bot'])->assertStatus(422)->assertJsonPath('errors.captcha_token.0', 'La verificación reCAPTCHA es obligatoria o expiró.');

        $this->fakeHttp(['www.google.com/*' => Http::response('error', 500)]);
        $this->registro(['captcha_token' => 'x'])->assertStatus(422);
        $this->assertNull(Usuario::where('email', 'nuevo@correo.mx')->first());
    }

    // =================================================================== Google Sign-In
    private function tokeninfo(array $cambios = []): array
    {
        return array_merge(['iss' => 'https://accounts.google.com', 'aud' => 'cliente-google.apps.googleusercontent.com', 'sub' => '1122334455', 'email' => 'maria@gmail.com',
            'email_verified' => 'true', 'name' => 'María Pérez', 'picture' => 'https://lh3.googleusercontent.com/a/foto', 'exp' => (string) (time() + 3000)], $cambios);
    }

    private function google(array $info = [], int $estado = 200)
    {
        $this->fakeHttp(['oauth2.googleapis.com/tokeninfo*' => Http::response($estado === 200 ? $this->tokeninfo($info) : ['error' => 'invalid_token'], $estado)]);

        return $this->postJson('/api/v1/client/auth/google', ['credential' => 'jwt-de-google']);
    }

    public function test_google_crea_la_cuenta_y_emite_un_token_sanctum_utilizable(): void
    {
        $r = $this->google();
        $r->assertStatus(201)->assertJsonPath('data.nuevo', true)->assertJsonPath('data.cliente.email', 'maria@gmail.com')
            ->assertJsonPath('data.cliente.rol', 'cliente')->assertJsonPath('data.cliente.proveedor_social', 'google');
        $token = $r->json('data.token');
        $this->assertSame('1122334455', Usuario::where('email', 'maria@gmail.com')->first()->social_id);
        $this->assertNull(Usuario::where('email', 'maria@gmail.com')->first()->password_hash);
        $this->assertStringNotContainsString('1122334455', $r->getContent());   // el social_id no sale en la API

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/client/perfil')->assertOk()->assertJsonPath('data.email', 'maria@gmail.com');
    }

    public function test_google_segunda_vez_inicia_sesion_sin_duplicar(): void
    {
        $this->google()->assertStatus(201);
        $this->google()->assertStatus(200)->assertJsonPath('data.nuevo', false);
        $this->assertSame(1, Usuario::where('email', 'maria@gmail.com')->count());
    }

    public function test_google_vincula_una_cuenta_existente_por_correo_verificado(): void
    {
        $this->google(['email' => 'cliente1@example.com', 'sub' => '999'])->assertStatus(200)->assertJsonPath('data.cliente.id', $this->ana->id);
        $this->assertSame('999', $this->ana->fresh()->social_id);
        $this->google(['email' => 'cliente1@example.com', 'sub' => '888'])->assertStatus(409);   // otra identidad Google, mismo correo
    }

    public function test_google_no_deja_entrar_a_cuentas_de_administrador_ni_deshabilitadas(): void
    {
        $admin = Usuario::where('rol_id', Rol::where('nombre', 'administrador')->value('id'))->first() ?? Usuario::where('rol_id', '!=', Rol::where('nombre', 'cliente')->value('id'))->firstOrFail();
        $this->google(['email' => $admin->email, 'sub' => '777'])->assertStatus(403);
        $this->luis->forceFill(['activo' => false])->save();
        $this->google(['email' => $this->luis->email, 'sub' => '666'])->assertStatus(403);
    }

    public function test_google_rechaza_credenciales_invalidas(): void
    {
        $this->google(['aud' => 'otra-app.apps.googleusercontent.com'])->assertStatus(401);
        $this->google(['iss' => 'https://evil.example.com'])->assertStatus(401);
        $this->google(['email_verified' => 'false'])->assertStatus(401);
        $this->google(['exp' => (string) (time() - 10)])->assertStatus(401);
        $this->google([], 400)->assertStatus(401);
        $this->postJson('/api/v1/client/auth/google', [])->assertStatus(422);
        $this->assertNull(Usuario::where('email', 'maria@gmail.com')->first());
        config(['integraciones.google.client_id' => null]);
        $this->postJson('/api/v1/client/auth/google', ['credential' => 'x'])->assertStatus(503);
    }

    public function test_cuenta_social_no_entra_con_contrasena(): void
    {
        $this->google()->assertStatus(201);
        $this->postJson('/api/v1/client/login', ['email' => 'maria@gmail.com', 'password' => 'cualquiera123'])->assertStatus(401);
    }

    // =================================================================== Cloudinary
    private function firmaEsperada(array $p): string
    {
        ksort($p);

        return sha1(collect($p)->map(fn ($v, $k) => "{$k}={$v}")->implode('&').'secreto-cloud');
    }

    public function test_cloudinary_entrega_la_firma_de_subida_sin_exponer_el_secreto(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/client/perfil/avatar/firma')->assertStatus(401);

        $r = $this->como($this->ana)->getJson('/api/v1/client/perfil/avatar/firma')->assertOk();
        $d = $r->json('data');
        $this->assertSame('demo-nube', $d['cloud_name']);
        $this->assertSame('https://api.cloudinary.com/v1_1/demo-nube/image/upload', $d['upload_url']);
        $this->assertSame('usuario_'.$this->ana->id, $d['public_id']);
        $this->assertSame($this->firmaEsperada(['folder' => $d['folder'], 'invalidate' => 'true', 'overwrite' => 'true', 'public_id' => $d['public_id'], 'timestamp' => $d['timestamp']]), $d['signature']);
        $this->assertStringNotContainsString('secreto-cloud', $r->getContent());
    }

    private function guardarAvatar(Usuario $u, array $cambios = [])
    {
        $publicId = 'bancoropa/avatares/usuario_'.$u->id;
        $version = 1733600000;
        $cuerpo = array_merge([
            'public_id' => $publicId, 'version' => $version, 'signature' => $this->firmaEsperada(['public_id' => $publicId, 'version' => $version]),
            'secure_url' => "https://res.cloudinary.com/demo-nube/image/upload/v{$version}/{$publicId}.jpg",
        ], $cambios);

        return $this->como($u)->putJson('/api/v1/client/perfil/avatar', $cuerpo);
    }

    public function test_cloudinary_guarda_el_avatar_y_devuelve_la_miniatura_transformada(): void
    {
        $r = $this->guardarAvatar($this->ana)->assertOk();
        $this->assertStringContainsString('res.cloudinary.com/demo-nube/image/upload/v1733600000/', $r->json('data.foto_url'));
        $this->assertStringContainsString('/image/upload/c_fill,w_160,h_160,g_face,q_auto,f_auto/v1733600000/', $r->json('data.foto_miniatura_url'));
        $this->assertNotNull($this->ana->fresh()->foto);
        $this->getJson('/api/v1/client/perfil')->assertOk()->assertJsonPath('data.foto_url', $r->json('data.foto_url'));
    }

    public function test_cloudinary_rechaza_firmas_falsas_imagenes_ajenas_y_urls_de_otro_sitio(): void
    {
        $this->guardarAvatar($this->ana, ['signature' => str_repeat('a', 40)])->assertStatus(422);
        $this->guardarAvatar($this->ana, ['secure_url' => 'https://evil.example.com/foto.jpg'])->assertStatus(422);
        $this->guardarAvatar($this->ana, ['secure_url' => 'https://res.cloudinary.com/otra-nube/image/upload/v1/bancoropa/avatares/usuario_'.$this->ana->id.'.jpg'])->assertStatus(422);
        $this->guardarAvatar($this->ana, ['public_id' => 'bancoropa/avatares/usuario_'.$this->luis->id])->assertStatus(403);   // foto de otro usuario
        $this->como($this->ana)->putJson('/api/v1/client/perfil/avatar', [])->assertStatus(422);
        $this->assertNull($this->ana->fresh()->foto);
    }

    public function test_cloudinary_elimina_el_avatar_y_sin_configurar_responde_503(): void
    {
        $this->guardarAvatar($this->ana)->assertOk();
        $this->fakeHttp(['api.cloudinary.com/*' => Http::response(['result' => 'ok'])]);
        $this->como($this->ana)->deleteJson('/api/v1/client/perfil/avatar')->assertOk()->assertJsonPath('data.foto_url', null);
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/image/destroy') && $r['public_id'] === 'bancoropa/avatares/usuario_'.$this->ana->id);

        config(['integraciones.cloudinary.api_secret' => null]);
        $this->getJson('/api/v1/client/perfil/avatar/firma')->assertStatus(503);
    }

    public function test_transformacion_dinamica_de_la_url(): void
    {
        $this->assertSame('https://res.cloudinary.com/x/image/upload/w_50/v1/a.jpg', Cloudinary::transformar('https://res.cloudinary.com/x/image/upload/v1/a.jpg', 'w_50'));
        $this->assertSame('https://otro.com/a.jpg', Cloudinary::transformar('https://otro.com/a.jpg'));
    }

    // =================================================================== Stripe (Sandbox)
    private function intentStripe(string $estado = 'requires_payment_method', array $extra = []): array
    {
        return array_merge(['id' => 'pi_3TEST', 'object' => 'payment_intent', 'status' => $estado, 'amount' => 20100, 'currency' => 'mxn', 'client_secret' => 'pi_3TEST_secret_abc',
            'livemode' => false, 'metadata' => ['pedido_id' => (string) ($this->pedidoId ?? 0)], 'latest_charge' => null, 'last_payment_error' => null], $extra);
    }

    private ?int $pedidoId = null;

    private function fakeStripe(string $estado = 'requires_payment_method', array $extra = []): void
    {
        $this->fakeHttp(function (ClientRequest $r) use ($estado, $extra) {
            if (str_contains($r->url(), 'api.stripe.com') && $r->method() === 'POST' && str_ends_with($r->url(), '/payment_intents')) {
                return Http::response($this->intentStripe('requires_payment_method'));
            }
            if (str_contains($r->url(), 'api.stripe.com') && $r->method() === 'GET') {
                return Http::response($this->intentStripe($estado, $extra));
            }
            if (str_contains($r->url(), '/cancel')) {
                return Http::response(['id' => 'pi_3TEST', 'status' => 'canceled']);
            }

            return Http::response([], 404);
        });
    }

    private function exitoso(): array
    {
        return ['latest_charge' => ['id' => 'ch_3TEST', 'receipt_url' => 'https://pay.stripe.com/receipts/x', 'payment_method_details' => ['card' => ['brand' => 'visa', 'last4' => '4242']]]];
    }

    private function iniciar(Orden $pedido, ?Usuario $u = null)
    {
        $this->pedidoId = $pedido->id;

        return $this->como($u ?? $this->ana)->postJson('/api/v1/client/pagos/stripe/intencion', ['pedido_id' => $pedido->id]);
    }

    public function test_stripe_crea_el_intento_con_el_monto_del_servidor_y_devuelve_el_client_secret(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $r = $this->iniciar($pedido)->assertOk();
        $r->assertJsonPath('data.client_secret', 'pi_3TEST_secret_abc')->assertJsonPath('data.publishable_key', 'pk_test_123')->assertJsonPath('data.monto', 201);
        $this->assertStringNotContainsString('sk_test_123', $r->getContent());

        Http::assertSent(fn (ClientRequest $q) => $q->method() === 'POST' && str_ends_with($q->url(), '/v1/payment_intents')
            && $q['amount'] === 20100 && $q['currency'] === 'mxn' && $q['metadata']['pedido_id'] === $pedido->id && $q->hasHeader('Idempotency-Key')
            && $q->hasHeader('Authorization'));
        $pago = Pago::firstOrFail();
        $this->assertSame(['procesando', $this->ana->id, $pedido->id, 'Stripe (Sandbox)', 'pi_3TEST'], [$pago->estado, $pago->usuario_id, $pago->orden_id, $pago->pasarela, $pago->referencia_pasarela]);
        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_stripe_reutiliza_el_intento_si_se_recarga_la_pagina(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $this->iniciar($pedido)->assertOk()->assertJsonPath('data.client_secret', 'pi_3TEST_secret_abc');
        $this->assertSame(1, Pago::count());
    }

    public function test_stripe_valida_pedido_dueno_y_estado(): void
    {
        $this->fakeStripe();
        $this->como($this->ana)->postJson('/api/v1/client/pagos/stripe/intencion', ['pedido_id' => 99999])->assertStatus(404);
        $this->como($this->ana)->postJson('/api/v1/client/pagos/stripe/intencion', [])->assertStatus(422);
        $this->iniciar($this->pedidoDe($this->luis))->assertStatus(403);

        $cancelado = $this->pedidoDe($this->ana);
        $cancelado->cancelar();
        $this->iniciar($cancelado)->assertStatus(409)->assertJsonPath('message', 'El pedido está cancelado: no se puede pagar.');
        $pagado = $this->pedidoDe($this->ana);
        $pagado->update(['estado' => 'pagada', 'estado_pago' => 'pagado']);
        $this->iniciar($pagado)->assertStatus(409)->assertJsonPath('message', 'Este pedido ya fue pagado.');
        $this->assertSame(0, Pago::count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/client/pagos/stripe/intencion', ['pedido_id' => 1])->assertStatus(401);
    }

    public function test_stripe_exige_recaptcha_en_la_confirmacion_de_pago(): void
    {
        $this->recaptchaActivo();
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeHttp(['www.google.com/*' => Http::response(['success' => false])]);
        $this->iniciar($pedido)->assertStatus(422)->assertJsonValidationErrors(['captcha_token']);
        $this->assertSame(0, Pago::count());

        $this->fakeStripe();
        $this->fakeHttp(['www.google.com/*' => Http::response(['success' => true]), 'api.stripe.com/*' => Http::response($this->intentStripe())]);
        $this->como($this->ana)->postJson('/api/v1/client/pagos/stripe/intencion', ['pedido_id' => $pedido->id, 'captcha_token' => 'humano'])->assertOk();
    }

    public function test_stripe_sin_configurar_responde_503(): void
    {
        config(['integraciones.stripe.secret' => null]);
        $this->iniciar($this->pedidoDe($this->ana))->assertStatus(503);
    }

    public function test_stripe_confirmar_aprobado_registra_la_transaccion_y_paga_el_pedido(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $pago = Pago::firstOrFail();

        $this->fakeStripe('succeeded', $this->exitoso());
        $r = $this->como($this->ana)->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => $pago->id]);
        $r->assertStatus(201)->assertJsonPath('data.estado', 'aprobado')->assertJsonPath('data.numero_transaccion', 'pi_3TEST')->assertJsonPath('data.tarjeta.ultimos4', '4242')
            ->assertJsonPath('data.pedido.estado', 'pagada')->assertJsonPath('data.pasarela', 'Stripe (Sandbox)')->assertJsonPath('data.respuesta_pasarela.status', 'succeeded');
        $this->assertStringContainsString('Pago aprobado', $r->json('message'));

        $p = $pedido->fresh();
        $this->assertSame(['pagada', 'pagado', 'tarjeta', 'pi_3TEST', 'ch_3TEST'], [$p->estado, $p->estado_pago, $p->metodo_pago, $p->confirmacion_transaccion, $p->referencia_bancaria]);
        $pago = $pago->fresh();
        $this->assertNotNull($pago->fecha_pago);
        $this->assertNotNull($pago->hora_pago);

        // Confirmar otra vez no duplica ni falla.
        $this->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => $pago->id])->assertOk()->assertJsonPath('data.estado', 'aprobado');
        $this->assertSame(1, Pago::count());
    }

    public function test_stripe_confirmar_rechazado_cancela_el_intento_y_deja_el_pedido_pendiente(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $pago = Pago::firstOrFail();

        $this->fakeStripe('requires_payment_method', ['last_payment_error' => ['code' => 'card_declined', 'message' => 'Your card was declined.']]);
        $r = $this->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => $pago->id]);
        $r->assertStatus(402)->assertJsonPath('data.estado', 'rechazado')->assertJsonPath('data.codigo_respuesta', 'card_declined');
        $this->assertStringContainsString('Pago rechazado', $r->json('message'));
        $this->assertSame('pendiente', $pedido->fresh()->estado);
        Http::assertSent(fn (ClientRequest $q) => str_ends_with($q->url(), '/payment_intents/pi_3TEST/cancel'));

        // se puede reintentar: nuevo intento, nuevo registro
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $this->assertSame(2, Pago::count());
    }

    public function test_stripe_confirmar_en_proceso_responde_202_y_no_cambia_nada(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $this->fakeStripe('processing');
        $this->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => Pago::first()->id])->assertStatus(202);
        $this->assertSame('procesando', Pago::first()->estado);
        $this->assertSame('pendiente', $pedido->fresh()->estado);
    }

    public function test_stripe_confirmar_no_acepta_pagos_ajenos_ni_montos_manipulados(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $pago = Pago::firstOrFail();

        $this->fakeStripe('succeeded', $this->exitoso());
        $this->como($this->luis)->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => $pago->id])->assertStatus(403);
        $this->como($this->ana)->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => 99999])->assertStatus(404);

        // Stripe reporta un monto distinto al del pedido: no se aprueba.
        $this->fakeStripe('succeeded', $this->exitoso() + ['amount' => 100]);
        $this->postJson('/api/v1/client/pagos/stripe/confirmar', ['pago_id' => $pago->id])->assertStatus(402);
        $this->assertSame('pendiente', $pedido->fresh()->estado);
        $this->assertSame('rechazado', $pago->fresh()->estado);
    }

    private function firmaWebhook(string $cuerpo, ?int $t = null, string $secreto = 'whsec_test'): string
    {
        $t ??= time();

        return "t={$t},v1=".hash_hmac('sha256', "{$t}.{$cuerpo}", $secreto);
    }

    public function test_webhook_de_stripe_confirma_el_pago_aunque_el_navegador_se_cierre(): void
    {
        $pedido = $this->pedidoDe($this->ana);
        $this->fakeStripe();
        $this->iniciar($pedido)->assertOk();
        $this->fakeStripe('succeeded', $this->exitoso());
        $this->app['auth']->forgetGuards();

        $cuerpo = json_encode(['type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_3TEST']]]);
        $enviar = fn (string $firma) => $this->call('POST', '/api/v1/client/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $firma, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $cuerpo);

        $enviar($this->firmaWebhook($cuerpo, null, 'otro-secreto'))->assertStatus(400);
        $enviar($this->firmaWebhook($cuerpo, time() - 4000))->assertStatus(400);                 // firma vieja
        $this->call('POST', '/api/v1/client/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json'], $cuerpo)->assertStatus(400);   // sin firma
        $this->assertSame('pendiente', $pedido->fresh()->estado);

        $enviar($this->firmaWebhook($cuerpo))->assertOk();
        $this->assertSame('pagada', $pedido->fresh()->estado);
        $this->assertSame('aprobado', Pago::first()->estado);
    }

    public function test_integraciones_publicas_exponen_solo_llaves_publicas(): void
    {
        $this->recaptchaActivo();
        $this->app['auth']->forgetGuards();
        $r = $this->getJson('/api/v1/client/integraciones')->assertOk()
            ->assertJsonPath('data.google_client_id', 'cliente-google.apps.googleusercontent.com')->assertJsonPath('data.recaptcha_site_key', 'sitio-recaptcha')
            ->assertJsonPath('data.stripe_publishable_key', 'pk_test_123')->assertJsonPath('data.cloudinary_habilitado', true);
        foreach (['sk_test_123', 'secreto-cloud', 'secreto-recaptcha', 'whsec_test'] as $secreto) {
            $this->assertStringNotContainsString($secreto, $r->getContent());
        }
    }
}
