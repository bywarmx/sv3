<?php

return [
    // Identidad basica de la app y zona horaria del servidor.
    'app_name' => 'BYW Secure v4',
    'timezone' => 'America/Mexico_City',
    'secure' => true,
    // null autodetecta raiz/subdirectorio; usa '' para forzar raiz o 'carpeta' para forzar subdirectorio.
    'app_base_path' => null,

    // Configuracion de sesion PHP.
    'session_name' => 'byw_secure_sv4_session',
    'session_lifetime' => 60 * 60 * 24 * 8, // 8 dias

    // Carpeta donde se guardan sesiones, jobs, logs, cache y archivos temporales.
    'storage_path' => dirname(__DIR__) . '/storage',

    // Duracion de jobs legacy y prefijo opcional para descargas proxy.
    'legacy_job_ttl' => 12 * 60 * 60,
    'proxy_download_prefix' => 'Bywarrior_',
    'proxy_file_size_limit' => 1024 * 1024 * 1024 * 1024,
    'debrid' => false,
    'debrid_plugin' => 'real-debrid_com',

    // Integracion Telegram.
    'telegram_bot' => getenv('BYW_TELEGRAM_BOT') ?: '5901274026:AAGbzSudcyKYj_WyYo6HDqy3G0bvfURqJUk',
    'telegram_login_url' => getenv('BYW_TELEGRAM_LOGIN_URL') ?: 'https://vip.byw.workers.dev/tg-login',
    'telegram_check_url' => getenv('BYW_TELEGRAM_CHECK_URL') ?: 'https://vip.byw.workers.dev/check-tg-user',
    'telegram_login_origin' => getenv('BYW_TELEGRAM_LOGIN_ORIGIN') ?: 'https://vip.byw.workers.dev',
    'telegram_chats' => [
        '394034313' => 'Bywarrior',
        '1416120977' => 'Geramel',
        '7866305589' => 'Bywarrior 2',
    ],
    'admin_telegram_ids' => [
        '394034313',
    ],

    // Usuarios locales. Genera un hash con:
    // php -r "echo password_hash('010286', PASSWORD_DEFAULT), PHP_EOL;"
    'users' => [
        'admin' => '$2y$10$b6jT5b3Rj.iW38NH6HH3uO8y/COwfV268PEvBvfaAOiUfT9wfXRA2',
    ],

    // Cabeceras defensivas basicas para respuestas web.
    'security_headers' => [
        'X-Frame-Options' => 'DENY',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
    ],
];
