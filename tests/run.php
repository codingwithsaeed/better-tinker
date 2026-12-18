<?php

declare(strict_types=1);

/**
 * Zero-dependency Better Tinker test suite.
 * Run with: php tests/run.php
 */

$rootDir = dirname(__DIR__);

spl_autoload_register(static function (string $class) use ($rootDir): void {
    $prefix = 'BetterTinker\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $rootDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use BetterTinker\Engine\CodeTransformer;
use BetterTinker\Engine\DockerRunner;
use BetterTinker\Engine\Introspector;
use BetterTinker\Engine\LocalRunner;
use BetterTinker\Engine\PayloadGenerator;
use BetterTinker\Http\ApiController;
use BetterTinker\Support\Cache;
use BetterTinker\Support\Http;
use BetterTinker\Support\Storage;

$passed = 0;
$failed = 0;
$skipped = 0;

function btAssert(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

function btRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            btRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

echo "1. PHP Syntax Checks\n";
$phpFiles = [$rootDir . '/router.php', $rootDir . '/bin/better-tinker'];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootDir . '/src', FilesystemIterator::SKIP_DOTS));
foreach ($it as $fileInfo) {
    if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
        $phpFiles[] = $fileInfo->getPathname();
    }
}
sort($phpFiles);
foreach ($phpFiles as $file) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    $rel = ltrim(str_replace($rootDir, '', $file), '/');
    btAssert($code === 0, "php -l {$rel}");
}

echo "\n2. JS Syntax Checks\n";
$nodeCandidates = ['node', '/opt/homebrew/bin/node', '/usr/local/bin/node'];
$homeDir = getenv('HOME') ?: '';
if ($homeDir !== '') {
    $nvmNodes = glob($homeDir . '/.nvm/versions/node/*/bin/node') ?: [];
    rsort($nvmNodes);
    foreach ($nvmNodes as $nvmNode) {
        $nodeCandidates[] = $nvmNode;
    }
}
$nodeBin = null;
foreach ($nodeCandidates as $candidate) {
    if ($candidate === 'node') {
        $probe = [];
        $probeCode = 1;
        @exec('command -v node 2>/dev/null', $probe, $probeCode);
        if ($probeCode === 0 && !empty($probe[0]) && is_executable($probe[0])) {
            $nodeBin = trim($probe[0]);
            break;
        }
    } elseif (is_executable($candidate)) {
        $nodeBin = $candidate;
        break;
    }
}

$jsFiles = glob($rootDir . '/public/assets/*.js');
if ($nodeBin === null) {
    $skipped += count($jsFiles);
    echo "  [SKIP] node binary not found in PATH; skipped JS syntax checks\n";
} else {
    foreach ($jsFiles as $jsFile) {
        $relJs = substr($jsFile, strlen($rootDir) + 1);
        $out = [];
        $code = 0;
        exec(escapeshellarg($nodeBin) . ' -c ' . escapeshellarg($jsFile) . ' 2>&1', $out, $code);
        btAssert($code === 0, "node -c {$relJs}");
    }
}

echo "\n3. CodeTransformer Tests\n";
$transformer = new CodeTransformer();

$emptyRes = $transformer->transform("   \n\t  ");
btAssert($emptyRes['isEmpty'] === true, 'Empty input returns isEmpty=true');

$leadingWs = $transformer->transform("\n\n<?php\n\$a = 1;\n\$a + 2");
btAssert(
    $leadingWs['isEmpty'] === false
    && $leadingWs['hasReturn'] === true
    && str_contains($leadingWs['body'], 'return')
    && str_contains($leadingWs['body'], '$a + 2'),
    'Leading blank lines before <?php transform and auto-return last expression'
);

$shortEcho = $transformer->transform('<?= 1 + 2');
btAssert(
    $shortEcho['isEmpty'] === false && $shortEcho['hasReturn'] === true && str_contains($shortEcho['body'], 'return'),
    'Short echo tag <?= transforms cleanly with auto-return'
);

$matchRes = $transformer->transform("<?php\n\$x = 2;\nmatch (\$x) {\n    1 => 'a',\n    default => 'b',\n}");
btAssert(
    $matchRes['hasReturn'] === true && str_contains($matchRes['body'], 'return match'),
    'Trailing match expression without semicolon auto-returns'
);

$magicRes = $transformer->transform("<?php\n\$x = 5 + 2; //?");
btAssert(!empty($magicRes['magicLines']), 'Magic comment //? records magic line numbers');

echo "\n4. Storage Atomic Persistence Tests\n";
$tmpStorage = sys_get_temp_dir() . '/bt_test_storage_' . bin2hex(random_bytes(4));
try {
    $storage = new Storage($tmpStorage);
    $storage->save([
        'preferences' => ['theme' => 'light', 'fontSize' => 15],
        'savedSnippets' => [['id' => 's1', 'title' => 'Test', 'code' => '<?php 1 + 1;']],
    ]);
    $reloaded = (new Storage($tmpStorage))->load();
    btAssert(($reloaded['preferences']['theme'] ?? null) === 'light', 'Storage persists preferences atomically');
    btAssert(($reloaded['savedSnippets'][0]['title'] ?? null) === 'Test', 'Storage persists savedSnippets atomically');

    $first = ['code' => '1', 'targetLabel' => 'local', 'id' => 'old'];
    $repeat = array_replace($first, ['id' => 'new']);
    $otherTarget = array_replace($repeat, ['targetLabel' => 'container']);
    $otherCode = array_replace($otherTarget, ['code' => '2']);
    foreach ([$first, $repeat, $otherTarget, $otherCode, $first] as $entry) {
        $storage->appendHistory($entry);
    }
    btAssert(
        $storage->load()['history'] === [$first, $otherCode, $otherTarget, $repeat],
        'History replaces consecutive duplicates and preserves distinct entries and later repeats'
    );
} finally {
    btRemoveDir($tmpStorage);
}

echo "\n5. LocalRunner & Payload Execution Tests\n";
$runner = new LocalRunner(10);
$pg = new PayloadGenerator();

$transformedOk = $transformer->transform("<?php\necho \"ok-42\";\n6 * 7;");
$payloadOk = $pg->generate($transformedOk);
$execOk = $runner->run($payloadOk, null, PHP_BINARY);
btAssert(($execOk['ok'] ?? false) === true, 'LocalRunner executes valid generated payload successfully');
btAssert(str_contains((string) ($execOk['stdout'] ?? ''), 'ok-42'), 'LocalRunner captures stdout (ok-42)');
btAssert(($execOk['has_result'] ?? false) === true && ($execOk['result'] ?? null) === 42, 'LocalRunner captures return value (42)');

$execExit7 = $runner->run('<?php exit(7);', null, PHP_BINARY);
btAssert(
    ($execExit7['ok'] ?? true) === false
    && str_contains((string) ($execExit7['exception']['message'] ?? ''), 'exited with code 7'),
    'LocalRunner captures child exit code 7 before proc_close()'
);

echo "\n6. DockerRunner Input Validation Tests\n";
$docker = new DockerRunner();
foreach ([
    [' ', null, null, 'Please select a running Docker container first.'],
    ['--privileged', null, null, 'Invalid Docker container name.'],
    ['bad container', null, null, 'Invalid Docker container name.'],
    ['app', '--evil', null, 'Invalid Docker working directory.'],
    ['app', "/var/\0www", null, 'Invalid Docker working directory.'],
    ['app', null, '-r', 'Invalid PHP binary path for container.'],
    ['app', null, 'php cli', 'Invalid PHP binary path for container.'],
] as [$container, $workdir, $phpBin, $message]) {
    $result = $docker->run('', $container, $workdir, $phpBin);
    btAssert($result['ok'] === false && $result['exception']['message'] === $message, $message);
}

echo "\n7. ApiController Symbol Cache, Origin & Header Guard Tests\n";
$tmpApiStorage = sys_get_temp_dir() . '/bt_test_api_' . bin2hex(random_bytes(4));
$savedServer = $_SERVER;
try {
    $controller = new ApiController([
        'storage_dir' => $tmpApiStorage,
        'max_history_items' => 10,
        'default_timeout_seconds' => 10,
    ]);
    rmdir($tmpApiStorage);
    $symbolsMethod = new ReflectionMethod(ApiController::class, 'getPhpBuiltinSymbols');
    $symbolsMethod->setAccessible(true);
    $symbols = $symbolsMethod->invoke($controller);
    btAssert(
        in_array('strlen', array_column($symbols['functions'], 'name'), true)
        && in_array('stdClass', $symbols['classes'], true)
        && !empty($symbols['constants']) && is_array($symbols['constants']),
        'Built-in symbols include functions, classes and constants'
    );
    $cacheFile = $tmpApiStorage . '/php_symbols_' . PHP_VERSION . '.json';
    btAssert(
        is_file($cacheFile) && json_decode((string) file_get_contents($cacheFile), true) === $symbols,
        'Symbol cache recreates its directory and stores the complete JSON payload'
    );
    btAssert(glob($tmpApiStorage . '/*.tmp.*') === [], 'Symbol cache leaves no temporary files');

    $refMethod = new ReflectionMethod(ApiController::class, 'isAuthorizedRequest');
    $refMethod->setAccessible(true);

    unset($_SERVER['HTTP_X_BETTER_TINKER'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_HOST']);
    btAssert($refMethod->invoke($controller) === false, 'Rejects request missing X-Better-Tinker header');

    $_SERVER['HTTP_X_BETTER_TINKER'] = '1';
    unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_HOST']);
    btAssert($refMethod->invoke($controller) === true, 'Allows request with X-Better-Tinker: 1 and no Origin');

    $_SERVER['HTTP_X_BETTER_TINKER'] = '1';
    $_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:4040';
    $_SERVER['HTTP_HOST'] = '127.0.0.1:4040';
    btAssert($refMethod->invoke($controller) === true, 'Allows same-origin request matching Host');

    $_SERVER['HTTP_X_BETTER_TINKER'] = '1';
    $_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
    $_SERVER['HTTP_HOST'] = '127.0.0.1:4040';
    btAssert($refMethod->invoke($controller) === false, 'Rejects cross-origin request mismatched against Host');
} finally {
    $_SERVER = $savedServer;
    btRemoveDir($tmpApiStorage);
}

echo "\n8. Router Security & MIME Checks\n";
$routerSrc = (string) file_get_contents($rootDir . '/router.php');
btAssert(
    str_contains($routerSrc, 'rtrim($publicDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR'),
    'router.php uses directory-boundary-safe prefix check'
);
btAssert(
    str_contains($routerSrc, "'ttf' => 'font/ttf'")
    && str_contains($routerSrc, "'woff' => 'font/woff'")
    && str_contains($routerSrc, "'woff2' => 'font/woff2'"),
    'router.php serves Monaco font MIME types (ttf, woff, woff2)'
);

btAssert(str_contains($routerSrc, "'svg' => 'image/svg+xml'"), 'router.php serves the SVG MIME type');
foreach ([
    'public/favicon.svg',
    'public/assets/brand/logo-mark.svg',
    'public/assets/brand/wordmark-dark.svg',
    'public/assets/brand/wordmark-light.svg',
    'docs/assets/banner-dark.svg',
    'docs/assets/banner-light.svg',
    'docs/assets/social-preview.svg',
] as $asset) {
    btAssert(is_file($rootDir . '/' . $asset), "Brand asset exists: $asset");
}

echo "\n9. LocalRunner Cancellation Tests\n";
btAssert(LocalRunner::cancel('../bad') === false, 'Rejects invalid cancellation ID');
btAssert(LocalRunner::cancel('nonexistent_run_123') === false, 'Cancelling an unknown run returns false');

$runId = 'test_' . bin2hex(random_bytes(8));
$pidFile = sys_get_temp_dir() . '/better-tinker-run-' . $runId . '.pid';
$cancelFile = sys_get_temp_dir() . '/better-tinker-cancel-' . $runId;
$workerCode = <<<'PHP'
require 'src/Engine/LocalRunner.php';
require 'src/Engine/PayloadGenerator.php';
require 'src/Support/EnvFinder.php';

$runner = new BetterTinker\Engine\LocalRunner();
echo json_encode($runner->run('<?php sleep(10);', null, PHP_BINARY, 15, $argv[1]));
PHP;

$worker = proc_open([PHP_BINARY, '-r', $workerCode, $runId], [1 => ['pipe', 'w']], $pipes, $rootDir);
btAssert(is_resource($worker), 'Starts cancellation test worker');
if (is_resource($worker)) {
    for ($i = 0; $i < 80; $i++) {
        if (is_file($pidFile) && (int) file_get_contents($pidFile) > 0) {
            break;
        }
        usleep(25000);
    }
    btAssert(LocalRunner::cancel($runId), 'Cancels a running PHP process');
    $result = json_decode((string) stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    btAssert(proc_close($worker) === 0, 'Cancellation test worker exits cleanly');
    btAssert(($result['ok'] ?? null) === false, 'Cancelled execution reports failure');
    btAssert(($result['exception']['class'] ?? null) === 'ExecutionCancelledException', 'Reports cancellation exception class');
    btAssert(($result['exception']['message'] ?? null) === 'Execution cancelled by user.', 'Reports cancellation message');
    clearstatcache();
    btAssert(!file_exists($pidFile) && !file_exists($cancelFile), 'Runner removes PID file and cancellation marker');
}

echo "\n10. HTTP ETag Matching Tests\n";
btAssert(Http::etagMatches('W/"abc-123"', 'W/"abc-123"'), 'Matches identical weak ETags');
btAssert(Http::etagMatches('"abc-123"', 'W/"abc-123"'), 'Weak comparison ignores the W/ prefix');
btAssert(Http::etagMatches('"other", W/"abc-123"', 'W/"abc-123"'), 'Matches one tag in a comma-separated list');
btAssert(Http::etagMatches('*', 'W/"abc-123"'), 'Matches the * wildcard');
btAssert(!Http::etagMatches('"other"', 'W/"abc-123"'), 'Rejects non-matching ETags');
btAssert(!Http::etagMatches('', 'W/"abc-123"'), 'Rejects an empty header');

echo "\n11. Cache Prune Safety Tests\n";
$tmpCache = sys_get_temp_dir() . '/bt_test_cache_' . bin2hex(random_bytes(4));
try {
    Cache::useDirectory($tmpCache);
    @mkdir($tmpCache, 0775, true);
    // User state that must never be pruned, even though it lives next to the cache.
    file_put_contents($tmpCache . '/studio_state.json', '{"preferences":{}}');
    file_put_contents($tmpCache . '/php_symbols_8.4.28.json', '{"functions":[]}');
    file_put_contents($tmpCache . '/notes.json', '{"expires":1}');
    // One expired and one live real cache entry.
    $expiredEntry = $tmpCache . '/docker-available-abc-0123456789ab.json';
    $liveEntry = $tmpCache . '/docker-containers-def-fedcba987654.json';
    file_put_contents($expiredEntry, json_encode(['expires' => time() - 10, 'value' => true]));
    file_put_contents($liveEntry, json_encode(['expires' => time() + 600, 'value' => []]));

    Cache::prune();

    btAssert(is_file($tmpCache . '/studio_state.json'), 'Cache::prune() keeps studio_state.json');
    btAssert(is_file($tmpCache . '/php_symbols_8.4.28.json'), 'Cache::prune() keeps php_symbols_*.json');
    btAssert(is_file($tmpCache . '/notes.json'), 'Cache::prune() keeps unrelated JSON files');
    btAssert(!is_file($expiredEntry), 'Cache::prune() removes expired cache entries');
    btAssert(is_file($liveEntry), 'Cache::prune() keeps live cache entries');
} finally {
    btRemoveDir($tmpCache);
}

echo "\n12. Docker Inspect Parsing Tests\n";
$parseInspect = new ReflectionMethod(DockerRunner::class, 'parseInspectOutput');
$parseInspect->setAccessible(true);
$inspectIds = ['abc123def456', 'deadbeef0000'];
btAssert(
    $parseInspect->invoke(null, ['abc123def4567890|/var/www/html', 'deadbeef0000aaaa|/app'], $inspectIds)
    === ['abc123def456' => '/var/www/html', 'deadbeef0000' => '/app'],
    'Parses workdirs for all valid container IDs'
);
btAssert(
    $parseInspect->invoke(null, ['abc123def4567890|/var/www/html'], $inspectIds)
    === ['abc123def456' => '/var/www/html'],
    'Keeps valid entries when another container disappeared mid-inspect'
);
btAssert($parseInspect->invoke(null, [], $inspectIds) === [], 'Returns an empty map when inspect printed nothing');
btAssert($parseInspect->invoke(null, ['abc123def4567890|/'], $inspectIds) === [], 'Ignores root workdirs');

echo "\n13. Introspector Fingerprint Tests\n";
$tmpProject = sys_get_temp_dir() . '/bt_test_project_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpProject . '/app/Models', 0775, true);
    @mkdir($tmpProject . '/routes', 0775, true);
    file_put_contents($tmpProject . '/artisan', '<?php');
    file_put_contents($tmpProject . '/app/Models/User.php', '<?php class User {}');
    file_put_contents($tmpProject . '/routes/web.php', '<?php');
    $fingerprintTarget = ['driver' => 'local', 'projectPath' => $tmpProject];
    $fp1 = Introspector::targetFingerprint($fingerprintTarget);
    $fp2 = Introspector::targetFingerprint($fingerprintTarget);
    btAssert($fp1 === $fp2, 'Fingerprint is stable across repeated scans');

    touch($tmpProject . '/routes/web.php', time() + 30);
    clearstatcache();
    $fp3 = Introspector::targetFingerprint($fingerprintTarget);
    btAssert($fp1 !== $fp3, 'Fingerprint changes when a routes/ file changes');

    btAssert(
        Introspector::targetFingerprint(['driver' => 'docker', 'dockerContainer' => 'app', 'dockerWorkdir' => '/var/www/html']) !== $fp1,
        'Docker target fingerprint is distinct from local'
    );
} finally {
    btRemoveDir($tmpProject);
}

echo "\n14. Introspection Cache Refresh Tests\n";
$tmpIntroStorage = sys_get_temp_dir() . '/bt_test_intro_' . bin2hex(random_bytes(4));
try {
    $introController = new ApiController([
        'storage_dir' => $tmpIntroStorage,
        'max_history_items' => 10,
        'default_timeout_seconds' => 10,
    ]);
    $introspectMethod = new ReflectionMethod(ApiController::class, 'introspect');
    $introspectMethod->setAccessible(true);
    $introTarget = ['driver' => 'local', 'projectPath' => ''];
    $introKey = 'introspection-' . Introspector::targetFingerprint($introTarget);
    Cache::set($introKey, ['marker' => 'cached-sentinel'], 600);

    $fromCache = $introspectMethod->invoke($introController, $introTarget);
    btAssert(($fromCache['marker'] ?? null) === 'cached-sentinel', 'Introspection serves the cached payload when refresh is absent');

    $fresh = $introspectMethod->invoke($introController, $introTarget + ['refresh' => true]);
    btAssert(
        !isset($fresh['marker']) && ($fresh['ok'] ?? false) === true,
        'Introspection with refresh=1 bypasses the cache'
    );
} finally {
    btRemoveDir($tmpIntroStorage);
}

echo "\nSummary: {$passed} passed, {$failed} failed, {$skipped} skipped.\n";
exit($failed === 0 ? 0 : 1);
