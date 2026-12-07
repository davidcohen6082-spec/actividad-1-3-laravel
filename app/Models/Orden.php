<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Orden extends Model
{
    // Flujo: pendiente (por pagar) -> confirmada -> pagada -> en_preparacion -> enviada -> completada. cancelada: solo antes del pago.
    public const ESTADOS = ['pendiente', 'confirmada', 'pagada', 'en_preparacion', 'enviada', 'completada', 'cancelada'];
    /** Estados posteriores al pago: los avanza el administrador. */
    public const ESTADOS_POSTERIORES_AL_PAGO = ['pagada', 'en_preparacion', 'enviada'];

    protected $table = 'ordenes';
    protected $fillable = [
        'usuario_id', 'estado', 'total', 'notas', 'fecha',
        // 5.9: confirmación previa al pago y campos reservados para la integración de pagos
        'confirmado_en', 'metodo_pago', 'estado_pago', 'fecha_pago', 'referencia_bancaria', 'confirmacion_transaccion',
    ];

    /** Folio legible del pedido: PED-000016. */
    public function getFolioAttribute(): string
    {
        return 'PED-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * ELOQUENT SCOPE (Actividad 4.4): limita la consulta a los registros del propietario.
     * Toda lista que se devuelve a un cliente pasa por aquí, de modo que el filtro ocurre
     * en la base de datos y los registros ajenos nunca llegan a la respuesta.
     */
    public function scopePropios(Builder $consulta, int $usuarioId): Builder
    {
        return $consulta->where('usuario_id', $usuarioId);
    }

    /** Se puede cancelar mientras no esté completada: pendiente o confirmada (aún sin pago). */
    public function esCancelable(): bool
    {
        return in_array($this->estado, ['pendiente', 'confirmada'], true);
    }

    /** Pedido pendiente de pago (Actividad 5.10): aún no cancelado ni pagado. */
    public function esPagable(): bool
    {
        return in_array($this->estado, ['pendiente', 'confirmada'], true);
    }

    /** Confirmación previa al pago (5.9): pendiente → confirmada, con el pago en espera. */
    public function confirmar(): void
    {
        $this->update(['estado' => 'confirmada', 'confirmado_en' => now(), 'estado_pago' => 'pendiente']);
    }

    /**
     * Crea un registro (pedido) a nombre del usuario indicado. El propietario lo decide el
     * servidor (usuario autenticado) y los precios salen de la base de datos, nunca del cliente.
     *
     * @param  Collection<int, array{producto_id:int, cantidad:int}>  $articulos
     */
    public static function registrarPara(Usuario $cliente, Collection $articulos, ?string $notas = null): self
    {
        return DB::transaction(function () use ($cliente, $articulos, $notas) {
            $productos = Producto::whereIn('id', $articulos->pluck('producto_id'))->lockForUpdate()->get()->keyBy('id');

            $errores = [];
            foreach ($articulos as $i => $articulo) {
                $producto = $productos[$articulo['producto_id']];

                if ($producto->stock < $articulo['cantidad']) {
                    $errores["items.{$i}.cantidad"] = ["Stock insuficiente para \"{$producto->nombre}\" (disponible: {$producto->stock})."];
                }
            }

            if ($errores) {
                throw ValidationException::withMessages($errores);
            }

            $orden = self::create([
                'usuario_id' => $cliente->id,
                'estado' => 'pendiente',
                'total' => 0,
                'notas' => $notas,
                'fecha' => now(),
            ]);

            $total = 0;
            foreach ($articulos as $articulo) {
                $producto = $productos[$articulo['producto_id']];

                $orden->detalles()->create([
                    'producto_id' => $producto->id,
                    'cantidad' => $articulo['cantidad'],
                    'precio_unitario' => $producto->precio,
                ]);

                $producto->decrement('stock', $articulo['cantidad']);
                $total += $producto->precio * $articulo['cantidad'];
            }

            $orden->update(['total' => round($total, 2)]);

            return $orden;
        });
    }

    public function usuario() { return $this->belongsTo(Usuario::class); }
    public function detalles() { return $this->hasMany(OrdenDetalle::class); }
    public function pagos() { return $this->hasMany(Pago::class, 'orden_id'); }
    public function productos()
    {
        return $this->belongsToMany(Producto::class, 'orden_detalles')->withPivot('cantidad', 'precio_unitario')->withTimestamps();
    }

    /**
     * Cancela un pedido pendiente y devuelve el stock de sus productos.
     * Lo usan tanto el cliente (su propio pedido) como el administrador.
     */
    public function cancelar(): void
    {
        DB::transaction(function () {
            foreach ($this->detalles as $detalle) {
                Producto::withTrashed()->whereKey($detalle->producto_id)->increment('stock', $detalle->cantidad);
            }

            $this->update(['estado' => 'cancelada']);
        });
    }
}
