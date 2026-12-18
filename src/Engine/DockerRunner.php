<?php

declare(strict_types=1);

namespace BetterTinker\Engine;

use BetterTinker\Support\Cache;
use BetterTinker\Support\EnvFinder;

final class DockerRunner
{
    private const AVAILABILITY_TTL = 15;
    private const CONTAINERS_TTL = 10;

    private int $defaultTimeout;

    public function __construct(int $defaultTimeout = 30)
    {
        $this->defaultTimeout = $defaultTimeout;
    }

    public function isAvailable(bool $fresh = false): bool
    {
        $bin = EnvFinder::findDockerBinary();
        if ($bin === null) {
            return false;
        }

        $key = 'docker-available-' . md5($bin);
        if ($fresh) {
            Cache::forget($key);
        }

        return (bool) Cache::remember($key, self::AVAILABILITY_TTL, fn(): bool => (function () use ($bin): bool {
            [$code, $out] = $this->execBounded([$bin, 'info', '--format', '{{.ServerVersion}}'], 5);
            return $code === 0 && trim($out) !== '';
        })());
    }

    /**
     * List running Docker containers with smart PHP/Laravel scoring and workdir detection.
     *
     * @return array<int, array{id: string, name: string, image: string, status: string, workdir: string, is_php_likely: bool}>
     */
    public function listContainers(bool $fresh = false): array
    {
        $bin = EnvFinder::findDockerBinary();
        if ($bin === null) {
            return [];
        }

        $key = 'docker-containers-' . md5($bin);
        if ($fresh) {
            Cache::forget($key);
        }

        /** @var array<int, array{id: string, name: string, image: string, status: string, workdir: string, is_php_likely: bool}> $cached */
        $cached = Cache::remember($key, self::CONTAINERS_TTL, fn(): array => $this->discoverContainers($bin));

        return $cached;
    }

    /**
     * @return array<int, array{id: string, name: string, image: string, status: string, workdir: string, is_php_likely: bool}>
     */
    private function discoverContainers(string $bin): array
    {
        [$code, $rawOut] = $this->execBounded([$bin, 'ps', '--format', '{{json .}}'], 5);
        if ($code !== 0 || trim($rawOut) === '') {
            return [];
        }
        $lines = preg_split('/\r?\n/', trim($rawOut)) ?: [];

        $rows = [];
        foreach ($lines as $line) {
            $row = json_decode(trim($line), true);
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['ID'] ?? '');
            $name = (string) ($row['Names'] ?? $id);

            // Skip self if better-tinker is running inside Docker with docker.sock
            if (str_contains(strtolower($name), 'better-tinker')) {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'name' => $name,
                'image' => (string) ($row['Image'] ?? ''),
                'status' => (string) ($row['Status'] ?? ''),
            ];
        }

        $workdirs = $this->inspectWorkdirs($bin, array_column($rows, 'id'));

        $containers = [];
        foreach ($rows as $row) {
            $haystack = strtolower($row['name'] . ' ' . $row['image']);
            $containers[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'image' => $row['image'],
                'status' => $row['status'],
                'workdir' => $workdirs[$row['id']] ?? '/var/www/html',
                'is_php_likely' => (bool) preg_match('/(php|laravel|sail|app|fpm|frankenphp|octane|web)/', $haystack),
            ];
        }

        usort($containers, static fn(array $a, array $b): int => ($b['is_php_likely'] <=> $a['is_php_likely']));

        return $containers;
    }

    /**
     * Execute generated PHP payload inside a running Docker container via `docker exec -i`.
     *
     * @return array<string, mixed>
     */
    public function run(string $phpPayload, string $container, ?string $workdir = null, ?string $phpBinInContainer = null, ?int $timeout = null, ?string $runId = null): array
    {
        $container = trim($container);
        if ($container === '') {
            return PayloadGenerator::parseOutput('', 'Please select a running Docker container first.', 1);
        }
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $container)) {
            return PayloadGenerator::parseOutput('', 'Invalid Docker container name.', 1);
        }

        $workdir = trim($workdir ?? '');
        if (str_starts_with($workdir, '-') || preg_match('/[\x00-\x1f\x7f]/', $workdir)) {
            return PayloadGenerator::parseOutput('', 'Invalid Docker working directory.', 1);
        }
        $phpBinInContainer = trim($phpBinInContainer ?? '');
        if (str_starts_with($phpBinInContainer, '-') || preg_match('/[\s\x00-\x1f\x7f]/', $phpBinInContainer)) {
            return PayloadGenerator::parseOutput('', 'Invalid PHP binary path for container.', 1);
        }

        $dockerBin = EnvFinder::findDockerBinary();
        if ($dockerBin === null) {
            return PayloadGenerator::parseOutput('', 'Docker CLI binary was not found on this machine.', 1);
        }

        $cmd = [$dockerBin, 'exec', '-i'];
        if ($workdir !== '') {
            $cmd[] = '-w';
            $cmd[] = $workdir;
        }

        $effectiveRunId = ($runId === null || trim($runId) === '')
            ? ('dkr_' . bin2hex(random_bytes(8)))
            : $runId;

        // Let the payload record its own PID inside the container, so a cancel
        // or timeout can terminate it there (killing the docker CLI client is not enough).
        if (preg_match('/^[a-zA-Z0-9_-]{4,64}$/', $effectiveRunId) === 1) {
            $cmd[] = '-e';
            $cmd[] = 'BETTER_TINKER_PID_FILE=' . LocalRunner::containerPidFile($effectiveRunId);
        }

        $cmd[] = $container;
        $cmd[] = $phpBinInContainer !== '' ? $phpBinInContainer : 'php';
        $cmd[] = '-d';
        $cmd[] = 'memory_limit=512M';

        return LocalRunner::runProcess($cmd, $phpPayload, sys_get_temp_dir(), $timeout ?? $this->defaultTimeout, $effectiveRunId, $container);
    }

    /**
     * Resolve working directories for many containers with a single `docker inspect` call.
     *
     * @param array<int, string> $containerIds
     * @return array<string, string> map of short container id => workdir
     */
    private function inspectWorkdirs(string $dockerBin, array $containerIds): array
    {
        $containerIds = array_values(array_filter($containerIds, static fn(string $id): bool => $id !== ''));
        if ($containerIds === []) {
            return [];
        }

        $cmd = array_merge([$dockerBin, 'inspect', '--format', '{{.Id}}|{{.Config.WorkingDir}}'], $containerIds);
        [, $rawOut] = $this->execBounded($cmd, 5);
        $out = trim($rawOut) === '' ? [] : (preg_split('/\r?\n/', trim($rawOut)) ?: []);

        // A non-zero exit code usually means one container vanished between
        // `docker ps` and `docker inspect`; docker still prints every valid
        // entry on stdout, so parse what we got instead of discarding it all.
        return self::parseInspectOutput($out, $containerIds);
    }

    /**
     * Run a short-lived Docker CLI query with a strict timeout so a stalled daemon
     * cannot wedge a web worker.
     *
     * @param array<int, string> $cmd
     * @return array{0: int, 1: string} [exitCode, stdout]
     */
    private function execBounded(array $cmd, int $timeoutSeconds = 5): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return [1, ''];
        }
        @fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        $exitCode = -1;

        while (true) {
            $status = proc_get_status($proc);
            if (!$status['running'] && $exitCode === -1) {
                $exitCode = (int) $status['exitcode'];
            }
            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if ($read !== []) {
                $except = null;
                $write = null;
                @stream_select($read, $write, $except, 0, 50000);
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($chunk !== false && $chunk !== '' && $stream === $pipes[1]) {
                        $stdout .= $chunk;
                    }
                }
            }
            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) > $deadline) {
                @proc_terminate($proc, 9);
                $exitCode = 124;
                break;
            }
            if ($read === []) {
                usleep(10000);
            }
        }

        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $closeCode = proc_close($proc);
        if ($exitCode === -1) {
            $exitCode = $closeCode;
        }

        return [$exitCode, $stdout];
    }

    /**
     * @param array<int, string> $lines raw `{{.Id}}|{{.Config.WorkingDir}}` lines
     * @param array<int, string> $containerIds short IDs requested from docker ps
     * @return array<string, string> short container id => workdir
     */
    private static function parseInspectOutput(array $lines, array $containerIds): array
    {
        $map = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '|')) {
                continue;
            }
            [$fullId, $workdir] = explode('|', $line, 2);
            if ($workdir === '' || $workdir === '/') {
                continue;
            }
            foreach ($containerIds as $shortId) {
                if ($shortId !== '' && str_starts_with($fullId, $shortId)) {
                    $map[$shortId] = $workdir;
                    break;
                }
            }
        }

        return $map;
    }
}
