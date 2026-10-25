<?php

declare(strict_types=1);

require_once __DIR__ . '/src/plugins.php';
require_once __DIR__ . '/src/jobs.php';

// Contenedor simple para respuestas HTTP modernas.
final class BywHttpResponse
{
    public int $statusCode;
    public array $headers;
    public string $body;
    public ?string $error;

    public function __construct(int $statusCode, array $headers, string $body, ?string $error = null)
    {
        $this->statusCode = $statusCode;
        $this->headers = $headers;
        $this->body = $body;
        $this->error = $error;
    }

    public function ok(): bool
    {
        return $this->error === null && $this->statusCode >= 200 && $this->statusCode < 300;
    }

    public function json(): ?array
    {
        $data = json_decode($this->body, true);
        return is_array($data) ? $data : null;
    }
}

// Cliente HTTP seguro usado por implementaciones modernas del panel.
final class BywHttpClient
{
    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    public function get(string $url, array $options = []): BywHttpResponse
    {
        return $this->request('GET', $url, $options);
    }

    public function post(string $url, array $options = []): BywHttpResponse
    {
        return $this->request('POST', $url, $options);
    }

    // Ejecuta una peticion HTTP controlando TLS, headers, timeout y proxy.
    public function request(string $method, string $url, array $options = []): BywHttpResponse
    {
        $this->assertAllowedUrl($url);

        if (!function_exists('curl_init')) {
            return new BywHttpResponse(0, [], '', 'cURL extension is not available');
        }

        $headers = [];
        $responseHeaders = [];
        $body = $options['body'] ?? null;

        foreach (($options['headers'] ?? []) as $name => $value) {
            $headers[] = is_int($name) ? (string) $value : $name . ': ' . $value;
        }

        if (array_key_exists('json', $options)) {
            $body = json_encode($options['json'], JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Accept: application/json';
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => (int) ($options['connect_timeout'] ?? 8),
            CURLOPT_TIMEOUT => (int) ($options['timeout'] ?? 20),
            CURLOPT_USERAGENT => (string) ($options['user_agent'] ?? 'BYW-Secure/1.0'),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed !== '' && strpos($trimmed, ':') !== false) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $responseHeaders[strtolower(trim($name))][] = trim($value);
                }
                return strlen($line);
            },
        ]);

        $method = strtoupper($method);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string) $body);
        }

        if (!empty($options['cookies']) && is_string($options['cookies'])) {
            curl_setopt($ch, CURLOPT_COOKIE, $options['cookies']);
        }

        if (!empty($options['referer']) && is_string($options['referer'])) {
            curl_setopt($ch, CURLOPT_REFERER, $options['referer']);
        }

        if (!empty($options['proxy'])) {
            if (empty($this->config['allow_proxy'])) {
                curl_close($ch);
                return new BywHttpResponse(0, [], '', 'Proxy use is disabled by configuration');
            }
            curl_setopt($ch, CURLOPT_PROXY, (string) $options['proxy']);
        }

        $responseBody = curl_exec($ch);
        $error = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($responseBody === false || $error !== '') {
            return new BywHttpResponse($statusCode, $responseHeaders, '', $error ?: 'Request failed');
        }

        return new BywHttpResponse($statusCode, $responseHeaders, (string) $responseBody);
    }

    // Bloquea URLs no HTTP/HTTPS y destinos locales peligrosos.
    private function assertAllowedUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Only absolute http/https URLs are allowed');
        }

        $blockedHosts = ['127.0.0.1', 'localhost', '0.0.0.0'];
        if (in_array(strtolower($host), $blockedHosts, true)) {
            throw new InvalidArgumentException('Localhost requests are not allowed');
        }
    }
}

// Fachada ligera para usar configuracion, HTTP, plugins y jobs desde codigo moderno.
final class BywSecureApp
{
    private array $config;
    private PluginRegistry $plugins;
    private BywHttpClient $http;

    public function __construct(array $config)
    {
        $this->config = $config;
        $this->plugins = PluginRegistry::fromConfig($config);
        $this->http = new BywHttpClient($config['http'] ?? []);
    }

    public function config(?string $key = null, $default = null)
    {
        if ($key === null) {
            return $this->config;
        }

        return $this->config[$key] ?? $default;
    }

    public function http(): BywHttpClient
    {
        return $this->http;
    }

    public function plugins(): array
    {
        return $this->plugins->all();
    }

    public function plugin(string $id): ?PluginDefinition
    {
        return $this->plugins->get($id);
    }

    public function jobs(): array
    {
        return load_jobs($this->config);
    }

    public function createJob(string $label, string $target, string $pluginId): void
    {
        if (!$this->plugins->has($pluginId)) {
            throw new InvalidArgumentException('Plugin not found: ' . $pluginId);
        }

        create_job($this->config, $label, $target, $pluginId);
    }

    public function runJob(string $jobId): ?PluginResult
    {
        return run_job($this->config, $jobId, $this->plugins);
    }
}

// Utilidades pequenas de texto.
final class BywText
{
    public static function between(string $value, string $left, string $right): string
    {
        $start = strpos($value, $left);
        if ($start === false) {
            return '';
        }

        $start += strlen($left);
        $end = strpos($value, $right, $start);
        if ($end === false) {
            return '';
        }

        return substr($value, $start, $end - $start);
    }

    public static function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
        return trim($value, '-');
    }
}

// Utilidades de formato para bytes y tiempos.
final class BywFormat
{
    public static function bytes($bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $index = 0;

        while ($size >= 1024 && $index < count($units) - 1) {
            $size /= 1024;
            $index++;
        }

        return round($size, $index === 0 ? 0 : 2) . ' ' . $units[$index];
    }

    public static function seconds(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }

        if ($seconds < 3600) {
            return floor($seconds / 60) . 'm ' . ($seconds % 60) . 's';
        }

        return floor($seconds / 3600) . 'h ' . floor(($seconds % 3600) / 60) . 'm';
    }
}
