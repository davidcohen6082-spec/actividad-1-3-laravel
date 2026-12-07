<?php

namespace Database\Seeders;

use App\Models\Servicio;
use Illuminate\Database\Seeder;

/** Actividad 5.9 · Servicios con cita del banco de ropa. */
class ServicioSeeder extends Seeder
{
    public function run(): void
    {
        $servicios = [
            ['Recolección de pedido', 'Pasa por tus prendas apartadas o pedidas al banco de ropa.', 30, 3],
            ['Entrega de donativos', 'Lleva ropa o artículos en buen estado para donarlos.', 30, 2],
            ['Asesoría de tallas', 'Una persona del banco te ayuda a elegir prendas y tallas.', 60, 2],
        ];

        foreach ($servicios as [$nombre, $descripcion, $duracion, $cupo]) {
            Servicio::updateOrCreate(['nombre' => $nombre], [
                'descripcion' => $descripcion,
                'duracion_minutos' => $duracion,
                'cupo_por_horario' => $cupo,
                'activo' => true,
            ]);
        }
    }
}
