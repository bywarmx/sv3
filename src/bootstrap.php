<?php

declare(strict_types=1);

// Carga la configuracion local de la instalacion.
$configFile = dirname(__DIR__) . '/config/config.php';
$config = require $configFile;

$accountFile = dirname(__DIR__) . '/config/account.php';
if (is_file($accountFile)) {
    $accounts = require $accountFile;
    if (is_array($accounts)) {
        if (isset($accounts['accounts']) && is_array($accounts['accounts'])) {
            $accounts = $accounts['accounts'];
        }
        $config['accounts'] = array_merge($config['accounts'] ?? [], $accounts);
    }
}

// Sobrescribe con ajustes dinamicos guardados desde el panel Admin (storage/admin_settings.json).
$adminSettingsFile = ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')) . '/admin_settings.json';
if (is_file($adminSettingsFile)) {
    $rawSettings = @file_get_contents($adminSettingsFile);
    if ($rawSettings !== false) {
        $savedSettings = json_decode($rawSettings, true);
        if (is_array($savedSettings)) {
            $scalarKeys = [
                'app_name',
                'timezone',
                'app_base_path',
                'session_name',
                'session_lifetime',
                'legacy_job_ttl',
                'proxy_download_prefix',
                'proxy_file_size_limit',
                'url_shortener_enabled',
                'url_shortener_provider',
                'url_shortener_api_url',
                'url_shortener_api_token',
                'debrid',
                'debrid_plugin',
                'telegram_bot',
                'telegram_login_url',
                'telegram_check_url',
                'telegram_login_origin',
            ];
            foreach ($scalarKeys as $k) {
                if (array_key_exists($k, $savedSettings)) {
                    $config[$k] = $savedSettings[$k];
                }
            }
            if (isset($savedSettings['telegram_chats']) && is_array($savedSettings['telegram_chats'])) {
                $config['telegram_chats'] = $savedSettings['telegram_chats'];
            }
            if (isset($savedSettings['admin_telegram_ids']) && is_array($savedSettings['admin_telegram_ids'])) {
                $config['admin_telegram_ids'] = $savedSettings['admin_telegram_ids'];
            }
            if (isset($savedSettings['users']) && is_array($savedSettings['users']) && !empty($savedSettings['users'])) {
                $config['users'] = $savedSettings['users'];
            }
            if (isset($savedSettings['accounts']) && is_array($savedSettings['accounts'])) {
                $config['accounts'] = $savedSettings['accounts'];
            }
            if (isset($savedSettings['security_headers']) && is_array($savedSettings['security_headers'])) {
                $config['security_headers'] = $savedSettings['security_headers'];
            }
            if (isset($savedSettings['http']) && is_array($savedSettings['http'])) {
                $config['http'] = array_merge($config['http'] ?? [], $savedSettings['http']);
            }
        }
    }
}

// Aplica zona horaria y cabeceras de seguridad antes de emitir HTML.
date_default_timezone_set($config['timezone'] ?? 'UTC');

// Detecta si es una descarga publica (?file= o /dl/{hash}/...) para no iniciar sesion ni emitir headers no-store.
$requestUriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!isset($_GET['file']) && preg_match('#(?:^|/)(?:dl|index\.php)/([a-fA-F0-9]{6,32})/([^/?]+)$#', $requestUriPath, $dlMatch)) {
    $_GET['file'] = $dlMatch[1];
    $_GET['dl'] = '1';
}
$isPublicFileDownload = isset($_GET['file']) && is_string($_GET['file']) && $_GET['file'] !== '';

if (!$isPublicFileDownload) {
    foreach (($config['security_headers'] ?? []) as $name => $value) {
        header($name . ': ' . $value);
    }
}

// Crea las carpetas de almacenamiento que usa el panel con permisos compatibles para grupo web.
$storageDirs = [
    $config['storage_path'],
    $config['storage_path'] . '/jobs',
    $config['storage_path'] . '/sessions',
    $config['storage_path'] . '/cache',
    $config['storage_path'] . '/logs',
];

foreach ($storageDirs as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
        @chmod($dir, 0775);
    }
}

if (!$isPublicFileDownload) {
    // Guarda sesiones dentro del proyecto para evitar depender de /tmp.
    $sessionsPath = $config['storage_path'] . '/sessions';
    session_save_path($sessionsPath);

    $sessionLifetime = (int) ($config['session_lifetime'] ?? (60 * 60 * 24 * 8));
    if ($sessionLifetime < 0) {
        $sessionLifetime = 0;
    }
    ini_set('session.gc_maxlifetime', (string) $sessionLifetime);

    // Limpieza probabilistica (5% de peticiones) de sesiones caducadas para no penalizar cada llamada AJAX.
    if ($sessionLifetime > 0 && random_int(1, 20) === 1) {
        $sessionExpiration = time() - $sessionLifetime;
        foreach (glob($sessionsPath . '/sess_*') ?: [] as $sessionFile) {
            if (!is_file($sessionFile)) {
                continue;
            }

            $modifiedAt = @filemtime($sessionFile);
            if ($modifiedAt !== false && $modifiedAt < $sessionExpiration) {
                @unlink($sessionFile);
            }
        }
    }

    // Detecta HTTPS incluso detras de Cloudflare Tunnel o reverse proxy.
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

    // Configura cookie de sesion con HttpOnly y SameSite.
    session_name($config['session_name'] ?? 'byw_secure_sv4_session');
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Carga helpers, autenticacion, motor de plugins, jobs y API.
require __DIR__ . '/helpers.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/plugins.php';
require __DIR__ . '/jobs.php';
require dirname(__DIR__) . '/class.php';
require __DIR__ . '/api.php';
