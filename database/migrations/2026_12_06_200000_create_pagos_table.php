<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actividad 5.10 · Transacciones de pago del usuario final.
 * Cada fila es un intento de pago contra la pasarela (aprobado, rechazado…), ligado al usuario
 * autenticado y al pedido. Nunca se guarda el número completo de la tarjeta ni el CVV.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagos', function (Blueprint $table) {
            $table->id();                                                     // ID del pago
            $table->foreignId('usuario_id')->constrained('usuarios');          // usuario autenticado (sale del token)
            $table->string('tipo_operacion', 20)->default('pedido');           // pedido (apartado/reservacion: reservado)
            $table->foreignId('orden_id')->constrained('ordenes');             // pedido pagado
            $table->string('numero_transaccion', 40)->nullable()->unique();    // TXN-985624785 (lo asigna la pasarela)
            $table->string('metodo', 30);                                      // tarjeta · paypal · transferencia
            $table->decimal('monto', 10, 2);                                   // calculado por el servidor
            $table->char('moneda', 3)->default('MXN');
            $table->string('estado', 20)->default('pendiente');               // pendiente · procesando · aprobado · rechazado · cancelado · reembolsado
            $table->date('fecha_pago')->nullable();
            $table->time('hora_pago')->nullable();
            $table->string('pasarela', 60);                                    // nombre de la pasarela utilizada
            $table->string('referencia_pasarela', 80)->nullable();             // referencia generada por la pasarela
            $table->string('codigo_respuesta', 40)->nullable();                // approved · card_declined · insufficient_funds · gateway_unavailable
            $table->string('mensaje', 255)->nullable();                        // mensaje del servicio de pago
            $table->json('respuesta_pasarela')->nullable();                    // respuesta completa (sin datos de tarjeta)
            $table->string('tarjeta_marca', 20)->nullable();
            $table->char('tarjeta_ultimos4', 4)->nullable();
            $table->string('clave_idempotencia', 64)->unique();                // evita cobros duplicados
            $table->timestamps();

            $table->index(['usuario_id', 'estado']);
            $table->index(['orden_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos');
    }
};
