<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\AuditLogStore;

/** Worker-compatible audit log admin APIs (admin.ts /audit/*). */
final class AuditController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function store(): AuditLogStore
    {
        return new AuditLogStore($this->app->config);
    }

    /** GET /api/admin/audit/logs */
    public function logs(Request $request): Response
    {
        $q = $request->query;
        $limit = isset($q['limit']) && is_numeric($q['limit']) ? (int) $q['limit'] : 100;
        if ($limit <= 0) {
            $limit = 100;
        }
        $limit = min($limit, 1000);
        $logs = $this->store()->query([
            'username' => isset($q['username']) ? trim((string) $q['username']) : '',
            'action' => isset($q['action']) ? trim((string) $q['action']) : '',
            'method' => isset($q['method']) ? trim((string) $q['method']) : '',
            'status' => isset($q['status']) ? trim((string) $q['status']) : '',
            'start_date' => isset($q['start_date']) ? trim((string) $q['start_date']) : '',
            'end_date' => isset($q['end_date']) ? trim((string) $q['end_date']) : '',
            'limit' => $limit,
        ]);
        return Response::json(['content' => $logs, 'total' => count($logs)]);
    }

    /** GET /api/admin/audit/stats */
    public function stats(Request $request): Response
    {
        return Response::json($this->store()->stats());
    }

    /** POST /api/admin/audit/cleanup */
    public function cleanup(Request $request): Response
    {
        $body = $request->json();
        $raw = $body['retention_days'] ?? null;
        $days = 30;
        if ($raw !== null && $raw !== '' && is_numeric($raw) && (int) $raw !== 0) {
            $days = (int) $raw;
        }
        $this->store()->cleanup($days);
        return Response::json(null, 'Cleaned up logs older than ' . $days . ' days');
    }
}
