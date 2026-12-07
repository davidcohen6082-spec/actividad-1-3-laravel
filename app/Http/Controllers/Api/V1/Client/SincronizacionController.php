<?php

namespace App\Http\Controllers\Api\V1\Client;

use App\Exceptions\ConflictoNegocioException;
use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\SincronizarRequest;
use App\Models\Apartado;
use App\Models\Carrito;
use App\Models\ListaDeseo;
use App\Models\Producto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/v1/client/sincronizar · Actividad 5.9, punto 7.
 *
 * Cuando el visitante inicia sesión, el cliente envía lo que tenía de forma temporal (carrito en sesión,
 * favoritos y apartados en cookies) y la API lo ASOCIA al usuario del token:
 *  - carrito   → tabla carritos / carrito_items (se combina con el que ya tenía: gana la cantidad mayor).
 *  - favoritos → tabla lista_deseos (sin duplicar).
 *  - apartados → tabla apartados (con las mismas reglas que un apartado nuevo; los que no procedan se informan).
 * Es idempotente: repetir la llamada no duplica nada. Responde con el estado guardado del usuario.
 */
class SincronizacionController extends Controller
{
    use RespuestasApi;

    public function store(SincronizarRequest $request)
    {
        $usuario = $request->user();
        $datos = $request->validated();

        return DB::transaction(function () use ($usuario, $datos) {
            // ---- Carrito -----------------------------------------------------------------------------
            $carrito = Carrito::firstOrCreate(['usuario_id' => $usuario->id]);
            $productos = Producto::whereIn('id', collect($datos['carrito'] ?? [])->pluck('producto_id'))->get()->keyBy('id');
            $descartados = [];

            foreach ($datos['carrito'] ?? [] as $linea) {
                $producto = $productos[$linea['producto_id']] ?? null;
                if (! $producto) {
                    $descartados[] = ['producto_id' => $linea['producto_id'], 'motivo' => 'El producto ya no existe.'];
                    continue;
                }
                $item = $carrito->items()->firstOrNew(['producto_id' => $producto->id]);
                $tope = max(1, min(10, (int) $producto->stock));
                $item->cantidad = min(max((int) $item->cantidad, (int) $linea['cantidad']), $tope);
                $item->save();
            }

            // ---- Favoritos ---------------------------------------------------------------------------
            $existentes = Producto::whereIn('id', $datos['favoritos'] ?? [])->pluck('id');
            foreach ($existentes as $productoId) {
                ListaDeseo::firstOrCreate(['usuario_id' => $usuario->id, 'producto_id' => $productoId], ['fecha_agregado' => now()]);
            }

            // ---- Apartados ---------------------------------------------------------------------------
            $creados = 0;
            $omitidos = [];
            foreach ($datos['apartados'] ?? [] as $propuesta) {
                $limite = Carbon::parse($propuesta['fecha_limite'])->endOfDay();
                if ($limite->lte(now()) || $limite->gt(now()->addDays(Apartado::MAX_DIAS)->endOfDay())) {
                    $omitidos[] = ['producto_id' => $propuesta['producto_id'], 'motivo' => 'La fecha límite ya venció o excede '.Apartado::MAX_DIAS.' días.'];
                    continue;
                }
                try {
                    // Savepoint: si un apartado no procede, los demás datos sincronizados se conservan.
                    DB::transaction(fn () => Apartado::crearPara($usuario, (int) $propuesta['producto_id'], (int) $propuesta['cantidad'], $limite, $propuesta['notas'] ?? null));
                    $creados++;
                } catch (ConflictoNegocioException $e) {
                    $omitidos[] = ['producto_id' => $propuesta['producto_id'], 'motivo' => $e->getMessage()];
                }
            }

            return $this->ok([
                'carrito' => $carrito->items()->orderBy('id')->get(['producto_id', 'cantidad'])->map(fn ($i) => ['producto_id' => $i->producto_id, 'cantidad' => (int) $i->cantidad])->values(),
                'carrito_descartados' => $descartados,
                'favoritos' => ListaDeseo::where('usuario_id', $usuario->id)->orderBy('id')->pluck('producto_id')->values(),
                'apartados' => ['creados' => $creados, 'omitidos' => $omitidos],
            ], 'Datos temporales asociados a tu cuenta.');
        });
    }
}
