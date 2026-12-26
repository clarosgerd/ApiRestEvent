<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'openwa' => [
    'base_url' => env('OPENWA_BASE_URL', 'http://localhost:2785'),
    'api_key' => env('OPENWA_API_KEY'),
    'session_id' => env('OPENWA_SESSION_ID'),
    ],

    // WhatsApp Business API oficial por organizador (08/10/2026) — a
    // diferencia de openwa (sesión global, una sola cuenta para todo el
    // sistema), las credenciales reales son por organizador (ver
    // WhatsappCuenta) — acá solo vive la URL base de la API de Meta, igual
    // para cualquier cuenta.
    'whatsapp_cloud' => [
        'base_url' => env('WHATSAPP_CLOUD_BASE_URL', 'https://graph.facebook.com/v21.0'),
    ],

    // Solo consumo (de solo lectura) — no creamos ni administramos nada en
    // ChronoTrack, solo leemos resultados de eventos que el organizador ya
    // registró ahí. Ver App\Services\ChronoTrackClient y
    // brain/groovy-chasing-ladybug.md (sync de resultados, 09/08/2026).
    'chronotrack' => [
        'base_url'  => env('CHRONOTRACK_BASE_URL', 'https://api.chronotrack.com/api'),
        'client_id' => env('CHRONOTRACK_CLIENT_ID'),
        'user_id'   => env('CHRONOTRACK_USER_ID'),
        'user_pass' => env('CHRONOTRACK_USER_PASS'),
    ],

    // SIP multi-banco (28/08/2026) — secreto compartido para los
    // endpoints /internal/* que devuelven credenciales SIP reales
    // (nunca pasan por auth:admins/sanctum, es tráfico server-to-server
    // desde elascenso/event, no algo que un navegador deba poder llamar
    // nunca). Ver Http/Middleware/RequiresInternalSecret y
    // brain/api_rest_event/PLAN-SIP-MULTIBANCO-28082026.md.
    'internal' => [
        'secret' => env('INTERNAL_API_SECRET'),
    ],

    // Pagos tardíos (27/12/2026): URL completa de api/interno_estado_pago.php
    // en `event`, para preguntar a la pasarela antes de vencer una
    // inscripción. Vacía = se vence sin preguntar, como antes. Ver
    // EstadoPasarelaService.
    'event_internal' => [
        'url' => env('EVENT_INTERNAL_URL'),
    ],

    // Rutas que confirman pagos (26/12/2026) — ver RequiresPaymentSecret.
    // Usan el mismo secreto de arriba; esto solo decide si se rechaza a
    // quien no lo manda (true) o solo se registra (false, valor inicial).
    'pagos' => [
        'exigir_secreto' => (bool) env('PAGOS_EXIGIR_SECRETO', false),
        // Pagos tardíos (27/12/2026): copia de cada aviso al equipo, además
        // del organizador. Ver RecuperarPagoTardioAction.
        'aviso_correo' => env('PAGOS_AVISO_CORREO'),
    ],

    // Sync de congresos externos (07/09/2026) — secreto DISTINTO del de
    // arriba, para el endpoint que llama un Google Apps Script de un
    // organizador externo (ej. COLABIOCLI 2026), no nuestro propio
    // backend. Ver Http/Middleware/RequiresExternalSyncSecret y
    // brain/PLAN-SYNC-CONGRESO-EXTERNO-07092026.md.
    'external_sync' => [
        'secret' => env('EXTERNAL_SYNC_SECRET'),
    ],

    // Lookup de participante por QR (12/09/2026) — para la app Android/iOS
    // que va a construir un equipo aparte (fuera de nuestro alcance). Ver
    // Http/Middleware/RequiresExternalQrLookupSecret.
    'external_qr_lookup' => [
        'secret' => env('EXTERNAL_QR_LOOKUP_SECRET'),
    ],

    // SmartStand (26/09/2026) — link de ingreso de las empresas expositoras
    // (expositor.php del sitio público). Se usa en el correo de credenciales
    // cuando el evento no configuró su propio `dashboard_url`: sin link, la
    // empresa recibe usuario y contraseña pero no sabe dónde ingresarlos.
    'smartstand' => [
        'panel_url' => env('SMARTSTAND_PANEL_URL', 'https://events.inscrito.net/expositor.php'),
    ],

];
