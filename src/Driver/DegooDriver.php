<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/degoo (Degoo REST + GraphQL API).
 *
 * JWT token validation / refresh / full login, global 1s GraphQL rate limit,
 * paginated children listing, overlay download links, mkdir via upload-file
 * mutation, move/rename/trash, SHA1+seed upload checksum, auth lookup,
 * multipart S3 upload with rapid-upload support and quota details.
 */
final class DegooDriver extends AbstractDriver
{
    private const LOGIN_URL = 'https://rest-api.degoo.com/login';
    private const ACCESS_TOKEN_URL = 'https://rest-api.degoo.com/access-token/v2';
    private const API_URL = 'https://production-appsync.degoo.com/graphql';
    private const API_KEY = 'da2-vs6twz5vnjdavpqndtbzg3prra';
    private const FOLDER_CHECKSUM = 'CgAQAg';
    private const TOKEN_REFRESH_THRESHOLD = 300;
    private const MIN_REQUEST_INTERVAL = 1.0;
    private const USER_AGENT = 'OpenList/4.2.10';

    private static float $lastRequestTime = 0.0;

    private string $rootId = '0';
    private string $username = '';
    private string $password = '';
    private string $refreshToken = '';
    private string $accessToken = '';
    /** @var array<string,array<string,mixed>> */
    private array $itemCache = [];

    public static function info(): array
    {
        return self::metaInfo('Degoo');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $rid = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootId = $rid !== '' ? $rid : '0';
        $this->username = trim((string) ($this->addition['username'] ?? ''));
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $this->accessToken = trim((string) ($this->addition['access_token'] ?? ''));
        try {
            $this->ensureValidToken();
        } catch (\Throwable $e) {
            throw new \RuntimeException('failed to initialize token: ' . $e->getMessage(), 0, $e);
        }
        $this->getDevices();
    }

    private static function statusText(int $status): string
    {
        $map = [
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
            429 => 'Too Many Requests', 500 => 'Internal Server Error', 502 => 'Bad Gateway',
            503 => 'Service Unavailable', 504 => 'Gateway Timeout',
        ];
        return $status . (isset($map[$status]) ? ' ' . $map[$status] : '');
    }

    /** @return array<string,mixed> */
    private static function extractJwtPayload(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \RuntimeException('invalid JWT format');
        }
    $p = strtr($parts[1], '-_', '+/');
        $pad = strlen($p) % 4;
        if ($pad > 0) {
            $p .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($p, true);
        if ($raw === false) {
            throw new \RuntimeException('failed to decode JWT payload');
        }
        $d = json_decode($raw, true);
        if (!is_array($d)) {
            throw new \RuntimeException('failed to parse JWT payload');
        }
        return $d;
    }

    private function isTokenExpired(): bool
    {
        if ($this->accessToken === '') {
            return true;
        }
        try {
            $payload = self::extractJwtPayload($this->accessToken);
        } catch (\Throwable) {
            return true;
        }
        $exp = (int) ($payload['exp'] ?? 0);
        return (time() + self::TOKEN_REFRESH_THRESHOLD) > $exp;
    }

    private function refreshToken(): void
    {
        if ($this->refreshToken === '') {
            throw new \RuntimeException('no refresh token available');
        }
        $body = (string) json_encode(['RefreshToken' => $this->refreshToken], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = Http::request('POST', self::ACCESS_TOKEN_URL, $body, [
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ]);
        $status = (int) $res['status'];
        if ($status === 429) {
            throw new \RuntimeException('refresh token rate limited (429), please try again later');
        }
        if ($status !== 200) {
            throw new \RuntimeException('refresh token failed: ' . self::statusText($status));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $token = trim((string) ($json['AccessToken'] ?? ''));
        if ($token === '') {
            throw new \RuntimeException('empty access token received');
        }
        $this->accessToken = $token;
        $this->persistAddition(['access_token' => $token, 'refresh_token' => $this->refreshToken]);
    }

    private function ensureValidToken(): void
    {
        if (!$this->isTokenExpired()) {
            return;
        }
        if ($this->refreshToken !== '') {
            try {
                $this->refreshToken();
                return;
            } catch (\Throwable) {
                // fall through to full login
            }
        }
        if ($this->username !== '' && $this->password !== '') {
            $this->login();
        }
    }

    private function login(): void
    {
        if ($this->username === '' || $this->password === '') {
            throw new \RuntimeException('username or password not provided');
        }
        $creds = (string) json_encode([
            'GenerateToken' => true,
            'Username' => $this->username,
            'Password' => $this->password,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $res = Http::request('POST', self::LOGIN_URL, $creds, [
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
            'Origin' => 'https://app.degoo.com',
        ]);
        $status = (int) $res['status'];
        if ($status === 429) {
            throw new \RuntimeException('login rate limited (429), please try again later');
        }
        if ($status !== 200) {
            throw new \RuntimeException('login failed: ' . self::statusText($status));
        }
        $loginResp = is_array($res['json']) ? $res['json'] : [];
        $loginRefresh = trim((string) ($loginResp['RefreshToken'] ?? ''));
        $loginToken = trim((string) ($loginResp['Token'] ?? ''));
        if ($loginRefresh !== '') {
            $tokenReq = (string) json_encode(['RefreshToken' => $loginRefresh], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $tr = Http::request('POST', self::ACCESS_TOKEN_URL, $tokenReq, [
                'User-Agent' => self::USER_AGENT,
            ]);
            $tj = is_array($tr['json']) ? $tr['json'] : [];
            $access = trim((string) ($tj['AccessToken'] ?? ''));
            if ($access === '') {
                throw new \RuntimeException('failed to parse access token response');
            }
            $this->accessToken = $access;
            $this->refreshToken = $loginRefresh;
        } elseif ($loginToken !== '') {
            $this->accessToken = $loginToken;
            $this->refreshToken = '';
        } else {
            throw new \RuntimeException('login failed, no valid token returned');
        }
        $this->persistAddition(['access_token' => $this->accessToken, 'refresh_token' => $this->refreshToken]);
    }

    private function applyRateLimit(): void
    {
        if (self::$lastRequestTime > 0.0) {
            $elapsed = microtime(true) - self::$lastRequestTime;
            if ($elapsed < self::MIN_REQUEST_INTERVAL) {
                usleep((int) ((self::MIN_REQUEST_INTERVAL - $elapsed) * 1000000));
            }
        }
        self::$lastRequestTime = microtime(true);
    }

    /**
     * @param array<string,mixed> $variables
     * @return array<string,mixed>
     */
    private function apiCall(string $operationName, string $query, array $variables): array
    {
        $this->applyRateLimit();
        try {
            $this->ensureValidToken();
        } catch (\Throwable $e) {
            throw new \RuntimeException('failed to ensure valid token: ' . $e->getMessage(), 0, $e);
        }
        if (array_key_exists('Token', $variables)) {
            $variables['Token'] = $this->accessToken;
        }
        return $this->executeGraphQLRequest($operationName, $query, $variables);
    }

    /**
     * @param array<string,mixed> $variables
     * @return array<string,mixed>
     */
    private function executeGraphQLRequest(string $operationName, string $query, array $variables): array
    {
        $body = [
            'operationName' => $operationName,
            'query' => $query,
            'variables' => $variables,
        ];
        $headers = [
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
            'x-api-key' => self::API_KEY,
        ];
        if ($this->accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        }
        $res = Http::request('POST', self::API_URL, $body, $headers, ['timeout' => 120]);
        $status = (int) $res['status'];
        if ($status === 429) {
            throw new \RuntimeException('GraphQL API rate limited (429), please try again later');
        }
        if ($status !== 200) {
            throw new \RuntimeException('GraphQL API failed: ' . self::statusText($status));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $errors = is_array($json['errors'] ?? null) ? $json['errors'] : [];
        if ($errors !== []) {
            $gqlError = is_array($errors[0] ?? null) ? $errors[0] : [];
            if ((string) ($gqlError['errorType'] ?? '') === 'Unauthorized') {
                $this->login();
                if (array_key_exists('Token', $variables)) {
                    $variables['Token'] = $this->accessToken;
                }
                return $this->apiCall($operationName, $query, $variables);
            }
            throw new \RuntimeException('GraphQL API error: ' . (string) ($gqlError['message'] ?? 'unknown error'));
        }
        $data = $json['data'] ?? [];
        return is_array($data) ? $data : [];
    }

    private function getDevices(): void
    {
        $query = 'query GetFileChildren5($Token: String! $ParentID: String $AllParentIDs: [String] $Limit: Int! $Order: Int! $NextToken: String ) { getFileChildren5(Token: $Token ParentID: $ParentID AllParentIDs: $AllParentIDs Limit: $Limit Order: $Order NextToken: $NextToken) { Items { ParentID } NextToken } }';
        $variables = [
            'Token' => $this->accessToken,
            'ParentID' => '0',
            'Limit' => 10,
            'Order' => 3,
        ];
        $data = $this->apiCall('GetFileChildren5', $query, $variables);
        $items = $data['getFileChildren5']['Items'] ?? [];
        if ($this->rootId === '0' && is_array($items) && count($items) > 0) {
            $pid = (string) ($items[0]['ParentID'] ?? '');
            if ($pid !== '') {
                $this->rootId = $pid;
            }
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function getAllFileChildren5(string $parentId): array
    {
        $query = 'query GetFileChildren5($Token: String! $ParentID: String $AllParentIDs: [String] $Limit: Int! $Order: Int! $NextToken: String ) { getFileChildren5(Token: $Token ParentID: $ParentID AllParentIDs: $AllParentIDs Limit: $Limit Order: $Order NextToken: $NextToken) { Items { ID ParentID Name Category Size CreationTime LastModificationTime LastUploadTime FilePath IsInRecycleBin DeviceID MetadataID } NextToken } }';
        $all = [];
        $nextToken = '';
        $guard = 0;
        while ($guard++ < 10000) {
            $variables = [
                'Token' => $this->accessToken,
                'ParentID' => $parentId,
                'Limit' => 1000,
                'Order' => 3,
            ];
            if ($nextToken !== '') {
                $variables['NextToken'] = $nextToken;
            }
            $data = $this->apiCall('GetFileChildren5', $query, $variables);
            $block = is_array($data['getFileChildren5'] ?? null) ? $data['getFileChildren5'] : [];
            foreach ((array) ($block['Items'] ?? []) as $it) {
                if (is_array($it)) {
                    $all[] = $it;
                }
            }
            $nextToken = (string) ($block['NextToken'] ?? '');
            if ($nextToken === '') {
                break;
            }
        }
        return $all;
    }

    /** @return array<string,mixed> */
    private function getOverlay4(string $id): array
    {
        $query = 'query GetOverlay4($Token: String!, $ID: IDType!) { getOverlay4(Token: $Token, ID: $ID) { ID ParentID Name Category Size CreationTime LastModificationTime LastUploadTime URL FilePath IsInRecycleBin DeviceID MetadataID } }';
        $data = $this->apiCall('GetOverlay4', $query, [
            'Token' => $this->accessToken,
            'ID' => ['FileID' => $id],
        ]);
        return is_array($data['getOverlay4'] ?? null) ? $data['getOverlay4'] : [];
    }

    /** @return array<string,mixed> */
    private function getUserInfo(): array
    {
        $query = 'query GetUserInfo3($Token: String!) { getUserInfo3(Token: $Token) { UsedQuota TotalQuota } }';
        $data = $this->apiCall('GetUserInfo3', $query, ['Token' => $this->accessToken]);
        return is_array($data['getUserInfo3'] ?? null) ? $data['getUserInfo3'] : [];
    }

    /** @param array<string,mixed> $item */
    private static function humanReadableTimes(array $item): array
    {
        $cTime = Util::parseTime($item['CreationTime'] ?? null);
        $mTime = 0;
        $mod = (string) ($item['LastModificationTime'] ?? '');
        if ($mod !== '') {
            $mTime = intdiv((int) $mod, 1000);
        }
        $uTime = 0;
        $up = (string) ($item['LastUploadTime'] ?? '');
        if ($up !== '') {
            $uTime = intdiv((int) $up, 1000);
        }
        return [$cTime, $mTime, $uTime];
    }

    /** @param array<string,mixed> $item */
    private function itemToObj(array $item, string $internalPath): Obj
    {
        $category = (int) ($item['Category'] ?? 0);
        $isFolder = in_array($category, [1, 2, 10], true);
        [$createTime, $modTime] = self::humanReadableTimes($item);
        $size = 0;
        if (isset($item['Size']) && is_numeric($item['Size'])) {
            $size = (int) $item['Size'];
        }
        $obj = new Obj();
        $obj->id = (string) ($item['ID'] ?? '');
        $obj->name = (string) ($item['Name'] ?? Path::base($internalPath));
        $obj->size = $isFolder ? 0 : $size;
        $obj->isDir = $isFolder;
        $obj->modified = $modTime;
        $obj->created = $createTime;
        $obj->path = $internalPath;
        $obj->provider = 'Degoo';
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $id = $this->resolveId($dir);
        $items = $this->getAllFileChildren5($id);
        $out = [];
        foreach ($items as $it) {
            $name = (string) ($it['Name'] ?? '');
            $childPath = Path::join($dir, $name);
            $this->itemCache[$childPath] = $it;
            $out[] = $this->itemToObj($it, $childPath);
        }
        return $out;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootId;
        }
        $curId = $this->rootId;
        $curPath = '';
        foreach (explode('/', trim($path, '/')) as $seg) {
            $curPath .= '/' . $seg;
            if (isset($this->itemCache[$curPath])) {
                $curId = (string) ($this->itemCache[$curPath]['ID'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->getAllFileChildren5($curId) as $it) {
                if ((string) ($it['Name'] ?? '') === $seg) {
                    $found = $it;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->itemCache[$curPath] = $found;
            $curId = (string) ($found['ID'] ?? '');
        }
        return $curId;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->path = '/';
            $obj->provider = 'Degoo';
            return $obj;
        }
        if (isset($this->itemCache[$path])) {
            return $this->itemToObj($this->itemCache[$path], $path);
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentId = $this->resolveId($parent);
        foreach ($this->getAllFileChildren5($parentId) as $it) {
            if ((string) ($it['Name'] ?? '') === $name) {
                $this->itemCache[$path] = $it;
                return $this->itemToObj($it, $path);
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $item = $this->getOverlay4($file->id);
        $url = (string) ($item['URL'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $query = 'mutation SetUploadFile3($Token: String!, $FileInfos: [FileInfoUpload3]!) { setUploadFile3(Token: $Token, FileInfos: $FileInfos) }';
        $variables = [
            'Token' => $this->accessToken,
            'FileInfos' => [[
                'Checksum' => self::FOLDER_CHECKSUM,
                'Name' => $name,
                'CreationTime' => (int) (time() * 1000),
                'ParentID' => $parentId,
                'Size' => 0,
            ]],
        ];
        $this->apiCall('SetUploadFile3', $query, $variables);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $dstId = $this->resolveId($dstDir);
        $query = 'mutation SetMoveFile($Token: String!, $Copy: Boolean, $NewParentID: String!, $FileIDs: [String]!) { setMoveFile(Token: $Token, Copy: $Copy, NewParentID: $NewParentID, FileIDs: $FileIDs) }';
        $variables = [
            'Token' => $this->accessToken,
            'Copy' => false,
            'NewParentID' => $dstId,
            'FileIDs' => [$srcObj->id],
        ];
        $this->apiCall('SetMoveFile', $query, $variables);
        if ($newName !== '' && $newName !== $srcObj->name) {
            $this->renameInternal($srcObj->id, $newName);
        }
    }

    private function renameInternal(string $id, string $newName): void
    {
        $query = 'mutation SetRenameFile($Token: String!, $FileRenames: [FileRenameInfo]!) { setRenameFile(Token: $Token, FileRenames: $FileRenames) }';
        $variables = [
            'Token' => $this->accessToken,
            'FileRenames' => [[
                'ID' => $id,
                'NewName' => $newName,
            ]],
        ];
        $this->apiCall('SetRenameFile', $query, $variables);
    }

    public function rename(string $path, string $newName): void
    {
        $obj = $this->get(Path::fixAndClean('/' . ltrim($path, '/')));
        $this->renameInternal($obj->id, $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        $obj = $this->get(Path::fixAndClean('/' . ltrim($path, '/')));
        $query = 'mutation SetDeleteFile5($Token: String!, $IsInRecycleBin: Boolean!, $IDs: [IDType]!) { setDeleteFile5(Token: $Token, IsInRecycleBin: $IsInRecycleBin, IDs: $IDs) }';
        $variables = [
            'Token' => $this->accessToken,
            'IsInRecycleBin' => false,
            'IDs' => [['FileID' => $obj->id]],
        ];
        $this->apiCall('SetDeleteFile5', $query, $variables);
    }

    private function checkSum(string $sourceFile): string
    {
        $seed = [13, 7, 2, 2, 15, 40, 75, 117, 13, 10, 19, 16, 29, 23, 3, 36];
        $seedBytes = '';
        foreach ($seed as $b) {
            $seedBytes .= chr($b);
        }
        $ctx = hash_init('sha1');
        hash_update($ctx, $seedBytes);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            while (!feof($fh)) {
                $buf = fread($fh, 1048576);
                if ($buf === false) {
                    break;
                }
                if ($buf !== '') {
                    hash_update($ctx, $buf);
                }
            }
        } finally {
            fclose($fh);
        }
        $cs = hash_final($ctx, true);
        $csBytes = chr(10) . chr(strlen($cs)) . $cs . chr(16) . chr(0);
        return str_replace('/', '_', base64_encode($csBytes));
    }

    /** @return array<int,array<string,mixed>> */
    private function getBucketWriteAuth4(string $parentId, string $name, string $checksum, int $size): array
    {
        $query = 'query GetBucketWriteAuth4(
    $Token: String!
    $ParentID: String!
    $StorageUploadInfos: [StorageUploadInfo2]
  ) {
    getBucketWriteAuth4(
      Token: $Token
      ParentID: $ParentID
      StorageUploadInfos: $StorageUploadInfos
    ) {
      AuthData {
        PolicyBase64
        Signature
        BaseURL
        KeyPrefix
        AccessKey {
          Key
          Value
        }
        ACL
        AdditionalBody {
          Key
          Value
        }
      }
      Error
    }
  }';
        $variables = [
            'Token' => $this->accessToken,
            'ParentID' => $parentId,
            'StorageUploadInfos' => [[
                'FileName' => $name,
                'Checksum' => $checksum,
                'Size' => (string) $size,
            ]],
        ];
        $data = $this->apiCall('GetBucketWriteAuth4', $query, $variables);
        $auths = $data['getBucketWriteAuth4'] ?? [];
        return is_array($auths) ? array_values(array_filter($auths, 'is_array')) : [];
    }

    /** @param array<string,mixed> $authEntry */
    private function uploadS3(array $authEntry, string $sourceFile, string $name, string $checksum): void
    {
        $a = is_array($authEntry['AuthData'] ?? null) ? $authEntry['AuthData'] : [];
        $ext = Path::ext($name);
        $keyPrefix = (string) ($a['KeyPrefix'] ?? '');
        $key = sprintf('%s%s/%s.%s', $keyPrefix, $ext, $checksum, $ext);
        $boundary = '----OpenListBoundary' . bin2hex(random_bytes(12));

        $fields = [
            ['key', $key],
            ['acl', (string) ($a['ACL'] ?? '')],
            ['policy', (string) ($a['PolicyBase64'] ?? '')],
            ['signature', (string) ($a['Signature'] ?? '')],
        ];
        $ak = is_array($a['AccessKey'] ?? null) ? $a['AccessKey'] : [];
        $fields[] = [(string) ($ak['Key'] ?? ''), (string) ($ak['Value'] ?? '')];
        foreach ((array) ($a['AdditionalBody'] ?? []) as $add) {
            if (is_array($add)) {
                $fields[] = [(string) ($add['Key'] ?? ''), (string) ($add['Value'] ?? '')];
            }
        }
        $fields[] = ['Content-Type', ''];

        $prefix = '';
        foreach ($fields as [$k, $v]) {
            $prefix .= '--' . $boundary . "\r\n";
            $prefix .= 'Content-Disposition: form-data; name="' . str_replace('"', '', $k) . "\"\r\n\r\n";
            $prefix .= $v . "\r\n";
        }
        $prefix .= '--' . $boundary . "\r\n";
        $prefix .= 'Content-Disposition: form-data; name="file"; filename="' . str_replace('"', '', $key) . "\"\r\n";
        $prefix .= "Content-Type: application/octet-stream\r\n\r\n";
        $tail = "\r\n--" . $boundary . "--\r\n";
        $baseUrl = (string) ($a['BaseURL'] ?? '');
        if ($baseUrl === '') {
            throw new \RuntimeException('missing S3 BaseURL');
        }
        $fileSize = (int) filesize($sourceFile);
        $totalLen = strlen($prefix) + $fileSize + strlen($tail);
        $headers = [
            'ngsw-bypass: 1',
            'Content-Type: multipart/form-data; boundary=' . $boundary,
            'Content-Length: ' . $totalLen,
            'Expect:',
        ];
        $ch = curl_init($baseUrl);
        if ($ch === false) {
            throw new \RuntimeException('failed to init curl');
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            curl_close($ch);
            throw new \RuntimeException('failed to open upload file');
        }
        $stage = 0;
        $offset = 0;
        $state = ['prefix' => $prefix, 'tail' => $tail, 'fh' => $fh, 'stage' => 0, 'off' => 0];
        $readCb = static function ($ch, $fd, int $length) use (&$state): string {
            $out = '';
            while ($out === '' && $state['stage'] < 3) {
                if ($state['stage'] === 0) {
                    $remain = substr($state['prefix'], $state['off']);
                    if ($remain === '') {
                        $state['stage'] = 1;
                        $state['off'] = 0;
                        continue;
                    }
                    $take = substr($remain, 0, $length);
                    $state['off'] += strlen($take);
                    $out = $take;
                } elseif ($state['stage'] === 1) {
                    $data = fread($state['fh'], $length);
                    if ($data === false || $data === '') {
                        if (feof($state['fh'])) {
                            $state['stage'] = 2;
                            $state['off'] = 0;
                            continue;
                        }
                        break;
                    }
                    $out = $data;
                } else {
                    $remain = substr($state['tail'], $state['off']);
                    if ($remain === '') {
                        $state['stage'] = 3;
                        break;
                    }
                    $take = substr($remain, 0, $length);
                    $state['off'] += strlen($take);
                    $out = $take;
                }
            }
            return $out;
        };
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILESIZE => $totalLen,
            CURLOPT_READFUNCTION => $readCb,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        fclose($fh);
        curl_close($ch);
        if ($res === false) {
            throw new \RuntimeException('upload failed: ' . $err);
        }
        if ($status !== 204) {
            throw new \RuntimeException('upload failed with status code ' . $status);
        }
    }

    /** @return array<string,mixed> */
    private function setUploadFile3(string $name, string $parentId, string $checksum, int $size, int $mtime): array
    {
        $query = 'mutation SetUploadFile3($Token: String!, $FileInfos: [FileInfoUpload3]!) {
    setUploadFile3(Token: $Token, FileInfos: $FileInfos)
  }';
        $creation = $mtime > 0 ? $mtime * 1000 : (int) (microtime(true) * 1000);
        $variables = [
            'Token' => $this->accessToken,
            'FileInfos' => [[
                'Checksum' => $checksum,
                'CreationTime' => (string) $creation,
                'Name' => $name,
                'ParentID' => $parentId,
                'Size' => (string) $size,
            ]],
        ];
        return $this->apiCall('SetUploadFile3', $query, $variables);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        $checksum = $this->checkSum($sourceFile);
        $auths = $this->getBucketWriteAuth4($parentId, $name, $checksum, $size);
        if ($auths === []) {
            throw new \RuntimeException('empty bucket write auth response');
        }
        $err = $auths[0]['Error'] ?? null;
        if ($err !== 'Already exist!') {
            $this->uploadS3($auths[0], $sourceFile, $name, $checksum);
        }
        $data = $this->setUploadFile3($name, $parentId, $checksum, $size, $mtime);
        if (($data['setUploadFile3'] ?? false) !== true) {
            throw new \RuntimeException('setUploadFile3 failed: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    public function details(): ?array
    {
        $quota = $this->getUserInfo();
        $usedRaw = (string) ($quota['UsedQuota'] ?? '');
        $totalRaw = (string) ($quota['TotalQuota'] ?? '');
        if (!is_numeric($usedRaw)) {
            throw new \RuntimeException('failed to parse used quota');
        }
        if (!is_numeric($totalRaw)) {
            throw new \RuntimeException('failed to parse total quota');
        }
        $used = (int) $usedRaw;
        $total = (int) $totalRaw;
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }
}
