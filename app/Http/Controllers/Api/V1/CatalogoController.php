<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\RespuestasApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductoPublicoResource;
use App\Models\Categoria;
use App\Models\Producto;
use Illuminate\Http\Request;

/**
 * Catálogo público: no requiere iniciar sesión y es de solo lectura.
 */
class CatalogoController extends Controller
{
    use RespuestasApi;

    public function productos(Request $request)
    {
        $request->validate([
            'categoria_id' => ['nullable', 'integer'],
            'condicion' => ['nullable', 'in:nuevo,usado'],
            'precio_min' => ['nullable', 'numeric', 'min:0'],
            'precio_max' => ['nullable', 'numeric', 'min:0'],
            'buscar' => ['nullable', 'string', 'max:100'],
            'ordenar' => ['nullable', 'in:id,-id,nombre,-nombre,precio,-precio'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $ordenar = (string) $request->query('ordenar', 'id');

        $productos = Producto::with('categoria:id,nombre')
            ->when($request->filled('categoria_id'), fn ($q) => $q->where('categoria_id', $request->query('categoria_id')))
            ->when($request->filled('condicion'), fn ($q) => $q->where('condicion', $request->query('condicion')))
            ->when($request->filled('precio_min'), fn ($q) => $q->where('precio', '>=', $request->query('precio_min')))
            ->when($request->filled('precio_max'), fn ($q) => $q->where('precio', '<=', $request->query('precio_max')))
            ->when($request->filled('buscar'), function ($q) use ($request) {
                $buscar = $request->query('buscar');
                $q->where(fn ($w) => $w->where('nombre', 'like', "%{$buscar}%")->orWhere('descripcion', 'like', "%{$buscar}%"));
            })
            ->orderBy(ltrim($ordenar, '-'), str_starts_with($ordenar, '-') ? 'desc' : 'asc')
            ->paginate($this->porPagina($request))
            ->withQueryString();

        return $this->paginado(
            $productos->through(fn ($producto) => (new ProductoPublicoResource($producto))->resolve())
        );
    }

    public function producto($id)
    {
        $producto = Producto::with('categoria:id,nombre')->find($id);

        if (! $producto) {
            return $this->error('El producto solicitado no existe.', 404);
        }

        return $this->ok(new ProductoPublicoResource($producto));
    }

    public function categorias()
    {
        return $this->ok(Categoria::orderBy('nombre')->get(['id', 'nombre']));
    }

    /**
     * Actividad 5.3: datos informativos abiertos para las páginas públicas del cliente
     * (contadores, categorías con su total, precios, destacados y avisos). Solo lectura, sin token.
     */
    public function informacion()
    {
        $base = Producto::query();
        $total = (clone $base)->count();
        $disponibles = (clone $base)->where('stock', '>', 0)->count();
        $economicos = (clone $base)->where('precio', '<=', 100)->count();

        $categorias = Categoria::withCount('productos')->orderBy('nombre')->get()
            ->map(fn ($c) => ['id' => $c->id, 'nombre' => $c->nombre, 'total' => (int) $c->productos_count]);

        $destacados = Producto::with('categoria:id,nombre')->where('stock', '>', 0)
            ->orderByDesc('id')->limit(3)->get()
            ->map(fn ($p) => (new ProductoPublicoResource($p))->resolve());

        $avisos = [];
        if ($economicos > 0) {
            $avisos[] = "Hay {$economicos} prendas por \$100 o menos.";
        }
        if ((clone $base)->where('condicion', 'nuevo')->count() > 0) {
            $avisos[] = 'Llegaron prendas nuevas al banco de ropa.';
        }
        if ($disponibles === 0) {
            $avisos[] = 'Por ahora no hay prendas disponibles. Vuelve pronto.';
        }

        return $this->ok([
            'totales' => [
                'productos' => $total,
                'disponibles' => $disponibles,
                'categorias' => $categorias->count(),
                'nuevos' => (clone $base)->where('condicion', 'nuevo')->count(),
                'usados' => (clone $base)->where('condicion', 'usado')->count(),
            ],
            'precios' => [
                'minimo' => $total ? (float) (clone $base)->min('precio') : 0.0,
                'maximo' => $total ? (float) (clone $base)->max('precio') : 0.0,
                'promedio' => $total ? round((float) (clone $base)->avg('precio'), 2) : 0.0,
            ],
            'categorias' => $categorias,
            'destacados' => $destacados,
            'avisos' => $avisos,
        ]);
    }
}
