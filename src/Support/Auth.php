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
    private string $storageDir;
    private string $explicitToken;

    public function __construct(string $host, string $storageDir, ?string $explicitToken = null)
    {
        $this->storageDir = $storageDir;
        $this->explicitToken = $explicitToken !== null ? trim($explicitToken) : '';
        $this->required = !self::isLoopbackHost($host);
        if (!$this->required) {
            $this->token = '';
            return;
        }

        $this->token = $this->explicitToken !== '' ? $this->explicitToken : self::loadOrCreateToken($storageDir);
    }

    public static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost') {
            return true;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $bin = @inet_pton($host);
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            return ord($bin[0]) === 127;
        }

        if (strlen($bin) === 16) {
            if ($bin === str_repeat("\0", 15) . "\1") {
                return true;
            }
            if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                return ord($bin[12]) === 127;
            }
        }

        return false;
    }

    public static function isLoopbackHttpHost(string $httpHost): bool
    {
        $trimmed = trim($httpHost);
        if ($trimmed === '') {
            return false;
        }

        if (str_starts_with($trimmed, '[')) {
            $endBracket = strpos($trimmed, ']');
            if ($endBracket === false) {
                return false;
            }
            $hostOnly = substr($trimmed, 1, $endBracket - 1);
            $rest = substr($trimmed, $endBracket + 1);
            if ($rest !== '') {
                if (!str_starts_with($rest, ':')) {
                    return false;
                }
                $portStr = substr($rest, 1);
                if (!ctype_digit($portStr) || (int) $portStr < 1 || (int) $portStr > 65535) {
                    return false;
                }
            }
            return $hostOnly !== '' && self::isLoopbackHost($hostOnly);
        }

        $colonPos = strrpos($trimmed, ':');
        $firstColon = strpos($trimmed, ':');
        if ($colonPos !== false && $colonPos === $firstColon) {
            $hostOnly = substr($trimmed, 0, $colonPos);
            $portStr = substr($trimmed, $colonPos + 1);
            if (!ctype_digit($portStr) || (int) $portStr < 1 || (int) $portStr > 65535) {
                return false;
            }
        } else {
            // Bare IPv6 (e.g. ::1) or hostname without port
            $hostOnly = $trimmed;
        }

        return $hostOnly !== '' && self::isLoopbackHost($hostOnly);
    }

    public function required(): bool
    {
        return $this->required;
    }

    /**
     * @param array<string, mixed> $server
     */
    public function requiresTokenForRequest(array $server): bool
    {
        if ($this->required) {
            return true;
        }

        $remoteAddr = $server['REMOTE_ADDR'] ?? null;
        if (is_string($remoteAddr) && trim($remoteAddr) !== '' && !self::isLoopbackHost($remoteAddr)) {
            return true;
        }

        return false;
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
        if (!$this->requiresTokenForRequest($server)) {
            return true;
        }

        if ($this->token === '') {
            $this->token = $this->explicitToken !== '' ? $this->explicitToken : self::loadOrCreateToken($this->storageDir);
        }

        $candidates = [
            is_string($server['HTTP_X_BETTER_TINKER_TOKEN'] ?? null) ? $server['HTTP_X_BETTER_TINKER_TOKEN'] : '',
            is_string($query['token'] ?? null) ? $query['token'] : '',
            is_string($cookies[self::COOKIE_NAME] ?? null) ? $cookies[self::COOKIE_NAME] : '',
        ];
        $authorization = is_string($server['HTTP_AUTHORIZATION'] ?? null) ? trim($server['HTTP_AUTHORIZATION']) : '';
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
