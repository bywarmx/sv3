<?php

declare(strict_types=1);

// Objeto de entrada que recibe cada plugin al ejecutarse.
final class PluginRequest
{
    public string $target;
    public array $config;

    public function __construct(string $target, array $config)
    {
        $this->target = $target;
        $this->config = $config;
    }
}

// Resultado normalizado de cualquier plugin, legacy o interno.
final class PluginResult
{
    public string $status;
    public string $message;
    public array $data;

    public function __construct(string $status, string $message, array $data = [])
    {
        $this->status = $status;
        $this->message = $message;
        $this->data = $data;
    }
}

// Compatibilidad minima con helpers que esperaban los plugins viejos.
if (!class_exists('Tools_get')) {
    final class Tools_get
    {
        // Obtiene tamano y nombre usando HEAD/cURL, sin descargar el archivo completo.
        public static function size_name(string $link, string $cookie = ''): array
        {
            $filename = basename((string) parse_url($link, PHP_URL_PATH));
            $filename = self::convert_name($filename !== '' ? $filename : 'download.bin');
            $filesize = -1;

            if (preg_match('#^https?://#i', $link) && function_exists('curl_init')) {
                $ch = curl_init($link);
                curl_setopt_array($ch, [
                    CURLOPT_NOBODY => true,
                    CURLOPT_HEADER => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 5,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 15,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36',
                ]);
                if ($cookie !== '') {
                    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
                }
                $headers = (string) curl_exec($ch);
                $length = (int) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
                $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                curl_close($ch);

                if ($length > 0) {
                    $filesize = $length;
                }
                if (preg_match("/filename\\*?=(?:UTF-8'')?[\"']?([^\"';\\r\\n]+)/i", $headers, $match)) {
                    $filename = self::convert_name(rawurldecode(trim($match[1])));
                } elseif ($effectiveUrl !== '') {
                    $effectiveName = basename((string) parse_url($effectiveUrl, PHP_URL_PATH));
                    if ($effectiveName !== '') {
                        $filename = self::convert_name($effectiveName);
                    }
                }
            }

            return [$filesize, $filename];
        }

        // Limpia nombres de archivo recibidos desde headers o URL.
        public static function convert_name(string $name): string
        {
            $name = trim(rawurldecode($name));
            $name = preg_replace('/[\\r\\n\\t]+/', ' ', $name) ?? $name;
            return $name !== '' ? $name : 'download.bin';
        }

        // Alias compatible con el formato de tamanos del script viejo.
        public static function convertmb($bytes): string
        {
            return BywFormat::bytes((float) $bytes);
        }
    }
}

// Contrato comun para plugins modernos, internos y adaptadores legacy.
interface PluginInterface
{
    public function definition(): PluginDefinition;

    public function execute(PluginRequest $request): PluginResult;
}

// Metadatos detectados o declarados para cada plugin disponible.
final class PluginDefinition
{
    public string $id;
    public string $name;
    public string $legacyFile;
    public string $status;
    public string $category;
    public string $implementation;
    public string $notes;
    public string $summary;
    public string $inputFormat;
    public string $match;
    public string $inputExample;
    public string $output;
    public array $legacyPatterns;
    public array $legacyEndpoints;
    public array $legacyFlow;
    public array $steps;
    public array $curlCalls;
    public array $cutStrCalls;
    public array $postExamples;
    public array $externalUrls;
    public array $riskFlags;

    public function __construct(array $data)
    {
        $this->id = (string) ($data['id'] ?? '');
        $this->name = (string) ($data['name'] ?? $this->id);
        $this->legacyFile = (string) ($data['legacy_file'] ?? '');
        $this->status = (string) ($data['status'] ?? 'ported');
        $this->category = (string) ($data['category'] ?? 'legacy');
        $this->implementation = (string) ($data['implementation'] ?? LegacyPortedPlugin::class);
        $this->notes = (string) ($data['notes'] ?? '');
        $this->summary = (string) ($data['summary'] ?? '');
        $this->match = (string) ($data['match'] ?? ($data['input_format'] ?? ''));
        $this->inputExample = (string) ($data['input_example'] ?? 'url');
        $this->inputFormat = $this->match !== '' ? $this->match : $this->inputExample;
        $this->output = (string) ($data['output'] ?? '');
        $this->legacyPatterns = is_array($data['legacy_patterns'] ?? null) ? $data['legacy_patterns'] : [];
        $this->legacyEndpoints = is_array($data['legacy_endpoints'] ?? null) ? $data['legacy_endpoints'] : [];
        $this->legacyFlow = is_array($data['legacy_flow'] ?? null) ? $data['legacy_flow'] : [];
        $this->steps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
        $this->curlCalls = is_array($data['curl_calls'] ?? null) ? $data['curl_calls'] : $this->steps;
        $this->cutStrCalls = is_array($data['cut_str'] ?? null) ? $data['cut_str'] : [];
        $this->postExamples = is_array($data['post_examples'] ?? null) ? $data['post_examples'] : [];
        $this->externalUrls = is_array($data['external_urls'] ?? null) ? $data['external_urls'] : [];
        $this->riskFlags = is_array($data['review'] ?? null) ? $data['review'] : (is_array($data['risk_flags'] ?? null) ? $data['risk_flags'] : []);
    }

    public function statusLabel(): string
    {
        if ($this->status === 'ready') {
            return 'Listo';
        }

        if ($this->status === 'legacy_original') {
            return 'Legacy original';
        }

        if ($this->status === 'ported') {
            return 'Portado';
        }

        if ($this->status === 'disabled') {
            return 'Deshabilitado';
        }

        return 'Pendiente de revision';
    }
}

// Base comun para plugins que solo necesitan conservar su definicion.
abstract class AbstractPlugin implements PluginInterface
{
    protected PluginDefinition $definition;

    public function __construct(PluginDefinition $definition)
    {
        $this->definition = $definition;
    }

    public function definition(): PluginDefinition
    {
        return $this->definition;
    }
}

// Adaptador que ejecuta archivos PHP legacy dentro del motor nuevo.
final class LegacyPortedPlugin extends AbstractPlugin
{
    private string $UserAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36';
    public array $jobs = [];
    public string $owner = '';
    public string $self = '';
    public string $cookie = '';
    public array $lang = [
        'reportpass' => '<span class="report"> ==► Password required.</span><br>',
    ];
    public array $runtimeConfig = [];

    // Ejecuta el archivo legacy, captura su salida y la traduce a PluginResult.
    public function execute(PluginRequest $request): PluginResult
    {
        $pluginFile = dirname(__DIR__) . '/plugins/' . $this->definition->legacyFile;
        if (!is_file($pluginFile)) {
            return new PluginResult('unknown', 'Plugin not found.', ['target' => $request->target]);
        }

        $url = $request->target;
        $link = '';
        $filename = '';
        $filesize = 0;
        $msize = '';
        $cookie = '';
        $this->runtimeConfig = $request->config;
        $this->jobs = function_exists('load_legacy_jobs') ? load_legacy_jobs($request->config) : [];
        $this->owner = current_user() ?? 'admin';
        $this->self = app_absolute_url('/');
        if (!empty($request->config['proxy'])) {
            $_POST['proxy'] = (string) $request->config['proxy'];
        } else {
            unset($_POST['proxy']);
        }

        ob_start();
        include $pluginFile;
        $output = (string) ob_get_clean();
        if ($output === '' && is_string($link) && $link !== '') {
            $link = html_entity_decode(trim(explode('"', $link, 2)[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $filename = is_string($filename) && $filename !== '' ? $filename : basename((string) parse_url($link, PHP_URL_PATH));
            $filename = trim(explode('"', $filename, 2)[0]);
            $filesize = is_numeric($filesize) ? (int) $filesize : 0;
            $msize = is_string($msize) && $msize !== '' ? $msize : ($filesize > 0 ? BywFormat::bytes($filesize) : '-');
            $job = $this->save_direct_link_job($request->target, $link, $filename, $filesize, $msize);
            $downloadUrl = build_proxy_download_url($this->runtimeConfig, (string) $job['hash'], $filename, true, true);
            $output = "<span class=\"shad\">Live ✅ <a title=\"click here to download\" href=\"" . e($downloadUrl) . "\" style=\"TEXT-DECORATION: none\" target=\"_blank\"><font color=\"#00CC00\">" . e($filename) . "</font> <font color=\"#FF66FF\">(" . e($msize) . ")</font></a></span><br>";
        }
        $status = self::statusFromLegacyOutput($output);
      //return new PluginResult($status, $output !== '' ? $output : 'No plugin response.', ['target' => $request->target]);
        return new PluginResult($status, $output !== '' ? $output : '<span class="list">Dead ❌ '.$url.'</span><span class="report"> ==► No plugin response.</span><br>', ['target' => $request->target]);
    }

    // Metodo esperado por plugins viejos para persistir jobs legacy.
    public function save_jobs(): bool
    {
        if (!function_exists('save_legacy_jobs')) {
            return false;
        }

        save_legacy_jobs($this->runtimeConfig, $this->jobs);
        return true;
    }

    // Compatibilidad con plugins que intentan leer cuentas premium por host.
    public function get_account(string $host): string
    {
        $accounts = $this->runtimeConfig['accounts'] ?? [];
        if (!is_array($accounts) || !array_key_exists($host, $accounts)) {
            return '';
        }

        $account = $accounts[$host];
        if (is_array($account) && isset($account['accounts']) && is_array($account['accounts'])) {
            $account = $account['accounts'];
        }
        if (is_array($account)) {
            $account = array_values(array_filter(array_map('strval', $account), static fn (string $value): bool => trim($value) !== ''));
            return $account ? trim($account[array_rand($account)]) : '';
        }

        return trim((string) $account);
    }

    // Lee cookies persistidas por plugins legacy.
    public function get_cookie(string $host): string
    {
        $cookies = $this->loadLegacyCookies();
        return (string) ($cookies[$host] ?? '');
    }

    // Guarda cookies persistidas por plugins legacy.
    public function save_cookies(string $host, string $cookie): bool
    {
        $cookies = $this->loadLegacyCookies();
        if ($cookie === '') {
            unset($cookies[$host]);
        } else {
            $cookies[$host] = $cookie;
        }

        return $this->saveLegacyCookies($cookies);
    }

    // Guarda enlaces directos generados por plugins legacy para servirlos via ?file=.
    private function save_direct_link_job(string $original, string $link, string $filename, int $filesize, string $msize): array
    {
        $hashKey = md5((string) ($_SERVER['REMOTE_ADDR'] ?? '') . $original);
        $job = [
            'hash' => substr(md5($hashKey), 0, 10),
            'path' => substr(md5((string) random_int(1, PHP_INT_MAX)), 0, 5),
            'filename' => urlencode($filename),
            'size' => $filesize,
            'msize' => $msize,
            'mtime' => time(),
            'speed' => 0,
            'url' => urlencode($original),
            'source_target' => $original,
            'source_plugin' => $this->definition->id,
            'owner' => $this->owner,
            'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'type' => 'direct',
            'directlink' => [
                'url' => urlencode($link),
                'cookies' => $this->cookie,
            ],
        ];
        $this->jobs[$hashKey] = $job;
        $this->save_jobs();
        return $job;
    }

    // Detecta estado basico leyendo el HTML legacy devuelto por el plugin.
    private static function statusFromLegacyOutput(string $output): string
    {
        if (stripos($output, 'Live') !== false) {
            return 'live';
        }
        if (stripos($output, 'Dead') !== false) {
            return 'dead';
        }
        return 'unknown';
    }

    // Helper heredado para extraer texto entre dos marcas.
    public function cut_str(string $str, string $left, string $right): string
    {
        $str = substr(stristr($str, $left) ?: '', strlen($left));
        $leftLen = strlen(stristr($str, $right) ?: '');
        $leftLen = $leftLen ? -$leftLen : strlen($str);
        return substr($str, 0, $leftLen);
    }

    // Extrae cookies Set-Cookie simples desde una respuesta HTTP.
    public function GetCookies(string $content): string
    {
        preg_match_all('/[sS]et-[cC]ookie: (.*);/U', $content, $temp);
        return implode('; ', $temp[1] ?? []);
    }

    // Extrae todas las cookies de cabecera manteniendo formato legacy.
    public function GetAllCookies(string $page): string
    {
        $retCookie = '';
        foreach (explode("\n", $page) as $line) {
            preg_match('/[sS]et-[cC]ookie: (.*)/', $line, $temp);
            if (isset($temp[1])) {
                $cookie = substr($temp[1], 0, stripos($temp[1], ';') ?: strlen($temp[1]));
                $retCookie .= $cookie . ';';
            }
        }
        return $retCookie;
    }

    // Wrapper cURL compatible con las firmas usadas por plugins antiguos.
    public function curl($url, $cookies, $post, $proxy, $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        $ch = @curl_init();
        if (!$ch) {
            return '';
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        $head = [];
        if ($json == 1) {
            $head[] = 'Content-type: application/json';
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        if ($xml == 1) {
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        $head[] = 'Connection: keep-alive';
        $head[] = 'Keep-Alive: 300';
        $head[] = 'Accept-Charset: ISO-8859-1,utf-8;q=0.7,*;q=0.7';
        $head[] = 'Accept-Language: en-us,en;q=0.5';

        if (is_array($h)) {
            $head = array_merge($head, $h);
        }

        if ($cookies) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookies);
        }
        curl_setopt($ch, CURLOPT_USERAGENT, $this->UserAgent);
        curl_setopt($ch, CURLOPT_REFERER, $ref === 0 ? $url : $ref);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $head);
        if ($header == -1) {
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_NOBODY, 1);
        } else {
            curl_setopt($ch, CURLOPT_HEADER, $header);
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        if ($post) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }

        $this->applyLegacyProxy($ch, $proxy);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $page = curl_exec($ch);
        curl_close($ch);
        return $page === false ? '' : $page;
    }

    public function curl_cloud($url, $cookies, $post, $proxy, $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        return $this->curl($url, $cookies, $post, $proxy, $header, $json, $ref, $xml, $h);
    }

    public function curl_by($url, $cookies, $post, $proxy, $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        $ch = @curl_init();
        if (!$ch) {
            return '';
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        $head = [];
        if ($json == 1) {
            $head[] = 'Content-type: application/json';
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        if ($xml == 1) {
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        $head[] = 'Connection: keep-alive';
        $head[] = 'Keep-Alive: 300';
        $head[] = 'Accept-Charset: ISO-8859-1,utf-8;q=0.7,*;q=0.7';
        $head[] = 'Accept-Language: en-us,en;q=0.5';

        if (is_array($h)) {
            $head = array_merge($head, $h);
        }

        if ($cookies) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookies);
        } else {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $this->legacyCookieFile());
            curl_setopt($ch, CURLOPT_COOKIEJAR, $this->legacyCookieFile());
        }
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Mobile Safari/537.36');
        curl_setopt($ch, CURLOPT_REFERER, $ref === 0 ? $url : $ref);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $head);

        if ($header == 1) {
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_NOBODY, 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 0);
        } elseif ($header == -1) {
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_NOBODY, 1);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 0);
        } else {
            curl_setopt($ch, CURLOPT_HEADER, 0);
            curl_setopt($ch, CURLOPT_NOBODY, 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        if ($post) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }

        $this->applyLegacyProxy($ch, $proxy);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

        $page = curl_exec($ch);
        curl_close($ch);
        return $page === false ? '' : $page;
    }

    public function curl_tk($url, $cookies, $post, $proxy, $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        $ch = @curl_init();
        if (!$ch) {
            return '';
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        $head = [];
        if ($json == 1) {
            $head[] = 'Content-type: application/json';
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        if ($xml == 1) {
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        $head[] = 'Connection: keep-alive';
        $head[] = 'Keep-Alive: 300';
        $head[] = 'Accept-Charset: ISO-8859-1,utf-8;q=0.7,*;q=0.7';
        $head[] = 'Accept-Language: en-us,en;q=0.5';

        if (is_array($h)) {
            $head = array_merge($head, $h);
        }
        if ($cookies) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookies);
        } else {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $this->legacyCookieFile());
            curl_setopt($ch, CURLOPT_COOKIEJAR, $this->legacyCookieFile());
        }
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_REFERER, $ref === 0 ? $url : $ref);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $head);
        if ($header == -1) {
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_NOBODY, 1);
        } else {
            curl_setopt($ch, CURLOPT_HEADER, $header);
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        if ($post) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }

        $this->applyLegacyProxy($ch, $proxy);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $page = curl_exec($ch);
        curl_close($ch);
        return $page === false ? '' : $page;
    }

    public function curlx($url, $cookies, $post, $proxy, $header = 1)
    {
        $ch = @curl_init();
        if (!$ch) {
            return '';
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HEADER, 0);
        curl_setopt($ch, CURLOPT_NOBODY, 0);
        curl_setopt($ch, CURLOPT_USERAGENT, $this->UserAgent);
        if ($header == -1) {
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_NOBODY, 1);
        } else {
            curl_setopt($ch, CURLOPT_HEADER, $header);
        }

        $this->applyLegacyProxy($ch, $proxy);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        if ($cookies) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookies);
        } else {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $this->legacyCookieFile());
            curl_setopt($ch, CURLOPT_COOKIEJAR, $this->legacyCookieFile());
        }
        if ($post) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }

        $page = curl_exec($ch);
        curl_close($ch);
        return $page === false ? '' : $page;
    }

    // Variante de cURL usada por algunos plugins con headers personalizados.
    public function curl_proxy($url, $cookies, $post, $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        $ch = curl_init();
        if (!$ch) {
            return '';
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HEADER, $header == 1 ? 1 : 0);
        if (empty($post) || $post === 0) {
            curl_setopt($ch, CURLOPT_HTTPGET, 1);
        } else {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }

        $headers = [];
        if ($json == 1) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($xml == 1) {
            $headers[] = 'Content-Type: application/xml';
        }
        if (!empty($cookies)) {
            $headers[] = 'Cookie: ' . $cookies;
        }
        if ($ref == 1) {
            $headers[] = 'Referer: ' . $url;
        }
        $headers[] = 'Accept: application/json, text/plain, */*';
        $headers[] = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36';
        if (is_array($h)) {
            $headers = array_merge($headers, $h);
        } elseif (!empty($h)) {
            $headers[] = $h;
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $page = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        return $error ? 'Error cURL: ' . $error : ($page === false ? '' : $page);
    }

    // Variante cURL usada por plugins como youtube_com.php con soporte de redirecciones y cabeceras personalizadas.
    public function curl_codex($url, $cookies = '', $post = null, $proxy = '', $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        $ch = @curl_init();
        if (!$ch) {
            return '';
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        $head = [];
        if ($json == 1) {
            $head[] = 'Content-Type: application/json';
        }
        if ($xml == 1) {
            $head[] = 'X-Requested-With: XMLHttpRequest';
        }
        $userAgent = $this->UserAgent;
        if (is_array($h)) {
            foreach ($h as $hdr) {
                if (stripos((string) $hdr, 'User-Agent:') === 0) {
                    $userAgent = trim(substr((string) $hdr, 11));
                } else {
                    $head[] = $hdr;
                }
            }
        }
        if ($cookies) {
            $cleanCookie = trim((string) preg_replace('/[\r\n].*$/s', '', (string) $cookies));
            if ($cleanCookie !== '') {
                curl_setopt($ch, CURLOPT_COOKIE, $cleanCookie);
            }
        }
        curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
        if ($ref && is_string($ref)) {
            curl_setopt($ch, CURLOPT_REFERER, $ref);
        } elseif ($ref === 0) {
            curl_setopt($ch, CURLOPT_REFERER, $url);
        }
        if ($head) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $head);
        }
        if ($header == -1) {
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_NOBODY, 1);
        } else {
            curl_setopt($ch, CURLOPT_HEADER, $header ? 1 : 0);
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        if ($post !== null && $post !== '' && $post !== false) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $effectiveProxy = $proxy ?: ($_POST['proxy'] ?? '');
        $this->applyLegacyProxy($ch, $effectiveProxy);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);

        $page = curl_exec($ch);
        curl_close($ch);
        return $page === false ? '' : $page;
    }

    public function curl_bw($url, $cookies, $post, $proxy, $header = 1, $json = 0, $ref = 0, $xml = 0, $h = null)
    {
        return $this->curl($url, $cookies, $post, $proxy, $header, $json, $ref, $xml, $h);
    }

    // Imprime y devuelve un mensaje de error en formato Dead compatible con los plugins legacy.
    public function report($url, $reason = 'Error'): string
    {
        $msg = '<span class="list">Dead ❌ ' . e((string) $url) . '</span><span class="report"> ==► ' . e((string) $reason) . '</span><br>';
        echo $msg;
        return $msg;
    }

    // Limpia el archivo temporal de cookies cURL.
    public function delcook(): void
    {
        $file = $this->legacyCookieFile();
        if (is_file($file)) {
            @unlink($file);
        }
    }

    // Valida un IMEI de 15 digitos mediante algoritmo de Luhn.
    public function validate_imei($imei): bool
    {
        $imei = preg_replace('/\D+/', '', (string) $imei) ?? '';
        if (strlen($imei) !== 15) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 15; $i++) {
            $digit = (int) $imei[$i];
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }
        return ($sum % 10) === 0;
    }

    // Aplica proxy HTTP/HTTPS/SOCKS4/SOCKS5 legacy, incluyendo usuario/password si viene con separador | o @.
    private function applyLegacyProxy($ch, $proxy): void
    {
        if (!$proxy) {
            return;
        }

        $raw = trim((string) $proxy);
        if ($raw === '') {
            return;
        }

        $proxyType = CURLPROXY_HTTP;
        if (preg_match('#^(socks5h?|socks4a?|https?)://(.+)$#i', $raw, $m)) {
            $scheme = strtolower($m[1]);
            $raw = $m[2];
            if ($scheme === 'socks5') {
                $proxyType = CURLPROXY_SOCKS5;
            } elseif ($scheme === 'socks5h') {
                $proxyType = defined('CURLPROXY_SOCKS5_HOSTNAME') ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_SOCKS5;
            } elseif ($scheme === 'socks4') {
                $proxyType = CURLPROXY_SOCKS4;
            } elseif ($scheme === 'socks4a') {
                $proxyType = defined('CURLPROXY_SOCKS4A') ? CURLPROXY_SOCKS4A : CURLPROXY_SOCKS4;
            }
        }

        $auth = '';
        $ip = $raw;

        if (strpos($raw, '|') !== false) {
            [$ip, $auth] = explode('|', $raw, 2);
        } elseif (strpos($raw, '@') !== false) {
            [$auth, $ip] = explode('@', $raw, 2);
        } else {
            $parts = explode(':', $raw);
            if (count($parts) === 4) {
                $ip = $parts[0] . ':' . $parts[1];
                $auth = $parts[2] . ':' . $parts[3];
            }
        }

        if ($auth !== '') {
            curl_setopt($ch, CURLOPT_HTTPPROXYTUNNEL, 1);
            curl_setopt($ch, CURLOPT_PROXYUSERPWD, trim($auth));
        }

        curl_setopt($ch, CURLOPT_PROXYTYPE, $proxyType);
        curl_setopt($ch, CURLOPT_PROXY, trim($ip));
    }

    // Archivo local donde cURL puede guardar cookies entre llamadas legacy.
    private function legacyCookieFile(): string
    {
        $dir = dirname(__DIR__) . '/storage';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir . '/cookie.txt';
    }

    private function legacyCookieStoreFile(): string
    {
        $dir = dirname(__DIR__) . '/storage';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir . '/plugin_cookies.json';
    }

    private function loadLegacyCookies(): array
    {
        $file = $this->legacyCookieStoreFile();
        if (!is_file($file)) {
            return [];
        }

        $content = file_get_contents($file);
        if ($content === false || trim($content) === '') {
            return [];
        }

        $cookies = json_decode($content, true);
        return is_array($cookies) ? $cookies : [];
    }

    private function saveLegacyCookies(array $cookies): bool
    {
        $file = $this->legacyCookieStoreFile();
        $json = json_encode($cookies, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        return file_put_contents($file, $json . PHP_EOL, LOCK_EX) !== false;
    }
}

// Plugin placeholder para archivos deshabilitados.
final class DisabledPlugin extends AbstractPlugin
{
    public function execute(PluginRequest $request): PluginResult
    {
        return new PluginResult('disabled', 'Plugin disabled.', ['plugin' => $this->definition->id]);
    }
}

// Plugin interno para URLs directas sin plugin especifico.
final class DirectLinkPlugin extends AbstractPlugin
{
    public function execute(PluginRequest $request): PluginResult
    {
        $target = trim($request->target);
        if (!preg_match('#^https?://#i', $target)) {
            return new PluginResult('dead', '<span class="list">Dead ❌ ' . e($target) . '</span><span class="report"> ==► Unsupported link.</span><br>');
        }

        [$filesize, $filename] = Tools_get::size_name($target, '');
        $filesize = is_numeric($filesize) ? (int) $filesize : -1;
        $filename = is_string($filename) && trim($filename) !== '' ? trim($filename) : basename((string) parse_url($target, PHP_URL_PATH));

        if ($filesize <= 0) {
            return new PluginResult('dead', '<span class="list">Dead ❌ ' . e($target) . '</span><span class="report"> ==► Unsupported link or file size unavailable.</span><br>');
        }

        $jobs = function_exists('load_legacy_jobs') ? load_legacy_jobs($request->config) : [];
        $hashKey = md5((string) ($_SERVER['REMOTE_ADDR'] ?? '') . $target);
        $job = [
            'hash' => substr(md5($hashKey), 0, 10),
            'path' => substr(md5((string) random_int(1, PHP_INT_MAX)), 0, 5),
            'filename' => urlencode($filename),
            'size' => $filesize,
            'msize' => BywFormat::bytes($filesize),
            'mtime' => time(),
            'speed' => 0,
            'url' => urlencode($target),
            'source_target' => $target,
            'source_plugin' => $this->definition->id,
            'owner' => current_user() ?? 'admin',
            'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'type' => 'direct',
            'directlink' => [
                'url' => urlencode($target),
                'cookies' => '',
            ],
        ];
        $jobs[$hashKey] = $job;
        if (function_exists('save_legacy_jobs')) {
            save_legacy_jobs($request->config, $jobs);
        }

        $downloadUrl = build_proxy_download_url($request->config, (string) $job['hash'], $filename, true, true);
        $message = '<span class="shad">Live ✅ <a title="click here to download" href="' . e($downloadUrl) . '" style="TEXT-DECORATION: none" target="_blank"><font color="#00CC00">' . e($filename) . '</font> <font color="#FF66FF">(' . e((string) $job['msize']) . ')</font></a></span><br>';

        return new PluginResult('live', $message, ['target' => $target, 'hash' => $job['hash']]);
    }
}

// Registro central: escanea plugins, detecta matches y crea instancias.
final class PluginRegistry
{
    /** @var array<string, PluginDefinition> */
    private array $definitions = [];

    // Construye el registro leyendo todos los PHP de plugins/ y agregando internos.
    public static function fromConfig(array $config): self
    {
        $registry = new self();
        $pluginsDir = dirname(__DIR__) . '/plugins';
        $cacheDir = rtrim((string) ($config['storage_path'] ?? (dirname(__DIR__) . '/storage')), '/') . '/cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $cacheFile = $cacheDir . '/plugins_manifest.json';

        $pluginFiles = glob($pluginsDir . '/*.php') ?: [];
        $signatureParts = [];
        foreach ($pluginFiles as $pf) {
            $signatureParts[] = basename($pf) . ':' . (@filemtime($pf) ?: 0) . ':' . (@filesize($pf) ?: 0);
        }
        $signature = hash('sha256', implode('|', $signatureParts));

        $cachedData = null;
        if (is_file($cacheFile)) {
            $rawCache = @file_get_contents($cacheFile);
            if ($rawCache !== false) {
                $decoded = json_decode($rawCache, true);
                if (is_array($decoded) && ($decoded['signature'] ?? '') === $signature && is_array($decoded['plugins'] ?? null)) {
                    $cachedData = $decoded['plugins'];
                }
            }
        }

        if ($cachedData !== null) {
            foreach ($cachedData as $pluginData) {
                if (is_array($pluginData)) {
                    $registry->register(new PluginDefinition($pluginData));
                }
            }
        } else {
            $toCache = [];
            foreach ($pluginFiles as $pluginFile) {
                $def = self::definitionFromFile($pluginFile);
                $registry->register($def);
                $toCache[] = [
                    'id' => $def->id,
                    'name' => $def->name,
                    'legacy_file' => $def->legacyFile,
                    'status' => $def->status,
                    'category' => $def->category,
                    'implementation' => $def->implementation,
                    'notes' => $def->notes,
                    'summary' => $def->summary,
                    'match' => $def->match,
                    'input_example' => $def->inputExample,
                    'output' => $def->output,
                    'legacy_patterns' => $def->legacyPatterns,
                    'legacy_endpoints' => $def->legacyEndpoints,
                    'legacy_flow' => $def->legacyFlow,
                    'steps' => $def->steps,
                    'curl_calls' => $def->curlCalls,
                    'cut_str' => $def->cutStrCalls,
                    'post_examples' => $def->postExamples,
                    'external_urls' => $def->externalUrls,
                    'review' => $def->riskFlags,
                ];
            }
            $tmpCache = $cacheFile . '.tmp.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmpCache, json_encode(['signature' => $signature, 'plugins' => $toCache], JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
                @chmod($tmpCache, 0664);
                @rename($tmpCache, $cacheFile);
            }
        }

        $registry->register(new PluginDefinition([
            'id' => 'direct_link',
            'name' => 'direct_link',
            'legacy_file' => '',
            'status' => 'legacy_original',
            'category' => 'internal',
            'implementation' => DirectLinkPlugin::class,
            'match' => 'https://...',
            'input_example' => 'https://example.com/file.zip',
            'summary' => 'Direct HTTP/HTTPS file proxy when Content-Length is available.',
            'output' => 'Live with proxy file link when the file size can be detected.',
        ]));

        return $registry;
    }

    // Extrae metadatos utiles desde un archivo legacy sin modificarlo.
    private static function definitionFromFile(string $pluginFile): PluginDefinition
    {
        $id = basename($pluginFile, '.php');
        $source = (string) file_get_contents($pluginFile);
        $patterns = self::extractPregPatterns($source);
        $curlCalls = self::extractCurlCalls($source);
        $cutStrCalls = self::extractCutStrCalls($source);
        $externalUrls = self::extractUrls($source);
        $review = self::extractReviewFlags($source);
        $match = $patterns[0] ?? '';

        return new PluginDefinition([
            'id' => $id,
            'name' => $id,
            'legacy_file' => basename($pluginFile),
            'status' => $id === 'hosts' ? 'disabled' : 'legacy_original',
            'category' => 'legacy',
            'implementation' => LegacyPortedPlugin::class,
            'match' => $match,
            'legacy_patterns' => $patterns,
            'input_example' => self::inputExample($id, $source, $match),
            'summary' => self::summary($id, $externalUrls),
            'curl_calls' => $curlCalls,
            'cut_str' => $cutStrCalls,
            'external_urls' => $externalUrls,
            'output' => self::outputSummary($source),
            'review' => $review,
            'notes' => 'Original file preserved without modifications. The new system only scans it to display its flow.',
        ]);
    }

    // Extrae patrones preg_match para mostrar y detectar entradas.
    private static function extractPregPatterns(string $source): array
    {
        $patterns = [];
        foreach (["/preg_match\\s*\\(\\s*(['\\\"])(.*?)\\1/s", "/preg_match\\s*\\(\\s*([#~`%])(.*?)\\1/s"] as $regex) {
            if (preg_match_all($regex, $source, $matches)) {
                foreach ($matches[2] as $pattern) {
                    if (strlen($pattern) <= 160 && !in_array($pattern, $patterns, true)) {
                        $patterns[] = $pattern;
                    }
                    if (count($patterns) >= 4) {
                        return $patterns;
                    }
                }
            }
        }

        return $patterns;
    }

    // Lee llamadas cURL del plugin para documentar su flujo.
    private static function extractCurlCalls(string $source): array
    {
        $calls = [];
        $vars = self::extractStringVars($source);
        $regex = "/(?:\\\$this->)?(curl(?:_[A-Za-z0-9]+)*|curl_custom_[A-Za-z0-9_]+)\\s*\\((.*?)\\)/s";
        if (!preg_match_all($regex, $source, $matches, PREG_SET_ORDER)) {
            return $calls;
        }

        $skip = ['curl_setopt', 'curl_exec', 'curl_close', 'curl_error', 'curl_init', 'curl_getinfo'];
        foreach ($matches as $match) {
            $fn = $match[1];
            if (in_array($fn, $skip, true)) {
                continue;
            }

            $args = self::splitArgs($match[2]);
            if (!$args) {
                continue;
            }

            $calls[] = [
                'fn' => $fn,
                'url' => self::resolveExpr($args[0], $vars),
                'cookie' => self::short($args[1] ?? ''),
                'post' => self::short($args[2] ?? '', 360),
                'proxy' => self::short($args[3] ?? ''),
                'header' => self::short($args[4] ?? ''),
            ];

            if (count($calls) >= 8) {
                break;
            }
        }

        return $calls;
    }

    // Lee usos de cut_str para identificar extracciones de HTML.
    private static function extractCutStrCalls(string $source): array
    {
        $calls = [];
        if (!preg_match_all("/(?:\\\$this->)?cut_str\\s*\\((.*?)\\)/s", $source, $matches)) {
            return $calls;
        }

        foreach ($matches[1] as $argsText) {
            $args = self::splitArgs($argsText);
            if (count($args) < 3) {
                continue;
            }

            $calls[] = [
                'source' => self::short($args[0]),
                'left' => self::short($args[1]),
                'right' => self::short($args[2]),
            ];

            if (count($calls) >= 8) {
                break;
            }
        }

        return $calls;
    }

    // Lista URLs externas codificadas en el plugin.
    private static function extractUrls(string $source): array
    {
        preg_match_all("/https?:\\/\\/[^'\"\\s)<>]+/", $source, $matches);
        $urls = [];
        foreach ($matches[0] as $url) {
            $url = rtrim($url, '.,;');
            if (strpbrk($url, '\\()[]$') !== false) {
                continue;
            }
            if (!in_array($url, $urls, true)) {
                $urls[] = $url;
            }
            if (count($urls) >= 6) {
                break;
            }
        }

        return $urls;
    }

    // Marca riesgos o comportamientos importantes del codigo legacy.
    private static function extractReviewFlags(string $source): array
    {
        $flags = [];
        if (preg_match('/CURLOPT_SSL_VERIFY(?:HOST|PEER)\\s*,\\s*(?:0|false|FALSE)/', $source)) {
            $flags[] = 'revisar_tls';
        }
        if (preg_match('/\\$proxy|CURLOPT_PROXY|\\$_POST\\[[\'"]proxy[\'"]\\]/', $source)) {
            $flags[] = 'usa_proxy';
        }
        if (preg_match('/RFC|rfc|BIM011108DJ5|SRB190906PB1/', $source)) {
            $flags[] = 'datos_fiscales_en_codigo';
        }
        if (preg_match('/cookie\\s*=|CURLOPT_COOKIE|SAPISID|SIDCC|c_user=/', $source)) {
            $flags[] = 'maneja_cookies';
        }
        if (preg_match('/die\\s*\\(/', $source)) {
            $flags[] = 'salida_html_legacy';
        }

        return $flags;
    }

    // Extrae variables string simples para resolver algunas llamadas cURL.
    private static function extractStringVars(string $source): array
    {
        preg_match_all('/\\$([A-Za-z_][A-Za-z0-9_]*)\\s*=\\s*([\'"])(.*?)\\2\\s*;/s', $source, $matches, PREG_SET_ORDER);
        $vars = [];
        foreach ($matches as $match) {
            $vars['$' . $match[1]] = $match[3];
        }

        return $vars;
    }

    // Divide argumentos PHP simples respetando comillas y parentesis.
    private static function splitArgs(string $argsText): array
    {
        $args = [];
        $current = '';
        $quote = null;
        $escape = false;
        $depth = 0;

        foreach (str_split($argsText) as $char) {
            if ($quote !== null) {
                $current .= $char;
                if ($escape) {
                    $escape = false;
                } elseif ($char === '\\') {
                    $escape = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
                $current .= $char;
                continue;
            }

            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth = max(0, $depth - 1);
            } elseif ($char === ',' && $depth === 0) {
                $args[] = trim($current);
                $current = '';
                continue;
            }

            $current .= $char;
        }

        if (trim($current) !== '') {
            $args[] = trim($current);
        }

        return $args;
    }

    // Resuelve expresiones simples para mostrar URLs mas legibles.
    private static function resolveExpr(string $expr, array $vars): string
    {
        $expr = self::short($expr);
        if (isset($vars[$expr])) {
            return $vars[$expr];
        }
        if (preg_match('/[\'"](https?:\\/\\/[^\'"]+)[\'"]/', $expr, $match)) {
            return $match[1];
        }

        return $expr;
    }

    // Genera un ejemplo de entrada para el panel de plugins.
    private static function inputExample(string $id, string $source, string $match): string
    {
        preg_match_all('/\\$([A-Za-z_][A-Za-z0-9_]*)\\s*=\\s*\\$separar\\[(\\d+)\\]/', $source, $matches, PREG_SET_ORDER);
        $parts = [];
        foreach ($matches as $matchItem) {
            $index = (int) $matchItem[2];
            if ($index > 0) {
                $parts[$index] = $matchItem[1];
            }
        }
        ksort($parts);
        if ($parts) {
            return $id . '|' . implode('|', $parts);
        }

        return strpos($match, 'http') !== false ? 'https://...' : 'url';
    }

    // Resumen corto de lo que parece hacer el plugin.
    private static function summary(string $id, array $urls): string
    {
        if ($urls) {
            $host = parse_url($urls[0], PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                return 'Original plugin for ' . $host . '.';
            }
        }

        return 'Original plugin preserved from hosts/' . $id . '.php.';
    }

    // Describe el tipo de salida esperada del plugin legacy.
    private static function outputSummary(string $source): string
    {
        if (strpos($source, 'Live') !== false || strpos($source, '✅') !== false) {
            return 'Live/Dead con detalle del ticket.';
        }
        if (strpos($source, '$link') !== false) {
            return 'Link directo, nombre y tamano cuando aplique.';
        }

        return 'Original flow result.';
    }

    // Compacta texto largo para vistas de administracion.
    private static function short(string $value, int $limit = 220): string
    {
        $value = preg_replace('/\\s+/', ' ', trim($value)) ?? '';
        return strlen($value) > $limit ? substr($value, 0, $limit - 3) . '...' : $value;
    }

    // Registra una definicion por ID.
    public function register(PluginDefinition $plugin): void
    {
        if ($plugin->id !== '') {
            $this->definitions[$plugin->id] = $plugin;
        }
    }

    // Indica si existe un plugin por ID.
    public function has(string $id): bool
    {
        return isset($this->definitions[$id]);
    }

    // Devuelve metadatos de un plugin.
    public function get(string $id): ?PluginDefinition
    {
        return $this->definitions[$id] ?? null;
    }

    // Detecta el plugin correcto por prefijo, dominio, patrones o direct_link.
    public function detect(string $target): ?PluginDefinition
    {
        $prefixedId = plugin_id_from_target_line($target);
        if ($prefixedId !== '') {
            return $this->definitions[$prefixedId] ?? null;
        }

        foreach (self::hostCandidates($target) as $candidate) {
            if (isset($this->definitions[$candidate])) {
                return $this->definitions[$candidate];
            }
        }

        foreach ($this->definitions as $definition) {
            if ($definition->id === 'direct_link') {
                continue;
            }
            foreach ($definition->legacyPatterns as $pattern) {
                if (self::legacyPatternMatches($pattern, $target, preg_match('#^https?://#i', trim($target)) === 1)) {
                    return $definition;
                }
            }
        }

        if (preg_match('#^https?://#i', trim($target)) && isset($this->definitions['direct_link'])) {
            return $this->definitions['direct_link'];
        }

        return null;
    }

    // Convierte dominios en posibles IDs de plugin, ej. mediafire.com -> mediafire_com.
    private static function hostCandidates(string $target): array
    {
        $host = strtolower((string) parse_url($target, PHP_URL_HOST));
        if ($host === '') {
            return [];
        }

        $host = preg_replace('/^www\\./', '', $host) ?? $host;
        $parts = array_values(array_filter(explode('.', $host), static fn (string $part): bool => $part !== ''));
        $hosts = [$host];
        if (count($parts) >= 2) {
            $hosts[] = implode('.', array_slice($parts, -2));
        }

        $candidates = [];
        foreach ($hosts as $item) {
            $candidate = preg_replace('/[^a-z0-9]+/', '_', $item) ?? '';
            $candidate = trim($candidate, '_');
            if ($candidate !== '' && !in_array($candidate, $candidates, true)) {
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    // Evalua patrones legacy evitando matches genericos que rompen URLs directas.
    private static function legacyPatternMatches(string $pattern, string $target, bool $targetIsUrl = false): bool
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return false;
        }
        if ($targetIsUrl && !self::patternLooksUrlSpecific($pattern)) {
            return false;
        }

        if (@preg_match($pattern, '') !== false) {
            if (@preg_match($pattern, '') === 1) {
                return false;
            }
            return @preg_match($pattern, $target) === 1;
        }

        $body = str_replace('#', '\\#', $pattern);
        if (@preg_match('#' . $body . '#i', '') === 1) {
            return false;
        }
        return @preg_match('#' . $body . '#i', $target) === 1;
    }

    // Para URLs, solo permite patrones que realmente mencionan un dominio.
    private static function patternLooksUrlSpecific(string $pattern): bool
    {
        if (stripos($pattern, 'http') === false && strpos($pattern, '\\.') === false && strpos($pattern, '.') === false) {
            return false;
        }

        return preg_match('/[a-z0-9_-]+\\\\?\\.[a-z]{2,}/i', $pattern) === 1;
    }

    // Crea la instancia ejecutable del plugin.
    public function make(string $id): ?PluginInterface
    {
        $definition = $this->get($id);
        if ($definition === null) {
            return null;
        }

        if ($definition->status === 'disabled') {
            return new DisabledPlugin($definition);
        }

        $class = $definition->implementation;
        if (!class_exists($class) || !is_subclass_of($class, PluginInterface::class)) {
            $class = LegacyPortedPlugin::class;
        }

        return new $class($definition);
    }

    // Ejecuta un plugin por ID y devuelve resultado normalizado.
    public function execute(string $id, PluginRequest $request): PluginResult
    {
        $plugin = $this->make($id);
        if ($plugin === null) {
            return new PluginResult('error', 'Plugin not found.', ['plugin' => $id]);
        }

        return $plugin->execute($request);
    }

    // Ejecuta debrid en modo forzado cuando esta activo; si no, usa fallback legacy.
    public function executeWithDebridFallback(string $id, PluginRequest $request): PluginResult
    {
        $debridPlugin = trim((string) ($request->config['debrid_plugin'] ?? ''));
        if (!empty($request->config['debrid']) && $debridPlugin !== '' && $this->has($debridPlugin)) {
            return $this->execute($debridPlugin, $request);
        }

        $result = $this->execute($id, $request);
        return $result;
    }

    /** @return PluginDefinition[] */
    // Lista todos los plugins ordenados por nombre.
    public function all(): array
    {
        $plugins = array_values($this->definitions);
        usort($plugins, static fn (PluginDefinition $a, PluginDefinition $b): int => strcmp($a->name, $b->name));
        return $plugins;
    }
}
