<?php

declare(strict_types=1);

// Ruta del JSON donde se guardan los jobs normales del panel.
function jobs_file(array $config): string
{
    return rtrim($config['storage_path'], '/') . '/jobs/jobs.json';
}

// Carga jobs normales; si el archivo no existe devuelve lista vacia.
function load_jobs(array $config): array
{
    $file = jobs_file($config);
    if (!is_file($file)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

// Guarda jobs normales usando archivo temporal unico para evitar corrupcion en ejecuciones concurrentes.
function save_jobs(array $config, array $jobs): void
{
    $file = jobs_file($config);
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
    file_put_contents($tmp, json_encode(array_values($jobs), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($tmp, 0664);
    @rename($tmp, $file);
}

// Ruta del JSON compatible con jobs legacy, ?file= y ?zip=.
function legacy_jobs_file(array $config): string
{
    return rtrim($config['storage_path'], '/') . '/jobs/legacy-jobs.json';
}

// Carga jobs legacy y limpia automaticamente los expirados.
function load_legacy_jobs(array $config): array
{
    $file = legacy_jobs_file($config);
    if (!is_file($file)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        return [];
    }

    $jobs = prune_legacy_jobs($data, $config);
    if ($jobs !== $data) {
        save_legacy_jobs($config, $jobs);
    }

    return $jobs;
}

// Guarda jobs legacy despues de aplicar expiracion con archivo temporal unico.
function save_legacy_jobs(array $config, array $jobs): void
{
    $file = legacy_jobs_file($config);
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
    file_put_contents($tmp, json_encode(prune_legacy_jobs($jobs, $config), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($tmp, 0664);
    @rename($tmp, $file);
}

// TTL configurable para jobs legacy y enlaces proxy.
function legacy_job_ttl_seconds(array $config): int
{
    $ttl = (int) ($config['legacy_job_ttl'] ?? (12 * 60 * 60));
    return $ttl > 0 ? $ttl : 12 * 60 * 60;
}

// Etiqueta legible para mostrar el TTL en el footer.
function legacy_job_ttl_label(array $config): string
{
    $ttl = legacy_job_ttl_seconds($config);
    if ($ttl % 86400 === 0) {
        $days = (int) ($ttl / 86400);
        return $days . ' day' . ($days === 1 ? '' : 's');
    }
    if ($ttl % 3600 === 0) {
        $hours = (int) ($ttl / 3600);
        return $hours . ' hour' . ($hours === 1 ? '' : 's');
    }
    if ($ttl % 60 === 0) {
        $minutes = (int) ($ttl / 60);
        return $minutes . ' minute' . ($minutes === 1 ? '' : 's');
    }

    return $ttl . ' seconds';
}

// Elimina jobs legacy que ya pasaron el TTL configurado.
function prune_legacy_jobs(array $jobs, array $config = []): array
{
    $expiresBefore = time() - legacy_job_ttl_seconds($config);
    return array_filter($jobs, static function ($job) use ($expiresBefore): bool {
        return is_array($job) && (int) ($job['mtime'] ?? 0) >= $expiresBefore;
    });
}

// Busca un job legacy por hash para resolver ?file= o ?zip=.
function find_legacy_job(array $config, string $hash): ?array
{
    foreach (load_legacy_jobs($config) as $job) {
        if (is_array($job) && (string) ($job['hash'] ?? '') === $hash) {
            return $job;
        }
    }

    return null;
}

// Une jobs normales y legacy para mostrarlos en List file.
function stored_job_entries(array $config): array
{
    $entries = [];
    foreach (load_jobs($config) as $job) {
        if (!is_array($job)) {
            continue;
        }

        $createdAt = (string) ($job['created_at'] ?? '');
        $timestamp = strtotime($createdAt) ?: time();
        $entries[] = [
            'token' => 'job:' . (string) ($job['id'] ?? ''),
            'name' => (string) (($job['label'] ?? '') ?: ($job['target'] ?? 'Job')),
            'original' => (string) ($job['target'] ?? ''),
            'size' => '-',
            'date' => $timestamp,
            'kind' => 'job',
            'link' => '',
        ];
    }

    foreach (load_legacy_jobs($config) as $job) {
        if (!is_array($job)) {
            continue;
        }

        $hash = (string) ($job['hash'] ?? '');
        $sourceTarget = urldecode((string) ($job['source_target'] ?? ''));
        if ($sourceTarget === '') {
            $folio = (string) ($job['directlink']['cookies'] ?? '');
            $pdfUrl = urldecode((string) ($job['url'] ?? ''));
            if ($folio !== '' && str_contains($pdfUrl, 'facturacion.prb.com.mx')) {
                $sourceTarget = 'kfcr|' . $folio;
            }
        }

        $isInvoiceJob = ($job['source_plugin'] ?? '') === 'kfcr';
        $rawFilename = (string) ($job['filename'] ?? 'download.bin');
        $entries[] = [
            'token' => 'legacy:' . $hash,
            'name' => urldecode($rawFilename !== '' ? $rawFilename : 'Legacy job'),
            'original' => $sourceTarget !== '' ? $sourceTarget : urldecode((string) ($job['url'] ?? '')),
            'size' => (string) ($job['msize'] ?? '-'),
            'date' => (int) ($job['mtime'] ?? time()),
            'kind' => 'legacy',
            'link' => $hash !== ''
                ? ($isInvoiceJob
                    ? app_url('?zip=' . rawurlencode($hash))
                    : build_proxy_download_url($config, $hash, $rawFilename, true, true))
                : '',
        ];
    }

    usort($entries, static fn (array $a, array $b): int => ($b['date'] ?? 0) <=> ($a['date'] ?? 0));
    return $entries;
}

// Suma el tamano de archivos guardados para el indicador "You used".
function stored_jobs_total_size(array $config): int
{
    $total = 0;
    foreach (load_jobs($config) as $job) {
        if (!is_array($job)) {
            continue;
        }

        $size = $job['size'] ?? $job['filesize'] ?? null;
        if (is_numeric($size) && (int) $size > 0) {
            $total += (int) $size;
        }
    }

    foreach (load_legacy_jobs($config) as $job) {
        if (!is_array($job)) {
            continue;
        }

        $size = $job['size'] ?? null;
        if (is_numeric($size) && (int) $size > 0) {
            $total += (int) $size;
        }
    }

    return $total;
}

// Borra jobs seleccionados desde List file, soportando normales y legacy.
function delete_stored_job_entries(array $config, array $tokens): int
{
    $normalIds = [];
    $legacyHashes = [];
    foreach ($tokens as $token) {
        $token = (string) $token;
        if (str_starts_with($token, 'job:')) {
            $normalIds[] = substr($token, 4);
        } elseif (str_starts_with($token, 'legacy:')) {
            $legacyHashes[] = substr($token, 7);
        }
    }

    $deleted = 0;
    if ($normalIds) {
        $jobs = load_jobs($config);
        $before = count($jobs);
        $jobs = array_filter($jobs, static fn (array $job): bool => !in_array((string) ($job['id'] ?? ''), $normalIds, true));
        $deleted += $before - count($jobs);
        save_jobs($config, $jobs);
    }

    if ($legacyHashes) {
        $jobs = load_legacy_jobs($config);
        $before = count($jobs);
        $jobs = array_filter($jobs, static fn ($job): bool => is_array($job) && !in_array((string) ($job['hash'] ?? ''), $legacyHashes, true));
        $deleted += $before - count($jobs);
        save_legacy_jobs($config, $jobs);
    }

    return $deleted;
}

// Renderiza la pagina ?zip= usada por plugins fiscales como kfcr.
function render_legacy_zip(array $config, string $hash): void
{
    $appName = (string) ($config['app_name'] ?? 'SV4 Panel');
    $iconUrl = app_url('icon.svg?v=4');
    $job = find_legacy_job($config, $hash);

    header('Content-Type: text/html; charset=UTF-8');

    if (!$job) {
        http_response_code(404);
        ?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Enlace no disponible | <?= e($appName) ?></title>
    <link rel="icon" href="<?= e($iconUrl) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.css">
    <style>
        :root {
            --bg: #07090e;
            --card: rgba(17, 22, 33, 0.92);
            --border: rgba(255, 255, 255, 0.09);
            --text: #f3f6fb;
            --muted: #94a3b8;
            --accent: #ffc500;
            --danger: #f43f5e;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 24px;
            font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
            background:
                radial-gradient(circle at 15% 15%, rgba(244, 63, 94, 0.14), transparent 40%),
                radial-gradient(circle at 85% 85%, rgba(255, 197, 0, 0.10), transparent 40%),
                var(--bg);
            color: var(--text);
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 36px 28px;
            text-align: center;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
            backdrop-filter: blur(14px);
        }
        .icon-circle {
            width: 68px;
            height: 68px;
            border-radius: 50%;
            margin: 0 auto 20px;
            display: grid;
            place-items: center;
            background: rgba(244, 63, 94, 0.14);
            border: 1px solid rgba(244, 63, 94, 0.32);
            color: var(--danger);
            font-size: 28px;
        }
        h1 { font-size: 21px; font-weight: 700; margin-bottom: 10px; }
        p { color: var(--muted); font-size: 14px; line-height: 1.6; }
        .hash-pill {
            display: inline-block;
            margin-top: 18px;
            padding: 6px 14px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid var(--border);
            font-family: monospace;
            font-size: 12px;
            color: var(--muted);
        }
    </style>
</head>
<body>
    <main class="card">
        <div class="icon-circle"><i class="fa fa-exclamation-triangle"></i></div>
        <h1>Enlace no encontrado o expirado</h1>
        <p>El recurso que intentas consultar ya no está disponible o el tiempo de vigencia del enlace ha concluido.</p>
        <span class="hash-pill">ID: <?= e($hash) ?></span>
    </main>
</body>
</html>
        <?php
        return;
    }

    $filename = urldecode((string) ($job['filename'] ?? ''));
    $folio = (string) ($job['directlink']['cookies'] ?? '');
    $original = urldecode((string) ($job['url'] ?? ''));
    $directlink = urldecode((string) ($job['directlink']['url'] ?? ''));
    $msize = (string) ($job['msize'] ?? '-');
    $mtime = (int) ($job['mtime'] ?? time());
    $createdFormatted = date('d/m/Y h:i A', $mtime);
    $expiresAt = $mtime + legacy_job_ttl_seconds($config);
    $expiresFormatted = date('d/m/Y h:i A', $expiresAt);
    $isInvoice = ($job['source_plugin'] ?? '') === 'kfcr'
        || str_contains($original, 'facturacion.prb.com.mx')
        || str_contains($directlink, 'facturacion.prb.com.mx');

    $pdf = $original;
    $xml = $directlink;
    $pageTitle = $isInvoice
        ? ('Factura ' . ($filename !== '' ? $filename : $hash) . ' | ' . $appName)
        : ('Descarga ' . ($filename !== '' ? $filename : $hash) . ' | ' . $appName);
    ?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?></title>
    <link rel="icon" href="<?= e($iconUrl) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.css">
    <style>
        :root {
            --bg: #060911;
            --card: rgba(14, 19, 30, 0.88);
            --card-inner: rgba(255, 255, 255, 0.035);
            --border: rgba(255, 255, 255, 0.09);
            --border-hover: rgba(255, 197, 0, 0.35);
            --text: #f8fafc;
            --muted: #94a3b8;
            --accent: #ffc500;
            --accent-warm: #ff8700;
            --success: #10b981;
            --pdf-color: #f43f5e;
            --xml-color: #38bdf8;
        }
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        body {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 24px 16px;
            font-family: "Segoe UI", system-ui, -apple-system, BlinkMacSystemFont, sans-serif;
            background:
                radial-gradient(circle at 12% 18%, rgba(255, 197, 0, 0.13), transparent 38%),
                radial-gradient(circle at 88% 82%, rgba(56, 189, 248, 0.13), transparent 42%),
                radial-gradient(circle at 50% 50%, rgba(16, 185, 129, 0.05), transparent 60%),
                var(--bg);
            color: var(--text);
        }
        .zip-shell {
            width: 100%;
            max-width: 520px;
            animation: fadeIn 0.35s ease-out;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .zip-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 22px;
            padding: 30px 26px 26px;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65), inset 0 1px 0 rgba(255, 255, 255, 0.08);
            backdrop-filter: blur(16px);
            position: relative;
            overflow: hidden;
        }
        .zip-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, var(--accent), var(--accent-warm), var(--xml-color));
        }
        .header-row {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-bottom: 22px;
        }
        .brand-badge {
            width: 56px;
            height: 56px;
            border-radius: 16px;
            background: linear-gradient(135deg, rgba(255, 197, 0, 0.18), rgba(255, 135, 0, 0.08));
            border: 1px solid rgba(255, 197, 0, 0.32);
            display: grid;
            place-items: center;
            font-size: 24px;
            color: var(--accent);
            flex-shrink: 0;
            box-shadow: 0 8px 20px rgba(255, 197, 0, 0.12);
        }
        .header-text {
            flex: 1;
            min-width: 0;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 999px;
            background: rgba(16, 185, 129, 0.14);
            border: 1px solid rgba(16, 185, 129, 0.32);
            color: #34d399;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            margin-bottom: 6px;
        }
        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #10b981;
            box-shadow: 0 0 8px #10b981;
        }
        .header-text h1 {
            font-size: 20px;
            font-weight: 700;
            color: var(--text);
            line-height: 1.25;
            word-break: break-word;
        }
        .header-text p {
            color: var(--muted);
            font-size: 13px;
            margin-top: 3px;
        }
        .info-grid {
            display: grid;
            gap: 12px;
            margin-bottom: 24px;
        }
        .info-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 13px 16px;
            border-radius: 14px;
            background: var(--card-inner);
            border: 1px solid var(--border);
            transition: border-color 0.2s ease, background 0.2s ease;
        }
        .info-item:hover {
            border-color: rgba(255, 255, 255, 0.18);
            background: rgba(255, 255, 255, 0.05);
        }
        .info-left {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }
        .info-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.05);
            display: grid;
            place-items: center;
            color: var(--accent);
            font-size: 15px;
            flex-shrink: 0;
        }
        .info-content {
            min-width: 0;
        }
        .info-label {
            display: block;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--muted);
            margin-bottom: 2px;
        }
        .info-value {
            font-size: 15px;
            font-weight: 700;
            color: var(--text);
            font-family: "SFMono-Regular", Consolas, "Liberation Mono", Menlo, monospace;
            word-break: break-all;
        }
        .copy-chip {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid var(--border);
            color: var(--muted);
            border-radius: 9px;
            padding: 7px 11px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.18s ease;
            flex-shrink: 0;
        }
        .copy-chip:hover {
            background: rgba(255, 197, 0, 0.14);
            border-color: var(--border-hover);
            color: var(--accent);
        }
        .meta-strip {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 8px;
            padding: 10px 14px;
            border-radius: 12px;
            background: rgba(0, 0, 0, 0.28);
            border: 1px solid rgba(255, 255, 255, 0.05);
            font-size: 12px;
            color: var(--muted);
            margin-bottom: 22px;
        }
        .meta-strip span {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .meta-strip i {
            color: var(--accent);
        }
        .actions-title {
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--muted);
            margin-bottom: 12px;
        }
        .download-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 12px;
            margin-bottom: 12px;
        }
        .download-grid.single {
            grid-template-columns: 1fr;
        }
        .dl-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 15px 18px;
            border-radius: 14px;
            font-size: 15px;
            font-weight: 700;
            text-decoration: none;
            transition: transform 0.16s ease, box-shadow 0.16s ease, filter 0.16s ease;
            border: 1px solid transparent;
            cursor: pointer;
            text-align: center;
        }
        .dl-btn:hover {
            transform: translateY(-2px);
            filter: brightness(1.08);
        }
        .dl-btn:active {
            transform: translateY(0);
        }
        .dl-btn-pdf {
            background: linear-gradient(135deg, #e11d48, #be123c);
            color: #ffffff;
            border-color: rgba(255, 255, 255, 0.14);
            box-shadow: 0 10px 24px rgba(225, 29, 72, 0.32);
        }
        .dl-btn-xml {
            background: linear-gradient(135deg, #0284c7, #0369a1);
            color: #ffffff;
            border-color: rgba(255, 255, 255, 0.14);
            box-shadow: 0 10px 24px rgba(2, 132, 199, 0.32);
        }
        .dl-btn-primary {
            background: linear-gradient(135deg, #ea4d00, #ff8700);
            color: #ffffff;
            border-color: rgba(255, 255, 255, 0.16);
            box-shadow: 0 10px 24px rgba(234, 77, 0, 0.32);
        }
        .secondary-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-top: 10px;
        }
        .sec-btn {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid var(--border);
            color: var(--text);
            padding: 11px 14px;
            border-radius: 12px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
            transition: all 0.18s ease;
        }
        .sec-btn:hover {
            background: rgba(255, 197, 0, 0.12);
            border-color: var(--border-hover);
            color: var(--accent);
        }
        .zip-footer {
            margin-top: 18px;
            text-align: center;
            font-size: 12px;
            color: var(--muted);
        }
        .zip-footer strong {
            color: var(--accent);
            font-weight: 600;
        }
        .toast {
            position: fixed;
            bottom: 24px;
            left: 50%;
            transform: translateX(-50%) translateY(20px);
            background: #10b981;
            color: #042f2e;
            font-weight: 700;
            font-size: 13px;
            padding: 10px 18px;
            border-radius: 999px;
            box-shadow: 0 10px 25px rgba(16, 185, 129, 0.35);
            opacity: 0;
            pointer-events: none;
            transition: all 0.22s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            z-index: 1000;
        }
        .toast.show {
            opacity: 1;
            transform: translateX(-50%) translateY(0);
        }
        @media (max-width: 460px) {
            .zip-card { padding: 24px 18px 20px; }
            .download-grid, .secondary-actions { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <main class="zip-shell">
        <section class="zip-card">
            <?php if ($isInvoice): ?>
                <div class="header-row">
                    <div class="brand-badge">
                        <i class="fa fa-file-text-o"></i>
                    </div>
                    <div class="header-text">
                        <div class="status-pill">
                            <span class="status-dot"></span> Factura Disponible
                        </div>
                        <h1>Comprobante Fiscal Digital</h1>
                        <p>Descarga tus archivos electrónicos PDF y XML</p>
                    </div>
                </div>

                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-left">
                            <div class="info-icon"><i class="fa fa-id-card-o"></i></div>
                            <div class="info-content">
                                <span class="info-label">RFC Receptor / Emisor</span>
                                <span class="info-value" id="val-rfc"><?= e($filename !== '' ? $filename : 'N/A') ?></span>
                            </div>
                        </div>
                        <?php if ($filename !== ''): ?>
                            <button type="button" class="copy-chip" onclick="copyValue('<?= e(addslashes($filename)) ?>', 'RFC copiado')">
                                <i class="fa fa-clone"></i> Copiar
                            </button>
                        <?php endif; ?>
                    </div>

                    <div class="info-item">
                        <div class="info-left">
                            <div class="info-icon"><i class="fa fa-ticket"></i></div>
                            <div class="info-content">
                                <span class="info-label">Folio / Ticket</span>
                                <span class="info-value" id="val-folio"><?= e($folio !== '' ? $folio : 'N/A') ?></span>
                            </div>
                        </div>
                        <?php if ($folio !== ''): ?>
                            <button type="button" class="copy-chip" onclick="copyValue('<?= e(addslashes($folio)) ?>', 'Folio copiado')">
                                <i class="fa fa-clone"></i> Copiar
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="meta-strip">
                    <span><i class="fa fa-clock-o"></i> Generado: <?= e($createdFormatted) ?></span>
                    <span><i class="fa fa-hourglass-half"></i> Expira: <?= e($expiresFormatted) ?></span>
                </div>

                <div class="actions-title">Archivos de facturación</div>
                <div class="download-grid">
                    <a class="dl-btn dl-btn-pdf" id="btn-pdf" href="<?= e($pdf) ?>" target="_blank" rel="noopener">
                        <i class="fa fa-file-pdf-o"></i> Descargar PDF
                    </a>
                    <a class="dl-btn dl-btn-xml" id="btn-xml" href="<?= e($xml) ?>" target="_blank" rel="noopener">
                        <i class="fa fa-file-code-o"></i> Descargar XML
                    </a>
                </div>

                <div class="secondary-actions">
                    <button type="button" class="sec-btn" onclick="downloadBoth()">
                        <i class="fa fa-download"></i> Abrir Ambos
                    </button>
                    <button type="button" class="sec-btn" onclick="copyValue(window.location.href, 'Enlace copiado al portapapeles')">
                        <i class="fa fa-share-alt"></i> Copiar Enlace
                    </button>
                </div>
            <?php else: ?>
                <div class="header-row">
                    <div class="brand-badge">
                        <i class="fa fa-cloud-download"></i>
                    </div>
                    <div class="header-text">
                        <div class="status-pill">
                            <span class="status-dot"></span> Listo para descargar
                        </div>
                        <h1><?= e($filename !== '' ? $filename : 'Archivo disponible') ?></h1>
                        <p>Enlace de descarga directa generado</p>
                    </div>
                </div>

                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-left">
                            <div class="info-icon"><i class="fa fa-hdd-o"></i></div>
                            <div class="info-content">
                                <span class="info-label">Tamaño del archivo</span>
                                <span class="info-value"><?= e($msize) ?></span>
                            </div>
                        </div>
                    </div>

                    <?php if ($original !== ''): ?>
                        <div class="info-item">
                            <div class="info-left">
                                <div class="info-icon"><i class="fa fa-link"></i></div>
                                <div class="info-content">
                                    <span class="info-label">Enlace de origen</span>
                                    <span class="info-value" style="font-size:13px;font-weight:500"><?= e($original) ?></span>
                                </div>
                            </div>
                            <a class="copy-chip" href="<?= e($original) ?>" target="_blank" rel="noopener">
                                <i class="fa fa-external-link"></i> Abrir
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="meta-strip">
                    <span><i class="fa fa-clock-o"></i> Generado: <?= e($createdFormatted) ?></span>
                    <span><i class="fa fa-hourglass-half"></i> Expira: <?= e($expiresFormatted) ?></span>
                </div>

                <div class="download-grid single">
                    <a class="dl-btn dl-btn-primary" href="<?= e($directlink) ?>" target="_blank" rel="noopener">
                        <i class="fa fa-download"></i> Descargar Archivo
                    </a>
                </div>

                <div class="secondary-actions" style="grid-template-columns: 1fr;">
                    <button type="button" class="sec-btn" onclick="copyValue(window.location.href, 'Enlace copiado al portapapeles')">
                        <i class="fa fa-share-alt"></i> Copiar enlace para compartir
                    </button>
                </div>
            <?php endif; ?>
        </section>

        <footer class="zip-footer">
            Powered by <strong><?= e($appName) ?></strong> &bull; ID: <?= e($hash) ?>
        </footer>
    </main>

    <div id="copy-toast" class="toast">
        <i class="fa fa-check-circle"></i>
        <span id="copy-toast-text">Copiado</span>
    </div>

    <script>
        var toastTimer = null;
        function showToast(msg) {
            var toast = document.getElementById('copy-toast');
            var text = document.getElementById('copy-toast-text');
            if (!toast || !text) return;
            text.textContent = msg || 'Copiado';
            toast.classList.add('show');
            if (toastTimer) clearTimeout(toastTimer);
            toastTimer = setTimeout(function () {
                toast.classList.remove('show');
            }, 2200);
        }

        function copyValue(text, label) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    showToast(label);
                }).catch(function () {
                    fallbackCopy(text, label);
                });
            } else {
                fallbackCopy(text, label);
            }
        }

        function fallbackCopy(text, label) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try {
                document.execCommand('copy');
                showToast(label);
            } catch (e) {}
            document.body.removeChild(ta);
        }

        function downloadBoth() {
            var pdfBtn = document.getElementById('btn-pdf');
            var xmlBtn = document.getElementById('btn-xml');
            if (pdfBtn && pdfBtn.href) {
                window.open(pdfBtn.href, '_blank', 'noopener');
            }
            if (xmlBtn && xmlBtn.href) {
                setTimeout(function () {
                    window.open(xmlBtn.href, '_blank', 'noopener');
                }, 350);
            }
        }
    </script>
</body>
</html>
    <?php
}

// Entrega archivos por proxy desde ?file= usando directlink y cookies guardadas.
function render_legacy_file(array $config, string $hash): void
{
    $job = find_legacy_job($config, $hash);
    if (!$job) {
        http_response_code(404);
        echo 'File not found.';
        return;
    }

    $directlink = urldecode((string) ($job['directlink']['url'] ?? ''));
    if ($directlink === '' || !preg_match('#^https?://#i', $directlink)) {
        http_response_code(404);
        echo 'Direct link not found.';
        return;
    }

    $filename = urldecode((string) ($job['filename'] ?? 'download.bin'));
    $filename = trim(str_replace(["\r", "\n", '"'], '', $filename));
    if ($filename === '') {
        $filename = 'download.bin';
    }
    $prefix = trim((string) ($config['proxy_download_prefix'] ?? ''));
    if ($prefix !== '') {
        $prefix = preg_replace('/[\\r\\n\\/\\\\:*?"<>|]+/', '', $prefix) ?? '';
        $filename = $prefix . $filename;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    @header_remove('Cache-Control');
    @header_remove('Pragma');
    @header_remove('Expires');
    @header_remove('Set-Cookie');
    @header_remove('X-Frame-Options');

    // Redirecciona ?file={hash} hacia /dl/{hash}/{nombre.ext} para que gestores de descarga (IDM, FDM, JDownloader, etc.)
    // detecten inmediatamente la extension real del archivo en la URL sin query string.
    $urlFilename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'download.bin';
    $reqPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (empty($_GET['dl']) && empty($_SERVER['HTTP_RANGE']) && !preg_match('#/dl/[a-fA-F0-9]+/#', $reqPath)) {
        header('Cache-Control: private, max-age=300');
        header('Location: ' . app_url('dl/' . rawurlencode($hash) . '/' . rawurlencode($urlFilename)), true, 302);
        return;
    }

    // Compatibilidad nativa con Xtreme Download Manager (XDM 7 y XDM 8):
    // En XDM 7/8, DefaultFileExtensions incluye .3GP y .AVI pero NO incluye .MP4/.WEBM/.MKV/.MP3.
    // Cuando el navegador navega al enlace /dl/{hash}/{archivo.mp4} (sin header Range), redirigimos 302
    // a /dl/{hash}/{archivo.mp4}?xdm=.3gp y enviamos filename="{archivo.mp4}.3gp" en la navegacion inicial
    // para que chrome.downloads.onDeterminingFilename coincida con fileExts ("3GP") y dispare la ventana de XDM.
    // Cuando XDM conecta (envia Range: bytes=0- o el usuario pulsa Descargar), el servidor responde con
    // Content-Disposition: attachment; filename="{archivo.mp4}", por lo que XDM lo renombra automaticamente a .mp4.
    $isMediaExt = (bool) preg_match('/\.(mp4|webm|mkv|flv|mov|m4v|mpg|mpeg|divx|mp3|m4a|aac|ogg|opus|wav|flac)$/i', $urlFilename);
    $isBrowserNavigation = empty($_SERVER['HTTP_RANGE'])
        && (
            stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false
            || strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'document'
            || strtolower((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')) === 'navigate'
            || ($_SERVER['HTTP_UPGRADE_INSECURE_REQUESTS'] ?? '') === '1'
        );

    $xdmTriggerFilename = $urlFilename;
    if ($isMediaExt && $isBrowserNavigation) {
        if (empty($_GET['xdm'])) {
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Location: ' . app_url('dl/' . rawurlencode($hash) . '/' . rawurlencode($urlFilename) . '?xdm=.3gp'), true, 302);
            return;
        }
        $xdmTriggerFilename = $urlFilename . '.3gp';
    }

    $cookie = (string) ($job['directlink']['cookies'] ?? '');
    $cleanCookie = trim((string) preg_replace('/[\r\n].*$/s', '', $cookie));
    $filesize = (int) ($job['size'] ?? 0);

    @set_time_limit(0);
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    if (!function_exists('curl_init')) {
        header('Location: ' . $directlink);
        return;
    }

    $isHead = request_method() === 'HEAD';
    $mimeType = function_exists('detect_proxy_download_mime')
        ? detect_proxy_download_mime($urlFilename)
        : 'application/octet-stream';
    $dispositionHeader = 'Content-Disposition: attachment; filename="' . $xdmTriggerFilename . '"';
    $isGoogleVideo = stripos($directlink, 'googlevideo.com') !== false;

    if ($isGoogleVideo) {
        // Si el link guardado venia de un cliente que exige poToken (c=IOS / c=ANDROID) o expiro,
        // refresca el directlink automaticamente con el cliente VISIONOS usando el video_id + byw_itag.
        $jobSourceUrl = urldecode((string) ($job['url'] ?? ''));
        $isExpired = preg_match('/[?&]expire=(\d+)/', $directlink, $expMatch) && (int) $expMatch[1] <= (time() + 60);
        if (
            ($isExpired || stripos($directlink, 'c=IOS') !== false || stripos($directlink, 'c=ANDROID&') !== false)
            && preg_match('/[?&]v=([A-Za-z0-9_-]+)/', $jobSourceUrl, $vMatch)
            && preg_match('/[?&]byw_itag=(\d+)/', $jobSourceUrl, $itagMatch)
        ) {
            $vidId = $vMatch[1];
            $targetItag = (int) $itagMatch[1];
            $embedCh = curl_init('https://www.youtube.com/embed/' . rawurlencode($vidId));
            curl_setopt_array($embedCh, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36',
                CURLOPT_TIMEOUT => 10,
            ]);
            $embedHtml = (string) curl_exec($embedCh);
            curl_close($embedCh);
            $vd = '';
            if (preg_match('/"VISITOR_DATA":"([^"]+)"/', $embedHtml, $vdMatch)) {
                $vd = $vdMatch[1];
            }
            $clientCtx = [
                'clientName' => 'VISIONOS',
                'clientVersion' => '0.1',
                'deviceMake' => 'Apple',
                'deviceModel' => 'RealityDevice14,1',
                'osName' => 'visionOS',
                'osVersion' => '1.0.21N307',
                'hl' => 'en',
                'gl' => 'US',
            ];
            if ($vd !== '') {
                $clientCtx['visitorData'] = $vd;
            }
            $apiHeaders = [
                'Content-Type: application/json',
                'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15',
                'X-YouTube-Client-Name: 101',
                'X-YouTube-Client-Version: 0.1',
            ];
            if ($vd !== '') {
                $apiHeaders[] = 'X-Goog-Visitor-Id: ' . $vd;
            }
            $apiCh = curl_init('https://www.youtube.com/youtubei/v1/player?prettyPrint=false');
            curl_setopt_array($apiCh, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'context' => ['client' => $clientCtx],
                    'videoId' => $vidId,
                    'contentCheckOk' => true,
                    'racyCheckOk' => true,
                ]),
                CURLOPT_HTTPHEADER => $apiHeaders,
                CURLOPT_TIMEOUT => 12,
            ]);
            $apiJson = json_decode((string) curl_exec($apiCh), true);
            curl_close($apiCh);
            $formatsList = array_merge(
                $apiJson['streamingData']['formats'] ?? [],
                $apiJson['streamingData']['adaptiveFormats'] ?? []
            );
            foreach ($formatsList as $fmt) {
                if ((int) ($fmt['itag'] ?? 0) === $targetItag && !empty($fmt['url'])) {
                    $directlink = (string) $fmt['url'];
                    if (!empty($fmt['contentLength'])) {
                        $filesize = (int) $fmt['contentLength'];
                    }
                    break;
                }
            }
        }

        $ytUserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';
        if (stripos($directlink, 'c=ANDROID_VR') !== false) {
            $ytUserAgent = 'com.google.android.apps.youtube.vr.oculus/1.60.19 (Linux; U; Android 12L; eureka-user Build/SQ3A.220605.009.A1) gzip';
        } elseif (stripos($directlink, 'c=IOS') !== false) {
            $ytUserAgent = 'com.google.ios.youtube/20.03.02 (iPhone16,2; U; CPU iOS 18_2_1 like Mac OS X;)';
        } elseif (stripos($directlink, 'c=ANDROID') !== false) {
            $ytUserAgent = 'com.google.android.youtube/20.03.32 (Linux; U; Android 14) gzip';
        }

        // Obtiene el tamano exacto con un probe de 1 byte solo si no viene ya en el job.
        if ($filesize <= 0 && preg_match('/[?&]clen=(\d+)/', $directlink, $clenMatch)) {
            $filesize = (int) $clenMatch[1];
        }
        if ($filesize <= 0) {
            $probeCh = curl_init($directlink);
            curl_setopt_array($probeCh, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT => $ytUserAgent,
                CURLOPT_HTTPHEADER => ['Range: bytes=0-0'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
            ]);
            $probeResp = (string) curl_exec($probeCh);
            curl_close($probeCh);
            if (preg_match('/^Content-Range:\s*bytes\s+\d+-\d+\/(\d+)/im', $probeResp, $crMatch)) {
                $filesize = (int) $crMatch[1];
            }
        }

        $rangeStart = 0;
        $rangeEnd = $filesize > 0 ? ($filesize - 1) : 0;
        $isPartial = false;

        if ($filesize > 0 && !empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', (string) $_SERVER['HTTP_RANGE'], $rm)) {
            $reqStart = $rm[1] !== '' ? (int) $rm[1] : 0;
            $reqEnd = $rm[2] !== '' ? (int) $rm[2] : ($filesize - 1);
            if ($reqStart >= 0 && $reqStart < $filesize && $reqEnd >= $reqStart) {
                $rangeStart = $reqStart;
                $rangeEnd = min($reqEnd, $filesize - 1);
                $isPartial = true;
            }
        }

        if ($isPartial) {
            http_response_code(206);
            header('Content-Range: bytes ' . $rangeStart . '-' . $rangeEnd . '/' . $filesize);
        }
        header('Content-Type: ' . $mimeType);
        header($dispositionHeader);
        header('Content-Transfer-Encoding: binary');
        header('Accept-Ranges: bytes');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Accel-Buffering: no');
        if ($filesize > 0) {
            header('Content-Length: ' . (($rangeEnd - $rangeStart) + 1));
        }

        if ($isHead) {
            return;
        }

        $chunkSize = 1048576; // 1 MB por bloque para evitar bloqueo 403 de googlevideo.com
        $ch = curl_init($directlink);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => $ytUserAgent,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk): int {
                echo $chunk;
                flush();
                return connection_aborted() ? 0 : strlen($chunk);
            },
        ]);

        if ($filesize > 0) {
            for ($offset = $rangeStart; $offset <= $rangeEnd; $offset += $chunkSize) {
                if (connection_aborted()) {
                    break;
                }
                $end = min($offset + $chunkSize - 1, $rangeEnd);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: bytes=' . $offset . '-' . $end]);
                curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($code !== 200 && $code !== 206) {
                    break;
                }
            }
        } else {
            curl_exec($ch);
        }
        curl_close($ch);
        return;
    }

    $rangeStart = 0;
    $rangeEnd = $filesize > 0 ? ($filesize - 1) : 0;
    $isPartial = false;

    if ($filesize > 0 && !empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', (string) $_SERVER['HTTP_RANGE'], $rm)) {
        $reqStart = $rm[1] !== '' ? (int) $rm[1] : 0;
        $reqEnd = $rm[2] !== '' ? (int) $rm[2] : ($filesize - 1);
        if ($reqStart >= 0 && $reqStart < $filesize && $reqEnd >= $reqStart) {
            $rangeStart = $reqStart;
            $rangeEnd = min($reqEnd, $filesize - 1);
            $isPartial = true;
        }
    }

    if ($isPartial) {
        http_response_code(206);
        header('Content-Range: bytes ' . $rangeStart . '-' . $rangeEnd . '/' . $filesize);
    }
    header('Content-Type: ' . $mimeType);
    header($dispositionHeader);
    header('Content-Transfer-Encoding: binary');
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Accel-Buffering: no');
    if ($filesize > 0) {
        header('Content-Length: ' . (($rangeEnd - $rangeStart) + 1));
    }

    if ($isHead) {
        return;
    }

    $ch = curl_init($directlink);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36',
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_HEADER => false,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk): int {
            echo $chunk;
            flush();
            return connection_aborted() ? 0 : strlen($chunk);
        },
    ]);
    if ($isPartial) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: bytes=' . $rangeStart . '-' . $rangeEnd]);
    }
    if ($cleanCookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $cleanCookie);
    }

    curl_exec($ch);
    curl_close($ch);
}

// Crea un job normal para ejecucion posterior.
function create_job(array $config, string $label, string $target, string $pluginId = '', array $meta = []): array
{
    $jobs = load_jobs($config);
    $job = [
        'id' => bin2hex(random_bytes(8)),
        'label' => $label,
        'target' => $target,
        'plugin_id' => $pluginId,
        'proxy' => (string) ($meta['proxy'] ?? ''),
        'telegram' => [
            'auto_message' => !empty($meta['telegram_auto_message']),
            'auto_file' => !empty($meta['telegram_auto_file']),
            'chat_id' => (string) ($meta['telegram_chat_id'] ?? ''),
            'message' => (string) ($meta['telegram_message'] ?? ''),
        ],
        'status' => 'pending',
        'created_at' => date(DATE_ATOM),
    ];
    $jobs[] = $job;
    save_jobs($config, $jobs);
    return $job;
}

// Crea jobs en bloque con un plugin fijo.
function create_jobs_bulk(array $config, string $labelPrefix, array $targets, string $pluginId = ''): array
{
    $created = [];
    foreach ($targets as $index => $target) {
        $target = trim((string) $target);
        if ($target === '') {
            continue;
        }

        $label = $labelPrefix !== '' ? $labelPrefix . ' #' . ($index + 1) : 'Job #' . ($index + 1);
        $created[] = create_job($config, $label, $target, $pluginId);
    }

    return $created;
}

// Extrae el posible prefijo de plugin en lineas tipo plugin|dato.
function plugin_id_from_target_line(string $target): string
{
    $parts = explode('|', trim($target), 2);
    $candidate = strtolower(trim($parts[0] ?? ''));

    return preg_match('/^[a-z0-9_-]{1,120}$/', $candidate) ? $candidate : '';
}

// Crea jobs en bloque detectando plugin por prefijo, dominio o fallback (optimizado a una sola escritura).
function create_jobs_bulk_detected(array $config, string $labelPrefix, array $targets, PluginRegistry $registry, string $fallbackPluginId = '', array $meta = []): array
{
    $created = [];
    $errors = [];
    $proxies = array_values(array_filter(array_map('trim', $meta['proxies'] ?? []), static fn (string $line): bool => $line !== ''));
    $jobs = load_jobs($config);
    $nowAtom = date(DATE_ATOM);

    foreach ($targets as $index => $target) {
        $target = trim((string) $target);
        if ($target === '') {
            continue;
        }

        $lineNumber = $index + 1;
        $pluginId = '';
        $debridPlugin = trim((string) ($config['debrid_plugin'] ?? ''));
        if (!empty($config['debrid']) && $debridPlugin !== '' && $registry->has($debridPlugin)) {
            $pluginId = $debridPlugin;
        }

        $detectedPlugin = $registry->detect($target);
        $detectedPluginId = $detectedPlugin?->id ?? '';
        if ($pluginId === '' && $detectedPluginId !== '' && $registry->has($detectedPluginId)) {
            $pluginId = $detectedPluginId;
        } elseif ($fallbackPluginId !== '' && $registry->has($fallbackPluginId)) {
            $pluginId = $fallbackPluginId;
        }

        if ($pluginId === '') {
            $errors[] = 'Line ' . $lineNumber . ': plugin not found.';
            continue;
        }

        $label = $labelPrefix !== '' ? $labelPrefix . ' #' . $lineNumber : $pluginId . ' #' . $lineNumber;
        $proxy = $proxies ? $proxies[count($created) % count($proxies)] : (string) ($meta['proxy'] ?? '');

        $job = [
            'id' => bin2hex(random_bytes(8)),
            'label' => $label,
            'target' => $target,
            'plugin_id' => $pluginId,
            'proxy' => $proxy,
            'telegram' => [
                'auto_message' => !empty($meta['telegram_auto_message']),
                'auto_file' => !empty($meta['telegram_auto_file']),
                'chat_id' => (string) ($meta['telegram_chat_id'] ?? ''),
                'message' => (string) ($meta['telegram_message'] ?? ''),
            ],
            'status' => 'pending',
            'created_at' => $nowAtom,
        ];

        $jobs[] = $job;
        $created[] = $job;
    }

    if ($created) {
        save_jobs($config, $jobs);
    }

    return [
        'created' => $created,
        'errors' => $errors,
    ];
}

// Borra un job normal por id.
function delete_job(array $config, string $id): bool
{
    $before = count(load_jobs($config));
    $jobs = array_filter(load_jobs($config), static fn (array $job): bool => ($job['id'] ?? '') !== $id);
    save_jobs($config, $jobs);
    return count($jobs) !== $before;
}

// Ejecuta un job normal usando el registro de plugins.
function run_job(array $config, string $id, PluginRegistry $registry): ?PluginResult
{
    $jobs = load_jobs($config);
    $result = null;

    foreach ($jobs as $index => $job) {
        if (($job['id'] ?? '') !== $id) {
            continue;
        }

        $pluginId = (string) ($job['plugin_id'] ?? '');
        $target = (string) ($job['target'] ?? '');
        $result = $registry->executeWithDebridFallback($pluginId, new PluginRequest($target, $config));

        $jobs[$index]['status'] = $result->status;
        $jobs[$index]['message'] = $result->message;
        $jobs[$index]['updated_at'] = date(DATE_ATOM);
        save_jobs($config, $jobs);
        return $result;
    }

    return null;
}
