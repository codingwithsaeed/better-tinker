<?php

declare(strict_types=1);

namespace BetterTinker\Engine;

final class Introspector
{
    private LocalRunner $localRunner;
    private DockerRunner $dockerRunner;

    public function __construct(LocalRunner $localRunner, DockerRunner $dockerRunner)
    {
        $this->localRunner = $localRunner;
        $this->dockerRunner = $dockerRunner;
    }

    /**
     * Deeply inspect a Local or Docker PHP/Laravel project to power smart IntelliSense.
     *
     * @param array{driver?: string, projectPath?: string, phpBinary?: string, dockerContainer?: string, dockerWorkdir?: string} $target
     * @return array<string, mixed>
     */
    public function inspect(array $target): array
    {
        $driver = (string) ($target['driver'] ?? 'local');
        $projectPath = (string) ($target['projectPath'] ?? '');

        $script = $this->buildIntrospectionScript($driver === 'local' ? $projectPath : '');

        if ($driver === 'docker') {
            $raw = $this->dockerRunner->run(
                $script,
                (string) ($target['dockerContainer'] ?? ''),
                (string) ($target['dockerWorkdir'] ?? ''),
                null,
                20
            );
        } else {
            if ($projectPath === '' || !is_dir($projectPath)) {
                return [
                    'ok' => true,
                    'is_laravel' => false,
                    'php_version' => PHP_VERSION,
                    'laravel_version' => null,
                    'models' => [],
                    'classes' => [],
                    'enums' => [],
                    'facades' => [],
                    'tables' => [],
                    'config_keys' => [],
                    'routes' => [],
                    'routes_count' => 0,
                ];
            }
            $raw = $this->localRunner->run(
                $script,
                $projectPath,
                (string) ($target['phpBinary'] ?? ''),
                20
            );
        }

        if (!empty($raw['ok']) && is_array($raw['result']['items'] ?? null)) {
            return $this->unwrapSerializedArray($raw['result']);
        }

        return [
            'ok' => false,
            'error' => $raw['exception']['message'] ?? 'Failed to introspect project structure.',
            'is_laravel' => false,
            'models' => [],
            'classes' => [],
            'enums' => [],
            'facades' => [],
            'tables' => [],
            'config_keys' => [],
            'routes' => [],
        ];
    }

    /**
     * Stable cache key for an inspection target. For local projects it is a
     * digest over every source file (path, size, mtime), so edits, additions
     * and deletions invalidate the cache even in projects larger than any
     * scan cap.
     *
     * @param array{driver?: string, projectPath?: string, phpBinary?: string, dockerContainer?: string, dockerWorkdir?: string} $target
     */
    public static function targetFingerprint(array $target): string
    {
        $driver = (string) ($target['driver'] ?? 'local');
        if ($driver === 'docker') {
            // The container filesystem is not stat()ed from here: this key only
            // covers the target identity. Code changes inside the container are
            // picked up when the shorter Docker cache TTL expires (60s), or
            // immediately when the user clicks Refresh (refresh=1).
            return md5(implode('|', [
                'docker',
                (string) ($target['dockerContainer'] ?? ''),
                (string) ($target['dockerWorkdir'] ?? ''),
            ]));
        }

        $path = (string) ($target['projectPath'] ?? '');
        $parts = ['local', $path, (string) ($target['phpBinary'] ?? '')];

        if ($path !== '' && is_dir($path)) {
            $markerStamp = '';
            foreach (['/composer.json', '/composer.lock', '/artisan', '/.env'] as $marker) {
                $file = $path . $marker;
                if (is_file($file)) {
                    $markerStamp .= $marker . ':' . (int) @filemtime($file) . ':' . (int) @filesize($file) . ';';
                }
            }

            // app/ is the main source of models and services; src/ covers
            // framework-agnostic PHP packages.
            [$appDigest, $appCount] = self::scanDigest([$path . '/app', $path . '/src'], ['php']);

            // Laravel wiring that can change without app/ changing: bootstrap,
            // routes, config and migrations/seeders (views are not introspected).
            [$supportDigest, $supportCount] = self::scanDigest(
                [$path . '/bootstrap', $path . '/routes', $path . '/config', $path . '/database'],
                ['php', 'json', 'yaml', 'yml', 'env', 'sqlite', 'sqlite3', 'db']
            );

            $parts[] = $markerStamp;
            $parts[] = $appDigest;
            $parts[] = $supportDigest;
            $parts[] = (string) ($appCount + $supportCount);
        }

        return md5(implode('|', $parts));
    }

    /**
     * Deterministic digest of every matching file (path, size, mtime). Paths
     * are sorted first, so filesystem enumeration order never leaks in, and
     * there is no cap: a change to any file changes the digest.
     *
     * @param array<int, string> $dirs
     * @param array<int, string> $extensions suffixes without the leading dot
     * @return array{string, int} [digest, number of files covered]
     */
    private static function scanDigest(array $dirs, array $extensions): array
    {
        $paths = [];
        foreach ($dirs as $dir) {
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }
            try {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::LEAVES_ONLY,
                    \RecursiveIteratorIterator::CATCH_GET_CHILD
                );
                foreach ($it as $file) {
                    if (!$file->isFile()) {
                        continue;
                    }
                    $name = $file->getFilename();
                    foreach ($extensions as $ext) {
                        if (str_ends_with($name, '.' . $ext)) {
                            $paths[] = $file->getPathname();
                            break;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Unreadable subtree: fingerprint on what we have.
            }
        }

        sort($paths, SORT_STRING);

        $context = hash_init('md5');
        foreach ($paths as $filePath) {
            hash_update($context, $filePath . '|' . (int) @filesize($filePath) . '|' . (int) @filemtime($filePath) . "\n");
        }

        return [hash_final($context), count($paths)];
    }

    private function buildIntrospectionScript(string $explicitCwd): string
    {
        $transformer = new CodeTransformer();
        $generator = new PayloadGenerator(10, 7, 500);

        $code = <<<'PHP'
$cwd = getcwd() ?: '.';
$isLaravel = !empty($GLOBALS['__bt_laravel_booted']) && class_exists('Illuminate\Foundation\Application') && function_exists('app');

$formatParams = static function (ReflectionMethod $m): string {
    $parts = [];
    foreach (array_slice($m->getParameters(), 0, 5) as $p) {
        $s = '';
        $t = $p->getType();
        if ($t instanceof ReflectionNamedType) {
            $tn = $t->getName();
            if (str_contains($tn, '\\')) {
                $tn = substr(strrchr($tn, '\\') ?: ('\\' . $tn), 1);
            }
            $s .= ($t->allowsNull() && $tn !== 'mixed' ? '?' : '') . $tn . ' ';
        }
        $s .= '$' . $p->getName();
        if ($p->isOptional()) {
            $s .= ' = …';
        }
        $parts[] = $s;
    }
    return '(' . implode(', ', $parts) . ')';
};

// Probe the database once: a slow or unreachable DB must not be retried for
// every model (the whole run stays bounded by the runner timeout).
$dbOk = false;
if ($isLaravel) {
    try {
        \Illuminate\Support\Facades\DB::select('select 1');
        $dbOk = true;
    } catch (\Throwable $_) {
    }
}

// Collect all tables if DB Schema is reachable
$tables = [];
if ($isLaravel && $dbOk && class_exists('Illuminate\Support\Facades\Schema')) {
    try {
        if (method_exists(\Illuminate\Support\Facades\Schema::class, 'getTableListing')) {
            $rawTables = \Illuminate\Support\Facades\Schema::getTableListing();
            foreach ($rawTables as $tName) {
                $tStr = (string) $tName;
                if (str_contains($tStr, '.')) {
                    $tStr = substr(strrchr($tStr, '.') ?: ('.' . $tStr), 1);
                }
                $tables[] = $tStr;
            }
        } elseif (method_exists(\Illuminate\Support\Facades\Schema::class, 'getTables')) {
            foreach (\Illuminate\Support\Facades\Schema::getTables() as $tArr) {
                if (isset($tArr['name'])) {
                    $tables[] = (string) $tArr['name'];
                }
            }
        }
    } catch (\Throwable $_) {
    }
}
$tables = array_values(array_unique($tables));

// Scan app/**/*.php for Models, Enums, Services, Actions, Repositories, Jobs, etc.
$models = [];
$enums = [];
$projectClasses = [];
$modelShortNames = [];

// Scan app/ (Laravel) and src/ (plain PHP packages). Collect first, sort, then
// cap: a capped iterator would include a filesystem-order-dependent subset.
$scanLimit = 800;
$candidates = [];
foreach ([$cwd . '/app', $cwd . '/src'] as $sourceDir) {
    if (!is_dir($sourceDir)) {
        continue;
    }
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $candidates[] = $file->getPathname();
            }
        }
    } catch (\Throwable $_) {
    }
}
sort($candidates, SORT_STRING);
$phpFiles = array_slice($candidates, 0, $scanLimit);

// Extract FQCN safely from file header without blindly executing broken files
$discoveredClasses = [];
foreach ($phpFiles as $filePath) {
    // Read the whole file: a long license/docblock header must not hide the
    // namespace or class declaration.
    $src = @file_get_contents($filePath);
    if ($src === false || strlen($src) > 2000000) {
        continue;
    }
    $ns = '';
    if (preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $src, $nm)) {
        $ns = trim($nm[1]);
    }
    if (preg_match('/^\s*(?:final\s+|readonly\s+|abstract\s+)*(class|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $cm)) {
        $kindKeyword = $cm[1];
        $short = $cm[2];
        $fqcn = $ns !== '' ? ($ns . '\\' . $short) : $short;
        $discoveredClasses[] = ['fqcn' => $fqcn, 'short' => $short, 'kw' => $kindKeyword];
        if (str_starts_with($fqcn, 'App\\Models\\')) {
            $modelShortNames[strtolower($short)] = $short;
        }
    }
}

foreach ($discoveredClasses as $entry) {
    $fqcn = $entry['fqcn'];
    $short = $entry['short'];

    try {
        if (!class_exists($fqcn) && !enum_exists($fqcn)) {
            continue;
        }
        $ref = new ReflectionClass($fqcn);
    } catch (\Throwable $_) {
        continue;
    }

    // 1. PHP Enums
    if ($ref->isEnum()) {
        $cases = [];
        try {
            foreach ($fqcn::cases() as $c) {
                $cases[] = [
                    'name' => $c->name,
                    'value' => $c instanceof BackedEnum ? $c->value : null,
                ];
            }
        } catch (\Throwable $_) {
        }
        $enums[] = [
            'short' => $short,
            'fqcn' => $fqcn,
            'cases' => $cases,
        ];
        continue;
    }

    if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait()) {
        continue;
    }

    // 2. Eloquent Models (the parent class only exists in Laravel projects;
    // isSubclassOf() throws when it is not loaded)
    if (class_exists('Illuminate\Database\Eloquent\Model') && $ref->isSubclassOf('Illuminate\Database\Eloquent\Model')) {
        $table = null;
        $fillable = [];
        $casts = [];
        $columns = [];
        $columnTypes = [];
        $accessors = [];
        $relations = [];
        $relationTargets = [];
        $relationTypes = [];
        $scopes = [];
        $customMethods = [];

        try {
            $instance = $ref->newInstanceWithoutConstructor();
            if (method_exists($instance, 'getTable')) {
                $table = $instance->getTable();
            }
            if ($ref->hasProperty('fillable')) {
                $fp = $ref->getProperty('fillable');
                $fillable = (array) $fp->getValue($instance);
            }
            if (method_exists($instance, 'getCasts')) {
                $casts = (array) $instance->getCasts();
            }
        } catch (\Throwable $_) {
        }

        if ($isLaravel && $dbOk && $table && class_exists('Illuminate\Support\Facades\Schema')) {
            try {
                if (method_exists(\Illuminate\Support\Facades\Schema::class, 'getColumns')) {
                    foreach (\Illuminate\Support\Facades\Schema::getColumns($table) as $colInfo) {
                        if (!empty($colInfo['name'])) {
                            $cName = (string) $colInfo['name'];
                            $columns[] = $cName;
                            $columnTypes[$cName] = (string) ($colInfo['type_name'] ?? $colInfo['type'] ?? 'column');
                        }
                    }
                }
                if (empty($columns)) {
                    $columns = \Illuminate\Support\Facades\Schema::getColumnListing($table);
                }
            } catch (\Throwable $_) {
            }
        }
        if (empty($columns)) {
            $columns = array_values(array_unique(array_merge(['id'], $fillable, array_keys($casts), ['created_at', 'updated_at'])));
        }
        foreach ($casts as $cKey => $cCast) {
            if (!isset($columnTypes[$cKey])) {
                $columnTypes[(string) $cKey] = (string) $cCast;
            }
        }
        if ($table && !in_array($table, $tables, true)) {
            $tables[] = $table;
        }

        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            if ($method->getDeclaringClass()->getName() !== $fqcn) {
                continue;
            }
            $mName = $method->getName();
            if (str_starts_with($mName, '__')) {
                continue;
            }

            // Classic Accessor: getFullNameAttribute -> full_name
            if ($method->isPublic() && preg_match('/^get([A-Z][A-Za-z0-9]*)Attribute$/', $mName, $am)) {
                $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $am[1]));
                $accessors[] = $snake;
                continue;
            }

            // Modern Laravel 9+ Attribute Accessor: protected function fullName(): Attribute
            $retType = $method->getReturnType();
            if ($retType instanceof ReflectionNamedType && str_ends_with($retType->getName(), 'Casts\\Attribute')) {
                $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $mName));
                $accessors[] = $snake;
                continue;
            }

            if (!$method->isPublic()) {
                continue;
            }

            // Query Scopes: scopeVerified -> verified(...)
            if (str_starts_with($mName, 'scope') && strlen($mName) > 5) {
                $scName = lcfirst(substr($mName, 5));
                $scParams = array_slice($method->getParameters(), 1);
                $scSig = '(' . implode(', ', array_map(static fn($p) => '$' . $p->getName(), $scParams)) . ')';
                $scopes[] = ['name' => $scName, 'sig' => $scSig];
                continue;
            }

            // Eloquent Relations
            $isRel = false;
            if ($retType instanceof ReflectionNamedType && str_contains($retType->getName(), 'Relations\\')) {
                $relationTypes[$mName] = substr(strrchr($retType->getName(), '\\'), 1);
                $isRel = true;
            } elseif ($method->getNumberOfRequiredParameters() === 0) {
                $doc = (string) $method->getDocComment();
                if (preg_match('/Relations\\\\(\w+)|@return\s+(HasOne|HasManyThrough|HasMany|BelongsToMany|BelongsTo|MorphTo|MorphMany|MorphOne)\b/', $doc, $type)) {
                    $relationTypes[$mName] = $type[1] ?: $type[2];
                    $isRel = true;
                }
            }

            if ($isRel) {
                $relations[] = $mName;
                $guessSingular = strtolower(rtrim($mName, 's'));
                if (isset($modelShortNames[strtolower($mName)])) {
                    $relationTargets[$mName] = $modelShortNames[strtolower($mName)];
                } elseif (isset($modelShortNames[$guessSingular])) {
                    $relationTargets[$mName] = $modelShortNames[$guessSingular];
                }
                continue;
            }

            // Custom public/static method on the Model
            $customMethods[] = [
                'name' => $mName,
                'static' => $method->isStatic(),
                'sig' => $formatParams($method),
            ];
        }

        $models[] = [
            'short' => $short,
            'fqcn' => $fqcn,
            'table' => $table,
            'columns' => array_values($columns),
            'column_types' => $columnTypes,
            'accessors' => array_values(array_unique($accessors)),
            'relations' => array_values($relations),
            'relation_targets' => $relationTargets,
            'relation_types' => $relationTypes,
            'scopes' => $scopes,
            'methods' => $customMethods,
        ];
        continue;
    }

    // 3. Other Project Classes (Services, Actions, Repositories, Jobs, Helpers)
    if (str_contains($fqcn, '\\Http\\Controllers\\') || str_contains($fqcn, '\\Http\\Middleware\\') || str_contains($fqcn, '\\Providers\\')) {
        continue;
    }

    $methods = [];
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if ($m->getDeclaringClass()->getName() !== $fqcn || str_starts_with($m->getName(), '__')) {
            continue;
        }
        $methods[] = [
            'name' => $m->getName(),
            'static' => $m->isStatic(),
            'sig' => $formatParams($m),
        ];
        if (count($methods) >= 25) {
            break;
        }
    }

    $category = 'Class';
    foreach (['Services' => 'Service', 'Actions' => 'Action', 'Repositories' => 'Repository', 'Jobs' => 'Job', 'Events' => 'Event'] as $nsPart => $catLabel) {
        if (str_contains($fqcn, '\\' . $nsPart . '\\')) {
            $category = $catLabel;
            break;
        }
    }

    $projectClasses[] = [
        'short' => $short,
        'fqcn' => $fqcn,
        'kind' => $category,
        'methods' => $methods,
    ];
}

// 4. Reflect core Laravel Facades & Support Helpers for real method lists
$facadesData = [];
$facadeMap = [
    'Str' => 'Illuminate\Support\Str',
    'Arr' => 'Illuminate\Support\Arr',
    'Carbon' => 'Carbon\Carbon',
    'DB' => 'Illuminate\Support\Facades\DB',
    'Cache' => 'Illuminate\Support\Facades\Cache',
    'Http' => 'Illuminate\Support\Facades\Http',
    'Storage' => 'Illuminate\Support\Facades\Storage',
    'Schema' => 'Illuminate\Support\Facades\Schema',
    'Auth' => 'Illuminate\Support\Facades\Auth',
    'Hash' => 'Illuminate\Support\Facades\Hash',
    'Artisan' => 'Illuminate\Support\Facades\Artisan',
    'Queue' => 'Illuminate\Support\Facades\Queue',
    'Log' => 'Illuminate\Support\Facades\Log',
];

foreach ($facadeMap as $alias => $targetClass) {
    if (!class_exists($targetClass)) {
        continue;
    }
    $methodNames = [];
    try {
        $targetRef = new ReflectionClass($targetClass);
        if ($targetRef->isSubclassOf('Illuminate\Support\Facades\Facade') && method_exists($targetClass, 'getFacadeRoot')) {
            $root = $targetClass::getFacadeRoot();
            if (is_object($root)) {
                $targetRef = new ReflectionClass($root);
            }
        }
        foreach ($targetRef->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            $mn = $m->getName();
            if (str_starts_with($mn, '__') || str_starts_with($mn, 'macro') || in_array($mn, ['mixin', 'hasMacro', 'flushMacros'], true)) {
                continue;
            }
            $methodNames[$mn] = $formatParams($m);
            if (count($methodNames) >= 45) {
                break;
            }
        }
    } catch (\Throwable $_) {
    }
    if (!empty($methodNames)) {
        $facadesData[$alias] = $methodNames;
    }
}

// 5. Extract Config Keys & Named Routes
$configKeys = [];
$namedRoutes = [];
$routesCount = 0;
$dbDriver = null;
$dbName = null;

if ($isLaravel) {
    try {
        $allConfig = config()->all();
        foreach ($allConfig as $topKey => $subVal) {
            if (!is_string($topKey)) {
                continue;
            }
            $configKeys[] = $topKey;
            if (is_array($subVal)) {
                foreach (array_keys($subVal) as $subKey) {
                    if (is_string($subKey)) {
                        $configKeys[] = $topKey . '.' . $subKey;
                    }
                }
            }
        }
        $configKeys = array_slice($configKeys, 0, 200);
    } catch (\Throwable $_) {
    }

    try {
        $routeCollection = app('router')->getRoutes();
        $routesCount = count($routeCollection);
        foreach ($routeCollection as $r) {
            $rName = method_exists($r, 'getName') ? $r->getName() : null;
            if (is_string($rName) && $rName !== '' && !str_starts_with($rName, 'generated::')) {
                $namedRoutes[] = $rName;
                if (count($namedRoutes) >= 150) {
                    break;
                }
            }
        }
    } catch (\Throwable $_) {
    }

    try {
        $dbDriver = config('database.default');
        $dbName = config("database.connections.{$dbDriver}.database");
    } catch (\Throwable $_) {
    }
}

$laravelVersion = null;
$appName = basename($cwd);
$appEnv = null;
if ($isLaravel) {
    try {
        $laravelVersion = app()->version();
    } catch (\Throwable $_) {
    }
    try {
        $appName = config('app.name') ?: $appName;
    } catch (\Throwable $_) {
    }
    try {
        $appEnv = app()->environment();
    } catch (\Throwable $_) {
    }
}

return [
    'ok' => true,
    'is_laravel' => $isLaravel,
    'db_ok' => $dbOk,
    'php_version' => PHP_VERSION,
    'laravel_version' => $laravelVersion,
    'app_name' => $appName,
    'app_env' => $appEnv,
    'db_driver' => $dbDriver,
    'db_name' => $dbName,
    'routes_count' => $routesCount,
    'models' => $models,
    'enums' => $enums,
    'classes' => array_slice($projectClasses, 0, 120),
    'facades' => $facadesData,
    'tables' => $tables,
    'config_keys' => $configKeys,
    'routes' => $namedRoutes,
];
PHP;

        $transformed = $transformer->transform($code, false);
        return $generator->generate($transformed, ['cwd' => $explicitCwd, 'rollback' => false]);
    }

    private function unwrapSerializedArray(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (($node['__type'] ?? null) === 'array' && isset($node['items']) && is_array($node['items'])) {
            $out = [];
            $isList = !empty($node['is_list']);
            foreach ($node['items'] as $k => $v) {
                if ($isList) {
                    $out[] = $this->unwrapSerializedArray($v);
                } else {
                    $out[$k] = $this->unwrapSerializedArray($v);
                }
            }
            return $out;
        }

        return $node;
    }
}
