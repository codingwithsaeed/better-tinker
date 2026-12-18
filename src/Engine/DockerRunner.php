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

        return (bool) Cache::remember($key, self::AVAILABILITY_TTL, static function () use ($bin): bool {
            $cmd = escapeshellarg($bin) . ' info --format "{{.ServerVersion}}" 2>/dev/null';
            $out = [];
            $code = 1;
            @exec($cmd, $out, $code);
            return $code === 0 && !empty($out);
        });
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

        $cmd = escapeshellarg($bin) . ' ps --format "{{json .}}" 2>/dev/null';
        $lines = [];
        $code = 1;
        @exec($cmd, $lines, $code);
        if ($code !== 0 || empty($lines)) {
            return [];
        }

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

        $cmd = escapeshellarg($dockerBin)
            . ' inspect --format "{{.Id}}|{{.Config.WorkingDir}}" '
            . implode(' ', array_map('escapeshellarg', $containerIds))
            . ' 2>/dev/null';
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);

        // A non-zero exit code usually means one container vanished between
        // `docker ps` and `docker inspect`; docker still prints every valid
        // entry on stdout, so parse what we got instead of discarding it all.
        return self::parseInspectOutput($out, $containerIds);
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
