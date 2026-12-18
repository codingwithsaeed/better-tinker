<?php

declare(strict_types=1);

namespace BetterTinker\Engine;

final class PayloadGenerator
{
    public const JSON_START_MARKER = '___BETTER_TINKER_JSON_START___';
    public const JSON_END_MARKER = '___BETTER_TINKER_JSON_END___';

    private int $maxMagicHitsPerLine;
    private int $maxDepth;
    private int $maxItems;

    public function __construct(
        int $maxMagicHitsPerLine = 50,
        int $maxDepth = 6,
        int $maxItems = 100
    ) {
        $this->maxMagicHitsPerLine = $maxMagicHitsPerLine;
        $this->maxDepth = $maxDepth;
        $this->maxItems = $maxItems;
    }

    /**
     * Generate a self-contained PHP script ready to pipe into `php` STDIN.
     *
     * @param array{preamble: string, body: string, magicLines: array<int>} $transformed
     * @param array{rollback?: bool, cwd?: string} $options
     */
    public function generate(array $transformed, array $options = []): string
    {
        $preamble = trim($transformed['preamble']);
        $body = $transformed['body'];
        $hasReturn = (!array_key_exists('hasReturn', $transformed) || !empty($transformed['hasReturn'])) ? 'true' : 'false';
        $rollback = !empty($options['rollback']) ? 'true' : 'false';
        $explicitCwd = isset($options['cwd']) && $options['cwd'] !== ''
            ? var_export((string) $options['cwd'], true)
            : 'null';

        $startMarker = self::JSON_START_MARKER;
        $endMarker = self::JSON_END_MARKER;
        $maxMagic = $this->maxMagicHitsPerLine;
        $maxDepth = $this->maxDepth;
        $maxItems = $this->maxItems;

        $preambleSection = $preamble !== '' ? ($preamble . "\n") : '';

        return <<<PHP
<?php
{$preambleSection}
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '0');

\$__bt_explicit_cwd = {$explicitCwd};
if (\$__bt_explicit_cwd !== null && is_dir(\$__bt_explicit_cwd)) {
    @chdir(\$__bt_explicit_cwd);
}
\$__bt_cwd = getcwd() ?: '.';

// Docker runs: publish our PID inside the container so a cancel can reach it.
\$__bt_pid_file = getenv('BETTER_TINKER_PID_FILE');
if (is_string(\$__bt_pid_file) && \$__bt_pid_file !== '') {
    @file_put_contents(\$__bt_pid_file, (string) getmypid());
    register_shutdown_function(static function () use (\$__bt_pid_file): void {
        @unlink(\$__bt_pid_file);
    });
}

\$__bt_boot_start = microtime(true);
\$__bt_laravel_booted = false;
\$__bt_laravel_version = null;
\$__bt_app_env = null;
\$__bt_boot_error = null;
\$__bt_dumps = [];
\$__bt_queries = [];
\$__bt_magic = [];
\$__bt_result = null;
\$__bt_has_result = false;
\$__bt_exception = null;
\$__bt_tx_started = false;
\$__bt_tx_rolled_back = false;
\$__bt_emitted = false;
\$__bt_body_base_line = 0;
\$__bt_exec_start = 0.0;

// Value serializer for models, collections, enums, dates, arrays, and objects
\$__bt_serialize = static function (mixed \$val, int \$depth = 0, array \$seen = []) use (&\$__bt_serialize): mixed {
    \$maxDepth = {$maxDepth};
    \$maxItems = {$maxItems};

    if (\$val === null || is_bool(\$val) || is_int(\$val)) {
        return \$val;
    }
    if (is_float(\$val)) {
        if (is_nan(\$val)) {
            return ['__type' => 'special_float', 'value' => 'NaN'];
        }
        if (is_infinite(\$val)) {
            return ['__type' => 'special_float', 'value' => (\$val > 0 ? 'INF' : '-INF')];
        }
        return \$val;
    }
    if (is_string(\$val)) {
        if (!mb_check_encoding(\$val, 'UTF-8')) {
            return ['__type' => 'binary', 'length' => strlen(\$val), 'base64' => base64_encode(substr(\$val, 0, 512))];
        }
        if (strlen(\$val) > 20000) {
            return substr(\$val, 0, 20000) . '… [truncated ' . strlen(\$val) . ' bytes]';
        }
        return \$val;
    }
    if (is_resource(\$val)) {
        return ['__type' => 'resource', 'resource_type' => get_resource_type(\$val)];
    }
    if (is_array(\$val)) {
        \$count = count(\$val);
        if (\$depth >= \$maxDepth) {
            return ['__type' => 'array_summary', 'count' => \$count];
        }
        \$isList = array_is_list(\$val);
        \$items = [];
        \$idx = 0;
        foreach (\$val as \$k => \$v) {
            if (\$idx >= \$maxItems) {
                break;
            }
            \$items[(string) \$k] = \$__bt_serialize(\$v, \$depth + 1, \$seen);
            \$idx++;
        }
        return [
            '__type' => 'array',
            'is_list' => \$isList,
            'count' => \$count,
            'truncated' => \$count > \$maxItems,
            'items' => \$items,
        ];
    }
    if (is_object(\$val)) {
        \$oid = spl_object_id(\$val);
        \$class = get_class(\$val);
        if (isset(\$seen[\$oid])) {
            return ['__type' => 'circular_ref', 'class' => \$class, 'object_id' => \$oid];
        }
        \$seen[\$oid] = true;

        if (\$val instanceof \\UnitEnum) {
            return [
                '__type' => 'enum',
                'class' => \$class,
                'name' => \$val->name,
                'value' => \$val instanceof \\BackedEnum ? \$val->value : null,
            ];
        }

        if (\$val instanceof \\DateTimeInterface) {
            return [
                '__type' => 'datetime',
                'class' => \$class,
                'formatted' => \$val->format('Y-m-d H:i:s.u'),
                'iso' => \$val->format(\\DateTimeInterface::ATOM),
                'timezone' => \$val->getTimezone()->getName(),
            ];
        }

        // Eloquent Model
        if (is_a(\$val, 'Illuminate\\\\Database\\\\Eloquent\\\\Model')) {
            \$attrs = method_exists(\$val, 'getAttributes') ? \$val->getAttributes() : [];
            \$relations = method_exists(\$val, 'getRelations') ? \$val->getRelations() : [];
            return [
                '__type' => 'eloquent_model',
                'class' => \$class,
                'table' => method_exists(\$val, 'getTable') ? \$val->getTable() : null,
                'key_name' => method_exists(\$val, 'getKeyName') ? \$val->getKeyName() : 'id',
                'key' => method_exists(\$val, 'getKey') ? \$val->getKey() : null,
                'exists' => property_exists(\$val, 'exists') ? (bool) \$val->exists : null,
                'attributes' => \$depth >= \$maxDepth ? ['__summary' => count(\$attrs) . ' attributes'] : \$__bt_serialize(\$attrs, \$depth + 1, \$seen),
                'relations' => \$depth >= \$maxDepth ? [] : \$__bt_serialize(\$relations, \$depth + 1, \$seen),
            ];
        }

        // Laravel Collection / LazyCollection
        if (is_a(\$val, 'Illuminate\\\\Support\\\\LazyCollection') || (is_a(\$val, 'Illuminate\\\\Support\\\\Enumerable') && !is_a(\$val, 'Illuminate\\\\Support\\\\Collection'))) {
            \$serializedItems = [];
            \$idx = 0;
            \$truncated = false;
            foreach (\$val as \$k => \$v) {
                if (\$idx >= \$maxItems) {
                    \$truncated = true;
                    break;
                }
                \$serializedItems[(string) \$k] = \$__bt_serialize(\$v, \$depth + 1, \$seen);
                \$idx++;
            }
            return [
                '__type' => 'collection',
                'class' => \$class,
                'count' => \$truncated ? null : \$idx,
                'truncated' => \$truncated,
                'items' => \$serializedItems,
            ];
        }

        if (is_a(\$val, 'Illuminate\\\\Support\\\\Collection') || is_a(\$val, 'Illuminate\\\\Support\\\\Enumerable')) {
            \$count = method_exists(\$val, 'count') ? (int) \$val->count() : null;
            \$serializedItems = [];
            \$idx = 0;
            \$truncated = false;
            foreach (\$val as \$k => \$v) {
                if (\$idx >= \$maxItems) {
                    \$truncated = true;
                    break;
                }
                \$serializedItems[(string) \$k] = \$__bt_serialize(\$v, \$depth + 1, \$seen);
                \$idx++;
            }
            return [
                '__type' => 'collection',
                'class' => \$class,
                'count' => \$count ?? (\$truncated ? null : \$idx),
                'truncated' => \$truncated || (\$count !== null && \$count > \$maxItems),
                'items' => \$serializedItems,
            ];
        }

        if (\$depth >= \$maxDepth) {
            return ['__type' => 'object_summary', 'class' => \$class, 'object_id' => \$oid];
        }

        \$props = [];
        try {
            \$ref = new \\ReflectionObject(\$val);
            \$pCount = 0;
            foreach (\$ref->getProperties() as \$prop) {
                if (\$pCount >= \$maxItems) {
                    break;
                }
                if (method_exists(\$prop, 'isInitialized') && !\$prop->isInitialized(\$val)) {
                    \$props[\$prop->getName()] = ['__type' => 'uninitialized'];
                } else {
                    \$visibility = \$prop->isPublic() ? 'public' : (\$prop->isProtected() ? 'protected' : 'private');
                    \$label = \$visibility === 'public' ? \$prop->getName() : (\$visibility . ':' . \$prop->getName());
                    \$props[\$label] = \$__bt_serialize(\$prop->getValue(\$val), \$depth + 1, \$seen);
                }
                \$pCount++;
            }
        } catch (\\Throwable \$_) {
            foreach (get_object_vars(\$val) as \$k => \$v) {
                \$props[\$k] = \$__bt_serialize(\$v, \$depth + 1, \$seen);
            }
        }

        \$stringPreview = null;
        if (\$val instanceof \\Stringable || method_exists(\$val, '__toString')) {
            try {
                \$stringPreview = substr((string) \$val, 0, 500);
            } catch (\\Throwable \$_) {
            }
        }

        return [
            '__type' => 'object',
            'class' => \$class,
            'object_id' => \$oid,
            'string_preview' => \$stringPreview,
            'properties' => \$props,
        ];
    }

    return (string) \$val;
};

// Format SQL bindings safely for developer inspection
\$__bt_format_binding = static function (mixed \$binding): array {
    if (\$binding === null) {
        return ['sql' => 'NULL', 'plain' => null];
    }
    if (is_bool(\$binding)) {
        return ['sql' => \$binding ? '1' : '0', 'plain' => \$binding];
    }
    if (is_int(\$binding) || is_float(\$binding)) {
        return ['sql' => (string) \$binding, 'plain' => \$binding];
    }
    if (\$binding instanceof \\DateTimeInterface) {
        \$dt = \$binding->format('Y-m-d H:i:s');
        return ['sql' => "'" . \$dt . "'", 'plain' => \$dt];
    }
    if (\$binding instanceof \\BackedEnum) {
        \$sql = is_int(\$binding->value) ? (string) \$binding->value : ("'" . addslashes((string) \$binding->value) . "'");
        return ['sql' => \$sql, 'plain' => \$binding->value];
    }
    if (\$binding instanceof \\UnitEnum) {
        return ['sql' => "'" . addslashes(\$binding->name) . "'", 'plain' => \$binding->name];
    }
    if (is_string(\$binding)) {
        return ['sql' => "'" . addslashes(\$binding) . "'", 'plain' => \$binding];
    }
    if (is_object(\$binding) && (\$binding instanceof \\Stringable || method_exists(\$binding, '__toString'))) {
        try {
            \$s = (string) \$binding;
            return ['sql' => "'" . addslashes(\$s) . "'", 'plain' => \$s];
        } catch (\\Throwable \$_) {
        }
    }
    \$label = is_object(\$binding) ? ('[' . get_class(\$binding) . ']') : ('[' . gettype(\$binding) . ']');
    return ['sql' => "'" . addslashes(\$label) . "'", 'plain' => \$label];
};

// Interpolate SQL bindings safely for developer inspection
\$__bt_interpolate_sql = static function (string \$sql, array \$bindings) use (\$__bt_format_binding): string {
    if (empty(\$bindings)) {
        return \$sql;
    }
    \$formatted = [];
    foreach (\$bindings as \$k => \$binding) {
        \$formatted[\$k] = \$__bt_format_binding(\$binding)['sql'];
    }

    // Named vs positional bindings
    \$isAssoc = !array_is_list(\$formatted);
    if (\$isAssoc) {
        \$namedMap = [];
        foreach (\$formatted as \$name => \$val) {
            \$clean = ltrim((string) \$name, ':');
            if (\$clean !== '') {
                \$namedMap[\$clean] = \$val;
            }
        }
        return (string) preg_replace_callback(
            '/:([a-zA-Z_][a-zA-Z0-9_]*)\\b/',
            static fn(array \$m): string => \$namedMap[\$m[1]] ?? \$m[0],
            \$sql
        );
    }

    \$idx = 0;
    return (string) preg_replace_callback('/\\?/', static function () use (\$formatted, &\$idx): string {
        return \$formatted[\$idx++] ?? '?';
    }, \$sql);
};

\$GLOBALS['__bt_laravel_booted'] = false;

// Bootstrap Composer & Laravel if available in working directory
if (is_file(\$__bt_cwd . '/vendor/autoload.php')) {
    try {
        require_once \$__bt_cwd . '/vendor/autoload.php';

        if (is_file(\$__bt_cwd . '/bootstrap/app.php')) {
            \$__bt_app = require \$__bt_cwd . '/bootstrap/app.php';
            if (is_object(\$__bt_app) && method_exists(\$__bt_app, 'make')) {
                if (\$__bt_app->bound('Illuminate\\Contracts\\Console\\Kernel') || class_exists('Illuminate\\Contracts\\Console\\Kernel')) {
                    \$__bt_kernel = \$__bt_app->make('Illuminate\\Contracts\\Console\\Kernel');
                    if (method_exists(\$__bt_kernel, 'bootstrap')) {
                        \$__bt_kernel->bootstrap();
                    }
                }
                \$__bt_laravel_booted = true;
                \$GLOBALS['__bt_laravel_booted'] = true;
                \$__bt_laravel_version = method_exists(\$__bt_app, 'version') ? (string) \$__bt_app->version() : null;
                \$__bt_app_env = method_exists(\$__bt_app, 'environment') ? (string) \$__bt_app->environment() : null;
            }
        }
    } catch (\\Throwable \$__bt_boot_ex) {
        \$__bt_boot_error = \$__bt_boot_ex->getMessage();
    }
}

// Smart Class Alias Autoloader (Tinker-style: `User::first()`, `Str::uuid()`, `DB::table(...)`, `Carbon::now()`)
spl_autoload_register(static function (string \$class) use (\$__bt_cwd): void {
    if (str_contains(\$class, '\\\\')) {
        return;
    }
    \$candidates = [
        'App\\\\Models\\\\' . \$class,
        'App\\\\' . \$class,
        'Illuminate\\\\Support\\\\Facades\\\\' . \$class,
        'Illuminate\\\\Support\\\\' . \$class,
        'Carbon\\\\' . \$class,
    ];

    // Also support nested domain models inside app/Models/*
    \$modelsDir = \$__bt_cwd . '/app/Models';
    if (is_dir(\$modelsDir)) {
        foreach (glob(\$modelsDir . '/*/' . \$class . '.php') ?: [] as \$nestedFile) {
            \$subNamespace = basename(dirname(\$nestedFile));
            \$candidates[] = 'App\\\\Models\\\\' . \$subNamespace . '\\\\' . \$class;
        }
    }

    foreach (\$candidates as \$fqcn) {
        if (class_exists(\$fqcn) || interface_exists(\$fqcn) || enum_exists(\$fqcn)) {
            @class_alias(\$fqcn, \$class);
            return;
        }
    }
});

// Hook Symfony VarDumper (`dump()` & `dd()`) if installed
if (class_exists('Symfony\\\\Component\\\\VarDumper\\\\VarDumper')) {
    \\Symfony\\Component\\VarDumper\\VarDumper::setHandler(static function (mixed \$var) use (&\$__bt_dumps, &\$__bt_serialize, &\$__bt_body_base_line): void {
        \$line = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as \$frame) {
            if (isset(\$frame['file'], \$frame['line']) && str_contains((string) \$frame['file'], 'Standard input code')) {
                \$computed = (int) \$frame['line'] - \$__bt_body_base_line;
                if (\$computed >= 1) {
                    \$line = \$computed;
                    break;
                }
            }
        }
        \$__bt_dumps[] = [
            'line' => \$line,
            'value' => \$__bt_serialize(\$var),
        ];
    });
}

// Hook Laravel SQL Query Listener (`DB::listen`)
if (\$__bt_laravel_booted && class_exists('Illuminate\\\\Support\\\\Facades\\\\DB')) {
    try {
        \\Illuminate\\Support\\Facades\\DB::listen(static function (object \$query) use (&\$__bt_queries, \$__bt_interpolate_sql, \$__bt_format_binding): void {
            \$sql = (string) (\$query->sql ?? '');
            \$bindings = is_array(\$query->bindings ?? null) ? \$query->bindings : [];
            \$time = isset(\$query->time) ? round((float) \$query->time, 3) : 0.0;
            \$conn = (string) (\$query->connectionName ?? 'default');
            \$__bt_queries[] = [
                'sql' => \$sql,
                'interpolated_sql' => \$__bt_interpolate_sql(\$sql, \$bindings),
                'bindings' => array_values(array_map(static fn(\$b) => \$__bt_format_binding(\$b)['plain'], \$bindings)),
                'time_ms' => \$time,
                'connection' => \$conn,
            ];
        });
    } catch (\\Throwable \$_) {
    }
}

// Magic Comment recorder `//?`
\$__bt_record_magic = static function (int \$line, mixed \$val) use (&\$__bt_magic, &\$__bt_serialize, &\$__bt_exec_start): mixed {
    \$maxHits = {$maxMagic};
    if (!isset(\$__bt_magic[\$line])) {
        \$__bt_magic[\$line] = [
            'line' => \$line,
            'hits' => 0,
            'values' => [],
            'elapsed_ms' => 0.0,
        ];
    }
    \$__bt_magic[\$line]['hits']++;
    \$__bt_magic[\$line]['elapsed_ms'] = round((microtime(true) - \$__bt_exec_start) * 1000, 2);
    if (count(\$__bt_magic[\$line]['values']) < \$maxHits) {
        \$__bt_magic[\$line]['values'][] = \$__bt_serialize(\$val);
    }
    return \$val;
};
\$GLOBALS['__bt_record_magic'] = \$__bt_record_magic;

\$__bt_boot_ms = round((microtime(true) - \$__bt_boot_start) * 1000, 2);

// Emit structured JSON even on `dd()`, `exit()`, or fatal errors
\$__bt_emit = static function () use (
    &\$__bt_emitted,
    &\$__bt_tx_started,
    &\$__bt_tx_rolled_back,
    &\$__bt_exec_start,
    &\$__bt_boot_ms,
    &\$__bt_laravel_booted,
    &\$__bt_laravel_version,
    &\$__bt_app_env,
    &\$__bt_boot_error,
    &\$__bt_cwd,
    &\$__bt_result,
    &\$__bt_has_result,
    &\$__bt_dumps,
    &\$__bt_queries,
    &\$__bt_magic,
    &\$__bt_exception,
    &\$__bt_body_base_line,
    \$__bt_serialize
): void {
    if (\$__bt_emitted) {
        return;
    }
    \$__bt_emitted = true;

    \$execMs = \$__bt_exec_start > 0 ? round((microtime(true) - \$__bt_exec_start) * 1000, 2) : 0.0;

    \$stdout = '';
    while (ob_get_level() > 0) {
        \$stdout = ob_get_clean() . \$stdout;
    }

    // Roll back sandbox transaction if enabled
    if (\$__bt_tx_started && class_exists('Illuminate\\\\Support\\\\Facades\\\\DB')) {
        try {
            while (\\Illuminate\\Support\\Facades\\DB::transactionLevel() > 0) {
                \\Illuminate\\Support\\Facades\\DB::rollBack();
            }
            \$__bt_tx_rolled_back = true;
        } catch (\\Throwable \$_) {
        }
    }

    // Check for uncatchable fatal error on shutdown
    if (\$__bt_exception === null) {
        \$lastErr = error_get_last();
        if (\$lastErr !== null && in_array(\$lastErr['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            \$errLine = (int) \$lastErr['line'];
            if (str_contains((string) \$lastErr['file'], 'Standard input code') && \$__bt_body_base_line > 0 && \$errLine > \$__bt_body_base_line) {
                \$errLine -= \$__bt_body_base_line;
            }
            \$__bt_exception = [
                'class' => 'FatalError',
                'message' => (string) \$lastErr['message'],
                'line' => max(1, \$errLine),
                'file' => (string) \$lastErr['file'],
                'trace' => [],
            ];
        }
    }

    // Compute SQL duplicate / N+1 hints
    \$sqlCounts = [];
    \$totalQueryMs = 0.0;
    foreach (\$__bt_queries as \$q) {
        \$sqlCounts[\$q['sql']] = (\$sqlCounts[\$q['sql']] ?? 0) + 1;
        \$totalQueryMs += \$q['time_ms'];
    }
    \$duplicateSqlCount = 0;
    foreach (\$__bt_queries as &\$q) {
        \$occurrences = \$sqlCounts[\$q['sql']] ?? 1;
        \$q['occurrences'] = \$occurrences;
        \$q['is_duplicate'] = \$occurrences > 1;
        if (\$occurrences > 1) {
            \$duplicateSqlCount++;
        }
    }
    unset(\$q);

    \$payload = [
        'ok' => \$__bt_exception === null,
        'meta' => [
            'php_version' => PHP_VERSION,
            'cwd' => \$__bt_cwd,
            'laravel_booted' => \$__bt_laravel_booted,
            'laravel_version' => \$__bt_laravel_version,
            'app_env' => \$__bt_app_env,
            'boot_error' => \$__bt_boot_error,
            'boot_ms' => \$__bt_boot_ms,
            'exec_ms' => \$execMs,
            'memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'tx_rolled_back' => \$__bt_tx_rolled_back,
            'query_count' => count(\$__bt_queries),
            'query_total_ms' => round(\$totalQueryMs, 3),
            'duplicate_query_count' => \$duplicateSqlCount,
        ],
        'has_result' => \$__bt_has_result,
        'result' => \$__bt_has_result ? \$__bt_serialize(\$__bt_result) : null,
        'stdout' => \$stdout,
        'dumps' => \$__bt_dumps,
        'queries' => \$__bt_queries,
        'magic' => array_values(\$__bt_magic),
        'exception' => \$__bt_exception,
    ];

    \$__bt_out = "\\n{$startMarker}\\n" . json_encode(\$payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\\n{$endMarker}\\n";
    if (defined('STDOUT') && is_resource(STDOUT)) {
        fwrite(STDOUT, \$__bt_out);
    } else {
        \$__bt_stdout = @fopen('php://stdout', 'wb');
        if (is_resource(\$__bt_stdout)) {
            fwrite(\$__bt_stdout, \$__bt_out);
            fclose(\$__bt_stdout);
        } else {
            echo \$__bt_out;
        }
    }
};

register_shutdown_function(\$__bt_emit);

// Start Safe Transaction Sandbox if requested
if ({$rollback} && \$__bt_laravel_booted && class_exists('Illuminate\\\\Support\\\\Facades\\\\DB')) {
    try {
        \\Illuminate\\Support\\Facades\\DB::beginTransaction();
        \$__bt_tx_started = true;
    } catch (\\Throwable \$_) {
    }
}

ob_start();
\$__bt_exec_start = microtime(true);

try {
    \$__bt_body_base_line = __LINE__ + 1;
    \$__bt_result = (static function () use (&\$__bt_record_magic) {
{$body}
    })();
    \$__bt_has_result = {$hasReturn};
} catch (\\Throwable \$__bt_ex) {
    \$exLine = \$__bt_ex->getLine();
    \$exFile = \$__bt_ex->getFile();
    if (str_contains(\$exFile, 'Standard input code') && \$exLine > \$__bt_body_base_line) {
        \$exLine -= \$__bt_body_base_line;
        \$exFile = 'Scratchpad';
    }
    \$trace = [];
    foreach (array_slice(\$__bt_ex->getTrace(), 0, 15) as \$frame) {
        \$rawFile = (string) (\$frame['file'] ?? '[internal]');
        \$rawLine = (int) (\$frame['line'] ?? 0);
        if (str_contains(\$rawFile, 'Standard input code') && \$__bt_body_base_line > 0 && \$rawLine <= \$__bt_body_base_line) {
            continue;
        }
        \$fFile = \$rawFile;
        \$fLine = \$rawLine;
        if (str_contains(\$fFile, 'Standard input code') && \$fLine > \$__bt_body_base_line) {
            \$fFile = 'Scratchpad';
            \$fLine -= \$__bt_body_base_line;
        }
        \$fn = (isset(\$frame['class']) ? (\$frame['class'] . (\$frame['type'] ?? '::')) : '') . (\$frame['function'] ?? '');
        if (str_contains(\$fn, '{closure}') || (str_starts_with(\$fn, '{closure:') && str_contains(\$fn, 'Standard input code:' . \$__bt_body_base_line))) {
            continue;
        }
        \$trace[] = [
            'file' => \$fFile,
            'line' => \$fLine,
            'call' => \$fn,
        ];
    }
    \$__bt_exception = [
        'class' => get_class(\$__bt_ex),
        'message' => \$__bt_ex->getMessage(),
        'line' => max(1, \$exLine),
        'file' => \$exFile,
        'trace' => \$trace,
    ];
}

\$__bt_emit();
PHP;
    }

    /**
     * Parse raw process stdout/stderr to extract the structured JSON payload.
     *
     * @return array<string, mixed>
     */
    public static function parseOutput(string $rawStdout, string $rawStderr, int $exitCode, bool $timedOut = false): array
    {
        if ($timedOut) {
            return [
                'ok' => false,
                'meta' => [
                    'php_version' => null,
                    'laravel_booted' => false,
                    'exec_ms' => 0,
                    'memory_mb' => 0,
                    'query_count' => 0,
                ],
                'has_result' => false,
                'result' => null,
                'stdout' => trim($rawStdout),
                'dumps' => [],
                'queries' => [],
                'magic' => [],
                'exception' => [
                    'class' => 'TimeoutException',
                    'message' => 'Execution timed out (possible infinite loop or slow query).',
                    'line' => 1,
                    'file' => 'Scratchpad',
                    'trace' => [],
                ],
            ];
        }

        $startPos = strrpos($rawStdout, self::JSON_START_MARKER);
        $endPos = strrpos($rawStdout, self::JSON_END_MARKER);

        if ($startPos !== false && $endPos !== false && $endPos > $startPos) {
            $jsonStart = $startPos + strlen(self::JSON_START_MARKER);
            $jsonStr = trim(substr($rawStdout, $jsonStart, $endPos - $jsonStart));
            $decoded = json_decode($jsonStr, true);
            if (is_array($decoded)) {
                $prefixOut = trim(substr($rawStdout, 0, $startPos));
                if ($prefixOut !== '') {
                    $decoded['stdout'] = trim($prefixOut . "\n" . ($decoded['stdout'] ?? ''));
                }
                if (trim($rawStderr) !== '' && ($decoded['exception'] ?? null) === null && $exitCode !== 0) {
                    $decoded['stdout'] = trim(($decoded['stdout'] ?? '') . "\n[stderr] " . trim($rawStderr));
                }
                return $decoded;
            }
        }

        // Fallback if PHP failed at syntax parse phase before script started
        $combinedErr = trim($rawStderr !== '' ? $rawStderr : $rawStdout);
        $parsedLine = 1;
        if (preg_match('/on line\s+(\d+)/i', $combinedErr, $m)) {
            $parsedLine = max(1, (int) $m[1]);
        }

        return [
            'ok' => false,
            'meta' => [
                'php_version' => null,
                'laravel_booted' => false,
                'exec_ms' => 0,
                'memory_mb' => 0,
                'query_count' => 0,
            ],
            'has_result' => false,
            'result' => null,
            'stdout' => '',
            'dumps' => [],
            'queries' => [],
            'magic' => [],
            'exception' => [
                'class' => 'ParseOrProcessError',
                'message' => $combinedErr !== '' ? $combinedErr : sprintf('PHP process exited with code %d.', $exitCode),
                'line' => $parsedLine,
                'file' => 'Scratchpad',
                'trace' => [],
            ],
        ];
    }
}
