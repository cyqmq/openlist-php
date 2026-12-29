<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Fs\TaskService;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;

/**
 * Port of server/handles/task.go: /api/task/{type}/{action}.
 */
final class TaskController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function fail(string $message, int $code = 500): never
    {
        throw new ApiException($message, $code);
    }

    public function handle(Request $request, string $type, string $action): Response
    {
        $user = $this->app->user;
        $isAdmin = Users::isAdmin($user);
        $uid = (int) $user['id'];
        $tasks = $this->app->tasks();
        $creatorFilter = $isAdmin ? null : $uid;

        switch ($action) {
            case 'undone':
                $rows = $this->app->store->tasksByType($type, $creatorFilter, TaskService::STATES_UNDONE);
                return Response::json(array_map([$tasks, 'toInfo'], $rows));
            case 'done':
                $rows = $this->app->store->tasksByType($type, $creatorFilter, TaskService::STATES_DONE);
                return Response::json(array_map([$tasks, 'toInfo'], $rows));
            case 'clear_done':
                $tasks->removeByStates($type, $creatorFilter, TaskService::STATES_DONE);
                return Response::json(null);
            case 'clear_succeeded':
                $tasks->removeByStates($type, $creatorFilter, ['succeeded']);
                return Response::json(null);
            case 'retry_failed':
                foreach ($this->app->store->tasksByType($type, $creatorFilter, ['failed']) as $row) {
                    $tasks->retry((string) $row['id']);
                }
                return Response::json(null);
            case 'info':
                return Response::json($tasks->toInfo($this->findOwned($request, $type)));
            case 'cancel':
                $tasks->cancel((string) $this->findOwned($request, $type)['id']);
                return Response::json(null);
            case 'delete':
                $tasks->delete((string) $this->findOwned($request, $type)['id']);
                return Response::json(null);
            case 'retry':
                $tasks->retry((string) $this->findOwned($request, $type)['id']);
                return Response::json(null);
            case 'cancel_some':
                return $this->batch($request, $type, 'cancel');
            case 'delete_some':
                return $this->batch($request, $type, 'delete');
            case 'retry_some':
                return $this->batch($request, $type, 'retry');
        }
        return Response::error('not found: /api/task/' . $type . '/' . $action, 404);
    }

    /** @return array<string,mixed> */
    private function findOwned(Request $request, string $type): array
    {
        $user = $this->app->user;
        $tid = $request->str('tid');
        $task = $tid === '' ? null : $this->app->store->taskById($tid);
        if ($task === null || $task['type'] !== $type
            || (!Users::isAdmin($user) && (int) $task['creator_id'] !== (int) $user['id'])) {
            $this->fail('task not found', 404);
        }
        return $task;
    }

    private function batch(Request $request, string $type, string $operation): Response
    {
        $user = $this->app->user;
        $isAdmin = Users::isAdmin($user);
        $decoded = json_decode($request->rawBody(), true);
        $tids = [];
        if (is_array($decoded)) {
            if (array_is_list($decoded)) {
                $tids = $decoded;
            } elseif (isset($decoded['tids']) && is_array($decoded['tids'])) {
                $tids = $decoded['tids'];
            }
        } elseif ($request->isForm()) {
            $form = $request->form();
            if (isset($form['tids'])) {
                $tids = is_array($form['tids']) ? $form['tids'] : [$form['tids']];
            }
        }
        $errors = [];
        $tasks = $this->app->tasks();
        foreach ($tids as $tid) {
            $tid = (string) $tid;
            $task = $this->app->store->taskById($tid);
            if ($task === null || $task['type'] !== $type
                || (!$isAdmin && (int) $task['creator_id'] !== (int) $user['id'])) {
                $errors[$tid] = 'task not found';
                continue;
            }
            if ($operation === 'cancel') {
                $tasks->cancel($tid);
            } elseif ($operation === 'delete') {
                $tasks->delete($tid);
            } elseif ($operation === 'retry') {
                $tasks->retry($tid);
            }
        }
        return Response::json((object) $errors);
    }
}
