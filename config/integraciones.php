<?php

/*
 * Proyecto Final · APIs de terceros. Todas las llaves viven en el .env (nunca en el repositorio):
 *   Google Sign-In (OAuth 2.0 / OpenID Connect) · Google reCAPTCHA v2 · Cloudinary · Stripe (modo Test/Sandbox).
 * Cada servicio se comunica con su API por HTTPS usando el cliente HTTP de Laravel (sin paquetes extra).
 */
return [
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    'recaptcha' => [
        'secret' => env('RECAPTCHA_SECRET'),
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        // Activo cuando hay secreto, salvo que se apague explícitamente (RECAPTCHA_ENABLED=false).
        'enabled' => env('RECAPTCHA_ENABLED') !== null ? filter_var(env('RECAPTCHA_ENABLED'), FILTER_VALIDATE_BOOL) : ! empty(env('RECAPTCHA_SECRET')),
    ],

    'cloudinary' => [
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
        'api_key' => env('CLOUDINARY_API_KEY'),
        'api_secret' => env('CLOUDINARY_API_SECRET'),
        'folder' => env('CLOUDINARY_FOLDER', 'bancoropa/avatares'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'publishable' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => 'mxn',
    ],
];
