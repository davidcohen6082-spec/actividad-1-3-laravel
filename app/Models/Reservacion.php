<?php

namespace App\Models;

use App\Exceptions\ConflictoNegocioException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Actividad 5.9 · Reservación de un servicio con cita (fecha + horario) a nombre del usuario autenticado.
 * La API valida: servicio activo, día hábil, horario permitido, disponibilidad (cupo) y conflictos.
 */
class Reservacion extends Model
{
    public const ESTADOS = ['confirmada', 'cancelada'];
    public const HORARIOS = ['09:00', '10:00', '11:00', '12:00', '13:00', '16:00', '17:00'];
    public const MAX_DIAS = 30; // se puede reservar desde mañana hasta 30 días adelante

    protected $table = 'reservaciones';

    protected $fillable = [
        'usuario_id', 'servicio_id', 'fecha', 'hora', 'estado', 'observaciones', 'codigo',
        'metodo_pago', 'estado_pago', 'fecha_pago', 'referencia_bancaria', 'confirmacion_transaccion',
    ];

    protected $casts = ['fecha' => 'date:Y-m-d', 'fecha_pago' => 'datetime'];

    public function usuario() { return $this->belongsTo(Usuario::class); }
    public function servicio() { return $this->belongsTo(Servicio::class); }

    public function scopePropios(Builder $consulta, int $usuarioId): Builder
    {
        return $consulta->where('usuario_id', $usuarioId);
    }

    public function esCancelable(): bool
    {
        return $this->estado === 'confirmada' && $this->fecha->isFuture();
    }

    public static function esDiaHabil(Carbon $fecha): bool
    {
        return $fecha->isWeekday();
    }

    /** Horarios del día con su cupo y los lugares que quedan. */
    public static function disponibilidad(Servicio $servicio, string $fecha): array
    {
        $ocupados = self::where('servicio_id', $servicio->id)->whereDate('fecha', $fecha)->where('estado', 'confirmada')
            ->selectRaw('hora, count(*) as total')->groupBy('hora')->pluck('total', 'hora');

        return collect(self::HORARIOS)->map(function ($hora) use ($servicio, $ocupados) {
            $usados = (int) ($ocupados[$hora] ?? 0);
            $libres = max(0, $servicio->cupo_por_horario - $usados);

            return ['hora' => $hora, 'cupo' => $servicio->cupo_por_horario, 'ocupados' => $usados, 'disponibles' => $libres, 'disponible' => $libres > 0];
        })->values()->all();
    }

    /**
     * Crea la reservación confirmada. Dentro de una transacción comprueba:
     *  - conflicto de horario: el usuario ya tiene una cita ese día a esa hora (otro servicio) → 409
     *  - reservación duplicada: el mismo servicio, día y hora ya reservados por el usuario → 409
     *  - disponibilidad: el horario ya llegó al cupo del servicio → 409
     */
    public static function crearPara(Usuario $cliente, Servicio $servicio, string $fecha, string $hora, ?string $observaciones = null): self
    {
        return DB::transaction(function () use ($cliente, $servicio, $fecha, $hora, $observaciones) {
            $propias = self::propios($cliente->id)->whereDate('fecha', $fecha)->where('hora', $hora)->where('estado', 'confirmada');

            if ((clone $propias)->where('servicio_id', $servicio->id)->exists()) {
                throw new ConflictoNegocioException('Reservación duplicada: ya reservaste este servicio en esa fecha y horario.');
            }
            if ((clone $propias)->exists()) {
                throw new ConflictoNegocioException('Conflicto de horario: ya tienes otra reservación ese día a las '.$hora.'.');
            }

            $ocupados = self::where('servicio_id', $servicio->id)->whereDate('fecha', $fecha)->where('hora', $hora)
                ->where('estado', 'confirmada')->lockForUpdate()->count();
            if ($ocupados >= $servicio->cupo_por_horario) {
                throw new ConflictoNegocioException('Ese horario ya no tiene disponibilidad. Elige otro horario.');
            }

            $reservacion = self::create([
                'usuario_id' => $cliente->id,
                'servicio_id' => $servicio->id,
                'fecha' => $fecha,
                'hora' => $hora,
                'estado' => 'confirmada',
                'observaciones' => $observaciones,
            ]);
            $reservacion->update(['codigo' => 'RES-'.str_pad((string) $reservacion->id, 6, '0', STR_PAD_LEFT)]);

            return $reservacion;
        });
    }

    public function cancelar(): void
    {
        $this->update(['estado' => 'cancelada']);
    }
}
