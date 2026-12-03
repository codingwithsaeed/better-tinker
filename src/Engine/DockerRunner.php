<?php

declare(strict_types=1);

namespace BetterTinker\Engine;

use BetterTinker\Support\EnvFinder;

final class DockerRunner
{
    private int $defaultTimeout;

    public function __construct(int $defaultTimeout = 30)
    {
        $this->defaultTimeout = $defaultTimeout;
    }

    public function isAvailable(): bool
    {
        $bin = EnvFinder::findDockerBinary();
        if ($bin === null) {
            return false;
        }
        $cmd = escapeshellarg($bin) . ' info --format "{{.ServerVersion}}" 2>/dev/null';
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);
        return $code === 0 && !empty($out);
    }

    /**
     * List running Docker containers with smart PHP/Laravel scoring and workdir detection.
     *
     * @return array<int, array{id: string, name: string, image: string, status: string, workdir: string, is_php_likely: bool}>
     */
    public function listContainers(): array
    {
        $bin = EnvFinder::findDockerBinary();
        if ($bin === null) {
            return [];
        }

        $cmd = escapeshellarg($bin) . ' ps --format "{{json .}}" 2>/dev/null';
        $lines = [];
        $code = 1;
        @exec($cmd, $lines, $code);
        if ($code !== 0 || empty($lines)) {
            return [];
        }

        $containers = [];
        foreach ($lines as $line) {
            $row = json_decode(trim($line), true);
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['ID'] ?? '');
            $name = (string) ($row['Names'] ?? $id);
            $image = (string) ($row['Image'] ?? '');
            $status = (string) ($row['Status'] ?? '');

            // Skip self if better-tinker is running inside Docker with docker.sock
            if (str_contains(strtolower($name), 'better-tinker')) {
                continue;
            }

            $workdir = $this->inspectWorkdir($bin, $id);
            $haystack = strtolower($name . ' ' . $image);
            $isPhpLikely = (bool) preg_match('/(php|laravel|sail|app|fpm|frankenphp|octane|web)/', $haystack);

            $containers[] = [
                'id' => $id,
                'name' => $name,
                'image' => $image,
                'status' => $status,
                'workdir' => $workdir,
                'is_php_likely' => $isPhpLikely,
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

        $cmd[] = $container;
        $cmd[] = $phpBinInContainer !== '' ? $phpBinInContainer : 'php';
        $cmd[] = '-d';
        $cmd[] = 'memory_limit=512M';

        return LocalRunner::runProcess($cmd, $phpPayload, sys_get_temp_dir(), $timeout ?? $this->defaultTimeout, $runId);
    }

    private function inspectWorkdir(string $dockerBin, string $containerId): string
    {
        $cmd = escapeshellarg($dockerBin) . ' inspect --format "{{.Config.WorkingDir}}" ' . escapeshellarg($containerId) . ' 2>/dev/null';
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);
        $wd = trim(implode('', $out));
        if ($code === 0 && $wd !== '' && $wd !== '/') {
            return $wd;
        }
        return '/var/www/html';
    }
}
