<?php

declare(strict_types=1);

// Devuelve el usuario autenticado que esta guardado en la sesion.
function current_user(): ?string
{
    return isset($_SESSION['user']) && is_string($_SESSION['user']) ? $_SESSION['user'] : null;
}

// Atajo para saber si existe una sesion valida.
function is_authenticated(): bool
{
    return current_user() !== null;
}

// Determina si la sesion actual pertenece a Bywarrior (Telegram ID 394034313) o admin local.
function is_super_admin(array $config = []): bool
{
    if (!is_authenticated()) {
        return false;
    }

    $tgId = trim((string) ($_SESSION['telegram_id'] ?? ''));
    $adminTgIds = $config['admin_telegram_ids'] ?? ['394034313'];
    if (!is_array($adminTgIds)) {
        $adminTgIds = ['394034313'];
    }
    if ($tgId !== '' && in_array($tgId, array_map('strval', $adminTgIds), true)) {
        return true;
    }

    $user = strtolower(trim((string) current_user()));
    if ($user === 'admin') {
        return true;
    }

    return false;
}

// Detecta peticiones hechas desde fetch/XMLHttpRequest.
function is_ajax_request(): bool
{
    return strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

// Respuesta uniforme cuando la sesion ya no existe durante una llamada AJAX.
function ajax_session_expired_response(int $status = 401): void
{
    logout();
    http_response_code($status);
    header('X-Session-Expired: 1');

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (strpos($accept, 'application/json') !== false) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => false,
            'session_expired' => true,
            'message' => 'La cookie murio. Se recargara el sitio.',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'SESSION_EXPIRED';
    }

    exit;
}

// Protege rutas privadas redirigiendo al login si no hay sesion.
function require_auth(): void
{
    if (!is_authenticated()) {
        if (is_ajax_request()) {
            ajax_session_expired_response(401);
        }

        redirect('?route=login');
    }
}

// Valida usuario/password usando hashes seguros de password_hash().
function attempt_login(array $config, string $username, string $password): bool
{
    $hash = $config['users'][$username] ?? null;
    if (!is_string($hash) || !password_verify($password, $hash)) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['user'] = $username;
    csrf_token();
    return true;
}

// Autentica con Telegram validando primero el ID contra el endpoint configurado.
function attempt_telegram_login(array $config, string $telegramId, string $telegramName = ''): bool
{
    if ($telegramId === '' || !preg_match('/^\d{4,32}$/', $telegramId)) {
        return false;
    }

    if (!telegram_user_is_authorized($config, $telegramId)) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['user'] = telegram_display_name($telegramName, $telegramId);
    $_SESSION['telegram_id'] = $telegramId;
    csrf_token();
    log_telegram_login($config, $telegramId);
    return true;
}

// Limpia el nombre recibido desde Telegram antes de mostrarlo en el panel.
function telegram_display_name(string $telegramName, string $telegramId): string
{
    $telegramName = trim(strip_tags($telegramName));
    $telegramName = preg_replace('/\s+/', ' ', $telegramName) ?? '';
    if ($telegramName !== '') {
        return function_exists('mb_substr') ? mb_substr($telegramName, 0, 80) : substr($telegramName, 0, 80);
    }

    return 'Telegram ' . $telegramId;
}

// Pregunta al servicio externo si el Telegram ID esta autorizado.
function telegram_user_is_authorized(array $config, string $telegramId): bool
{
    $baseUrl = trim((string) ($config['telegram_check_url'] ?? ''));
    if ($baseUrl === '') {
        return false;
    }

    $url = $baseUrl . (strpos($baseUrl, '?') !== false ? '&' : '?') . 'id=' . rawurlencode($telegramId);
    $response = telegram_auth_http_get($url);
    if ($response === '') {
        return false;
    }

    $data = json_decode($response, true);
    return is_array($data) && ($data['autorizado'] ?? false) === true;
}

// Cliente HTTP minimo para consultar el servicio de autorizacion Telegram.
function telegram_auth_http_get(string $url): string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if (!$ch) {
            return '';
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $body = curl_exec($ch);
        curl_close($ch);
        return is_string($body) ? $body : '';
    }

    $body = @file_get_contents($url);
    return is_string($body) ? $body : '';
}

// Registra accesos por Telegram para auditoria local.
function log_telegram_login(array $config, string $telegramId): void
{
    $storagePath = (string) ($config['storage_path'] ?? dirname(__DIR__) . '/storage');
    if (!is_dir($storagePath)) {
        mkdir($storagePath, 0750, true);
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $date = date('H:i:s Y-m-d');
    $entry = "TG ID: {$telegramId}\n";
    $entry .= "IP: {$ip} | Date: {$date}\n";
    $entry .= "------------------------------------------------------------------------\n";
    @file_put_contents($storagePath . '/tg_log.txt', $entry, FILE_APPEND | LOCK_EX);
}

// Destruye sesion y cookie del navegador.
function logout(): void
{
    $sessionFile = '';
    $sessionId = session_id();
    if ($sessionId !== '' && preg_match('/^[A-Za-z0-9,-]+$/', $sessionId)) {
        $sessionFile = rtrim(session_save_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }

    session_destroy();

    if ($sessionFile !== '' && is_file($sessionFile)) {
        @unlink($sessionFile);
    }
}
