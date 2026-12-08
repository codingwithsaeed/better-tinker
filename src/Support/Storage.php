<?php

declare(strict_types=1);

namespace BetterTinker\Support;

final class Storage
{
    private string $stateFile;
    private int $maxHistory;

    public function __construct(string $storageDir, int $maxHistory = 100)
    {
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0775, true);
        }
        $this->stateFile = rtrim($storageDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'studio_state.json';
        $this->maxHistory = $maxHistory;
    }

    /**
     * @return array<string, mixed>
     */
    public function load(): array
    {
        $defaults = $this->defaultState();
        if (!is_file($this->stateFile)) {
            return $defaults;
        }

        $raw = @file_get_contents($this->stateFile);
        if ($raw === false || trim($raw) === '') {
            return $defaults;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        return array_replace($defaults, $decoded);
    }

    /**
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function save(array $patch): array
    {
        return $this->withLock(function () use ($patch): array {
            $current = $this->load();

            foreach (['tabs', 'activeTabId', 'savedSnippets', 'recentProjects', 'preferences', 'history'] as $key) {
                if (array_key_exists($key, $patch)) {
                    $current[$key] = $patch[$key];
                }
            }

            if (isset($current['history']) && is_array($current['history'])) {
                $current['history'] = array_slice($current['history'], 0, $this->maxHistory);
            }

            $this->write($current);

            return $current;
        });
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function appendHistory(array $entry): void
    {
        $this->withLock(function () use ($entry): void {
            $state = $this->load();
            $history = is_array($state['history'] ?? null) ? $state['history'] : [];

            if (!empty($history)) {
                $first = $history[0];
                if (
                    ($first['code'] ?? '') === ($entry['code'] ?? '') &&
                    ($first['targetLabel'] ?? '') === ($entry['targetLabel'] ?? '')
                ) {
                    array_shift($history);
                }
            }

            array_unshift($history, $entry);
            $state['history'] = array_slice($history, 0, $this->maxHistory);
            $this->write($state);
        });
    }

    /**
     * Serialize read-modify-write cycles across the multiple PHP dev-server workers.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        $lockFile = $this->stateFile . '.lock';
        $handle = @fopen($lockFile, 'c');
        if ($handle === false) {
            return $callback();
        }

        try {
            @flock($handle, LOCK_EX);
            return $callback();
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function write(array $state): void
    {
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }

        $tmpFile = $this->stateFile . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmpFile, $json, LOCK_EX) !== false) {
            @rename($tmpFile, $this->stateFile);
        } else {
            @unlink($tmpFile);
            @file_put_contents($this->stateFile, $json, LOCK_EX);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultState(): array
    {
        return [
            'activeTabId' => 'tab-1',
            'tabs' => [
                [
                    'id' => 'tab-1',
                    'title' => 'Scratch 1',
                    'code' => implode("\n", [
                        '<?php',
                        '',
                        '$items = [12, 24, 36, 48];',
                        '',
                        '$average = array_sum($items) / count($items); //?',
                        '',
                        '[',
                        '    \'php\' => PHP_VERSION,',
                        '    \'average\' => $average,',
                        '];',
                    ]),
                ],
            ],
            'savedSnippets' => [],
            'recentProjects' => [],
            'history' => [],
            'preferences' => [
                'driver' => 'local',
                'projectPath' => '',
                'phpBinary' => '',
                'dockerContainer' => '',
                'dockerWorkdir' => '/var/www/html',
                'rollbackTransaction' => false,
                'autoRun' => false,
                'splitDirection' => 'horizontal',
                'theme' => 'dark',
                'fontSize' => 13,
            ],
        ];
    }
}
