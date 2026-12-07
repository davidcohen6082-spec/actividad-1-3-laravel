<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actividad 5.9 · Los pedidos quedan listos para una futura integración de pagos.
 * No se implementa ningún cobro: solo se reservan los campos que usará esa etapa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes', function (Blueprint $table) {
            $table->timestamp('confirmado_en')->nullable()->after('notas');          // confirmación previa al pago
            $table->string('metodo_pago', 40)->nullable()->after('confirmado_en');
            $table->string('estado_pago', 30)->default('sin_pago')->after('metodo_pago'); // sin_pago · pendiente · pagado
            $table->timestamp('fecha_pago')->nullable()->after('estado_pago');
            $table->string('referencia_bancaria', 80)->nullable()->after('fecha_pago');
            $table->string('confirmacion_transaccion', 80)->nullable()->after('referencia_bancaria');
        });
    }

    public function down(): void
    {
        Schema::table('ordenes', function (Blueprint $table) {
            $table->dropColumn(['confirmado_en', 'metodo_pago', 'estado_pago', 'fecha_pago', 'referencia_bancaria', 'confirmacion_transaccion']);
        });
    }
};
