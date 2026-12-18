<?php

declare(strict_types=1);

namespace BetterTinker\Engine;

use BetterTinker\Support\EnvFinder;

final class LocalRunner
{
    private int $defaultTimeout;

    public function __construct(int $defaultTimeout = 30)
    {
        $this->defaultTimeout = $defaultTimeout;
    }

    /**
     * Execute generated PHP script over STDIN using local PHP binary.
     *
     * @return array<string, mixed>
     */
    public function run(string $phpPayload, ?string $projectPath = null, ?string $phpBinary = null, ?int $timeout = null, ?string $runId = null): array
    {
        $bin = $this->resolvePhpBinary($phpBinary);
        if ($bin === null) {
            return [
                'ok' => false,
                'meta' => ['laravel_booted' => false, 'exec_ms' => 0, 'memory_mb' => 0, 'query_count' => 0],
                'has_result' => false,
                'result' => null,
                'stdout' => '',
                'dumps' => [],
                'queries' => [],
                'magic' => [],
                'exception' => [
                    'class' => 'RuntimeNotFoundException',
                    'message' => 'PHP CLI binary not found. Please select a valid PHP binary in Execution Environment.',
                    'line' => 1,
                    'file' => 'System',
                    'trace' => [],
                ],
            ];
        }

        $cwd = ($projectPath !== null && $projectPath !== '' && is_dir($projectPath))
            ? $projectPath
            : sys_get_temp_dir();

        $cmd = [$bin, '-d', 'memory_limit=512M'];

        return self::runProcess($cmd, $phpPayload, $cwd, $timeout ?? $this->defaultTimeout, $runId);
    }

    /**
     * Shared non-blocking process runner with timeout enforcement.
     *
     * @param array<int, string> $cmd
     * @param string|null $container Docker container name when the command is a
     *                              `docker exec`, so a cancel can also reach
     *                              the process running inside it.
     * @return array<string, mixed>
     */
    public static function runProcess(array $cmd, string $stdinPayload, string $cwd, int $timeoutSeconds, ?string $runId = null, ?string $container = null): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // $_ENV depends on variables_order and is often empty; getenv() reflects the real environment.
        $env = (getenv() ?: []) + $_ENV;
        $env['PATH'] = EnvFinder::enrichedPath();
        // Only DockerRunner sets this, explicitly for the container: a stray
        // value in the host environment must not make local runs write PID files.
        unset($env['BETTER_TINKER_PID_FILE']);

        $process = @proc_open($cmd, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            return PayloadGenerator::parseOutput('', 'Unable to spawn child PHP process (proc_open failed).', 1);
        }

        $validRunId = self::normalizeRunId($runId);
        $pidFile = null;
        $cancelFile = null;
        $cancelled = false;
        $capturedExitCode = -1;
        $childPid = 0;
        if ($validRunId !== null) {
            $pidFile = self::pidFile($validRunId);
            $cancelFile = self::cancelFile($validRunId);
            if ($pidFile === null || $cancelFile === null) {
                $pidFile = null;
                $cancelFile = null;
            } else {
                @unlink($cancelFile);
                $initStatus = proc_get_status($process);
                $childPid = (int) ($initStatus['pid'] ?? 0);
                if ($childPid > 0) {
                    self::writeRunMetadata($pidFile, [
                        'pid' => $childPid,
                        'container' => $container,
                        'runId' => $validRunId,
                    ]);
                }
                if (!$initStatus['running']) {
                    $capturedExitCode = (int) $initStatus['exitcode'];
                }
            }
        } else {
            $initStatus = proc_get_status($process);
            $childPid = (int) ($initStatus['pid'] ?? 0);
        }

        // Stream stdin without blocking: a huge payload must not stall past the timeout.
        stream_set_blocking($pipes[0], false);
        $stdinOffset = 0;
        $stdinLength = strlen($stdinPayload);
        $zeroWrites = 0;
        if ($stdinLength === 0) {
            fclose($pipes[0]);
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $outputLimitExceeded = false;
        $maxOutputBytes = 16 * 1024 * 1024; // 16 MB safety ceiling
        $deadline = microtime(true) + max(1, $timeoutSeconds);

        while (true) {
            $status = proc_get_status($process);
            if (!$status['running'] && $capturedExitCode === -1) {
                $capturedExitCode = (int) $status['exitcode'];
            }

            if ($cancelFile !== null && is_file($cancelFile)) {
                $cancelled = true;
                if ($status['running']) {
                    self::terminateProcess($process, $childPid);
                }
                break;
            }

            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }

            $write = [];
            if ($stdinOffset < $stdinLength && is_resource($pipes[0])) {
                $write[] = $pipes[0];
            }

            if (empty($read) && empty($write)) {
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } else {
                $except = null;
                @stream_select($read, $write, $except, 0, 50000);

                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($chunk !== false && $chunk !== '') {
                        if ($stream === $pipes[1]) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                }

                foreach ($write as $stream) {
                    $written = @fwrite($stream, substr($stdinPayload, $stdinOffset, 65536));
                    if ($written === false || feof($stream)) {
                        // Child stopped consuming input; close our end and keep reading its output.
                        if (is_resource($pipes[0])) {
                            fclose($pipes[0]);
                        }
                        $stdinOffset = $stdinLength;
                        break;
                    }
                    if ($written === 0) {
                        // EAGAIN on a non-blocking pipe is not EOF: the child is
                        // just slow to consume. A closed pipe keeps reporting
                        // writable, so bail out after sustained zero writes.
                        if (++$zeroWrites >= 100) {
                            if (is_resource($pipes[0])) {
                                fclose($pipes[0]);
                            }
                            $stdinOffset = $stdinLength;
                            break;
                        }
                        usleep(1000);
                        continue;
                    }
                    $zeroWrites = 0;
                    $stdinOffset += $written;
                    if ($stdinOffset >= $stdinLength) {
                        if (is_resource($pipes[0])) {
                            fclose($pipes[0]);
                        }
                    }
                }
            }

            if (strlen($stdout) + strlen($stderr) > $maxOutputBytes) {
                $outputLimitExceeded = true;
                self::terminateProcess($process, $childPid);
                break;
            }

            if (!$status['running']) {
                // Drain remaining buffers (respecting safety ceiling)
                $remaining = max(0, $maxOutputBytes - strlen($stdout) - strlen($stderr));
                if ($remaining > 0) {
                    $stdout .= (string) stream_get_contents($pipes[1], $remaining);
                    $remaining = max(0, $maxOutputBytes - strlen($stdout) - strlen($stderr));
                    if ($remaining > 0) {
                        $stderr .= (string) stream_get_contents($pipes[2], $remaining);
                    }
                }
                break;
            }

            if (microtime(true) > $deadline) {
                $timedOut = true;
                self::terminateProcess($process, $childPid);
                break;
            }
        }

        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($process);
        $exitCode = $capturedExitCode !== -1 ? $capturedExitCode : $closeCode;

        if ($pidFile !== null && $cancelFile !== null) {
            @unlink($pidFile);
            $cancelled = $cancelled || is_file($cancelFile);
            @unlink($cancelFile);
        }

        if ($cancelled) {
            $result = PayloadGenerator::parseOutput('', 'Execution cancelled by user.', $exitCode !== 0 ? $exitCode : 1);
            $result['exception']['class'] = 'ExecutionCancelledException';
            return $result;
        }

        if ($outputLimitExceeded) {
            return PayloadGenerator::parseOutput(
                '',
                'Output exceeded the 16 MB safety limit and the process was terminated.',
                $exitCode !== 0 ? $exitCode : 1
            );
        }

        // Adjust parse-error line numbers if PHP failed before running script body
        if (!$timedOut && strrpos($stdout, PayloadGenerator::JSON_START_MARKER) === false && $stderr !== '') {
            $baseMarkerPos = strpos($stdinPayload, '$__bt_body_base_line = __LINE__ + 1;');
            if ($baseMarkerPos !== false && preg_match('/on line\s+(\d+)/i', $stderr, $m)) {
                $baseLine = substr_count(substr($stdinPayload, 0, $baseMarkerPos), "\n") + 2;
                $rawLine = (int) $m[1];
                if ($rawLine >= $baseLine) {
                    $userLine = max(1, $rawLine - $baseLine + 1);
                    $stderr = (string) preg_replace('/on line\s+\d+/i', 'on line ' . $userLine, $stderr);
                }
            }
        }

        return PayloadGenerator::parseOutput($stdout, $stderr, $exitCode, $timedOut);
    }

    public static function cancel(string $runId): bool
    {
        $validRunId = self::normalizeRunId($runId);
        if ($validRunId === null) {
            return false;
        }

        $pidFile = self::pidFile($validRunId);
        $cancelFile = self::cancelFile($validRunId);
        if ($pidFile === null || $cancelFile === null) {
            return false;
        }

        // The marker is what the executing process polls; write it first.
        @file_put_contents($cancelFile, (string) time(), LOCK_EX);

        $raw = (string) @file_get_contents($pidFile);
        $metadata = json_decode($raw, true);
        $pid = is_array($metadata) ? (int) ($metadata['pid'] ?? 0) : (int) $raw;
        if ($pid <= 0) {
            @unlink($cancelFile);
            return false;
        }

        self::signalHostProcess($pid, 15);

        // Killing the local `docker exec` client does not stop the PHP process
        // inside the container: terminate it through the PID it wrote there.
        $container = is_array($metadata) ? (string) ($metadata['container'] ?? '') : '';
        if ($container !== '') {
            self::terminateContainerProcess($container, $validRunId);
        }

        // Wait briefly for the host-side process to exit so the answer is
        // honest instead of fire-and-forget.
        for ($i = 0; $i < 20; $i++) {
            if (!self::processAlive($pid)) {
                break;
            }
            usleep(50000);
        }

        return true;
    }

    /**
     * PID file written by the payload *inside* the container, so a cancel can
     * terminate the real PHP process there (the docker CLI client is only a
     * proxy). DockerRunner passes this path through `docker exec -e`.
     */
    public static function containerPidFile(string $runId): string
    {
        return '/tmp/better-tinker-run-' . $runId . '.pid';
    }

    private static function signalHostProcess(int $pid, int $signal): void
    {
        if ($pid <= 0) {
            return;
        }
        if (function_exists('posix_kill')) {
            @posix_kill($pid, $signal);
            return;
        }
        @exec('kill -' . ($signal === 9 ? 'KILL' : 'TERM') . ' ' . $pid . ' 2>/dev/null');
    }

    private static function processAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        $alive = function_exists('posix_kill') ? @posix_kill($pid, 0) : true;
        if (!$alive || PHP_OS_FAMILY === 'Windows') {
            return $alive;
        }

        // A zombie child still answers kill(0); treat it as terminated.
        $stat = [];
        $code = 1;
        @exec('ps -o stat= -p ' . $pid . ' 2>/dev/null', $stat, $code);
        if ($code !== 0) {
            return $alive;
        }

        return !str_starts_with(trim((string) ($stat[0] ?? '')), 'Z');
    }

    /**
     * Ask the process inside the container to exit via `docker exec`.
     */
    private static function terminateContainerProcess(string $container, string $runId): void
    {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $container) !== 1) {
            return;
        }
        $docker = EnvFinder::findDockerBinary();
        if ($docker === null) {
            return;
        }

        $exec = static function (string $args) use ($docker, $container): array {
            $out = [];
            $code = 1;
            @exec(escapeshellarg($docker) . ' exec ' . escapeshellarg($container) . ' ' . $args . ' 2>/dev/null', $out, $code);

            return [$out, $code];
        };

        $pidPath = escapeshellarg(self::containerPidFile($runId));
        [$out, $code] = $exec('cat ' . $pidPath);
        $containerPid = $code === 0 ? (int) trim((string) ($out[0] ?? '')) : 0;
        if ($containerPid <= 0) {
            return;
        }

        $exec('kill -TERM ' . $containerPid);
        usleep(300000);
        $exec('kill -KILL ' . $containerPid);
        $exec('rm -f ' . $pidPath);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function writeRunMetadata(string $pidFile, array $metadata): void
    {
        $json = json_encode($metadata, JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($pidFile, $json, LOCK_EX) !== strlen($json)) {
            @unlink($pidFile);
            return;
        }
        @chmod($pidFile, 0600);
    }

    /**
     * Terminate the child process and anything it spawned (e.g. the PHP process behind `docker exec`).
     *
     * @param resource $process
     */
    private static function terminateProcess($process, int $pid): void
    {
        @proc_terminate($process, 15);

        if ($pid > 0 && PHP_OS_FAMILY !== 'Windows') {
            // Children do not always die with their parent (wrapper scripts, docker CLI, ...).
            @exec('pkill -TERM -P ' . $pid . ' 2>/dev/null');
        }

        $signalGroup = static function (int $signal) use ($pid): void {
            if (!function_exists('posix_kill') || !function_exists('posix_getpgid')) {
                return;
            }
            $childPgid = @posix_getpgid($pid);
            $ownPgid = @posix_getpgid(getmypid());
            // Never signal our own process group: only when the child leads a separate one.
            if ($childPgid !== false && $ownPgid !== false && $childPgid !== $ownPgid) {
                @posix_kill(-$childPgid, $signal);
            }
        };
        $signalGroup(15);

        // Give the child a short window to clean up (flush output, close files)
        // before escalating to SIGKILL.
        $graceEnds = microtime(true) + 0.3;
        while (microtime(true) < $graceEnds) {
            $status = @proc_get_status($process);
            if (!($status['running'] ?? false)) {
                return;
            }
            usleep(20000);
        }

        @proc_terminate($process, 9);
        if ($pid > 0 && PHP_OS_FAMILY !== 'Windows') {
            @exec('pkill -KILL -P ' . $pid . ' 2>/dev/null');
        }
        $signalGroup(9);
    }

    private static function normalizeRunId(?string $runId): ?string
    {
        if ($runId === null) {
            return null;
        }
        $trimmed = trim($runId);
        return preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $trimmed) === 1 ? $trimmed : null;
    }

    private static function pidFile(string $validRunId): ?string
    {
        $dir = self::runDirectory();

        return $dir === null ? null : $dir . DIRECTORY_SEPARATOR . $validRunId . '.pid';
    }

    private static function cancelFile(string $validRunId): ?string
    {
        $dir = self::runDirectory();

        return $dir === null ? null : $dir . DIRECTORY_SEPARATOR . $validRunId . '.cancel';
    }

    /**
     * Private per-user directory for PID/cancel files. Predictable names in the
     * world-writable temp dir allowed symlink/squatting attacks; this directory
     * is owned by the current user and not accessible by others. Returns null
     * when that cannot be guaranteed (cancellation then degrades gracefully).
     */
    private static function runDirectory(): ?string
    {
        static $attempted = false;
        static $dir = null;
        if ($attempted) {
            return $dir;
        }
        $attempted = true;

        $suffix = function_exists('posix_geteuid')
            ? (string) posix_geteuid()
            : substr(sha1((string) (getenv('USER') ?: getenv('USERNAME') ?: 'default')), 0, 8);
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'better-tinker-runs-' . $suffix;

        if (!is_dir($path)) {
            @mkdir($path, 0700, true);
        }
        $owned = !function_exists('posix_geteuid') || @fileowner($path) === posix_geteuid();
        if ($owned) {
            @chmod($path, 0700);
        }
        $perms = @fileperms($path);

        if (!is_dir($path) || !$owned || $perms === false || ($perms & 0077) !== 0) {
            return $dir = null;
        }

        return $dir = $path;
    }

    private function resolvePhpBinary(?string $requested): ?string
    {
        if ($requested !== null && $requested !== '' && is_executable($requested)) {
            return $requested;
        }
        $found = EnvFinder::findPhpBinaries();
        return $found[0]['path'] ?? null;
    }
}
