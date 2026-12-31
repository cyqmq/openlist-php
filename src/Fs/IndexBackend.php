<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Config;
use OpenList\Support\Settings;

/**
 * Resolves the configured search index backend.
 *
 * Go's embedded Bleve cannot be reused from PHP, so `search_index=bleve` is
 * treated as "external search adapter selected by config.json bleve.engine":
 *
 *   search_index=meilisearch                      -> MeilisearchService
 *   search_index=bleve + engine=elasticsearch|es  -> ElasticsearchService
 *   search_index=bleve + engine=opensearch        -> ElasticsearchService
 *   search_index=bleve + engine=meilisearch       -> MeilisearchService
 *   anything else (database, database_non_full_text, none, bleve with an
 *   unknown/empty engine)                         -> built-in SQLite FTS5
 *
 * The bleve fallback is explicitly reported through the `fallback`/`reason`
 * fields instead of silently pretending to use Bleve. Callers surface it in
 * index progress (`warning`) and logs.
 */
final class IndexBackend
{
    public const SQLITE = 'sqlite';
    public const MEILISEARCH = 'meilisearch';
    public const ELASTICSEARCH = 'elasticsearch';

    /** Engine aliases accepted by the Elasticsearch/OpenSearch REST adapter. */
    public const ELASTIC_ENGINES = ['elasticsearch', 'opensearch', 'es'];

    /**
     * @return array{
     *   backend:string,
     *   search_index:string,
     *   engine:string,
     *   requested_engine:string,
     *   fallback:bool,
     *   reason:string,
     *   service:?class-string
     * }
     */
    public static function resolve(App|Config $appOrConfig, ?Settings $settings = null): array
    {
        if ($appOrConfig instanceof App) {
            $config = $appOrConfig->config;
            $settings ??= $appOrConfig->settings;
        } else {
            $config = $appOrConfig;
        }

        $searchIndex = $settings !== null ? (string) $settings->get('search_index', 'none') : 'none';
        $bleve = is_array($config->data['bleve'] ?? null) ? $config->data['bleve'] : [];
        $requested = strtolower(trim((string) ($bleve['engine'] ?? '')));

        if ($searchIndex === 'meilisearch') {
            return self::result(self::MEILISEARCH, $searchIndex, 'meilisearch', $requested, false, '', MeilisearchService::class);
        }

        if ($searchIndex === 'bleve') {
            if (in_array($requested, self::ELASTIC_ENGINES, true)) {
                $engine = $requested === 'es' ? 'elasticsearch' : $requested;
                return self::result(self::ELASTICSEARCH, $searchIndex, $engine, $requested, false, '', ElasticsearchService::class);
            }
            if ($requested === 'meilisearch') {
                return self::result(self::MEILISEARCH, $searchIndex, 'meilisearch', $requested, false, '', MeilisearchService::class);
            }
            $reason = $requested === ''
                ? 'search_index=bleve requires bleve.engine=elasticsearch|opensearch|meilisearch; using built-in SQLite FTS5 fallback'
                : 'search_index=bleve cannot use bleve.engine=' . $requested . ' from PHP (embedded Go Bleve is unavailable); using built-in SQLite FTS5 fallback';
            return self::result(self::SQLITE, $searchIndex, 'sqlite', $requested, true, $reason, null);
        }

        // database / database_non_full_text / none / unknown keep the historical SQLite FTS5 behavior.
        return self::result(self::SQLITE, $searchIndex, 'sqlite', $requested, false, '', null);
    }

    /** @param array{backend?:string} $resolved */
    public static function isExternal(array $resolved): bool
    {
        return ($resolved['backend'] ?? self::SQLITE) !== self::SQLITE;
    }

    /**
     * Create the service object for a resolved backend, or null for SQLite.
     *
     * @param array{backend?:string} $resolved
     */
    public static function createService(App|Config $appOrConfig, array $resolved): ?object
    {
        return match ($resolved['backend'] ?? self::SQLITE) {
            self::MEILISEARCH => new MeilisearchService($appOrConfig),
            self::ELASTICSEARCH => new ElasticsearchService($appOrConfig),
            default => null,
        };
    }

    /**
     * @return array{
     *   backend:string,
     *   search_index:string,
     *   engine:string,
     *   requested_engine:string,
     *   fallback:bool,
     *   reason:string,
     *   service:?class-string
     * }
     */
    private static function result(
        string $backend,
        string $searchIndex,
        string $engine,
        string $requestedEngine,
        bool $fallback,
        string $reason,
        ?string $service
    ): array {
        return [
            'backend' => $backend,
            'search_index' => $searchIndex,
            'engine' => $engine,
            'requested_engine' => $requestedEngine,
            'fallback' => $fallback,
            'reason' => $reason,
            'service' => $service,
        ];
    }
}
