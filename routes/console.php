<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Actividad 5.9 · Marca como «expirado» cada apartado cuya fecha límite pasó y devuelve las piezas al stock.
Artisan::command('apartados:expirar', function () {
    $total = \App\Models\Apartado::expirarVencidos();
    $this->info("Apartados expirados: {$total}");
})->purpose('Expira los apartados vencidos y devuelve su stock');

Schedule::command('apartados:expirar')->hourly();
