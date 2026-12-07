<?php

/*
 * Actividad 5.10 · Configuración del proceso de pago.
 * "simulada" usa el servicio local PasarelaSimulada (modo prueba, sin dinero real).
 * Para una pasarela real (Stripe, Mercado Pago, PayPal) se crea otra clase que implemente
 * App\Services\Pagos\PasarelaPago y se cambia PAGOS_PASARELA; el controlador no cambia.
 */
return [
    'pasarela' => env('PAGOS_PASARELA', 'simulada'),
    'nombre' => env('PAGOS_NOMBRE', 'PasarelaSim (modo prueba, compatible con Stripe)'),
    'moneda' => 'MXN',
    // Un pago "procesando" bloquea otro intento del mismo pedido durante estos segundos.
    'bloqueo_segundos' => 120,
];
