<?php

declare(strict_types=1);

namespace BetterTinker\Http;

use BetterTinker\Engine\CodeTransformer;
use BetterTinker\Engine\DockerRunner;
use BetterTinker\Engine\Introspector;
use BetterTinker\Engine\LocalRunner;
use BetterTinker\Engine\PayloadGenerator;
use BetterTinker\Support\Auth;
use BetterTinker\Support\Cache;
use BetterTinker\Support\EnvFinder;
use BetterTinker\Support\Http;
use BetterTinker\Support\Storage;

final class ApiController
{
    /** @var array<string, mixed> */
    private array $config;
    private Storage $storage;
    private LocalRunner $localRunner;
    private DockerRunner $dockerRunner;
    private Auth $auth;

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
        $explicitToken = trim((string) ($config['auth_token'] ?? ''));
        $this->auth = new Auth(
            (string) ($config['host'] ?? '127.0.0.1'),
            (string) $config['storage_dir'],
            $explicitToken !== '' ? $explicitToken : null
        );
    }

    public function handle(string $method, string $uriPath): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');

        try {
            if (
                !$this->auth->requiresTokenForRequest($_SERVER)
                && isset($_SERVER['HTTP_HOST'])
                && is_string($_SERVER['HTTP_HOST'])
                && $_SERVER['HTTP_HOST'] !== ''
                && !Auth::isLoopbackHttpHost($_SERVER['HTTP_HOST'])
            ) {
                $this->sendJson([
                    'ok' => false,
                    'error' => 'Forbidden: invalid Host header for local server.',
                ], 403);
                return;
            }

            // Token gate applies to every method, including GETs that expose
            // project paths and saved code when the server is not loopback-only.
            if (!$this->auth->checkRequest($_SERVER, $_GET, $_COOKIE)) {
                $this->sendJson([
                    'ok' => false,
                    'error' => 'Unauthorized: missing or invalid access token.',
                ], 401);
                return;
            }

            if (!in_array($method, ['GET', 'HEAD'], true) && !$this->isAuthorizedRequest()) {
                $this->sendJson([
                    'ok' => false,
                    'error' => 'Forbidden: cross-origin or missing X-Better-Tinker header.',
                ], 403);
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
            } catch (\LengthException $e) {
                $this->sendJson([
                    'ok' => false,
                    'error' => $e->getMessage(),
                ], 413);
                return;
            }

            $refresh = filter_var($_GET['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);

            // Handled before the match so an unchanged symbol table can be
            // revalidated with a cheap 304 instead of rebuilding the payload.
            $readMethod = $method === 'HEAD' ? 'GET' : $method;
            if ($readMethod === 'GET' && $uriPath === '/api/symbols') {
                $this->serveSymbols($method === 'HEAD');
                return;
            }

            $response = match (true) {
                $readMethod === 'GET' && $uriPath === '/api/status' => $this->status($refresh),
                $readMethod === 'GET' && $uriPath === '/api/containers' => $this->containers($refresh),
                $method === 'POST' && $uriPath === '/api/fs/browse' => $this->browseFilesystem($body),
                $method === 'POST' && $uriPath === '/api/introspect' => $this->introspect($body),
                $method === 'POST' && $uriPath === '/api/execute' => $this->execute($body),
                $method === 'POST' && $uriPath === '/api/cancel' => $this->cancelRun($body),
                $method === 'POST' && $uriPath === '/api/state' => $this->saveState($body),
                default => $this->notFound($uriPath),
            };

            $this->sendJson($response, 200, $method === 'HEAD');
        } catch (\InvalidArgumentException $e) {
            $this->sendJson([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            $this->sendJson([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 500);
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
        $defaultContainer = (string) ($this->config['default_docker_container'] ?? '');

        // A GET must not write: hand the defaults to the client, which applies
        // them once through the normal state save (and marks them seeded, so a
        // user who explicitly switches to the playground is not overridden).
        $state['defaults_seeded'] = (bool) ($state['defaults_seeded'] ?? false);

        return [
            'ok' => true,
            'defaults' => [
                'projectPath' => $defaultPath !== '' && is_dir($defaultPath) ? $defaultPath : '',
                'dockerContainer' => $defaultContainer,
            ],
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
     * Serve the symbol table with a content-derived validator. The ETag is
     * computed from the cached payload's file stamp (not from the generated
     * response), so a revalidating client gets a 304 without the full work.
     */
    private function serveSymbols(bool $headOnly = false): void
    {
        $etag = $this->symbolsEtag();
        header('Cache-Control: private, no-cache');
        header('Vary: Accept-Encoding');
        header('ETag: ' . $etag);

        if (Http::etagMatches((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $etag)) {
            http_response_code(304);
            return;
        }

        $response = $this->symbols();
        // The first request may have just written the symbol cache: send the
        // now-stable validator so the next request can actually revalidate.
        $freshEtag = $this->symbolsEtag();
        if ($freshEtag !== $etag) {
            header('ETag: ' . $freshEtag, true);
        }

        $this->sendJson($response, 200, $headOnly);
    }

    private function symbolsEtag(): string
    {
        $cacheFile = $this->phpSymbolsCacheFile();
        $extHash = $this->loadedExtensionsHash();
        $extFile = $cacheFile . '.ext';
        $cachedExt = is_file($extFile) ? trim((string) @file_get_contents($extFile)) : '';
        $stamp = (is_file($cacheFile) && $cachedExt === $extHash)
            ? ((int) @filemtime($cacheFile) . '-' . (int) @filesize($cacheFile))
            : 'cold';

        return 'W/"symbols-' . md5(PHP_VERSION . '|' . $extHash . '|' . $stamp) . '"';
    }

    private function loadedExtensionsHash(): string
    {
        $extensions = get_loaded_extensions();
        sort($extensions);
        return md5(implode(',', $extensions));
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

    private function phpSymbolsCacheFile(): string
    {
        return rtrim((string) $this->config['storage_dir'], '/') . '/php_symbols_' . PHP_VERSION . '.json';
    }

    /**
     * Reflect built-in PHP functions, classes, and core constants for IntelliSense.
     * Cached per PHP version in storage/.
     *
     * @return array{functions: array<int, array<string, mixed>>, classes: array<int, string>, constants: array<int, string>}
     */
    private function getPhpBuiltinSymbols(): array
    {
        $cacheFile = $this->phpSymbolsCacheFile();
        $extHash = $this->loadedExtensionsHash();
        $extFile = $cacheFile . '.ext';
        $cachedExt = is_file($extFile) ? trim((string) @file_get_contents($extFile)) : '';
        if (is_file($cacheFile) && $cachedExt === $extHash) {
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
                @mkdir($cacheDir, 0700, true);
            }
            $tmpFile = $cacheFile . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
            if (@file_put_contents($tmpFile, $json, LOCK_EX) !== strlen($json) || !@rename($tmpFile, $cacheFile)) {
                @unlink($tmpFile);
            } else {
                @chmod($cacheFile, 0600);
                @file_put_contents($extFile, $extHash, LOCK_EX);
                @chmod($extFile, 0600);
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
        $requested = $this->stringField($body, 'path');
        if ($requested === '') {
            $requested = $this->browseRoots()[0] ?? '';
        }

        if ($requested === '~') {
            $requested = getenv('HOME') ?: '/';
        } elseif (str_starts_with($requested, '~/')) {
            $requested = (getenv('HOME') ?: '') . substr($requested, 1);
        }

        $real = @realpath($requested);
        $current = ($real !== false && is_dir($real)) ? $real : $requested;

        if (!$this->isPathWithinBrowseRoots($current)) {
            return [
                'ok' => false,
                'error' => 'Directory is outside the allowed browse roots. Set BETTER_TINKER_BROWSE_ROOTS to allow it.',
                'current' => $current,
                'parent' => null,
                'is_laravel' => false,
                'shortcuts' => $this->browseShortcuts(),
                'directories' => [],
            ];
        }

        if (!@is_dir($current) || !@is_readable($current)) {
            $parentDir = dirname($current);
            return [
                'ok' => false,
                'error' => 'Directory does not exist or is not readable: ' . $requested,
                'current' => $requested,
                'parent' => ($parentDir !== $current && $this->isWithinBrowseRoots($parentDir)) ? $parentDir : null,
                'is_laravel' => false,
                'shortcuts' => $this->browseShortcuts(),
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
        $parent = dirname($current);
        if ($parent === $current || !$this->isWithinBrowseRoots($parent)) {
            $parent = null;
        }

        return [
            'ok' => true,
            'current' => $current,
            'parent' => $parent,
            'is_laravel' => $currentIsLaravel,
            'shortcuts' => $this->browseShortcuts(),
            'directories' => $dirs,
        ];
    }

    /**
     * Quick-jump folder chips constrained to the allowed browse roots.
     *
     * @return array<int, array{label: string, path: string}>
     */
    private function browseShortcuts(): array
    {
        $shortcuts = [];
        $home = getenv('HOME') ?: '';
        // The install directory's parent is only meaningful for a local
        // checkout; inside the container it resolves to /opt. Make it
        // explicit and configurable instead of guessing.
        $projectsRoot = (string) ($this->config['projects_root'] ?? '');
        if ($projectsRoot === '' && !is_file('/.dockerenv')) {
            $projectsRoot = dirname(__DIR__, 3);
        }
        foreach ([
            ['label' => 'Workspace', 'path' => '/workspace'],
            ['label' => 'Projects', 'path' => $projectsRoot],
            ['label' => 'Home', 'path' => $home],
            ['label' => 'Herd', 'path' => $home !== '' ? ($home . '/Herd') : ''],
            ['label' => 'Sites', 'path' => $home !== '' ? ($home . '/Sites') : ''],
        ] as $sc) {
            if (
                $sc['path'] !== ''
                && @is_dir($sc['path'])
                && @is_readable($sc['path'])
                && $this->isWithinBrowseRoots($sc['path'])
            ) {
                $shortcuts[] = $sc;
            }
        }
        return $shortcuts;
    }

    /**
     * Directories the folder browser may traverse. Everything outside them is
     * refused, so a reachable server cannot enumerate the whole filesystem.
     *
     * @return array<int, string>
     */
    private function browseRoots(): array
    {
        $roots = [];
        foreach (explode(',', (string) ($this->config['browse_roots'] ?? '')) as $root) {
            $root = trim($root);
            if ($root !== '') {
                $roots[] = $root;
            }
        }

        if ($roots === []) {
            foreach ([
                (string) ($this->config['default_project_path'] ?? ''),
                (string) ($this->config['projects_root'] ?? ''),
                getenv('HOME') ?: '',
                '/workspace',
            ] as $root) {
                if ($root !== '') {
                    $roots[] = $root;
                }
            }
        }

        $resolved = [];
        foreach ($roots as $root) {
            $real = @realpath($root);
            if ($real !== false && is_dir($real)) {
                $resolved[$real] = true;
            }
        }

        return array_keys($resolved);
    }

    private function isPathWithinBrowseRoots(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $real = @realpath($path);
        if ($real !== false) {
            return $this->isWithinBrowseRoots($real);
        }

        $probe = $this->normalizeLogicalPath($path);
        if ($probe === '') {
            return false;
        }

        while (true) {
            $ancestorReal = @realpath($probe);
            if ($ancestorReal !== false) {
                return $this->isWithinBrowseRoots($ancestorReal);
            }
            $parent = dirname($probe);
            if ($parent === $probe || $parent === '') {
                return false;
            }
            $probe = $parent;
        }
    }

    private function normalizeLogicalPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '') {
            return '';
        }

        $drivePrefix = '';
        if (preg_match('/^([A-Za-z]:)(?:\/(.*))?$/', $path, $dm) === 1) {
            $drivePrefix = $dm[1];
            $path = '/' . ($dm[2] ?? '');
        } elseif (!str_starts_with($path, '/')) {
            $cwd = getcwd();
            if ($cwd === false || $cwd === '') {
                return '';
            }
            $cwdNorm = rtrim(str_replace('\\', '/', $cwd), '/');
            if (preg_match('/^([A-Za-z]:)(\/.*)$/', $cwdNorm, $cm) === 1) {
                $drivePrefix = $cm[1];
                $path = $cm[2] . '/' . $path;
            } else {
                $path = $cwdNorm . '/' . $path;
            }
        }

        $stack = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($stack);
                continue;
            }
            $stack[] = $segment;
        }

        return $drivePrefix . '/' . implode('/', $stack);
    }

    private function isWithinBrowseRoots(string $path): bool
    {
        $real = @realpath($path);
        if ($real === false) {
            return false;
        }

        foreach ($this->browseRoots() as $root) {
            if ($real === $root || str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function introspect(array $body): array
    {
        $target = [
            'driver' => $this->driverField($body),
            'projectPath' => $this->stringField($body, 'projectPath'),
            'phpBinary' => $this->stringField($body, 'phpBinary'),
            'dockerContainer' => $this->stringField($body, 'dockerContainer'),
            'dockerWorkdir' => $this->stringField($body, 'dockerWorkdir'),
            'refresh' => $this->boolField($body, 'refresh'),
        ];

        // Booting the target Laravel app is expensive; cache by target fingerprint
        // (project path + file mtimes) and let the UI force a refresh explicitly.
        $cacheKey = 'introspection-' . Introspector::targetFingerprint($target);
        $info = $target['refresh'] ? null : Cache::get($cacheKey);

        if (!is_array($info)) {
            $info = Cache::withLock($cacheKey, function () use ($cacheKey, $target): array {
                // Another worker may have filled the cache while we waited.
                if (!$target['refresh']) {
                    $cached = Cache::get($cacheKey);
                    if (is_array($cached)) {
                        return $cached;
                    }
                }

                $introspector = new Introspector($this->localRunner, $this->dockerRunner);
                $info = $introspector->inspect($target);
                Cache::set($cacheKey, $info, $this->introspectionCacheTtl($info, $target['driver']));

                return $info;
            });
        }

        $driver = $target['driver'];
        $key = $driver === 'docker'
            ? ('docker:' . $target['dockerContainer'] . ':' . $target['dockerWorkdir'])
            : ('local:' . $target['projectPath']);

        if (($driver === 'local' && $target['projectPath'] !== '') || ($driver === 'docker' && $target['dockerContainer'] !== '')) {
            try {
                $this->storage->recordRecentProject([
                    'key' => $key,
                    'driver' => $driver,
                    'projectPath' => $target['projectPath'],
                    'dockerContainer' => $target['dockerContainer'],
                    'dockerWorkdir' => $target['dockerWorkdir'],
                    'label' => $driver === 'docker'
                        ? ('Docker · ' . $target['dockerContainer'] . ' (' . ($target['dockerWorkdir'] !== '' ? $target['dockerWorkdir'] : '/var/www/html') . ')')
                        : (basename($target['projectPath']) . ' — ' . $target['projectPath']),
                    'is_laravel' => (bool) ($info['is_laravel'] ?? false),
                    'laravel_version' => $info['laravel_version'] ?? null,
                ], 12);
            } catch (\RuntimeException $e) {
                // Recent projects are a convenience; introspection already succeeded.
            }
        }

        return $info;
    }

    /**
     * Failed introspection is the slowest case (it usually means a boot or DB
     * timeout), so cache it briefly instead of retrying on every request.
     * Docker targets cannot be fingerprinted from here, so their cache is
     * shorter-lived too.
     *
     * @param array<string, mixed> $info
     */
    private function introspectionCacheTtl(array $info, string $driver): int
    {
        if (empty($info['ok'])) {
            return 30;
        }

        return $driver === 'docker' ? 60 : 600;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function execute(array $body): array
    {
        $runId = $this->stringField($body, 'runId');
        if ($runId !== '' && preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $runId) !== 1) {
            throw new \InvalidArgumentException('Invalid runId.');
        }
        $runId = $runId === '' ? null : $runId;
        $code = $this->stringField($body, 'code', '', false);
        $driver = $this->driverField($body);
        $projectPath = $this->stringField($body, 'projectPath');
        $phpBinary = $this->stringField($body, 'phpBinary');
        $dockerContainer = $this->stringField($body, 'dockerContainer');
        $dockerWorkdir = $this->stringField($body, 'dockerWorkdir');
        $rollback = $this->boolField($body, 'rollback');
        $recordHistory = $this->boolField($body, 'recordHistory', true);
        if (array_key_exists('timeout', $body) && $body['timeout'] !== null) {
            $rawTimeout = $body['timeout'];
            if (!is_int($rawTimeout) && !(is_string($rawTimeout) && ctype_digit($rawTimeout))) {
                throw new \InvalidArgumentException('Field "timeout" must be an integer.');
            }
            $timeout = max(1, min(300, (int) $rawTimeout));
        } else {
            $timeout = (int) ($this->config['default_timeout_seconds'] ?? 30);
        }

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
            $targetLabel = 'Docker · ' . ($dockerContainer ?: 'unknown');
        } else {
            $output = $this->localRunner->run($payload, $projectPath !== '' ? $projectPath : null, $phpBinary !== '' ? $phpBinary : null, $timeout, $runId);
            $targetLabel = $projectPath !== '' ? basename($projectPath) : 'PHP Playground';
        }

        if ($recordHistory && trim($code) !== '') {
            try {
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
            } catch (\RuntimeException $e) {
                // History is a convenience; never discard a successful run because of it.
            }
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function cancelRun(array $body): array
    {
        $runId = $this->stringField($body, 'runId');
        if (preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $runId) !== 1) {
            throw new \InvalidArgumentException('Invalid runId.');
        }

        return ['ok' => true, 'cancelled' => LocalRunner::cancel($runId)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function saveState(array $body): array
    {
        foreach (['tabs', 'savedSnippets', 'preferences', 'recentProjects', 'history', 'changes'] as $key) {
            if (array_key_exists($key, $body) && !is_array($body[$key])) {
                throw new \InvalidArgumentException(sprintf('Field "%s" must be an array.', $key));
            }
        }
        if (array_key_exists('activeTabId', $body) && !is_string($body['activeTabId'])) {
            throw new \InvalidArgumentException('Field "activeTabId" must be a string.');
        }
        if (array_key_exists('baseRev', $body) && !is_int($body['baseRev']) && !(is_string($body['baseRev']) && ctype_digit($body['baseRev']))) {
            throw new \InvalidArgumentException('Field "baseRev" must be an integer.');
        }

        $saved = $this->storage->save($body);

        return [
            'ok' => true,
            'state' => $saved,
        ];
    }

    /**
     * Read a string field, rejecting arrays/objects instead of silently
     * casting them to "Array" (PHP's default (string) cast behaviour).
     *
     * @param array<string, mixed> $body
     */
    private function stringField(array $body, string $key, string $default = '', bool $trim = true): string
    {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return $default;
        }

        $value = $body[$key];
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException(sprintf('Field "%s" must be a string.', $key));
        }

        return $trim ? trim((string) $value) : (string) $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function boolField(array $body, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return $default;
        }

        $value = $body[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        throw new \InvalidArgumentException(sprintf('Field "%s" must be a boolean.', $key));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function driverField(array $body, string $default = 'local'): string
    {
        $driver = $this->stringField($body, 'driver', $default);
        if ($driver === '') {
            $driver = $default;
        }
        if (!in_array($driver, ['local', 'docker'], true)) {
            throw new \InvalidArgumentException('Field "driver" must be "local" or "docker".');
        }

        return $driver;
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
            $originParts = parse_url($origin);
            $hostParts = parse_url('http://' . $host);
            if (!is_array($originParts) || !is_array($hostParts)) {
                return false;
            }
            $originHost = (string) ($originParts['host'] ?? '');
            $hostName = (string) ($hostParts['host'] ?? '');
            if ($originHost === '' || $hostName === '' || strcasecmp($originHost, $hostName) !== 0) {
                return false;
            }

            $originScheme = strtolower((string) ($originParts['scheme'] ?? 'http'));
            $originPort = $originParts['port'] ?? null;
            $effectiveOriginPort = $originPort ?? ($originScheme === 'https' ? 443 : 80);
            $hostPort = $hostParts['port'] ?? null;

            if ($hostPort !== null) {
                if ((int) $effectiveOriginPort !== (int) $hostPort) {
                    return false;
                }
            } elseif ($originPort !== null && (int) $originPort !== ($originScheme === 'https' ? 443 : 80)) {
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
        // Bound the request body: the dev server has a small worker pool and
        // no reason to buffer arbitrarily large payloads.
        $maxBytes = (int) ($this->config['max_request_bytes'] ?? 2097152);
        if ($maxBytes > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBytes) {
            throw new \LengthException('Request body too large.');
        }

        $raw = $maxBytes > 0
            ? file_get_contents('php://input', false, null, 0, $maxBytes + 1)
            : file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        if ($maxBytes > 0 && strlen($raw) > $maxBytes) {
            throw new \LengthException('Request body too large.');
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
    private function sendJson(array $response, int $status = 200, bool $headOnly = false): void
    {
        // Only override when an explicit non-200 status is requested: handlers
        // may already have set 404/422 and the default web status is 200.
        if ($status !== 200) {
            http_response_code($status);
        }

        $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }

        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
        // Always vary on encoding, even when this particular response is not
        // compressed, so shared caches never serve gzip bytes to a plain client.
        header('Vary: Accept-Encoding');
        if ($headOnly) {
            header('Content-Length: ' . strlen($json));
            return;
        }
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
