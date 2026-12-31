<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\DiagnosticsService;

/**
 * PHP-specific debug / diagnostic APIs modeled after OpenList-Worker debug.ts.
 *
 * GET /api/debug/info         public profile (store/runtime) + admin extras
 * GET /api/debug/diagnostics  admin-only full PHP diagnostics
 * GET /api/debug/routes       admin-only registered route table
 * GET /api/debug/logs         admin-only sanitized log tail
 *
 * None of these endpoints return jwt_secret, tokens, cookies, storage
 * additions or config passwords.
 */
final class DebugController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private static function profile(string $message, array $data): Response
    {
        return Response::raw(
            (string) json_encode([
                'code' => 200,
                'message' => $message,
                'data' => $data,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'application/json; charset=utf-8',
            200
        );
    }

    /** Optional admin detection without forcing auth (Worker debug/info semantics). */
    private function optionalAdmin(Request $request): ?array
    {
        $auth = trim($request->header('authorization'));
        if ($auth === '') {
            return null;
        }
        try {
            $user = $this->app->auth->authenticate($request, false);
            return Users::isAdmin($user) ? $user : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** GET /api/debug/info */
    public function info(Request $request): Response
    {
        $svc = new DiagnosticsService($this->app);
        $data = [
            'runtime' => DiagnosticsService::runtimeString(),
            'runtime_type' => 'php',
            'timestamp' => DiagnosticsService::isoNow(),
            'store' => $svc->storeStatus(),
            'php' => $svc->phpSummary(),
        ];
        $admin = $this->optionalAdmin($request);
        if ($admin !== null) {
            $data['db_state'] = $svc->dbState();
            $data['issues'] = $svc->issues();
            $data['last_token_refresh'] = $svc->lastTokenRefresh();
            $data['authenticated_as'] = [
                'id' => (int) ($admin['id'] ?? 0),
                'username' => (string) ($admin['username'] ?? ''),
                'admin' => true,
            ];
        }
        return self::profile('OpenList debug profile generated', $data);
    }

    /** GET /api/debug/diagnostics */
    public function diagnostics(Request $request): Response
    {
        $svc = new DiagnosticsService($this->app);
        return self::profile('OpenList PHP diagnostics generated', $svc->diagnostics());
    }

    /** GET /api/debug/routes */
    public function routes(Request $request): Response
    {
        $routes = $this->app->routeList();
        $byAuth = ['none' => 0, 'auth' => 0, 'admin' => 0, 'not_guest' => 0, 'other' => 0];
        foreach ($routes as $r) {
            $level = (string) ($r['auth'] ?? 'other');
            $byAuth[array_key_exists($level, $byAuth) ? $level : 'other']++;
        }
        return self::profile('OpenList route table generated', [
            'timestamp' => DiagnosticsService::isoNow(),
            'total' => count($routes),
            'by_auth' => $byAuth,
            'note' => 'Dynamic routes (/api/task/*, /api/fs/media/item/*, annotations, progress and protocol mounts) are not listed in the static table.',
            'routes' => $routes,
        ]);
    }

    /** GET /api/debug/logs?lines=100 */
    public function logs(Request $request): Response
    {
        $lines = $request->int('lines', $request->int('limit', 100));
        if ($lines <= 0) {
            $lines = 100;
        }
        $lines = min($lines, 200);
        $svc = new DiagnosticsService($this->app);
        return self::profile('OpenList log tail generated', $svc->logTail($lines));
    }
}
