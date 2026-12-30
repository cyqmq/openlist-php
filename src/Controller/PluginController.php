<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\PluginStore;

/**
 * Plugin management API ported from OpenList-Worker
 * (src/backend/server/admin.ts "Plugin Management API").
 *
 * UI plugins are stored as data (script/style/entry_url/config schema) and
 * executed by the official frontend PluginEngine via /api/public/plugins.
 */
final class PluginController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function store(): PluginStore
    {
        return new PluginStore($this->app->store);
    }

    /** GET /api/admin/plugin/list */
    public function list(Request $request): Response
    {
        $plugins = $this->store()->all();
        return Response::json(['content' => $plugins, 'total' => count($plugins)]);
    }

    /** GET /api/admin/plugin/get?id=... */
    public function get(Request $request): Response
    {
        $id = trim((string) ($request->query['id'] ?? ''));
        if ($id === '') {
            return Response::error('id is required', 400);
        }
        $plugin = $this->store()->get($id);
        if ($plugin === null) {
            return Response::error('Plugin not found', 404);
        }
        return Response::json($plugin);
    }

    /** POST /api/admin/plugin/install */
    public function install(Request $request): Response
    {
        $body = $request->json();
        $pluginData = $body;
        if (isset($body['manifest_url']) && is_string($body['manifest_url']) && trim($body['manifest_url']) !== '') {
            [$manifest, $error] = PluginStore::fetchManifest($body['manifest_url']);
            if ($manifest === null) {
                return Response::error($error, 400);
            }
            $pluginData = array_merge($manifest, $body);
        }
        $id = trim((string) ($pluginData['id'] ?? ''));
        $name = trim((string) ($pluginData['name'] ?? ''));
        if ($id === '' || $name === '') {
            return Response::error('Plugin id and name are required', 400);
        }
        try {
            $new = $this->store()->install($pluginData);
        } catch (\Throwable $e) {
            return Response::error('Failed to install plugin: ' . $e->getMessage(), 500);
        }
        return Response::json($new, 'Plugin installed successfully');
    }

    /** POST /api/admin/plugin/update */
    public function update(Request $request): Response
    {
        $body = $request->json();
        $id = trim((string) ($body['id'] ?? ''));
        if ($id === '') {
            return Response::error('Plugin id is required', 400);
        }
        try {
            $updated = $this->store()->update($id, $body);
        } catch (\Throwable $e) {
            return Response::error('Failed to update plugin: ' . $e->getMessage(), 500);
        }
        if ($updated === null) {
            return Response::error('Plugin not found', 404);
        }
        return Response::json($updated, 'Plugin updated successfully');
    }

    /** POST /api/admin/plugin/toggle */
    public function toggle(Request $request): Response
    {
        $body = $request->json();
        $id = trim((string) ($body['id'] ?? ''));
        if ($id === '') {
            return Response::error('Plugin id is required', 400);
        }
        $enabled = array_key_exists('enabled', $body) ? (bool) $body['enabled'] : null;
        try {
            $res = $this->store()->toggle($id, $enabled);
        } catch (\Throwable $e) {
            return Response::error('Failed to toggle plugin: ' . $e->getMessage(), 500);
        }
        if ($res === null) {
            return Response::error('Plugin not found', 404);
        }
        return Response::json($res, $res['enabled'] ? 'Plugin enabled' : 'Plugin disabled');
    }

    /** POST /api/admin/plugin/delete?id=... (or {"id":...}) */
    public function delete(Request $request): Response
    {
        $id = trim((string) ($request->query['id'] ?? ''));
        if ($id === '') {
            $body = $request->json();
            $id = trim((string) ($body['id'] ?? ''));
        }
        if ($id === '') {
            return Response::error('Plugin id is required', 400);
        }
        try {
            $ok = $this->store()->delete($id);
        } catch (\Throwable $e) {
            return Response::error('Failed to delete plugin: ' . $e->getMessage(), 500);
        }
        if (!$ok) {
            return Response::error('Plugin not found', 404);
        }
        return Response::json(null, 'Plugin deleted successfully');
    }

    /** POST /api/admin/plugin/batch_save (raw array or {"plugins": [...]}) */
    public function batchSave(Request $request): Response
    {
        $body = $request->json();
        $plugins = array_is_list($body) ? $body : ($body['plugins'] ?? null);
        if (!is_array($plugins)) {
            return Response::error('plugins array is required', 400);
        }
        try {
            $count = $this->store()->replaceAll($plugins);
        } catch (\Throwable $e) {
            return Response::error('Failed to batch save plugins: ' . $e->getMessage(), 500);
        }
        return Response::json(['count' => $count], 'Plugins saved successfully');
    }
}
