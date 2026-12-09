<?php

use App\Http\Controllers\Api\V1\Admin;
use App\Http\Controllers\Api\V1\CatalogoController;
use App\Http\Controllers\Api\V1\Client;
use App\Http\Controllers\Api\V1\Cliente;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // ------------------------------------------------------------------ PÚBLICO
    Route::get('productos', [CatalogoController::class, 'productos'])->name('v1.catalogo.productos');
    Route::get('productos/{id}', [CatalogoController::class, 'producto'])->whereNumber('id')->name('v1.catalogo.producto');
    Route::get('categorias', [CatalogoController::class, 'categorias'])->name('v1.catalogo.categorias');

    // ------------------------------------------------------------ ÁREA ADMINISTRATIVA
    Route::prefix('admin')->group(function () {
        Route::post('login', [Admin\AuthController::class, 'login'])
            ->middleware('throttle:auth-api')
            ->name('v1.admin.login');

        Route::middleware(['auth:sanctum', 'solo.admin'])->group(function () {
            Route::get('perfil', [Admin\AuthController::class, 'perfil'])->name('v1.admin.perfil');
            Route::post('logout', [Admin\AuthController::class, 'logout'])->name('v1.admin.logout');

            $recurso = function (string $nombre, string $controlador, bool $conPapelera = true) {
                if ($conPapelera) {
                    Route::get("{$nombre}/papelera", [$controlador, 'papelera'])->name("v1.admin.{$nombre}.papelera");
                    Route::patch("{$nombre}/papelera/{id}", [$controlador, 'restaurar'])->whereNumber('id')->name("v1.admin.{$nombre}.restaurar");
                    Route::delete("{$nombre}/papelera/{id}", [$controlador, 'eliminarDefinitivamente'])->whereNumber('id')->name("v1.admin.{$nombre}.definitivo");
                }

                Route::apiResource($nombre, $controlador)->parameters([$nombre => 'id'])->names("v1.admin.{$nombre}");
            };

            $recurso('roles', Admin\RolController::class);

            Route::patch('usuarios/{id}/estado', [Admin\UsuarioController::class, 'estado'])->whereNumber('id')->name('v1.admin.usuarios.estado');
            $recurso('usuarios', Admin\UsuarioController::class);

            Route::apiResource('recursos', Admin\RecursoAdminController::class)
                ->parameters(['recursos' => 'id'])->names('v1.admin.recursos');
            $recurso('categorias', Admin\CategoriaController::class, conPapelera: false);
            $recurso('logs', Admin\LogController::class);


            Route::get('pedidos', [Admin\PedidoController::class, 'index'])->name('v1.admin.pedidos.index');
            Route::get('pedidos/{id}', [Admin\PedidoController::class, 'show'])->whereNumber('id')->name('v1.admin.pedidos.show');
            Route::patch('pedidos/{id}', [Admin\PedidoController::class, 'update'])->whereNumber('id')->name('v1.admin.pedidos.update');

 
            Route::get('reportes/resumen', [Admin\ReporteController::class, 'resumen'])->name('v1.admin.reportes.resumen');
        });
    });


    Route::prefix('client')->group(function () {

        Route::get('catalogo', [CatalogoController::class, 'productos'])->name('v1.client.catalogo');
        Route::get('catalogo/{id}', [CatalogoController::class, 'producto'])->whereNumber('id')->name('v1.client.catalogo.show');

        Route::get('categorias', [CatalogoController::class, 'categorias'])->name('v1.client.categorias');
        Route::get('informacion', [CatalogoController::class, 'informacion'])->name('v1.client.informacion');

        // Servicios con cita y su disponibilidad (5.9): públicos, el visitante ve los horarios antes de iniciar sesión.
        Route::get('servicios', [Client\ServicioController::class, 'index'])->name('v1.client.servicios');
        Route::get('servicios/{id}/disponibilidad', [Client\ServicioController::class, 'disponibilidad'])->whereNumber('id')->name('v1.client.servicios.disponibilidad');

        // Proyecto Final: llaves públicas de las APIs de terceros, login con Google y webhook de Stripe (firmado por Stripe).
        Route::get('integraciones', Client\IntegracionesController::class)->name('v1.client.integraciones');
        Route::post('auth/google', [Client\SocialAuthController::class, 'google'])->middleware('throttle:auth-api')->name('v1.client.auth.google');
        Route::post('webhooks/stripe', [Client\PagoStripeController::class, 'webhook'])->name('v1.client.webhooks.stripe');

        Route::post('register', [Client\AuthController::class, 'register'])->middleware(['throttle:auth-api', 'recaptcha'])->name('v1.client.register');
        Route::post('login', [Client\AuthController::class, 'login'])->middleware('throttle:auth-api')->name('v1.client.login');

        Route::middleware(['auth:sanctum', 'solo.cliente'])->group(function () {
            Route::post('logout', [Client\AuthController::class, 'logout'])->name('v1.client.logout');

            Route::get('perfil', [Client\PerfilController::class, 'show'])->name('v1.client.perfil.show');
            Route::match(['put', 'patch'], 'perfil', [Client\PerfilController::class, 'update'])->name('v1.client.perfil.update');

            Route::apiResource('mis-registros', Client\RegistroController::class)
                ->parameters(['mis-registros' => 'id'])->names('v1.client.registros');

            // ------------------------------------------------------- Actividad 5.9 · operaciones del usuario
            Route::get('panel', [Client\PanelController::class, 'resumen'])->name('v1.client.panel');
            Route::post('sincronizar', [Client\SincronizacionController::class, 'store'])->name('v1.client.sincronizar');

            Route::get('pedidos', [Client\PedidoController::class, 'index'])->name('v1.client.pedidos.index');
            Route::get('pedidos/usuario/{id}', [Client\PedidoController::class, 'porUsuario'])->whereNumber('id')->name('v1.client.pedidos.usuario');
            Route::post('pedidos', [Client\PedidoController::class, 'store'])->name('v1.client.pedidos.store');
            Route::get('pedidos/{id}', [Client\PedidoController::class, 'show'])->whereNumber('id')->name('v1.client.pedidos.show');
            Route::patch('pedidos/{id}/confirmar', [Client\PedidoController::class, 'confirmar'])->whereNumber('id')->name('v1.client.pedidos.confirmar');
            Route::delete('pedidos/{id}', [Client\PedidoController::class, 'destroy'])->whereNumber('id')->name('v1.client.pedidos.destroy');

            // Actividad 5.10 · pagos (la API es el único intermediario con la pasarela)
            // Proyecto Final: pago con Stripe (Sandbox) y avatar en Cloudinary
            Route::post('pagos/stripe/intencion', [Client\PagoStripeController::class, 'intencion'])->middleware(['throttle:pagos-api', 'recaptcha'])->name('v1.client.pagos.stripe.intencion');
            Route::post('pagos/stripe/confirmar', [Client\PagoStripeController::class, 'confirmar'])->middleware('throttle:pagos-api')->name('v1.client.pagos.stripe.confirmar');
            Route::get('perfil/avatar/firma', [Client\AvatarController::class, 'firma'])->name('v1.client.avatar.firma');
            Route::put('perfil/avatar', [Client\AvatarController::class, 'guardar'])->name('v1.client.avatar.guardar');
            Route::delete('perfil/avatar', [Client\AvatarController::class, 'eliminar'])->name('v1.client.avatar.eliminar');
            Route::get('pagos', [Client\PagoController::class, 'index'])->name('v1.client.pagos.index');
            Route::get('pagos/usuario/{id}', [Client\PagoController::class, 'porUsuario'])->whereNumber('id')->name('v1.client.pagos.usuario');
            Route::post('pagos', [Client\PagoController::class, 'store'])->middleware('throttle:pagos-api')->name('v1.client.pagos.store');
            Route::get('pagos/{id}', [Client\PagoController::class, 'show'])->whereNumber('id')->name('v1.client.pagos.show');

            Route::get('apartados', [Client\ApartadoController::class, 'index'])->name('v1.client.apartados.index');
            Route::post('apartados', [Client\ApartadoController::class, 'store'])->name('v1.client.apartados.store');
            Route::get('apartados/{id}', [Client\ApartadoController::class, 'show'])->whereNumber('id')->name('v1.client.apartados.show');
            Route::patch('apartados/{id}/confirmar', [Client\ApartadoController::class, 'confirmar'])->whereNumber('id')->name('v1.client.apartados.confirmar');
            Route::delete('apartados/{id}', [Client\ApartadoController::class, 'destroy'])->whereNumber('id')->name('v1.client.apartados.destroy');

            Route::get('reservaciones', [Client\ReservacionController::class, 'index'])->name('v1.client.reservaciones.index');
            Route::post('reservaciones', [Client\ReservacionController::class, 'store'])->name('v1.client.reservaciones.store');
            Route::get('reservaciones/{id}', [Client\ReservacionController::class, 'show'])->whereNumber('id')->name('v1.client.reservaciones.show');
            Route::delete('reservaciones/{id}', [Client\ReservacionController::class, 'destroy'])->whereNumber('id')->name('v1.client.reservaciones.destroy');
        });
    });

    // ----------------------------------------------------------------- ÁREA CLIENTE (4.1)
    Route::prefix('cliente')->group(function () {
        Route::post('registro', [Cliente\AuthController::class, 'registro'])->middleware('throttle:auth-api')->name('v1.cliente.registro');
        Route::post('login', [Cliente\AuthController::class, 'login'])->middleware('throttle:auth-api')->name('v1.cliente.login');

        Route::middleware(['auth:sanctum', 'solo.cliente'])->group(function () {
            Route::post('logout', [Cliente\AuthController::class, 'logout'])->name('v1.cliente.logout');

            Route::get('perfil', [Cliente\PerfilController::class, 'show'])->name('v1.cliente.perfil.show');
            Route::patch('perfil', [Cliente\PerfilController::class, 'update'])->name('v1.cliente.perfil.update');

            Route::get('pedidos', [Cliente\PedidoController::class, 'index'])->name('v1.cliente.pedidos.index');
            Route::post('pedidos', [Cliente\PedidoController::class, 'store'])->name('v1.cliente.pedidos.store');
            Route::get('pedidos/{id}', [Cliente\PedidoController::class, 'show'])->whereNumber('id')->name('v1.cliente.pedidos.show');
            Route::patch('pedidos/{id}', [Cliente\PedidoController::class, 'update'])->whereNumber('id')->name('v1.cliente.pedidos.update');

            Route::get('carrito', [Cliente\CarritoController::class, 'show'])->name('v1.cliente.carrito.show');
            Route::post('carrito/items', [Cliente\CarritoController::class, 'agregar'])->name('v1.cliente.carrito.agregar');
            Route::patch('carrito/items/{id}', [Cliente\CarritoController::class, 'actualizar'])->whereNumber('id')->name('v1.cliente.carrito.actualizar');
            Route::delete('carrito/items/{id}', [Cliente\CarritoController::class, 'quitar'])->whereNumber('id')->name('v1.cliente.carrito.quitar');

            Route::get('lista-deseos', [Cliente\ListaDeseoController::class, 'index'])->name('v1.cliente.deseos.index');
            Route::post('lista-deseos', [Cliente\ListaDeseoController::class, 'store'])->name('v1.cliente.deseos.store');
            Route::delete('lista-deseos/{id}', [Cliente\ListaDeseoController::class, 'destroy'])->whereNumber('id')->name('v1.cliente.deseos.destroy');
        });
    });
});
