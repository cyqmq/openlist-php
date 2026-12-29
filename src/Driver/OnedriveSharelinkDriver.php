<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/onedrive_sharelink: mounts a public (optionally password
 * protected) OneDrive/SharePoint share link, scrapes page context for the
 * Drive API token, lists items through the SharePoint GraphQL
 * renderListDataAsStream endpoint, supports direct/proxied links, folder
 * creation, uploads and quota details.
 */
final class OnedriveSharelinkDriver extends AbstractDriver
{
    private const HEADER_TTL = 1500;          // 25 minutes
    private const DRIVE_TOKEN_TTL = 1200;     // 20 minutes
    private const SIMPLE_UPLOAD_LIMIT = 262144000; // 250 MiB
    private const UPLOAD_SESSION_CHUNK = 10485760; // 10 MiB
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36 OpenList/4.2.10';

    private string $rootFolder = '/';
    private string $shareLinkUrl = '';
    private string $shareLinkPassword = '';
    private bool $disableDiskUsage = false;
    private bool $enableDirectUpload = false;
    private bool $isSharepoint = false;

    /** @var array<string,string>|null */
    private ?array $headers = null;
    private int $headerTime = 0;
    private string $driveUrl = '';
    private string $driveAccessToken = '';
    private int $driveTokenTime = 0;
    private string $driveRootPath = '';
    private string $downloadLinkPrefix = '';
    /** @var array<string,array{spItemUrl:string,contentDownloadUrl:string}> */
    private array $itemMetaById = [];
    /** @var array<string,array{spItemUrl:string,contentDownloadUrl:string}> */
    private array $itemMetaByPath = [];
    private int $retryDepth = 0;

    public static function info(): array
    {
        return self::metaInfo('Onedrive Sharelink');
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->shareLinkUrl = trim((string) ($this->addition['url'] ?? ''));
        if ($this->shareLinkUrl === '') {
            throw new \RuntimeException('url is required');
        }
        $this->shareLinkPassword = (string) ($this->addition['password'] ?? '');
        $this->disableDiskUsage = self::toBool($this->addition['disable_disk_usage'] ?? null, false);
        $this->enableDirectUpload = self::toBool($this->addition['enable_direct_upload'] ?? null, false);
        $this->isSharepoint = !str_contains($this->shareLinkUrl, '-my');

        $h = $this->getHeaders();
        $this->storeHeaders($h);
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    private static function headersFromResponse(array $respHeaders): array
    {
        return $respHeaders;
    }

    private static function cookieFromSetCookie(string $setCookie): string
    {
        if (trim($setCookie) === '') {
            return '';
        }
        $pairs = [];
        foreach (preg_split('/\r?\n/', $setCookie) ?: [] as $line) {
            foreach (explode(',', $line) as $chunk) {
                $chunk = trim($chunk);
                if ($chunk === '') {
                    continue;
                }
                $semi = strpos($chunk, ';');
                $pair = $semi === false ? $chunk : substr($chunk, 0, $semi);
                $eq = strpos($pair, '=');
                if ($eq !== false) {
                    $name = trim(substr($pair, 0, $eq));
                    $val = trim(substr($pair, $eq + 1));
                    if ($name !== '') {
                        $pairs[$name] = $val;
                    }
                }
            }
        }
        $out = [];
        foreach ($pairs as $k => $v) {
            $out[] = $k . '=' . $v;
        }
        return implode('; ', $out);
    }

    private static function parseAttrs(string $tag): array
    {
        $attrs = [];
        if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/', $tag, $m, PREG_SET_ORDER)) {
            foreach ($m as $set) {
                $name = strtolower($set[1]);
                $val = $set[3] !== '' ? $set[3] : ($set[4] !== '' ? $set[4] : ($set[5] ?? ''));
                $attrs[$name] = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $attrs;
    }

    private function getCookiesWithPassword(): string
    {
        $res = Http::request('GET', $this->shareLinkUrl, null, [
            'User-Agent' => self::USER_AGENT,
        ], ['timeout' => 60]);
        $html = (string) $res['body'];
        $viewstate = '';
        $eventvalidation = '';
        $postAction = '';
        if (preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                $a = self::parseAttrs($tag);
                $id = $a['id'] ?? '';
                if ($id === '__VIEWSTATE') {
                    $viewstate = $a['value'] ?? '';
                } elseif ($id === '__EVENTVALIDATION') {
                    $eventvalidation = $a['value'] ?? '';
                }
            }
        }
        if (preg_match_all('/<form\b[^>]*>/i', $html, $forms)) {
            foreach ($forms[0] as $tag) {
                $a = self::parseAttrs($tag);
                if (($a['id'] ?? '') === 'inputForm') {
                    $postAction = $a['action'] ?? '';
                }
            }
        }
        $u = @parse_url($this->shareLinkUrl);
        $scheme = is_array($u) ? (string) ($u['scheme'] ?? 'https') : 'https';
        $host = is_array($u) ? (string) ($u['host'] ?? '') : '';
        if (isset($u['port'])) {
            $host .= ':' . $u['port'];
        }
        $newUrl = $scheme . '://' . $host . $postAction;
        $body = http_build_query([
            'txtPassword' => $this->shareLinkPassword,
            '__EVENTVALIDATION' => $eventvalidation,
            '__VIEWSTATE' => $viewstate,
            '__VIEWSTATEENCRYPTED' => '',
        ], '', '&', PHP_QUERY_RFC3986);
        $resp = Http::request('POST', $newUrl, $body, [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], ['follow' => false, 'timeout' => 60]);
        $setCookie = (string) ($resp['headers']['set-cookie'] ?? '');
        $fedAuth = '';
        foreach (preg_split('/\r?\n/', $setCookie) ?: [] as $line) {
            foreach (explode(',', $line) as $chunk) {
                $chunk = trim($chunk);
                if (preg_match('/^FedAuth=([^;]+)/', $chunk, $m)) {
                    $fedAuth = $m[1];
                    break 2;
                }
            }
        }
        if ($fedAuth === '') {
            throw new \RuntimeException('wrong password');
        }
        return 'FedAuth=' . $fedAuth . ';';
    }

    /** @return array<string,string> */
    private function getHeaders(): array
    {
        $header = [
            'User-Agent' => self::USER_AGENT,
            'accept-language' => 'zh-CN,zh;q=0.9,en;q=0.8,en-GB;q=0.7,en-US;q=0.6',
        ];
        $this->headerTime = time();
        if ($this->shareLinkPassword === '') {
            $res = Http::request('GET', $this->shareLinkUrl, null, [
                'User-Agent' => self::USER_AGENT,
                'accept-language' => 'zh-CN,zh;q=0.9,en;q=0.8,en-GB;q=0.7,en-US;q=0.6',
            ], ['follow' => false, 'timeout' => 60]);
            $redirectUrl = (string) ($res['headers']['location'] ?? '');
            if ($redirectUrl === '') {
                throw new \RuntimeException('password protected link. Please provide password');
            }
            $setCookie = (string) ($res['headers']['set-cookie'] ?? '');
            $cookie = self::cookieFromSetCookie($setCookie);
            if ($cookie !== '') {
                $header['Cookie'] = $cookie;
            }
            $header['Referer'] = $redirectUrl;
            $u = @parse_url($redirectUrl);
            $header['authority'] = is_array($u) ? (string) ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '') : '';
            return $header;
        }
        $cookie = $this->getCookiesWithPassword();
        $header['Cookie'] = $cookie;
        $header['Referer'] = $this->shareLinkUrl;
        $host = '';
        if (str_contains($this->shareLinkUrl, '//')) {
            $after = explode('//', $this->shareLinkUrl, 2)[1];
            $host = explode('/', $after, 2)[0];
        }
        $header['authority'] = $host;
        return $header;
    }

    // ------------------------------------------------------------------
    // Header / Drive token caches
    // ------------------------------------------------------------------

    /** @return array<string,string>|null */
    private function headerSnapshot(): ?array
    {
        return $this->headers;
    }

    /** @param array<string,string> $header */
    private function storeHeaders(array $header): void
    {
        if ($header === []) {
            return;
        }
        $this->headers = $header;
        $this->headerTime = time();
    }

    private function headersExpired(): bool
    {
        return $this->headerTime <= 0 || (time() - $this->headerTime) > self::HEADER_TTL;
    }

    /** @return array<string,string> */
    private function refreshHeaders(): array
    {
        $h = $this->getHeaders();
        $this->storeHeaders($h);
        return $h;
    }

    /** @return array<string,string> */
    private function getValidHeaders(): array
    {
        $h = $this->headerSnapshot();
        if ($h !== null && $h !== [] && !$this->headersExpired()) {
            return $h;
        }
        try {
            return $this->refreshHeaders();
        } catch (\Throwable $e) {
            if ($h !== null && $h !== []) {
                return $h;
            }
            throw $e;
        }
    }

    /** @param array<string,string> $headers */
    private static function headerLines(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            if (is_string($k) && $v !== null) {
                $out[$k] = (string) $v;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // GraphQL listing
    // ------------------------------------------------------------------

    private static function headJoin(string $redirectUrl): string
    {
        $parts = explode('/', $redirectUrl);
        if (count($parts) <= 3) {
            return '';
        }
        return implode('/', array_slice($parts, 0, count($parts) - 3));
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $path): array
    {
        $minimalHeaders = [
            'User-Agent' => self::USER_AGENT,
            'accept-language' => 'zh-CN,zh;q=0.9,en;q=0.8,en-GB;q=0.7,en-US;q=0.6',
        ];
        $reqHeaders = $this->shareLinkPassword === '' ? $minimalHeaders : ($this->headers ?? $minimalHeaders);
        $res = Http::request('GET', $this->shareLinkUrl, null, $reqHeaders, ['follow' => false, 'timeout' => 60]);
        $redirectUrl = (string) ($res['headers']['location'] ?? '');
        if ($redirectUrl === '') {
            throw new \RuntimeException('share link did not return redirect URL');
        }
        $stored = $this->headers ?? $reqHeaders;
        $downloadLinkPrefix = '';
        $rootFolderPre = '';
        if ($this->isSharepoint) {
            try {
                $answer = Http::request('GET', $redirectUrl, null, $stored, ['follow' => false, 'timeout' => 60]);
            } catch (\Throwable) {
                $this->refreshHeaders();
                if ($this->retryDepth++ < 3) {
                    return $this->getFiles($path);
                }
                throw new \RuntimeException('failed to fetch share page');
            }
            $body = (string) $answer['body'];
            if (!preg_match('/templateUrl":"(.*?)"/s', $body, $m)) {
                throw new \RuntimeException('failed to find templateUrl in share page');
            }
            $template = $m[1];
            $qid = strpos($template, '?id=');
            if ($qid !== false) {
                $template = substr($template, 0, $qid);
            }
            $lastSlash = strrpos($template, '/');
            if ($lastSlash !== false) {
                $template = substr($template, 0, $lastSlash);
            }
            $downloadLinkPrefix = $template . '/download.aspx?UniqueId=';
            $qpos = strpos($redirectUrl, '?');
            $params = [];
            if ($qpos !== false) {
                parse_str(substr($redirectUrl, $qpos + 1), $params);
            }
            $rootFolderPre = (string) ($params['id'] ?? '');
        } else {
            $lastSlash = strrpos($redirectUrl, '/');
            $cut = $lastSlash === false ? $redirectUrl : substr($redirectUrl, 0, $lastSlash);
            $downloadLinkPrefix = $cut . '/download.aspx?UniqueId=';
            $qpos = strpos($redirectUrl, '?');
            $params = [];
            if ($qpos !== false) {
                parse_str(substr($redirectUrl, $qpos + 1), $params);
            }
            $rootFolderPre = (string) ($params['id'] ?? '');
        }
        $this->downloadLinkPrefix = $downloadLinkPrefix;
        $rootFolder = urldecode($rootFolderPre);
        $relativePath = explode('Documents', $rootFolder, 2)[0] . 'Documents';
        $relativeUrl = str_replace(['_', '-'], ['%5F', '%2D'], urlencode($relativePath));
        if ($path !== '/') {
            $rootFolder .= $path;
        }
        $rootFolderUrl = str_replace(['_', '-'], ['%5F', '%2D'], urlencode($rootFolder));

        $graphqlTemplate = <<<'JSON'
{"query":"query (\n        $listServerRelativeUrl: String!,$renderListDataAsStreamParameters: RenderListDataAsStreamParameters!,$renderListDataAsStreamQueryString: String!\n        )\n      {\n      \n      legacy {\n      \n      renderListDataAsStream(\n      listServerRelativeUrl: $listServerRelativeUrl,\n      parameters: $renderListDataAsStreamParameters,\n      queryString: $renderListDataAsStreamQueryString\n      )\n    }\n      \n      \n  perf {\n    executionTime\n    overheadTime\n    parsingTime\n    queryCount\n    validationTime\n    resolvers {\n      name\n      queryCount\n      resolveTime\n      waitTime\n    }\n  }\n    }","variables":{"listServerRelativeUrl":"__REL__","renderListDataAsStreamParameters":{"renderOptions":5707527,"allowMultipleValueFilterForTaxonomyFields":true,"addRequiredFields":true,"folderServerRelativeUrl":"__ROOT__"},"renderListDataAsStreamQueryString":"@a1=\'__RELURL__\'&RootFolder=__ROOTURL__&TryNewExperienceSingle=TRUE"}}
JSON;
        $graphqlVar = str_replace(
            ['__REL__', '__ROOT__', '__RELURL__', '__ROOTURL__'],
            [$relativePath, $rootFolder, $relativeUrl, $rootFolderUrl],
            $graphqlTemplate
        );
        $tempHeader = $stored;
        $tempHeader['Content-Type'] = 'application/json;odata=verbose';
        $baseJoin = self::headJoin($redirectUrl);
        $postUrl = $baseJoin . '/_api/v2.1/graphql';
        try {
            $resp = Http::request('POST', $postUrl, $graphqlVar, self::headerLines($tempHeader), ['timeout' => 120]);
        } catch (\Throwable) {
            $this->refreshHeaders();
            if ($this->retryDepth++ < 3) {
                return $this->getFiles($path);
            }
            throw new \RuntimeException('failed to request share graphql');
        }
        $json = is_array($resp['json']) ? $resp['json'] : (json_decode((string) $resp['body'], true) ?: []);
        $render = $json['data']['legacy']['renderListDataAsStream'] ?? [];
        $listData = is_array($render['ListData'] ?? null) ? $render['ListData'] : [];
        $rows = is_array($listData['Row'] ?? null) ? $listData['Row'] : [];
        $nextHref = (string) ($listData['NextHref'] ?? '');
        $viewXml = (string) ($render['ViewMetadata']['ListViewXml'] ?? '');
        if ($nextHref !== '') {
            $listViewXml = str_replace('"', '\\"', $viewXml);
            $renderVar = str_replace(
                'REPLACEME',
                $listViewXml,
                '{"parameters":{"__metadata":{"type":"SP.RenderListDataParameters"},"RenderOptions":1216519,"ViewXml":"REPLACEME","AllowMultipleValueFilterForTaxonomyFields":true,"AddRequiredFields":true}}'
            );
            $guard = 0;
            while ($nextHref !== '' && $guard++ < 1000) {
                $nextHref = $nextHref . '&@a1=REPLACEME&TryNewExperienceSingle=TRUE';
                $nextHref = str_replace('REPLACEME', '%27' . $relativeUrl . '%27', $nextHref);
                $purl = $baseJoin . '/_api/web/GetListUsingPath(DecodedUrl=@a1)/RenderListDataAsStream' . $nextHref;
                try {
                    $r = Http::request('POST', $purl, $renderVar, self::headerLines($tempHeader), ['timeout' => 120]);
                } catch (\Throwable) {
                    $this->refreshHeaders();
                    if ($this->retryDepth++ < 3) {
                        return $this->getFiles($path);
                    }
                    throw new \RuntimeException('failed to request share list data');
                }
                $j = is_array($r['json']) ? $r['json'] : (json_decode((string) $r['body'], true) ?: []);
                $ld = $j['ListData'] ?? ($j['data']['ListData'] ?? []);
                if (is_array($ld)) {
                    foreach ((array) ($ld['Row'] ?? []) as $row) {
                        if (is_array($row)) {
                            $rows[] = $row;
                        }
                    }
                    $nextHref = (string) ($ld['NextHref'] ?? '');
                } elseif (is_array($j['data']['legacy']['renderListDataAsStream']['ListData'] ?? null)) {
                    $ld2 = $j['data']['legacy']['renderListDataAsStream']['ListData'];
                    foreach ((array) ($ld2['Row'] ?? []) as $row) {
                        if (is_array($row)) {
                            $rows[] = $row;
                        }
                    }
                    $nextHref = (string) ($ld2['NextHref'] ?? '');
                } else {
                    $nextHref = '';
                }
            }
        }
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @param array<string,mixed> $row */
    private function rowToObj(array $row, string $internalPath): Obj
    {
        $size = (int) ($row['File_x0020_Size'] ?? 0);
        $objtype = (int) ($row['FSObjType'] ?? 0);
        $obj = new Obj();
        $obj->name = (string) ($row['FileLeafRef'] ?? Path::base($internalPath));
        $obj->size = $size;
        $obj->isDir = $objtype === 1;
        $obj->modified = Util::parseTime($row['Modified.'] ?? null);
        $obj->created = $obj->modified;
        $obj->id = (string) ($row['UniqueId'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'Onedrive Sharelink';
        $meta = [
            'spItemUrl' => (string) ($row['.spItemUrl'] ?? ($row['spItemUrl'] ?? '')),
            'contentDownloadUrl' => (string) ($row['@content.downloadUrl'] ?? ''),
        ];
        if ($obj->id !== '') {
            $this->itemMetaById[$obj->id] = $meta;
            $this->itemMetaByPath[$internalPath] = $meta;
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $rows = $this->getFiles($remote);
        $folderSizes = [];
        try {
            $folderSizes = $this->driveChildrenFolderSizes($remote);
        } catch (\Throwable) {
        }
        $out = [];
        foreach ($rows as $row) {
            $name = (string) ($row['FileLeafRef'] ?? '');
            if ($name === '') {
                continue;
            }
            $obj = $this->rowToObj($row, Path::join($dir, $name));
            if (isset($folderSizes[$name])) {
                $obj->size = (int) $folderSizes[$name];
            }
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->path = '/';
            $obj->provider = 'Onedrive Sharelink';
            return $obj;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $rows = $this->getFiles($this->remotePath($parent));
        foreach ($rows as $row) {
            if ((string) ($row['FileLeafRef'] ?? '') === $name) {
                return $this->rowToObj($row, $path);
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function exists(string $path): bool
    {
        try {
            $this->get($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Drive context / folder sizes
    // ------------------------------------------------------------------

    private function parsePageContext(string $body): array
    {
        if (!preg_match('/var _spPageContextInfo=(\{.*?\});_spPageContextInfo/s', $body, $m)) {
            throw new \RuntimeException('failed to find _spPageContextInfo');
        }
        $info = json_decode($m[1], true);
        if (!is_array($info)) {
            throw new \RuntimeException('failed to decode _spPageContextInfo');
        }
        $di = is_array($info['driveInfo'] ?? null) ? $info['driveInfo'] : [];
        $driveUrl = (string) ($di['.driveUrl'] ?? '');
        $driveToken = (string) ($di['.driveAccessToken'] ?? '');
        if ($driveUrl === '') {
            throw new \RuntimeException('failed to get drive URL from page context');
        }
        if ($driveToken === '') {
            throw new \RuntimeException('failed to get drive access token from page context');
        }
        return [
            'listUrl' => (string) ($info['listUrl'] ?? ''),
            'driveUrl' => $driveUrl,
            'driveAccessToken' => $driveToken,
        ];
    }

    private static function driveRootPathFromRedirect(string $redirectUrl, string $listURL): string
    {
        $u = @parse_url($redirectUrl);
        $id = '';
        if (is_array($u) && isset($u['query'])) {
            parse_str($u['query'], $q);
            $id = (string) ($q['id'] ?? '');
        }
        if ($id === '' || $listURL === '' || $id === $listURL) {
            return '/';
        }
        $prefix = rtrim($listURL, '/') . '/';
        if (str_starts_with($id, $prefix)) {
            return Path::fixAndClean(substr($id, strlen(rtrim($listURL, '/'))));
        }
        return '/';
    }

    private function refreshDriveContextFromRedirect(string $redirectUrl, array $header): void
    {
        $res = Http::request('GET', $redirectUrl, null, self::headerLines($header), ['timeout' => 60]);
        $status = (int) $res['status'];
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('onedrive page request failed, status code: ' . $status);
        }
        $body = (string) $res['body'];
        $ctx = $this->parsePageContext($body);
        $rootPath = self::driveRootPathFromRedirect($redirectUrl, $ctx['listUrl']);
        $this->driveUrl = $ctx['driveUrl'];
        $this->driveAccessToken = $ctx['driveAccessToken'];
        $this->driveTokenTime = time();
        $this->driveRootPath = $rootPath;
    }

    private function refreshDriveContext(): void
    {
        $header = $this->getValidHeaders();
        $res = Http::request('GET', $this->shareLinkUrl, null, self::headerLines($header), ['follow' => false, 'timeout' => 60]);
        $location = (string) ($res['headers']['location'] ?? '');
        if ($location === '') {
            $location = $this->shareLinkUrl;
        }
        $this->refreshDriveContextFromRedirect($location, $header);
    }

    private function getValidDriveAccessToken(): string
    {
        if ($this->driveAccessToken !== '' && (time() - $this->driveTokenTime) <= self::DRIVE_TOKEN_TTL) {
            return $this->driveAccessToken;
        }
        try {
            $this->refreshDriveContext();
        } catch (\Throwable $e) {
            if ($this->driveAccessToken !== '') {
                return $this->driveAccessToken;
            }
            throw $e;
        }
        return $this->driveAccessToken;
    }

    private function drivePathAPIURL(string $path): string
    {
        $drivePath = Path::fixAndClean($this->driveRootPath . '/' . ltrim($path, '/'));
        if ($drivePath === '/') {
            return $this->driveUrl . '/root';
        }
        return $this->driveUrl . '/root:' . Path::encodePath($drivePath) . ':';
    }

    private static function injectAccessToken(string $rawUrl, string $token): string
    {
        if ($token === '') {
            return $rawUrl;
        }
        $u = @parse_url($rawUrl);
        if (!is_array($u) || empty($u['host'])) {
            return $rawUrl;
        }
        $query = [];
        if (isset($u['query'])) {
            parse_str($u['query'], $query);
        }
        $tok = str_starts_with($token, 'access_token=') ? substr($token, strlen('access_token=')) : $token;
        $query['access_token'] = $tok;
        $rebuilt = (string) ($u['scheme'] ?? 'https') . '://' . $u['host'];
        if (isset($u['port'])) {
            $rebuilt .= ':' . $u['port'];
        }
        $rebuilt .= (string) ($u['path'] ?? '');
        $rebuilt .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        if (isset($u['fragment'])) {
            $rebuilt .= '#' . $u['fragment'];
        }
        return $rebuilt;
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:mixed} */
    private function doJSON(string $method, string $url, mixed $body = null, bool $follow = true): array
    {
        $headers = ['Accept' => 'application/json;odata.metadata=minimal'];
        $payload = null;
        if ($body !== null) {
            $payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers['Content-Type'] = 'application/json';
        }
        $res = Http::request($method, $url, $payload, $headers, ['timeout' => 120, 'follow' => $follow]);
        $json = $res['json'];
        if ($json === null && $res['body'] !== '') {
            $d = json_decode((string) $res['body'], true);
            if (is_array($d)) {
                $json = $d;
            }
        }
        return ['status' => (int) $res['status'], 'headers' => $res['headers'], 'body' => (string) $res['body'], 'json' => $json];
    }

    /** @return array<string,int> */
    private function driveChildrenFolderSizes(string $path): array
    {
        $token = $this->getValidDriveAccessToken();
        $rawUrl = $this->drivePathAPIURL($path) . '/children?$select=name,size,folder';
        $sizes = [];
        $guard = 0;
        while ($rawUrl !== '' && $guard++ < 10000) {
            $resp = $this->doJSON('GET', self::injectAccessToken($rawUrl, $token));
            if ($resp['status'] < 200 || $resp['status'] >= 300) {
                throw new \RuntimeException('failed to get children details, status code: ' . $resp['status'] . ', body: ' . $resp['body']);
            }
            $data = is_array($resp['json']) ? $resp['json'] : [];
            foreach ((array) ($data['value'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (array_key_exists('folder', $item) && $item['folder'] !== null) {
                    $sizes[(string) ($item['name'] ?? '')] = (int) ($item['size'] ?? 0);
                }
            }
            $rawUrl = (string) ($data['@odata.nextLink'] ?? '');
        }
        return $sizes;
    }

    private function driveItemSize(string $path): int
    {
        $token = $this->getValidDriveAccessToken();
        $apiUrl = self::injectAccessToken($this->drivePathAPIURL($path), $token);
        $resp = $this->doJSON('GET', $apiUrl);
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new \RuntimeException('failed to get folder details, status code: ' . $resp['status'] . ', body: ' . $resp['body']);
        }
        $json = is_array($resp['json']) ? $resp['json'] : [];
        return (int) ($json['size'] ?? 0);
    }

    // ------------------------------------------------------------------
    // Link
    // ------------------------------------------------------------------

    private function resolveSPItemDownloadURL(string $spItemUrl, array $header): string
    {
        $h = $header;
        $h['Accept'] = 'application/json;odata.metadata=minimal';
        $res = Http::request('GET', $spItemUrl, null, self::headerLines($h), ['follow' => false, 'timeout' => 60]);
        $status = (int) $res['status'];
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('sp item metadata request failed, status code: ' . $status);
        }
        $json = is_array($res['json']) ? $res['json'] : (json_decode((string) $res['body'], true) ?: []);
        $url = (string) ($json['@content.downloadUrl'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('sp item metadata response missing @content.downloadUrl');
        }
        return $url;
    }

    private static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $u = @parse_url($base);
        if (!is_array($u)) {
            return $location;
        }
        $scheme = (string) ($u['scheme'] ?? 'https');
        $host = (string) ($u['host'] ?? '');
        if (isset($u['port'])) {
            $host .= ':' . $u['port'];
        }
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $location;
        }
        $basePath = (string) ($u['path'] ?? '/');
        $dir = substr($basePath, 0, (int) strrpos($basePath, '/'));
        $path = Path::clean($dir . '/' . $location);
        return $scheme . '://' . $host . $path;
    }

    private function resolveDirectDownloadURL(string $path, Obj $file, string $rawUrl, array $header): string
    {
        $errors = [];
        $meta = $this->itemMetaById[$file->id] ?? ($this->itemMetaByPath[$path] ?? []);
        $spItemUrl = (string) ($meta['spItemUrl'] ?? '');
        $contentUrl = (string) ($meta['contentDownloadUrl'] ?? '');
        if ($spItemUrl !== '') {
            try {
                return $this->resolveSPItemDownloadURL($spItemUrl, $header);
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($contentUrl !== '') {
            return $contentUrl;
        }
        $res = Http::request('GET', $rawUrl, null, self::headerLines($header), ['follow' => false, 'timeout' => 60]);
        $location = (string) ($res['headers']['location'] ?? '');
        if ($location === '') {
            $errors[] = 'download.aspx returned no redirect location, status code: ' . (int) $res['status'];
            throw new \RuntimeException('onedrive_sharelink: direct download URL unavailable: ' . implode('; ', $errors));
        }
        return self::resolveLocation($rawUrl, $location);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($this->downloadLinkPrefix === '') {
            try {
                $this->getFiles($this->remotePath('/'));
            } catch (\Throwable) {
            }
        }
        $uniqueId = $file->id;
        if (strlen($uniqueId) >= 2) {
            $uniqueId = substr($uniqueId, 1, -1);
        } else {
            $uniqueId = '';
        }
        $url = $this->downloadLinkPrefix . $uniqueId;
        $header = $this->getValidHeaders();
        if (!empty($args['redirect'])) {
            $direct = $this->resolveDirectDownloadURL($path, $file, $url, $header);
            return ['kind' => 'redirect', 'url' => $direct];
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => $header,
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $token = $this->getValidDriveAccessToken();
        $apiUrl = self::injectAccessToken($this->drivePathAPIURL($this->remotePath($parentDir)) . '/children', $token);
        $body = [
            'name' => $name,
            'folder' => new \stdClass(),
            '@microsoft.graph.conflictBehavior' => 'fail',
        ];
        $resp = $this->doJSON('POST', $apiUrl, $body);
        switch ($resp['status']) {
            case 200:
            case 201:
                return;
            case 409:
                throw new \RuntimeException('object already exists');
            default:
                throw new \RuntimeException('failed to create folder, status code: ' . $resp['status'] . ', body: ' . $resp['body']);
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function rename(string $path, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        throw new \RuntimeException('not implement');
    }

    /** @return array{uploadUrl:string,chunkSize:int,method:string} */
    private function createUploadInfo(string $path, int $fileSize): array
    {
        $token = $this->getValidDriveAccessToken();
        if ($fileSize >= 0 && $fileSize <= self::SIMPLE_UPLOAD_LIMIT) {
            return [
                'uploadUrl' => self::injectAccessToken($this->drivePathAPIURL($path) . '/content', $token),
                'chunkSize' => 0,
                'method' => 'PUT',
            ];
        }
        $apiUrl = self::injectAccessToken($this->drivePathAPIURL($path) . '/createUploadSession', $token);
        $resp = $this->doJSON('POST', $apiUrl, [
            'item' => ['@microsoft.graph.conflictBehavior' => 'rename'],
        ]);
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new \RuntimeException('failed to create upload session, status code: ' . $resp['status'] . ', body: ' . $resp['body']);
        }
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $uploadUrl = (string) ($json['uploadUrl'] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('failed to get upload URL from response');
        }
        return ['uploadUrl' => $uploadUrl, 'chunkSize' => self::UPLOAD_SESSION_CHUNK, 'method' => 'PUT'];
    }

    private function uploadContent(string $uploadUrl, string $sourceFile): void
    {
        $res = Http::request('PUT', $uploadUrl, null, [
            'Content-Type' => 'application/octet-stream',
        ], [
            'upload_file' => $sourceFile,
            'in_filesize' => (int) filesize($sourceFile),
            'timeout' => 0,
        ]);
        $status = (int) $res['status'];
        if ($status !== 200 && $status !== 201) {
            throw new \RuntimeException('failed to upload content, status code: ' . $status . ', body: ' . mb_substr((string) $res['body'], 0, 300));
        }
    }

    private function uploadSessionChunk(string $uploadUrl, string $data, int $start, int $size, int $total): void
    {
        $headers = [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $size,
        ];
        if ($total > 0) {
            $headers['Content-Range'] = 'bytes ' . $start . '-' . ($start + $size - 1) . '/' . $total;
        }
        $res = Http::request('PUT', $uploadUrl, $data, $headers, ['timeout' => 0, 'follow' => false]);
        $status = (int) $res['status'];
        if ($status >= 500 && $status <= 504) {
            throw new \RuntimeException('server error: ' . $status);
        }
        if ($status !== 200 && $status !== 201 && $status !== 202) {
            throw new \RuntimeException((string) $res['body']);
        }
    }

    private function uploadToSession(string $uploadUrl, string $sourceFile, int $size): void
    {
        if ($size <= 0) {
            $this->uploadSessionChunk($uploadUrl, '', 0, 0, 0);
            return;
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $finish = 0;
            $chunk = self::UPLOAD_SESSION_CHUNK;
            while ($finish < $size) {
                $byteSize = min($chunk, $size - $finish);
                fseek($fh, $finish);
                $data = fread($fh, $byteSize);
                if ($data === false || strlen($data) !== $byteSize) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $lastErr = null;
                $ok = false;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $this->uploadSessionChunk($uploadUrl, $data, $finish, $byteSize, $size);
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e;
                        usleep(1000000);
                    }
                }
                if (!$ok) {
                    throw $lastErr ?? new \RuntimeException('upload chunk failed');
                }
                $finish += $byteSize;
            }
        } finally {
            fclose($fh);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $target = $this->remotePath(Path::join($dstDir, $name));
        $size = (int) filesize($sourceFile);
        $info = $this->createUploadInfo($target, $size);
        if ($info['chunkSize'] === 0) {
            $this->uploadContent($info['uploadUrl'], $sourceFile);
            return;
        }
        $this->uploadToSession($info['uploadUrl'], $sourceFile, $size);
    }

    public function details(): ?array
    {
        if ($this->disableDiskUsage) {
            return null;
        }
        try {
            $size = $this->driveItemSize($this->remotePath('/'));
        } catch (\Throwable) {
            return null;
        }
        return [
            'total_space' => $size,
            'used_space' => $size,
            'free_space' => 0,
        ];
    }

    // ------------------------------------------------------------------
    // Direct upload (port of GetDirectUploadTools/GetDirectUploadInfo)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function directUploadTools(): array
    {
        if (!$this->enableDirectUpload) {
            return [];
        }
        return ['HttpDirect'];
    }

    public function directUploadInfo(string $dstDir, string $fileName, int $fileSize, string $tool = '', string $contentType = ''): mixed
    {
        if (!$this->enableDirectUpload) {
            throw new \RuntimeException('not implement');
        }
        if ($tool !== 'HttpDirect') {
            throw new \RuntimeException('not implement');
        }
        $remote = $this->remotePath(Path::join($dstDir, $fileName));
        $info = $this->createUploadInfo($remote, $fileSize);
        return [
            'upload_url' => (string) $info['uploadUrl'],
            'chunk_size' => (int) $info['chunkSize'],
            'method' => (string) $info['method'],
        ];
    }
}
