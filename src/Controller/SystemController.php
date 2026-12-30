<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;

/**
 * Health / environment / storage-compat endpoints from OpenList-Worker
 * (router.ts /health, /healthz; public.ts /api/public/env_check;
 * admin.ts /api/admin/kv/status, /storage/refresh, /storage/refresh_one).
 */
final class SystemController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private const VERSION = 'v4.2.10';

    private static function rawJson(array $data, int $status = 200): Response
    {
        return Response::raw((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=utf-8', $status);
    }

    private function environment(): string
    {
        $env = getenv('ENVIRONMENT');
        return is_string($env) && $env !== '' ? $env : 'production';
    }

    /** GET /health (liveness marker) */
    public function health(Request $request): Response
    {
        return self::rawJson([
            'ok' => true,
            'name' => 'OpenList',
            'version' => self::VERSION,
            'environment' => $this->environment(),
        ]);
    }

    /** GET /healthz (real DB readiness probe) */
    public function healthz(Request $request): Response
    {
        $checks = [];
        $healthy = true;
        try {
            $pdo = $this->app->store->pdo();
            $pdo->query('SELECT 1');
            $storages = (int) $pdo->query('SELECT COUNT(*) FROM ' . $this->app->store->table('storages'))->fetchColumn();
            $users = (int) $pdo->query('SELECT COUNT(*) FROM ' . $this->app->store->table('users'))->fetchColumn();
            $checks['config'] = ['ok' => true, 'storages' => $storages, 'users' => $users];
        } catch (\Throwable $e) {
            $healthy = false;
            $checks['config'] = ['ok' => false, 'error' => $e->getMessage()];
        }
        $connected = $healthy;
        $checks['persistence'] = [
            'configured' => true,
            'connected' => $connected,
            'platform' => 'sqlite',
            'mode' => $connected ? 'sqlite' : 'unavailable',
            'error' => $healthy ? null : ($checks['config']['error'] ?? 'database unavailable'),
            'note' => $connected ? 'SQLite database is persistent' : null,
        ];
        $data = [
            'ok' => $healthy,
            'name' => 'OpenList',
            'version' => self::VERSION,
            'environment' => $this->environment(),
            'checks' => $checks,
        ];
        return self::rawJson($data, $healthy ? 200 : 503);
    }

    /** GET /api/public/env_check */
    public function envCheck(Request $request): Response
    {
        $available = true;
        $error = '';
        try {
            $this->app->store->pdo()->query('SELECT 1');
        } catch (\Throwable $e) {
            $available = false;
            $error = $e->getMessage();
        }
        $jwtReady = $this->app->config->jwtSecret() !== '';
        $issues = [];
        if (!$available) {
            $issues[] = [
                'code' => 'STORAGE_UNAVAILABLE',
                'level' => 'error',
                'summary' => 'Storage backend unavailable / SQLite database is not reachable',
                'message' => $error,
                'docUrl' => 'https://doc.oplist.org',
                'suggestion' => 'Check that the data directory is writable and PDO SQLite is available.',
            ];
        }
        if (!$jwtReady) {
            $issues[] = [
                'code' => 'JWT_SECRET_MISSING',
                'level' => 'warning',
                'summary' => 'JWT secret is not configured',
                'message' => 'jwt_secret is empty',
                'docUrl' => 'https://doc.oplist.org',
                'suggestion' => 'Set a random jwt_secret in config.json or OPENLIST_JWT_SECRET.',
            ];
        }
        $data = [
            'ready' => $available,
            'runtime' => [
                'serverless' => false,
                'platform' => PHP_OS_FAMILY,
                'php' => PHP_VERSION,
            ],
            'storage' => [
                'driver' => 'sqlite',
                'format' => 'sql',
                'available' => $available,
                'persistent' => true,
                'error' => $available ? null : $error,
            ],
            'jwt' => ['ready' => $jwtReady],
            'issues' => $issues,
        ];
        return Response::json($data);
    }

    /** GET /api/admin/kv/status */
    public function kvStatus(Request $request): Response
    {
        $connected = true;
        $error = null;
        try {
            $this->app->store->pdo()->query('SELECT 1');
        } catch (\Throwable $e) {
            $connected = false;
            $error = $e->getMessage();
        }
        return Response::json([
            'configured' => true,
            'connected' => $connected,
            'platform' => 'sqlite',
            'mode' => 'sqlite',
            'driver' => 'sqlite',
            'format' => 'sql',
            'available' => $connected,
            'error' => $error,
            'store' => [
                'driver' => 'sqlite',
                'format' => 'sql',
                'available' => $connected,
                'persistent' => true,
                'error' => $error,
            ],
        ]);
    }

    /** POST /api/admin/storage/refresh */
    public function storageRefresh(Request $request): Response
    {
        $body = $request->json();
        $idRaw = array_key_exists('id', $body) ? $body['id'] : ($request->query['id'] ?? null);
        $hasId = $idRaw !== null && (string) $idRaw !== '';
        return Response::json(['removed' => 0, 'storage_id' => $hasId ? $idRaw : null]);
    }

    /** POST /api/admin/storage/refresh_one */
    public function storageRefreshOne(Request $request): Response
    {
        $idRaw = $request->query['id'] ?? null;
        if ($idRaw === null || (string) $idRaw === '') {
            $body = $request->json();
            $idRaw = $body['id'] ?? null;
        }
        if ($idRaw === null || (string) $idRaw === '') {
            return Response::error('id is required', 400);
        }
        return Response::json(['removed' => 0, 'storage_id' => $idRaw]);
    }
}
