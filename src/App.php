<?php

declare(strict_types=1);

namespace OpenList;

use OpenList\Auth\Auth;
use OpenList\Auth\Users;
use OpenList\Controller\AdminController;
use OpenList\Controller\ArchiveController;
use OpenList\Controller\AuditController;
use OpenList\Controller\AuthController;
use OpenList\Controller\DebugController;
use OpenList\Controller\DownController;
use OpenList\Controller\EmbyController;
use OpenList\Controller\FsController;
use OpenList\Controller\McpController;
use OpenList\Controller\MediaController;
use OpenList\Controller\PluginController;
use OpenList\Controller\PublicController;
use OpenList\Controller\S3ServerController;
use OpenList\Controller\SubsonicController;
use OpenList\Controller\ShareController;
use OpenList\Controller\StaticController;
use OpenList\Controller\SystemController;
use OpenList\Controller\TaskController;
use OpenList\Controller\TokenRefreshController;
use OpenList\Controller\TranscodeController;
use OpenList\Controller\WebAuthnController;
use OpenList\Controller\WebDavController;
use OpenList\Fs\Fs;
use OpenList\Fs\TaskService;
use OpenList\Fs\Types;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\AuditLogStore;
use OpenList\Support\Config;
use OpenList\Support\Log;
use OpenList\Support\Settings;
use OpenList\Support\Sign;
use OpenList\Support\Store;

/**
 * Application container + front controller (port of cmd/server + server/router.go).
 */
final class App
{
    public Config $config;
    public Store $store;
    public Settings $settings;
    public Auth $auth;
    public Fs $fs;
    public Sign $sign;
    /** @var array<string,mixed>|null current authenticated user for the request being handled */
    public ?array $user = null;
    /** @var array<string,mixed>|null nearest meta for the current fs path */
    public ?array $meta = null;
    public string $basePath = '';
    private ?TaskService $taskService = null;

    /** Lazily created background task service. */
    public function tasks(): TaskService
    {
        if ($this->taskService === null) {
            $this->taskService = new TaskService($this);
        }
        return $this->taskService;
    }

    /** @var array<string,array{0:array<int,string>,1:string,2:string,3?:bool}> */
    private array $routes;

    private function __construct()
    {
        $this->routes = $this->defineRoutes();
    }

    public static function boot(?string $projectRoot = null): self
    {
        $app = new self();
        $app->config = Config::load($projectRoot);
        $app->store = new Store($app->config);
        $app->settings = new Settings($app->store);
        $app->settings->seed();
        $app->seedUsers();
        Types::configure($app->settings->allMap());
        $app->auth = new Auth($app->store, $app->settings, $app->config);
        $app->fs = new Fs($app->store, $app->settings, $app->config);
        $app->sign = new Sign($app->settings);
        $siteUrl = $app->config->siteUrl();
        $envBase = getenv('OPENLIST_BASE_PATH');
        $app->basePath = $envBase !== false && $envBase !== '' ? '/' . trim((string) $envBase, '/') : Request::basePathFromSiteUrl($siteUrl);
        return $app;
    }

    private function seedUsers(): void
    {
        if ($this->store->userByRole(Users::ROLE_ADMIN) === null) {
            $password = getenv('OPENLIST_ADMIN_PASSWORD');
            if ($password === false || $password === '') {
                $password = 'admin';
            }
            $salt = \OpenList\Support\Util::randomString(16);
            $admin = [
                'username' => 'admin',
                'pwd_hash' => Users::twoHashPwd((string) $password, $salt),
                'pwd_ts' => 0,
                'salt' => $salt,
                'password' => '',
                'base_path' => '/',
                'role' => Users::ROLE_ADMIN,
                'disabled' => false,
                'permission' => Users::ADMIN_DEFAULT_PERMISSION,
                'otp_secret' => '',
                'sso_id' => '',
                'authn' => '[]',
                'allow_ldap' => true,
            ];
            $this->store->createUser($admin);
        }
        if ($this->store->userByRole(Users::ROLE_GUEST) === null) {
            $salt = \OpenList\Support\Util::randomString(16);
            $guest = [
                'username' => 'guest',
                'pwd_hash' => Users::twoHashPwd('guest', $salt),
                'pwd_ts' => 0,
                'salt' => $salt,
                'password' => '',
                'base_path' => '/',
                'role' => Users::ROLE_GUEST,
                'disabled' => true,
                'permission' => 0,
                'otp_secret' => '',
                'sso_id' => '',
                'authn' => '[]',
                'allow_ldap' => true,
            ];
            $this->store->createUser($guest);
        }
    }

    /**
     * Static route table snapshot for GET /api/debug/routes.
     *
     * @return array<int,array{path:string,methods:array<int,string>,auth:string,handler:string}>
     */
    public function routeList(): array
    {
        $out = [];
        foreach ($this->routes as $path => $route) {
            $out[] = [
                'path' => (string) $path,
                'methods' => array_values($route[0]),
                'auth' => (string) $route[1],
                'handler' => (string) $route[2],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $out;
    }

    /**
     * @return array<string,array{0:array<int,string>,1:string,2:string,3?:bool}>
     */
    private function defineRoutes(): array
    {
        $fs = FsController::class;
        $admin = AdminController::class;
        $share = ShareController::class;
        $pub = PublicController::class;
        $auth = AuthController::class;
        return [
            // auth
            '/api/auth/login' => [['POST'], 'none', $auth . '::login'],
            '/api/auth/login/ldap' => [['POST'], 'none', $auth . '::loginLdap'],
            '/api/auth/sso' => [['GET'], 'none', $auth . '::ssoRedirect'],
            '/api/auth/sso_callback' => [['GET'], 'none', $auth . '::ssoCallback'],
            '/api/auth/get_sso_id' => [['GET'], 'none', $auth . '::ssoCallback'],
            '/api/auth/sso_get_token' => [['GET'], 'none', $auth . '::ssoCallback'],
            '/api/auth/login/hash' => [['POST'], 'none', $auth . '::loginHash'],
            '/api/auth/logout' => [['GET', 'POST'], 'auth', $auth . '::logout'],
            '/api/me' => [['GET'], 'auth', $auth . '::me'],
            '/api/me/update' => [['POST'], 'auth', $auth . '::updateMe'],
            '/api/auth/2fa/generate' => [['GET'], 'auth', $auth . '::generate2fa'],
            '/api/auth/2fa/verify' => [['POST'], 'auth', $auth . '::verify2fa'],
            '/api/authn/webauthn_begin_login' => [['GET'], 'none', 'OpenList\\Controller\\WebAuthnController::beginLogin'],
            '/api/authn/webauthn_finish_login' => [['POST'], 'none', 'OpenList\\Controller\\WebAuthnController::finishLogin'],
            '/api/authn/webauthn_begin_registration' => [['GET'], 'auth', 'OpenList\\Controller\\WebAuthnController::beginRegistration'],
            '/api/authn/webauthn_finish_registration' => [['POST'], 'auth', 'OpenList\\Controller\\WebAuthnController::finishRegistration'],
            '/api/authn/delete_authn' => [['POST'], 'auth', 'OpenList\\Controller\\WebAuthnController::deleteAuthn'],
            '/api/authn/getcredentials' => [['GET'], 'auth', 'OpenList\\Controller\\WebAuthnController::getCredentials'],
            // public
            '/api/public/settings' => [['GET', 'POST'], 'none', $pub . '::settings'],
            '/api/public/media_status' => [['GET', 'POST'], 'none', $pub . '::mediaStatus'],
            '/api/public/media/proxy' => [['GET'], 'none', $pub . '::mediaProxy'],
            '/api/public/media/thumb' => [['GET'], 'none', $pub . '::mediaThumb'],
            '/api/public/offline_download_tools' => [['GET', 'POST'], 'none', $pub . '::offlineDownloadTools'],
            '/api/public/archive_extensions' => [['GET', 'POST'], 'none', $pub . '::archiveExtensions'],
            '/api/public/plugins' => [['GET'], 'none', $pub . '::plugins'],
            '/api/public/env_check' => [['GET'], 'none', SystemController::class . '::envCheck'],
            '/api/public/init_status' => [['GET', 'POST'], 'none', $pub . '::initStatus'],
            '/api/public/init/setup' => [['POST'], 'none', $pub . '::initSetup'],
            // PHP-specific debug / diagnostics (modeled after OpenList-Worker /api/debug/info)
            '/api/debug/info' => [['GET'], 'none', DebugController::class . '::info'],
            '/api/debug/diagnostics' => [['GET'], 'admin', DebugController::class . '::diagnostics'],
            '/api/debug/routes' => [['GET'], 'admin', DebugController::class . '::routes'],
            '/api/debug/logs' => [['GET'], 'admin', DebugController::class . '::logs'],
            '/api/me/sshkey/list' => [['GET'], 'auth', $auth . '::sshkeyList'],
            '/api/me/sshkey/add' => [['POST'], 'auth', $auth . '::sshkeyAdd'],
            '/api/me/sshkey/delete' => [['POST'], 'auth', $auth . '::sshkeyDelete'],
            '/api/me/appkey/list' => [['GET'], 'auth', $auth . '::appkeyList'],
            '/api/me/appkey/create' => [['POST'], 'auth', $auth . '::appkeyCreate'],
            '/api/me/appkey/delete' => [['POST'], 'auth', $auth . '::appkeyDelete'],
            // fs
            '/api/fs/list' => [['GET', 'POST'], 'auth', $fs . '::list'],
            '/api/fs/get' => [['GET', 'POST'], 'auth', $fs . '::get'],
            '/api/fs/dirs' => [['GET', 'POST'], 'auth', $fs . '::dirs'],
            '/api/fs/search' => [['GET', 'POST'], 'auth', $fs . '::search'],
            '/api/fs/mkdir' => [['POST'], 'auth', $fs . '::mkdir'],
            '/api/fs/rename' => [['POST'], 'auth', $fs . '::rename'],
            '/api/fs/move' => [['POST'], 'auth', $fs . '::move'],
            '/api/fs/copy' => [['POST'], 'auth', $fs . '::copy'],
            '/api/fs/remove' => [['POST'], 'auth', $fs . '::remove'],
            '/api/fs/batch_rename' => [['POST'], 'auth', $fs . '::batchRename'],
            '/api/fs/regex_rename' => [['POST'], 'auth', $fs . '::regexRename'],
            '/api/fs/recursive_move' => [['POST'], 'auth', $fs . '::recursiveMove'],
            '/api/fs/remove_empty_directory' => [['POST'], 'auth', $fs . '::removeEmptyDirectory'],
            '/api/fs/archive/meta' => [['GET', 'POST'], 'auth', ArchiveController::class . '::meta'],
            '/api/fs/archive/list' => [['GET', 'POST'], 'auth', ArchiveController::class . '::list'],
            '/api/fs/archive/decompress' => [['POST'], 'auth', ArchiveController::class . '::decompress'],
            '/api/fs/add_offline_download' => [['POST'], 'auth', $fs . '::addOfflineDownload'],
            '/api/transcode/play' => [['POST'], 'auth', TranscodeController::class . '::play'],
            '/api/fs/transcode' => [['POST'], 'auth', TranscodeController::class . '::play'],
            '/api/transcode/worker/register' => [['POST'], 'none', TranscodeController::class . '::workerRegister'],
            '/api/transcode/worker/heartbeat' => [['POST'], 'none', TranscodeController::class . '::workerHeartbeat'],
            '/api/transcode/worker/claim' => [['POST'], 'none', TranscodeController::class . '::workerClaim'],
            '/api/transcode/worker/segment' => [['PUT', 'POST'], 'none', TranscodeController::class . '::workerSegment'],
            '/api/transcode/worker/file' => [['PUT', 'POST'], 'none', TranscodeController::class . '::workerFile'],
            '/api/transcode/worker/job/finish' => [['POST'], 'none', TranscodeController::class . '::workerFinish'],
            '/api/admin/transcode/workers' => [['GET'], 'admin', TranscodeController::class . '::listWorkers'],
            '/api/admin/transcode/jobs' => [['GET'], 'admin', TranscodeController::class . '::listJobs'],
            '/api/admin/transcode/cancel' => [['POST'], 'admin', TranscodeController::class . '::cancelJob'],
            '/api/fs/torrent/parse' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::torrentParse'],
            '/api/fs/torrent/upload_parse' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::torrentUploadParse'],
            '/api/fs/torrent/rapid_upload' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::torrentRapidUpload'],
            '/api/fs/torrent/generate' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::torrentGenerate'],
            '/api/fs/seed/parse' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedParse'],
            '/api/fs/seed/upload_parse' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedUploadParse'],
            '/api/fs/seed/generate' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedGenerate'],
            '/api/fs/seed/convert' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedConvert'],
            '/api/fs/seed/diagnose' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedDiagnose'],
            '/api/fs/seed/capabilities' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedCapabilities'],
            '/api/fs/seed/rapid_upload' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedQuickSave'],
            '/api/fs/seed/offline_download' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedQuickSave'],
            '/api/fs/seed/update' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedUpdate'],
            '/api/fs/seed/quick_save' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedQuickSave'],
            '/api/fs/seed/update_channels' => [['POST'], 'auth', 'OpenList\\Controller\\TorrentController::seedUpdate'],
            // media library (public under /api/fs/media)
            '/api/fs/media/list' => [['GET', 'POST'], 'auth', MediaController::class . '::publicList'],
            '/api/fs/media/folders' => [['GET'], 'auth', MediaController::class . '::folders'],
            '/api/fs/media/albums' => [['GET'], 'auth', MediaController::class . '::publicAlbums'],
            '/api/fs/media/artists' => [['GET'], 'auth', MediaController::class . '::publicArtists'],
            '/api/fs/media/album' => [['GET'], 'auth', MediaController::class . '::publicAlbum'],
            '/api/fs/media/exif' => [['GET'], 'auth', MediaController::class . '::publicExif'],
            '/api/fs/media/annotations' => [['GET', 'POST'], 'auth', null],
            '/api/fs/media/scan_paths' => [['GET'], 'auth', MediaController::class . '::publicScanPaths'],
            '/api/fs/media/stream_url' => [['GET'], 'auth', MediaController::class . '::streamUrl'],
            '/api/fs/media/strm' => [['GET'], 'auth', MediaController::class . '::getStrm'],
            '/api/fs/media/userdata' => [['GET'], 'auth', MediaController::class . '::userdata'],
            '/api/fs/media/progress' => [['GET', 'POST'], 'auth', null], // GET/POST handled dynamically below
            '/api/fs/media/favorite' => [['POST'], 'auth', MediaController::class . '::favorite'],
            '/api/fs/media/favorites' => [['GET'], 'auth', MediaController::class . '::favorites'],
            '/api/fs/media/resume' => [['GET'], 'auth', MediaController::class . '::resume'],
            '/api/fs/put' => [['PUT'], 'auth', $fs . '::put'],
            '/api/fs/form' => [['PUT', 'POST'], 'auth', $fs . '::form'],
            '/api/fs/multipart/init' => [['POST'], 'auth', $fs . '::multipartInit'],
            '/api/fs/multipart/chunk' => [['PUT'], 'auth', $fs . '::multipartChunk'],
            '/api/fs/multipart/complete' => [['POST'], 'auth', $fs . '::multipartComplete'],
            '/api/fs/multipart/status' => [['GET'], 'auth', $fs . '::multipartStatus'],
            '/api/fs/multipart/abort' => [['POST'], 'auth', $fs . '::multipartAbort'],
            '/api/fs/get_direct_upload_info' => [['POST'], 'auth', $fs . '::getDirectUploadInfo'],
            '/api/fs/link' => [['POST'], 'admin', $fs . '::link'],
            '/api/fs/other' => [['GET', 'POST'], 'auth', $fs . '::other'],
            // sharing (authenticated, not guest)
            '/api/share/list' => [['GET', 'POST'], 'not_guest', $share . '::list'],
            '/api/share/get' => [['GET'], 'not_guest', $share . '::get'],
            '/api/share/create' => [['POST'], 'not_guest', $share . '::create'],
            '/api/share/update' => [['POST'], 'not_guest', $share . '::update'],
            '/api/share/delete' => [['POST'], 'not_guest', $share . '::delete'],
            '/api/share/enable' => [['POST'], 'not_guest', $share . '::enable'],
            '/api/share/disable' => [['POST'], 'not_guest', $share . '::disable'],
            // admin: storage
            '/api/admin/storage/list' => [['GET'], 'admin', $admin . '::storageList'],
            '/api/admin/storage/get' => [['GET'], 'admin', $admin . '::storageGet'],
            '/api/admin/storage/create' => [['POST'], 'admin', $admin . '::storageCreate'],
            '/api/admin/storage/update' => [['POST'], 'admin', $admin . '::storageUpdate'],
            '/api/admin/storage/delete' => [['POST'], 'admin', $admin . '::storageDelete'],
            '/api/admin/storage/enable' => [['POST'], 'admin', $admin . '::storageEnable'],
            '/api/admin/storage/disable' => [['POST'], 'admin', $admin . '::storageDisable'],
            '/api/admin/storage/load_all' => [['POST'], 'admin', $admin . '::storageLoadAll'],
            // admin: plugins (OpenList-Worker compatible API)
            '/api/admin/plugin/list' => [['GET'], 'admin', PluginController::class . '::list'],
            '/api/admin/plugin/get' => [['GET'], 'admin', PluginController::class . '::get'],
            '/api/admin/plugin/install' => [['POST'], 'admin', PluginController::class . '::install'],
            '/api/admin/plugin/update' => [['POST'], 'admin', PluginController::class . '::update'],
            '/api/admin/plugin/toggle' => [['POST'], 'admin', PluginController::class . '::toggle'],
            '/api/admin/plugin/delete' => [['POST'], 'admin', PluginController::class . '::delete'],
            '/api/admin/plugin/batch_save' => [['POST'], 'admin', PluginController::class . '::batchSave'],
            // admin: audit logs and Worker compatibility endpoints
            '/api/admin/audit/logs' => [['GET'], 'admin', AuditController::class . '::logs'],
            '/api/admin/audit/stats' => [['GET'], 'admin', AuditController::class . '::stats'],
            '/api/admin/audit/cleanup' => [['POST'], 'admin', AuditController::class . '::cleanup'],
            '/api/admin/kv/status' => [['GET'], 'admin', SystemController::class . '::kvStatus'],
            '/api/admin/storage/refresh' => [['POST'], 'admin', SystemController::class . '::storageRefresh'],
            '/api/admin/storage/refresh_one' => [['POST'], 'admin', SystemController::class . '::storageRefreshOne'],
            // token refresh (PHP port of Worker /api/task/refresh; admin or cron secret)
            '/api/task/refresh' => [['POST'], 'none', TokenRefreshController::class . '::handle'],
            '/api/admin/token/refresh' => [['POST'], 'admin', TokenRefreshController::class . '::refresh'],
            // admin: driver
            '/api/admin/driver/list' => [['GET'], 'admin', $admin . '::driverList'],
            '/api/admin/driver/names' => [['GET'], 'admin', $admin . '::driverNames'],
            '/api/admin/driver/info' => [['GET'], 'admin', $admin . '::driverInfo'],
            // admin: user
            '/api/admin/user/list' => [['GET'], 'admin', $admin . '::userList'],
            '/api/admin/user/get' => [['GET'], 'admin', $admin . '::userGet'],
            '/api/admin/user/create' => [['POST'], 'admin', $admin . '::userCreate'],
            '/api/admin/user/update' => [['POST'], 'admin', $admin . '::userUpdate'],
            '/api/admin/user/delete' => [['POST'], 'admin', $admin . '::userDelete'],
            '/api/admin/user/cancel_2fa' => [['POST'], 'admin', $admin . '::userCancel2fa'],
            '/api/admin/user/del_cache' => [['POST'], 'admin', $admin . '::userDelCache'],
            '/api/admin/user/sshkey/list' => [['GET'], 'admin', $admin . '::userSshkeyList'],
            '/api/admin/user/sshkey/delete' => [['POST'], 'admin', $admin . '::userSshkeyDelete'],
            // admin: setting
            '/api/admin/setting/list' => [['GET'], 'admin', $admin . '::settingList'],
            '/api/admin/setting/get' => [['GET'], 'admin', $admin . '::settingGet'],
            '/api/admin/setting/save' => [['POST'], 'admin', $admin . '::settingSave'],
            '/api/admin/setting/default' => [['GET', 'POST'], 'admin', $admin . '::settingDefault'],
            '/api/admin/setting/delete' => [['POST'], 'admin', $admin . '::settingDelete'],
            '/api/admin/setting/reset_token' => [['POST'], 'admin', $admin . '::settingResetToken'],
            '/api/admin/setting/set_aria2' => [['POST'], 'admin', $admin . '::setAria2'],
            '/api/admin/setting/set_qbit' => [['POST'], 'admin', $admin . '::setQbittorrent'],
            '/api/admin/setting/set_transmission' => [['POST'], 'admin', $admin . '::setTransmission'],
            '/api/admin/setting/set_115' => [['POST'], 'admin', $admin . '::set115'],
            '/api/admin/setting/set_115_open' => [['POST'], 'admin', $admin . '::set115Open'],
            '/api/admin/setting/set_123_pan' => [['POST'], 'admin', $admin . '::set123Pan'],
            '/api/admin/setting/set_123_open' => [['POST'], 'admin', $admin . '::set123Open'],
            '/api/admin/setting/set_pikpak' => [['POST'], 'admin', $admin . '::setPikPak'],
            '/api/admin/setting/set_thunder' => [['POST'], 'admin', $admin . '::setThunder'],
            '/api/admin/setting/set_thunderx' => [['POST'], 'admin', $admin . '::setThunderX'],
            '/api/admin/setting/set_thunder_browser' => [['POST'], 'admin', $admin . '::setThunderBrowser'],
            '/api/admin/setting/set_guangyapan' => [['POST'], 'admin', $admin . '::setGuangYaPan'],
            '/api/admin/message/get' => [['POST'], 'admin', $admin . '::messageGet'],
            '/api/admin/message/send' => [['POST'], 'admin', $admin . '::messageSend'],
            '/api/admin/scan/start' => [['POST'], 'admin', $admin . '::scanStart'],
            '/api/admin/scan/stop' => [['POST'], 'admin', $admin . '::scanStop'],
            '/api/admin/scan/progress' => [['GET'], 'admin', $admin . '::scanProgress'],
            // admin: meta
            '/api/admin/meta/list' => [['GET'], 'admin', $admin . '::metaList'],
            '/api/admin/meta/get' => [['GET'], 'admin', $admin . '::metaGet'],
            '/api/admin/meta/create' => [['POST'], 'admin', $admin . '::metaCreate'],
            '/api/admin/meta/update' => [['POST'], 'admin', $admin . '::metaUpdate'],
            '/api/admin/meta/delete' => [['POST'], 'admin', $admin . '::metaDelete'],
            // admin: search index
            '/api/admin/index/build' => [['POST'], 'admin', $admin . '::indexBuild'],
            '/api/admin/index/update' => [['POST'], 'admin', $admin . '::indexUpdate'],
            '/api/admin/index/stop' => [['POST'], 'admin', $admin . '::indexStop'],
            '/api/admin/index/clear' => [['POST'], 'admin', $admin . '::indexClear'],
            '/api/admin/index/progress' => [['GET', 'POST'], 'admin', $admin . '::indexProgress'],
            // admin: media library
            '/api/admin/media/config/list' => [['GET'], 'admin', MediaController::class . '::configList'],
            '/api/admin/media/config/save' => [['POST'], 'admin', MediaController::class . '::configSave'],
            '/api/admin/media/scan_paths' => [['GET'], 'admin', MediaController::class . '::scanPaths'],
            '/api/admin/media/scan_paths/create' => [['POST'], 'admin', MediaController::class . '::createScanPath'],
            '/api/admin/media/scan_paths/update' => [['POST'], 'admin', MediaController::class . '::updateScanPath'],
            '/api/admin/media/scan_paths/delete' => [['POST'], 'admin', MediaController::class . '::deleteScanPath'],
            '/api/admin/media/scan_paths/clear' => [['POST'], 'admin', MediaController::class . '::clearScanPaths'],
            '/api/admin/media/scan/start' => [['POST'], 'admin', MediaController::class . '::scanStart'],
            '/api/admin/media/scan/progress' => [['GET', 'POST'], 'admin', MediaController::class . '::scanProgress'],
            '/api/admin/media/items' => [['GET'], 'admin', MediaController::class . '::adminItems'],
            '/api/admin/media/items/update' => [['POST'], 'admin', MediaController::class . '::updateItem'],
            '/api/admin/media/items/delete' => [['POST'], 'admin', MediaController::class . '::deleteItem'],
            '/api/admin/media/items/cover' => [['POST'], 'admin', MediaController::class . '::uploadCover'],
            '/api/admin/media/albums' => [['GET'], 'admin', MediaController::class . '::adminAlbums'],
            '/api/admin/media/album/items' => [['GET'], 'admin', MediaController::class . '::adminAlbumItems'],
            '/api/admin/media/album/update' => [['POST'], 'admin', MediaController::class . '::updateAlbum'],
            '/api/admin/media/appkey/list' => [['GET'], 'admin', MediaController::class . '::appkeyList'],
            '/api/admin/media/appkey/create' => [['POST'], 'admin', MediaController::class . '::appkeyCreate'],
            '/api/admin/media/appkey/delete' => [['POST'], 'admin', MediaController::class . '::appkeyDelete'],
            '/api/admin/media/clear' => [['POST'], 'admin', MediaController::class . '::clearItems'],
            '/api/admin/media/strm/generate' => [['POST'], 'admin', MediaController::class . '::generateStrm'],
            '/api/admin/media/scrape/start' => [['POST'], 'admin', MediaController::class . '::scrapeStart'],
            '/api/admin/media/scrape/stats' => [['GET', 'POST'], 'admin', MediaController::class . '::scrapeStats'],
            '/api/admin/media/clear_scrape' => [['POST'], 'admin', MediaController::class . '::clearScrape'],
            '/api/admin/media/delete_invalid' => [['POST'], 'admin', MediaController::class . '::deleteInvalid'],
            '/api/admin/media/export' => [['GET'], 'admin', MediaController::class . '::exportData'],
            '/api/admin/media/import' => [['POST'], 'admin', MediaController::class . '::importData'],
        ];
    }

    public function handle(Request $request): Response
    {
        $method = $request->method;
        $path = $request->path;
        if ($path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }
        // CORS headers are attached to every response.
        $startedAt = microtime(true);
        $response = $this->dispatch($method, $path, $request);
        $response = $this->withCors($request, $response);
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            try {
                $user = is_array($this->user) ? $this->user : null;
                if ($user === null) {
                    try {
                        $user = $this->auth->authenticate($request, false);
                    } catch (\Throwable) {
                        $user = null;
                    }
                }
                $statusCode = (int) $response->status;
                (new AuditLogStore($this->config))->record([
                    'user_id' => $user['id'] ?? null,
                    'username' => (string) ($user['username'] ?? 'anonymous'),
                    'ip' => $request->clientIp(),
                    'action' => $method . ' ' . $path,
                    'resource' => $path,
                    'method' => $method,
                    'status' => ($statusCode >= 200 && $statusCode < 400) ? 'success' : 'failure',
                    'status_code' => $statusCode,
                    'details' => (string) json_encode(['duration_ms' => $durationMs]),
                    'user_agent' => $request->header('user-agent'),
                    'duration_ms' => $durationMs,
                ]);
            } catch (\Throwable) {
                // Audit failures must never affect the business response.
            }
        }
        try {
            Log::access($request, $method, $path, $response->status, $startedAt);
        } catch (\Throwable) {
            // Access logging must never break the response.
        }
        return $response;
    }

    private function dispatch(string $method, string $path, Request $request): Response
    {
        try {
            if ($method === 'OPTIONS' && !($path === '/dav' || str_starts_with($path, '/dav/'))) {
                return new Response();
            }
            if ($path === '/health') {
                return (new SystemController($this))->health($request);
            }
            if ($path === '/healthz') {
                return (new SystemController($this))->healthz($request);
            }
            if ($path === '/ping') {
                return Response::raw('pong');
            }
            if ($path === '/robots.txt') {
                return (new PublicController($this))->robots($request);
            }
            if ($path === '/manifest.json') {
                return (new PublicController($this))->manifest($request);
            }
            if ($path === '/favicon.ico') {
                return (new PublicController($this))->favicon($request);
            }
            if (preg_match('#^/(d|p)/(.*)$#', $path, $m)) {
                return (new DownController($this))->download($request, $m[1], $m[2]);
            }
            if (preg_match('#^/(ae|ad|ap)/(.*)$#', $path, $m)) {
                return (new ArchiveController($this))->extract($request, $m[2], $m[1] === 'ap');
            }
            if (preg_match('#^/sd/([^/]+)(?:/(.*))?$#', $path, $m)) {
                return (new DownController($this))->sharedDownload($request, $m[1], $m[2] ?? '');
            }
            if (preg_match('#^/tc/([^/]+)/([^/]+)/video\.mp4$#', $path, $m)) {
                return (new TranscodeController($this))->tcVideo($request, $m[1], $m[2]);
            }
            if (preg_match('#^/tc/([^/]+)/([^/]+)/([^/]+)/manifest\.mpd$#', $path, $m)) {
                return (new TranscodeController($this))->tcDashManifest($request, $m[1], $m[2], $m[3]);
            }
            if (preg_match('#^/tc/([^/]+)/([^/]+)/([^/]+)/([A-Za-z0-9_-]+\.m4s)$#', $path, $m)) {
                return (new TranscodeController($this))->tcDashFile($request, $m[1], $m[2], $m[3], $m[4]);
            }
            if (preg_match('#^/tc/([^/]+)/([^/]+)/master\.m3u8$#', $path, $m)) {
                return (new TranscodeController($this))->tcMaster($request, $m[1], $m[2]);
            }
            if (preg_match('#^/tc/([^/]+)/([^/]+)/([^/]+)/playlist\.m3u8$#', $path, $m)) {
                return (new TranscodeController($this))->tcPlaylist($request, $m[1], $m[2], $m[3]);
            }
            if (preg_match('#^/tc/([^/]+)/([^/]+)/([^/]+)/(seg-\d+\.ts)$#', $path, $m)) {
                return (new TranscodeController($this))->tcSegment($request, $m[1], $m[2], $m[3], $m[4]);
            }
            if ($path === '/dav' || str_starts_with($path, '/dav/')) {
                return (new WebDavController($this))->handle($request);
            }
            if ($path === '/s3' || str_starts_with($path, '/s3/')) {
                return (new S3ServerController($this))->handle($request);
            }
            if ($path === '/mcp') {
                return (new McpController($this))->handle($request);
            }
            if (preg_match('#^/@(emby|mediabrowser)(/.*)?$#i', $path, $m)) {
                return (new EmbyController($this))->handle($request, $m[1], $m[2] ?? '/');
            }
            if (preg_match('#^/@rest(/.*)?$#i', $path, $m)) {
                return (new SubsonicController($this))->handle($request, $m[1] ?? '/');
            }
            if (str_starts_with($path, '/api/')) {
                return $this->dispatchApi($method, $path, $request);
            }
            if ($method === 'GET' || $method === 'HEAD') {
                return (new StaticController($this))->serve($request, $path);
            }
            return Response::raw('Method Not Allowed', 'text/plain', 405);
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode, $e->data);
        } catch (\Throwable $e) {
            Log::error($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return Response::error('internal server error', 500);
        }
    }

    private function dispatchApi(string $method, string $path, Request $request): Response
    {
        if (preg_match('#^/api/task/([A-Za-z0-9_]+)/([A-Za-z0-9_]+)$#', $path, $m)) {
            return $this->dispatchTaskApi($method, $path, $m[1], $m[2], $request);
        }
        if (preg_match('#^/api/fs/media/item/(\d+)$#', $path, $m)) {
            if ($method !== 'GET') {
                return Response::raw('Method Not Allowed', 'text/plain', 405);
            }
            try {
                $user = $this->auth->authenticate($request, false);
            } catch (ApiException $e) {
                return Response::error($e->getMessage(), $e->apiCode);
            }
            $this->user = $user;
            $request->query['id'] = $m[1];
            return (new MediaController($this))->item($request);
        }
        if ($path === '/api/fs/media/annotations') {
            if (!in_array($method, ['GET', 'POST'], true)) {
                return Response::raw('Method Not Allowed', 'text/plain', 405);
            }
            try {
                $user = $this->auth->authenticate($request, false);
            } catch (ApiException $e) {
                return Response::error($e->getMessage(), $e->apiCode);
            }
            $this->user = $user;
            return $method === 'GET'
                ? (new MediaController($this))->annotations($request)
                : (new MediaController($this))->syncAnnotations($request);
        }
        if ($path === '/api/fs/media/progress') {
            if (!in_array($method, ['GET', 'POST'], true)) {
                return Response::raw('Method Not Allowed', 'text/plain', 405);
            }
            try {
                $user = $this->auth->authenticate($request, false);
            } catch (ApiException $e) {
                return Response::error($e->getMessage(), $e->apiCode);
            }
            $this->user = $user;
            return $method === 'GET'
                ? (new MediaController($this))->getProgress($request)
                : (new MediaController($this))->saveProgress($request);
        }
        if ($method === 'GET' && $path === '/api/auth/login' && $this->settings->getBool('sso_compatibility_mode')) {
            return (new AuthController($this))->ssoCallback($request);
        }
        $route = $this->routes[$path] ?? null;
        if ($route === null) {
            return Response::error('not found: ' . $path, 404);
        }
        [$methods, $authLevel, $handler] = $route;
        if (!in_array($method, $methods, true)) {
            return Response::raw('Method Not Allowed', 'text/plain', 405);
        }
        $this->user = null;
        $this->meta = null;
        $user = null;
        if ($authLevel !== 'none') {
            try {
                $user = $this->auth->authenticate($request, false);
            } catch (ApiException $e) {
                return Response::error($e->getMessage(), $e->apiCode);
            }
            if ($authLevel === 'admin' && !Users::isAdmin($user)) {
                return Response::error('You are not an admin', 403);
            }
            if ($authLevel === 'not_guest' && Users::isGuest($user)) {
                return Response::error('You are a guest', 403);
            }
        }
        $this->user = $user;
        [$class, $methodName] = explode('::', $handler, 2);
        $controller = new $class($this);
        return $controller->$methodName($request);
    }

    /** Dynamic /api/task/{type}/{action} routes (mirrors SetupTaskRoute). */
    private function dispatchTaskApi(string $method, string $path, string $type, string $action, Request $request): Response
    {
        if (!in_array($type, TaskService::TYPES, true)) {
            return Response::error('not found: ' . $path, 404);
        }
        $getActions = ['undone', 'done'];
        $postActions = ['info', 'cancel', 'delete', 'retry', 'cancel_some', 'delete_some', 'retry_some', 'clear_done', 'clear_succeeded', 'retry_failed'];
        if (in_array($action, $getActions, true)) {
            if ($method !== 'GET') {
                return Response::raw('Method Not Allowed', 'text/plain', 405);
            }
        } elseif (in_array($action, $postActions, true)) {
            if ($method !== 'POST') {
                return Response::raw('Method Not Allowed', 'text/plain', 405);
            }
        } else {
            return Response::error('not found: ' . $path, 404);
        }
        $this->user = null;
        $this->meta = null;
        try {
            $user = $this->auth->authenticate($request, false);
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        if (Users::isGuest($user)) {
            return Response::error('You are a guest', 403);
        }
        $this->user = $user;
        return (new TaskController($this))->handle($request, $type, $action);
    }

    private function withCors(Request $request, Response $response): Response
    {
        $cors = $this->config->data['cors'] ?? [];
        $origins = (array) ($cors['allow_origins'] ?? ['*']);
        $origin = $request->header('origin');
        if (in_array('*', $origins, true)) {
            $response->headers['Access-Control-Allow-Origin'] = '*';
        } elseif ($origin !== '' && in_array($origin, $origins, true)) {
            $response->headers['Access-Control-Allow-Origin'] = $origin;
            $response->headers['Vary'] = 'Origin';
        }
        $response->headers['Access-Control-Allow-Methods'] = implode(', ', (array) ($cors['allow_methods'] ?? ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH', 'HEAD']));
        $headers = (array) ($cors['allow_headers'] ?? ['*']);
        $response->headers['Access-Control-Allow-Headers'] = in_array('*', $headers, true) ? '*' : implode(', ', $headers);
        return $response;
    }

    /** Build a fully qualified URL for a virtual path under the configured site URL / request host. */
    public function apiUrl(Request $request): string
    {
        return $request->apiUrl($this->config->siteUrl());
    }

    public function urls(): array
    {
        $prefix = $this->basePath;
        return [
            'base' => $prefix,
            'manifest' => $prefix . '/manifest.json',
        ];
    }
}
