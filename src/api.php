<?php

declare(strict_types=1);

// Responde JSON y termina la ejecucion de la ruta API.
function api_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Payload resumido para refrescar jobs desde el frontend.
function api_jobs_payload(array $config): array
{
    return [
        'jobs' => load_jobs($config),
        'csrf_token' => csrf_token(),
    ];
}

function api_run_line_text(string $target, string $message, int $status = 200): void
{
    http_response_code($status);
    echo '<span class="list">' . e($target) . '</span><span class="report"> ==► ' . e($message) . '</span><br>';
    exit;
}

// Envia mensajes o archivos a Telegram usando la configuracion del bot.
function api_send_telegram(array $config): void
{
    $token = trim((string) ($config['telegram_bot'] ?? ''));
    $chatId = post_string('tgid', 80);

    if ($token === '') {
        api_json(['ok' => false, 'message' => 'Telegram is not configured.'], 503);
    }
    if ($chatId === '') {
        api_json(['ok' => false, 'message' => 'Chat ID is required.'], 422);
    }
    if (!function_exists('curl_init')) {
        api_json(['ok' => false, 'message' => 'cURL no esta disponible.'], 503);
    }

    if (isset($_POST['text'])) {
        $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
        $post = [
            'disable_web_page_preview' => 'false',
            'parse_mode' => 'HTML',
            'chat_id' => $chatId,
            'text' => post_string('text', 12000),
        ];
    } elseif (isset($_FILES['document']) && is_uploaded_file($_FILES['document']['tmp_name'] ?? '')) {
        $url = 'https://api.telegram.org/bot' . $token . '/sendDocument';
        $post = [
            'chat_id' => $chatId,
            'document' => new CURLFile(
                $_FILES['document']['tmp_name'],
                (string) ($_FILES['document']['type'] ?? 'text/plain'),
                (string) ($_FILES['document']['name'] ?? 'lives.txt')
            ),
        ];
    } else {
        api_json(['ok' => false, 'message' => 'Telegram payload is required.'], 422);
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $post,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);
    $result = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);

    if ($result === false || $error !== '') {
        api_json(['ok' => false, 'message' => 'Fallo el envio a Telegram.'], 502);
    }

    $data = json_decode((string) $result, true);
    if (!is_array($data) || empty($data['ok'])) {
        api_json(['ok' => false, 'message' => 'Telegram rejected the message.', 'telegram' => $data], 502);
    }

    api_json(['ok' => true, 'message' => 'Sent to Telegram.', 'telegram' => $data]);
}

// Router API usado por ajax.js para ejecutar lineas, jobs y Telegram.
function handle_api_request(array $config): void
{
    require_auth();

    $action = $_GET['action'] ?? '';
    if (!is_string($action)) {
        $action = '';
    }

    if (request_method() === 'GET' && $action === 'jobs') {
        api_json(['ok' => true] + api_jobs_payload($config));
    }

    if (request_method() !== 'POST') {
        api_json(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
    }

    verify_csrf();

    if ($action === 'run-line') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $target = post_string('urllist', 4096);
        if ($target === '') {
            $target = post_string('target', 4096);
        }
        $proxy = post_string('proxy', 512);
        header('Content-Type: text/html; charset=UTF-8');

        if ($target === '') {
            api_run_line_text('', 'Empty line.', 422);
        }

        $registry = PluginRegistry::fromConfig($config);
        $definition = $registry->detect($target);
        if ($definition === null) {
            $debridPlugin = trim((string) ($config['debrid_plugin'] ?? ''));
            if (!empty($config['debrid']) && $debridPlugin !== '' && $registry->has($debridPlugin)) {
                $definition = $registry->get($debridPlugin);
            }
            if ($definition === null) {
                api_run_line_text($target, 'Plugin not found');
            }
        }

        $plugin = $registry->make($definition->id);
        if ($plugin === null) {
            api_run_line_text($target, 'Plugin not found');
        }
        $requestConfig = $config;
        $requestConfig['proxy'] = $proxy;
        $result = $registry->executeWithDebridFallback($definition->id, new PluginRequest($target, $requestConfig));
        echo $result->message;
        exit;
    }

    $registry = PluginRegistry::fromConfig($config);

    if ($action === 'telegram-send') {
        api_send_telegram($config);
    }

    if ($action === 'create-job') {
        $label = post_string('label', 120);
        $target = post_string('target', 2048);
        $pluginId = post_string('plugin_id', 120);
        $debridPlugin = trim((string) ($config['debrid_plugin'] ?? ''));
        if (!empty($config['debrid']) && $debridPlugin !== '' && $registry->has($debridPlugin)) {
            $pluginId = $debridPlugin;
        }

        if ($label === '' || $target === '') {
            api_json(['ok' => false, 'message' => 'Label and target are required.'], 422);
        }
        if (!$registry->has($pluginId)) {
            api_json(['ok' => false, 'message' => 'Invalid plugin.'], 422);
        }

        create_job($config, $label, $target, $pluginId);
        api_json(['ok' => true, 'message' => 'Job created.'] + api_jobs_payload($config));
    }

    if ($action === 'create-jobs-bulk') {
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

        $targets = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $targetsText) ?: []), static fn (string $line): bool => $line !== ''));

        if (!$targets) {
            api_json(['ok' => false, 'message' => 'The list is empty.'], 422);
        } elseif ($pluginId !== '' && !$registry->has($pluginId)) {
            api_json(['ok' => false, 'message' => 'Invalid fallback plugin.'], 422);
        }

        $result = create_jobs_bulk_detected($config, $label, $targets, $registry, $pluginId, $meta);
        $created = $result['created'];
        $errors = $result['errors'];
        if (!$created) {
            api_json(['ok' => false, 'message' => 'No se cargo ningun trabajo. ' . implode(' ', array_slice($errors, 0, 3))] + api_jobs_payload($config), 422);
        }

        $message = count($created) . ' trabajos cargados.';
        if ($errors) {
            $message .= ' ' . count($errors) . ' lines skipped.';
        }
        api_json(['ok' => true, 'message' => $message] + api_jobs_payload($config));
    }

    if ($action === 'delete-job') {
        $id = post_string('id', 32);
        if ($id === '') {
            api_json(['ok' => false, 'message' => 'Invalid job.'], 422);
        }

        delete_job($config, $id);
        api_json(['ok' => true, 'message' => 'Job deleted.'] + api_jobs_payload($config));
    }

    if ($action === 'run-job') {
        $id = post_string('id', 32);
        if ($id === '') {
            api_json(['ok' => false, 'message' => 'Invalid job.'], 422);
        }

        $result = run_job($config, $id, $registry);
        api_json([
            'ok' => $result !== null,
            'message' => $result ? $result->message : 'Job not found.',
        ] + api_jobs_payload($config), $result ? 200 : 404);
    }

    api_json(['ok' => false, 'message' => 'Accion no encontrada.'], 404);
}
