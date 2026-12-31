<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\DriverRegistry;
use OpenList\Fs\Fs;
use OpenList\Fs\IndexService;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\McpEventStore;
use OpenList\Support\Path;
use OpenList\Support\Settings;
use OpenList\Support\Store;
use OpenList\Support\Util;

/**
 * Port of server/handles/{storage,user,driver,setting,meta}.go (admin APIs).
 */
final class AdminController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function pageParams(Request $request): array
    {
        $page = max(1, $request->int('page', 1));
        $perPage = $request->int('per_page', 0);
        if ($perPage < 1) {
            $perPage = PHP_INT_MAX;
        }
        return [$page, $perPage];
    }

    // ==================================================================
    // Storage
    // ==================================================================

    private function storageApi(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'mount_path' => (string) $s['mount_path'],
            'order' => (int) $s['order'],
            'driver' => (string) $s['driver'],
            'cache_expiration' => (int) $s['cache_expiration'],
            'custom_cache_policies' => (string) $s['custom_cache_policies'],
            'status' => (string) $s['status'],
            'addition' => (string) $s['addition'],
            'remark' => (string) $s['remark'],
            'modified' => Util::rfc3339(Util::parseTime($s['modified'])),
            'disabled' => (bool) $s['disabled'],
            'disable_index' => (bool) $s['disable_index'],
            'enable_sign' => (bool) $s['enable_sign'],
            'seed_policy' => (string) $s['seed_policy'],
            'order_by' => (string) $s['order_by'],
            'order_direction' => (string) $s['order_direction'],
            'extract_folder' => (string) $s['extract_folder'],
            'web_proxy' => (bool) $s['web_proxy'],
            'webdav_policy' => (string) $s['webdav_policy'],
            'proxy_range' => (bool) $s['proxy_range'],
            'down_proxy_url' => (string) $s['down_proxy_url'],
            'disable_proxy_sign' => (bool) $s['disable_proxy_sign'],
        ];
    }

    private function storageFromRequest(Request $request, ?array $old = null): array
    {
        $base = $old ?? Store::normalizeStorage([]);
        $get = static function (string $key, mixed $default) use ($request, $base): mixed {
            $v = $request->param($key, null);
            return $v === null ? ($base[$key] ?? $default) : $v;
        };
        $addition = $get('addition', '{}');
        if (!is_string($addition)) {
            $addition = json_encode($addition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $driver = (string) $get('driver', '');
        $webProxy = $get('web_proxy', false);
        // Default web_proxy=true for drivers that prefer proxying (e.g. WebDav).
        if ($old === null && $request->param('web_proxy', null) === null) {
            $map = DriverRegistry::infoMap();
            if (!empty($map[$driver]['config']['prefer_proxy'])) {
                $webProxy = true;
            }
        }
        return [
            'id' => $old['id'] ?? 0,
            'mount_path' => Path::fixAndClean((string) $get('mount_path', '/')),
            'order' => (int) $get('order', 0),
            'driver' => $driver,
            'cache_expiration' => (int) $get('cache_expiration', 0),
            'custom_cache_policies' => (string) $get('custom_cache_policies', ''),
            'status' => (string) $get('status', ''),
            'addition' => $addition,
            'remark' => (string) $get('remark', ''),
            'modified' => Util::dbTime(time()),
            'disabled' => self::toBool($get('disabled', false)),
            'disable_index' => self::toBool($get('disable_index', false)),
            'enable_sign' => self::toBool($get('enable_sign', false)),
            'seed_policy' => (string) $get('seed_policy', 'inherit'),
            'order_by' => (string) $get('order_by', ''),
            'order_direction' => (string) $get('order_direction', ''),
            'extract_folder' => (string) $get('extract_folder', ''),
            'web_proxy' => self::toBool($webProxy),
            'webdav_policy' => (string) $get('webdav_policy', ''),
            'proxy_range' => self::toBool($get('proxy_range', false)),
            'down_proxy_url' => (string) $get('down_proxy_url', ''),
            'disable_proxy_sign' => self::toBool($get('disable_proxy_sign', false)),
        ];
    }

    private static function toBool(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_string($v)) {
            return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
        }
        return (bool) $v;
    }

    /** Try to initialise a storage row; returns error message or null. */
    private function testStorage(array $storage): ?string
    {
        try {
            $driver = DriverRegistry::create($storage['driver'], $this->app->fs);
            $storage['modified_ts'] = Util::parseTime($storage['modified']);
            $driver->init($storage);
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    public function storageList(Request $request): Response
    {
        [$page, $perPage] = $this->pageParams($request);
        [$rows, $total] = $this->app->store->storages($page, $perPage);
        $instances = [];
        foreach ($this->app->fs->instances() as $inst) {
            $instances[(int) $inst['storage']['id']] = $inst;
        }
        $hideDetails = $this->app->settings->getBool('hide_storage_details_in_manage_page', true);
        $content = [];
        foreach ($rows as $row) {
            $api = $this->storageApi($row);
            if (!$hideDetails && isset($instances[(int) $row['id']])) {
                try {
                    $d = $instances[(int) $row['id']]['driver']->details();
                    if ($d !== null) {
                        $api['mount_details'] = $d;
                    }
                } catch (\Throwable) {
                }
            }
            $content[] = $api;
        }
        return Response::json(['content' => $content, 'total' => $total]);
    }

    public function storageGet(Request $request): Response
    {
        $id = $request->int('id', 0);
        $row = $this->app->store->storageById($id);
        if ($row === null) {
            return Response::error('failed get storage: record not found', 500);
        }
        return Response::json($this->storageApi($row));
    }

    public function storageCreate(Request $request): Response
    {
        if (!DriverRegistry::has($request->str('driver'))) {
            return Response::error('failed get driver new: no driver named: ' . $request->str('driver'), 500);
        }
        $row = $this->storageFromRequest($request);
        if ($row['mount_path'] === '') {
            return Response::error('mount_path is required', 400);
        }
        if ($this->app->store->storageByMountPath($row['mount_path']) !== null) {
            return Response::error('failed create storage in database: UNIQUE constraint failed: ' . $this->app->store->prefix() . 'storages.mount_path', 500);
        }
        try {
            $id = $this->app->store->createStorage($row);
        } catch (\Throwable $e) {
            return Response::error('failed create storage in database: ' . $e->getMessage(), 500);
        }
        $row['id'] = $id;
        $this->notifyStorageChanged($id);
        $err = $this->testStorage($row);
        if ($err !== null) {
            $this->app->store->setStorageStatus($id, $err);
            return Response::error($err, 500, ['id' => $id]);
        }
        return Response::json(['id' => $id]);
    }

    /** Notify MCP subscribers after storage create/update/delete/toggle. */
    private function notifyStorageChanged(int $id = 0): void
    {
        $uris = ['openlist://server/info', 'openlist://storages'];
        if ($id > 0) {
            $uris[] = 'openlist://storage/' . $id;
        }
        McpEventStore::notifyResourcesUpdated($this->app->config, $uris);
    }

    public function storageUpdate(Request $request): Response
    {
        $id = $request->int('id', 0);
        $old = $this->app->store->storageById($id);
        if ($old === null) {
            return Response::error('failed get storage: record not found', 500);
        }
        if (!DriverRegistry::has($request->str('driver', $old['driver']))) {
            return Response::error('failed get driver new: no driver named: ' . $request->str('driver', $old['driver']), 500);
        }
        $row = $this->storageFromRequest($request, $old);
        $other = $this->app->store->storageByMountPath($row['mount_path']);
        if ($other !== null && (int) $other['id'] !== $id) {
            return Response::error('failed update storage in database: UNIQUE constraint failed: ' . $this->app->store->prefix() . 'storages.mount_path', 500);
        }
        $row['status'] = '';
        try {
            $this->app->store->updateStorage($row);
        } catch (\Throwable $e) {
            return Response::error('failed update storage in database: ' . $e->getMessage(), 500);
        }
        $this->notifyStorageChanged($id);
        $err = $this->testStorage($row);
        if ($err !== null) {
            $this->app->store->setStorageStatus($id, $err);
            return Response::error($err, 500);
        }
        return Response::json(null);
    }

    public function storageDelete(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($this->app->store->storageById($id) === null) {
            return Response::error('failed get storage: record not found', 500);
        }
        $this->app->store->deleteStorage($id);
        $this->notifyStorageChanged($id);
        return Response::json(null);
    }

    public function storageEnable(Request $request): Response
    {
        return $this->setStorageDisabled($request, false);
    }

    public function storageDisable(Request $request): Response
    {
        return $this->setStorageDisabled($request, true);
    }

    private function setStorageDisabled(Request $request, bool $disabled): Response
    {
        $id = $request->int('id', 0);
        $row = $this->app->store->storageById($id);
        if ($row === null) {
            return Response::error('failed get storage: record not found', 500);
        }
        $row['disabled'] = $disabled;
        $row['modified'] = Util::dbTime(time());
        if (!$disabled) {
            $row['status'] = '';
        }
        $this->app->store->updateStorage($row);
        $this->notifyStorageChanged($id);
        if (!$disabled) {
            $err = $this->testStorage($row);
            if ($err !== null) {
                $this->app->store->setStorageStatus($id, $err);
                return Response::error($err, 500);
            }
        }
        return Response::json(null);
    }

    public function storageLoadAll(Request $request): Response
    {
        // Storages are loaded per request in PHP; nothing to reload.
        return Response::json(null);
    }

    // ==================================================================
    // Driver
    // ==================================================================

    public function driverList(Request $request): Response
    {
        return Response::json(DriverRegistry::infoMap());
    }

    public function driverNames(Request $request): Response
    {
        return Response::json(DriverRegistry::names());
    }

    public function driverInfo(Request $request): Response
    {
        $driver = $request->str('driver');
        $map = DriverRegistry::infoMap();
        if (!isset($map[$driver])) {
            return Response::error('driver [' . $driver . '] not found', 404);
        }
        return Response::json($map[$driver]);
    }

    // ==================================================================
    // Users
    // ==================================================================

    public function userList(Request $request): Response
    {
        [$page, $perPage] = $this->pageParams($request);
        [$rows, $total] = $this->app->store->users($page, $perPage);
        $content = array_map(static fn (array $u) => Users::toApi($u, false), $rows);
        return Response::json(['content' => $content, 'total' => $total]);
    }

    public function userGet(Request $request): Response
    {
        $user = $this->app->store->userById($request->int('id', 0));
        if ($user === null) {
            return Response::error('failed get old user: record not found', 500);
        }
        return Response::json(Users::toApi($user, false));
    }

    public function userCreate(Request $request): Response
    {
        $role = $request->int('role', Users::ROLE_GENERAL);
        if ($role === Users::ROLE_ADMIN || $role === Users::ROLE_GUEST) {
            return Response::error('admin or guest user can not be created', 400);
        }
        $username = trim($request->str('username'));
        if ($username === '') {
            return Response::error('username is required', 400);
        }
        if ($this->app->store->userByName($username) !== null) {
            return Response::error('failed create user: UNIQUE constraint failed: ' . $this->app->store->prefix() . 'users.username', 500);
        }
        $user = [
            'username' => $username,
            'base_path' => Path::fixAndClean($request->str('base_path', '/')),
            'role' => $role,
            'disabled' => $request->bool('disabled', false),
            'permission' => $request->int('permission', 0),
            'otp_secret' => '',
            'sso_id' => $request->str('sso_id'),
            'authn' => '[]',
            'allow_ldap' => $request->bool('allow_ldap', true),
        ];
        Users::setPassword($user, $request->str('password'));
        $this->app->store->createUser($user);
        return Response::json(null);
    }

    public function userUpdate(Request $request): Response
    {
        $old = $this->app->store->userById($request->int('id', 0));
        if ($old === null) {
            return Response::error('failed get old user: record not found', 500);
        }
        $role = $request->int('role', (int) $old['role']);
        if ($role !== (int) $old['role']) {
            return Response::error('role can not be changed', 400);
        }
        $user = $old;
        $user['username'] = $request->str('username', (string) $old['username']);
        if ($user['username'] === '') {
            return Response::error('username is required', 400);
        }
        $existing = $this->app->store->userByName($user['username']);
        if ($existing !== null && (int) $existing['id'] !== (int) $old['id']) {
            return Response::error('failed update user: UNIQUE constraint failed: ' . $this->app->store->prefix() . 'users.username', 500);
        }
        $user['base_path'] = Path::fixAndClean($request->str('base_path', (string) $old['base_path']));
        $user['disabled'] = $request->bool('disabled', (bool) $old['disabled']);
        $user['permission'] = $request->int('permission', (int) $old['permission']);
        $user['sso_id'] = $request->str('sso_id', (string) $old['sso_id']);
        $user['allow_ldap'] = $request->bool('allow_ldap', (bool) $old['allow_ldap']);
        $pwd = $request->str('password');
        if ($pwd !== '') {
            Users::setPassword($user, $pwd);
        }
        $otp = $request->str('otp_secret');
        if ($otp !== '') {
            $user['otp_secret'] = $otp;
        }
        if ($user['disabled'] && (int) $old['role'] === Users::ROLE_ADMIN) {
            return Response::error('admin user can not be disabled', 400);
        }
        $user['password'] = '';
        $this->app->store->updateUser($user);
        return Response::json(null);
    }

    public function userDelete(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($this->app->store->userById($id) === null) {
            return Response::error('failed get user: record not found', 500);
        }
        $this->app->store->deleteUser($id);
        return Response::json(null);
    }

    public function userCancel2fa(Request $request): Response
    {
        $user = $this->app->store->userById($request->int('id', 0));
        if ($user === null) {
            return Response::error('failed get old user: record not found', 500);
        }
        $user['otp_secret'] = '';
        $this->app->store->updateUser($user);
        return Response::json(null);
    }

    /** POST /api/admin/setting/set_aria2 */
    public function setAria2(Request $request): Response
    {
        $this->app->settings->set('aria2_uri', $request->str('uri'));
        $this->app->settings->set('aria2_secret', $request->str('secret'));
        return Response::json('ok');
    }

    /** POST /api/admin/setting/set_qbit */
    public function setQbittorrent(Request $request): Response
    {
        $this->app->settings->set('qbittorrent_url', $request->str('url'));
        $this->app->settings->set('qbittorrent_seedtime', (string) $request->int('seedtime', 0));
        return Response::json('ok');
    }

    /** POST /api/admin/setting/set_transmission */
    public function setTransmission(Request $request): Response
    {
        $this->app->settings->set('transmission_uri', $request->str('uri'));
        $this->app->settings->set('transmission_seedtime', (string) $request->int('seedtime', 0));
        return Response::json('ok');
    }

    /**
     * Shared validation/save for cloud-native offline download tool settings
     * (port of validateOfflineDownloadStorage + saveAndInitOfflineDownloadTool).
     *
     * @param array<int,string> $settingKeys
     */
    private function saveNativeOfflineTool(Request $request, string $nativeTool, array $settingKeys, bool $withCallback = false): Response
    {
        $tempDir = trim($request->str('temp_dir'));
        if ($tempDir !== '') {
            $path = Path::fixAndClean($tempDir);
            try {
                [, , $storage] = $this->app->fs->resolve($path);
            } catch (\Throwable) {
                return Response::error('storage does not exists', 400);
            }
            $cfg = DriverRegistry::infoMap()[$storage['driver'] ?? '']['config'] ?? [];
            if (!empty($cfg['check_status']) && (string) ($storage['status'] ?? '') !== 'work') {
                return Response::error('storage not init: ' . (string) ($storage['status'] ?? ''), 400);
            }
            if ((string) ($storage['driver'] ?? '') !== $nativeTool) {
                return Response::error('unsupported storage driver for offline download, only ' . $nativeTool . ' is supported', 400);
            }
        }
        $this->app->settings->set($settingKeys[0], $tempDir);
        if ($withCallback && isset($settingKeys[1])) {
            $this->app->settings->set($settingKeys[1], $request->str('callback_url'));
        }
        return Response::json('ok');
    }

    /** POST /api/admin/setting/set_115 */
    public function set115(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, '115 Cloud', ['115_temp_dir']);
    }

    /** POST /api/admin/setting/set_115_open */
    public function set115Open(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, '115 Open', ['115_open_temp_dir']);
    }

    /** POST /api/admin/setting/set_123_pan */
    public function set123Pan(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, '123Pan', ['123_temp_dir']);
    }

    /** POST /api/admin/setting/set_123_open */
    public function set123Open(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, '123 Open', ['123_open_temp_dir', '123_open_callback_url'], true);
    }

    /** POST /api/admin/setting/set_pikpak */
    public function setPikPak(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, 'PikPak', ['pikpak_temp_dir']);
    }

    /** POST /api/admin/setting/set_thunder */
    public function setThunder(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, 'Thunder', ['thunder_temp_dir']);
    }

    /** POST /api/admin/setting/set_thunderx */
    public function setThunderX(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, 'ThunderX', ['thunderx_temp_dir']);
    }

    /** POST /api/admin/setting/set_thunder_browser */
    public function setThunderBrowser(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, 'ThunderBrowser', ['thunder_browser_temp_dir']);
    }

    /** POST /api/admin/setting/set_guangyapan */
    public function setGuangYaPan(Request $request): Response
    {
        return $this->saveNativeOfflineTool($request, 'GuangYaPan', ['guangyapan_temp_dir']);
    }

    // ==================================================================
    // Driver interactive messages & manual scan
    // ==================================================================

    /** POST /api/admin/message/get */
    public function messageGet(Request $request): Response
    {
        $msg = \OpenList\Support\MessageService::pullToWeb($this->app->config->dataDir);
        if ($msg === null) {
            return Response::error('no message', 404);
        }
        return Response::json($msg);
    }

    /** POST /api/admin/message/send */
    public function messageSend(Request $request): Response
    {
        if (!\OpenList\Support\MessageService::webSend($request->str('message'), $this->app->config->dataDir)) {
            return Response::error('nowhere needed', 500);
        }
        return Response::json(null);
    }

    /** POST /api/admin/scan/start */
    public function scanStart(Request $request): Response
    {
        $path = $request->str('path');
        $limit = (float) $request->param('limit', 0);
        try {
            (new \OpenList\Fs\ManualScanService($this->app))->start($path, $limit);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        return Response::json(null);
    }

    /** POST /api/admin/scan/stop */
    public function scanStop(Request $request): Response
    {
        if (!(new \OpenList\Fs\ManualScanService($this->app))->stop()) {
            return Response::error('manual scan is not running', 400);
        }
        return Response::json(null);
    }

    /** GET/POST /api/admin/scan/progress */
    public function scanProgress(Request $request): Response
    {
        return Response::json((new \OpenList\Fs\ManualScanService($this->app))->progress());
    }

    public function userSshkeyList(Request $request): Response
    {
        $uid = $request->int('uid', 0);
        if ($uid <= 0) {
            return Response::error('user id format invalid', 400);
        }
        $extra = new \OpenList\Fs\MediaExtraService($this->app);
        return Response::json($extra->sshKeys($uid, $request->int('page', 1), $request->int('per_page', 0)));
    }

    public function userSshkeyDelete(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($id <= 0) {
            return Response::error('id format invalid', 400);
        }
        (new \OpenList\Fs\MediaExtraService($this->app))->deleteSshKey($id, null);
        return Response::json(null);
    }

    public function userDelCache(Request $request): Response
    {
        // No server-side caches exist in the PHP port; accept and report success.
        if ($request->str('username') === '') {
            return Response::error('username is required', 400);
        }
        return Response::json(null);
    }

    // ==================================================================
    // Settings
    // ==================================================================

    public function settingList(Request $request): Response
    {
        $groupStr = $request->str('group');
        $groupsStr = $request->str('groups');
        if ($groupsStr === '' && $groupStr === '') {
            return Response::json($this->app->store->allSettings());
        }
        $groupStrings = $groupsStr !== '' ? explode(',', $groupsStr) : [$groupStr];
        $groups = [];
        foreach ($groupStrings as $g) {
            if (!is_numeric(trim($g))) {
                return Response::error('invalid group: ' . $g, 400);
            }
            $groups[] = (int) $g;
        }
        return Response::json($this->app->store->settingsByGroups($groups));
    }

    public function settingGet(Request $request): Response
    {
        $key = $request->str('key');
        $keys = $request->str('keys');
        if ($key !== '') {
            $item = $this->app->store->settingsMap()[$key] ?? null;
            if ($item === null) {
                return Response::error('failed get setting: record not found', 400);
            }
            return Response::json($item);
        }
        $map = $this->app->store->settingsMap();
        $out = [];
        foreach (explode(',', $keys) as $k) {
            if (isset($map[$k])) {
                $out[] = $map[$k];
            }
        }
        return Response::json($out);
    }

    public function settingSave(Request $request): Response
    {
        $raw = $request->rawBody();
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return Response::error('invalid request body', 400);
        }
        $items = [];
        if (isset($decoded['key'])) {
            $items = [$decoded];
        } else {
            foreach ($decoded as $it) {
                if (is_array($it)) {
                    $items[] = $it;
                }
            }
        }
        if ($items === []) {
            return Response::error('empty settings', 400);
        }
        $existing = $this->app->store->settingsMap();
        $toSave = [];
        foreach ($items as $it) {
            $key = (string) ($it['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $old = $existing[$key] ?? null;
            $toSave[] = [
                'key' => $key,
                'value' => array_key_exists('value', $it) ? (string) $it['value'] : (string) ($old['value'] ?? ''),
                'help' => array_key_exists('help', $it) ? (string) $it['help'] : (string) ($old['help'] ?? ''),
                'type' => array_key_exists('type', $it) ? (string) $it['type'] : (string) ($old['type'] ?? 'string'),
                'options' => array_key_exists('options', $it) ? (string) $it['options'] : (string) ($old['options'] ?? ''),
                'group' => array_key_exists('group', $it) ? (int) $it['group'] : (int) ($old['group'] ?? 0),
                'flag' => array_key_exists('flag', $it) ? (int) $it['flag'] : (int) ($old['flag'] ?? 0),
                'index' => array_key_exists('index', $it) ? (int) $it['index'] : (int) ($old['index'] ?? 0),
            ];
        }
        $this->app->store->saveSettings($toSave);
        $this->app->settings->reload();
        return Response::json(null);
    }

    public function settingDefault(Request $request): Response
    {
        $defaults = Settings::defaults(Util::randomToken());
        $groupStr = $request->str('group');
        $groupsStr = $request->str('groups');
        if ($groupsStr === '' && $groupStr === '') {
            return Response::json($defaults);
        }
        $groupStrings = $groupsStr !== '' ? explode(',', $groupsStr) : [$groupStr];
        $groups = [];
        foreach ($groupStrings as $g) {
            if (!is_numeric(trim($g))) {
                return Response::error('invalid group: ' . $g, 400);
            }
            $groups[] = (int) $g;
        }
        sort($groups);
        $out = [];
        foreach ($defaults as $i => $item) {
            if (in_array($item['group'], $groups, true)) {
                $item['index'] = $i;
                $out[] = $item;
            }
        }
        return Response::json($out);
    }

    public function settingDelete(Request $request): Response
    {
        $key = $request->str('key');
        if ($key === '') {
            return Response::error('key is required', 400);
        }
        $this->app->store->deleteSetting($key);
        $this->app->settings->reload();
        return Response::json(null);
    }

    public function settingResetToken(Request $request): Response
    {
        $token = Util::randomToken();
        $map = $this->app->store->settingsMap();
        $item = $map['token'] ?? [
            'key' => 'token', 'help' => '', 'type' => 'string', 'options' => '',
            'group' => Settings::GROUP_SINGLE, 'flag' => Settings::FLAG_PRIVATE, 'index' => 0,
        ];
        $item['value'] = $token;
        $this->app->store->saveSetting($item);
        $this->app->settings->reload();
        return Response::json($token);
    }

    // ==================================================================
    // Search index
    // ==================================================================

    private function indexService(): IndexService
    {
        return new IndexService($this->app);
    }

    public function indexBuild(Request $request): Response
    {
        try {
            $this->indexService()->startBuild();
        } catch (\OpenList\Http\ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json(null);
    }

    public function indexUpdate(Request $request): Response
    {
        $paths = $request->param('paths', []);
        $paths = is_array($paths) ? $paths : [$paths];
        $maxDepth = $request->int('max_depth', 0);
        try {
            $this->indexService()->startUpdate($paths, $maxDepth);
        } catch (\OpenList\Http\ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json(null);
    }

    public function indexStop(Request $request): Response
    {
        if (!$this->indexService()->requestStop()) {
            return Response::error('index is not running', 400);
        }
        return Response::json(null);
    }

    public function indexClear(Request $request): Response
    {
        try {
            $this->indexService()->clear();
        } catch (\OpenList\Http\ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json(null);
    }

    public function indexProgress(Request $request): Response
    {
        return Response::json($this->indexService()->progress());
    }

    // ==================================================================
    // Meta
    // ==================================================================

    private static function metaFromRequest(Request $request, ?array $old = null): array
    {
        $base = $old ?? Store::normalizeMeta([]);
        $get = static function (string $key) use ($request, $base): mixed {
            $v = $request->param($key, null);
            return $v === null ? ($base[$key] ?? null) : $v;
        };
        $readUsers = $get('read_users');
        $writeUsers = $get('write_users');
        return [
            'id' => (int) ($old['id'] ?? 0),
            'path' => Path::fixAndClean((string) ($get('path') ?? '/')),
            'read_users' => is_array($readUsers) ? array_values(array_map('intval', $readUsers)) : [],
            'read_users_sub' => self::toBool($get('read_users_sub')),
            'write_users' => is_array($writeUsers) ? array_values(array_map('intval', $writeUsers)) : [],
            'write_users_sub' => self::toBool($get('write_users_sub')),
            'password' => (string) ($get('password') ?? ''),
            'p_sub' => self::toBool($get('p_sub')),
            'write' => self::toBool($get('write')),
            'w_sub' => self::toBool($get('w_sub')),
            'hide' => (string) ($get('hide') ?? ''),
            'h_sub' => self::toBool($get('h_sub')),
            'readme' => (string) ($get('readme') ?? ''),
            'r_sub' => self::toBool($get('r_sub')),
            'header' => (string) ($get('header') ?? ''),
            'header_sub' => self::toBool($get('header_sub')),
        ];
    }

    private static function validateHide(string $hide): ?string
    {
        foreach (preg_split('/\r?\n/', $hide) ?: [] as $line) {
            if (@preg_match('~' . str_replace('~', '\~', $line) . '~u', '') === false) {
                return $line . ' is illegal: invalid regular expression';
            }
        }
        return null;
    }

    public function metaList(Request $request): Response
    {
        [$page, $perPage] = $this->pageParams($request);
        $all = $this->app->store->metas();
        $total = count($all);
        if ($perPage < 1 || $perPage > $total) {
            $perPage = max(1, $total);
        }
        $start = ($page - 1) * $perPage;
        $slice = $start >= $total ? [] : array_slice($all, $start, $perPage);
        return Response::json(['content' => $slice, 'total' => $total]);
    }

    public function metaGet(Request $request): Response
    {
        $meta = $this->app->store->metaById($request->int('id', 0));
        if ($meta === null) {
            return Response::error('record not found', 500);
        }
        return Response::json($meta);
    }

    public function metaCreate(Request $request): Response
    {
        $meta = self::metaFromRequest($request);
        $err = self::validateHide($meta['hide']);
        if ($err !== null) {
            return Response::error($err, 400);
        }
        if ($this->app->store->metaByPath($meta['path']) !== null) {
            return Response::error('failed create meta: UNIQUE constraint failed: ' . $this->app->store->prefix() . 'meta.path', 500);
        }
        $this->app->store->saveMeta($meta);
        return Response::json(null);
    }

    public function metaUpdate(Request $request): Response
    {
        $old = $this->app->store->metaById($request->int('id', 0));
        if ($old === null) {
            return Response::error('failed get meta: record not found', 500);
        }
        $meta = self::metaFromRequest($request, $old);
        $err = self::validateHide($meta['hide']);
        if ($err !== null) {
            return Response::error($err, 400);
        }
        $other = $this->app->store->metaByPath($meta['path']);
        if ($other !== null && (int) $other['id'] !== (int) $old['id']) {
            return Response::error('failed update meta: UNIQUE constraint failed: ' . $this->app->store->prefix() . 'meta.path', 500);
        }
        $this->app->store->saveMeta($meta);
        return Response::json(null);
    }

    public function metaDelete(Request $request): Response
    {
        $id = $request->int('id', 0);
        if ($this->app->store->metaById($id) === null) {
            return Response::error('failed get meta: record not found', 500);
        }
        $this->app->store->deleteMeta($id);
        return Response::json(null);
    }
}
