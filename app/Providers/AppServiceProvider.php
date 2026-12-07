<?php

namespace App\Providers;

use App\Models\Administrador;
use App\Models\CarritoItem;
use App\Models\ListaDeseo;
use App\Models\Producto;
use App\Models\Orden;
use App\Policies\CarritoItemPolicy;
use App\Policies\ListaDeseoPolicy;
use App\Policies\OrdenPolicy;
use App\Policies\ProductoAdminPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // La API es el único punto que se comunica con la pasarela (Actividad 5.10).
        $this->app->bind(\App\Services\Pagos\PasarelaPago::class, fn () => match (config('pagos.pasarela')) {
            default => new \App\Services\Pagos\PasarelaSimulada(),
        });
    }

    public function boot(): void
    {
        // Límite de intentos en login/registro: 20 por minuto, por IP y por endpoint.
        RateLimiter::for('auth-api', fn (Request $request) => Limit::perMinute(20)->by($request->ip().'|'.$request->path()));

        // Pagos: 15 solicitudes por minuto por usuario autenticado.
        RateLimiter::for('pagos-api', fn (Request $request) => Limit::perMinute(15)->by($request->user()?->id ?: $request->ip()));

        /*
         * GATES (reglas generales del área administrativa).
         * Se evalúan sobre el administrador autenticado y leen su nivel guardado en la
         * base de datos: nunca un valor enviado por el cliente.
         *   Nivel 1: solo consulta.
         *   Nivel 2: consulta, crea, edita y gestiona pedidos / reportes.
         *   Nivel 3: todo lo anterior + eliminar (lógico y definitivo) y restaurar.
         */
        Gate::define('ver-registros', fn (Administrador $admin) => $admin->nivel >= 1);
        Gate::define('crear-registros', fn (Administrador $admin) => $admin->nivel >= 2);
        Gate::define('editar-registros', fn (Administrador $admin) => $admin->nivel >= 2);
        Gate::define('eliminar-registros', fn (Administrador $admin) => $admin->nivel >= 3);
        Gate::define('gestionar-administradores', fn (Administrador $admin) => $admin->nivel >= 3);
        Gate::define('gestionar-usuarios', fn (Administrador $admin) => $admin->activo && $admin->nivel >= 3);
        Gate::define('gestionar-pedidos', fn (Administrador $admin) => $admin->nivel >= 2);
        Gate::define('ver-reportes', fn (Administrador $admin) => $admin->nivel >= 2);

        /*
         * POLICIES (reglas sobre un registro concreto del área cliente).
         */
        // Actividad 4.3: recursos administrativos (productos) protegidos por Policy.
        Gate::policy(Producto::class, ProductoAdminPolicy::class);
        Gate::policy(Orden::class, OrdenPolicy::class);
        Gate::policy(\App\Models\Pago::class, \App\Policies\PagoPolicy::class);
        Gate::define('pagar', [\App\Policies\PagoPolicy::class, 'pagar']);
        Gate::policy(\App\Models\Apartado::class, \App\Policies\ApartadoPolicy::class);
        Gate::policy(\App\Models\Reservacion::class, \App\Policies\ReservacionPolicy::class);
        Gate::policy(ListaDeseo::class, ListaDeseoPolicy::class);
        Gate::policy(CarritoItem::class, CarritoItemPolicy::class);
    }
}
