<?php

declare(strict_types=1);

namespace BetterTinker\Support;

/**
 * Access control for non-loopback binds. Loopback stays frictionless; as soon
 * as the server listens on a public interface it requires a token, because the
 * API can execute arbitrary code and read project files.
 */
final class Auth
{
    public const COOKIE_NAME = 'better_tinker_token';

    private bool $required;
    private string $token;

    public function __construct(string $host, string $storageDir, ?string $explicitToken = null)
    {
        $this->required = !self::isLoopbackHost($host);
        if (!$this->required) {
            $this->token = '';
            return;
        }

        $token = $explicitToken !== null ? trim($explicitToken) : '';
        $this->token = $token !== '' ? $token : self::loadOrCreateToken($storageDir);
    }

    public static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost' || $host === '::1' || $host === '[::1]') {
            return true;
        }

        return str_starts_with($host, '127.');
    }

    public function required(): bool
    {
        return $this->required;
    }

    public function token(): string
    {
        return $this->token;
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @param array<string, mixed> $cookies
     */
    public function checkRequest(array $server, array $query, array $cookies): bool
    {
        if (!$this->required) {
            return true;
        }

        $candidates = [
            (string) ($server['HTTP_X_BETTER_TINKER_TOKEN'] ?? ''),
            (string) ($query['token'] ?? ''),
            (string) ($cookies[self::COOKIE_NAME] ?? ''),
        ];
        $authorization = trim((string) ($server['HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($authorization, 'bearer ') === 0) {
            $candidates[] = trim(substr($authorization, 7));
        }

        $valid = false;
        foreach ($candidates as $candidate) {
            // hash_equals keeps the comparison constant-time and rejects ''.
            if ($candidate !== '' && hash_equals($this->token, $candidate)) {
                $valid = true;
            }
        }

        return $valid;
    }

    private static function loadOrCreateToken(string $storageDir): string
    {
        $dir = rtrim($storageDir, '/\\');
        if ($dir !== '' && !is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'auth_token';

        $existing = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if ($existing !== '') {
            return $existing;
        }

        $lockFile = $file . '.lock';
        $handle = @fopen($lockFile, 'c');
        if ($handle !== false) {
            @chmod($lockFile, 0600);
            @flock($handle, LOCK_EX);
        }

        try {
            clearstatcache(true, $file);
            $existing = is_file($file) ? trim((string) @file_get_contents($file)) : '';
            if ($existing !== '') {
                return $existing;
            }

            $token = bin2hex(random_bytes(32));
            $tmp = $file . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
            @touch($tmp);
            @chmod($tmp, 0600);
            if (@file_put_contents($tmp, $token, LOCK_EX) === strlen($token) && @rename($tmp, $file)) {
                @chmod($file, 0600);
            } else {
                @unlink($tmp);
                @touch($file);
                @chmod($file, 0600);
                @file_put_contents($file, $token, LOCK_EX);
            }

            $final = trim((string) @file_get_contents($file));
            $final = $final !== '' ? $final : $token;
            if (PHP_SAPI !== 'cli') {
                error_log('[better-tinker] Access token for non-loopback bind: ' . $final);
                error_log('[better-tinker] Open http://<host>:<port>/?token=<token> once to set the session cookie.');
            }

            return $final;
        } finally {
            if ($handle !== false) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        }
    }
}
