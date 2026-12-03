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
    public function run(string $phpPayload, ?string $projectPath = null, ?string $phpBinary = null, ?int $timeout = null): array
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

        return self::runProcess($cmd, $phpPayload, $cwd, $timeout ?? $this->defaultTimeout);
    }

    /**
     * Shared non-blocking process runner with timeout enforcement.
     *
     * @param array<int, string> $cmd
     * @return array<string, mixed>
     */
    public static function runProcess(array $cmd, string $stdinPayload, string $cwd, int $timeoutSeconds): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = $_ENV;
        $env['PATH'] = EnvFinder::enrichedPath();

        $process = @proc_open($cmd, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            return PayloadGenerator::parseOutput('', 'Unable to spawn child PHP process (proc_open failed).', 1);
        }

        fwrite($pipes[0], $stdinPayload);
        fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $outputLimitExceeded = false;
        $maxOutputBytes = 16 * 1024 * 1024; // 16 MB safety ceiling
        $capturedExitCode = -1;
        $deadline = microtime(true) + max(1, $timeoutSeconds);

        while (true) {
            $status = proc_get_status($process);
            if (!$status['running'] && $capturedExitCode === -1) {
                $capturedExitCode = (int) $status['exitcode'];
            }

            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }

            if (empty($read)) {
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } else {
                $write = null;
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
            }

            if (strlen($stdout) + strlen($stderr) > $maxOutputBytes) {
                $outputLimitExceeded = true;
                @proc_terminate($process, 9);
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
                @proc_terminate($process, 9);
                break;
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($process);
        $exitCode = $capturedExitCode !== -1 ? $capturedExitCode : $closeCode;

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

    private function resolvePhpBinary(?string $requested): ?string
    {
        if ($requested !== null && $requested !== '' && is_executable($requested)) {
            return $requested;
        }
        $found = EnvFinder::findPhpBinaries();
        return $found[0]['path'] ?? null;
    }
}
