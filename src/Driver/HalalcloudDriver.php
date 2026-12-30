<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/halalcloud (HalalCloud public gRPC API).
 *
 * The upstream driver uses grpc-go against grpcuserapi.2dland.cn. This port
 * speaks unary gRPC over HTTP/2 with curl and a small protobuf wire codec
 * (see HalalcloudProto / HalalcloudCid helpers).
 *
 * Features: refresh-token session bootstrap, automatic re-auth on
 * UNAUTHENTICATED "invalid accesstoken", paginated listing, slice download
 * streaming (XOR decryption + CID verification), mkdir/move/rename/copy/
 * delete, and S3 upload-token based Put.
 *
 * Notes:
 *  - Uploads are sequential rather than concurrent (`upload_thread` is kept
 *    for configuration compatibility).
 *  - Rotated tokens stay in memory only.
 */
final class HalalcloudDriver extends AbstractDriver
{
    private const HOST = 'grpcuserapi.2dland.cn';
    private const DEFAULT_APP_ID = 'alist/10001';
    private const DEFAULT_APP_VERSION = '1.0.0';
    private const DEFAULT_APP_SECRET = 'bR4SJwOkvnG5WvVJ';

    private string $rootFolder = '/';
    private string $refreshToken = '';
    private string $accessToken = '';
    private int $accessExpires = 0;
    private int $refreshExpires = 0;
    private string $appId = self::DEFAULT_APP_ID;
    private string $appVersion = self::DEFAULT_APP_VERSION;
    private string $appSecret = self::DEFAULT_APP_SECRET;
    private int $uploadThread = 3;
    private string $userIdentity = '';

    public static function info(): array
    {
        return self::metaInfo('HalalCloud');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $thread = (int) ($this->addition['upload_thread'] ?? 3);
        if ($thread < 1 || $thread > 32) {
            $thread = 3;
        }
        $this->uploadThread = $thread;
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $appId = trim((string) ($this->addition['app_id'] ?? ''));
        $this->appId = $appId !== '' ? $appId : self::DEFAULT_APP_ID;
        $appVersion = trim((string) ($this->addition['app_version'] ?? ''));
        $this->appVersion = $appVersion !== '' ? $appVersion : self::DEFAULT_APP_VERSION;
        $appSecret = trim((string) ($this->addition['app_secret'] ?? ''));
        $this->appSecret = $appSecret !== '' ? $appSecret : self::DEFAULT_APP_SECRET;
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));

        if ($this->refreshToken === '' || !$this->isLogin()) {
            $this->newAuthServiceWithOauth();
        }
    }

    private function apiPath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private function msToSec(int $value): int
    {
        if ($value <= 0) {
            return 0;
        }
        if ($value > 100000000000) {
            return intdiv($value, 1000);
        }
        return $value;
    }

    /**
     * Perform a raw unary gRPC call and return the protobuf response message.
     */
    private function grpcRaw(string $service, string $method, string $message, int $timeout = 60): string
    {
        $fullMethod = '/v6.services.pub.' . $service . '/' . $method;
        $timestamp = (string) ((int) floor(microtime(true) * 1000));
        $buffered = $fullMethod . $timestamp . $this->appId . $this->appVersion;
        $headers = [
            'content-type' => 'application/grpc',
            'te' => 'trailers',
            'timestamp' => $timestamp,
            'appid' => $this->appId,
            'appversion' => $this->appVersion,
            'grpc-timeout' => $timeout . 'S',
        ];
        if ($this->accessToken !== '') {
            $authorization = 'Bearer ' . $this->accessToken;
            $buffered .= $authorization;
            $headers['authorization'] = $authorization;
        }
        $buffered .= $this->appSecret;
        $headers['sign'] = md5($buffered);

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $headerLines[] = 'Expect:';

        $frame = "\x00" . pack('N', strlen($message)) . $message;
        $url = 'https://' . self::HOST . $fullMethod;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('failed to init curl');
        }
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $frame,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTP_VERSION => defined('CURL_HTTP_VERSION_2_0') ? CURL_HTTP_VERSION_2_0 : CURL_HTTP_VERSION_2TLS,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'grpc-php/1.0',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $val = trim(substr($line, $pos + 1));
                    $respHeaders[$name] = $val;
                }
                return strlen($line);
            },
        ];
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('grpc request failed: ' . $err);
        }
        $body = (string) $body;
        $grpcStatus = $respHeaders['grpc-status'] ?? '';
        $grpcMessage = rawurldecode((string) ($respHeaders['grpc-message'] ?? ''));
        if ($grpcStatus === '' && $httpStatus >= 400) {
            throw new \RuntimeException('grpc[' . $httpStatus . ']: http status ' . $httpStatus . ' ' . substr($body, 0, 200));
        }
        if ($grpcStatus !== '' && $grpcStatus !== '0') {
            throw new \RuntimeException('grpc[' . $grpcStatus . ']: ' . $grpcMessage);
        }
        // Decode the unary gRPC frame.
        $offset = 0;
        $len = strlen($body);
        if ($len < 5) {
            if ($grpcStatus === '0') {
                return '';
            }
            throw new \RuntimeException('grpc[13]: empty response (http ' . $httpStatus . ')');
        }
        $compressed = ord($body[0]);
        if ($compressed !== 0) {
            throw new \RuntimeException('grpc[12]: compressed responses are not supported');
        }
        $size = unpack('N', substr($body, 1, 4))[1];
        return substr($body, 5, $size);
    }

    private function grpcCall(string $service, string $method, string $message, bool $allowRefresh = true): string
    {
        try {
            return $this->grpcRaw($service, $method, $message);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if ($allowRefresh
                && str_starts_with($msg, 'grpc[16]:')
                && stripos($msg, 'invalid accesstoken') !== false
                && $this->refreshToken !== '') {
                $this->refreshAccessToken();
                return $this->grpcRaw($service, $method, $message);
            }
            throw $e;
        }
    }

    private function refreshAccessToken(): void
    {
        // PubUser.Refresh(Token{refresh_token=6})
        $req = HalalcloudProto::str(6, $this->refreshToken);
        $resp = $this->grpcRaw('PubUser', 'Refresh', $req);
        $fields = HalalcloudProto::parse($resp);
        $accessToken = HalalcloudProto::firstString($fields, 5);
        $refreshToken = HalalcloudProto::firstString($fields, 6);
        if ($accessToken !== '') {
            $this->accessToken = $accessToken;
            $this->accessExpires = HalalcloudProto::firstInt($fields, 8);
            if ($refreshToken !== '') {
                $this->refreshToken = $refreshToken;
            }
            $this->refreshExpires = HalalcloudProto::firstInt($fields, 9);
            $this->persistAddition(['refresh_token' => $this->refreshToken, 'access_token' => $this->accessToken]);
        }
    }

    private function isLogin(): bool
    {
        // PubUser.Get(User{identity=""}) => empty message.
        $resp = $this->grpcCall('PubUser', 'Get', '');
        $fields = HalalcloudProto::parse($resp);
        $identity = HalalcloudProto::firstString($fields, 1);
        if ($identity === '' && HalalcloudProto::firstString($fields, 7) === '' && HalalcloudProto::firstInt($fields, 5) === 0) {
            return false;
        }
        $this->userIdentity = $identity;
        return true;
    }

    private function newAuthServiceWithOauth(): void
    {
        $state = $this->uuid();
        $loginReq = HalalcloudProto::int(8, 2) . HalalcloudProto::str(10, $state);
        $resp = $this->grpcRaw('PubUser', 'CreateAuthToken', $loginReq, 30);
        $fields = HalalcloudProto::parse($resp);
        $url = HalalcloudProto::firstString($fields, 1);
        if ($url !== '') {
            throw new \RuntimeException('need verify: <a target="_blank" href="' . $url . '">Click Here</a>');
        }
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @param array<string,mixed> $f */
    private function encodeFile(array $f): string
    {
        $m = '';
        if (!empty($f['identity'])) {
            $m .= HalalcloudProto::str(1, (string) $f['identity']);
        }
        if (!empty($f['parent'])) {
            $m .= HalalcloudProto::str(3, (string) $f['parent']);
        }
        if (!empty($f['name'])) {
            $m .= HalalcloudProto::str(4, (string) $f['name']);
        }
        if (!empty($f['path'])) {
            $m .= HalalcloudProto::str(5, (string) $f['path']);
        }
        if (!empty($f['mime_type'])) {
            $m .= HalalcloudProto::str(6, (string) $f['mime_type']);
        }
        if (!empty($f['size'])) {
            $m .= HalalcloudProto::int(7, (int) $f['size']);
        }
        if (!empty($f['type'])) {
            $m .= HalalcloudProto::int(8, (int) $f['type']);
        }
        if (!empty($f['create_ts'])) {
            $m .= HalalcloudProto::int(9, (int) $f['create_ts']);
        }
        if (!empty($f['update_ts'])) {
            $m .= HalalcloudProto::int(10, (int) $f['update_ts']);
        }
        if (!empty($f['deleted'])) {
            $m .= HalalcloudProto::bool(12, true);
        }
        if (!empty($f['dir'])) {
            $m .= HalalcloudProto::bool(13, true);
        }
        if (!empty($f['content_identity'])) {
            $m .= HalalcloudProto::str(24, (string) $f['content_identity']);
        }
        if (!empty($f['store_type'])) {
            $m .= HalalcloudProto::int(26, (int) $f['store_type']);
        }
        return $m;
    }

    /** @return array<string,mixed> */
    private function decodeFile(string $raw): array
    {
        $fields = HalalcloudProto::parse($raw);
        return [
            'identity' => HalalcloudProto::firstString($fields, 1),
            'parent' => HalalcloudProto::firstString($fields, 3),
            'name' => HalalcloudProto::firstString($fields, 4),
            'path' => HalalcloudProto::firstString($fields, 5),
            'mime_type' => HalalcloudProto::firstString($fields, 6),
            'size' => HalalcloudProto::firstInt($fields, 7),
            'type' => HalalcloudProto::firstInt($fields, 8),
            'create_ts' => HalalcloudProto::firstInt($fields, 9),
            'update_ts' => HalalcloudProto::firstInt($fields, 10),
            'deleted' => HalalcloudProto::firstBool($fields, 12),
            'dir' => HalalcloudProto::firstBool($fields, 13),
            'content_identity' => HalalcloudProto::firstString($fields, 24),
            'store_type' => HalalcloudProto::firstInt($fields, 26),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function listRaw(string $internalDir): array
    {
        $apiDir = $this->apiPath($internalDir);
        $token = '';
        $files = [];
        $safety = 0;
        while (true) {
            $parent = HalalcloudProto::str(5, $apiDir);
            $listInfo = HalalcloudProto::int(2, 100);
            if ($token !== '') {
                $listInfo .= HalalcloudProto::str(1, $token);
            }
            $req = HalalcloudProto::msg(1, $parent) . HalalcloudProto::msg(3, $listInfo);
            $resp = $this->grpcCall('PubUserFile', 'List', $req);
            $fields = HalalcloudProto::parse($resp);
            foreach (HalalcloudProto::allMessages($fields, 1) as $rawFile) {
                $files[] = $this->decodeFile($rawFile);
            }
            $nextToken = '';
            $infoRaw = HalalcloudProto::firstMessage($fields, 2);
            if ($infoRaw !== null) {
                $nextToken = HalalcloudProto::firstString(HalalcloudProto::parse($infoRaw), 1);
            }
            if ($nextToken === '' || ++$safety > 10000) {
                break;
            }
            $token = $nextToken;
        }
        return $files;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['identity'] ?? '');
        $obj->name = (string) ($f['name'] ?? Path::base($internalPath));
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = !empty($f['dir']);
        $obj->modified = $this->msToSec((int) ($f['update_ts'] ?? 0));
        $obj->created = $this->msToSec((int) ($f['create_ts'] ?? 0));
        if ($obj->created === 0) {
            $obj->created = $obj->modified;
        }
        $obj->path = $internalPath;
        $obj->provider = 'HalalCloud';
        return $obj;
    }

    /** @return array<string,mixed>|null */
    private function resolveFileRaw(string $internalPath): ?array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return ['identity' => '', 'name' => '', 'path' => $this->apiPath('/'), 'dir' => true, 'size' => 0];
        }
        $parent = Path::dir($internalPath);
        $name = Path::base($internalPath);
        try {
            $files = $this->listRaw($parent);
        } catch (\Throwable) {
            return null;
        }
        foreach ($files as $f) {
            if (($f['name'] ?? '') === $name) {
                return $f;
            }
        }
        return null;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $files = $this->listRaw($dir);
        $out = [];
        foreach ($files as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->fileToObj($f, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'HalalCloud';
            $obj->path = '/';
            return $obj;
        }
        $raw = $this->resolveFileRaw($path);
        if ($raw === null) {
            throw new \RuntimeException('object not found');
        }
        return $this->fileToObj($raw, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $raw = $this->resolveFileRaw($path);
        $identity = $file->id !== '' ? $file->id : (string) ($raw['identity'] ?? '');
        $fileMsg = '';
        $fileMsg .= $identity !== '' ? HalalcloudProto::str(1, $identity) : '';
        if ($file->name !== '') {
            $fileMsg .= HalalcloudProto::str(4, $file->name);
        }
        $fileMsg .= HalalcloudProto::str(5, $this->apiPath($path));
        if ($file->size > 0) {
            $fileMsg .= HalalcloudProto::int(7, $file->size);
        }
        if (!empty($raw['content_identity'])) {
            $fileMsg .= HalalcloudProto::str(24, (string) $raw['content_identity']);
        }
        if (!empty($raw['store_type'])) {
            $fileMsg .= HalalcloudProto::int(26, (int) $raw['store_type']);
        }
        $parseResp = $this->grpcCall('PubUserFile', 'ParseFileSlice', $fileMsg);
        $pf = HalalcloudProto::parse($parseResp);
        $rawNodes = HalalcloudProto::allStrings($pf, 3);
        $fileSize = HalalcloudProto::firstInt($pf, 4);
        if ($fileSize <= 0) {
            $fileSize = $file->size;
        }
        $sizeRecords = [];
        foreach (HalalcloudProto::allMessages($pf, 5) as $rawSize) {
            $sf = HalalcloudProto::parse($rawSize);
            $sizeRecords[] = [
                'start' => HalalcloudProto::firstInt($sf, 1),
                'end' => HalalcloudProto::firstInt($sf, 2),
                'size' => HalalcloudProto::firstInt($sf, 3),
            ];
        }
        $sha1 = HalalcloudProto::firstString($pf, 6);
        $addresses = [];
        $expireAt = 0;
        $count = count($rawNodes);
        for ($start = 0; $start < $count; $start += 200) {
            $slice = array_slice($rawNodes, $start, 200);
            $req = '';
            foreach ($slice as $node) {
                $req .= HalalcloudProto::str(1, $node);
            }
            $req .= HalalcloudProto::int(2, 1);
            $addrResp = $this->grpcCall('PubUserFile', 'GetSliceDownloadAddress', $req);
            $af = HalalcloudProto::parse($addrResp);
            $expireAt = HalalcloudProto::firstInt($af, 2);
            foreach (HalalcloudProto::allMessages($af, 1) as $rawAddr) {
                $df = HalalcloudProto::parse($rawAddr);
                $addresses[] = [
                    'identity' => HalalcloudProto::firstString($df, 1),
                    'download_address' => HalalcloudProto::firstString($df, 2),
                    'download_token' => HalalcloudProto::firstString($df, 3),
                    'encrypt' => HalalcloudProto::firstInt($df, 4),
                    'store_type' => HalalcloudProto::firstInt($df, 5),
                ];
            }
        }
        $chunkSizes = [];
        foreach ($sizeRecords as $rec) {
            $startIdx = (int) $rec['start'];
            $endIdx = (int) $rec['end'];
            if ($endIdx === 0) {
                $endIdx = $startIdx;
            }
            for ($j = $startIdx; $j <= $endIdx; $j++) {
                $chunkSizes[] = (int) $rec['size'];
            }
        }
        if ($chunkSizes === [] && $fileSize > 0) {
            $chunkSizes[] = $fileSize;
        }
        $size = max(0, $fileSize);
        $streamFn = function (int $start, int $length, callable $emit) use ($addresses, $chunkSizes, $size, $sha1): void {
            $chunkOffsets = [];
            $acc = 0;
            foreach ($chunkSizes as $idx => $cs) {
                $chunkOffsets[$idx] = $acc;
                $acc += $cs;
            }
            $cache = [];
            $fetch = function (int $idx) use (&$cache, $addresses): string {
                if (isset($cache[$idx])) {
                    return $cache[$idx];
                }
                $addr = $addresses[$idx] ?? null;
                if ($addr === null || ($addr['download_address'] ?? '') === '') {
                    throw new \RuntimeException('missing slice download address for chunk ' . $idx);
                }
                $url = (string) $addr['download_address'];
                $body = null;
                $lastErr = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = Http::request('GET', $url, null, [], ['timeout' => 60]);
                        if ($res['status'] !== 200) {
                            throw new \RuntimeException('bad status: ' . $res['status'] . ', body: ' . substr($res['body'], 0, 200));
                        }
                        $body = $res['body'];
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        usleep(1000000);
                    }
                }
                if ($body === null) {
                    throw new \RuntimeException($lastErr !== '' ? $lastErr : 'failed to fetch slice');
                }
                $enc = ((int) ($addr['encrypt'] ?? 0)) & 0xff;
                if ($enc > 0 && $body !== '') {
                    $body = $body ^ str_repeat(chr($enc), strlen($body));
                }
                if ((int) ($addr['store_type'] ?? 0) !== 10) {
                    $cid = (string) ($addr['identity'] ?? '');
                    try {
                        $ok = HalalcloudCid::verify($cid, $body);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException('bad cid: ' . $cid . ': ' . $e->getMessage());
                    }
                    if (!$ok) {
                        throw new \RuntimeException('bad cid: ' . $cid);
                    }
                }
                $cache[$idx] = $body;
                return $body;
            };
            $end = ($length < 0 || $start + $length >= $size) ? $size : min($size, $start + $length);
            $pos = max(0, $start);
            while ($pos < $end) {
                // Find chunk containing $pos.
                $chunkIdx = -1;
                foreach ($chunkOffsets as $idx => $off) {
                    $cs = $chunkSizes[$idx];
                    if ($pos >= $off && $pos < $off + $cs) {
                        $chunkIdx = $idx;
                        break;
                    }
                }
                if ($chunkIdx < 0) {
                    // Fallback: advance to next chunk boundary or stop.
                    break;
                }
                $chunk = $fetch($chunkIdx);
                $off = $chunkOffsets[$chunkIdx];
                $localStart = $pos - $off;
                $take = min($end - $pos, $chunkSizes[$chunkIdx] - $localStart, strlen($chunk) - $localStart);
                if ($take <= 0) {
                    break;
                }
                $emit(substr($chunk, $localStart, $take));
                $pos += $take;
            }
        };
        return [
            'kind' => 'stream',
            'size' => $size,
            'contentType' => 'application/octet-stream',
            'stream' => $streamFn,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentApi = $this->apiPath($parentDir);
        if (str_starts_with($name, '/')) {
            $newDir = Path::fixAndClean($name);
        } else {
            $newDir = Path::fixAndClean(rtrim($parentApi, '/') . '/' . $name);
        }
        $req = HalalcloudProto::str(5, $newDir);
        $this->grpcCall('PubUserFile', 'Create', $req);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $srcRaw = $this->resolveFileRaw($srcPath);
        $dstRaw = $this->resolveFileRaw($dstDir);
        $src = HalalcloudProto::str(1, (string) ($srcRaw['identity'] ?? '')) . HalalcloudProto::str(5, $this->apiPath($srcPath));
        $dst = HalalcloudProto::str(1, (string) ($dstRaw['identity'] ?? '')) . HalalcloudProto::str(5, $this->apiPath($dstDir));
        $req = HalalcloudProto::msg(1, $src, true) . HalalcloudProto::msg(2, $dst, true);
        $this->grpcCall('PubUserFile', 'Move', $req);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $raw = $this->resolveFileRaw($path);
        $newPathInternal = Path::join(Path::dir($path), $newName);
        $newApiPath = $this->apiPath($newPathInternal);
        $file = '';
        $file .= HalalcloudProto::str(1, (string) ($raw['identity'] ?? ''));
        $file .= HalalcloudProto::str(5, $newApiPath);
        $file .= HalalcloudProto::str(4, $newName);
        $this->grpcCall('PubUserFile', 'Rename', $file);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $srcRaw = $this->resolveFileRaw($srcPath);
        $dstRaw = $this->resolveFileRaw($dstDir);
        $id = (string) ($srcRaw['identity'] ?? '');
        $sourcePath = $id !== '' ? '' : $this->apiPath($srcPath);
        $src = HalalcloudProto::str(1, $id) . HalalcloudProto::str(5, $sourcePath);
        $dst = HalalcloudProto::str(1, (string) ($dstRaw['identity'] ?? '')) . HalalcloudProto::str(5, $this->apiPath($dstDir));
        $req = HalalcloudProto::msg(1, $src, true) . HalalcloudProto::msg(2, $dst, true);
        $this->grpcCall('PubUserFile', 'Copy', $req);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $raw = $this->resolveFileRaw($path);
        $src = HalalcloudProto::str(1, (string) ($raw['identity'] ?? '')) . HalalcloudProto::str(5, $this->apiPath($path));
        $req = HalalcloudProto::msg(1, $src, true);
        $this->grpcCall('PubUserFile', 'Delete', $req);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $remotePath = $this->apiPath(Path::join($dstDir, $name));
        $req = HalalcloudProto::str(5, $remotePath);
        $resp = $this->grpcCall('PubUserFile', 'CreateUploadToken', $req);
        $f = HalalcloudProto::parse($resp);
        $token = HalalcloudProto::firstString($f, 1);
        $accessKey = HalalcloudProto::firstString($f, 10);
        $secretKey = HalalcloudProto::firstString($f, 11);
        $bucket = HalalcloudProto::firstString($f, 12);
        $region = HalalcloudProto::firstString($f, 13);
        $endpoint = HalalcloudProto::firstString($f, 14);
        $key = HalalcloudProto::firstString($f, 15);
        if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
            throw new \RuntimeException('invalid upload token response');
        }
        $endpoint = $this->prefixS3Host($endpoint);
        if ($key === '') {
            $key = ltrim($remotePath, '/');
        }
        $this->s3Upload($endpoint, $bucket, $key, $region !== '' ? $region : 'us-east-1', $accessKey, $secretKey, $token, $sourceFile);
    }

    private function prefixS3Host(string $endpoint): string
    {
        $u = parse_url($endpoint);
        if (!is_array($u) || empty($u['host'])) {
            throw new \RuntimeException('invalid upload endpoint: ' . $endpoint);
        }
        $scheme = $u['scheme'] ?? 'https';
        $host = 's3.' . $u['host'];
        $port = isset($u['port']) ? ':' . $u['port'] : '';
        $path = rtrim($u['path'] ?? '', '/');
        return $scheme . '://' . $host . $port . $path;
    }

    private function s3Upload(string $endpoint, string $bucket, string $key, string $region, string $accessKey, string $secretKey, string $sessionToken, string $sourceFile): void
    {
        $size = (int) filesize($sourceFile);
        $endpoint = rtrim($endpoint, '/');
        $encodedBucket = rawurlencode($bucket);
        $encodedKey = Path::encodePath(ltrim($key, '/'));
        $baseUrl = $endpoint . '/' . $encodedBucket . '/' . $encodedKey;
        $partSize = 5 * 1024 * 1024;
        if ($size <= $partSize) {
            $body = (string) file_get_contents($sourceFile);
            $res = $this->s3Request('PUT', $baseUrl, [], $body, ['Content-Type' => 'application/octet-stream'], $region, $accessKey, $secretKey, $sessionToken);
            if ($res['status'] < 200 || $res['status'] >= 300) {
                throw new \RuntimeException('s3 upload failed: ' . $res['status'] . ' ' . substr($res['body'], 0, 300));
            }
            return;
        }
        // Multipart upload.
        $init = $this->s3Request('POST', $baseUrl, ['uploads' => ''], '', [], $region, $accessKey, $secretKey, $sessionToken);
        if ($init['status'] < 200 || $init['status'] >= 300) {
            throw new \RuntimeException('s3 create multipart failed: ' . $init['status'] . ' ' . substr($init['body'], 0, 300));
        }
        $uploadId = '';
        if (preg_match('#<UploadId>(.*?)</UploadId>#s', $init['body'], $m)) {
            $uploadId = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        if ($uploadId === '') {
            throw new \RuntimeException('s3 create multipart returned no upload id');
        }
        $parts = [];
        $fh = fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $partNumber = 1;
            $offset = 0;
            while ($offset < $size) {
                $chunk = fread($fh, min($partSize, $size - $offset));
                if ($chunk === false || $chunk === '') {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $offset += strlen($chunk);
                $res = $this->s3Request('PUT', $baseUrl, ['partNumber' => (string) $partNumber, 'uploadId' => $uploadId], $chunk, [], $region, $accessKey, $secretKey, $sessionToken);
                if ($res['status'] < 200 || $res['status'] >= 300) {
                    throw new \RuntimeException('s3 upload part failed: ' . $res['status'] . ' ' . substr($res['body'], 0, 300));
                }
                $etag = $res['headers']['etag'] ?? '';
                if ($etag === '') {
                    throw new \RuntimeException('s3 upload part returned no etag');
                }
                $parts[] = ['number' => $partNumber, 'etag' => $etag];
                $partNumber++;
            }
        } finally {
            fclose($fh);
        }
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $p) {
            $xml .= '<Part><PartNumber>' . $p['number'] . '</PartNumber><ETag>' . $p['etag'] . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $done = $this->s3Request('POST', $baseUrl, ['uploadId' => $uploadId], $xml, ['Content-Type' => 'application/xml'], $region, $accessKey, $secretKey, $sessionToken);
        if ($done['status'] < 200 || $done['status'] >= 300) {
            throw new \RuntimeException('s3 complete multipart failed: ' . $done['status'] . ' ' . substr($done['body'], 0, 300));
        }
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function s3Request(string $method, string $url, array $query, string $body, array $headers, string $region, string $accessKey, string $secretKey, string $sessionToken): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \RuntimeException('invalid s3 url');
        }
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = $parts['path'] ?? '/';
        $payloadHash = hash('sha256', $body);
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $hdrs = $headers;
        $hdrs['Host'] = $host;
        $hdrs['x-amz-date'] = $amzDate;
        $hdrs['x-amz-content-sha256'] = $payloadHash;
        if ($sessionToken !== '') {
            $hdrs['x-amz-security-token'] = $sessionToken;
        }
        $lower = [];
        foreach ($hdrs as $k => $v) {
            $lower[strtolower($k)] = trim(preg_replace('/\s+/', ' ', $v) ?? $v);
        }
        ksort($lower);
        $canonicalHeaders = '';
        foreach ($lower as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
        }
        $signedHeaders = implode(';', array_keys($lower));
        $canonicalQuery = '';
        if ($query !== []) {
            $qenc = [];
            foreach ($query as $k => $v) {
                $qenc[] = [rawurlencode((string) $k), rawurlencode((string) $v)];
            }
            usort($qenc, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
            $canonicalQuery = implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $qenc));
        }
        $canonicalRequest = $method . "\n" . $path . "\n" . $canonicalQuery . "\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $auth = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $sendHeaders = $hdrs;
        $sendHeaders['Authorization'] = $auth;
        // Build URL with query string.
        $fullUrl = $scheme . '://' . $host . $path;
        if ($canonicalQuery !== '') {
            $fullUrl .= '?' . $canonicalQuery;
        }
        return Http::request($method, $fullUrl, $body !== '' ? $body : null, $sendHeaders, ['timeout' => 300]);
    }

    public function details(): ?array
    {
        return null;
    }
}
