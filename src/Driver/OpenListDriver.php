<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Port of drivers/openlist: mounts a remote OpenList instance through its HTTP
 * API. Reuses the AList V3 HTTP protocol implementation (OpenList is API
 * compatible with the paths used by the driver) with the OpenList metadata and
 * provider name; pass_refresh_flag_to_upsteam is accepted but not forwarded.
 */
final class OpenListDriver extends AlistV3Driver
{
    protected string $providerName = 'OpenList';

    public static function info(): array
    {
        return self::makeInfo('OpenList', [
            'local_sort' => true,
            'default_root' => '/',
            'proxy_range_option' => true,
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'url', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => 'The address of the OpenList server, e.g. https://example.com'],
            ['name' => 'meta_password', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'username', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'password', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'pass_ip_to_upsteam', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'pass_ua_to_upsteam', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'forward_archive_requests', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'pass_refresh_flag_to_upsteam', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
        ]);
    }
}
