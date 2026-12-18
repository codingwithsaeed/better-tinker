<?php

declare(strict_types=1);

namespace BetterTinker\Support;

final class EnvFinder
{
    private const BINARY_CACHE_TTL = 60;

    /**
     * Discover available PHP CLI binaries on macOS, Linux, and Windows (via
     * PATH/PATHEXT), plus Homebrew and Laravel Herd locations.
     * Probing every candidate spawns a subprocess, so results are cached briefly.
     *
     * @return array<int, array{path: string, version: string, label: string}>
     */
    public static function findPhpBinaries(bool $fresh = false): array
    {
        $key = 'php-binaries-' . md5(implode('|', [
            getenv('HOME') ?: '',
            getenv('PATH') ?: '',
            getenv('BETTER_TINKER_PHP_BIN') ?: '',
        ]));

        if ($fresh) {
            Cache::forget($key);
        }

        /** @var array<int, array{path: string, version: string, label: string}> $found */
        $found = Cache::remember($key, self::BINARY_CACHE_TTL, static fn(): array => self::discoverPhpBinaries());

        // A cached path may have been uninstalled in the meantime; if any entry
        // is no longer executable, discard the whole list and re-discover.
        foreach ($found as $binary) {
            if (!is_executable($binary['path'])) {
                Cache::forget($key);
                $found = self::discoverPhpBinaries();
                Cache::set($key, $found, self::BINARY_CACHE_TTL);
                break;
            }
        }

        return $found;
    }

    /**
     * @return array<int, array{path: string, version: string, label: string}>
     */
    private static function discoverPhpBinaries(): array
    {
        $candidates = [];

        if ($envPhp = getenv('BETTER_TINKER_PHP_BIN')) {
            $candidates[] = $envPhp;
        }

        if (PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
            $candidates[] = PHP_BINARY;
        }

        $home = getenv('HOME') ?: '';
        $commonPaths = [
            '/opt/homebrew/bin/php',
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];

        if ($home !== '') {
            $herdDir = $home . '/Library/Application Support/Herd/bin';
            if (is_dir($herdDir)) {
                $commonPaths[] = $herdDir . '/php';
                foreach (glob($herdDir . '/php8*') ?: [] as $herdPhp) {
                    $commonPaths[] = $herdPhp;
                }
            }
            foreach (glob('/opt/homebrew/opt/php@*/bin/php') ?: [] as $brewVerPhp) {
                $commonPaths[] = $brewVerPhp;
            }
        }

        $whichPhp = self::which('php');
        if ($whichPhp !== null) {
            $candidates[] = $whichPhp;
        }

        foreach ($commonPaths as $path) {
            $candidates[] = $path;
        }

        $seenReal = [];
        $results = [];

        foreach ($candidates as $path) {
            if ($path === '' || !is_file($path) || !is_executable($path)) {
                continue;
            }
            $real = realpath($path) ?: $path;
            if (isset($seenReal[$real])) {
                continue;
            }
            $seenReal[$real] = true;

            $version = self::probePhpVersion($path);
            if ($version === null) {
                continue;
            }

            $results[] = [
                'path' => $path,
                'version' => $version,
                'label' => sprintf('PHP %s (%s)', $version, $path),
            ];
        }

        return $results;
    }

    public static function findDockerBinary(): ?string
    {
        if ($envDocker = getenv('BETTER_TINKER_DOCKER_BIN')) {
            if (is_executable($envDocker)) {
                return $envDocker;
            }
        }

        $which = self::which('docker');
        if ($which !== null) {
            return $which;
        }

        $home = getenv('HOME') ?: '';
        $candidates = [
            '/usr/local/bin/docker',
            '/opt/homebrew/bin/docker',
            '/usr/bin/docker',
            '/Applications/Docker.app/Contents/Resources/bin/docker',
        ];

        if ($home !== '') {
            $candidates[] = $home . '/.orbstack/bin/docker';
            $candidates[] = $home . '/.rd/bin/docker';
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function enrichedPath(): string
    {
        $current = getenv('PATH') ?: '';
        $extra = [
            '/opt/homebrew/bin',
            '/opt/homebrew/sbin',
            '/usr/local/bin',
            '/Applications/Docker.app/Contents/Resources/bin',
        ];
        $home = getenv('HOME') ?: '';
        if ($home !== '') {
            $extra[] = $home . '/.orbstack/bin';
            $extra[] = $home . '/Library/Application Support/Herd/bin';
        }

        $parts = array_filter(explode(PATH_SEPARATOR, $current));
        foreach ($extra as $dir) {
            if (!in_array($dir, $parts, true)) {
                $parts[] = $dir;
            }
        }

        return implode(PATH_SEPARATOR, $parts);
    }

    private static function which(string $binary): ?string
    {
        // Windows resolves executables through PATHEXT (php.exe, ...).
        $extensions = [''];
        if (PHP_OS_FAMILY === 'Windows') {
            $pathExt = getenv('PATHEXT') ?: '.COM;.EXE;.BAT;.CMD';
            foreach (explode(';', $pathExt) as $ext) {
                $ext = strtolower(trim($ext));
                if ($ext !== '') {
                    $extensions[] = $ext;
                }
            }
        }

        $pathEnv = self::enrichedPath();
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            foreach ($extensions as $ext) {
                $full = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $binary . $ext;
                if (is_file($full) && is_executable($full)) {
                    return $full;
                }
            }
        }

        return null;
    }

    private static function probePhpVersion(string $phpBin): ?string
    {
        $redirect = PHP_OS_FAMILY === 'Windows' ? '2>NUL' : '2>/dev/null';
        $cmd = escapeshellarg($phpBin) . ' -r "echo PHP_VERSION;" ' . $redirect;
        $output = [];
        $code = 1;
        @exec($cmd, $output, $code);
        if ($code !== 0 || empty($output)) {
            return null;
        }

        $ver = trim(implode('', $output));
        return preg_match('/^\d+\.\d+/', $ver) ? $ver : null;
    }
}
