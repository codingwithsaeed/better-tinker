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
use BetterTinker\Support\Auth;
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

$execNoRunId = LocalRunner::runProcess([PHP_BINARY, '-r', 'exit(9);'], '', sys_get_temp_dir(), 10, null);
btAssert(
    ($execNoRunId['ok'] ?? true) === false
    && str_contains((string) ($execNoRunId['exception']['message'] ?? ''), 'exited with code 9'),
    'LocalRunner::runProcess captures fast exit code 9 even when runId is null'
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
$pidFileMethod = new ReflectionMethod(LocalRunner::class, 'pidFile');
$pidFileMethod->setAccessible(true);
$cancelFileMethod = new ReflectionMethod(LocalRunner::class, 'cancelFile');
$cancelFileMethod->setAccessible(true);
$pidFile = $pidFileMethod->invoke(null, $runId);
$cancelFile = $cancelFileMethod->invoke(null, $runId);
btAssert(is_string($pidFile) && is_string($cancelFile), 'Run files live in a private directory');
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
        if (is_file($pidFile)) {
            $meta = json_decode((string) file_get_contents($pidFile), true);
            if ((int) ($meta['pid'] ?? 0) > 0) {
                break;
            }
        }
        usleep(25000);
    }
    clearstatcache();
    btAssert((fileperms(dirname((string) $pidFile)) & 0777) === 0700, 'Run directory is 0700');
    btAssert(is_file($pidFile) && (fileperms($pidFile) & 0777) === 0600, 'PID file is 0600');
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
    $staleOrphanLock = $tmpCache . '/introspection-old-0123456789ab.json.lock';
    $freshOrphanLock = $tmpCache . '/introspection-new-abcdef012345.json.lock';
    $liveEntryLock = $tmpCache . '/docker-containers-def-fedcba987654.json.lock';
    $stateLock = $tmpCache . '/studio_state.json.lock';
    file_put_contents($expiredEntry, json_encode(['expires' => time() - 10, 'value' => true]));
    file_put_contents($liveEntry, json_encode(['expires' => time() + 600, 'value' => []]));
    file_put_contents($staleOrphanLock, '');
    touch($staleOrphanLock, time() - 120);
    file_put_contents($freshOrphanLock, '');
    file_put_contents($liveEntryLock, '');
    touch($liveEntryLock, time() - 120);
    file_put_contents($stateLock, '');
    touch($stateLock, time() - 120);

    Cache::prune();

    btAssert(is_file($tmpCache . '/studio_state.json'), 'Cache::prune() keeps studio_state.json');
    btAssert(is_file($tmpCache . '/php_symbols_8.4.28.json'), 'Cache::prune() keeps php_symbols_*.json');
    btAssert(is_file($tmpCache . '/notes.json'), 'Cache::prune() keeps unrelated JSON files');
    btAssert(!is_file($expiredEntry), 'Cache::prune() removes expired cache entries');
    btAssert(is_file($liveEntry), 'Cache::prune() keeps live cache entries');
    btAssert(!is_file($staleOrphanLock), 'Cache::prune() removes stale orphaned cache lock files');
    btAssert(is_file($freshOrphanLock), 'Cache::prune() keeps fresh orphaned cache lock files');
    btAssert(is_file($liveEntryLock), 'Cache::prune() keeps lock files for live cache entries');
    btAssert(is_file($stateLock), 'Cache::prune() keeps non-cache lock files like studio_state.json.lock');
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

echo "\n15. Storage Patch Merge Tests\n";
$tmpState = sys_get_temp_dir() . '/bt_test_state_' . bin2hex(random_bytes(4));
try {
    $store = new Storage($tmpState, 10);
    $initial = $store->save([
        'tabs' => [
            ['id' => 'tab-1', 'title' => 'A', 'code' => '<?php // a', 'updatedAt' => 1000],
            ['id' => 'tab-2', 'title' => 'B', 'code' => '<?php // b', 'updatedAt' => 1000],
        ],
        'preferences' => ['theme' => 'dark', 'fontSize' => 13],
    ]);
    btAssert($initial['rev'] === 1, 'First save starts at rev 1');

    // Two windows loaded the same snapshot and save stale edits.
    $store->save(['changes' => [
        'tabs' => [['id' => 'tab-1', 'title' => 'A', 'code' => '<?php // edited by one', 'updatedAt' => 2000]],
        'preferences' => ['theme' => 'light'],
    ]]);
    $store->save(['changes' => [
        'tabs' => [['id' => 'tab-2', 'title' => 'B', 'code' => '<?php // edited by two', 'updatedAt' => 2000]],
        'preferences' => ['fontSize' => 18],
    ]]);

    $merged = $store->load();
    $byId = [];
    foreach ($merged['tabs'] as $tab) {
        $byId[$tab['id']] = $tab;
    }
    btAssert(($byId['tab-1']['code'] ?? '') === '<?php // edited by one', 'Keeps window one tab edit');
    btAssert(($byId['tab-2']['code'] ?? '') === '<?php // edited by two', 'Keeps window two tab edit');
    btAssert(
        ($merged['preferences']['theme'] ?? '') === 'light' && ($merged['preferences']['fontSize'] ?? 0) === 18,
        'Merges preference keys from both windows'
    );
    btAssert($merged['rev'] === 3, 'Each save increments rev');

    // A late-arriving older save must not overwrite a newer edit.
    $store->save(['changes' => [
        'tabs' => [['id' => 'tab-1', 'title' => 'A', 'code' => '<?php // stale', 'updatedAt' => 1500]],
    ]]);
    $afterStale = $store->load();
    $staleTab = null;
    foreach ($afterStale['tabs'] as $tab) {
        if ($tab['id'] === 'tab-1') {
            $staleTab = $tab;
        }
    }
    btAssert(($staleTab['code'] ?? '') === '<?php // edited by one', 'Ignores a late-arriving older tab write');

    $store->save(['changes' => ['tabs' => [], 'removedTabIds' => ['tab-2']]]);
    $afterDelete = $store->load();
    btAssert(
        count($afterDelete['tabs']) === 1 && $afterDelete['tabs'][0]['id'] === 'tab-1',
        'Removes a deleted tab without touching the others'
    );

    $store->save(['changes' => [
        'tabs' => [['id' => 'tab-3', 'title' => 'C', 'code' => '<?php // c', 'updatedAt' => 3000]],
    ]]);
    $store->save(['changes' => ['removedTabIds' => ['tab-1']]]);
    $afterRemovedOnly = $store->load();
    btAssert(
        count($afterRemovedOnly['tabs']) === 1 && $afterRemovedOnly['tabs'][0]['id'] === 'tab-3',
        'Removes a deleted tab even when changes omits the tabs array'
    );

    $store->save(['changes' => ['defaultsSeeded' => true]]);
    btAssert($store->load()['defaults_seeded'] === true, 'Persists the one-way defaultsSeeded marker');
} finally {
    btRemoveDir($tmpState);
}

echo "\n16. Storage & Cache Permission Tests\n";
$tmpPerm = sys_get_temp_dir() . '/bt_test_perm_' . bin2hex(random_bytes(4));
try {
    $store = new Storage($tmpPerm, 10);
    $store->save(['preferences' => ['theme' => 'dark']]);
    clearstatcache();
    btAssert((fileperms($tmpPerm) & 0777) === 0700, 'Storage directory is 0700');
    btAssert((fileperms($tmpPerm . '/studio_state.json') & 0777) === 0600, 'Studio state file is 0600');
    btAssert((fileperms($tmpPerm . '/studio_state.json.lock') & 0777) === 0600, 'Lock file is 0600');

    $cachePermDir = $tmpPerm . '/cache';
    Cache::useDirectory($cachePermDir);
    Cache::set('perm-test', ['ok' => true], 60);
    clearstatcache();
    $cacheFiles = glob($cachePermDir . '/perm-test-*.json') ?: [];
    btAssert((fileperms($cachePermDir) & 0777) === 0700, 'Cache directory is 0700');
    btAssert($cacheFiles !== [] && (fileperms($cacheFiles[0]) & 0777) === 0600, 'Cache entries are 0600');
} finally {
    btRemoveDir($tmpPerm);
}

echo "\n17. Storage Write Failure Tests\n";
$tmpFail = sys_get_temp_dir() . '/bt_test_fail_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpFail . '/blocked', 0700, true);
    // The destination cannot be replaced by rename(), and the direct-write
    // fallback fails too because it is a directory.
    @mkdir($tmpFail . '/blocked/studio_state.json', 0700, true);
    $failingStore = new Storage($tmpFail . '/blocked', 10);
    $threw = false;
    try {
        $failingStore->save(['preferences' => ['theme' => 'light']]);
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    btAssert($threw, 'save() reports a failure when the state cannot be written');
    btAssert(glob($tmpFail . '/blocked/*.tmp.*') === [], 'Failed writes leave no temp files behind');
} finally {
    btRemoveDir($tmpFail);
}

echo "\n18. HTTP Integration Tests\n";
$serverStorage = sys_get_temp_dir() . '/bt_test_http_' . bin2hex(random_bytes(4));
$serverPort = random_int(20000, 45000);
$serverProc = null;
try {
    @mkdir($serverStorage, 0700, true);
    $serverLog = $serverStorage . '/server.log';
    $authToken = 'integration-token-' . bin2hex(random_bytes(8));
    $serverEnv = getenv();
    $serverEnv['BETTER_TINKER_STORAGE_DIR'] = $serverStorage;
    // Bind loopback but tell the app it listens publicly: exercises the token
    // gate without opening a real non-loopback socket in tests.
    $serverEnv['BETTER_TINKER_HOST'] = '0.0.0.0';
    $serverEnv['BETTER_TINKER_TOKEN'] = $authToken;
    $serverEnv['BETTER_TINKER_DEFAULT_PATH'] = $rootDir;
    $serverEnv['BETTER_TINKER_PORT'] = (string) $serverPort;
    $serverProc = @proc_open(
        [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-S', '127.0.0.1:' . $serverPort, '-t', $rootDir . '/public', $rootDir . '/router.php'],
        [1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
        $serverPipes,
        $rootDir,
        $serverEnv
    );

    $ready = false;
    if (is_resource($serverProc)) {
        for ($i = 0; $i < 100; $i++) {
            $fp = @fsockopen('127.0.0.1', $serverPort, $errno, $errstr, 0.1);
            if (is_resource($fp)) {
                fclose($fp);
                $ready = true;
                break;
            }
            usleep(100000);
        }
    }

    if (!$ready) {
        $skipped += 25;
        echo "  [SKIP] PHP built-in server could not start; skipping HTTP integration tests\n";
    } else {
        $http = static function (string $path, string $method = 'GET', array $headers = [], ?string $body = null, bool $follow = true) use ($serverPort, $authToken): array {
            // Authenticated by default; individual tests override the header.
            $headers += ['X-Better-Tinker-Token' => $authToken];
            $headerLines = [];
            foreach ($headers as $name => $value) {
                $headerLines[] = $name . ': ' . $value;
            }
            $context = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => $body ?? '',
                'ignore_errors' => true,
                'follow_location' => $follow ? 1 : 0,
                'timeout' => 15,
            ]]);
            $http_response_header = [];
            $raw = @file_get_contents('http://127.0.0.1:' . $serverPort . $path, false, $context);
            $status = 0;
            $responseHeaders = [];
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status = (int) $m[1];
                    $responseHeaders = [];
                    continue;
                }
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $responseHeaders[strtolower(substr($line, 0, $pos))] = trim(substr($line, $pos + 1));
                }
            }

            return ['status' => $status, 'headers' => $responseHeaders, 'body' => $raw === false ? '' : $raw];
        };

        $status = $http('/api/status');
        $statusBody = json_decode($status['body'], true);
        btAssert($status['status'] === 200, 'GET /api/status returns 200');
        btAssert(($status['headers']['x-content-type-options'] ?? '') === 'nosniff', 'API responses set X-Content-Type-Options');
        btAssert(($statusBody['defaults']['projectPath'] ?? '') === $rootDir, 'GET /api/status returns default environment hints');
        btAssert(!is_file($serverStorage . '/studio_state.json'), 'GET /api/status does not write state');

        $symbols = $http('/api/symbols');
        $etag = $symbols['headers']['etag'] ?? '';
        btAssert($symbols['status'] === 200 && $etag !== '', 'GET /api/symbols returns 200 with an ETag');
        btAssert(($symbols['headers']['vary'] ?? '') === 'Accept-Encoding', 'Symbols 200 response varies on Accept-Encoding');

        $notModified = $http('/api/symbols', 'GET', ['If-None-Match' => $etag]);
        btAssert($notModified['status'] === 304 && $notModified['body'] === '', 'GET /api/symbols returns 304 for a matching ETag');
        btAssert(($notModified['headers']['vary'] ?? '') === 'Accept-Encoding', 'Symbols 304 response keeps Vary: Accept-Encoding');

        $miss = $http('/api/symbols', 'GET', ['If-None-Match' => '"nope"']);
        btAssert($miss['status'] === 200, 'GET /api/symbols returns 200 for a non-matching ETag');

        $asset = $http('/assets/app.js', 'GET', ['Accept-Encoding' => 'gzip']);
        btAssert(
            $asset['status'] === 200 && ($asset['headers']['content-encoding'] ?? '') === 'gzip',
            'Static assets are served gzip-encoded when accepted'
        );

        $forbidden = $http('/api/state', 'POST', ['Content-Type' => 'application/json'], '{"preferences":{}}');
        btAssert($forbidden['status'] === 403, 'POST without X-Better-Tinker is rejected with 403');

        $badDriver = $http('/api/introspect', 'POST', ['Content-Type' => 'application/json', 'X-Better-Tinker' => '1'], '{"driver":"bogus"}');
        btAssert($badDriver['status'] === 422, 'Invalid driver is rejected with 422');

        $badShape = $http('/api/state', 'POST', ['Content-Type' => 'application/json', 'X-Better-Tinker' => '1'], '{"tabs":"nope"}');
        btAssert($badShape['status'] === 422, 'Invalid state shape is rejected with 422');

        $patch = $http('/api/state', 'POST', ['Content-Type' => 'application/json', 'X-Better-Tinker' => '1'], '{"changes":{"preferences":{"theme":"light"}}}');
        $patchBody = json_decode($patch['body'], true);
        btAssert(
            $patch['status'] === 200 && ($patchBody['state']['preferences']['theme'] ?? '') === 'light',
            'PATCH save persists a preference change'
        );

        $seed = $http('/api/state', 'POST', ['Content-Type' => 'application/json', 'X-Better-Tinker' => '1'], '{"changes":{"defaultsSeeded":true}}');
        $stateOnDisk = json_decode((string) @file_get_contents($serverStorage . '/studio_state.json'), true);
        btAssert(
            $seed['status'] === 200 && ($stateOnDisk['defaults_seeded'] ?? false) === true,
            'defaultsSeeded marker is persisted through the API'
        );

        $intro = $http('/api/introspect', 'POST', ['Content-Type' => 'application/json', 'X-Better-Tinker' => '1'], (string) json_encode(['driver' => 'local', 'projectPath' => $rootDir]));
        $introBody = json_decode($intro['body'], true);
        btAssert(
            $intro['status'] === 200 && ($introBody['ok'] ?? false) === true && ($introBody['is_laravel'] ?? null) === false,
            'POST /api/introspect works for a non-Laravel project'
        );

        $unauthorized = $http('/api/status', 'GET', ['X-Better-Tinker-Token' => '']);
        $unauthJson = json_decode($unauthorized['body'], true);
        btAssert(
            $unauthorized['status'] === 401
            && str_starts_with($unauthorized['headers']['content-type'] ?? '', 'application/json')
            && is_array($unauthJson)
            && ($unauthJson['ok'] ?? true) === false,
            'GET /api/status returns JSON 401 on non-loopback binds'
        );

        $queryApiStatus = $http('/api/status?token=' . rawurlencode($authToken), 'GET', ['X-Better-Tinker-Token' => ''], null, false);
        $queryApiStatusBody = json_decode($queryApiStatus['body'], true);
        btAssert(
            $queryApiStatus['status'] === 200 && ($queryApiStatusBody['ok'] ?? false) === true,
            'GET /api/status?token= authenticates directly without redirecting'
        );

        $queryApiExec = $http(
            '/api/execute?token=' . rawurlencode($authToken),
            'POST',
            ['Content-Type' => 'application/json', 'X-Better-Tinker' => '1', 'X-Better-Tinker-Token' => ''],
            (string) json_encode(['code' => "\n\n<?php\n\$a = 7; //?\n\$a", 'recordHistory' => false]),
            false
        );
        $queryApiExecBody = json_decode($queryApiExec['body'], true);
        btAssert(
            $queryApiExec['status'] === 200
            && ($queryApiExecBody['ok'] ?? false) === true
            && ($queryApiExecBody['result'] ?? null) === 7,
            'POST /api/execute?token= authenticates directly without redirecting'
        );
        btAssert(
            ($queryApiExecBody['magic'][0]['line'] ?? null) === 4,
            'POST /api/execute preserves leading blank lines for //? line numbers'
        );

        $wrongToken = $http('/api/status', 'GET', ['X-Better-Tinker-Token' => 'wrong-token']);
        btAssert($wrongToken['status'] === 401, 'A wrong token is rejected');

        $pageNoToken = $http('/', 'GET', ['X-Better-Tinker-Token' => '']);
        btAssert(
            $pageNoToken['status'] === 401 && str_contains($pageNoToken['body'], 'Access token required'),
            'The HTML page requires the token too'
        );

        $login = $http('/?token=' . rawurlencode($authToken), 'GET', ['X-Better-Tinker-Token' => ''], null, false);
        btAssert(
            $login['status'] === 302 && str_contains($login['headers']['set-cookie'] ?? '', 'better_tinker_token='),
            '?token= sets the session cookie and redirects'
        );

        $evilRedirect = $http('//evil.com/?token=' . rawurlencode($authToken), 'GET', ['X-Better-Tinker-Token' => ''], null, false);
        $evilLoc = $evilRedirect['headers']['location'] ?? '';
        btAssert(
            $evilRedirect['status'] === 302 && str_starts_with($evilLoc, '/') && !str_starts_with($evilLoc, '//'),
            '?token= normalizes leading slashes in redirect Location'
        );

        $viaCookie = $http('/', 'GET', ['X-Better-Tinker-Token' => '', 'Cookie' => 'better_tinker_token=' . $authToken]);
        btAssert($viaCookie['status'] === 200, 'The session cookie authenticates subsequent requests');
    }
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    btRemoveDir($serverStorage);
}

echo "\n19. Fingerprint Coverage Tests\n";
$tmpBig = sys_get_temp_dir() . '/bt_test_big_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpBig . '/app/Models', 0775, true);
    @mkdir($tmpBig . '/bootstrap', 0775, true);
    @mkdir($tmpBig . '/src', 0775, true);
    for ($i = 0; $i < 810; $i++) {
        file_put_contents(sprintf('%s/app/Models/File%04d.php', $tmpBig, $i), '<?php');
    }
    file_put_contents($tmpBig . '/bootstrap/app.php', '<?php');
    file_put_contents($tmpBig . '/src/Service.php', '<?php');
    $bigTarget = ['driver' => 'local', 'projectPath' => $tmpBig];
    $baseFp = Introspector::targetFingerprint($bigTarget);

    // Rank 805 is beyond the old 800-file scan cap.
    touch(sprintf('%s/app/Models/File%04d.php', $tmpBig, 805), time() + 60);
    clearstatcache();
    $afterLate = Introspector::targetFingerprint($bigTarget);
    btAssert($afterLate !== $baseFp, 'Fingerprint sees changes beyond the scan cap');

    file_put_contents($tmpBig . '/app/Models/ZZZExtra.php', '<?php');
    clearstatcache();
    $afterAdd = Introspector::targetFingerprint($bigTarget);
    btAssert($afterAdd !== $afterLate, 'Fingerprint sees files added beyond the scan cap');

    touch($tmpBig . '/bootstrap/app.php', time() + 120);
    clearstatcache();
    $afterBootstrap = Introspector::targetFingerprint($bigTarget);
    btAssert($afterBootstrap !== $afterAdd, 'Fingerprint covers bootstrap/');

    touch($tmpBig . '/src/Service.php', time() + 180);
    clearstatcache();
    btAssert(Introspector::targetFingerprint($bigTarget) !== $afterBootstrap, 'Fingerprint covers src/');
} finally {
    btRemoveDir($tmpBig);
}

echo "\n20. Cache Single-Flight Tests\n";
$tmpFlight = sys_get_temp_dir() . '/bt_test_flight_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpFlight, 0775, true);
    $flightCount = $tmpFlight . '/count.txt';
    $flightWorker = <<<'PHP'
require 'src/Support/Cache.php';
BetterTinker\Support\Cache::useDirectory($argv[1]);
$value = BetterTinker\Support\Cache::remember('stampede-key', 60, static function () use ($argv) {
    file_put_contents($argv[2], 'x', FILE_APPEND | LOCK_EX);
    usleep(300000);
    return 'computed';
});
echo $value;
PHP;
    $flightProcs = [];
    $flightPipes = [];
    for ($i = 0; $i < 2; $i++) {
        $workerPipes = [];
        $flightProcs[$i] = proc_open([PHP_BINARY, '-r', $flightWorker, $tmpFlight, $flightCount], [1 => ['pipe', 'w']], $workerPipes, $rootDir);
        $flightPipes[$i] = $workerPipes[1] ?? null;
    }
    $flightOutputs = [];
    foreach ($flightProcs as $i => $workerProc) {
        $flightOutputs[] = is_resource($flightPipes[$i]) ? trim((string) stream_get_contents($flightPipes[$i])) : '';
        if (is_resource($flightPipes[$i])) {
            fclose($flightPipes[$i]);
        }
        proc_close($workerProc);
    }
    $producerRuns = substr_count((string) @file_get_contents($flightCount), 'x');
    btAssert($producerRuns === 1, 'Concurrent Cache::remember() runs the producer once');
    btAssert($flightOutputs === ['computed', 'computed'], 'Both concurrent workers get the shared value');
} finally {
    btRemoveDir($tmpFlight);
}

echo "\n21. Introspection Source Coverage Tests\n";
$tmpIntroProject = sys_get_temp_dir() . '/bt_test_introproj_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpIntroProject . '/src', 0775, true);
    @mkdir($tmpIntroProject . '/vendor', 0775, true);
    file_put_contents($tmpIntroProject . '/vendor/autoload.php', <<<'PHP'
<?php
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
PHP);
    // A file header longer than the old 4096-byte read limit.
    $longHeader = str_repeat(' * license line padding padding padding' . "\n", 150);
    file_put_contents(
        $tmpIntroProject . '/src/DeepService.php',
        "<?php\n/**\n{$longHeader} */\nnamespace App;\n\nfinal class DeepService\n{\n    public function ping(): string { return 'pong'; }\n}\n"
    );

    $projIntrospector = new Introspector(new LocalRunner(20), new DockerRunner(5));
    $projInfo = $projIntrospector->inspect(['driver' => 'local', 'projectPath' => $tmpIntroProject, 'phpBinary' => PHP_BINARY]);
    $classNames = array_map(static fn($c) => $c['fqcn'] ?? '', $projInfo['classes'] ?? []);
    btAssert(in_array('App\\DeepService', $classNames, true), 'Introspects classes in src/ despite a long file header');
    btAssert(($projInfo['is_laravel'] ?? null) === false, 'Non-Laravel project does not pretend to be Laravel');

    $scriptMethod = new ReflectionMethod(Introspector::class, 'buildIntrospectionScript');
    $scriptMethod->setAccessible(true);
    $introspectionScript = $scriptMethod->invoke($projIntrospector, '');
    btAssert(str_contains($introspectionScript, "\$cwd . '/src'"), 'Introspection script scans src/');
    btAssert(
        str_contains($introspectionScript, 'select 1') && str_contains($introspectionScript, '$dbOk'),
        'Introspection script probes the DB once and guards schema calls'
    );
    btAssert(str_contains($introspectionScript, 'sort($candidates, SORT_STRING)'), 'Introspection file scan is deterministic');

    $tmpTtlStorage = $tmpIntroProject . '/storage';
    $ttlController = new ApiController([
        'storage_dir' => $tmpTtlStorage,
        'max_history_items' => 10,
        'default_timeout_seconds' => 10,
    ]);
    $ttlMethod = new ReflectionMethod(ApiController::class, 'introspectionCacheTtl');
    $ttlMethod->setAccessible(true);
    btAssert($ttlMethod->invoke($ttlController, ['ok' => true], 'local') === 600, 'Successful local introspection is cached 600s');
    btAssert($ttlMethod->invoke($ttlController, ['ok' => true], 'docker') === 60, 'Successful Docker introspection is cached 60s');
    btAssert($ttlMethod->invoke($ttlController, ['ok' => false], 'local') === 30, 'Failed introspection is cached 30s (backoff)');
} finally {
    btRemoveDir($tmpIntroProject);
}

echo "\n22. Access Control Tests\n";
$tmpAuth = sys_get_temp_dir() . '/bt_test_auth_' . bin2hex(random_bytes(4));
$tmpAuthLoopback = $tmpAuth . '-loopback';
try {
    btAssert(
        Auth::isLoopbackHost('127.0.0.1') && Auth::isLoopbackHost('localhost') && Auth::isLoopbackHost('::1') && Auth::isLoopbackHost(''),
        'Loopback hosts need no token'
    );
    btAssert(
        !Auth::isLoopbackHost('0.0.0.0') && !Auth::isLoopbackHost('192.168.1.10'),
        'Non-loopback hosts require a token'
    );

    $auth = new Auth('0.0.0.0', $tmpAuth);
    $token = $auth->token();
    btAssert($auth->required(), 'Auth is required for a public bind');
    btAssert(strlen($token) >= 32, 'A random token is generated');
    clearstatcache();
    btAssert((fileperms($tmpAuth . '/auth_token') & 0777) === 0600, 'Generated token file is 0600');

    btAssert(!$auth->checkRequest([], [], []), 'Requests without a token are rejected');
    btAssert($auth->checkRequest(['HTTP_X_BETTER_TINKER_TOKEN' => $token], [], []), 'Accepts the X-Better-Tinker-Token header');
    btAssert($auth->checkRequest([], ['token' => $token], []), 'Accepts a query token');
    btAssert($auth->checkRequest([], [], [Auth::COOKIE_NAME => $token]), 'Accepts the session cookie');
    btAssert($auth->checkRequest(['HTTP_AUTHORIZATION' => 'Bearer ' . $token], [], []), 'Accepts a Bearer authorization header');
    btAssert(!$auth->checkRequest(['HTTP_X_BETTER_TINKER_TOKEN' => 'wrong'], [], []), 'Rejects a wrong token');
    btAssert(!$auth->checkRequest([], [], [Auth::COOKIE_NAME => '']), 'Rejects an empty cookie');

    $authEnv = new Auth('0.0.0.0', $tmpAuth, 'explicit-token');
    btAssert(
        $authEnv->token() === 'explicit-token' && $authEnv->checkRequest(['HTTP_X_BETTER_TINKER_TOKEN' => 'explicit-token'], [], []),
        'An explicit token overrides the generated one'
    );

    $authLoopback = new Auth('127.0.0.1', $tmpAuthLoopback);
    btAssert(!$authLoopback->required() && $authLoopback->checkRequest([], [], []), 'Loopback requests are allowed without a token');
    btAssert(!is_dir($tmpAuthLoopback) || !is_file($tmpAuthLoopback . '/auth_token'), 'No token file is created for loopback binds');

    $tmpAuthConcurrent = $tmpAuth . '-concurrent';
    $authWorker = "require 'src/Support/Auth.php'; echo (new BetterTinker\\Support\\Auth('0.0.0.0', \$argv[1]))->token();";
    $authProcs = [];
    $authPipes = [];
    for ($i = 0; $i < 2; $i++) {
        $p = [];
        $authProcs[$i] = proc_open([PHP_BINARY, '-r', $authWorker, $tmpAuthConcurrent], [1 => ['pipe', 'w']], $p, $rootDir);
        $authPipes[$i] = $p[1] ?? null;
    }
    $workerTokens = [];
    foreach ($authProcs as $i => $ap) {
        $workerTokens[] = is_resource($authPipes[$i]) ? trim((string) stream_get_contents($authPipes[$i])) : '';
        if (is_resource($authPipes[$i])) {
            fclose($authPipes[$i]);
        }
        proc_close($ap);
    }
    clearstatcache();
    btAssert(
        strlen($workerTokens[0] ?? '') >= 32 && $workerTokens[0] === ($workerTokens[1] ?? ''),
        'Concurrent Auth initialization generates a single shared token'
    );
    btAssert((fileperms($tmpAuthConcurrent . '/auth_token') & 0777) === 0600, 'Concurrent Auth token file is 0600');
    btRemoveDir($tmpAuthConcurrent);
} finally {
    btRemoveDir($tmpAuth);
    btRemoveDir($tmpAuthLoopback);
}

echo "\n23. Folder Browser Allowlist Tests\n";
$tmpBrowse = sys_get_temp_dir() . '/bt_test_browse_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpBrowse . '/inside', 0775, true);
    $browseController = new ApiController([
        'storage_dir' => $tmpBrowse . '/storage',
        'browse_roots' => $tmpBrowse,
        'max_history_items' => 10,
        'default_timeout_seconds' => 10,
    ]);
    $browseMethod = new ReflectionMethod(ApiController::class, 'browseFilesystem');
    $browseMethod->setAccessible(true);

    $inside = $browseMethod->invoke($browseController, ['path' => $tmpBrowse . '/inside']);
    btAssert(($inside['ok'] ?? false) === true, 'Browses a directory inside the allowed roots');
    foreach ($inside['shortcuts'] ?? [] as $sc) {
        $scPath = realpath((string) ($sc['path'] ?? ''));
        $scRoot = realpath($tmpBrowse);
        btAssert(
            $scPath !== false && $scRoot !== false && ($scPath === $scRoot || str_starts_with($scPath, $scRoot . DIRECTORY_SEPARATOR)),
            'Shortcut stays within allowed browse_roots: ' . ($sc['label'] ?? 'unknown')
        );
    }

    $outside = $browseMethod->invoke($browseController, ['path' => sys_get_temp_dir()]);
    $outsideMissing = $browseMethod->invoke($browseController, ['path' => sys_get_temp_dir() . '/bt-no-such-dir-' . bin2hex(random_bytes(4))]);
    btAssert(
        ($outside['ok'] ?? true) === false && array_key_exists('parent', $outside) && $outside['parent'] === null,
        'Refuses an existing directory outside allowed roots'
    );
    btAssert(
        ($outsideMissing['ok'] ?? true) === false
        && array_key_exists('parent', $outsideMissing)
        && $outsideMissing['parent'] === null
        && ($outsideMissing['error'] ?? '') === ($outside['error'] ?? ''),
        'Refuses nonexistent path outside roots identically without existence leak'
    );

    $outsideTraversal = $browseMethod->invoke($browseController, ['path' => $tmpBrowse . '/nonexistent/../../etc/nonexistent']);
    btAssert(
        ($outsideTraversal['ok'] ?? true) === false
        && array_key_exists('parent', $outsideTraversal)
        && $outsideTraversal['parent'] === null
        && ($outsideTraversal['error'] ?? '') === ($outside['error'] ?? ''),
        'Refuses traversal via nonexistent intermediate directory outside roots'
    );

    $default = $browseMethod->invoke($browseController, []);
    btAssert(
        ($default['ok'] ?? false) === true && ($default['current'] ?? '') === realpath($tmpBrowse),
        'Empty path defaults to the first browse root'
    );

    $rootParent = $browseMethod->invoke($browseController, ['path' => $tmpBrowse]);
    btAssert(array_key_exists('parent', $rootParent) && $rootParent['parent'] === null, 'Parent is hidden above the browse root');
} finally {
    btRemoveDir($tmpBrowse);
}

echo "\n24. Large Stdin Delivery Tests\n";
$tmpStdin = sys_get_temp_dir() . '/bt_test_stdin_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpStdin, 0775, true);
    $stdinCountFile = $tmpStdin . '/count.txt';
    // Slow consumer: the writer must keep retrying on EAGAIN instead of
    // truncating the payload after a fixed number of zero-byte writes.
    $slowReader = '$n = 0; while (!feof(STDIN)) { $chunk = fread(STDIN, 8192); if ($chunk === false) { break; } $n += strlen($chunk); usleep(200); } file_put_contents($argv[1], (string) $n);';
    $largePayload = str_repeat('x', 2000000);
    LocalRunner::runProcess([PHP_BINARY, '-r', $slowReader, $stdinCountFile], $largePayload, sys_get_temp_dir(), 30);
    btAssert(
        (int) @file_get_contents($stdinCountFile) === strlen($largePayload),
        'Delivers a 2 MB stdin payload to a slow reader'
    );
} finally {
    btRemoveDir($tmpStdin);
}

echo "\n25. Security, Transformer, Runner, Storage & Introspector Regression Tests\n";

// 25a. Loopback host & HTTP Host DNS rebinding guards
btAssert(!Auth::isLoopbackHost('127.example.com'), 'Auth::isLoopbackHost rejects spoofed 127.example.com domain');
btAssert(Auth::isLoopbackHost('127.0.0.42') && Auth::isLoopbackHost('[::1]'), 'Auth::isLoopbackHost accepts real IPv4/IPv6 loopback');
btAssert(Auth::isLoopbackHttpHost('127.0.0.1:4040') && Auth::isLoopbackHttpHost('[::1]:4040'), 'Auth::isLoopbackHttpHost accepts loopback HTTP_HOST with port');
btAssert(!Auth::isLoopbackHttpHost('evil.com:4040') && !Auth::isLoopbackHttpHost('127.example.com:4040'), 'Auth::isLoopbackHttpHost rejects DNS-rebinding hosts');

$tmpRegAuth = sys_get_temp_dir() . '/bt_test_reg_auth_' . bin2hex(random_bytes(4));
try {
    $loopAuth = new Auth('127.0.0.1', $tmpRegAuth, 'reg-secret-token-1234567890abcdef');
    btAssert(!$loopAuth->checkRequest(['REMOTE_ADDR' => '192.168.1.50'], [], []), 'Rejects non-loopback REMOTE_ADDR even when configured host is loopback');
    btAssert($loopAuth->checkRequest(['REMOTE_ADDR' => '192.168.1.50'], ['token' => 'reg-secret-token-1234567890abcdef'], []), 'Accepts valid token for non-loopback REMOTE_ADDR');
    btAssert(!$loopAuth->checkRequest(['REMOTE_ADDR' => '192.168.1.50'], ['token' => ['array_probe']], []), 'Safely ignores array query ?token[]= without warnings');

    $originCtrl = new ApiController([
        'storage_dir' => $tmpRegAuth . '/api',
        'max_history_items' => 10,
        'default_timeout_seconds' => 10,
    ]);
    $origServer = $_SERVER;
    try {
        $authMethod = new ReflectionMethod(ApiController::class, 'isAuthorizedRequest');
        $authMethod->setAccessible(true);
        $_SERVER['HTTP_X_BETTER_TINKER'] = '1';
        $_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:9999';
        $_SERVER['HTTP_HOST'] = '127.0.0.1';
        btAssert($authMethod->invoke($originCtrl) === false, 'Rejects cross-port Origin when Host omits default port');
    } finally {
        $_SERVER = $origServer;
    }
} finally {
    btRemoveDir($tmpRegAuth);
}

// 25b. CodeTransformer edge cases + live execution line numbers & magic comments
$regRunner = new LocalRunner(10);
$regPg = new PayloadGenerator();

$runCode = static function (string $code) use ($transformer, $regPg, $regRunner): array {
    $tr = $transformer->transform($code, true);
    $pl = $regPg->generate($tr);
    return $regRunner->run($pl, null, PHP_BINARY);
};

$closeTagExec = $runCode("<?php\n\$x = 10; //?\n\$x + 5\n?>\n");
btAssert(($closeTagExec['ok'] ?? false) === true && ($closeTagExec['result'] ?? null) === 15, 'Handles closing ?> tag cleanly');

$upperOpenExec = $runCode("<?PHP\n40 + 2");
btAssert(($upperOpenExec['ok'] ?? false) === true && ($upperOpenExec['result'] ?? null) === 42, 'Handles uppercase <?PHP open tag');

$finalReadonlySrc = "<?php\nfinal readonly class RegBox {\n    public function val(): int { return 99; }\n}\n(new RegBox())->val()";
if (PHP_VERSION_ID >= 80200) {
    $finalClassExec = $runCode($finalReadonlySrc);
    btAssert(($finalClassExec['ok'] ?? false) === true && ($finalClassExec['result'] ?? null) === 99, 'Handles final readonly class followed by expression');
} else {
    $finalClassTr = $transformer->transform($finalReadonlySrc, true);
    $finalClassExec = $runCode("<?php\nfinal class RegBox {\n    public readonly int \$v;\n    public function __construct() { \$this->v = 99; }\n    public function val(): int { return \$this->v; }\n}\n(new RegBox())->val()");
    btAssert(
        !str_contains($finalClassTr['body'], 'return final')
        && str_contains($finalClassTr['body'], 'return (new RegBox())->val()')
        && ($finalClassExec['ok'] ?? false) === true
        && ($finalClassExec['result'] ?? null) === 99,
        'Handles final readonly class transform and PHP 8.1 readonly property execution'
    );
}

$altSwitchExec = $runCode("<?php\n\$v = 2;\nswitch (\$v) {\n    case 2:\n        \$res = 22; //?\n        break;\n}\n\$res");
btAssert(($altSwitchExec['ok'] ?? false) === true && ($altSwitchExec['result'] ?? null) === 22 && ($altSwitchExec['magic'][0]['line'] ?? 0) === 5, 'Supports case: label followed by //?');

$altIfExec = $runCode("<?php\n\$ok = true;\nif (\$ok):\n    \$val = 77; //?\nendif;\n\$val");
btAssert(($altIfExec['ok'] ?? false) === true && ($altIfExec['result'] ?? null) === 77 && ($altIfExec['magic'][0]['line'] ?? 0) === 4, 'Supports alternative if(...): ... endif; syntax');

$bracedNsExec = $runCode("<?php\nnamespace RegDemo {\n    \$n = 11; //?\n    \$n * 2\n}");
btAssert(($bracedNsExec['ok'] ?? false) === true && ($bracedNsExec['result'] ?? null) === 22 && ($bracedNsExec['magic'][0]['line'] ?? 0) === 3, 'Supports braced namespace { ... } with auto-return and //?');

$closureMagicExec = $runCode("<?php\nfunction regDouble(\$n) {\n    \$d = \$n * 2; //?\n    return \$d;\n}\narray_map(function (\$x) {\n    \$y = regDouble(\$x) + 1; //?\n    return \$y;\n}, [3, 4])");
btAssert(
    ($closureMagicExec['ok'] ?? false) === true
    && ($closureMagicExec['magic'][0]['line'] ?? 0) === 3
    && ($closureMagicExec['magic'][1]['line'] ?? 0) === 7
    && (($closureMagicExec['result']['items']['0'] ?? null) === 7),
    'Supports //? magic comments inside named functions and nested closures'
);

// 25c. Parse error line numbers on both stderr and stdout (Alpine display_errors=1 style)
$parseCode = "<?php\n\$a = 1;\n\$broken = ;";
$parsePayload = $regPg->generate($transformer->transform($parseCode, true));
$parseStderr = LocalRunner::runProcess([PHP_BINARY, '-d', 'display_errors=stderr'], $parsePayload, sys_get_temp_dir(), 10);
$parseStdout = LocalRunner::runProcess([PHP_BINARY, '-d', 'display_errors=stdout'], $parsePayload, sys_get_temp_dir(), 10);
btAssert(($parseStderr['ok'] ?? true) === false && ($parseStderr['exception']['line'] ?? 0) === 3, 'Reports exact user line 3 on parse error via stderr');
btAssert(($parseStdout['ok'] ?? true) === false && ($parseStdout['exception']['line'] ?? 0) === 3, 'Reports exact user line 3 on parse error via stdout (Docker/Alpine)');

// 25d. Storage safety & atomic recentProjects + Cache cold-start lock
$tmpRegStore = sys_get_temp_dir() . '/bt_test_reg_store_' . bin2hex(random_bytes(4));
try {
    $regStore = new Storage($tmpRegStore, 10);
    $threwRemoved = false;
    try {
        $regStore->save(['changes' => ['removedTabIds' => [['bad']]]]);
    } catch (\InvalidArgumentException $e) {
        $threwRemoved = true;
    }
    btAssert($threwRemoved, 'Storage rejects non-string entries in removedTabIds');

    $regStore->save([
        'tabs' => [['id' => 't1', 'title' => 'T1', 'code' => '<?php 1;']],
        'activeTabId' => 't1',
    ]);
    $afterDelAll = $regStore->save(['changes' => ['tabs' => [], 'removedTabIds' => ['t1']]]);
    btAssert(!empty($afterDelAll['tabs']), 'Storage prevents persisting an empty tabs array');

    $regStore->recordRecentProject(['key' => 'local:/tmp/p1', 'driver' => 'local', 'projectPath' => '/tmp/p1']);
    btAssert(($regStore->load()['recentProjects'][0]['key'] ?? '') === 'local:/tmp/p1', 'Storage::recordRecentProject persists entry atomically');

    Cache::useDirectory($tmpRegStore . '/cold-cache/sub');
    $lockResult = Cache::withLock('cold-key', static fn() => 'ok-locked');
    btAssert($lockResult === 'ok-locked' && is_dir($tmpRegStore . '/cold-cache/sub'), 'Cache::withLock creates missing directory on cold start');
} finally {
    btRemoveDir($tmpRegStore);
}

// 25e. Introspector resilience + SQLite fingerprinting
$tmpRegIntro = sys_get_temp_dir() . '/bt_test_reg_intro_' . bin2hex(random_bytes(4));
try {
    @mkdir($tmpRegIntro . '/vendor', 0775, true);
    @mkdir($tmpRegIntro . '/database', 0775, true);
    // Simulate broken Laravel autoload where Foundation\Application + app() exist without booted container
    file_put_contents($tmpRegIntro . '/vendor/autoload.php', <<<'PHP'
<?php
namespace Illuminate\Foundation { class Application {} }
namespace {
    function app() { throw new \RuntimeException('Not booted'); }
    function config($k = null) { throw new \RuntimeException('Not booted'); }
}
PHP);
    $sqliteFile = $tmpRegIntro . '/database/database.sqlite';
    file_put_contents($sqliteFile, 'sqlite-v1');
    $fpBefore = Introspector::targetFingerprint(['driver' => 'local', 'projectPath' => $tmpRegIntro]);
    touch($sqliteFile, time() + 60);
    file_put_contents($sqliteFile, 'sqlite-v2-changed');
    clearstatcache();
    $fpAfter = Introspector::targetFingerprint(['driver' => 'local', 'projectPath' => $tmpRegIntro]);
    btAssert($fpBefore !== $fpAfter, 'Introspector::targetFingerprint invalidates when database/*.sqlite changes');

    $brokenLaravelInfo = (new Introspector(new LocalRunner(10), new DockerRunner(5)))->inspect([
        'driver' => 'local',
        'projectPath' => $tmpRegIntro,
        'phpBinary' => PHP_BINARY,
    ]);
    btAssert(($brokenLaravelInfo['ok'] ?? false) === true && ($brokenLaravelInfo['is_laravel'] ?? true) === false, 'Introspector does not crash when Laravel classes exist but app failed to boot');
} finally {
    btRemoveDir($tmpRegIntro);
}

echo "\nSummary: {$passed} passed, {$failed} failed, {$skipped} skipped.\n";
exit($failed === 0 ? 0 : 1);
