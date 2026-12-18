<?php

declare(strict_types=1);

namespace BetterTinker\Http;

use BetterTinker\Engine\CodeTransformer;
use BetterTinker\Engine\DockerRunner;
use BetterTinker\Engine\Introspector;
use BetterTinker\Engine\LocalRunner;
use BetterTinker\Engine\PayloadGenerator;
use BetterTinker\Support\Cache;
use BetterTinker\Support\EnvFinder;
use BetterTinker\Support\Storage;

final class ApiController
{
    /** @var array<string, mixed> */
    private array $config;
    private Storage $storage;
    private LocalRunner $localRunner;
    private DockerRunner $dockerRunner;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->config = $config;
        $this->storage = new Storage(
            (string) $config['storage_dir'],
            (int) ($config['max_history_items'] ?? 100)
        );
        // Keep cache entries in their own subdirectory: this directory is
        // pruned opportunistically, and it must never contain user state.
        Cache::useDirectory(rtrim((string) $config['storage_dir'], '/') . '/cache');
        $timeout = (int) ($config['default_timeout_seconds'] ?? 30);
        $this->localRunner = new LocalRunner($timeout);
        $this->dockerRunner = new DockerRunner($timeout);
    }

    public function handle(string $method, string $uriPath): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        try {
            if ($method !== 'GET' && !$this->isAuthorizedRequest()) {
                http_response_code(403);
                echo json_encode([
                    'ok' => false,
                    'error' => 'Forbidden: cross-origin or missing X-Better-Tinker header.',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                return;
            }

            try {
                $body = $this->readJsonBody();
            } catch (\JsonException $e) {
                $this->sendJson([
                    'ok' => false,
                    'error' => 'Invalid JSON request body: ' . $e->getMessage(),
                ], 400);
                return;
            }

            $refresh = filter_var($_GET['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $response = match (true) {
                $method === 'GET' && $uriPath === '/api/status' => $this->status($refresh),
                $method === 'GET' && $uriPath === '/api/symbols' => $this->symbols(),
                $method === 'GET' && $uriPath === '/api/containers' => $this->containers($refresh),
                $method === 'POST' && $uriPath === '/api/fs/browse' => $this->browseFilesystem($body),
                $method === 'POST' && $uriPath === '/api/introspect' => $this->introspect($body),
                $method === 'POST' && $uriPath === '/api/execute' => $this->execute($body),
                $method === 'POST' && $uriPath === '/api/cancel' => $this->cancelRun($body),
                $method === 'POST' && $uriPath === '/api/state' => $this->saveState($body),
                default => $this->notFound($uriPath),
            };

            // The symbol table only changes with the PHP version: allow clients
            // to revalidate it instead of re-downloading ~200KB on every load.
            if ($method === 'GET' && $uriPath === '/api/symbols') {
                $etag = 'W/"' . md5((string) json_encode($response)) . '"';
                header('Cache-Control: private, max-age=86400');
                header('ETag: ' . $etag);
                if (\BetterTinker\Support\Http::etagMatches((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $etag)) {
                    http_response_code(304);
                    return;
                }
            }

            $this->sendJson($response);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'ok' => false,
                'error' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function status(bool $fresh = false): array
    {
        $phpBinaries = EnvFinder::findPhpBinaries($fresh);
        $dockerAvailable = $this->dockerRunner->isAvailable($fresh);
        $containers = $dockerAvailable ? $this->dockerRunner->listContainers($fresh) : [];
        $state = $this->storage->load();

        $defaultPath = (string) ($this->config['default_project_path'] ?? '');
        if ($defaultPath === '' && is_dir('/workspace') && is_file('/workspace/artisan')) {
            $defaultPath = '/workspace';
        }

        if (empty($state['preferences']['projectPath']) && $defaultPath !== '' && is_dir($defaultPath)) {
            $state['preferences']['projectPath'] = $defaultPath;
            $state['preferences']['driver'] = 'local';
            $state = $this->storage->save(['preferences' => $state['preferences']]);
        }

        $defaultContainer = (string) ($this->config['default_docker_container'] ?? '');
        if (empty($state['preferences']['dockerContainer']) && $defaultContainer !== '') {
            $state['preferences']['dockerContainer'] = $defaultContainer;
            $state['preferences']['driver'] = 'docker';
            $state = $this->storage->save(['preferences' => $state['preferences']]);
        }

        return [
            'ok' => true,
            'app' => [
                'name' => $this->config['app_name'] ?? 'Better Tinker',
                'version' => $this->config['version'] ?? '1.0.0',
                'server_php' => PHP_VERSION,
                'running_in_docker' => is_file('/.dockerenv'),
            ],
            'php_binaries' => $phpBinaries,
            'docker' => [
                'available' => $dockerAvailable,
                'containers' => $containers,
            ],
            'state' => $state,
        ];
    }

    /**
     * IntelliSense symbol tables served lazily (they are ~200KB and rarely change).
     *
     * @return array<string, mixed>
     */
    private function symbols(): array
    {
        return [
            'ok' => true,
            'php_symbols' => $this->getPhpBuiltinSymbols(),
        ];
    }

    /**
     * Reflect built-in PHP functions, classes, and core constants for IntelliSense.
     * Cached per PHP version in storage/.
     *
     * @return array{functions: array<int, array<string, mixed>>, classes: array<int, string>, constants: array<int, string>}
     */
    private function getPhpBuiltinSymbols(): array
    {
        $cacheFile = rtrim((string) $this->config['storage_dir'], '/') . '/php_symbols_' . PHP_VERSION . '.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['functions'])) {
                return $cached;
            }
        }

        $functions = [];
        $defined = get_defined_functions()['internal'] ?? [];
        sort($defined);

        foreach ($defined as $fnName) {
            if (str_starts_with($fnName, '__')) {
                continue;
            }
            try {
                $ref = new \ReflectionFunction($fnName);
                if ($ref->isDeprecated()) {
                    continue;
                }
                $params = [];
                foreach ($ref->getParameters() as $p) {
                    $part = '';
                    if ($p->hasType()) {
                        $part .= (string) $p->getType() . ' ';
                    }
                    $part .= ($p->isVariadic() ? '...$' : '$') . $p->getName();
                    if ($p->isOptional() && $p->isDefaultValueAvailable()) {
                        $part .= ' = ...';
                    }
                    $params[] = $part;
                }
                $ret = $ref->hasReturnType() ? (': ' . (string) $ref->getReturnType()) : '';
                $functions[] = [
                    'name' => $fnName,
                    'sig' => '(' . implode(', ', $params) . ')' . $ret,
                    'hasParams' => count($params) > 0,
                ];
            } catch (\Throwable $e) {
                $functions[] = [
                    'name' => $fnName,
                    'sig' => '()',
                    'hasParams' => true,
                ];
            }
        }

        $classes = [];
        foreach (get_declared_classes() as $cls) {
            if (str_contains($cls, '\\') || str_starts_with($cls, 'BetterTinker')) {
                continue;
            }
            try {
                $rc = new \ReflectionClass($cls);
                if ($rc->isInternal()) {
                    $classes[] = $cls;
                }
            } catch (\Throwable $e) {
            }
        }
        sort($classes);

        $constants = [];
        $allConsts = get_defined_constants(false);
        foreach ($allConsts as $cName => $_val) {
            if (preg_match('/^(PHP_|JSON_|PREG_|SORT_|CASE_|DATE_|STR_|ARRAY_|FILTER_|PASSWORD_|HASH_)/', $cName)) {
                $constants[] = $cName;
            }
        }
        sort($constants);

        $payload = [
            'functions' => $functions,
            'classes' => $classes,
            'constants' => array_slice($constants, 0, 250),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            $cacheDir = dirname($cacheFile);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            $tmpFile = $cacheFile . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
            if (@file_put_contents($tmpFile, $json, LOCK_EX) !== strlen($json) || !@rename($tmpFile, $cacheFile)) {
                @unlink($tmpFile);
            }
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function containers(bool $fresh = false): array
    {
        $available = $this->dockerRunner->isAvailable($fresh);
        return [
            'ok' => true,
            'available' => $available,
            'containers' => $available ? $this->dockerRunner->listContainers($fresh) : [],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function browseFilesystem(array $body): array
    {
        $requested = trim((string) ($body['path'] ?? ''));
        if ($requested === '') {
            $defaultPath = (string) ($this->config['default_project_path'] ?? '');
            if ($defaultPath !== '' && is_dir($defaultPath)) {
                $requested = $defaultPath;
            } elseif (is_dir('/workspace')) {
                $requested = '/workspace';
            } else {
                $requested = dirname(__DIR__, 3);
                if (!is_dir($requested)) {
                    $requested = getenv('HOME') ?: (getcwd() ?: '/');
                }
            }
        }

        if ($requested === '~') {
            $requested = getenv('HOME') ?: '/';
        } elseif (str_starts_with($requested, '~/')) {
            $requested = (getenv('HOME') ?: '') . substr($requested, 1);
        }

        $real = @realpath($requested);
        $current = ($real !== false && is_dir($real)) ? $real : $requested;

        if (!@is_dir($current) || !@is_readable($current)) {
            return [
                'ok' => false,
                'error' => 'Directory does not exist or is not readable: ' . $requested,
                'current' => $requested,
                'parent' => dirname($requested),
                'is_laravel' => false,
                'directories' => [],
            ];
        }

        $entries = @scandir($current) ?: [];
        $dirs = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $full = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $entry;
            if (!@is_dir($full)) {
                continue;
            }
            $isLaravel = @is_file($full . '/artisan') && @is_file($full . '/composer.json');
            $hasComposer = @is_file($full . '/composer.json');
            $dirs[] = [
                'name' => $entry,
                'path' => $full,
                'is_laravel' => $isLaravel,
                'has_composer' => $hasComposer,
            ];
        }

        usort($dirs, static function (array $a, array $b): int {
            if ($a['is_laravel'] !== $b['is_laravel']) {
                return $b['is_laravel'] <=> $a['is_laravel'];
            }
            return strcasecmp($a['name'], $b['name']);
        });

        $currentIsLaravel = @is_file($current . '/artisan') && @is_file($current . '/composer.json');

        $shortcuts = [];
        $home = getenv('HOME') ?: '';
        foreach ([
            ['label' => 'Workspace', 'path' => '/workspace'],
            ['label' => 'Projects', 'path' => dirname(__DIR__, 3)],
            ['label' => 'Home', 'path' => $home],
            ['label' => 'Herd', 'path' => $home !== '' ? ($home . '/Herd') : ''],
            ['label' => 'Sites', 'path' => $home !== '' ? ($home . '/Sites') : ''],
        ] as $sc) {
            if ($sc['path'] !== '' && @is_dir($sc['path']) && @is_readable($sc['path'])) {
                $shortcuts[] = $sc;
            }
        }

        return [
            'ok' => true,
            'current' => $current,
            'parent' => dirname($current) !== $current ? dirname($current) : null,
            'is_laravel' => $currentIsLaravel,
            'shortcuts' => $shortcuts,
            'directories' => $dirs,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function introspect(array $body): array
    {
        // Booting the target Laravel app is expensive; cache by target fingerprint
        // (project path + file mtimes) and let the UI force a refresh explicitly.
        $cacheKey = 'introspection-' . Introspector::targetFingerprint($body);
        $info = empty($body['refresh']) ? Cache::get($cacheKey) : null;

        if (!is_array($info)) {
            $introspector = new Introspector($this->localRunner, $this->dockerRunner);
            $info = $introspector->inspect($body);
            if (!empty($info['ok'])) {
                Cache::set($cacheKey, $info, 600);
            }
        }

        $driver = (string) ($body['driver'] ?? 'local');
        $state = $this->storage->load();
        $recent = is_array($state['recentProjects'] ?? null) ? $state['recentProjects'] : [];

        $key = $driver === 'docker'
            ? ('docker:' . ($body['dockerContainer'] ?? '') . ':' . ($body['dockerWorkdir'] ?? ''))
            : ('local:' . ($body['projectPath'] ?? ''));

        if (($driver === 'local' && !empty($body['projectPath'])) || ($driver === 'docker' && !empty($body['dockerContainer']))) {
            $recent = array_values(array_filter($recent, static fn($r) => ($r['key'] ?? '') !== $key));
            array_unshift($recent, [
                'key' => $key,
                'driver' => $driver,
                'projectPath' => (string) ($body['projectPath'] ?? ''),
                'dockerContainer' => (string) ($body['dockerContainer'] ?? ''),
                'dockerWorkdir' => (string) ($body['dockerWorkdir'] ?? ''),
                'label' => $driver === 'docker'
                    ? ('Docker · ' . ($body['dockerContainer'] ?? '') . ' (' . ($body['dockerWorkdir'] ?? '/var/www/html') . ')')
                    : (basename((string) $body['projectPath']) . ' — ' . $body['projectPath']),
                'is_laravel' => (bool) ($info['is_laravel'] ?? false),
                'laravel_version' => $info['laravel_version'] ?? null,
            ]);
            $this->storage->save(['recentProjects' => array_slice($recent, 0, 12)]);
        }

        return $info;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function execute(array $body): array
    {
        $runId = is_scalar($body['runId'] ?? null) ? trim((string) $body['runId']) : null;
        $runId = $runId === '' ? null : $runId;
        $code = (string) ($body['code'] ?? '');
        $driver = (string) ($body['driver'] ?? 'local');
        $projectPath = trim((string) ($body['projectPath'] ?? ''));
        $phpBinary = trim((string) ($body['phpBinary'] ?? ''));
        $dockerContainer = trim((string) ($body['dockerContainer'] ?? ''));
        $dockerWorkdir = trim((string) ($body['dockerWorkdir'] ?? ''));
        $rollback = !empty($body['rollback']);
        $recordHistory = !array_key_exists('recordHistory', $body) || !empty($body['recordHistory']);
        $timeout = isset($body['timeout']) ? max(1, min(300, (int) $body['timeout'])) : (int) ($this->config['default_timeout_seconds'] ?? 30);

        $transformer = new CodeTransformer();
        $transformed = $transformer->transform($code, true);

        if (!empty($transformed['isEmpty'])) {
            return [
                'ok' => true,
                'is_empty' => true,
                'meta' => [
                    'php_version' => PHP_VERSION,
                    'laravel_booted' => false,
                    'exec_ms' => 0,
                    'memory_mb' => 0,
                    'query_count' => 0,
                    'duplicate_query_count' => 0,
                    'tx_rolled_back' => false,
                ],
                'has_result' => false,
                'result' => null,
                'stdout' => '',
                'dumps' => [],
                'queries' => [],
                'magic' => [],
                'exception' => null,
            ];
        }

        $generator = new PayloadGenerator(
            (int) ($this->config['max_magic_hits_per_line'] ?? 50),
            (int) ($this->config['max_serialized_depth'] ?? 6),
            (int) ($this->config['max_collection_items'] ?? 100)
        );

        $payload = $generator->generate($transformed, [
            'rollback' => $rollback,
            'cwd' => $driver === 'local' ? $projectPath : $dockerWorkdir,
        ]);

        if ($driver === 'docker') {
            $output = $this->dockerRunner->run($payload, $dockerContainer, $dockerWorkdir, null, $timeout, $runId);
            $targetLabel = 'Docker: ' . ($dockerContainer ?: 'unknown');
        } else {
            $output = $this->localRunner->run($payload, $projectPath !== '' ? $projectPath : null, $phpBinary !== '' ? $phpBinary : null, $timeout, $runId);
            $targetLabel = $projectPath !== '' ? basename($projectPath) : 'PHP Playground';
        }

        if ($recordHistory && trim($code) !== '') {
            $this->storage->appendHistory([
                'id' => 'hist-' . bin2hex(random_bytes(4)),
                'timestamp' => date('Y-m-d H:i:s'),
                'driver' => $driver,
                'targetLabel' => $targetLabel,
                'ok' => (bool) ($output['ok'] ?? false),
                'exec_ms' => $output['meta']['exec_ms'] ?? 0,
                'query_count' => $output['meta']['query_count'] ?? 0,
                'code' => $code,
            ]);
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function cancelRun(array $body): array
    {
        $runId = is_scalar($body['runId'] ?? null) ? trim((string) $body['runId']) : '';
        if (preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $runId) !== 1) {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Invalid runId.'];
        }

        return ['ok' => true, 'cancelled' => LocalRunner::cancel($runId)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function saveState(array $body): array
    {
        $saved = $this->storage->save($body);
        return [
            'ok' => true,
            'state' => $saved,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function notFound(string $uri): array
    {
        http_response_code(404);
        return [
            'ok' => false,
            'error' => 'Route not found: ' . $uri,
        ];
    }

    /**
     * Block cross-site POST requests (CSRF to localhost) by requiring our custom
     * header and verifying same-origin when an Origin header is supplied.
     */
    private function isAuthorizedRequest(): bool
    {
        if (($_SERVER['HTTP_X_BETTER_TINKER'] ?? '') !== '1') {
            return false;
        }

        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($origin !== '' && $host !== '') {
            $originHost = (string) (parse_url($origin, PHP_URL_HOST) ?? '');
            $originPort = parse_url($origin, PHP_URL_PORT);
            $expected = $originPort !== null ? ($originHost . ':' . $originPort) : $originHost;
            if (strcasecmp($expected, $host) !== 0 && strcasecmp($originHost, $host) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     * @throws \JsonException when the body is not a valid JSON object
     */
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \JsonException('Expected a JSON object.');
        }
        return $decoded;
    }

    /**
     * Emit JSON with optional gzip compression (the symbol and introspection
     * payloads are large enough that compression is worth it).
     *
     * @param array<string, mixed> $response
     */
    private function sendJson(array $response, int $status = 200): void
    {
        http_response_code($status);

        $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }

        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
        // Always vary on encoding, even when this particular response is not
        // compressed, so shared caches never serve gzip bytes to a plain client.
        header('Vary: Accept-Encoding');
        if (strlen($json) > 1024 && str_contains($accept, 'gzip') && function_exists('gzencode')) {
            $compressed = gzencode($json, 6);
            if ($compressed !== false) {
                header('Content-Encoding: gzip');
                header('Content-Length: ' . strlen($compressed));
                echo $compressed;
                return;
            }
        }

        header('Content-Length: ' . strlen($json));
        echo $json;
    }
}
