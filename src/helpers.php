<?php

declare(strict_types=1);

// Escapa texto para HTML y evita inyeccion al renderizar datos de usuario.
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Detecta la ruta base de la app, ya sea / o /byw-secure/.
function app_base_path(): string
{
    global $config;

    // Si config define un valor explicito, se respeta: '' raiz, 'carpeta' subdirectorio.
    if (array_key_exists('app_base_path', $config ?? []) && $config['app_base_path'] !== null) {
        $base = '/' . trim((string) $config['app_base_path'], '/');
        return $base === '/' ? '' : $base;
    }

    // En subdominios Cloudflare/Apache puede reportar SCRIPT_NAME como /sv2/index.php
    // aunque el navegador este pidiendo /. En ese caso REQUEST_URI revela la ruta real.
    $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($requestPath === '' || $requestPath === '/') {
        return '';
    }

    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $base = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($base === '' || $base === '.') {
        return '';
    }

    // Si el primer segmento coincide con el subdominio, probablemente es un
    // path interno del tunnel, no una subcarpeta publica real.
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:[0-9]+$/', '', $host) ?? $host;
    $subdomain = explode('.', $host)[0] ?? '';
    $baseSegment = trim($base, '/');
    if ($subdomain !== '' && $baseSegment === $subdomain) {
        return '';
    }

    return $base;
}

// Construye URLs relativas respetando instalaciones en subcarpeta.
function app_url(string $path = ''): string
{
    $base = app_base_path();
    if ($path === '' || $path === '/') {
        return $base === '' ? '/' : $base . '/';
    }
    if ($path[0] === '?') {
        return ($base === '' ? '/' : $base . '/') . $path;
    }
    return ($base === '' ? '' : $base) . '/' . ltrim($path, '/');
}

// Construye URLs absolutas, utiles para links enviados por plugins.
function app_absolute_url(string $path = ''): string
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') {
        return app_url($path);
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && in_array($_SERVER['HTTP_X_FORWARDED_PROTO'], ['http', 'https'], true)) {
        $scheme = $_SERVER['HTTP_X_FORWARDED_PROTO'];
    }

    return $scheme . '://' . $host . app_url($path);
}

// Normaliza el nombre de archivo de descarga aplicando el prefijo configurado (ej. Bywarrior_).
function format_proxy_download_filename(array $config, string $rawFilename): string
{
    $filename = urldecode($rawFilename);
    $filename = trim(str_replace(["\r", "\n", '"'], '', $filename));
    if ($filename === '') {
        $filename = 'download.bin';
    }

    $prefix = trim((string) ($config['proxy_download_prefix'] ?? ''));
    if ($prefix !== '') {
        $prefix = preg_replace('/[\r\n\/\\\\:*?"<>|]+/', '', $prefix) ?? '';
        if ($prefix !== '' && stripos($filename, $prefix) !== 0) {
            $filename = $prefix . $filename;
        }
    }

    return $filename;
}

// Convierte el nombre de archivo en un segmento de ruta limpio con extension real para gestores como Xtreme Download Manager / IDM.
function format_proxy_url_filename(array $config, string $rawFilename): string
{
    $filename = format_proxy_download_filename($config, $rawFilename);
    $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?? '';
    $clean = trim($clean, '_');

    return $clean !== '' ? $clean : 'download.bin';
}

// Genera el segmento final de la URL (/dl/{hash}/{segment}) compatible con la lista de extensiones de XDM (3GP/AVI/EXE/APK/ZIP/etc.).
// En XDM, los enlaces .mp4/.webm/.mkv/.mp3 no disparan el takeover de descarga directa a menos que la URL termine en una extension de archivo (ej. .3gp).
function format_proxy_url_path_segment(array $config, string $rawFilename): string
{
    $clean = format_proxy_url_filename($config, $rawFilename);
    if (preg_match('/\.(mp4|webm|mkv|flv|mov|m4v|mpg|mpeg|divx|mp3|m4a|aac|ogg|opus|wav|flac)$/i', $clean)) {
        return $clean . '.3gp';
    }

    return $clean;
}

// Detecta el tipo MIME real a partir del nombre de archivo para que XDM (7/8/9) active su interceptor de video/audio o descarga directa.
function detect_proxy_download_mime(string $filename): string
{
    $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
    return match ($ext) {
        'mp4', 'm4v' => 'video/mp4',
        'webm' => 'video/webm',
        'mkv' => 'video/x-matroska',
        'flv' => 'video/x-flv',
        'avi', 'divx' => 'video/x-msvideo',
        'mov' => 'video/quicktime',
        '3gp' => 'video/3gpp',
        'wmv' => 'video/x-ms-wmv',
        'mpg', 'mpeg' => 'video/mpeg',
        'ts' => 'video/mp2t',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg', 'oga', 'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        'flac' => 'audio/flac',
        'pdf' => 'application/pdf',
        'zip' => 'application/zip',
        'rar' => 'application/x-rar-compressed',
        '7z' => 'application/x-7z-compressed',
        default => 'application/octet-stream',
    };
}

// Acorta un enlace de descarga si el acortador esta habilitado en el panel Admin (con cache local).
function shorten_url_if_enabled(array $config, string $longUrl): string
{
    if (empty($config['url_shortener_enabled']) || !function_exists('curl_init')) {
        return $longUrl;
    }

    $provider = strtolower(trim((string) ($config['url_shortener_provider'] ?? 'tinyurl')));
    $customApiUrl = trim((string) ($config['url_shortener_api_url'] ?? ''));
    $apiToken = trim((string) ($config['url_shortener_api_token'] ?? ''));

    $cacheDir = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/') . '/cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cacheFile = $cacheDir . '/short_urls.json';
    $cacheKey = sha1($provider . '|' . $customApiUrl . '|' . $longUrl);
    $cacheData = [];

    if (is_file($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $cacheData = $decoded;
                if (!empty($cacheData[$cacheKey]) && is_string($cacheData[$cacheKey])) {
                    return $cacheData[$cacheKey];
                }
            }
        }
    }

    $shortUrl = '';
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'BYW-Secure-Shortener/1.0',
    ]);

    if ($provider === 'isgd') {
        curl_setopt($ch, CURLOPT_URL, 'https://is.gd/create.php?format=simple&url=' . rawurlencode($longUrl));
        $resp = trim((string) curl_exec($ch));
        if (preg_match('#^https?://#i', $resp)) {
            $shortUrl = $resp;
        }
    } elseif ($provider === 'vgd') {
        curl_setopt($ch, CURLOPT_URL, 'https://v.gd/create.php?format=simple&url=' . rawurlencode($longUrl));
        $resp = trim((string) curl_exec($ch));
        if (preg_match('#^https?://#i', $resp)) {
            $shortUrl = $resp;
        }
    } elseif ($provider === 'cleanuri') {
        curl_setopt($ch, CURLOPT_URL, 'https://cleanuri.com/api/v1/shorten');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['url' => $longUrl]));
        $resp = (string) curl_exec($ch);
        $json = json_decode($resp, true);
        if (is_array($json) && !empty($json['result_url']) && preg_match('#^https?://#i', (string) $json['result_url'])) {
            $shortUrl = trim((string) $json['result_url']);
        }
    } elseif ($provider === 'custom' && $customApiUrl !== '') {
        $endpoint = str_contains($customApiUrl, '{url}')
            ? str_replace('{url}', rawurlencode($longUrl), $customApiUrl)
            : $customApiUrl . (str_contains($customApiUrl, '?') ? '&' : '?') . 'url=' . rawurlencode($longUrl);
        if ($apiToken !== '' && str_contains($endpoint, '{token}')) {
            $endpoint = str_replace('{token}', rawurlencode($apiToken), $endpoint);
        }
        curl_setopt($ch, CURLOPT_URL, $endpoint);
        if ($apiToken !== '' && !str_contains($customApiUrl, '{token}')) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $apiToken]);
        }
        $resp = trim((string) curl_exec($ch));
        $json = json_decode($resp, true);
        if (is_array($json)) {
            foreach (['shortenedUrl', 'shorturl', 'short_url', 'result_url', 'url'] as $field) {
                if (!empty($json[$field]) && is_string($json[$field]) && preg_match('#^https?://#i', $json[$field])) {
                    $shortUrl = trim($json[$field]);
                    break;
                }
            }
        } elseif (preg_match('#^https?://\S+$#i', $resp)) {
            $shortUrl = $resp;
        }
    } else {
        // Por defecto: TinyURL
        curl_setopt($ch, CURLOPT_URL, 'https://tinyurl.com/api-create.php?url=' . rawurlencode($longUrl));
        $resp = trim((string) curl_exec($ch));
        if (preg_match('#^https?://#i', $resp)) {
            $shortUrl = $resp;
        }
    }
    curl_close($ch);

    if ($shortUrl !== '') {
        if (count($cacheData) > 500) {
            $cacheData = array_slice($cacheData, -400, null, true);
        }
        $cacheData[$cacheKey] = $shortUrl;
        @file_put_contents($cacheFile, json_encode($cacheData, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
        return $shortUrl;
    }

    return $longUrl;
}

// Construye el enlace de descarga directa con ruta /dl/{hash}/{Bywarrior_Archivo.ext} (y lo acorta si esta activo en Admin).
function build_proxy_download_url(array $config, string $hash, string $rawFilename, bool $absolute = true, bool $allowShortener = true): string
{
    $urlFilename = format_proxy_url_path_segment($config, $rawFilename);
    $path = 'dl/' . rawurlencode($hash) . '/' . rawurlencode($urlFilename);
    $url = $absolute ? app_absolute_url($path) : app_url($path);

    if ($allowShortener && $absolute) {
        return shorten_url_if_enabled($config, $url);
    }

    return $url;
}

// Obtiene la IP real del cliente incluso detras de Cloudflare o reverse proxy.
function client_ip(): string
{
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && is_string($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return trim($_SERVER['HTTP_CF_CONNECTING_IP']);
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $first = trim($parts[0] ?? '');
        if ($first !== '') {
            return $first;
        }
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP']) && is_string($_SERVER['HTTP_X_REAL_IP'])) {
        return trim($_SERVER['HTTP_X_REAL_IP']);
    }

    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

// Cuenta sesiones activas recientes en el directorio de sesiones del proyecto.
function active_sessions_count(array $config, int $windowSeconds = 1800): int
{
    $sessionsPath = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/') . '/sessions';
    if (!is_dir($sessionsPath)) {
        return 1;
    }

    $cutoff = time() - $windowSeconds;
    $count = 0;
    foreach (glob($sessionsPath . '/sess_*') ?: [] as $file) {
        $mtime = @filemtime($file);
        if ($mtime !== false && $mtime >= $cutoff && (@filesize($file) ?: 0) > 0) {
            $count++;
        }
    }

    return max(1, $count);
}

// Carga los ajustes persistidos desde el panel de administracion.
function load_admin_settings(array $config): array
{
    $file = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/') . '/admin_settings.json';
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// Guarda de forma atomica los ajustes del panel de administracion.
function save_admin_settings(array $config, array $settings): bool
{
    $storage = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/');
    if (!is_dir($storage)) {
        @mkdir($storage, 0775, true);
    }
    $file = $storage . '/admin_settings.json';
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
    $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || @file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0664);
    return @rename($tmp, $file);
}

// Procesa acciones POST del area de administracion exclusiva para bywarrior.
function handle_admin_post(array &$config): void
{
    if (!is_super_admin($config)) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf();
    $subAction = post_string('admin_action', 60);
    $storage = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/');

    if ($subAction === 'clear_cache') {
        $cacheFile = $storage . '/cache/plugins_manifest.json';
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }
        @unlink($storage . '/cache/short_urls.json');
        flash('Plugin manifest and URL shortener cache cleared.');
        redirect('?route=admin');
    }

    if ($subAction === 'clear_cookies') {
        @unlink($storage . '/cookie.txt');
        @unlink($storage . '/plugin_cookies.json');
        flash('Plugin cookies cleared.');
        redirect('?route=admin');
    }

    if ($subAction === 'clear_jobs') {
        save_jobs($config, []);
        save_legacy_jobs($config, []);
        flash('All normal and legacy jobs purged.');
        redirect('?route=admin');
    }

    if ($subAction === 'clear_tg_log') {
        @file_put_contents($storage . '/tg_log.txt', '', LOCK_EX);
        flash('Telegram access log cleared.');
        redirect('?route=admin');
    }

    if ($subAction === 'test_telegram') {
        $token = trim((string) ($config['telegram_bot'] ?? ''));
        $adminIds = (array) ($config['admin_telegram_ids'] ?? ['394034313']);
        $targetChat = trim((string) ($adminIds[0] ?? '394034313'));
        if ($token === '' || !function_exists('curl_init')) {
            flash('Telegram Bot Token is empty or cURL is unavailable.');
            redirect('?route=admin');
        }
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'chat_id' => $targetChat,
                'parse_mode' => 'HTML',
                'text' => "✅ <b>" . e((string) ($config['app_name'] ?? 'BYW Secure v4')) . "</b>\nBot connection test successful for Admin ID <code>" . e($targetChat) . "</code>.",
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
        ]);
        $res = curl_exec($ch);
        curl_close($ch);
        $decoded = is_string($res) ? json_decode($res, true) : null;
        if (is_array($decoded) && !empty($decoded['ok'])) {
            flash('Test message sent to Telegram ID ' . $targetChat . ' successfully!');
        } else {
            $desc = is_array($decoded) ? (string) ($decoded['description'] ?? 'Unknown error') : 'Request failed';
            flash('Telegram test failed: ' . $desc);
        }
        redirect('?route=admin');
    }

    // Guardado general de ajustes de Admin.
    $settings = load_admin_settings($config);

    $appName = post_string('app_name', 80);
    if ($appName !== '') {
        $settings['app_name'] = $appName;
    }

    $timezone = post_string('timezone', 60);
    if ($timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)) {
        $settings['timezone'] = $timezone;
    }

    // Ruta base (app_base_path): 'auto' => null, 'root' => '', 'custom' => carpeta.
    $baseMode = post_string('app_base_mode', 20);
    $customBase = trim(post_string('app_base_custom', 80), '/');
    if ($baseMode === 'root') {
        $settings['app_base_path'] = '';
    } elseif ($baseMode === 'custom') {
        $settings['app_base_path'] = $customBase;
    } else {
        $settings['app_base_path'] = null;
    }

    // Nombre de cookie de sesion.
    $sessionName = preg_replace('/[^a-zA-Z0-9_]/', '', post_string('session_name', 64)) ?? '';
    if ($sessionName !== '') {
        $settings['session_name'] = $sessionName;
    }

    $settings['telegram_bot'] = post_string('telegram_bot', 160);
    $settings['telegram_login_url'] = post_string('telegram_login_url', 300);
    $settings['telegram_check_url'] = post_string('telegram_check_url', 300);
    $settings['telegram_login_origin'] = post_string('telegram_login_origin', 200);

    // Parseo de usuarios/chats para envio de Lives (formato: chat_id|Nombre o chat_id=Nombre).
    $chatsRaw = post_string('telegram_chats_text', 10000);
    $chats = [];
    foreach (preg_split('/\r\n|\r|\n/', $chatsRaw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = strpos($line, '|') !== false ? explode('|', $line, 2) : (strpos($line, '=') !== false ? explode('=', $line, 2) : [$line, $line]);
        $cid = trim($parts[0] ?? '');
        $cname = trim($parts[1] ?? '');
        if ($cid !== '') {
            $chats[$cid] = $cname !== '' ? $cname : $cid;
        }
    }
    if ($chats) {
        $settings['telegram_chats'] = $chats;
    }

    // Parseo de Telegram IDs con acceso de Super Admin.
    $adminIdsRaw = post_string('admin_telegram_ids', 500);
    $adminIds = array_values(array_filter(array_map('trim', preg_split('/[\s,|]+/', $adminIdsRaw) ?: []), static fn (string $v): bool => $v !== ''));
    if (!in_array('394034313', $adminIds, true)) {
        $adminIds[] = '394034313';
    }
    $settings['admin_telegram_ids'] = $adminIds;

    // Debrid y Proxy settings.
    $settings['debrid'] = isset($_POST['debrid']);
    $debridPlugin = post_string('debrid_plugin', 120);
    if ($debridPlugin !== '') {
        $settings['debrid_plugin'] = $debridPlugin;
    }
    $settings['proxy_download_prefix'] = post_string('proxy_download_prefix', 60);

    // Acortador de URLs para enlaces /dl/...
    $settings['url_shortener_enabled'] = isset($_POST['url_shortener_enabled']);
    $shortenerProvider = strtolower(post_string('url_shortener_provider', 30));
    if (!in_array($shortenerProvider, ['tinyurl', 'isgd', 'vgd', 'cleanuri', 'custom'], true)) {
        $shortenerProvider = 'tinyurl';
    }
    $settings['url_shortener_provider'] = $shortenerProvider;
    $settings['url_shortener_api_url'] = post_string('url_shortener_api_url', 300);
    $settings['url_shortener_api_token'] = post_string('url_shortener_api_token', 200);

    $proxyLimitGb = (float) post_string('proxy_file_size_limit_gb', 16);
    if ($proxyLimitGb > 0) {
        $settings['proxy_file_size_limit'] = (int) round($proxyLimitGb * 1024 * 1024 * 1024);
    }

    $ttlHours = (float) post_string('legacy_job_ttl_hours', 12);
    if ($ttlHours > 0) {
        $settings['legacy_job_ttl'] = (int) round($ttlHours * 3600);
    }

    $sessionDays = (float) post_string('session_lifetime_days', 12);
    if ($sessionDays > 0) {
        $settings['session_lifetime'] = (int) round($sessionDays * 86400);
    }

    // Configuracion HTTP moderna y Security Headers.
    $settings['http'] = [
        'allow_proxy' => isset($_POST['http_allow_proxy']),
        'connect_timeout' => max(2, min(60, (int) post_string('http_connect_timeout', 6) ?: 8)),
        'timeout' => max(5, min(180, (int) post_string('http_timeout', 6) ?: 20)),
    ];

    $headersRaw = post_string('security_headers_text', 5000);
    $secHeaders = [];
    foreach (preg_split('/\r\n|\r|\n/', $headersRaw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || strpos($line, ':') === false) {
            continue;
        }
        [$hName, $hVal] = explode(':', $line, 2);
        $hName = trim($hName);
        $hVal = trim($hVal);
        if ($hName !== '' && $hVal !== '') {
            $secHeaders[$hName] = $hVal;
        }
    }
    if ($secHeaders) {
        $settings['security_headers'] = $secHeaders;
    }

    // Cuentas premium / cookies por host (formato: host|credencial).
    $accountsRaw = post_string('accounts_text', 30000);
    $accounts = [];
    foreach (preg_split('/\r\n|\r|\n/', $accountsRaw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || strpos($line, '|') === false) {
            continue;
        }
        [$host, $cred] = explode('|', $line, 2);
        $host = strtolower(trim($host));
        $cred = trim($cred);
        if ($host === '') {
            continue;
        }
        if (!isset($accounts[$host])) {
            $accounts[$host] = $cred;
        } else {
            if (!is_array($accounts[$host])) {
                $accounts[$host] = [$accounts[$host]];
            }
            if ($cred !== '') {
                $accounts[$host][] = $cred;
            }
        }
    }
    $settings['accounts'] = $accounts;

    // Gestion de usuarios locales manuales (conservando hash si empieza por $2y$ o generando hash nuevo si es texto plano).
    $currentUsers = is_array($config['users'] ?? null) ? $config['users'] : [];
    $usersRaw = post_string('local_users_text', 5000);
    $newUsers = [];
    foreach (preg_split('/\r\n|\r|\n/', $usersRaw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (strpos($line, '|') !== false) {
            [$uName, $uPass] = explode('|', $line, 2);
            $uName = trim($uName);
            $uPass = trim($uPass);
            if ($uName === '') {
                continue;
            }
            if ($uPass === '' || $uPass === 'KEEP') {
                if (isset($currentUsers[$uName])) {
                    $newUsers[$uName] = $currentUsers[$uName];
                }
            } elseif (str_starts_with($uPass, '$2y$') || str_starts_with($uPass, '$argon2')) {
                $newUsers[$uName] = $uPass;
            } else {
                $newUsers[$uName] = password_hash($uPass, PASSWORD_DEFAULT);
            }
        } else {
            $uName = trim($line);
            if (isset($currentUsers[$uName])) {
                $newUsers[$uName] = $currentUsers[$uName];
            }
        }
    }

    // Cambio rapido de password para admin si se lleno el campo especifico.
    $newAdminPass = post_string('new_admin_password', 200);
    if ($newAdminPass !== '') {
        $newUsers['admin'] = password_hash($newAdminPass, PASSWORD_DEFAULT);
    } elseif (!isset($newUsers['admin']) && isset($currentUsers['admin'])) {
        $newUsers['admin'] = $currentUsers['admin'];
    }

    if ($newUsers) {
        $settings['users'] = $newUsers;
    }

    save_admin_settings($config, $settings);

    // También actualiza config/account.php para compatibilidad directa si algún proceso externo lo lee.
    $accountExport = "<?php\n\nreturn " . var_export($accounts, true) . ";\n";
    @file_put_contents(dirname(__DIR__) . '/config/account.php', $accountExport, LOCK_EX);

    flash('Admin configuration saved successfully.');
    redirect('?route=admin');
}

// Redirecciona dentro de la aplicacion.
function redirect(string $path): void
{
    header('Location: ' . app_url($path), true, 302);
    exit;
}

// Normaliza el metodo HTTP actual.
function request_method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

// Lee valores POST como string, recortando longitud maxima.
function post_string(string $key, int $maxLength = 1000): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }

    $value = trim($value);
    if (strlen($value) > $maxLength) {
        $value = substr($value, 0, $maxLength);
    }

    return $value;
}

// Crea o devuelve el token CSRF de la sesion.
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Valida CSRF antes de aceptar acciones POST.
function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        if (function_exists('is_ajax_request') && is_ajax_request()) {
            http_response_code(419);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'ok' => false,
                'session_expired' => false,
                'message' => 'Token de seguridad (CSRF) invalido. Por favor, recarga la pagina.',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        $route = $_GET['route'] ?? '';
        if (in_array($route, ['login', 'telegram-login'], true)) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            flash('La cookie murio. Intenta iniciar sesion de nuevo.');
            redirect('?route=login');
        }

        http_response_code(419);
        echo 'Invalid CSRF token';
        exit;
    }
}

// Mensajes temporales entre redirects.
function flash(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'] = $message;
        return null;
    }

    $value = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_string($value) ? $value : null;
}
