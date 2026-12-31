<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\TokenRefreshService;

/**
 * Token refresh endpoint (port of OpenList-Worker /api/task/refresh).
 *
 * Expected route wiring (done by App.php owner):
 *   POST /api/task/refresh          -> [ 'none', TokenRefreshController::class . '::handle' ]
 *       (handle accepts a cron secret OR a valid admin JWT)
 *   POST /api/admin/token/refresh   -> [ 'admin', TokenRefreshController::class . '::refresh' ]
 *       (or [ 'none', ...'::handle' ] to also allow cron secret)
 */
final class TokenRefreshController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * Auth wrapper for routes registered with auth level "none": allows either
     * a valid cron secret (when $allowCronSecret is true) or an admin token.
     */
    public function handle(Request $request, bool $allowCronSecret = true): Response
    {
        if ($allowCronSecret && $this->isCronAuthorized($request)) {
            return $this->refresh($request);
        }
        try {
            $user = $this->app->auth->authenticate($request, false);
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode, $e->data);
        }
        if (!Users::isAdmin($user)) {
            return Response::error('You are not an admin', 403);
        }
        return $this->refresh($request);
    }

    /**
     * Execute the token refresh. Optional "storage_id" body/query parameter
     * limits the run to a single enabled storage.
     */
    public function refresh(Request $request): Response
    {
        $storageId = $request->int('storage_id', 0);
        $summary = (new TokenRefreshService($this->app))->run($storageId > 0 ? $storageId : null);

        $data = [
            'refreshed' => $summary['refreshed'],
            'failed' => $summary['failed'],
            'total' => $summary['total'],
            'results' => $summary['results'],
            'timestamp' => $summary['timestamp'],
            'last_refresh_at' => $summary['timestamp'],
        ];

        if ($summary['failed'] > 0) {
            $response = Response::error(
                'token refresh failed: ' . $summary['failed'] . '/' . $summary['total'] . ' storage(s) failed',
                500,
                $data
            );
            // Worker answers HTTP 500 (not just JSON code 500) so schedulers
            // and uptime probes notice failed refresh runs.
            $response->status = 500;
            return $response;
        }

        return Response::json($data, 'token refresh executed');
    }

    /**
     * Whether the request carries the scheduler/cron secret via
     * X-Cron-Secret header, JSON body (cron_secret/secret) or query
     * (cron_secret/secret). Uses timing-safe comparison.
     */
    public function isCronAuthorized(Request $request): bool
    {
        $secret = $this->cronSecretValue();
        if ($secret === '') {
            return false;
        }

        $header = $request->header('x-cron-secret');
        if ($header !== '' && hash_equals($secret, $header)) {
            return true;
        }

        foreach (['cron_secret', 'secret'] as $key) {
            $value = $request->query[$key] ?? null;
            if (is_string($value) && $value !== '' && hash_equals($secret, $value)) {
                return true;
            }
        }

        $body = $request->json();
        foreach (['cron_secret', 'secret'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '' && hash_equals($secret, $value)) {
                return true;
            }
        }

        return false;
    }

    /** Worker-compatible alias for isCronAuthorized(). */
    public function cronSecret(Request $request): bool
    {
        return $this->isCronAuthorized($request);
    }

    private function cronSecretValue(): string
    {
        foreach (['JWT_SECRET', 'CRON_SECRET', 'OPENLIST_CRON_SECRET'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
            $env = $_ENV[$name] ?? null;
            if (is_string($env) && $env !== '') {
                return $env;
            }
            $server = $_SERVER[$name] ?? null;
            if (is_string($server) && $server !== '') {
                return $server;
            }
        }
        return $this->app->config->jwtSecret();
    }
}
