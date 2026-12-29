<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Driver metadata extracted from the Go OpenList v4.2.10 reference drivers.
 * Generated map: registry name => [config, additional].
 */
final class DriverMeta
{
    /** @var array<string,array{slug:string,config:array<string,mixed>,additional:array<int,array<string,mixed>>}> */
    public const MAP = array (
  '115 Cloud' => 
  array (
    'slug' => 115,
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
      'link_cache_mode' => 2,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'cookie',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'one of QR code token and cookie required',
      ),
      1 => 
      array (
        'name' => 'qrcode_token',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'one of QR code token and cookie required',
      ),
      2 => 
      array (
        'name' => 'qrcode_source',
        'type' => 'select',
        'default' => 'linux',
        'options' => 'web,android,ios,tv,alipaymini,wechatmini,qandroid',
        'required' => false,
        'help' => 'select the QR code device, default linux',
      ),
      3 => 
      array (
        'name' => 'page_size',
        'type' => 'number',
        'default' => '1000',
        'options' => '',
        'required' => false,
        'help' => 'list api per page size of 115 driver',
      ),
      4 => 
      array (
        'name' => 'limit_rate',
        'type' => 'float',
        'default' => '2',
        'options' => '',
        'required' => false,
        'help' => 'limit all api request rate ([limit]r/1s)',
      ),
      5 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  '115 Open' => 
  array (
    'slug' => '115_open',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
      'link_cache_mode' => 2,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => '',
        'options' => 'file_name,file_size,user_utime,file_type',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => '',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'limit_rate',
        'type' => 'float',
        'default' => '1',
        'options' => '',
        'required' => false,
        'help' => 'limit all api request rate ([limit]r/1s)',
      ),
      4 => 
      array (
        'name' => 'page_size',
        'type' => 'number',
        'default' => '200',
        'options' => '',
        'required' => false,
        'help' => 'list api per page size of 115open driver',
      ),
      5 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  '115 Share' => 
  array (
    'slug' => '115_share',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'cookie',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'one of QR code token and cookie required',
      ),
      1 => 
      array (
        'name' => 'qrcode_token',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'one of QR code token and cookie required',
      ),
      2 => 
      array (
        'name' => 'qrcode_source',
        'type' => 'select',
        'default' => 'linux',
        'options' => 'web,android,ios,tv,alipaymini,wechatmini,qandroid',
        'required' => false,
        'help' => 'select the QR code device, default linux',
      ),
      3 => 
      array (
        'name' => 'page_size',
        'type' => 'number',
        'default' => '1000',
        'options' => '',
        'required' => false,
        'help' => 'list api per page size of 115 driver',
      ),
      4 => 
      array (
        'name' => 'limit_rate',
        'type' => 'float',
        'default' => '2',
        'options' => '',
        'required' => false,
        'help' => 'limit all api request rate (1r/[limit_rate]s)',
      ),
      5 => 
      array (
        'name' => 'share_code',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'share code of 115 share link',
      ),
      6 => 
      array (
        'name' => 'receive_code',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'receive code of 115 share link',
      ),
      7 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  '123Pan' => 
  array (
    'slug' => 123,
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => true,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'UploadThread',
        'type' => 'number',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => 'the threads of upload',
      ),
      4 => 
      array (
        'name' => 'platform',
        'type' => 'string',
        'default' => 'web',
        'options' => '',
        'required' => false,
        'help' => 'the platform header value, sent with API requests',
      ),
    ),
  ),
  '123PanLink' => 
  array (
    'slug' => '123_link',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'origin_urls',
        'type' => 'text',
        'default' => 'https://vip.123pan.com/29/folder/file.mp3',
        'options' => '',
        'required' => true,
        'help' => 'structure:FolderName:
  [FileSize:][Modified:]Url',
      ),
      1 => 
      array (
        'name' => 'private_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'uid',
        'type' => 'number',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'valid_duration',
        'type' => 'number',
        'default' => '30',
        'options' => '',
        'required' => false,
        'help' => 'minutes',
      ),
    ),
  ),
  '123 Open' => 
  array (
    'slug' => '123_open',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => true,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'ClientID',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'ClientSecret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'AccessToken',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'RefreshToken',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/123cloud/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'UploadThread',
        'type' => 'number',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => 'the threads of upload',
      ),
      7 => 
      array (
        'name' => 'DirectLink',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'use direct link when download file',
      ),
      8 => 
      array (
        'name' => 'DirectLinkPrivateKey',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'private key for direct link, if URL authentication is enabled',
      ),
      9 => 
      array (
        'name' => 'DirectLinkValidDuration',
        'type' => 'number',
        'default' => '30',
        'options' => '',
        'required' => false,
        'help' => 'minutes, if URL authentication is enabled',
      ),
      10 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  '123PanShare' => 
  array (
    'slug' => '123_share',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => true,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'sharekey',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'sharepassword',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'accesstoken',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  '139Yun' => 
  array (
    'slug' => 139,
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => true,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'authorization',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Authorization can be used alone. If empty, use username + password; mail_cookies is optional and will be established/updated automatically. Existing mail_cookies can also be used alone for fast login.',
      ),
      1 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Use together with password when Authorization is empty. mail_cookies may be left empty on the first login.',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Use together with username when Authorization is empty. mail_cookies may be left empty on the first login.',
      ),
      3 => 
      array (
        'name' => 'sms_code',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Fill this only after OpenList reports that a 139 Mail SMS verification code was sent, then save the storage again.',
      ),
      4 => 
      array (
        'name' => 'mail_cookies',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Optional cookies from mail.10086.cn. Leave empty for a first username/password login; cookies created or updated by password/SMS login are persisted and reused as device context. Existing cookies may also be used alone for fast login.',
      ),
      5 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'type',
        'type' => 'select',
        'default' => 'personal_new',
        'options' => 'personal_new,family,group,personal,share',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'link_id',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Multiple shares are separated by commas or new lines. Use link_id#password for password-protected shares.',
      ),
      8 => 
      array (
        'name' => 'cloud_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'user_domain_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'ud_id in Cookie, fill in to show disk usage',
      ),
      10 => 
      array (
        'name' => 'custom_upload_part_size',
        'type' => 'number',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '0 for auto',
      ),
      11 => 
      array (
        'name' => 'report_real_size',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'Enable to report the real file size during upload',
      ),
      12 => 
      array (
        'name' => 'use_large_thumbnail',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Enable to use large thumbnail for images',
      ),
      13 => 
      array (
        'name' => 'use_old_stream_upload',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Enable to use old stream upload method (not support rapid upload)',
      ),
      14 => 
      array (
        'name' => 'client_type',
        'type' => 'select',
        'default' => 'web',
        'options' => 'web,pc',
        'required' => false,
        'help' => 'Client type reported to the personal cloud API. web (9) allows uploading files up to 50 GB; pc (13) raises the single file upload limit to 500 GB.',
      ),
    ),
  ),
  '189Cloud' => 
  array (
    'slug' => 189,
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '-11',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Fill in the cookie if need captcha',
      ),
      3 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  '189CloudTV' => 
  array (
    'slug' => '189_tv',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '-11',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'filename',
        'options' => 'filename,filesize,lastOpTime',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'type',
        'type' => 'select',
        'default' => 'personal',
        'options' => 'personal,family',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'family_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1<=thread<=32',
      ),
      7 => 
      array (
        'name' => 'rapid_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  '189CloudPC' => 
  array (
    'slug' => '189pc',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '-11',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'login_type',
        'type' => 'select',
        'default' => 'password',
        'options' => 'password,qrcode',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Not needed when an access token or refresh token is provided',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Not needed when an access token or refresh token is provided',
      ),
      3 => 
      array (
        'name' => 'validate_code',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'sms_code',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'SMS code for the second device verification, fill it in and save again when login asks for it',
      ),
      5 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'To switch accounts, please clear this field',
      ),
      7 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'DEVICEID cookie issued after the second device verification, keep it to avoid verifying again',
      ),
      8 => 
      array (
        'name' => 'client_sn',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Device serial number captured from the official client, leave it empty if you do not have one',
      ),
      9 => 
      array (
        'name' => 'jg_open_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Optional push id reported by the official client',
      ),
      10 => 
      array (
        'name' => 'user_finger',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Device fingerprint sent with login requests, generated and kept automatically when empty',
      ),
      11 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'filename',
        'options' => 'filename,filesize,lastOpTime',
        'required' => false,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      14 => 
      array (
        'name' => 'type',
        'type' => 'select',
        'default' => 'personal',
        'options' => 'personal,family',
        'required' => false,
        'help' => '',
      ),
      15 => 
      array (
        'name' => 'family_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'upload_method',
        'type' => 'select',
        'default' => 'stream',
        'options' => 'stream,rapid,old',
        'required' => false,
        'help' => '',
      ),
      17 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1<=thread<=32',
      ),
      18 => 
      array (
        'name' => 'family_transfer',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      19 => 
      array (
        'name' => 'rapid_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      20 => 
      array (
        'name' => 'no_use_ocr',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      21 => 
      array (
        'name' => 'generate_torrent',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Generate torrent file with CAS extension after upload',
      ),
    ),
  ),
  'Alias' => 
  array (
    'slug' => 'alias',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => true,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => true,
      'link_cache_mode' => -1,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'paths',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'read_conflict_policy',
        'type' => 'select',
        'default' => 'first',
        'options' => 'first,random,all',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'write_conflict_policy',
        'type' => 'select',
        'default' => 'disabled',
        'options' => 'disabled,first,deterministic,deterministic_or_all,all,all_strict',
        'required' => false,
        'help' => 'How the driver handles identical backend paths when renaming, removing, or making directories.',
      ),
      3 => 
      array (
        'name' => 'put_conflict_policy',
        'type' => 'select',
        'default' => 'disabled',
        'options' => 'disabled,first,deterministic,deterministic_or_all,all,all_strict,random,quota,quota_strict',
        'required' => false,
        'help' => 'How the driver handles identical backend paths when uploading, copying, moving, or decompressing.',
      ),
      4 => 
      array (
        'name' => 'file_consistency_check',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'download_concurrency',
        'type' => 'number',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => 'Need to enable proxy',
      ),
      6 => 
      array (
        'name' => 'download_part_size',
        'type' => 'number',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => 'Need to enable proxy. Unit: KB',
      ),
      7 => 
      array (
        'name' => 'provider_pass_through',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'details_pass_through',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'AliDoc' => 
  array (
    'slug' => 'alidoc',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '钉钉文档网页 Cookie',
      ),
    ),
  ),
  'AList V3' => 
  array (
    'slug' => 'alist_v3',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => true,
      'link_cache_mode' => -1,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'meta_password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'pass_ip_to_upsteam',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'pass_ua_to_upsteam',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'forward_archive_requests',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Aliyundrive' => 
  array (
    'slug' => 'aliyundrive',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => 'root',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => '',
        'options' => 'name,size,updated_at,created_at',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => '',
        'options' => 'ASC,DESC',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'rapid_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'internal_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'AliyundriveOpen' => 
  array (
    'slug' => 'aliyundrive_open',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => 'root',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'drive_type',
        'type' => 'select',
        'default' => 'resource',
        'options' => 'default,resource,backup',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => '',
        'options' => 'name,size,updated_at,created_at',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => '',
        'options' => 'ASC,DESC',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'alipan_type',
        'type' => 'select',
        'default' => 'default',
        'options' => 'default,alipanTV',
        'required' => true,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/alicloud/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Keep it empty if you don\'t have one',
      ),
      9 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Keep it empty if you don\'t have one',
      ),
      10 => 
      array (
        'name' => 'remove_way',
        'type' => 'select',
        'default' => '',
        'options' => 'trash,delete',
        'required' => true,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'rapid_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'If you enable this option, the file will be uploaded to the server first, so the progress will be incorrect',
      ),
      12 => 
      array (
        'name' => 'internal_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'If you are using Aliyun ECS is located in Beijing, you can turn it on to boost the upload speed',
      ),
      13 => 
      array (
        'name' => 'livp_download_format',
        'type' => 'select',
        'default' => 'jpeg',
        'options' => 'jpeg,mov',
        'required' => false,
        'help' => '',
      ),
      14 => 
      array (
        'name' => 'callback_concurrency',
        'type' => 'number',
        'default' => '1',
        'options' => '',
        'required' => false,
        'help' => 'Maximum active proxied downloads shared by Aliyun user',
      ),
    ),
  ),
  'AliyundriveShare' => 
  array (
    'slug' => 'aliyundrive_share',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => 'root',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'share_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'share_pwd',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => '',
        'options' => 'name,size,updated_at,created_at',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => '',
        'options' => 'ASC,DESC',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'AutoIndex' => 
  array (
    'slug' => 'autoindex',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'item_xpath',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'name_xpath',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'modified_xpath',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'size_xpath',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'ignore_file_names',
        'type' => 'text',
        'default' => '.
..
Parent Directory
Up',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'modified_time_format',
        'type' => 'string',
        'default' => '02-Jan-2006 15:04',
        'options' => '',
        'required' => false,
        'help' => 'Must be based on the time point Mon Jan 2 15:04:05 -0700 MST 2006',
      ),
    ),
  ),
  'Azure Blob Storage' => 
  array (
    'slug' => 'azure_blob',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'endpoint',
        'type' => 'string',
        'default' => 'https://<accountname>.blob.core.windows.net/',
        'options' => '',
        'required' => true,
        'help' => 'e.g. https://accountname.blob.core.windows.net/. The full endpoint URL for Azure Storage, including the unique storage account name (3 ~ 24 numbers and lowercase letters only).',
      ),
      2 => 
      array (
        'name' => 'access_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'The access key for Azure Storage, used for authentication. https://learn.microsoft.com/azure/storage/common/storage-account-keys-manage',
      ),
      3 => 
      array (
        'name' => 'container_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'The name of the container in Azure Storage (created in the Azure portal). https://learn.microsoft.com/azure/storage/blobs/blob-containers-portal',
      ),
      4 => 
      array (
        'name' => 'sign_url_expire',
        'type' => 'number',
        'default' => '4',
        'options' => '',
        'required' => false,
        'help' => 'The expiration time for SAS URLs, in hours.',
      ),
    ),
  ),
  'BaiduNetdisk' => 
  array (
    'slug' => 'baidu_netdisk',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => true,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,time,size',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'download_api',
        'type' => 'select',
        'default' => 'official',
        'options' => 'official,crack,crack_video',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/baiduyun/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'custom_crack_ua',
        'type' => 'string',
        'default' => 'netdisk',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1<=thread<=32',
      ),
      11 => 
      array (
        'name' => 'upload_timeout',
        'type' => 'number',
        'default' => '60',
        'options' => '',
        'required' => false,
        'help' => 'per-slice upload timeout in seconds',
      ),
      12 => 
      array (
        'name' => 'upload_api',
        'type' => 'string',
        'default' => 'https://d.pcs.baidu.com',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'use_dynamic_upload_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'dynamically get upload api domain, when enabled, the \'Upload API\' setting will be used as a fallback if failed to get',
      ),
      14 => 
      array (
        'name' => 'custom_upload_part_size',
        'type' => 'number',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '0 for auto',
      ),
      15 => 
      array (
        'name' => 'low_bandwith_upload_mode',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'only_list_video_file',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'BaiduPhoto' => 
  array (
    'slug' => 'baidu_photo',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
      'link_cache_mode' => 2,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'show_type',
        'type' => 'select',
        'default' => 'root',
        'options' => 'root,root_only_album,root_only_file',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'album_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'delete_origin',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1<=thread<=32',
      ),
    ),
  ),
  'Bunny Storage' => 
  array (
    'slug' => 'bunny_storage',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'storage_zone_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'access_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'endpoint',
        'type' => 'string',
        'default' => 'storage.bunnycdn.com',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'cdn_base_url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'cdn_token_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'cdn_token_method',
        'type' => 'select',
        'default' => 'sha256',
        'options' => 'sha256,hmac_sha256',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'cdn_token_include_ip',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'sign_url_expire',
        'type' => 'number',
        'default' => '4',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'placeholder',
        'type' => 'string',
        'default' => '.openlist',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'ChaoXingGroupDrive' => 
  array (
    'slug' => 'chaoxing',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '-1',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'user_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'bbsid',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Chunk' => 
  array (
    'slug' => 'chunk',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => true,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'remote_path',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'part_size',
        'type' => 'number',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'bytes',
      ),
      2 => 
      array (
        'name' => 'chunk_large_file_only',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'chunk only if file size > part_size',
      ),
      3 => 
      array (
        'name' => 'chunk_prefix',
        'type' => 'string',
        'default' => '[openlist_chunk]',
        'options' => '',
        'required' => false,
        'help' => 'the prefix of chunk folder',
      ),
      4 => 
      array (
        'name' => 'custom_ext',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'store_hash',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'num_list_workers',
        'type' => 'number',
        'default' => '5',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'thumbnail',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => true,
        'help' => 'enable thumbnail which pre-generated under .thumbnails folder',
      ),
      8 => 
      array (
        'name' => 'show_hidden',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'show hidden directories and files',
      ),
    ),
  ),
  'cloudflare_imgbed' => 
  array (
    'slug' => 'cloudflare_imgbed',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Backend API address of the image hosting service, e.g., https://img.example.com',
      ),
      2 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Authentication Token',
      ),
      3 => 
      array (
        'name' => 'smallChannelName',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Channel name for regular files (typically <20MB)',
      ),
      4 => 
      array (
        'name' => 'largeChannelName',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Channel name for large files',
      ),
      5 => 
      array (
        'name' => 'largeChannelType',
        'type' => 'select',
        'default' => '',
        'options' => ',huggingface,telegram,cfr2,s3,discord',
        'required' => false,
        'help' => 'Large File Channel Type: Hugging Face (Direct Upload)、telegram/cfr2/s3/discord(Multipart Upload)',
      ),
      6 => 
      array (
        'name' => 'uploadThread',
        'type' => 'number',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => 'Concurrent thread count for HuggingFace chunked direct upload',
      ),
    ),
  ),
  'Cloudreve' => 
  array (
    'slug' => 'cloudreve',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'custom_ua',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'enable_thumb_and_folder_size',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Cloudreve V4' => 
  array (
    'slug' => 'cloudreve_v4',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => 'cloudreve://my',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'custom_ua',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'enable_folder_size',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'enable_thumb',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'enable_version_upload',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'hide_uploading',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,size,updated_at,created_at',
        'required' => true,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'CNB Releases' => 
  array (
    'slug' => 'cnb_releases',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'repo',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'use_tag_name',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Use tag name instead of release name',
      ),
      4 => 
      array (
        'name' => 'default_branch',
        'type' => 'string',
        'default' => 'main',
        'options' => '',
        'required' => false,
        'help' => 'Default branch for new releases',
      ),
    ),
  ),
  'Crypt' => 
  array (
    'slug' => 'crypt',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => true,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'filename_encryption',
        'type' => 'select',
        'default' => 'off',
        'options' => 'off,standard,obfuscate',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'directory_name_encryption',
        'type' => 'select',
        'default' => 'false',
        'options' => 'false,true',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'remote_path',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'This is where the encrypted data stores',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'the main password',
      ),
      4 => 
      array (
        'name' => 'salt',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'If you don\'t know what is salt, treat it as a second password. Optional but recommended',
      ),
      5 => 
      array (
        'name' => 'encrypted_suffix',
        'type' => 'string',
        'default' => '.bin',
        'options' => '',
        'required' => true,
        'help' => 'for advanced user only! encrypted files will have this suffix',
      ),
      6 => 
      array (
        'name' => 'filename_encoding',
        'type' => 'select',
        'default' => 'base64',
        'options' => 'base64,base32,base32768',
        'required' => true,
        'help' => 'for advanced user only!',
      ),
      7 => 
      array (
        'name' => 'thumbnail',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => true,
        'help' => 'enable thumbnail which pre-generated under .thumbnails folder',
      ),
      8 => 
      array (
        'name' => 'show_hidden',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'show hidden directories and files',
      ),
    ),
  ),
  'CtFile' => 
  array (
    'slug' => 'ctfile',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'session',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'OpenAPI session token from 开放接口登录密钥管理',
      ),
      1 => 
      array (
        'name' => 'cloud_type',
        'type' => 'select',
        'default' => 'public',
        'options' => 'public,private',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'base_url',
        'type' => 'string',
        'default' => 'https://rest.ctfile.com/v1',
        'options' => '',
        'required' => false,
        'help' => 'API base URL',
      ),
      3 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,size,time',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'user_agent',
        'type' => 'string',
        'default' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Degoo' => 
  array (
    'slug' => 'degoo',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Your Degoo account email',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Your Degoo account password',
      ),
      3 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Refresh token for automatic token renewal, obtained automatically',
      ),
      4 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Access token for Degoo API, obtained automatically',
      ),
    ),
  ),
  'Doubao' => 
  array (
    'slug' => 'doubao',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'download_api',
        'type' => 'select',
        'default' => 'get_file_url',
        'options' => 'get_file_url,get_download_info',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'limit_rate',
        'type' => 'float',
        'default' => '2',
        'options' => '',
        'required' => false,
        'help' => 'limit all api request rate ([limit]r/1s)',
      ),
    ),
  ),
  'DoubaoNew' => 
  array (
    'slug' => 'doubao_new',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => true,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Web Cookie',
      ),
      2 => 
      array (
        'name' => 'app_id',
        'type' => 'string',
        'default' => '497858',
        'options' => '',
        'required' => true,
        'help' => 'Doubao App ID',
      ),
      3 => 
      array (
        'name' => 'dpop_key_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'DPoP Key Secret for generating DPoP token',
      ),
      4 => 
      array (
        'name' => 'auth_client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Doubao Biz Auth Client ID',
      ),
      5 => 
      array (
        'name' => 'auth_client_type',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Doubao Biz Auth Client Type',
      ),
      6 => 
      array (
        'name' => 'auth_scope',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Doubao Biz Auth Scope',
      ),
      7 => 
      array (
        'name' => 'auth_sdk_source',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Doubao Biz Auth SDK Source',
      ),
      8 => 
      array (
        'name' => 'auth_sdk_version',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Doubao Biz Auth SDK Version',
      ),
      9 => 
      array (
        'name' => 'share_link',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Whether to use share link for download',
      ),
      10 => 
      array (
        'name' => 'ignore_jwt_check',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Whether to ignore JWT check to prevent time issue',
      ),
    ),
  ),
  'DoubaoShare' => 
  array (
    'slug' => 'doubao_share',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'share_ids',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'Dropbox' => 
  array (
    'slug' => 'dropbox',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/dropboxs/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Keep it empty if you don\'t have one',
      ),
      4 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Keep it empty if you don\'t have one',
      ),
      5 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'RootNamespaceId',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Emby' => 
  array (
    'slug' => 'emby',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '1',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'api_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'user_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'link_method',
        'type' => 'select',
        'default' => 'stream',
        'options' => 'stream,download',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'FebBox' => 
  array (
    'slug' => 'febbox',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
      'link_cache_mode' => 1,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'sort_rule',
        'type' => 'select',
        'default' => 'name_asc',
        'options' => 'size_asc,size_desc,name_asc,name_desc,update_asc,update_desc,ext_asc,ext_desc',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'page_size',
        'type' => 'number',
        'default' => '100',
        'options' => '',
        'required' => true,
        'help' => 'list api per page size of FebBox driver',
      ),
      5 => 
      array (
        'name' => 'user_ip',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'user ip address for download link which can speed up the download',
      ),
    ),
  ),
  'FTP' => 
  array (
    'slug' => 'ftp',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'encoding',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'cwd_list',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'enter directory before listing',
      ),
      5 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'GitHub API' => 
  array (
    'slug' => 'github',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'owner',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'repo',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'ref',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'A branch, a tag or a commit SHA, main branch by default.',
      ),
      5 => 
      array (
        'name' => 'accurate_modified_time',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Best-effort accurate modified time for small directory listings. Default disabled. Adds one GitHub GraphQL request and falls back to legacy zero-time values on failure.',
      ),
      6 => 
      array (
        'name' => 'gh_proxy',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'GitHub proxy, e.g. https://ghproxy.net/raw.githubusercontent.com or https://gh-proxy.com/raw.githubusercontent.com',
      ),
      7 => 
      array (
        'name' => 'gpg_private_key',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'gpg_key_passphrase',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'committer_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'committer_email',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'author_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'author_email',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'mkdir_commit_message',
        'type' => 'text',
        'default' => '{{.UserName}} mkdir {{.ObjPath}}',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      14 => 
      array (
        'name' => 'delete_commit_message',
        'type' => 'text',
        'default' => '{{.UserName}} remove {{.ObjPath}}',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      15 => 
      array (
        'name' => 'put_commit_message',
        'type' => 'text',
        'default' => '{{.UserName}} upload {{.ObjPath}}',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'rename_commit_message',
        'type' => 'text',
        'default' => '{{.UserName}} rename {{.ObjPath}} to {{.TargetName}}',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      17 => 
      array (
        'name' => 'copy_commit_message',
        'type' => 'text',
        'default' => '{{.UserName}} copy {{.ObjPath}} to {{.TargetPath}}',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      18 => 
      array (
        'name' => 'move_commit_message',
        'type' => 'text',
        'default' => '{{.UserName}} move {{.ObjPath}} to {{.TargetPath}}',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'GitHub Releases' => 
  array (
    'slug' => 'github_releases',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'repo_structure',
        'type' => 'text',
        'default' => 'OpenListTeam/OpenList',
        'options' => '',
        'required' => true,
        'help' => 'structure:[path:]org/repo',
      ),
      2 => 
      array (
        'name' => 'show_readme',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'show README、LICENSE file',
      ),
      3 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'GitHub token, if you want to access private repositories or increase the rate limit',
      ),
      4 => 
      array (
        'name' => 'show_source_code',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'show Source code (zip/tar.gz)',
      ),
      5 => 
      array (
        'name' => 'show_all_version',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'show all versions',
      ),
      6 => 
      array (
        'name' => 'per_page',
        'type' => 'number',
        'default' => '30',
        'options' => '',
        'required' => false,
        'help' => 'releases per page (max 100), only works when show all versions',
      ),
      7 => 
      array (
        'name' => 'max_page',
        'type' => 'number',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => 'max pages to fetch (0 = unlimited), only works when show all versions',
      ),
      8 => 
      array (
        'name' => 'gh_proxy',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'GitHub proxy, e.g. https://ghproxy.net/https://github.com or https://gh-proxy.com/https://github.com',
      ),
    ),
  ),
  'GoogleDrive' => 
  array (
    'slug' => 'google_drive',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => 'root',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_by',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'such as: folder,name,modifiedTime',
      ),
      3 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => '',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/googleui/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'chunk_size',
        'type' => 'number',
        'default' => '5',
        'options' => '',
        'required' => false,
        'help' => 'chunk size while uploading (unit: MB)',
      ),
      9 => 
      array (
        'name' => 'disable_disk_usage',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'GooglePhoto' => 
  array (
    'slug' => 'google_photo',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => 'root',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '202264815644.apps.googleusercontent.com',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => 'X4Z3ca8xfWDb1Voo-F9a7ZxJ',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'show_archive',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'GuangYaPan' => 
  array (
    'slug' => 'guangyapan',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_path',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Full path in GuangYaPan cloud drive',
      ),
      1 => 
      array (
        'name' => 'phone_number',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Phone number for SMS login, e.g. +86 13800000000',
      ),
      2 => 
      array (
        'name' => 'captcha_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Captcha token required by /v1/auth/verification',
      ),
      3 => 
      array (
        'name' => 'send_code',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Set true and save to send SMS code, it auto-resets to false after sending',
      ),
      4 => 
      array (
        'name' => 'verify_code',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'SMS verification code used with phone_number; fill then save to finish login',
      ),
      5 => 
      array (
        'name' => 'verification_id',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Auto-generated after sending SMS code; do not edit manually',
      ),
      6 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Bearer access token (optional if refresh_token is provided)',
      ),
      7 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Refresh token for auto-login/auto-refresh',
      ),
      8 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Client ID for GuangYaPan API, must be provided',
      ),
      9 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Optional custom device id (32 hex chars), auto-generated when empty',
      ),
      10 => 
      array (
        'name' => 'device_sign',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Optional custom X-Device-Sign header (generated from device_id when empty)',
      ),
      11 => 
      array (
        'name' => 'page_size',
        'type' => 'number',
        'default' => '100',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'order_by',
        'type' => 'number',
        'default' => '3',
        'options' => '0,1,2,3,4',
        'required' => false,
        'help' => 'Sort field used by the file list',
      ),
      13 => 
      array (
        'name' => 'sort_type',
        'type' => 'number',
        'default' => '1',
        'options' => '0,1',
        'required' => false,
        'help' => 'Sort direction used by the file list',
      ),
    ),
  ),
  'HalalCloud' => 
  array (
    'slug' => 'halalcloud',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is refresh_token,this is required',
      ),
      2 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1 <= thread <= 32',
      ),
      3 => 
      array (
        'name' => 'app_id',
        'type' => 'string',
        'default' => 'openlist/10001',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'app_version',
        'type' => 'string',
        'default' => '1.0.0',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'app_secret',
        'type' => 'string',
        'default' => 'bR4SJwOkvnG5WvVJ',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'HalalCloudOpen' => 
  array (
    'slug' => 'halalcloud_open',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'If using a personal API approach, the RefreshToken is not required.',
      ),
      2 => 
      array (
        'name' => 'upload_thread',
        'type' => 'number',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1 <= thread <= 32',
      ),
      3 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'host',
        'type' => 'string',
        'default' => 'openapi.2dland.cn',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'timeout',
        'type' => 'number',
        'default' => '60',
        'options' => '',
        'required' => false,
        'help' => 'timeout in seconds',
      ),
    ),
  ),
  'ILanZou' => 
  array (
    'slug' => 'ilanzou',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'ip',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'IPFS API' => 
  array (
    'slug' => 'ipfs_api',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'mode',
        'type' => 'select',
        'default' => '',
        'options' => 'ipfs,ipns,mfs',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'endpoint',
        'type' => 'string',
        'default' => 'http://127.0.0.1:5001',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'gateway',
        'type' => 'string',
        'default' => 'http://127.0.0.1:8080',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'KodBox' => 
  array (
    'slug' => 'kodbox',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Lanzou' => 
  array (
    'slug' => 'lanzou',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '-1',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'type',
        'type' => 'select',
        'default' => 'cookie',
        'options' => 'account,cookie,url',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'account',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'about 15 days valid, ignore if shareUrl is used',
      ),
      4 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'share_password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'baseUrl',
        'type' => 'string',
        'default' => 'https://pc.woozooo.com',
        'options' => '',
        'required' => true,
        'help' => 'basic URL for file operation',
      ),
      7 => 
      array (
        'name' => 'shareUrl',
        'type' => 'string',
        'default' => 'https://pan.lanzoui.com',
        'options' => '',
        'required' => true,
        'help' => 'used to get the sharing page',
      ),
      8 => 
      array (
        'name' => 'user_agent',
        'type' => 'string',
        'default' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.39 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.39',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'repair_file_info',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'To use webdav, you need to enable it',
      ),
    ),
  ),
  'LenovoNasShare' => 
  array (
    'slug' => 'lenovonas_share',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'share_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'The part after the last / in the shared link',
      ),
      2 => 
      array (
        'name' => 'share_pwd',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'The password of the shared link',
      ),
      3 => 
      array (
        'name' => 'host',
        'type' => 'string',
        'default' => 'https://siot-share.lenovo.com.cn',
        'options' => '',
        'required' => true,
        'help' => 'You can change it to your local area network',
      ),
      4 => 
      array (
        'name' => 'show_root_folder',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Local' => 
  array (
    'slug' => 'local',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => true,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'directory_size',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'This might impact host performance',
      ),
      2 => 
      array (
        'name' => 'thumbnail',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'enable thumbnail',
      ),
      3 => 
      array (
        'name' => 'pdf_thumbnail',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Generate PDF first-page thumbnails with Quick Look on macOS',
      ),
      4 => 
      array (
        'name' => 'thumb_cache_folder',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'thumb_concurrency',
        'type' => 'string',
        'default' => '16',
        'options' => '',
        'required' => false,
        'help' => 'Number of concurrent thumbnail generation goroutines. This controls how many thumbnails can be generated in parallel.',
      ),
      6 => 
      array (
        'name' => 'video_thumb_pos',
        'type' => 'string',
        'default' => '20%',
        'options' => '',
        'required' => false,
        'help' => 'The position of the video thumbnail. If the value is a number (integer ot floating point), it represents the time in seconds. If the value ends with \'%\', it represents the percentage of the video duration.',
      ),
      7 => 
      array (
        'name' => 'show_hidden',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'show hidden directories and files',
      ),
      8 => 
      array (
        'name' => 'mkdir_perm',
        'type' => 'string',
        'default' => '777',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'recycle_bin_path',
        'type' => 'string',
        'default' => 'delete permanently',
        'options' => '',
        'required' => false,
        'help' => 'path to recycle bin, delete permanently if empty or keep \'delete permanently\'',
      ),
    ),
  ),
  'MediaFire' => 
  array (
    'slug' => 'mediafire',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'session_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Optional for MediaFire API, can be auto-acquired from cookie',
      ),
      2 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Required for MediaFire API authentication',
      ),
      3 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,time,size',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'chunk_size',
        'type' => 'number',
        'default' => '100',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'upload_threads',
        'type' => 'number',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => 'concurrent upload threads',
      ),
      7 => 
      array (
        'name' => 'limit_rate',
        'type' => 'float',
        'default' => '2',
        'options' => '',
        'required' => false,
        'help' => 'limit all api request rate ([limit]r/1s)',
      ),
    ),
  ),
  'MediaTrack' => 
  array (
    'slug' => 'mediatrack',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'project_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'title',
        'options' => 'updated_at,title,size',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_desc',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Mega_nz' => 
  array (
    'slug' => 'mega',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'email',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'two_fa_code',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '2FA 6-digit code, filling in the 2FA code alone will not support reloading driver',
      ),
      3 => 
      array (
        'name' => 'two_fa_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '2FA secret',
      ),
      4 => 
      array (
        'name' => 'move_to_trash',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'move to trash when deleting files',
      ),
    ),
  ),
  'Misskey' => 
  array (
    'slug' => 'misskey',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'endpoint',
        'type' => 'string',
        'default' => 'https://misskey.io',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'MoPan' => 
  array (
    'slug' => 'mopan',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'phone',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'sms_code',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'input \'send\' send sms ',
      ),
      3 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'cloud_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'filename',
        'options' => 'filename,filesize,lastOpTime',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'device_info',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '3',
        'options' => '',
        'required' => false,
        'help' => '1<=thread<=32',
      ),
    ),
  ),
  'NeteaseMusic' => 
  array (
    'slug' => 'netease_music',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'cookie',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'song_limit',
        'type' => 'number',
        'default' => '200',
        'options' => '',
        'required' => false,
        'help' => 'only get 200 songs by default',
      ),
    ),
  ),
  'Onedrive' => 
  array (
    'slug' => 'onedrive',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'region',
        'type' => 'select',
        'default' => 'global',
        'options' => 'global,cn,us,de',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'is_sharepoint',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/onedrive/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'redirect_uri',
        'type' => 'string',
        'default' => 'https://api.oplist.org/onedrive/callback',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'site_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'chunk_size',
        'type' => 'number',
        'default' => '5',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'custom_host',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Custom host for onedrive download link',
      ),
      12 => 
      array (
        'name' => 'disable_disk_usage',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'enable_direct_upload',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Enable direct upload from client to OneDrive',
      ),
    ),
  ),
  'OnedriveAPP' => 
  array (
    'slug' => 'onedrive_app',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'region',
        'type' => 'select',
        'default' => 'global',
        'options' => 'global,cn,us,de',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'tenant_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'email',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'is_sharepoint',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Mount a SharePoint site\'s default document library instead of a user\'s OneDrive',
      ),
      7 => 
      array (
        'name' => 'site_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'One of: <host>,<siteGuid>,<webGuid>; <host>:/sites/<name>; or a full site URL. Point it at the site that owns the library — a bare host resolves to the empty root-site library',
      ),
      8 => 
      array (
        'name' => 'chunk_size',
        'type' => 'number',
        'default' => '5',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'custom_host',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Custom host for onedrive download link',
      ),
      10 => 
      array (
        'name' => 'disable_disk_usage',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'enable_direct_upload',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Enable direct upload from client to OneDrive',
      ),
    ),
  ),
  'Onedrive Sharelink' => 
  array (
    'slug' => 'onedrive_sharelink',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'disable_disk_usage',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'enable_direct_upload',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Allow uploading directly to OneDrive without going through OpenList',
      ),
    ),
  ),
  'OpenList' => 
  array (
    'slug' => 'openlist',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => true,
      'link_cache_mode' => -1,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'meta_password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'pass_ip_to_upsteam',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'pass_ua_to_upsteam',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'forward_archive_requests',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'pass_refresh_flag_to_upsteam',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'OpenListShare' => 
  array (
    'slug' => 'openlist_share',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'sid',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'pwd',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'forward_archive_requests',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'PikPak' => 
  array (
    'slug' => 'pikpak',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'platform',
        'type' => 'select',
        'default' => 'web',
        'options' => 'android,web,pc',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'captcha_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'disable_media_link',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'skip_verification',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'ignore the human verification URL returned by the captcha API instead of failing; enabling this may trigger PikPak risk control',
      ),
    ),
  ),
  'PikPakShare' => 
  array (
    'slug' => 'pikpak_share',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'share_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'share_pwd',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'platform',
        'type' => 'select',
        'default' => 'web',
        'options' => 'android,web,pc',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'use_transcoding_address',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'ProtonDrive' => 
  array (
    'slug' => 'proton_drive',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => 'root',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'email',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'two_fa_code',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'chunk_size',
        'type' => 'number',
        'default' => '100',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'use_reusable_login',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'Use reusable login credentials instead of username/password',
      ),
    ),
  ),
  'QuarkOpen' => 
  array (
    'slug' => 'quark_open',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'none',
        'options' => 'none,file_type,file_name,updated_at,created_at',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/quarkyun/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'app_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Keep it empty if you don\'t have one',
      ),
      8 => 
      array (
        'name' => 'sign_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'Keep it empty if you don\'t have one',
      ),
    ),
  ),
  'Quark' => 
  array (
    'slug' => 'quark_uc',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'none',
        'options' => 'none,file_type,file_name,updated_at',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'use_transcoding_address',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => true,
        'help' => 'You can watch the transcoded video and support 302 redirection',
      ),
      5 => 
      array (
        'name' => 'only_list_video_file',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'QuarkTV' => 
  array (
    'slug' => 'quark_uc_tv',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'updated_at',
        'options' => 'file_name,updated_at',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'desc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'query_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'don\'t edit\'',
      ),
      6 => 
      array (
        'name' => 'link_method',
        'type' => 'select',
        'default' => 'download',
        'options' => 'download,streaming',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'S3' => 
  array (
    'slug' => 's3',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'bucket',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'endpoint',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'region',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'access_key_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'secret_access_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'session_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'custom_host',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      8 => 
      array (
        'name' => 'enable_custom_host_presign',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'sign_url_expire',
        'type' => 'number',
        'default' => '4',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'placeholder',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'force_path_style',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'list_object_version',
        'type' => 'select',
        'default' => 'v1',
        'options' => 'v1,v2',
        'required' => false,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'remove_bucket',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Remove bucket name from path when using custom host.',
      ),
      14 => 
      array (
        'name' => 'add_filename_to_disposition',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Add filename to Content-Disposition header.',
      ),
      15 => 
      array (
        'name' => 'enable_direct_upload',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'direct_upload_host',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      17 => 
      array (
        'name' => 'user_agent',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Custom User-Agent for S3 requests.',
      ),
    ),
  ),
  'Seafile' => 
  array (
    'slug' => 'seafile',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'repoId',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'repoPwd',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'SFTP' => 
  array (
    'slug' => 'sftp',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'private_key',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'passphrase',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'ignore_symlink_error',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'SMB' => 
  array (
    'slug' => 'smb',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => true,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '.',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'share_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'Strm' => 
  array (
    'slug' => 'strm',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => true,
      'no_upload' => true,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'paths',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'siteUrl',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'The prefix URL of the strm file',
      ),
      2 => 
      array (
        'name' => 'PathPrefix',
        'type' => 'text',
        'default' => '/d',
        'options' => '',
        'required' => false,
        'help' => 'Path prefix',
      ),
      3 => 
      array (
        'name' => 'downloadFileTypes',
        'type' => 'text',
        'default' => 'ass,srt,vtt,sub,strm',
        'options' => '',
        'required' => false,
        'help' => 'Files need to download with strm (usally subtitles)',
      ),
      4 => 
      array (
        'name' => 'filterFileTypes',
        'type' => 'text',
        'default' => 'mp4,mkv,flv,avi,wmv,ts,rmvb,webm,mp3,flac,aac,wav,ogg,m4a,wma,alac',
        'options' => '',
        'required' => false,
        'help' => 'Supports suffix name of strm file',
      ),
      5 => 
      array (
        'name' => 'minFileSize',
        'type' => 'number',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => 'Filter out files smaller than this size (unit: MB, 0 to disable)',
      ),
      6 => 
      array (
        'name' => 'encodePath',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => true,
        'help' => 'encode the path in the strm file',
      ),
      7 => 
      array (
        'name' => 'withoutUrl',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'strm file content without URL prefix',
      ),
      8 => 
      array (
        'name' => 'withSign',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      9 => 
      array (
        'name' => 'SaveStrmToLocal',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'save strm file locally',
      ),
      10 => 
      array (
        'name' => 'SaveStrmLocalPath',
        'type' => 'text',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'save strm file local path',
      ),
      11 => 
      array (
        'name' => 'SaveLocalMode',
        'type' => 'select',
        'default' => 'insert',
        'options' => 'insert,update,sync',
        'required' => false,
        'help' => 'save strm file locally mode',
      ),
    ),
  ),
  'Teambition' => 
  array (
    'slug' => 'teambition',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'region',
        'type' => 'select',
        'default' => '',
        'options' => 'china,international',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'project_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'fileName',
        'options' => 'fileName,fileSize,updated,created',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'Asc',
        'options' => 'Asc,Desc',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'use_s3_upload_method',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Teldrive' => 
  array (
    'slug' => 'teldrive',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'url',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'access_token=xxx',
      ),
      3 => 
      array (
        'name' => 'use_share_link',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Create share link when getting link to support 302. If disabled, you need to enable web proxy.',
      ),
      4 => 
      array (
        'name' => 'chunk_size',
        'type' => 'number',
        'default' => '10',
        'options' => '',
        'required' => false,
        'help' => 'Chunk size in MiB',
      ),
      5 => 
      array (
        'name' => 'random_chunk_name',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => 'Random chunk name',
      ),
      6 => 
      array (
        'name' => 'upload_concurrency',
        'type' => 'number',
        'default' => '4',
        'options' => '',
        'required' => false,
        'help' => 'Concurrency upload requests',
      ),
    ),
  ),
  'Template' => 
  array (
    'slug' => 'template',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => 'root, / or other',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'field',
        'type' => 'select',
        'default' => 'a',
        'options' => 'a,b,c',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'Terabox' => 
  array (
    'slug' => 'terabox',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'download_api',
        'type' => 'select',
        'default' => 'official',
        'options' => 'official,crack',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,time,size',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Thunder' => 
  array (
    'slug' => 'thunder',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'login_type',
        'type' => 'select',
        'default' => 'user',
        'options' => 'user,refresh_token',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'sign_type',
        'type' => 'select',
        'default' => 'algorithms',
        'options' => 'algorithms,captcha_sign',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is user,this is required',
      ),
      4 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is user,this is required',
      ),
      5 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is refresh_token,this is required',
      ),
      6 => 
      array (
        'name' => 'algorithms',
        'type' => 'string',
        'default' => '9uJNVj/wLmdwKrJaVj/omlQ,Oz64Lp0GigmChHMf/6TNfxx7O9PyopcczMsnf,Eb+L7Ce+Ej48u,jKY0,ASr0zCl6v8W4aidjPK5KHd1Lq3t+vBFf41dqv5+fnOd,wQlozdg6r1qxh0eRmt3QgNXOvSZO6q/GXK,gmirk+ciAvIgA/cxUUCema47jr/YToixTT+Q6O,5IiCoM9B1/788ntB,P07JH0h6qoM6TSUAK2aL9T5s2QBVeY9JWvalf,+oK0AN',
        'options' => '',
        'required' => true,
        'help' => 'sign type is algorithms,this is required',
      ),
      7 => 
      array (
        'name' => 'captcha_sign',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'sign type is captcha_sign,this is required',
      ),
      8 => 
      array (
        'name' => 'timestamp',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'sign type is captcha_sign,this is required',
      ),
      9 => 
      array (
        'name' => 'captcha_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'credit_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'credit key,used for login',
      ),
      11 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => 'Xp6vsxz_7IYVw2BB',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => 'Xp6vsy4tN9toTVdMSpomVdXpRmES',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      14 => 
      array (
        'name' => 'client_version',
        'type' => 'string',
        'default' => '8.31.0.9726',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      15 => 
      array (
        'name' => 'package_name',
        'type' => 'string',
        'default' => 'com.xunlei.downloadprovider',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'user_agent',
        'type' => 'string',
        'default' => 'ANDROID-com.xunlei.downloadprovider/8.31.0.9726 netWorkType/5G appid/40 deviceName/Xiaomi_M2004j7ac deviceModel/M2004J7AC OSVersion/12 protocolVersion/301 platformVersion/10 sdkVersion/512000 Oauth2Client/0.9 (Linux 4_14_186-perf-gddfs8vbb238b) (JAVA 0)',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      17 => 
      array (
        'name' => 'download_user_agent',
        'type' => 'string',
        'default' => 'Dalvik/2.1.0 (Linux; U; Android 12; M2004J7AC Build/SP1A.210812.016)',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      18 => 
      array (
        'name' => 'use_video_url',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      19 => 
      array (
        'name' => 'space',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'device id for remote device',
      ),
    ),
  ),
  'ThunderBrowser' => 
  array (
    'slug' => 'thunder_browser',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'login_type',
        'type' => 'select',
        'default' => 'user',
        'options' => 'user,refresh_token',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'sign_type',
        'type' => 'select',
        'default' => 'algorithms',
        'options' => 'algorithms,captcha_sign',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is user,this is required',
      ),
      4 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is user,this is required',
      ),
      5 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is refresh_token,this is required',
      ),
      6 => 
      array (
        'name' => 'safe_password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'super safe password',
      ),
      7 => 
      array (
        'name' => 'algorithms',
        'type' => 'string',
        'default' => 'Cw4kArmKJ/aOiFTxnQ0ES+D4mbbrIUsFn,HIGg0Qfbpm5ThZ/RJfjoao4YwgT9/M,u/PUD,OlAm8tPkOF1qO5bXxRN2iFttuDldrg,FFIiM6sFhWhU7tIMVUKOF7CUv/KzgwwV8FE,yN,4m5mglrIHksI6wYdq,LXEfS7,T+p+C+F2yjgsUtiXWU/cMNYEtJI4pq7GofW,14BrGIEMXkbvFvZ49nDUfVCRcHYFOJ1BP1Y,kWIH3Row,RAmRTKNCjucPWC',
        'options' => '',
        'required' => true,
        'help' => 'sign type is algorithms,this is required',
      ),
      8 => 
      array (
        'name' => 'captcha_sign',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'sign type is captcha_sign,this is required',
      ),
      9 => 
      array (
        'name' => 'timestamp',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'sign type is captcha_sign,this is required',
      ),
      10 => 
      array (
        'name' => 'captcha_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'credit_key',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'credit key,used for login',
      ),
      12 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => 'ZUBzD9J_XPXfn7f7',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      14 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => 'yESVmHecEe6F0aou69vl-g',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      15 => 
      array (
        'name' => 'client_version',
        'type' => 'string',
        'default' => '1.40.0.7208',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'package_name',
        'type' => 'string',
        'default' => 'com.xunlei.browser',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      17 => 
      array (
        'name' => 'user_agent',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      18 => 
      array (
        'name' => 'download_user_agent',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      19 => 
      array (
        'name' => 'use_video_url',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      20 => 
      array (
        'name' => 'use_fluent_play',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'use fluent play for offline download,only magnet links supported',
      ),
      21 => 
      array (
        'name' => 'remove_way',
        'type' => 'select',
        'default' => '',
        'options' => 'trash,delete',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'ThunderX' => 
  array (
    'slug' => 'thunderx',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'login_type',
        'type' => 'select',
        'default' => 'user',
        'options' => 'user,refresh_token',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'sign_type',
        'type' => 'select',
        'default' => 'algorithms',
        'options' => 'algorithms,captcha_sign',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is user,this is required',
      ),
      4 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is user,this is required',
      ),
      5 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'login type is refresh_token,this is required',
      ),
      6 => 
      array (
        'name' => 'algorithms',
        'type' => 'string',
        'default' => 'kVy0WbPhiE4v6oxXZ88DvoA3Q,lON/AUoZKj8/nBtcE85mVbkOaVdVa,rLGffQrfBKH0BgwQ33yZofvO3Or,FO6HWqw,GbgvyA2,L1NU9QvIQIH7DTRt,y7llk4Y8WfYflt6,iuDp1WPbV3HRZudZtoXChxH4HNVBX5ZALe,8C28RTXmVcco0,X5Xh,7xe25YUgfGgD0xW3ezFS,,CKCR,8EmDjBo6h3eLaK7U6vU2Qys0NsMx,t2TeZBXKqbdP09Arh9C3',
        'options' => '',
        'required' => true,
        'help' => 'sign type is algorithms,this is required',
      ),
      7 => 
      array (
        'name' => 'captcha_sign',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'sign type is captcha_sign,this is required',
      ),
      8 => 
      array (
        'name' => 'timestamp',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => 'sign type is captcha_sign,this is required',
      ),
      9 => 
      array (
        'name' => 'captcha_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      10 => 
      array (
        'name' => 'device_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      11 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => 'ZQL_zwA4qhHcoe_2',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      12 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => 'Og9Vr1L8Ee6bh0olFxFDRg',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      13 => 
      array (
        'name' => 'client_version',
        'type' => 'string',
        'default' => '1.06.0.2132',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      14 => 
      array (
        'name' => 'package_name',
        'type' => 'string',
        'default' => 'com.thunder.downloader',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      15 => 
      array (
        'name' => 'user_agent',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      16 => 
      array (
        'name' => 'download_user_agent',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      17 => 
      array (
        'name' => 'use_video_url',
        'type' => 'bool',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'UrlTree' => 
  array (
    'slug' => 'url_tree',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => true,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => true,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'url_structure',
        'type' => 'text',
        'default' => 'https://raw.githubusercontent.com/OpenListTeam/OpenList/main/README.md
https://raw.githubusercontent.com/OpenListTeam/OpenList/main/README/README_cn.md
folder:
  CONTRIBUTING.md:1635:https://raw.githubusercontent.com/OpenListTeam/OpenList/main/CONTRIBUTING.md
  CODE_OF_CONDUCT.md:2093:https://raw.githubusercontent.com/OpenListTeam/OpenList/main/CODE_OF_CONDUCT.md',
        'options' => '',
        'required' => true,
        'help' => 'structure:FolderName:
  [FileName:][FileSize:][Modified:]Url',
      ),
      1 => 
      array (
        'name' => 'head_size',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => 'Use head method to get file size, but it may be failed.',
      ),
      2 => 
      array (
        'name' => 'writable',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'USS' => 
  array (
    'slug' => 'uss',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'bucket',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'endpoint',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'operator_name',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'operator_password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'anti_theft_chain_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'sign_url_expire',
        'type' => 'number',
        'default' => '4',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'Virtual' => 
  array (
    'slug' => 'virtual',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => true,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => true,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'num_file',
        'type' => 'number',
        'default' => '30',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'num_folder',
        'type' => 'number',
        'default' => '30',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'max_file_size',
        'type' => 'number',
        'default' => '1073741824',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'min_file_size',
        'type' => 'number',
        'default' => '1048576',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
    ),
  ),
  'WebDav' => 
  array (
    'slug' => 'webdav',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => true,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'vendor',
        'type' => 'select',
        'default' => 'other',
        'options' => 'sharepoint,other',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'address',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'username',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'password',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'tls_insecure_skip_verify',
        'type' => 'bool',
        'default' => 'false',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'WeiYun' => 
  array (
    'slug' => 'weiyun',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => true,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookies',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,size,updated_at',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'upload_thread',
        'type' => 'string',
        'default' => '4',
        'options' => '',
        'required' => false,
        'help' => '4<=thread<=32',
      ),
    ),
  ),
  'WoPan' => 
  array (
    'slug' => 'wopan',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '0',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => true,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_id',
        'type' => 'string',
        'default' => '0',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Provide a refresh token or an access token (at least 16 characters)',
      ),
      2 => 
      array (
        'name' => 'family_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Keep it empty if you want to use your personal drive',
      ),
      3 => 
      array (
        'name' => 'sort_rule',
        'type' => 'select',
        'default' => 'name_asc',
        'options' => 'name_asc,name_desc,time_asc,time_desc,size_asc,size_desc',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'access_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => 'Optional when a refresh token is provided; it is refreshed automatically when missing or too short',
      ),
    ),
  ),
  'WPS' => 
  array (
    'slug' => 'wps',
    'config' => 
    array (
      'local_sort' => true,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => true,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'cookie',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'mode',
        'type' => 'select',
        'default' => 'Personal',
        'options' => 'Personal,Business',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'custom_ua',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
  'YandexDisk' => 
  array (
    'slug' => 'yandex_disk',
    'config' => 
    array (
      'local_sort' => false,
      'only_proxy' => false,
      'no_cache' => false,
      'no_upload' => false,
      'need_ms' => false,
      'default_root' => '/',
      'alert' => '',
      'only_indices' => false,
      'prefer_proxy' => false,
      'check_status' => false,
      'no_overwrite_upload' => false,
      'no_link_url' => false,
      'proxy_range_option' => false,
    ),
    'additional' => 
    array (
      0 => 
      array (
        'name' => 'refresh_token',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => true,
        'help' => '',
      ),
      1 => 
      array (
        'name' => 'order_by',
        'type' => 'select',
        'default' => 'name',
        'options' => 'name,path,created,modified,size',
        'required' => false,
        'help' => '',
      ),
      2 => 
      array (
        'name' => 'order_direction',
        'type' => 'select',
        'default' => 'asc',
        'options' => 'asc,desc',
        'required' => false,
        'help' => '',
      ),
      3 => 
      array (
        'name' => 'root_folder_path',
        'type' => 'string',
        'default' => '/',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      4 => 
      array (
        'name' => 'use_online_api',
        'type' => 'bool',
        'default' => 'true',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      5 => 
      array (
        'name' => 'api_url_address',
        'type' => 'string',
        'default' => 'https://api.oplist.org/yandexui/renewapi',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      6 => 
      array (
        'name' => 'client_id',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
      7 => 
      array (
        'name' => 'client_secret',
        'type' => 'string',
        'default' => '',
        'options' => '',
        'required' => false,
        'help' => '',
      ),
    ),
  ),
);

    public static function has(string $name): bool
    {
        return isset(self::MAP[$name]);
    }

    public static function info(string $name): array
    {
        if (!isset(self::MAP[$name])) {
            throw new \RuntimeException('driver metadata not found: ' . $name);
        }
        $m = self::MAP[$name];
        $config = array_merge([
            'name' => $name,
            'local_sort' => false,
            'only_proxy' => false,
            'no_cache' => false,
            'no_upload' => false,
            'need_ms' => false,
            'default_root' => '',
            'alert' => '',
            'only_indices' => false,
            'prefer_proxy' => false,
        ], $m['config']);
        return ['name' => $name, 'config' => $config, 'additional' => $m['additional']];
    }
}
