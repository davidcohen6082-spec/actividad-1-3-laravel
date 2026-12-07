<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actividad 5.9 · Reservaciones. El banco de ropa ofrece servicios con cita (recolección de pedidos,
 * entrega de donativos, asesoría de tallas); cada horario tiene un cupo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicios', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100)->unique();
            $table->text('descripcion')->nullable();
            $table->unsignedSmallInteger('duracion_minutos')->default(60);
            $table->unsignedSmallInteger('cupo_por_horario')->default(2);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('reservaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios')->onUpdate('cascade')->onDelete('cascade');
            $table->foreignId('servicio_id')->constrained('servicios')->onUpdate('cascade')->onDelete('restrict');
            $table->date('fecha');
            $table->string('hora', 5); // HH:MM
            $table->string('estado', 20)->default('confirmada'); // confirmada · cancelada
            $table->string('observaciones', 255)->nullable();
            $table->string('codigo', 20)->nullable()->unique();   // confirmación: RES-000012
            // Preparación para pagos (sin implementar)
            $table->string('metodo_pago', 40)->nullable();
            $table->string('estado_pago', 30)->default('sin_pago');
            $table->timestamp('fecha_pago')->nullable();
            $table->string('referencia_bancaria', 80)->nullable();
            $table->string('confirmacion_transaccion', 80)->nullable();
            $table->timestamps();

            $table->index(['servicio_id', 'fecha', 'hora', 'estado']);
            $table->index(['usuario_id', 'fecha', 'hora']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservaciones');
        Schema::dropIfExists('servicios');
    }
};
