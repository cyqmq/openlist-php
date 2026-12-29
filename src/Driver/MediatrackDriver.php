<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/mediatrack (MediaTrack media asset API + COS upload).
 */
final class MediatrackDriver extends AbstractDriver
{
    private const KAYLE = 'https://kayle.api.mediatrack.cn';
    private const KAYN = 'https://kayn.api.mediatrack.cn';
    private const JAYCE = 'https://jayce.api.mediatrack.cn';

    private string $accessToken = '';
    private string $projectId = '';
    private string $rootId = '0';
    private string $orderBy = 'title';
    private bool $orderDesc = false;

    public static function info(): array
    {
        return self::metaInfo('MediaTrack');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->accessToken = $this->addStr('access_token');
        $this->projectId = $this->addStr('project_id');
        $root = trim($this->addStr('root_folder_id'));
        $this->rootId = $root === '' ? '0' : $root;
        $this->orderBy = $this->addStr('order_by', 'title');
        $this->orderDesc = $this->addBool('order_desc', false);
        $this->request(self::KAYLE . '/users', 'GET');
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $query
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $body = null, array $query = []): array
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $headers = ['Authorization' => 'Bearer ' . $this->accessToken];
        $opts = ['timeout' => 120];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $res = Http::request($method, $url, $body, $headers, $opts);
        } else {
            $res = Http::request($method, $url, null, $headers, $opts);
        }
        $json = $res['json'];
        if (!is_array($json)) {
            $json = json_decode($res['body'], true);
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            $msg = is_array($json) ? (string) ($json['message'] ?? $res['body']) : $res['body'];
            throw new \RuntimeException('mediatrack request failed: ' . mb_substr($msg, 0, 500));
        }
        if (!is_array($json)) {
            throw new \RuntimeException('mediatrack invalid response: ' . mb_substr($res['body'], 0, 300));
        }
        if (isset($json['status']) && (string) $json['status'] !== 'SUCCESS') {
            throw new \RuntimeException((string) ($json['message'] ?? 'mediatrack request failed'));
        }
        return $json;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parentId): array
    {
        $sort = '';
        if ($this->orderBy !== '') {
            $sort = ($this->orderDesc ? '-' : '') . $this->orderBy;
        }
        $url = self::JAYCE . '/v4/assets/' . rawurlencode($parentId) . '/children';
        $files = [];
        $page = 1;
        while (true) {
            $resp = $this->request($url, 'GET', null, ['page' => (string) $page, 'size' => '50', 'sort' => $sort]);
            $assets = $resp['data']['assets'] ?? [];
            if (!is_array($assets) || $assets === []) {
                break;
            }
            foreach ($assets as $a) {
                if (is_array($a)) {
                    $files[] = $a;
                }
            }
            $page++;
        }
        return $files;
    }

    private function resolvePath(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootId;
        }
        $cur = $this->rootId;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $found = null;
            foreach ($this->getFiles($cur) as $f) {
                if ((string) ($f['title'] ?? '') === $seg) {
                    $found = (string) ($f['id'] ?? '');
                    break;
                }
            }
            if ($found === null || $found === '') {
                throw new \RuntimeException('object not found: ' . $path);
            }
            $cur = $found;
        }
        return $cur;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parentId = $this->resolvePath($dir);
        $files = $this->getFiles($parentId);
        $out = [];
        foreach ($files as $f) {
            $title = (string) ($f['title'] ?? '');
            if ($title === '') {
                continue;
            }
            $o = new Obj();
            $o->id = (string) ($f['id'] ?? '');
            $o->name = $title;
            $o->path = Path::join($dir, $title);
            $o->size = (int) ($f['size'] ?? 0);
            $o->isDir = !is_array($f['file'] ?? null);
            $o->modified = Util::parseTime($f['updated_at'] ?? null);
            $o->created = Util::parseTime($f['created_at'] ?? null);
            if (is_array($f['file'] ?? null) && !empty($f['file']['cover'])) {
                $o->thumb = 'https://nano.mtres.cn/' . (string) $f['file']['cover'];
            }
            $o->provider = 'MediaTrack';
            $out[] = $o;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->id = $this->rootId;
            $o->path = '/';
            $o->provider = 'MediaTrack';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $url = self::KAYN . '/v1/download_token/asset?' . http_build_query([
            'asset_id' => $file->id,
            'source_type' => 'project',
            'password' => '',
            'source_id' => $this->projectId,
        ]);
        $resp = $this->request($url, 'GET');
        $token = (string) ($resp['data']['token'] ?? '');
        $redirectUrl = self::KAYN . '/v1/download/redirect?token=' . rawurlencode($token);
        $res = Http::request('GET', $redirectUrl, null, ['Authorization' => 'Bearer ' . $this->accessToken], ['follow' => false, 'timeout' => 60]);
        $final = $redirectUrl;
        if ($res['status'] === 302 && !empty($res['headers']['location'])) {
            $final = (string) $res['headers']['location'];
        }
        return ['kind' => 'redirect', 'url' => $final];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolvePath($parentDir);
        $this->request(self::JAYCE . '/v3/assets/' . rawurlencode($parentId) . '/children', 'POST', [
            'type' => 1,
            'title' => $name,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcId = $this->resolvePath($srcPath);
        $dstId = $this->resolvePath($dstDir);
        $this->request(self::JAYCE . '/v4/assets/batch/move', 'POST', [
            'parent_id' => $dstId,
            'ids' => [$srcId],
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $id = $this->resolvePath($path);
        $this->request(self::JAYCE . '/v3/assets/' . rawurlencode($id), 'PUT', ['title' => $newName]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcId = $this->resolvePath($srcPath);
        $dstId = $this->resolvePath($dstDir);
        $this->request(self::JAYCE . '/v4/assets/batch/clone', 'POST', [
            'parent_id' => $dstId,
            'ids' => [$srcId],
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $parentId = $this->resolvePath(Path::dir($path));
        $id = $this->resolvePath($path);
        $this->request(self::JAYCE . '/v4/assets/batch/delete', 'DELETE', [
            'origin_id' => $parentId,
            'ids' => [$id],
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolvePath($dstDir);
        $uuid = self::uuid4();
        $src = 'assets/' . $uuid;
        $resp = $this->request(self::JAYCE . '/v3/storage/tokens/asset', 'GET', null, ['src' => $src]);
        $data = $resp['data'] ?? [];
        $cred = $data['credentials'] ?? [];
        $bucket = (string) ($data['bucket'] ?? '');
        $object = (string) ($data['object'] ?? '');
        $region = (string) ($data['region'] ?? '');
        $secretId = (string) ($cred['TmpSecretId'] ?? '');
        $secretKey = (string) ($cred['TmpSecretKey'] ?? '');
        $token = (string) ($cred['Token'] ?? '');
        if ($bucket === '' || $object === '' || $secretId === '' || $secretKey === '') {
            throw new \RuntimeException('invalid upload credentials');
        }
        $this->uploadCos($sourceFile, $bucket, $object, $region, $secretId, $secretKey, $token);
        $mime = @mime_content_type($sourceFile);
        if (!is_string($mime) || $mime === '') {
            $mime = 'application/octet-stream';
        }
        $this->request(self::JAYCE . '/v3/assets/' . rawurlencode($dstId) . '/children', 'POST', [
            'category' => 0,
            'description' => $name,
            'hash' => md5_file($sourceFile),
            'mime' => $mime,
            'size' => filesize($sourceFile),
            'src' => $src,
            'title' => $name,
            'type' => 0,
        ]);
    }

    private static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function uploadCos(string $file, string $bucket, string $object, string $region, string $secretId, string $secretKey, string $token): void
    {
        $host = $bucket . '.cos.accelerate.myqcloud.com';
        $key = ltrim($object, '/');
        $encodedKey = Path::encodePath($key);
        $url = 'https://' . $host . '/' . $encodedKey;
        $payloadHash = hash_file('sha256', $file);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'x-amz-security-token' => $token,
        ];
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = "PUT\n/" . $encodedKey . "\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $auth = 'AWS4-HMAC-SHA256 Credential=' . $secretId . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $reqHeaders = [
            'Host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'x-amz-security-token' => $token,
            'Authorization' => $auth,
        ];
        $res = Http::request('PUT', $url, null, $reqHeaders, [
            'upload_file' => $file,
            'in_filesize' => (int) filesize($file),
            'timeout' => 0,
            'follow' => false,
        ]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('cos upload failed: status ' . $res['status'] . ' ' . mb_substr($res['body'], 0, 300));
        }
    }
}
