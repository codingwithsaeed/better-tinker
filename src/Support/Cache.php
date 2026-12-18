<?php

declare(strict_types=1);

namespace BetterTinker\Support;

/**
 * Tiny file-based TTL cache used to avoid repeated subprocess probes
 * (PHP binary discovery, Docker status) and expensive introspection boots.
 */
final class Cache
{
    private static ?string $directory = null;

    public static function useDirectory(string $dir): void
    {
        self::$directory = rtrim($dir, '/\\');
    }

    public static function get(string $key): mixed
    {
        $path = self::path($key);
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }

        $entry = json_decode($raw, true);
        if (!is_array($entry) || !array_key_exists('expires', $entry) || !array_key_exists('value', $entry)) {
            @unlink($path);
            return null;
        }

        if ((int) $entry['expires'] < time()) {
            @unlink($path);
            return null;
        }

        return $entry['value'];
    }

    public static function set(string $key, mixed $value, int $ttl = 3600): void
    {
        $dir = self::directory();
        if (!is_dir($dir)) {
            // Cache entries hold project paths and metadata: keep them private.
            @mkdir($dir, 0700, true);
            @chmod($dir, 0700);
        }
        if (!is_dir($dir)) {
            return;
        }

        $json = json_encode(
            ['expires' => time() + max(1, $ttl), 'value' => $value],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            return;
        }

        $path = self::path($key);
        $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !@rename($tmp, $path)) {
            @unlink($tmp);
            return;
        }
        @chmod($path, 0600);

        // Opportunistically prune expired entries so the cache directory stays small.
        if (random_int(1, 20) === 1) {
            self::prune();
        }
    }

    /**
     * @param callable():mixed $producer
     */
    public static function remember(string $key, int $ttl, callable $producer): mixed
    {
        $cached = self::get($key);
        if ($cached !== null) {
            return $cached;
        }

        // Single-flight: concurrent requests for the same expensive value wait
        // for one producer instead of all booting the target in parallel.
        return self::withLock($key, function () use ($key, $ttl, $producer): mixed {
            $cached = self::get($key);
            if ($cached !== null) {
                return $cached;
            }
            $value = $producer();
            self::set($key, $value, $ttl);

            return $value;
        });
    }

    /**
     * Run the callback while holding a per-key advisory lock.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function withLock(string $key, callable $callback, float $waitSeconds = 25.0): mixed
    {
        $dir = self::directory();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
            @chmod($dir, 0700);
        }

        $lockPath = self::path($key) . '.lock';
        $handle = null;
        $acquired = false;
        $deadline = microtime(true) + max(0.0, $waitSeconds);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $handle = @fopen($lockPath, 'c');
            if ($handle === false) {
                return $callback();
            }
            @chmod($lockPath, 0600);

            $locked = false;
            do {
                if (@flock($handle, LOCK_EX | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);

            if (!$locked) {
                break;
            }

            // On POSIX, prune() might have unlinked the file right before we locked it.
            if (PHP_OS_FAMILY !== 'Windows') {
                clearstatcache(true, $lockPath);
                $fstat = @fstat($handle);
                $pstat = @stat($lockPath);
                if (!is_array($fstat) || !is_array($pstat) || ($fstat['ino'] ?? null) !== ($pstat['ino'] ?? null)) {
                    @flock($handle, LOCK_UN);
                    @fclose($handle);
                    $handle = null;
                    continue;
                }
            }

            $acquired = true;
            break;
        }

        try {
            // Degrade to unlocked execution instead of blocking forever.
            return $callback();
        } finally {
            if ($acquired && is_resource($handle)) {
                @flock($handle, LOCK_UN);
            }
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
    }

    public static function forget(string $key): void
    {
        @unlink(self::path($key));
    }

    public static function prune(): void
    {
        $now = time();
        foreach (glob(self::directory() . '/*.json') ?: [] as $file) {
            // Never touch files this class did not write: cache entries are
            // always "<key>-<12 hex chars>.json". The directory may also hold
            // user state (studio_state.json, php_symbols_*.json, ...).
            if (preg_match('/-[0-9a-f]{12}\.json$/', basename($file)) !== 1) {
                continue;
            }
            $raw = @file_get_contents($file);
            $entry = $raw !== false ? json_decode($raw, true) : null;
            if (!is_array($entry) || (int) ($entry['expires'] ?? 0) < $now) {
                @unlink($file);
            }
        }

        // Remove stale orphaned per-key lock files once their cache entry is gone.
        foreach (glob(self::directory() . '/*.json.lock') ?: [] as $lockFile) {
            if (preg_match('/-[0-9a-f]{12}\.json\.lock$/', basename($lockFile)) !== 1) {
                continue;
            }
            $jsonFile = substr($lockFile, 0, -5);
            if (is_file($jsonFile)) {
                continue;
            }
            $mtime = @filemtime($lockFile);
            if ($mtime === false || $mtime >= $now - 60) {
                continue;
            }
            $handle = @fopen($lockFile, 'c');
            if ($handle === false) {
                continue;
            }
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                @unlink($lockFile);
                @flock($handle, LOCK_UN);
            }
            @fclose($handle);
        }
    }

    private static function path(string $key): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $key) ?: 'entry';
        $safe = substr($safe, 0, 48);

        return self::directory() . DIRECTORY_SEPARATOR . $safe . '-' . substr(hash('sha256', $key), 0, 12) . '.json';
    }

    private static function directory(): string
    {
        if (self::$directory !== null) {
            return self::$directory;
        }

        $user = getenv('USER') ?: (getenv('USERNAME') ?: 'default');
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'better-tinker-cache-' . preg_replace('/[^a-zA-Z0-9_-]+/', '', $user);
    }
}
