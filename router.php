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

if (str_starts_with($uri, '/api/')) {
    $config = require __DIR__ . '/config/config.php';
    $controller = new \BetterTinker\Http\ApiController($config);
    $controller->handle($method, $uri);
    return true;
}

/**
 * Serve a static file with ETag/Last-Modified validators, 304 revalidation
 * and gzip. Assets revalidate instead of being re-downloaded on every load.
 */
$serveStatic = static function (string $file): bool {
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

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
    $compressible = in_array($ext, ['html', 'css', 'js', 'mjs', 'json', 'svg', 'txt', 'map'], true);
    if ($compressible && $size > 1024 && str_contains($accept, 'gzip') && function_exists('gzencode')) {
        // Cache compressed assets on disk: re-gzipping ~2MB of Monaco on every
        // request is wasted CPU. The key includes mtime+size, so edits miss.
        $cacheDir = rtrim(getenv('BETTER_TINKER_STORAGE_DIR') ?: (__DIR__ . '/storage'), '/') . '/http-cache';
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
