<?php

declare(strict_types=1);

// Punto de entrada cuando el servidor web apunta directamente a public/.
$appRoot = dirname(__DIR__);
if (!is_file($appRoot . '/src/bootstrap.php') && is_file(__DIR__ . '/src/bootstrap.php')) {
    $appRoot = __DIR__;
}

require $appRoot . '/src/bootstrap.php';

// Normaliza la ruta solicitada; si no hay ruta, carga el dashboard.
$route = $_GET['route'] ?? 'dashboard';
if (!is_string($route)) {
    $route = 'dashboard';
}

// Cierra la sesion actual y vuelve al login.
if ($route === 'logout') {
    logout();
    redirect('?route=login');
}

// Login clasico con usuario/password y proteccion CSRF.
if ($route === 'login') {
    if (is_authenticated()) {
        redirect('/');
    }

    if (request_method() === 'POST') {
        verify_csrf();
        $username = post_string('username', 80);
        $password = post_string('password', 200);

        if (attempt_login($config, $username, $password)) {
            redirect('/');
        }

        flash('Invalid credentials.');
        redirect('?route=login');
    }

    require $appRoot . '/src/views/login.php';
    exit;
}

// Login alternativo via Telegram autorizado por el servicio configurado.
if ($route === 'telegram-login' && request_method() === 'POST') {
    verify_csrf();
    $telegramId = post_string('tg_id', 80);
    $telegramName = post_string('tg_name', 120);

    if (attempt_telegram_login($config, $telegramId, $telegramName)) {
        echo 'AUTORIZADO';
    } else {
        http_response_code(403);
        echo 'NO_AUTORIZADO';
    }
    exit;
}

// Descarga publica de archivos guardados por plugins o enlaces directos.
// Debe funcionar sin login para que visitantes puedan abrir enlaces compartidos.
if (isset($_GET['file']) && is_string($_GET['file'])) {
    render_legacy_file($config, $_GET['file']);
    exit;
}

// Vista publica para jobs legacy de factura que exponen PDF/XML.
// Debe funcionar sin login para compatibilidad con enlaces compartidos.
if (isset($_GET['zip']) && is_string($_GET['zip'])) {
    render_legacy_zip($config, $_GET['zip']);
    exit;
}

require_auth();

// API usada por el frontend para checks AJAX, jobs y Telegram.
if ($route === 'api') {
    handle_api_request($config);
}

// Crea un job individual desde el formulario tradicional.
if ($route === 'create-job' && request_method() === 'POST') {
    verify_csrf();
    $label = post_string('label', 120);
    $target = post_string('target', 2048);
    $pluginId = post_string('plugin_id', 120);
    $registry = PluginRegistry::fromConfig($config);
    $debridPlugin = trim((string) ($config['debrid_plugin'] ?? ''));
    if (!empty($config['debrid']) && $debridPlugin !== '' && $registry->has($debridPlugin)) {
        $pluginId = $debridPlugin;
    }

    if ($label === '' || $target === '') {
        flash('Label and target are required.');
    } elseif (!$registry->has($pluginId)) {
        flash('Invalid plugin.');
    } else {
        create_job($config, $label, $target, $pluginId);
        flash('Job created.');
    }

    redirect('/');
}

// Crea jobs en bloque detectando plugin por prefijo, dominio o fallback.
if ($route === 'create-jobs-bulk' && request_method() === 'POST') {
    verify_csrf();
    $label = post_string('label', 120);
    $targetsText = post_string('targets', 50000);
    $pluginId = post_string('plugin_id', 120);
    $proxiesText = post_string('proxies', 50000);
    $meta = [
        'proxies' => preg_split('/\r\n|\r|\n/', $proxiesText) ?: [],
        'telegram_auto_message' => isset($_POST['telegram_auto_message']),
        'telegram_auto_file' => isset($_POST['telegram_auto_file']),
        'telegram_chat_id' => post_string('telegram_chat_id', 80),
        'telegram_message' => post_string('telegram_message', 240),
    ];
    $registry = PluginRegistry::fromConfig($config);
    $targets = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $targetsText) ?: []), static fn (string $line): bool => $line !== ''));

    if (!$targets) {
        flash('The list is empty.');
    } elseif ($pluginId !== '' && !$registry->has($pluginId)) {
        flash('Invalid fallback plugin.');
    } else {
        $result = create_jobs_bulk_detected($config, $label, $targets, $registry, $pluginId, $meta);
        $message = count($result['created']) . ' trabajos cargados.';
        if ($result['errors']) {
            $message .= ' ' . count($result['errors']) . ' lines skipped.';
        }
        flash($message);
    }

    redirect('/');
}

// Elimina un job normal de la cola.
if ($route === 'delete-job' && request_method() === 'POST') {
    verify_csrf();
    $id = post_string('id', 32);
    if ($id !== '') {
        delete_job($config, $id);
        flash('Job deleted.');
    }

    redirect('/');
}

// Elimina entradas seleccionadas desde la pagina "List file".
if ($route === 'delete-filelist' && request_method() === 'POST') {
    verify_csrf();
    $selected = $_POST['entries'] ?? [];
    $deleted = is_array($selected) ? delete_stored_job_entries($config, $selected) : 0;
    flash($deleted . ' item(s) deleted.');
    redirect('?route=listfile');
}

// Guarda cambios del panel de administracion (exclusivo bywarrior).
if ($route === 'save-admin' && request_method() === 'POST') {
    handle_admin_post($config);
}

// Protege acceso a la vista ?route=admin si no es super admin.
if ($route === 'admin' && !is_super_admin($config)) {
    flash('Access restricted to Administrator (bywarrior).');
    redirect('/');
}

// Ejecuta manualmente un job ya guardado.
if ($route === 'run-job' && request_method() === 'POST') {
    verify_csrf();
    $id = post_string('id', 32);
    $registry = PluginRegistry::fromConfig($config);

    if ($id === '') {
        flash('Invalid job.');
    } else {
        $result = run_job($config, $id, $registry);
        flash($result ? $result->message : 'Job not found.');
    }

    redirect('/');
}

// Datos necesarios para renderizar dashboard, plugins y listado de archivos.
$jobs = load_jobs($config);
$fileListEntries = $route === 'listfile' ? stored_job_entries($config) : [];
$pluginRegistry = PluginRegistry::fromConfig($config);
$plugins = $pluginRegistry->all();
require $appRoot . '/src/views/dashboard.php';
