<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Fs;

/**
 * Port of internal/op/driver.go: driver registry and metadata generation.
 */
final class DriverRegistry
{
    /** @var array<string,class-string<DriverInterface>> */
    private const DRIVERS = [
        'Local' => LocalDriver::class,
        'Alias' => AliasDriver::class,
        'WebDav' => WebDavDriver::class,
        'AList V3' => AlistV3Driver::class,
        'S3' => S3Driver::class,
        'YandexDisk' => YandexDiskDriver::class,
        'Onedrive' => OneDriveDriver::class,
        'Cloudreve' => CloudreveDriver::class,
        '123 Open' => Open123Driver::class,
        'GoogleDrive' => GoogleDriveDriver::class,
        '115 Open' => Open115Driver::class,
        'UrlTree' => UrlTreeDriver::class,
        'OpenList' => OpenListDriver::class,
        'Virtual' => VirtualDriver::class,
        'Template' => TemplateDriver::class,
        'Thunder' => ThunderDriver::class,
        'ThunderBrowser' => ThunderBrowserDriver::class,
        'ThunderX' => ThunderXDriver::class,
        'Doubao' => DoubaoDriver::class,
        'Quark' => QuarkDriver::class,
        'QuarkOpen' => QuarkOpenDriver::class,
        'QuarkTV' => QuarkTvDriver::class,
        'ChaoXingGroupDrive' => ChaoxingDriver::class,
        'GuangYaPan' => GuangyapanDriver::class,
        'Lanzou' => LanzouDriver::class,
        'ILanZou' => IlanzouDriver::class,
        '189CloudPC' => Cloud189PcDriver::class,
        '189CloudTV' => Cloud189TvDriver::class,
        '189Cloud' => Cloud189Driver::class,
        'PikPak' => PikpakDriver::class,
        'PikPakShare' => PikpakShareDriver::class,
        'GitHub API' => GithubDriver::class,
        'GitHub Releases' => GithubReleasesDriver::class,
        'CNB Releases' => CnbReleasesDriver::class,
        'MediaFire' => MediafireDriver::class,
        'AliyundriveOpen' => AliyundriveOpenDriver::class,
        'Aliyundrive' => AliyundriveDriver::class,
        'AliyundriveShare' => AliyundriveShareDriver::class,
        'AliDoc' => AlidocDriver::class,
        'BaiduNetdisk' => BaiduNetdiskDriver::class,
        'BaiduPhoto' => BaiduPhotoDriver::class,
        'CtFile' => CtfileDriver::class,
        'Cloudreve V4' => CloudreveV4Driver::class,
        'HalalCloud' => HalalcloudDriver::class,
        'HalalCloudOpen' => HalalcloudOpenDriver::class,
        'cloudflare_imgbed' => CloudflareImgbedDriver::class,
        'Bunny Storage' => BunnyStorageDriver::class,
        'Azure Blob Storage' => AzureBlobDriver::class,
        'FebBox' => FebboxDriver::class,
        'Terabox' => TeraboxDriver::class,
        'OpenListShare' => OpenlistShareDriver::class,
        'LenovoNasShare' => LenovonasShareDriver::class,
        'DoubaoShare' => DoubaoShareDriver::class,
        'WoPan' => WopanDriver::class,
        'WeiYun' => WeiyunDriver::class,
        'WPS' => WpsDriver::class,
        'MoPan' => MopanDriver::class,
        'NeteaseMusic' => NeteaseMusicDriver::class,
        'DoubaoNew' => DoubaoNewDriver::class,
        '139Yun' => Yun139Driver::class,
        '115 Cloud' => Cloud115Driver::class,
        '115 Share' => Share115Driver::class,
        '123Pan' => Pan123Driver::class,
        '123PanShare' => Pan123ShareDriver::class,
        '123PanLink' => Pan123LinkDriver::class,
        'Onedrive Sharelink' => OnedriveSharelinkDriver::class,
        'OnedriveAPP' => OnedriveAppDriver::class,
        'ProtonDrive' => ProtonDriveDriver::class,
        'Dropbox' => DropboxDriver::class,
        'Mega_nz' => MegaDriver::class,
        'GooglePhoto' => GooglePhotoDriver::class,
        'Teldrive' => TeldriveDriver::class,
        'Teambition' => TeambitionDriver::class,
        'Degoo' => DegooDriver::class,
        'Crypt' => CryptDriver::class,
        'Chunk' => ChunkDriver::class,
        'Strm' => StrmDriver::class,
        'FTP' => FtpDriver::class,
        'SFTP' => SftpDriver::class,
        'SMB' => SmbDriver::class,
        'IPFS API' => IpfsApiDriver::class,
        'USS' => UssDriver::class,
        'AutoIndex' => AutoindexDriver::class,
        'Emby' => EmbyDriver::class,
        'KodBox' => KodboxDriver::class,
        'MediaTrack' => MediatrackDriver::class,
        'Misskey' => MisskeyDriver::class,
        'Seafile' => SeafileDriver::class,
    ];

    /** @return array<int,string> */
    public static function names(): array
    {
        return array_keys(self::DRIVERS);
    }

    public static function has(string $name): bool
    {
        return isset(self::DRIVERS[$name]);
    }

    public static function create(string $name, ?Fs $fs = null): DriverInterface
    {
        if (!isset(self::DRIVERS[$name])) {
            throw new \RuntimeException('no driver named: ' . $name);
        }
        $class = self::DRIVERS[$name];
        if ($class === AliasDriver::class) {
            return new AliasDriver($fs);
        }
        $driver = new $class();
        if ($fs !== null && method_exists($driver, 'setFs')) {
            $driver->setFs($fs);
        }
        return $driver;
    }

    /**
     * @return array<string,array{common:array<int,array<string,mixed>>,additional:array<int,array<string,mixed>>,config:array<string,mixed>}>
     */
    /** @var array<string,array{common:array<int,array<string,mixed>>,additional:array<int,array<string,mixed>>,config:array<string,mixed>}>|null */
    private static ?array $infoMapCache = null;

    public static function infoMap(): array
    {
        if (self::$infoMapCache !== null) {
            return self::$infoMapCache;
        }
        $map = [];
        foreach (self::DRIVERS as $name => $class) {
            $meta = $class::info();
            $map[$name] = [
                'common' => self::commonItems($meta['config']),
                'additional' => $meta['additional'],
                'config' => $meta['config'],
            ];
        }
        self::$infoMapCache = $map;
        return $map;
    }

    /** Port of getMainItems in internal/op/driver.go. */
    private static function commonItems(array $config): array
    {
        $item = static fn (string $name, string $type, string $default = '', string $options = '', bool $required = false, string $help = ''): array => [
            'name' => $name, 'type' => $type, 'default' => $default, 'options' => $options, 'required' => $required, 'help' => $help,
        ];
        $items = [
            $item('mount_path', 'string', '', '', true, 'The path you want to mount to, it is unique and cannot be repeated'),
            $item('order', 'number', '', '', false, 'use to sort'),
            $item('remark', 'text'),
        ];
        if (empty($config['no_cache'])) {
            $items[] = $item('cache_expiration', 'number', '30', '', true, 'The cache expiration time for this storage');
            $items[] = $item('custom_cache_policies', 'text', '', '', false, 'The cache expiration rules for this storage');
        }
        $mustProxy = !empty($config['only_proxy']) || !empty($config['no_link_url']);
        if ($mustProxy) {
            $items[] = $item('webdav_policy', 'select', 'native_proxy', 'use_proxy_url,native_proxy', true);
        } else {
            $items[] = $item('web_proxy', 'bool', !empty($config['prefer_proxy']) ? 'true' : '');
            $items[] = $item('webdav_policy', 'select', 'native_proxy', '302_redirect,use_proxy_url,native_proxy', true);
            if (!empty($config['proxy_range_option'])) {
                $items[] = $item('proxy_range', 'bool', '', '', false, 'Need to enable proxy');
            }
        }
        $items[] = $item('down_proxy_url', 'text');
        $items[] = $item('disable_proxy_sign', 'bool', 'false', '', false, 'Disable sign for Download proxy URL');
        if (!empty($config['local_sort'])) {
            $items[] = $item('order_by', 'select', '', 'name,size,modified');
            $items[] = $item('order_direction', 'select', '', 'asc,desc');
        }
        $items[] = $item('extract_folder', 'select', '', 'front,back');
        $items[] = $item('disable_index', 'bool', 'false', '', true);
        $items[] = $item('enable_sign', 'bool', 'false', '', true);
        $items[] = $item('seed_policy', 'select', 'inherit', 'inherit,on,off', true, 'Override automatic transfer-seed generation for this storage');
        return $items;
    }
}
