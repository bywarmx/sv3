<?php $message = flash(); ?>
<?php
// Datos calculados en una sola pasada (sin lecturas redundantes de JSON).
$telegramChats = is_array($config['telegram_chats'] ?? null) ? $config['telegram_chats'] : [];
$defaultTelegramChat = (string) array_key_first($telegramChats);
$clientIp = client_ip();
$serverLoadValues = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
$serverLoad = is_array($serverLoadValues) ? number_format((float) $serverLoadValues[0], 2) : '0.00';
$savedJobs = isset($jobs) && is_array($jobs) ? $jobs : load_jobs($config);
$savedLegacyJobs = load_legacy_jobs($config);
$totalJobs = count($savedJobs) + count($savedLegacyJobs);

$totalBytesUsed = 0;
foreach ($savedJobs as $j) {
    $sz = $j['size'] ?? $j['filesize'] ?? 0;
    if (is_numeric($sz) && (int) $sz > 0) {
        $totalBytesUsed += (int) $sz;
    }
}
foreach ($savedLegacyJobs as $lj) {
    $sz = $lj['size'] ?? 0;
    if (is_numeric($sz) && (int) $sz > 0) {
        $totalBytesUsed += (int) $sz;
    }
}
$usedStorage = BywFormat::bytes($totalBytesUsed);
$legacyJobTtl = legacy_job_ttl_label($config);
$proxyFileSizeLimit = BywFormat::bytes((float) ($config['proxy_file_size_limit'] ?? (1024 * 1024 * 1024 * 1024)));
$usersOnline = active_sessions_count($config);
$phpMemUsage = BywFormat::bytes(memory_get_usage(true));
$currentYear = date('Y');
$accounts = is_array($config['accounts'] ?? null) ? $config['accounts'] : [];
$debridHost = str_replace('_', '.', preg_replace('/\.php$/', '', (string) ($config['debrid_plugin'] ?? '')) ?? '');
$premiumAccounts = [];
foreach ($accounts as $host => $account) {
    $items = $account;
    if (is_array($items) && isset($items['accounts']) && is_array($items['accounts'])) {
        $items = $items['accounts'];
    }
    if (!is_array($items)) {
        $items = [(string) $items];
    }
    $count = count(array_filter(array_map('strval', $items), static fn (string $value): bool => trim($value) !== ''));
    if ($count > 0) {
        $premiumAccounts[(string) $host] = $count;
    }
}
ksort($premiumAccounts);
$premiumVisible = array_slice($premiumAccounts, 0, 5, true);
$premiumHidden = array_slice($premiumAccounts, 5, null, true);
$isSuperAdmin = is_super_admin($config);

// Prepara textos para el panel de administracion cuando $route === 'admin'.
$adminChatsText = '';
foreach ($telegramChats as $cid => $cname) {
    $adminChatsText .= $cid . '|' . $cname . "\n";
}
$adminChatsText = rtrim($adminChatsText);

$adminAccountsText = '';
foreach ($accounts as $host => $cred) {
    if (is_array($cred)) {
        if (isset($cred['accounts']) && is_array($cred['accounts'])) {
            $cred = $cred['accounts'];
        }
        foreach ($cred as $cItem) {
            $adminAccountsText .= $host . '|' . trim((string) $cItem) . "\n";
        }
    } else {
        $adminAccountsText .= $host . '|' . trim((string) $cred) . "\n";
    }
}
$adminAccountsText = rtrim($adminAccountsText);
$adminTgIdsList = implode(', ', (array) ($config['admin_telegram_ids'] ?? ['394034313']));
$ttlHoursVal = round(legacy_job_ttl_seconds($config) / 3600, 2);
$sessionDaysVal = round(((int) ($config['session_lifetime'] ?? 691200)) / 86400, 2);
$proxyLimitGbVal = round(((float) ($config['proxy_file_size_limit'] ?? (1024 * 1024 * 1024 * 1024))) / (1024 * 1024 * 1024), 2);
$rawBasePath = $config['app_base_path'] ?? null;
$appBaseMode = $rawBasePath === null ? 'auto' : ($rawBasePath === '' ? 'root' : 'custom');
$appBaseCustom = is_string($rawBasePath) ? $rawBasePath : '';
$sessionCookieName = (string) ($config['session_name'] ?? 'byw_secure_sv4_session');

$localUsersText = '';
foreach (($config['users'] ?? []) as $uName => $uHash) {
    $localUsersText .= $uName . "|KEEP\n";
}
$localUsersText = rtrim($localUsersText);

$securityHeadersText = '';
foreach (($config['security_headers'] ?? []) as $hKey => $hVal) {
    $securityHeadersText .= $hKey . ': ' . $hVal . "\n";
}
$securityHeadersText = rtrim($securityHeadersText);

$httpAllowProxy = !empty($config['http']['allow_proxy']);
$httpConnectTimeout = (int) ($config['http']['connect_timeout'] ?? 8);
$httpTimeout = (int) ($config['http']['timeout'] ?? 20);
$urlShortenerEnabled = !empty($config['url_shortener_enabled']);
$urlShortenerProvider = strtolower((string) ($config['url_shortener_provider'] ?? 'tinyurl'));
$urlShortenerApiUrl = (string) ($config['url_shortener_api_url'] ?? '');
$urlShortenerApiToken = (string) ($config['url_shortener_api_token'] ?? '');

$tgLogPath = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/') . '/tg_log.txt';
$tgLogPreview = is_file($tgLogPath) ? trim((string) @file_get_contents($tgLogPath)) : '';
if (strlen($tgLogPreview) > 4000) {
    $tgLogPreview = "...\n" . substr($tgLogPreview, -4000);
}
?>
<!doctype html>
<html lang="es" data-theme="legacy">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($config['app_name']) ?></title>
    <link rel="icon" href="<?= e(app_url('icon.svg?v=4')) ?>" type="image/svg+xml">
    <link rel="shortcut icon" href="<?= e(app_url('icon.svg?v=4')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(app_url('styles.css?v=sv4_12')) ?>">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
</head>
<body data-app-base="<?= e(app_base_path()) ?>">
    <!-- Barra superior oculta en el tema clasico legacy. -->
    <header class="topbar">
        <div>
            <strong><?= e($config['app_name']) ?></strong>
        </div>
        <nav class="topbar-nav">
            <span><?= e(current_user() ?? 'admin') ?></span>
            <?php if ($isSuperAdmin): ?>
                <a href="<?= e(app_url('?route=admin')) ?>" class="topbar-admin-btn">⚙️ Admin</a>
            <?php endif; ?>
            <a href="<?= e(app_url('?route=logout')) ?>">Logout</a>
        </nav>
    </header>

    <main class="layout">
        <div class="dashboard-grid">
            <!-- Lista lateral de plugins registrados con buscador rapido. -->
            <aside class="panel plugin-sidebar">
                <h2>
                    <span class="plugin-title cell-plugin">Plugins</span>
                    <span class="plugin-count plugincolhd"><strong id="plugin-visible-count"><?= count($plugins) ?></strong><span class="plugin-count-label"> Plugins</span></span>
                </h2>
                <div class="plugin-search-wrap">
                    <input type="search" id="plugin-search" class="plugin-search-input" placeholder="Search plugin..." autocomplete="off">
                </div>
                <ul class="plugin-list" id="sidebar-plugin-list">
                    <?php foreach ($plugins as $plugin): ?>
                        <li data-plugin-name="<?= e(strtolower($plugin->name)) ?>" data-plugin-example="<?= e($plugin->inputExample) ?>" title="Click to insert format: <?= e($plugin->inputExample) ?>">
                            <strong class="plugincollst"><?= e($plugin->name) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($premiumAccounts): ?>
                    <div class="premium-heading cell-plugin">Premium</div>
                    <ul class="premium-list">
                        <?php foreach ($premiumVisible as $host => $count): ?>
                            <li class="<?= !empty($config['debrid']) && $host === $debridHost ? 'is-debrid' : '' ?>">
                                <strong class="plugincollst"><?= e($host) ?></strong> <span><?= e((string) $count) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($premiumHidden): ?>
                        <details class="premium-more">
                            <summary>More accounts &gt;&gt;&gt;</summary>
                            <ul class="premium-list">
                                <?php foreach ($premiumHidden as $host => $count): ?>
                                    <li class="<?= !empty($config['debrid']) && $host === $debridHost ? 'is-debrid' : '' ?>">
                                        <strong class="plugincollst"><?= e($host) ?></strong> <span><?= e((string) $count) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
            </aside>

            <div class="dashboard-main">
                <!-- Navegacion principal clasica. -->
                <nav class="legacy-main-nav" aria-label="Menu principal">
                    <a href="<?= e(app_url('/')) ?>">Main</a>
                    <a href="<?= e(app_url('?route=listfile')) ?>">List file</a>
                    <?php if ($isSuperAdmin): ?>
                        <a href="<?= e(app_url('?route=admin')) ?>" class="nav-admin-link">⚙️ Admin</a>
                    <?php endif; ?>
                    <a href="<?= e(app_url('?route=logout')) ?>">Logout</a>
                </nav>
                <section class="panel workbench">
                    <div id="ajax-message" class="notice" hidden></div>
                    <?php if (($route ?? '') === 'admin' && $isSuperAdmin): ?>
                    <!-- Area exclusiva de administracion para bywarrior. -->
                    <div class="admin-panel-page">
                        <div class="admin-header">
                            <h2>⚙️ System Administration</h2>
                            <p class="muted">Authorized Super Admin: <span>Bywarrior (ID: 394034313)</span></p>
                        </div>

                        <?php if ($message): ?>
                            <p class="notice admin-notice"><?= e($message) ?></p>
                        <?php endif; ?>

                        <form method="post" action="<?= e(app_url('?route=save-admin')) ?>" class="admin-form">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                            <div class="admin-grid">
                                <!-- Seccion 1: Bot de Telegram y Destinos de Lives -->
                                <section class="admin-section">
                                    <div class="admin-section-title">🤖 Telegram Bot &amp; Destinos de Lives</div>
                                    <div class="admin-section-body">
                                        <div class="admin-row-2">
                                            <label class="admin-field">
                                                <span class="field-label">Bot Token (API HTTP de @BotFather)</span>
                                                <input type="text" name="telegram_bot" value="<?= e((string) ($config['telegram_bot'] ?? '')) ?>" placeholder="123456789:AAH...">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Telegram IDs con acceso Admin</span>
                                                <input type="text" name="admin_telegram_ids" value="<?= e($adminTgIdsList) ?>" placeholder="394034313">
                                            </label>
                                        </div>
                                        <label class="admin-field">
                                            <span class="field-label">Usuarios / Chats para envío de Lives <small>(1 por línea: <code>chat_id|Nombre</code>)</small></span>
                                            <textarea name="telegram_chats_text" rows="4" placeholder="394034313|Bywarrior&#10;1416120977|Geramel"><?= e($adminChatsText) ?></textarea>
                                        </label>
                                    </div>
                                </section>

                                <!-- Seccion 2: Endpoints de Login con Telegram -->
                                <section class="admin-section">
                                    <div class="admin-section-title">🔐 Endpoints de Autenticación Telegram</div>
                                    <div class="admin-section-body">
                                        <div class="admin-row-3">
                                            <label class="admin-field">
                                                <span class="field-label">Telegram Login URL (Popup)</span>
                                                <input type="url" name="telegram_login_url" value="<?= e((string) ($config['telegram_login_url'] ?? '')) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Telegram Check Auth URL</span>
                                                <input type="url" name="telegram_check_url" value="<?= e((string) ($config['telegram_check_url'] ?? '')) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Telegram Login Origin</span>
                                                <input type="url" name="telegram_login_origin" value="<?= e((string) ($config['telegram_login_origin'] ?? '')) ?>">
                                            </label>
                                        </div>
                                    </div>
                                </section>

                                <!-- Seccion 3: Parametros del Sistema, Debrid y Proxy -->
                                <section class="admin-section">
                                    <div class="admin-section-title">⚡ Motor del Sistema, Debrid &amp; Descargas Proxy</div>
                                    <div class="admin-section-body">
                                        <div class="admin-row-3">
                                            <label class="admin-field">
                                                <span class="field-label">Nombre del Panel</span>
                                                <input type="text" name="app_name" value="<?= e((string) ($config['app_name'] ?? 'BYW Secure v4')) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Zona Horaria</span>
                                                <input type="text" name="timezone" value="<?= e((string) ($config['timezone'] ?? 'America/Mexico_City')) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Nombre Cookie Sesión PHP</span>
                                                <input type="text" name="session_name" value="<?= e($sessionCookieName) ?>">
                                            </label>
                                        </div>
                                        <div class="admin-row-3">
                                            <label class="admin-field">
                                                <span class="field-label">Auto-cleanup TTL (Horas)</span>
                                                <input type="number" step="0.5" min="0.5" name="legacy_job_ttl_hours" value="<?= e((string) $ttlHoursVal) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Duración de Sesión (Días)</span>
                                                <input type="number" step="0.5" min="0.5" name="session_lifetime_days" value="<?= e((string) $sessionDaysVal) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Límite Tamaño Proxy (GB)</span>
                                                <input type="number" step="1" min="1" name="proxy_file_size_limit_gb" value="<?= e((string) $proxyLimitGbVal) ?>">
                                            </label>
                                        </div>
                                        <div class="admin-row-2">
                                            <label class="admin-field">
                                                <span class="field-label">Prefijo Descargas Proxy (<code>/dl/hash/Prefijo_Archivo.ext</code>)</span>
                                                <input type="text" name="proxy_download_prefix" value="<?= e((string) ($config['proxy_download_prefix'] ?? 'Bywarrior_')) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Plugin Debrid por Defecto</span>
                                                <input type="text" name="debrid_plugin" value="<?= e((string) ($config['debrid_plugin'] ?? 'real-debrid_com')) ?>">
                                            </label>
                                        </div>
                                        <div class="admin-row-3">
                                            <label class="admin-field">
                                                <span class="field-label">Proveedor Acortador URL (Opcional)</span>
                                                <select name="url_shortener_provider">
                                                    <option value="tinyurl" <?= $urlShortenerProvider === 'tinyurl' ? 'selected' : '' ?>>TinyURL (tinyurl.com)</option>
                                                    <option value="isgd" <?= $urlShortenerProvider === 'isgd' ? 'selected' : '' ?>>is.gd</option>
                                                    <option value="vgd" <?= $urlShortenerProvider === 'vgd' ? 'selected' : '' ?>>v.gd</option>
                                                    <option value="cleanuri" <?= $urlShortenerProvider === 'cleanuri' ? 'selected' : '' ?>>CleanURI</option>
                                                    <option value="custom" <?= $urlShortenerProvider === 'custom' ? 'selected' : '' ?>>API Personalizada</option>
                                                </select>
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">API URL Personalizada <small>(usa <code>{url}</code>)</small></span>
                                                <input type="text" name="url_shortener_api_url" value="<?= e($urlShortenerApiUrl) ?>" placeholder="https://tudominio.com/api?key={token}&url={url}">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Token API Acortador (opcional)</span>
                                                <input type="text" name="url_shortener_api_token" value="<?= e($urlShortenerApiToken) ?>" placeholder="Bearer / API Key">
                                            </label>
                                        </div>
                                        <div class="admin-row-2">
                                            <label class="admin-field">
                                                <span class="field-label">Modo URL Base (Cloudflare / Subcarpeta)</span>
                                                <select name="app_base_mode">
                                                    <option value="auto" <?= $appBaseMode === 'auto' ? 'selected' : '' ?>>Autodetectar (null)</option>
                                                    <option value="root" <?= $appBaseMode === 'root' ? 'selected' : '' ?>>Forzar Raíz "/" (Subdominio/Tunnel)</option>
                                                    <option value="custom" <?= $appBaseMode === 'custom' ? 'selected' : '' ?>>Subcarpeta personalizada</option>
                                                </select>
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Subcarpeta personalizada (opcional)</span>
                                                <input type="text" name="app_base_custom" value="<?= e($appBaseCustom) ?>" placeholder="sv4">
                                            </label>
                                        </div>
                                        <div class="admin-toggle-row">
                                            <label class="admin-switch">
                                                <input type="checkbox" name="debrid" value="1" <?= !empty($config['debrid']) ? 'checked' : '' ?>>
                                                <span>Forzar modo Debrid global en todos los trabajos</span>
                                            </label>
                                            <label class="admin-switch">
                                                <input type="checkbox" name="http_allow_proxy" value="1" <?= $httpAllowProxy ? 'checked' : '' ?>>
                                                <span>Permitir uso de Proxy en <code>BywHttpClient</code> moderno</span>
                                            </label>
                                            <label class="admin-switch">
                                                <input type="checkbox" name="url_shortener_enabled" value="1" <?= $urlShortenerEnabled ? 'checked' : '' ?>>
                                                <span>Activar Acortador de URL (desactívalo para enlaces directos <code>/dl/.../archivo.mp4</code> en XDM/IDM)</span>
                                            </label>
                                        </div>
                                    </div>
                                </section>

                                <!-- Seccion 4: Cuentas Premium y Tokens -->
                                <section class="admin-section">
                                    <div class="admin-section-title">💎 Cuentas Premium &amp; Tokens de Plugins (<code>config/account.php</code>)</div>
                                    <div class="admin-section-body">
                                        <label class="admin-field">
                                            <span class="field-label">1 credencial por línea: <code>dominio.com|user:pass</code> o <code>dominio.com|bearer:TOKEN</code></span>
                                            <textarea name="accounts_text" rows="5" placeholder="real-debrid.com|bearer:TOKEN&#10;sammobile.com|user:123"><?= e($adminAccountsText) ?></textarea>
                                        </label>
                                    </div>
                                </section>

                                <!-- Seccion 5: Usuarios Locales, Timeouts HTTP y Cabeceras -->
                                <section class="admin-section">
                                    <div class="admin-section-title">🛡️ Usuarios Locales, Timeouts HTTP &amp; Cabeceras</div>
                                    <div class="admin-section-body">
                                        <div class="admin-row-3">
                                            <label class="admin-field">
                                                <span class="field-label">Nuevo Password <code>admin</code></span>
                                                <input type="password" name="new_admin_password" autocomplete="new-password" placeholder="Vacío = sin cambio">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">HTTP Connect Timeout (s)</span>
                                                <input type="number" min="2" max="60" name="http_connect_timeout" value="<?= e((string) $httpConnectTimeout) ?>">
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">HTTP Max Timeout (s)</span>
                                                <input type="number" min="5" max="180" name="http_timeout" value="<?= e((string) $httpTimeout) ?>">
                                            </label>
                                        </div>
                                        <div class="admin-row-2">
                                            <label class="admin-field">
                                                <span class="field-label">Usuarios Manuales <small>(<code>user|pass</code> o <code>user|KEEP</code>)</small></span>
                                                <textarea name="local_users_text" rows="3" placeholder="admin|KEEP&#10;operador|123456"><?= e($localUsersText) ?></textarea>
                                            </label>
                                            <label class="admin-field">
                                                <span class="field-label">Security Headers <small>(<code>Header: valor</code>)</small></span>
                                                <textarea name="security_headers_text" rows="3"><?= e($securityHeadersText) ?></textarea>
                                            </label>
                                        </div>
                                    </div>
                                </section>
                            </div>

                            <div class="admin-actions-bar">
                                <button type="submit" class="admin-save-btn">💾 Save All Configuration</button>
                                <a href="<?= e(app_url('/')) ?>" class="admin-back-btn">↩ Back to Checker</a>
                            </div>
                        </form>

                        <!-- Herramientas rapidas de mantenimiento -->
                        <section class="admin-section admin-maintenance-section">
                            <div class="admin-section-title">🛠️ Maintenance &amp; Quick Diagnostics</div>
                            <div class="admin-section-body">
                                <div class="admin-maint-grid">
                                    <form method="post" action="<?= e(app_url('?route=save-admin')) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="admin_action" value="test_telegram">
                                        <button type="submit" class="admin-action-btn">📨 Test Bot (394034313)</button>
                                    </form>
                                    <form method="post" action="<?= e(app_url('?route=save-admin')) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="admin_action" value="clear_cache">
                                        <button type="submit" class="admin-action-btn">🔄 Rebuild Plugin Cache</button>
                                    </form>
                                    <form method="post" action="<?= e(app_url('?route=save-admin')) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="admin_action" value="clear_cookies">
                                        <button type="submit" class="admin-action-btn">🍪 Clear Plugin Cookies</button>
                                    </form>
                                    <form method="post" action="<?= e(app_url('?route=save-admin')) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="admin_action" value="clear_tg_log">
                                        <button type="submit" class="admin-action-btn">🧹 Clear Telegram Log</button>
                                    </form>
                                    <form method="post" action="<?= e(app_url('?route=save-admin')) ?>" onsubmit="return confirm('Delete all saved jobs and legacy links?');" class="span-full-mobile">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="admin_action" value="clear_jobs">
                                        <button type="submit" class="admin-action-btn is-danger">🗑️ Purge All Jobs</button>
                                    </form>
                                </div>

                                <?php if ($tgLogPreview !== ''): ?>
                                    <details class="admin-log-details">
                                        <summary>📜 View Telegram Access Log (<code>storage/tg_log.txt</code>)</summary>
                                        <pre class="admin-log-pre"><?= e($tgLogPreview) ?></pre>
                                    </details>
                                <?php endif; ?>
                            </div>
                        </section>
                    </div>
                    <?php elseif (($route ?? '') === 'listfile'): ?>
                    <!-- Vista List file armonizada con el estilo del area Admin. -->
                    <div class="admin-panel-page filelist-page">
                        <div class="admin-header">
                            <h2>📁 Saved Files &amp; Jobs</h2>
                            <p class="muted">Total stored items: <span><?= count($fileListEntries) ?></span> &bull; Auto-cleanup TTL: <span><?= e($legacyJobTtl) ?></span></p>
                        </div>

                        <?php if ($message): ?>
                            <p class="notice admin-notice"><?= e($message) ?></p>
                        <?php endif; ?>

                        <?php if (empty($fileListEntries)): ?>
                            <section class="admin-section">
                                <div class="admin-section-title">📂 Storage Queue</div>
                                <div class="admin-section-body" style="text-align: center; padding: 28px 14px;">
                                    <p class="muted" style="margin: 0 0 12px; font-size: 12px;">No saved files or jobs in queue.</p>
                                    <div>
                                        <a href="<?= e(app_url('/')) ?>" class="admin-back-btn">↩ Back to Checker</a>
                                    </div>
                                </div>
                            </section>
                        <?php else: ?>
                            <form method="post" action="<?= e(app_url('?route=delete-filelist')) ?>" name="flist">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                                <section class="admin-section">
                                    <div class="admin-section-title filelist-bar-title">
                                        <span>📂 Stored Entries (<?= count($fileListEntries) ?>)</span>
                                        <div class="filelist-actions">
                                            <button type="button" class="filelist-chip" data-filelist-select="all">☑ Check All</button>
                                            <button type="button" class="filelist-chip" data-filelist-select="none">☐ Un-Check All</button>
                                            <button type="button" class="filelist-chip" data-filelist-select="invert">⇄ Invert</button>
                                        </div>
                                    </div>
                                    <div class="admin-section-body" style="padding: 0;">
                                        <div class="filelist-scroll">
                                            <table id="table_filelist" class="filelist">
                                                <thead>
                                                    <tr class="flisttblhdr">
                                                        <th style="width: 36px; text-align: center;">#</th>
                                                        <th>Name</th>
                                                        <th>Original Target</th>
                                                        <th style="width: 90px; text-align: right;">Size</th>
                                                        <th style="width: 125px; text-align: right;">Date</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($fileListEntries as $entry): ?>
                                                        <tr class="flistmouseoff">
                                                            <td style="text-align: center;">
                                                                <input name="entries[]" value="<?= e((string) $entry['token']) ?>" type="checkbox">
                                                            </td>
                                                            <td>
                                                                <?php if ((string) $entry['link'] !== ''): ?>
                                                                    <a class="filelist-name" href="<?= e((string) $entry['link']) ?>" target="_blank" rel="noopener"><?= e((string) $entry['name']) ?></a>
                                                                <?php else: ?>
                                                                    <span class="filelist-name"><?= e((string) $entry['name']) ?></span>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td><span class="filelist-source"><?= e((string) $entry['original']) ?></span></td>
                                                            <td style="text-align: right; white-space: nowrap;"><?= e((string) $entry['size']) ?></td>
                                                            <td style="text-align: right; white-space: nowrap;"><span class="filelist-date"><?= e(date('Y-m-d H:i', (int) $entry['date'])) ?></span></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                                <tfoot>
                                                    <tr class="flisttblftr">
                                                        <td>&nbsp;</td>
                                                        <td colspan="2">Total: <span><?= count($fileListEntries) ?> item(s)</span></td>
                                                        <td colspan="2" style="text-align: right;">Used: <span><?= e($usedStorage) ?></span></td>
                                                    </tr>
                                                </tfoot>
                                            </table>
                                        </div>
                                    </div>
                                </section>

                                <div class="admin-actions-bar">
                                    <button type="submit" id="delete-filelist" class="admin-save-btn">🗑️ Delete Selected</button>
                                    <a href="<?= e(app_url('/')) ?>" class="admin-back-btn">↩ Back to Checker</a>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <!-- Vista principal de checker masivo. -->
                    <h1>Cybersecurity Audit System v4</h1>
                    <div class="legacy-welcome">
                        <span>Cybersecurity Audit System v4</span><br>
                        <font face="Arial" size="1">High-Speed Multi-Batch Engine &bull; Drag &amp; Drop .txt supported</font>
                    </div>
                    <form class="bulk-form" method="post" action="<?= e(app_url('?route=create-jobs-bulk')) ?>" data-ajax-action="create-jobs-bulk">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <div class="quick-tools-bar">
                            <label class="mini-tool-btn" title="Import targets from .txt file">
                                📂 Load Targets
                                <input type="file" id="import-targets-file" accept=".txt,.csv,.log" hidden>
                            </label>
                            <label class="mini-tool-btn" title="Import proxies from .txt file">
                                🛡️ Load Proxies
                                <input type="file" id="import-proxies-file" accept=".txt,.csv,.log" hidden>
                            </label>
                            <button type="button" class="mini-tool-btn" id="dedupe-now-btn" title="Remove duplicate and empty lines">✨ Clean List</button>
                            <button type="button" class="mini-tool-btn" id="shuffle-targets-btn" title="Randomize target order">🔀 Shuffle</button>
                        </div>
                        <div class="input-columns">
                            <div class="target-column">
                                <textarea id="target-list" name="targets" rows="12" placeholder="PUT YOUR SHIT HERE!!! (Or drag & drop a .txt file)"></textarea>
                            </div>
                            <textarea id="proxy-list" name="proxies" rows="12" placeholder="xxx.xxx.xxx.xxx:port&#10;ip:port:user:pass&#10;socks5://ip:port"></textarea>
                        </div>
                        <div class="progress-wrap" id="progress-wrap" hidden>
                            <div class="progress-bar" id="progress-bar" style="width: 0%"></div>
                        </div>
                        <span id="status" class="checker-status status-waiting">Checker Waiting!</span>
                        <div class="bulk-status">
                            <span>Live: <strong id="live-count">0</strong></span>
                            <span>Dead: <strong id="dead-count">0</strong></span>
                            <span>Unknow: <strong id="unknown-count">0</strong></span>
                            <span>Checked: <strong id="checked-count">0</strong></span>
                            <span>All: <strong id="target-count">0</strong></span>
                            <span>Progress: <strong id="percent-count">0%</strong></span>
                            <span>Speed: <strong id="speed-count">0/m</strong></span>
                        </div>
                        <div class="workbench-options">
                            <div class="run-options">
                                <label class="check-option">
                                    <input type="checkbox" name="telegram_auto_message" id="autopost" value="1">
                                    Auto post
                                </label>
                                <label class="check-option">
                                    <input type="checkbox" name="telegram_auto_file" id="autofile" value="1">
                                    Auto file
                                </label>
                                <label class="check-option">
                                    <input type="checkbox" name="antiduplicate" id="antiduplicate" value="1" checked>
                                    Anti-duplicate
                                </label>
                                <label class="check-option">
                                    <input type="checkbox" name="control_batch" id="controlck" value="1">
                                    Control batch
                                </label>
                                <label class="check-option">
                                    <input type="checkbox" name="auto_reset" id="autoreset" value="1" checked>
                                    Auto reset
                                </label>
                            </div>
                            <div class="bulk-actions">
                                <button type="submit" id="download-button" value="Download">Download</button>
                                <button type="button" class="ghost" id="clear-targets">Reset</button>
                            </div>
                            <div class="telegram-options" id="telegram-box" hidden>
                                <label class="telegram-chat-field">
                                    Chat ID
                                    <select name="telegram_chat_id" id="idchat">
                                        <?php foreach ($telegramChats as $chatId => $chatName): ?>
                                            <option value="<?= e((string) $chatId) ?>"><?= e((string) $chatName) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <input type="hidden" id="bot" value="<?= e($defaultTelegramChat) ?>">
                                <label class="telegram-message-field">
                                    Message
                                    <input name="telegram_message" maxlength="240" placeholder="Live results">
                                </label>
                                <button type="button" class="telegram-close" id="telegram-close">Accept</button>
                            </div>
                        </div>
                    </form>
                    <?php endif; ?>
                </section>

            </div>
        </div>

        <div class="results-area">
            <!-- Contenedores donde ajax.js va agregando Live, Dead y Unknow. -->
            <div id="dlhere" class="result-tabs" hidden>
                <span>Results</span>
                <div class="result-filter-wrap">
                    <input type="search" id="result-filter-input" class="result-filter-input" placeholder="Filter results..." autocomplete="off">
                </div>
                <nav>
                    <a href="#" id="lab_liv" data-result-panel="liv">Live</a>
                    <a href="#" id="lab_die" data-result-panel="dea">Dead</a>
                    <a href="#" id="lab_unk" data-result-panel="unkk">Unknow</a>
                </nav>
            </div>

            <section class="results-grid">
                <div class="result-panel live-panel" id="liv" hidden>
                    <div class="result-header">
                        <strong>Live <span id="live-count-panel">0</span></strong>
                        <span>
                            <button type="button" class="mini-button" id="send-live">Send</button>
                            <button type="button" class="mini-button" data-copy-target="lives">Copy</button>
                            <button type="button" class="mini-button" id="download-live">Download</button>
                            <button type="button" class="mini-button" data-clear-target="lives">Clear</button>
                        </span>
                    </div>
                    <div id="lives" class="result-body"></div>
                </div>
                <div class="result-panel dead-panel" id="dea" hidden>
                    <div class="result-header">
                        <strong>Dead <span id="dead-count-panel">0</span></strong>
                        <span>
                            <button type="button" class="mini-button" data-copy-target="deads">Copy</button>
                            <button type="button" class="mini-button" data-download-target="deads" data-download-name="deads">Download</button>
                            <button type="button" class="mini-button" data-clear-target="deads">Clear</button>
                        </span>
                    </div>
                    <div id="deads" class="result-body"></div>
                </div>
                <div class="result-panel unknown-panel" id="unkk" hidden>
                    <div class="result-header">
                        <strong>Unknow <span id="unknown-count-panel">0</span></strong>
                        <span>
                            <button type="button" class="mini-button" data-copy-target="unknow">Copy</button>
                            <button type="button" class="mini-button" data-download-target="unknow" data-download-name="unknown">Download</button>
                            <button type="button" class="mini-button" data-clear-target="unknow">Clear</button>
                        </span>
                    </div>
                    <div id="unknow" class="result-body"></div>
                </div>
            </section>
        </div>
    </main>
    <br><br>
    <!-- Footer limpio sin tarjetas, con colores nativos y creditos. -->
    <footer class="legacy-footer sv4-footer">
        <hr>
        <div class="footer-line footer-limit">
            Auto cleanup after <span><?= e($legacyJobTtl) ?></span> &bull; Limit <span>800000</span> checks per <span>5.6 days</span> for 1 IP
        </div>
        <div class="footer-line">
            Your IP: <span><?= e($clientIp) ?></span> &bull; Your jobs: <span><?= e((string) $totalJobs) ?></span> &bull; Storage used: <span><?= e($usedStorage) ?></span> (limit: <span><?= e($proxyFileSizeLimit) ?></span>) &bull; Server load: <span><?= e($serverLoad) ?></span> (RAM: <span><?= e($phpMemUsage) ?></span>) &bull; Users online: <span><?= e((string) $usersOnline) ?></span>
        </div>
        <div class="powered">
            BYW Secure Private Audit Panel <span class="dot">&bull;</span> <span class="ver-badge">Current version: 4.0 Enhanced</span>
        </div>
        <div class="powered">
            Developed by <span class="dev-author">bywarrior</span>. Find me on <a target="_blank" rel="noopener" href="https://web.facebook.com/bywarriormx/">Facebook</a> <span class="dot">&bull;</span> Enhanced by <span class="ai-author">Antigravity AI (bywZero)</span>
        </div>
        <div class="copyright">
            Copyright &copy; <?= e($currentYear) ?> BYW Secure. All rights reserved.
        </div>
    </footer>
    <script src="<?= e(app_url('ajax.js?v=sv4_11')) ?>" defer></script>
</body>
</html>
