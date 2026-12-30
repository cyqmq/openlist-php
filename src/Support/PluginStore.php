<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Plugin persistence and CRUD semantics ported from OpenList-Worker
 * (src/backend/server/admin.ts + src/backend/internal/model/db.ts).
 *
 * The additive table follows Worker's schema: {prefix}plugins with JSON
 * columns for permissions/config_schema/config_values/target_hooks/tags.
 * Execution of UI plugins remains in OpenList-Frontend's PluginEngine, which
 * reads enabled plugins from GET /api/public/plugins.
 */
final class PluginStore
{
    private Store $store;
    private string $table;

    public function __construct(Store $store)
    {
        $this->store = $store;
        $this->table = $store->table('plugins');
        $this->ensureTable();
    }

    private function ensureTable(): void
    {
        $t = $this->table;
        $this->store->pdo()->exec('CREATE TABLE IF NOT EXISTS ' . $t . ' (
            "id" TEXT PRIMARY KEY,
            "name" TEXT DEFAULT \'\',
            "version" TEXT DEFAULT \'1.0.0\',
            "description" TEXT DEFAULT \'\',
            "author" TEXT DEFAULT \'Unknown\',
            "homepage" TEXT DEFAULT \'\',
            "repository" TEXT DEFAULT \'\',
            "icon" TEXT DEFAULT \'\',
            "type" TEXT DEFAULT \'ui\',
            "enabled" INTEGER DEFAULT 1,
            "high_privilege" INTEGER DEFAULT 0,
            "permissions" TEXT DEFAULT \'[]\',
            "entry_url" TEXT DEFAULT \'\',
            "script_content" TEXT DEFAULT \'\',
            "style_content" TEXT DEFAULT \'\',
            "config_schema" TEXT DEFAULT \'[]\',
            "config_values" TEXT DEFAULT \'{}\',
            "target_hooks" TEXT DEFAULT \'["global"]\',
            "is_builtin" INTEGER DEFAULT 0,
            "tags" TEXT DEFAULT \'[]\',
            "created_at" TEXT DEFAULT \'\',
            "updated_at" TEXT DEFAULT \'\'
        )');
    }

    private static function nowIso(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }

    /** @return array<int,array<string,mixed>> */
    public function all(bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM ' . $this->table . ($activeOnly ? ' WHERE "enabled" = 1' : '') . ' ORDER BY rowid ASC';
        $rows = $this->store->pdo()->query($sql)->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $this->rowToApi($row);
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        $row = $this->rowById($id);
        return $row === null ? null : $this->rowToApi($row);
    }

    /** @return array<string,mixed>|null */
    private function rowById(string $id): ?array
    {
        $st = $this->store->pdo()->prepare('SELECT * FROM ' . $this->table . ' WHERE "id" = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function install(array $data): array
    {
        $existing = $this->rowById((string) $data['id']);
        $existingInternal = $existing !== null ? $this->rowToInternal($existing) : null;
        $data['updated_at'] = self::nowIso();
        $plugin = $this->normalizeInput($data, $existingInternal);
        $this->save($plugin, $existing !== null);
        return $this->pluginToApi($plugin);
    }

    /**
     * @param array<string,mixed> $patch
     * @return array<string,mixed>|null
     */
    public function update(string $id, array $patch): ?array
    {
        $existing = $this->rowById($id);
        if ($existing === null) {
            return null;
        }
        $current = $this->rowToInternal($existing);
        $merged = $current;
        foreach ($patch as $k => $v) {
            if ($k === 'id' || $k === 'updated_at') {
                continue;
            }
            $merged[$k] = $v;
        }
        $merged['id'] = $id;
        $merged['created_at'] = array_key_exists('created_at', $patch)
            ? (string) $patch['created_at']
            : (string) ($current['created_at'] ?? self::nowIso());
        $merged['updated_at'] = self::nowIso();
        $plugin = $this->normalizeInput($merged, $current, false);
        $this->save($plugin, true);
        return $this->pluginToApi($plugin);
    }

    /**
     * @return array{id:string,enabled:bool}|null
     */
    public function toggle(string $id, ?bool $enabled = null): ?array
    {
        $existing = $this->rowById($id);
        if ($existing === null) {
            return null;
        }
        $current = $this->rowToInternal($existing);
        $target = $enabled ?? !(bool) $current['enabled'];
        $current['enabled'] = $target;
        $current['updated_at'] = self::nowIso();
        $this->save($this->normalizeRecord($current), true);
        return ['id' => $id, 'enabled' => $target];
    }

    public function delete(string $id): bool
    {
        $st = $this->store->pdo()->prepare('DELETE FROM ' . $this->table . ' WHERE "id" = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /** @param array<int,mixed> $plugins */
    public function replaceAll(array $plugins): int
    {
        $pdo = $this->store->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM ' . $this->table);
            $now = self::nowIso();
            $count = 0;
            foreach ($plugins as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (empty($item['id']) || empty($item['name'])) {
                    continue;
                }
                if (empty($item['created_at'])) {
                    $item['created_at'] = $now;
                }
                if (empty($item['updated_at'])) {
                    $item['updated_at'] = $now;
                }
                $plugin = $this->normalizeInput($item, null, false);
                if (empty($plugin['created_at'])) {
                    $plugin['created_at'] = $now;
                }
                if (empty($plugin['updated_at'])) {
                    $plugin['updated_at'] = $now;
                }
                $this->save($plugin, false);
                $count++;
            }
            $pdo->commit();
            return $count;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Fetch a plugin manifest URL for /plugin/install {manifest_url}.
     *
     * @return array{0:?array<string,mixed>,1:string} manifest or error message
     */
    public static function fetchManifest(string $url): array
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return [null, 'Network error fetching plugin manifest: invalid URL'];
        }
        if (!function_exists('curl_init')) {
            return [null, 'Network error fetching plugin manifest: curl extension is required'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'OpenList-PHP-Plugin/1.0',
        ]);
        $out = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out === false) {
            return [null, 'Network error fetching plugin manifest: ' . $err];
        }
        if ($status < 200 || $status >= 300) {
            return [null, 'Failed to fetch plugin manifest from URL: HTTP ' . $status];
        }
        $data = json_decode((string) $out, true);
        if (!is_array($data)) {
            return [null, 'Network error fetching plugin manifest: invalid JSON'];
        }
        return [$data, ''];
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    private function normalizeInput(array $input, ?array $existing, bool $preserveCreatedAt = true): array
    {
        $now = self::nowIso();
        $id = (string) ($input['id'] ?? '');
        $name = (string) ($input['name'] ?? '');
        $created = $existing['created_at'] ?? ($preserveCreatedAt ? $now : (string) ($input['created_at'] ?? $now));
        if ($preserveCreatedAt && $existing === null && !empty($input['created_at'])) {
            // install replaces existing created_at from row; fresh install always uses now (Worker behavior)
            $created = $now;
        }
        $configValues = $input['config_values'] ?? null;
        if ($configValues === null || $configValues === '') {
            $configValues = $input['default_config'] ?? [];
        }
        $configValues = self::toArray($configValues, []);
        return [
            'id' => $id,
            'name' => $name,
            'version' => self::strVal($input['version'] ?? '1.0.0', '1.0.0'),
            'description' => self::strVal($input['description'] ?? '', ''),
            'author' => self::strVal($input['author'] ?? 'Unknown', 'Unknown'),
            'homepage' => self::strVal($input['homepage'] ?? '', ''),
            'repository' => self::strVal($input['repository'] ?? '', ''),
            'icon' => self::strVal($input['icon'] ?? '', ''),
            'type' => self::strVal($input['type'] ?? 'ui', 'ui') ?: 'ui',
            'enabled' => array_key_exists('enabled', $input) ? (bool) $input['enabled'] : true,
            'high_privilege' => (bool) ($input['high_privilege'] ?? false),
            'permissions' => self::toList($input['permissions'] ?? []),
            'entry_url' => self::strVal($input['entry_url'] ?? '', ''),
            'script_content' => self::strVal($input['script_content'] ?? '', ''),
            'style_content' => self::strVal($input['style_content'] ?? '', ''),
            'config_schema' => self::toList($input['config_schema'] ?? []),
            'config_values' => $configValues,
            'target_hooks' => array_key_exists('target_hooks', $input) && is_array($input['target_hooks'])
                ? array_values($input['target_hooks'])
                : ['global'],
            'is_builtin' => (bool) ($input['is_builtin'] ?? false),
            'tags' => self::toList($input['tags'] ?? []),
            'created_at' => (string) $created,
            'updated_at' => (string) ($input['updated_at'] ?? $now),
        ];
    }

    /** @param array<string,mixed> $plugin */
    private function normalizeRecord(array $plugin): array
    {
        return [
            'id' => (string) ($plugin['id'] ?? ''),
            'name' => (string) ($plugin['name'] ?? ''),
            'version' => (string) ($plugin['version'] ?? '1.0.0'),
            'description' => (string) ($plugin['description'] ?? ''),
            'author' => (string) ($plugin['author'] ?? 'Unknown'),
            'homepage' => (string) ($plugin['homepage'] ?? ''),
            'repository' => (string) ($plugin['repository'] ?? ''),
            'icon' => (string) ($plugin['icon'] ?? ''),
            'type' => (string) ($plugin['type'] ?? 'ui'),
            'enabled' => (bool) ($plugin['enabled'] ?? true),
            'high_privilege' => (bool) ($plugin['high_privilege'] ?? false),
            'permissions' => is_array($plugin['permissions'] ?? null) ? array_values($plugin['permissions']) : [],
            'entry_url' => (string) ($plugin['entry_url'] ?? ''),
            'script_content' => (string) ($plugin['script_content'] ?? ''),
            'style_content' => (string) ($plugin['style_content'] ?? ''),
            'config_schema' => is_array($plugin['config_schema'] ?? null) ? array_values($plugin['config_schema']) : [],
            'config_values' => is_array($plugin['config_values'] ?? null) ? $plugin['config_values'] : [],
            'target_hooks' => is_array($plugin['target_hooks'] ?? null) ? array_values($plugin['target_hooks']) : ['global'],
            'is_builtin' => (bool) ($plugin['is_builtin'] ?? false),
            'tags' => is_array($plugin['tags'] ?? null) ? array_values($plugin['tags']) : [],
            'created_at' => (string) ($plugin['created_at'] ?? ''),
            'updated_at' => (string) ($plugin['updated_at'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $plugin */
    private function save(array $plugin, bool $exists): void
    {
        $pdo = $this->store->pdo();
        $cols = [
            'name', 'version', 'description', 'author', 'homepage', 'repository', 'icon', 'type',
            'enabled', 'high_privilege', 'permissions', 'entry_url', 'script_content', 'style_content',
            'config_schema', 'config_values', 'target_hooks', 'is_builtin', 'tags', 'created_at', 'updated_at',
        ];
        $values = $this->recordToDb($plugin);
        if ($exists) {
            $sets = [];
            $params = [];
            foreach ($cols as $c) {
                $sets[] = '"' . $c . '" = ?';
                $params[] = $values[$c];
            }
            $params[] = (string) $plugin['id'];
            $st = $pdo->prepare('UPDATE ' . $this->table . ' SET ' . implode(', ', $sets) . ' WHERE "id" = ?');
            $st->execute($params);
            return;
        }
        $names = array_merge(['id'], $cols);
        $sql = 'INSERT INTO ' . $this->table . ' ("' . implode('","', $names) . '") VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')';
        $params = [(string) $plugin['id']];
        foreach ($cols as $c) {
            $params[] = $values[$c];
        }
        $pdo->prepare($sql)->execute($params);
    }

    /**
     * @param array<string,mixed> $plugin
     * @return array<string,mixed>
     */
    private function recordToDb(array $plugin): array
    {
        $json = static fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return [
            'name' => (string) $plugin['name'],
            'version' => (string) $plugin['version'],
            'description' => (string) $plugin['description'],
            'author' => (string) $plugin['author'],
            'homepage' => (string) $plugin['homepage'],
            'repository' => (string) $plugin['repository'],
            'icon' => (string) $plugin['icon'],
            'type' => (string) $plugin['type'],
            'enabled' => !empty($plugin['enabled']) ? 1 : 0,
            'high_privilege' => !empty($plugin['high_privilege']) ? 1 : 0,
            'permissions' => $json($plugin['permissions'] ?? []),
            'entry_url' => (string) $plugin['entry_url'],
            'script_content' => (string) $plugin['script_content'],
            'style_content' => (string) $plugin['style_content'],
            'config_schema' => $json($plugin['config_schema'] ?? []),
            'config_values' => $json((object) (is_array($plugin['config_values'] ?? null) ? $plugin['config_values'] : [])),
            'target_hooks' => $json($plugin['target_hooks'] ?? ['global']),
            'is_builtin' => !empty($plugin['is_builtin']) ? 1 : 0,
            'tags' => $json($plugin['tags'] ?? []),
            'created_at' => (string) $plugin['created_at'],
            'updated_at' => (string) $plugin['updated_at'],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function rowToInternal(array $row): array
    {
        $decode = static function (mixed $v, mixed $default): mixed {
            if (is_string($v) && trim($v) !== '') {
                $d = json_decode($v, true);
                if (is_array($d)) {
                    return $d;
                }
            }
            return $default;
        };
        return [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'version' => (string) ($row['version'] ?? '1.0.0'),
            'description' => (string) ($row['description'] ?? ''),
            'author' => (string) ($row['author'] ?? 'Unknown'),
            'homepage' => (string) ($row['homepage'] ?? ''),
            'repository' => (string) ($row['repository'] ?? ''),
            'icon' => (string) ($row['icon'] ?? ''),
            'type' => (string) ($row['type'] ?? 'ui'),
            'enabled' => ((int) ($row['enabled'] ?? 1)) !== 0,
            'high_privilege' => ((int) ($row['high_privilege'] ?? 0)) !== 0,
            'permissions' => $decode($row['permissions'] ?? '[]', []),
            'entry_url' => (string) ($row['entry_url'] ?? ''),
            'script_content' => (string) ($row['script_content'] ?? ''),
            'style_content' => (string) ($row['style_content'] ?? ''),
            'config_schema' => $decode($row['config_schema'] ?? '[]', []),
            'config_values' => $decode($row['config_values'] ?? '{}', []),
            'target_hooks' => $decode($row['target_hooks'] ?? '["global"]', ['global']),
            'is_builtin' => ((int) ($row['is_builtin'] ?? 0)) !== 0,
            'tags' => $decode($row['tags'] ?? '[]', []),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function rowToApi(array $row): array
    {
        return $this->pluginToApi($this->rowToInternal($row));
    }

    /** @param array<string,mixed> $plugin @return array<string,mixed> */
    private function pluginToApi(array $plugin): array
    {
        $p = $this->normalizeRecord($plugin);
        if ($p['config_values'] === []) {
            $p['config_values'] = new \stdClass();
        }
        return $p;
    }

    private static function strVal(mixed $v, string $default): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        return $default;
    }

    /** @return array<int,mixed> */
    private static function toList(mixed $v): array
    {
        $a = self::toArray($v, []);
        return array_values($a);
    }

    /** @return array<mixed> */
    private static function toArray(mixed $v, array $default): array
    {
        if (is_array($v)) {
            return $v;
        }
        if ($v instanceof \stdClass) {
            return (array) $v;
        }
        if (is_string($v) && trim($v) !== '') {
            $d = json_decode($v, true);
            if (is_array($d)) {
                return $d;
            }
        }
        return $default;
    }
}
