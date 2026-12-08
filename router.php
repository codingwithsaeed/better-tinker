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

if (str_starts_with($uri, '/api/')) {
    header_remove('X-Powered-By');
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
    header('X-Content-Type-Options: nosniff');
    header('Vary: Accept-Encoding');

    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    $ifModifiedSince = (string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
    $notModified = $ifNoneMatch !== ''
        ? $ifNoneMatch === $etag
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
        $body = @file_get_contents($file);
        if ($body !== false) {
            $compressed = gzencode($body, 6);
            if ($compressed !== false) {
                header('Content-Encoding: gzip');
                echo $compressed;
                return true;
            }
        }
    }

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
