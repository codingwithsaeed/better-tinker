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
            @mkdir($storageDir, 0700, true);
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

        $state = array_replace($defaults, $decoded);
        $state['rev'] = max(0, (int) ($state['rev'] ?? 0));
        if (!is_array($state['tabs']) || $state['tabs'] === []) {
            $state['tabs'] = $defaults['tabs'];
        }

        return $state;
    }

    /**
     * Persist a state change. Two shapes are accepted:
     *
     *  - Legacy full-state: {tabs, activeTabId, savedSnippets, preferences, ...}
     *    replaces those keys wholesale (kept for API compatibility).
     *  - Patch: {baseRev, changes: {tabs, removedTabIds, preferences, ...}}
     *    merges per entity under the file lock, so one open window cannot
     *    overwrite another window's edits.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed> the full state after the write
     * @throws \RuntimeException when the state cannot be persisted
     */
    public function save(array $patch): array
    {
        return $this->withLock(function () use ($patch): array {
            $current = $this->load();
            $previousTabs = $current['tabs'];

            if (isset($patch['changes']) && is_array($patch['changes'])) {
                $current = $this->applyChanges($current, $patch['changes']);
            } else {
                foreach (['tabs', 'activeTabId', 'savedSnippets', 'recentProjects', 'preferences', 'history'] as $key) {
                    if (array_key_exists($key, $patch)) {
                        $current[$key] = $patch[$key];
                    }
                }
            }

            if (!is_array($current['tabs']) || $current['tabs'] === []) {
                $current['tabs'] = is_array($previousTabs) && $previousTabs !== []
                    ? $previousTabs
                    : $this->defaultState()['tabs'];
            }

            $tabIds = [];
            foreach ($current['tabs'] as $tab) {
                if (is_array($tab) && isset($tab['id'])) {
                    $tabIds[(string) $tab['id']] = true;
                }
            }
            if (!is_string($current['activeTabId'] ?? null) || !isset($tabIds[$current['activeTabId']])) {
                $current['activeTabId'] = (string) ($current['tabs'][0]['id'] ?? 'tab-1');
            }

            if (isset($current['history']) && is_array($current['history'])) {
                $current['history'] = array_slice($current['history'], 0, $this->maxHistory);
            }

            $current['rev'] = (int) ($current['rev'] ?? 0) + 1;
            $this->write($current);

            return $current;
        });
    }

    /**
     * Atomically record a recently used project without losing concurrent updates.
     *
     * @param array<string, mixed> $entry
     * @throws \RuntimeException when the state cannot be persisted
     */
    public function recordRecentProject(array $entry, int $max = 12): void
    {
        $this->withLock(function () use ($entry, $max): void {
            $state = $this->load();
            $recent = is_array($state['recentProjects'] ?? null) ? $state['recentProjects'] : [];
            $key = (string) ($entry['key'] ?? '');
            $recent = array_values(array_filter($recent, static fn($r) => ($r['key'] ?? '') !== $key));
            array_unshift($recent, $entry);
            $state['recentProjects'] = array_slice($recent, 0, max(1, $max));
            $state['rev'] = (int) ($state['rev'] ?? 0) + 1;
            $this->write($state);
        });
    }

    /**
     * @param array<string, mixed> $entry
     * @throws \RuntimeException when the state cannot be persisted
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
            $state['rev'] = (int) ($state['rev'] ?? 0) + 1;
            $this->write($state);
        });
    }

    /**
     * Merge a client patch into the current state. Entity-level merging keeps
     * two open windows from clobbering each other; updatedAt makes a
     * late-arriving older save lose against a newer one.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function applyChanges(array $current, array $changes): array
    {
        if (array_key_exists('tabs', $changes) || !empty($changes['removedTabIds'])) {
            $current['tabs'] = $this->mergeEntities(
                is_array($current['tabs'] ?? null) ? $current['tabs'] : [],
                $changes['tabs'] ?? [],
                (array) ($changes['removedTabIds'] ?? []),
                false
            );
        }

        if (array_key_exists('savedSnippets', $changes) || !empty($changes['removedSnippetIds'])) {
            $current['savedSnippets'] = $this->mergeEntities(
                is_array($current['savedSnippets'] ?? null) ? $current['savedSnippets'] : [],
                $changes['savedSnippets'] ?? [],
                (array) ($changes['removedSnippetIds'] ?? []),
                true
            );
        }

        if (array_key_exists('activeTabId', $changes) && is_string($changes['activeTabId']) && $changes['activeTabId'] !== '') {
            $current['activeTabId'] = $changes['activeTabId'];
        }

        if (array_key_exists('preferences', $changes)) {
            if (!is_array($changes['preferences'])) {
                throw new \InvalidArgumentException('Field "changes.preferences" must be an object.');
            }
            $preferences = is_array($current['preferences'] ?? null) ? $current['preferences'] : [];
            $current['preferences'] = array_replace($preferences, $changes['preferences']);
        }

        foreach (['recentProjects', 'history'] as $key) {
            if (array_key_exists($key, $changes) && is_array($changes[$key])) {
                $current[$key] = $changes[$key];
            }
        }

        // One-way marker: environment defaults were applied once.
        if (!empty($changes['defaultsSeeded'])) {
            $current['defaults_seeded'] = true;
        }

        return $current;
    }

    /**
     * @param array<int, mixed> $existing
     * @param array<int, mixed> $removedIds
     * @return array<int, array<string, mixed>>
     */
    private function mergeEntities(array $existing, mixed $incoming, array $removedIds, bool $prependNew): array
    {
        if (!is_array($incoming)) {
            throw new \InvalidArgumentException('Entity patches must be arrays.');
        }

        $merged = [];
        foreach ($existing as $entity) {
            if (is_array($entity) && isset($entity['id'])) {
                $merged[(string) $entity['id']] = $entity;
            }
        }

        $new = [];
        foreach ($incoming as $entity) {
            if (!is_array($entity) || !isset($entity['id'])) {
                continue;
            }
            $id = (string) $entity['id'];
            $previousAt = (int) ($merged[$id]['updatedAt'] ?? 0);
            $incomingAt = (int) ($entity['updatedAt'] ?? 0);
            if ($incomingAt > 0 && $previousAt > $incomingAt) {
                // A newer edit already landed; ignore this late, stale write.
                continue;
            }
            if (isset($merged[$id])) {
                $merged[$id] = $entity;
            } else {
                $new[$id] = $entity;
            }
        }

        foreach ($removedIds as $id) {
            if (!is_string($id) && !is_int($id)) {
                throw new \InvalidArgumentException('Removed IDs must be strings.');
            }
            $strId = (string) $id;
            unset($merged[$strId], $new[$strId]);
        }

        $merged = $prependNew ? ($new + $merged) : ($merged + $new);

        return array_values($merged);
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
        @chmod($lockFile, 0600);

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
     * @throws \RuntimeException when the state could not be written
     */
    private function write(array $state): void
    {
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Could not encode studio state.');
        }

        // State contains user code and history: keep it private.
        $tmpFile = $this->stateFile . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmpFile, $json, LOCK_EX) === strlen($json) && @rename($tmpFile, $this->stateFile)) {
            @chmod($this->stateFile, 0600);
            return;
        }

        @unlink($tmpFile);
        if (@file_put_contents($this->stateFile, $json, LOCK_EX) !== strlen($json)) {
            throw new \RuntimeException('Could not persist studio state to ' . $this->stateFile);
        }
        @chmod($this->stateFile, 0600);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultState(): array
    {
        return [
            'rev' => 0,
            'defaults_seeded' => false,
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
                'fontSize' => 15,
            ],
        ];
    }
}
