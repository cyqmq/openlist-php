<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Port of internal/bootstrap/data/setting.go (InitialSettings) plus the
 * setting accessors from internal/setting.
 */
final class Settings
{
    public const TYPE_STRING = 'string';
    public const TYPE_SELECT = 'select';
    public const TYPE_BOOL = 'bool';
    public const TYPE_TEXT = 'text';
    public const TYPE_NUMBER = 'number';

    public const GROUP_SINGLE = 0;
    public const GROUP_SITE = 1;
    public const GROUP_STYLE = 2;
    public const GROUP_PREVIEW = 3;
    public const GROUP_GLOBAL = 4;
    public const GROUP_OFFLINE_DOWNLOAD = 5;
    public const GROUP_INDEX = 6;
    public const GROUP_SSO = 7;
    public const GROUP_LDAP = 8;
    public const GROUP_S3 = 9;
    public const GROUP_FTP = 10;
    public const GROUP_TRAFFIC = 11;
    public const GROUP_MEDIA = 12;
    public const GROUP_TRANSCODE = 13;

    public const FLAG_PUBLIC = 0;
    public const FLAG_PRIVATE = 1;
    public const FLAG_READONLY = 2;
    public const FLAG_DEPRECATED = 3;

    public const VERSION_STRING = 'openlist-php (port of OpenList v4.2.10) - Frontend: v4.2.10';

    private Store $store;
    /** @var array<string,array<string,mixed>>|null */
    private ?array $cache = null;

    public function __construct(Store $store)
    {
        $this->store = $store;
    }

    /**
     * Build the default setting items. Every item is a full SettingItem row.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function defaults(string $token): array
    {
        $items = [
            // ---- SITE ----
            ['version', self::VERSION_STRING, self::TYPE_STRING, '', self::GROUP_SITE, self::FLAG_READONLY],
            ['site_title', 'OpenList', self::TYPE_STRING, '', self::GROUP_SITE, self::FLAG_PUBLIC],
            ['announcement', "Welcome to the OpenList project!\nFor the latest updates, to contribute code, or to submit suggestions and issues, please visit our [project repository](https://github.com/OpenListTeam/OpenList).", self::TYPE_TEXT, '', self::GROUP_SITE, self::FLAG_PUBLIC],
            ['pagination_type', 'all', self::TYPE_SELECT, 'all,pagination,load_more,auto_load_more', self::GROUP_SITE, self::FLAG_PUBLIC],
            ['default_page_size', '30', self::TYPE_NUMBER, '', self::GROUP_SITE, self::FLAG_PUBLIC],
            ['allow_indexed', 'false', self::TYPE_BOOL, '', self::GROUP_SITE, self::FLAG_PUBLIC],
            ['allow_mounted', 'true', self::TYPE_BOOL, '', self::GROUP_SITE, self::FLAG_PUBLIC],
            ['robots_txt', "User-agent: *\nAllow: /", self::TYPE_TEXT, '', self::GROUP_SITE, self::FLAG_PUBLIC],
            // ---- STYLE ----
            ['logo', 'https://res.oplist.org/logo/logo.svg', self::TYPE_TEXT, '', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['favicon', 'https://res.oplist.org/logo/logo.svg', self::TYPE_STRING, '', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['main_color', '#1890ff', self::TYPE_STRING, '', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['home_icon', '🏠', self::TYPE_STRING, '', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['share_icon', '🎁', self::TYPE_STRING, '', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['home_container', 'max_980px', self::TYPE_SELECT, 'max_980px,hope_container', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['settings_layout', 'list', self::TYPE_SELECT, 'list,responsive', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['hide_storage_details', 'true', self::TYPE_BOOL, '', self::GROUP_STYLE, self::FLAG_PRIVATE],
            ['hide_storage_details_in_manage_page', 'true', self::TYPE_BOOL, '', self::GROUP_STYLE, self::FLAG_PRIVATE],
            ['show_disk_usage_in_plain_text', 'false', self::TYPE_BOOL, '', self::GROUP_STYLE, self::FLAG_PUBLIC],
            ['storage_details_timeout_seconds', '15', self::TYPE_NUMBER, '', self::GROUP_STYLE, self::FLAG_PRIVATE],
            // ---- PREVIEW ----
            ['text_types', 'txt,htm,html,xml,java,properties,sql,js,md,json,conf,ini,vue,php,py,bat,gitignore,yml,go,sh,c,cpp,h,hpp,tsx,vtt,srt,ass,rs,lrc,strm', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PRIVATE],
            ['audio_types', 'mp3,flac,ogg,m4a,wav,opus,wma', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PRIVATE],
            ['video_types', 'mp4,mkv,avi,mov,rmvb,webm,flv,m3u8', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PRIVATE],
            ['image_types', 'jpg,tiff,jpeg,png,gif,bmp,svg,ico,swf,webp,avif', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PRIVATE],
            ['proxy_types', 'm3u8,url', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PRIVATE],
            ['proxy_ignore_headers', 'authorization,referer', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PRIVATE],
            ['external_previews', '{}', self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['iframe_previews', "{\n\t\"doc,docx,xls,xlsx,ppt,pptx\": {\n\t\t\"Microsoft\":\"https://view.officeapps.live.com/op/view.aspx?src=\$e_url\",\n\t\t\"Google\":\"https://docs.google.com/gview?url=\$e_url&embedded=true\"\n\t},\n\t\"pdf\": {\n\t\t\"PDF.js\":\"https://res.oplist.org/pdf.js/web/viewer.html?file=\$e_url\"\n\t},\n\t\"epub\": {\n\t\t\"EPUB.js\":\"https://res.oplist.org/epub.js/viewer.html?url=\$e_url\"\n\t}\n}", self::TYPE_TEXT, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['audio_cover', 'https://res.oplist.org/logo/logo.svg', self::TYPE_STRING, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['audio_autoplay', 'true', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['video_autoplay', 'true', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['preview_download_by_default', 'false', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['preview_archives_by_default', 'true', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['share_preview_download_by_default', 'true', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['share_preview_archives_by_default', 'false', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['readme_autorender', 'true', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['filter_readme_scripts', 'true', self::TYPE_BOOL, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            ['non_efs_zip_encoding', 'IBM437', self::TYPE_STRING, '', self::GROUP_PREVIEW, self::FLAG_PUBLIC],
            // ---- GLOBAL ----
            ['hide_files', '/\\/README.md/i', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['package_download', 'true', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['customize_head', '', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['customize_body', '', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['link_expiration', '0', self::TYPE_NUMBER, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['sign_all', 'true', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['ocr_api', 'https://openlistteam-ocr-api-server.hf.space/ocr/file/json', self::TYPE_STRING, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['filename_char_mapping', '{"/": "|"}', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['forward_direct_link_params', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['ignore_direct_link_params', 'sign,openlist_ts,raw', self::TYPE_STRING, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['webauthn_login_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['share_preview', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['share_archive_preview', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['share_force_proxy', 'true', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['handle_hook_after_writing', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['handle_hook_rate_limit', '0', self::TYPE_NUMBER, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['ignore_system_files', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            // ---- SINGLE ----
            ['token', $token, self::TYPE_STRING, '', self::GROUP_SINGLE, self::FLAG_PRIVATE],
            // ---- INDEX ----
            ['search_index', 'none', self::TYPE_SELECT, 'database,database_non_full_text,bleve,meilisearch,none', self::GROUP_INDEX, self::FLAG_PUBLIC],
            ['auto_update_index', 'false', self::TYPE_BOOL, '', self::GROUP_INDEX, self::FLAG_PUBLIC],
            ['ignore_paths', '', self::TYPE_TEXT, '', self::GROUP_INDEX, self::FLAG_PRIVATE],
            ['max_index_depth', '20', self::TYPE_NUMBER, '', self::GROUP_INDEX, self::FLAG_PRIVATE],
            ['index_progress', '{}', self::TYPE_TEXT, '', self::GROUP_SINGLE, self::FLAG_PRIVATE],
            // ---- SSO / LDAP (disabled, present so the admin page renders) ----
            ['sso_login_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_SSO, self::FLAG_PUBLIC],
            ['sso_login_platform', '', self::TYPE_SELECT, 'Casdoor,Github,Microsoft,Google,Dingtalk,Feishu,OIDC', self::GROUP_SSO, self::FLAG_PUBLIC],
            ['sso_client_id', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_client_secret', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['ldap_login_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_LDAP, self::FLAG_PUBLIC],
            ['ldap_server', '', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_skip_tls_verify', 'false', self::TYPE_BOOL, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_start_tls', 'false', self::TYPE_BOOL, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_manager_dn', '', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_manager_password', '', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_user_search_base', '', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_user_search_filter', '(uid=%s)', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_default_dir', '/', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_default_permission', '0', self::TYPE_NUMBER, '', self::GROUP_LDAP, self::FLAG_PRIVATE],
            ['ldap_login_tips', 'login with ldap', self::TYPE_STRING, '', self::GROUP_LDAP, self::FLAG_PUBLIC],
            ['sso_compatibility_mode', 'false', self::TYPE_BOOL, '', self::GROUP_SSO, self::FLAG_PUBLIC],
            ['sso_postmessage_origin', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PUBLIC],
            ['sso_endpoint_name', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_auto_register', 'false', self::TYPE_BOOL, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_oidc_username_key', 'name', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_organization_name', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_application_name', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_extra_scopes', '', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_default_dir', '/', self::TYPE_STRING, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['sso_default_permission', '0', self::TYPE_NUMBER, '', self::GROUP_SSO, self::FLAG_PRIVATE],
            ['seed_site_url', '', self::TYPE_STRING, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['seed_default_matrix', '{"md5":{"whole":true,"pieces":false},"sha1":{"whole":true,"pieces":false},"sha256":{"whole":true,"pieces":false}}', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['seed_format_policies', '{"oss":"off","torrent":"off","cas":"off"}', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['seed_default_format', 'oss', self::TYPE_SELECT, 'oss,torrent,cas', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['seed_auto_generate_policy', 'off', self::TYPE_SELECT, 'off,on', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['seed_default_trackers', '', self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['seed_async_threshold_mb', '512', self::TYPE_NUMBER, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
            ['aria2_uri', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['aria2_secret', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['qbittorrent_url', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['qbittorrent_seedtime', '0', self::TYPE_NUMBER, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['transmission_uri', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['transmission_seedtime', '0', self::TYPE_NUMBER, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['115_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['115_open_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['123_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['123_open_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['123_open_callback_url', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['pikpak_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['thunder_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['thunderx_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['thunder_browser_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['guangyapan_temp_dir', '', self::TYPE_STRING, '', self::GROUP_OFFLINE_DOWNLOAD, self::FLAG_PRIVATE],
            ['transcode_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_run_mode', 'local', self::TYPE_SELECT, 'local,remote,hybrid', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_min_size_gb', '5', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_min_bitrate_mbps', '20', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_source_codecs', 'hevc,h265,av1,vvc,vp9', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_source_extensions', 'mkv,ts,m2ts,mov,avi,wmv,flv,rmvb,webm', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_output_format', 'hls', self::TYPE_SELECT, 'hls,dash,mp4', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_output_codec', 'h264', self::TYPE_SELECT, 'h264,hevc,av1', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_output_bitrate', '4000k', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_output_audio_codec', 'aac', self::TYPE_SELECT, 'aac,mp3,opus,copy', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_output_audio_bitrate', '160k', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_output_resolution', '1920x1080', self::TYPE_SELECT, 'source,3840x2160,2560x1440,1920x1080,1280x720,854x480', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_segment_duration', '6', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_hwaccel', 'none', self::TYPE_SELECT, 'none,auto,nvenc,qsv,vaapi,amf,videotoolbox', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_ffmpeg_path', 'ffmpeg', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_ffprobe_path', 'ffprobe', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_worker_secret', '', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_cache_path', 'data/ctmp', self::TYPE_STRING, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_cache_max_gb', '20', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_job_timeout_min', '120', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_local_concurrency', '1', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_idle_timeout_sec', '90', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_chunk_duration_sec', '60', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_max_chunk_concurrency', '2', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_chunk_idle_sec', '60', self::TYPE_NUMBER, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['transcode_chunk_prefetch', 'true', self::TYPE_BOOL, '', self::GROUP_TRANSCODE, self::FLAG_PRIVATE],
            ['media_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PUBLIC],
            ['media_emby_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_subsonic_enabled', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_subsonic_allow_pwd', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_thumbnail_path', '/imgs', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_store_thumbnail', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_thumbnail_mode', 'runtime', self::TYPE_SELECT, 'base64,runtime,local,samedir', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_download_cover', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_overwrite_cover', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_skip_file_metadata', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_scrape_concurrency', '5', self::TYPE_NUMBER, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_proxy_cover', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PUBLIC],
            ['media_cover_gateway', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_proxy_extra_hosts', '', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_strm_on_scan', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_strm_same_dir', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_strm_path', '/imgs', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_strm_overwrite', 'false', self::TYPE_BOOL, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_strm_template', '', self::TYPE_TEXT, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_scan_progress', '{}', self::TYPE_TEXT, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_scrape_stats', '{}', self::TYPE_TEXT, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_tmdb_key', '', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_tmdb_api_url', 'api.themoviedb.org', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_scrape_language', 'zh-CN', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_book_source', 'douban', self::TYPE_SELECT, 'douban,google,openlibrary', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_google_books_key', '', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['media_book_api_url', '', self::TYPE_STRING, '', self::GROUP_MEDIA, self::FLAG_PRIVATE],
            ['multipart_enabled', 'true', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['multipart_chunk_size', '10', self::TYPE_NUMBER, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['seed_single_direct_preview', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['seed_cas_direct_access', 'false', self::TYPE_BOOL, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['share_summary_content', "@{{creator}} shared {{#each files}}{{#if @first}}\"{{filename this}}\"{{/if}}{{#if @last}}{{#unless (eq @index 0)}} and {{@index}} more files{{/unless}}{{/if}}{{/each}} from {{site_title}}: {{base_url}}/@s/{{id}}{{#if pwd}} , the share code is {{pwd}}{{/if}}{{#if expires}}, please access before {{dateLocaleString expires}}.{{/if}}", self::TYPE_TEXT, '', self::GROUP_GLOBAL, self::FLAG_PUBLIC],
            ['s3_access_key_id', '', self::TYPE_STRING, '', self::GROUP_S3, self::FLAG_PRIVATE],
            ['s3_secret_access_key', '', self::TYPE_STRING, '', self::GROUP_S3, self::FLAG_PRIVATE],
            ['s3_buckets', '[]', self::TYPE_STRING, '', self::GROUP_S3, self::FLAG_PRIVATE],
            ['s3_versioning', '{}', self::TYPE_STRING, '', self::GROUP_S3, self::FLAG_PRIVATE],
            ['ftp_public_host', '127.0.0.1', self::TYPE_STRING, '', self::GROUP_FTP, self::FLAG_PRIVATE],
            ['stream_max_client_download_speed', '-1', self::TYPE_NUMBER, '', self::GROUP_TRAFFIC, self::FLAG_PRIVATE],
            ['stream_max_client_upload_speed', '-1', self::TYPE_NUMBER, '', self::GROUP_TRAFFIC, self::FLAG_PRIVATE],
            ['link_cache_ttl', '0', self::TYPE_NUMBER, '', self::GROUP_GLOBAL, self::FLAG_PRIVATE],
        ];
        $out = [];
        foreach ($items as $i => $it) {
            $out[] = [
                'key' => $it[0],
                'value' => $it[1],
                'help' => '',
                'type' => $it[2],
                'options' => $it[3],
                'group' => $it[4],
                'flag' => $it[5],
                'index' => $i,
            ];
        }
        return $out;
    }

    /**
     * Insert defaults for missing keys. Existing rows (including those created
     * by the Go OpenList, e.g. media settings we do not know about) are left
     * untouched so the same data.db can be shared between both implementations.
     */
    public function seed(): void
    {
        $existing = $this->store->settingsMap();
        $defaults = self::defaults(Util::randomToken());
        if (isset($existing['token'])) {
            foreach ($defaults as &$d) {
                if ($d['key'] === 'token') {
                    $d['value'] = $existing['token']['value'];
                }
            }
            unset($d);
        }
        $toSave = [];
        foreach ($defaults as $item) {
            if (!isset($existing[$item['key']])) {
                $toSave[] = $item;
            }
        }
        if ($toSave !== []) {
            $this->store->saveSettings($toSave);
        }
        $this->cache = null;
    }

    private function load(): void
    {
        if ($this->cache === null) {
            $this->cache = $this->store->settingsMap();
        }
    }

    public function reload(): void
    {
        $this->cache = null;
    }

    public function get(string $key, string $default = ''): string
    {
        $this->load();
        return $this->cache[$key]['value'] ?? $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $this->load();
        if (!isset($this->cache[$key])) {
            return $default;
        }
        return $this->cache[$key]['value'] === 'true';
    }

    public function getInt(string $key, int $default = 0): int
    {
        $this->load();
        if (!isset($this->cache[$key])) {
            return $default;
        }
        return (int) $this->cache[$key]['value'];
    }

    public function set(string $key, string $value): void
    {
        $this->load();
        $item = $this->cache[$key] ?? [
            'key' => $key,
            'value' => $value,
            'help' => '',
            'type' => self::TYPE_STRING,
            'options' => '',
            'group' => self::GROUP_SINGLE,
            'flag' => self::FLAG_PRIVATE,
            'index' => count($this->cache),
        ];
        $item['value'] = $value;
        $this->store->saveSetting($item);
        $this->cache[$key] = $item;
    }

    /** @return array<string,string> */
    public function publicMap(): array
    {
        $out = [];
        foreach ($this->store->allSettings() as $item) {
            if (in_array($item['flag'], [self::FLAG_PUBLIC, self::FLAG_READONLY], true)) {
                $out[$item['key']] = $item['value'];
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    public function allMap(): array
    {
        $this->load();
        $out = [];
        foreach ($this->cache as $k => $item) {
            $out[$k] = $item['value'];
        }
        return $out;
    }

    /** @return array<int,string> */
    public function csv(string $key): array
    {
        $raw = strtolower($this->get($key));
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($v) => $v !== ''));
    }
}
