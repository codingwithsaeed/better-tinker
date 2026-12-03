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

// Always prevent browser caching during local development so UI updates apply immediately
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if (str_starts_with($uri, '/api/')) {
    $config = require __DIR__ . '/config/config.php';
    $controller = new \BetterTinker\Http\ApiController($config);
    $controller->handle($method, $uri);
    return true;
}

$publicDir = realpath(__DIR__ . '/public') ?: (__DIR__ . '/public');
$publicPrefix = rtrim($publicDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$requestedPath = $uri === '/' ? '/index.html' : $uri;
$candidate = realpath($publicDir . $requestedPath);

if ($candidate !== false && str_starts_with($candidate, $publicPrefix) && is_file($candidate)) {
    $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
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
    readfile($candidate);
    return true;
}

header('Content-Type: text/html; charset=utf-8');
readfile($publicDir . '/index.html');
return true;
