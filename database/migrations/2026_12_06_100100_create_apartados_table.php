<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Actividad 5.9 · Apartados: reserva temporal de un producto a nombre del usuario autenticado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apartados', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usuario_id')->constrained('usuarios')->onUpdate('cascade')->onDelete('cascade');
            $table->foreignId('producto_id')->constrained('productos')->onUpdate('cascade')->onDelete('restrict');
            $table->unsignedInteger('cantidad')->default(1);
            $table->timestamp('fecha_limite');
            $table->string('estado', 20)->default('pendiente'); // pendiente · confirmado · cancelado · expirado
            $table->string('notas', 255)->nullable();
            $table->timestamp('confirmado_en')->nullable();
            // Preparación para pagos (sin implementar)
            $table->string('metodo_pago', 40)->nullable();
            $table->string('estado_pago', 30)->default('sin_pago');
            $table->timestamp('fecha_pago')->nullable();
            $table->string('referencia_bancaria', 80)->nullable();
            $table->string('confirmacion_transaccion', 80)->nullable();
            $table->timestamps();

            $table->index(['usuario_id', 'estado']);
            $table->index(['estado', 'fecha_limite']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apartados');
    }
};
