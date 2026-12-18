<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'BetterTinker\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
// Only a clickjacking directive: a full CSP needs browser-level verification
// against Monaco's workers and inline styles before it is enabled.
header("Content-Security-Policy: frame-ancestors 'none'");

$config = require __DIR__ . '/config/config.php';

if (str_starts_with($uri, '/api/')) {
    $controller = new \BetterTinker\Http\ApiController($config);
    $controller->handle($method, $uri);
    return true;
}

$auth = new \BetterTinker\Support\Auth(
    (string) ($config['host'] ?? '127.0.0.1'),
    (string) ($config['storage_dir'] ?? (__DIR__ . '/storage')),
    trim((string) ($config['auth_token'] ?? '')) !== '' ? (string) $config['auth_token'] : null
);

if (
    !$auth->requiresTokenForRequest($_SERVER)
    && isset($_SERVER['HTTP_HOST'])
    && is_string($_SERVER['HTTP_HOST'])
    && $_SERVER['HTTP_HOST'] !== ''
    && !\BetterTinker\Support\Auth::isLoopbackHttpHost($_SERVER['HTTP_HOST'])
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden: invalid Host header for local server.';
    return true;
}

if ($auth->requiresTokenForRequest($_SERVER)) {
    // A valid GET ?token=... sets the session cookie once and redirects to a clean URL.
    $queryToken = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    if ($method === 'GET' && $queryToken !== '' && $auth->checkRequest($_SERVER, ['token' => $queryToken], [])) {
        $isSecure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        setcookie(\BetterTinker\Support\Auth::COOKIE_NAME, $queryToken, [
            'expires' => 0,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        $remaining = $_GET;
        unset($remaining['token']);
        $safeUri = '/' . ltrim($uri, '/');
        $location = $safeUri . ($remaining !== [] ? '?' . http_build_query($remaining) : '');
        header('Location: ' . $location, true, 302);
        return true;
    }

    if (!$auth->checkRequest($_SERVER, $_GET, $_COOKIE)) {
        http_response_code(401);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo <<<'HTML'
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Better Tinker - access token required</title></head>
<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#06070a;color:#f3f6fa;font:14px/1.6 -apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif">
  <main style="max-width:440px;padding:32px;border:1px solid #222630;border-radius:14px;background:#0b0d11">
    <h1 style="margin:0 0 12px;font-size:18px">Access token required</h1>
    <p style="margin:0 0 10px;color:#cfd6e1">This Better Tinker server is reachable beyond localhost, so it requires an access token.</p>
    <p style="margin:0 0 10px;color:#8b94a4">Find the token in the server terminal or container logs (or the <code>BETTER_TINKER_TOKEN</code> you configured), then open:</p>
    <p style="margin:0;color:#61afef;word-break:break-all"><code>http://&lt;host&gt;:&lt;port&gt;/?token=&lt;token&gt;</code></p>
  </main>
</body>
</html>
HTML;
        return true;
    }
}

/**
 * Serve a static file with ETag/Last-Modified validators, 304 revalidation
 * and gzip. Assets revalidate instead of being re-downloaded on every load.
 */
$serveStatic = static function (string $file) use ($config, $method): bool {
    $mtime = @filemtime($file) ?: time();
    $size = @filesize($file) ?: 0;
    $etag = 'W/"' . dechex($mtime) . '-' . dechex($size) . '"';

    header('Cache-Control: no-cache, must-revalidate');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Vary: Accept-Encoding');

    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    $ifModifiedSince = (string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
    $notModified = $ifNoneMatch !== ''
        ? \BetterTinker\Support\Http::etagMatches($ifNoneMatch, $etag)
        : ($ifModifiedSince !== '' && $mtime <= (strtotime($ifModifiedSince) ?: 0));

    if ($notModified) {
        http_response_code(304);
        return true;
    }

    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'html' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js', 'mjs' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/x-icon',
        'ttf' => 'font/ttf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        default => 'application/octet-stream',
    };
    header('Content-Type: ' . $mime);

    if ($method === 'HEAD') {
        header('Content-Length: ' . $size);
        return true;
    }

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
    $compressible = in_array($ext, ['html', 'css', 'js', 'mjs', 'json', 'svg', 'txt', 'map'], true);
    if ($compressible && $size > 1024 && str_contains($accept, 'gzip') && function_exists('gzencode')) {
        // Cache compressed assets on disk: re-gzipping ~2MB of Monaco on every
        // request is wasted CPU. The key includes mtime+size, so edits miss.
        $cacheDir = rtrim((string) ($config['storage_dir'] ?? (__DIR__ . '/storage')), '/\\') . '/http-cache';
        $gzPath = $cacheDir . '/' . sha1($file . '|' . $mtime . '|' . $size) . '.gz';
        $compressed = is_file($gzPath) ? @file_get_contents($gzPath) : false;

        if ($compressed === false) {
            $body = @file_get_contents($file);
            $compressed = $body !== false ? gzencode($body, 6) : false;
            if ($compressed !== false) {
                if (!is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0700, true);
                }
                if (!is_dir($cacheDir)) {
                    // Fall through: serve the compressed bytes without caching.
                } else {
                    $tmp = $gzPath . '.tmp.' . getmypid();
                    if (@file_put_contents($tmp, $compressed) === strlen($compressed) && @rename($tmp, $gzPath)) {
                        @chmod($gzPath, 0600);
                        // Opportunistically drop stale variants of edited assets.
                        if (random_int(1, 20) === 1) {
                            foreach (glob($cacheDir . '/*.gz') ?: [] as $stale) {
                                if (@filemtime($stale) < time() - 86400) {
                                    @unlink($stale);
                                }
                            }
                        }
                    } else {
                        @unlink($tmp);
                    }
                }
            }
        }

        if ($compressed !== false) {
            header('Content-Encoding: gzip');
            header('Content-Length: ' . strlen($compressed));
            echo $compressed;
            return true;
        }
    }

    header('Content-Length: ' . $size);
    readfile($file);
    return true;
};

$publicDir = realpath(__DIR__ . '/public') ?: (__DIR__ . '/public');
$publicPrefix = rtrim($publicDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$requestedPath = $uri === '/' ? '/index.html' : $uri;
$candidate = realpath($publicDir . $requestedPath);

if ($candidate !== false && str_starts_with($candidate, $publicPrefix) && is_file($candidate)) {
    return $serveStatic($candidate);
}

return $serveStatic($publicDir . '/index.html');
