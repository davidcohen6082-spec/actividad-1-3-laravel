<?php

namespace App\Models;

use App\Exceptions\ConflictoNegocioException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Actividad 5.9 · Apartado: reserva temporal de un producto a nombre del usuario autenticado.
 *
 * Estados: pendiente → confirmado (lo confirma el usuario) · cancelado · expirado (venció la fecha límite).
 * Mientras está activo (pendiente o confirmado) las piezas se descuentan del stock; al cancelarse o
 * expirar se devuelven.
 */
class Apartado extends Model
{
    public const ESTADOS = ['pendiente', 'confirmado', 'cancelado', 'expirado'];
    public const ACTIVOS = ['pendiente', 'confirmado'];
    public const MAX_ACTIVOS = 10;      // por usuario
    public const MAX_PIEZAS = 10;       // por apartado
    public const MAX_DIAS = 7;          // la fecha límite no puede pasar de una semana

    protected $table = 'apartados';

    protected $fillable = [
        'usuario_id', 'producto_id', 'cantidad', 'fecha_limite', 'estado', 'notas', 'confirmado_en',
        'metodo_pago', 'estado_pago', 'fecha_pago', 'referencia_bancaria', 'confirmacion_transaccion',
    ];

    protected $casts = ['fecha_limite' => 'datetime', 'confirmado_en' => 'datetime', 'fecha_pago' => 'datetime'];

    public function usuario() { return $this->belongsTo(Usuario::class); }
    public function producto() { return $this->belongsTo(Producto::class)->withTrashed(); }

    /** Scope de propiedad: las listas del cliente solo traen sus filas. */
    public function scopePropios(Builder $consulta, int $usuarioId): Builder
    {
        return $consulta->where('usuario_id', $usuarioId);
    }

    public function esActivo(): bool
    {
        return in_array($this->estado, self::ACTIVOS, true);
    }

    /**
     * Crea el apartado a nombre de $cliente y descuenta el stock. Reglas (la API valida de nuevo
     * aunque el cliente ya lo haya hecho): producto existente, piezas disponibles, sin otro
     * apartado activo del mismo producto y un máximo de apartados activos por usuario.
     */
    public static function crearPara(Usuario $cliente, int $productoId, int $cantidad, Carbon $fechaLimite, ?string $notas = null): self
    {
        return DB::transaction(function () use ($cliente, $productoId, $cantidad, $fechaLimite, $notas) {
            self::expirarVencidos($cliente->id);

            $producto = Producto::whereKey($productoId)->lockForUpdate()->first();
            if (! $producto) {
                throw new ConflictoNegocioException('El producto indicado ya no está disponible.');
            }
            if ($producto->stock < $cantidad) {
                throw new ConflictoNegocioException(
                    $producto->stock > 0
                        ? "No hay disponibilidad suficiente de \"{$producto->nombre}\" (disponible: {$producto->stock})."
                        : "\"{$producto->nombre}\" está agotado por ahora."
                );
            }

            $activos = self::propios($cliente->id)->whereIn('estado', self::ACTIVOS);
            if ((clone $activos)->where('producto_id', $productoId)->exists()) {
                throw new ConflictoNegocioException('Ya tienes un apartado vigente de este artículo. Cancélalo antes de crear otro.');
            }
            if ((clone $activos)->count() >= self::MAX_ACTIVOS) {
                throw new ConflictoNegocioException('Puedes tener hasta '.self::MAX_ACTIVOS.' apartados activos.');
            }

            $producto->decrement('stock', $cantidad);

            return self::create([
                'usuario_id' => $cliente->id,
                'producto_id' => $productoId,
                'cantidad' => $cantidad,
                'fecha_limite' => $fechaLimite,
                'estado' => 'pendiente',
                'notas' => $notas,
            ]);
        });
    }

    /** El usuario confirma que recogerá el apartado (pendiente → confirmado). */
    public function confirmar(): void
    {
        $this->update(['estado' => 'confirmado', 'confirmado_en' => now(), 'estado_pago' => 'pendiente']);
    }

    /** Cancela un apartado activo y devuelve las piezas al stock. */
    public function cancelar(): void
    {
        $this->liberar('cancelado');
    }

    private function liberar(string $estado): void
    {
        DB::transaction(function () use ($estado) {
            Producto::withTrashed()->whereKey($this->producto_id)->increment('stock', $this->cantidad);
            $this->update(['estado' => $estado]);
        });
    }

    /**
     * Marca como expirados los apartados activos cuya fecha límite ya pasó y devuelve su stock.
     * Se ejecuta antes de consultar o crear apartados y con el comando `apartados:expirar`.
     */
    public static function expirarVencidos(?int $usuarioId = null): int
    {
        $vencidos = self::whereIn('estado', self::ACTIVOS)
            ->where('fecha_limite', '<', now())
            ->when($usuarioId, fn ($q) => $q->where('usuario_id', $usuarioId))
            ->get();

        foreach ($vencidos as $apartado) {
            $apartado->liberar('expirado');
        }

        return $vencidos->count();
    }
}
