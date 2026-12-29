<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Fs\Fs;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\Path;
use OpenList\Support\S3Auth;
use OpenList\Support\Util;

/**
 * Built-in S3-compatible server mounted at /s3 (port of server/s3 + server/s3.go).
 *
 * Enabled by config.json:
 *   "s3": {"enable": true, "port": -1, "multipart_ttl": "24h"}
 * Credentials and buckets come from settings:
 *   s3_access_key_id, s3_secret_access_key, s3_buckets (JSON [{"name","path"}])
 *
 * Implements SigV4 (header + presigned query), SigV2 header auth, ListBuckets,
 * bucket/object HEAD/GET/PUT/DELETE, ListObjects v1/v2, CopyObject, DeleteMulti
 * and multipart uploads (Create/UploadPart/UploadPartCopy/Complete/Abort/List).
 */
final class S3ServerController
{
    private App $app;
    private const EMPTY_OBJECT_NAME = 'ThisIsAnEmptyFolderInTheS3Bucket';

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function handle(Request $request, bool $standalone = false): Response
    {
        $s3cfg = $this->app->config->get('s3', []);
        if (!is_array($s3cfg)) {
            $s3cfg = [];
        }
        if (empty($s3cfg['enable'])) {
            return Response::error('S3 server is not enabled', 403);
        }
        $port = array_key_exists('port', $s3cfg) ? (int) $s3cfg['port'] : 5246;
        if (!$standalone && $port !== -1) {
            return Response::error('S3 server bound to single port', 403);
        }

        $method = $request->method;
        $body = '';
        if (in_array($method, ['PUT', 'POST'], true)) {
            $body = $request->rawBody();
        }
        $credentials = $this->credentials();
        $auth = S3Auth::verify($request, $this->pathCandidates($request, $standalone), $body, $credentials);
        if (!$auth['ok']) {
            return $this->errorXml(403, $auth['code'], $auth['message'], $request);
        }
        if (!empty($auth['streaming']) && $body !== '') {
            $decoded = $this->decodeStreamingBody($body, $auth);
            if (is_string($decoded)) {
                $body = $decoded;
            } else {
                return $this->errorXml(403, $decoded[0], $decoded[1], $request);
            }
        }

        $this->cleanupUploads();

        $rel = $standalone ? $request->path : substr($request->path, 3);
        if ($rel === false || $rel === '') {
            $rel = '/';
        }
        if (!str_starts_with($rel, '/')) {
            $rel = '/' . $rel;
        }
        $trimmed = ltrim($rel, '/');
        if ($trimmed === '') {
            if ($method === 'GET' || $method === 'HEAD') {
                return $this->withRequestId($this->listBuckets(), $request);
            }
            return $this->errorXml(405, 'MethodNotAllowed', 'The specified method is not allowed against this resource.', $request);
        }
        $slash = strpos($trimmed, '/');
        if ($slash === false) {
            $bucketName = $trimmed;
            $key = '';
        } else {
            $bucketName = substr($trimmed, 0, $slash);
            $key = substr($trimmed, $slash + 1);
        }
        $bucket = $this->bucketByName($bucketName);
        if ($key === '' && $method === 'PUT') {
            return $this->withRequestId($this->createBucket($request, $bucketName, $bucket), $request);
        }
        if ($key === '' && $method === 'DELETE' && $bucket !== null) {
            return $this->withRequestId($this->deleteBucket($bucket, $request), $request);
        }
        if ($bucket === null) {
            return $this->errorXml(404, 'NoSuchBucket', 'The specified bucket does not exist', $request);
        }
        $q = $request->query;
        $resp = $this->route($request, $method, $bucket, $key, $q, $body);
        return $this->withRequestId($resp, $request);
    }

    private function route(Request $request, string $method, array $bucket, string $key, array $q, string $body): Response
    {
        $bucketName = (string) $bucket['name'];
        if ($key === '') {
            if ($method === 'HEAD') {
                return $this->headBucket($request, $bucket);
            }
            if ($method === 'GET') {
                if (array_key_exists('location', $q)) {
                    return $this->xmlResponse('<?xml version="1.0" encoding="UTF-8"?><LocationConstraint xmlns="http://s3.amazonaws.com/doc/2006-03-01/"></LocationConstraint>');
                }
                if (array_key_exists('uploads', $q)) {
                    return $this->listMultipartUploads($bucket);
                }
                return $this->listObjects($request, $bucket, $q);
            }
            if ($method === 'POST' && array_key_exists('delete', $q)) {
                return $this->deleteMulti($request, $bucket, $body);
            }
            if ($method === 'PUT' || $method === 'DELETE') {
                return $this->errorXml(501, 'NotImplemented', 'A header you provided implies functionality that is not implemented', $request);
            }
            return $this->errorXml(405, 'MethodNotAllowed', 'The specified method is not allowed against this resource.', $request);
        }

        if ($method === 'POST' && array_key_exists('uploads', $q)) {
            return $this->createMultipartUpload($request, $bucket, $key);
        }
        if (isset($q['uploadId']) && $q['uploadId'] !== '') {
            $uploadId = (string) $q['uploadId'];
            if ($method === 'PUT' && isset($q['partNumber'])) {
                if (trim($request->header('x-amz-copy-source')) !== '') {
                    return $this->uploadPartCopy($request, $bucket, $key, $uploadId, (int) $q['partNumber']);
                }
                return $this->uploadPart($request, $bucket, $key, $uploadId, (int) $q['partNumber'], $body);
            }
            if ($method === 'POST') {
                return $this->completeMultipartUpload($request, $bucket, $key, $uploadId, $body);
            }
            if ($method === 'DELETE') {
                return $this->abortMultipartUpload($request, $bucket, $key, $uploadId);
            }
            if ($method === 'GET') {
                return $this->listParts($request, $bucket, $key, $uploadId);
            }
        }

        if ($method === 'HEAD') {
            return $this->headObject($request, $bucket, $key);
        }
        if ($method === 'GET') {
            return $this->getObject($request, $bucket, $key);
        }
        if ($method === 'PUT') {
            if (trim($request->header('x-amz-copy-source')) !== '') {
                return $this->copyObject($request, $bucket, $key);
            }
            return $this->putObject($request, $bucket, $key, $body);
        }
        if ($method === 'DELETE') {
            return $this->deleteObject($request, $bucket, $key);
        }
        return $this->errorXml(405, 'MethodNotAllowed', 'The specified method is not allowed against this resource.', $request);
    }

    // ------------------------------------------------------------------
    // Config / helpers
    // ------------------------------------------------------------------

    /** @return array<string,string> */
    /** Decode aws-chunked streaming payload and verify chunk signatures when signed. */
    private function decodeStreamingBody(string $body, array $auth): string|array
    {
        $mode = (string) ($auth['streaming'] ?? '');
        $verify = $mode === 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD' || $mode === 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER';
        $key = isset($auth['signing_key']) ? hex2bin((string) $auth['signing_key']) : '';
        $amzDate = (string) ($auth['amz_date'] ?? '');
        $scope = (string) ($auth['scope'] ?? '');
        $prevSig = (string) ($auth['signature'] ?? '');
        $out = '';
        $pos = 0;
        $len = strlen($body);
        $guard = 0;
        while ($pos < $len && $guard++ < 1000000) {
            $crlf = strpos($body, "\r\n", $pos);
            if ($crlf === false) {
                return ['InvalidRequest', 'Malformed aws-chunked payload'];
            }
            $line = substr($body, $pos, $crlf - $pos);
            $pos = $crlf + 2;
            $parts = explode(';', $line);
            $sizeHex = trim($parts[0]);
            if ($sizeHex === '' || !ctype_xdigit($sizeHex)) {
                return ['InvalidRequest', 'Invalid chunk size'];
            }
            $size = hexdec($sizeHex);
            $chunkSig = '';
            foreach (array_slice($parts, 1) as $p) {
                if (str_starts_with($p, 'chunk-signature=')) {
                    $chunkSig = strtolower(substr($p, 16));
                }
            }
            $data = substr($body, $pos, (int) $size);
            if (strlen($data) < $size) {
                return ['InvalidRequest', 'Truncated aws-chunked chunk'];
            }
            $pos += (int) $size;
            if (substr($body, $pos, 2) === "\r\n") {
                $pos += 2;
            }
            if ($verify) {
                if ($chunkSig === '' || $key === false) {
                    return ['SignatureDoesNotMatch', 'Missing chunk signature'];
                }
                $sts = "AWS4-HMAC-SHA256-PAYLOAD\n" . $amzDate . "\n" . $scope . "\n" . $prevSig . "\n"
                    . hash('sha256', '') . "\n" . hash('sha256', $data);
                $expected = hash_hmac('sha256', $sts, $key);
                if (!hash_equals($expected, $chunkSig)) {
                    return ['SignatureDoesNotMatch', 'Chunk signature mismatch'];
                }
                $prevSig = $chunkSig;
            }
            if ($size === 0) {
                // Consume optional trailing headers until empty line.
                while ($pos < $len) {
                    $next = strpos($body, "\r\n", $pos);
                    if ($next === false) {
                        break;
                    }
                    $tline = substr($body, $pos, $next - $pos);
                    $pos = $next + 2;
                    if ($tline === '') {
                        break;
                    }
                }
                break;
            }
            $out .= $data;
        }
        return $out;
    }

    private function createBucket(Request $request, string $name, ?array $existing): Response
    {
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $name)) {
            return $this->errorXml(400, 'InvalidBucketName', 'The specified bucket is not valid.', $request);
        }
        if ($existing !== null) {
            return $this->errorXml(409, 'BucketAlreadyOwnedByYou', 'Your previous request to create the named bucket succeeded and you already own it.', $request);
        }
        $path = trim((string) ($request->query['path'] ?? $request->header('x-openlist-bucket-path', '')));
        if ($path === '') {
            $path = '/' . $name;
        }
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        $path = \OpenList\Support\Path::fixAndClean($path);
        try {
            if (!$this->app->fs->rawExists($path)) {
                // Try creating the virtual directory chain when writable storage backs its parent.
                $segments = explode('/', trim($path, '/'));
                $cur = '';
                foreach ($segments as $seg) {
                    $cur .= '/' . $seg;
                    if (!$this->app->fs->rawExists($cur)) {
                        $this->app->fs->rawMakeDir($cur);
                    }
                }
            }
            if (!$this->app->fs->rawGet($path)->isDir) {
                return $this->errorXml(400, 'InvalidBucketPath', 'Bucket path is not a directory', $request);
            }
        } catch (\Throwable $e) {
            return $this->errorXml(400, 'InvalidBucketPath', 'Bucket path is not available: ' . $e->getMessage(), $request);
        }
        $buckets = $this->buckets();
        $buckets[] = ['name' => $name, 'path' => $path];
        $this->app->settings->set('s3_buckets', (string) json_encode($buckets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return Response::raw('', 'application/xml', 200);
    }

    private function deleteBucket(array $bucket, Request $request): Response
    {
        $objects = array_filter($this->collectObjects($bucket), static fn ($o) => empty($o['synthetic']));
        if ($objects !== []) {
            return $this->errorXml(409, 'BucketNotEmpty', 'The bucket you tried to delete is not empty', $request);
        }
        $buckets = array_values(array_filter($this->buckets(), static fn ($b) => (string) ($b['name'] ?? '') !== (string) $bucket['name']));
        $this->app->settings->set('s3_buckets', (string) json_encode($buckets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return Response::raw('', 'application/xml', 204);
    }

    private function credentials(): array
    {
        $ak = $this->app->settings->get('s3_access_key_id', '');
        $sk = $this->app->settings->get('s3_secret_access_key', '');
        if ($ak === '' && $sk === '') {
            return [];
        }
        return [$ak => $sk];
    }

    /** @return array<int,array{name:string,path:string}> */
    private function buckets(): array
    {
        $raw = $this->app->settings->get('s3_buckets', '[]');
        $decoded = json_decode($raw, true);
        $out = [];
        if (!is_array($decoded)) {
            return $out;
        }
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $path = trim((string) ($item['path'] ?? ''));
            if ($name === '' || $path === '') {
                continue;
            }
            $out[] = ['name' => $name, 'path' => Path::fixAndClean($path)];
        }
        return $out;
    }

    /** @return array{name:string,path:string}|null */
    private function bucketByName(string $name): ?array
    {
        foreach ($this->buckets() as $b) {
            if ($b['name'] === $name) {
                return $b;
            }
        }
        return null;
    }

    /** @return array<int,string> */
    private function pathCandidates(Request $request, bool $standalone = false): array
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? $request->rawPath);
        $origRaw = parse_url($uri, PHP_URL_PATH);
        $origRaw = is_string($origRaw) && $origRaw !== '' ? $origRaw : $request->rawPath;
        $reqRaw = $request->rawPath;
        if ($standalone) {
            $cands = [];
            foreach ([$reqRaw, $origRaw] as $p) {
                if ($p === '') {
                    continue;
                }
                if (!str_starts_with($p, '/')) {
                    $p = '/' . $p;
                }
                if (!in_array($p, $cands, true)) {
                    $cands[] = $p;
                }
            }
            return $cands === [] ? ['/'] : $cands;
        }
        $adj = substr($reqRaw, 3);
        if ($adj === false || $adj === '') {
            $adj = '/';
        }
        if (!str_starts_with($adj, '/')) {
            $adj = '/' . $adj;
        }
        $cands = [];
        foreach ([$adj, $reqRaw, $origRaw] as $p) {
            if ($p !== '' && !in_array($p, $cands, true)) {
                $cands[] = $p;
            }
        }
        return $cands;
    }

    private static function xml(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function xmlResponse(string $xml, int $status = 200, array $headers = []): Response
    {
        $r = Response::raw($xml, 'application/xml', $status);
        foreach ($headers as $k => $v) {
            $r->headers[$k] = $v;
        }
        return $r;
    }

    private function withRequestId(Response $resp, Request $request): Response
    {
        if (!isset($resp->headers['x-amz-request-id'])) {
            $resp->headers['x-amz-request-id'] = strtoupper(bin2hex(random_bytes(8)));
        }
        if (!isset($resp->headers['x-amz-id-2'])) {
            $resp->headers['x-amz-id-2'] = base64_encode(random_bytes(24));
        }
        return $resp;
    }

    private function errorXml(int $status, string $code, string $message, Request $request, ?string $resource = null): Response
    {
        if ($request->method === 'HEAD') {
            $r = new Response();
            $r->status = $status;
            $r->headers['Content-Type'] = 'application/xml';
            return $this->withRequestId($r, $request);
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . self::xml($code) . '</Code><Message>'
            . self::xml($message) . '</Message>' . ($resource !== null ? '<Resource>' . self::xml($resource) . '</Resource>' : '') . '</Error>';
        return $this->withRequestId($this->xmlResponse($xml, $status), $request);
    }

    private function resolveKey(array $bucket, string $key): string
    {
        try {
            $virtual = Path::joinBasePath((string) $bucket['path'], $key);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException($e->getMessage());
        }
        return $virtual;
    }

    private static function isNotFound(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());
        return str_contains($m, 'not found') || str_contains($m, 'no such') || str_contains($m, 'not exist');
    }

    private static function contentDisposition(string $fileName): string
    {
        $rfc = '';
        $len = strlen($fileName);
        for ($i = 0; $i < $len; $i++) {
            $c = $fileName[$i];
            if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9')
                || $c === '-' || $c === '.' || $c === '_' || $c === '~') {
                $rfc .= $c;
            } else {
                $rfc .= sprintf('%%%02X', ord($c));
            }
        }
        return 'attachment; filename="' . rawurlencode($fileName) . '"; filename*=utf-8\'\'' . $rfc;
    }

    private static function httpDate(int $ts): string
    {
        return gmdate('D, d M Y H:i:s', $ts > 0 ? $ts : time()) . ' GMT';
    }

    private static function isoDate(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts > 0 ? $ts : time());
    }

    private function ensureBucketRoot(array $bucket): bool
    {
        try {
            $node = $this->app->fs->rawGet((string) $bucket['path']);
            return $node->isDir;
        } catch (\Throwable) {
            return false;
        }
    }

    private function ensureDir(array $bucket, string $dirPath): void
    {
        $bucketPath = (string) $bucket['path'];
        $dirPath = Path::fixAndClean($dirPath);
        if (!Path::isSubPath($bucketPath, $dirPath)) {
            throw new \RuntimeException('path escapes bucket');
        }
        try {
            $node = $this->app->fs->rawGet($dirPath);
            if ($node->isDir) {
                return;
            }
            throw new \RuntimeException('path exists and is not a directory');
        } catch (\Throwable $e) {
            if (!self::isNotFound($e)) {
                throw $e;
            }
        }
        if ($dirPath === $bucketPath) {
            throw new \RuntimeException('bucket path does not exist');
        }
        $parent = Path::dir($dirPath);
        $this->ensureDir($bucket, $parent);
        $this->app->fs->rawMakeDir($dirPath);
    }

    // ------------------------------------------------------------------
    // ListBuckets / buckets
    // ------------------------------------------------------------------

    private function listBuckets(): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListAllMyBucketsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Owner><ID>openlist</ID><DisplayName>openlist</DisplayName></Owner><Buckets>';
        foreach ($this->buckets() as $b) {
            $modified = time();
            try {
                $node = $this->app->fs->rawGet($b['path']);
                if ($node->modified > 0) {
                    $modified = $node->modified;
                }
            } catch (\Throwable) {
            }
            $xml .= '<Bucket><Name>' . self::xml($b['name']) . '</Name><CreationDate>' . self::isoDate($modified) . '</CreationDate></Bucket>';
        }
        $xml .= '</Buckets></ListAllMyBucketsResult>';
        return $this->xmlResponse($xml);
    }

    private function headBucket(Request $request, array $bucket): Response
    {
        if (!$this->ensureBucketRoot($bucket)) {
            $r = new Response();
            $r->status = 404;
            $r->headers['Content-Type'] = 'application/xml';
            return $r;
        }
        $r = new Response();
        $r->headers['x-amz-bucket-region'] = 'us-east-1';
        $r->headers['x-amz-access-point-alias'] = 'false';
        return $r;
    }

    // ------------------------------------------------------------------
    // ListObjects v1/v2
    // ------------------------------------------------------------------

    /**
     * @return array<int,array{key:string,size:int,modified:int,synthetic:bool}>
     */
    private function collectObjects(array $bucket): array
    {
        $out = [];
        $walk = function (string $dir, string $rel) use (&$walk, &$out, $bucket): void {
            try {
                $objs = $this->app->fs->rawList($dir);
            } catch (\Throwable) {
                return;
            }
            if ($objs === []) {
                try {
                    $node = $this->app->fs->rawGet($dir);
                } catch (\Throwable) {
                    return;
                }
                if (!$node->isDir) {
                    return;
                }
                $out[] = ['key' => $rel . self::EMPTY_OBJECT_NAME, 'size' => 0, 'modified' => time(), 'synthetic' => true];
                return;
            }
            usort($objs, static function ($a, $b): int {
                $ka = $a->isDir ? $a->name . '/' : $a->name;
                $kb = $b->isDir ? $b->name . '/' : $b->name;
                return strcmp($ka, $kb);
            });
            foreach ($objs as $obj) {
                $childRel = $rel . $obj->name;
                if ($obj->isDir) {
                    $walk(Path::join($dir, $obj->name), $childRel . '/');
                } else {
                    $out[] = ['key' => $childRel, 'size' => (int) $obj->size, 'modified' => (int) $obj->modified, 'synthetic' => false];
                }
            }
        };
        $bucketPath = (string) $bucket['path'];
        $walk($bucketPath, '');
        return $out;
    }

    private function listObjects(Request $request, array $bucket, array $q): Response
    {
        $prefix = (string) ($q['prefix'] ?? '');
        $delimiter = (string) ($q['delimiter'] ?? '');
        $v2 = ($q['list-type'] ?? '') === '2';
        $encoding = ($q['encoding-type'] ?? '') === 'url';
        $maxKeys = isset($q['max-keys']) ? (int) $q['max-keys'] : 1000;
        if ($maxKeys <= 0 || $maxKeys > 1000) {
            $maxKeys = 1000;
        }
        $after = '';
        if ($v2) {
            if (isset($q['continuation-token']) && str_starts_with((string) $q['continuation-token'], 'next:')) {
                $after = substr((string) $q['continuation-token'], 5);
            } elseif (isset($q['start-after'])) {
                $after = (string) $q['start-after'];
            }
        } elseif (isset($q['marker'])) {
            $after = (string) $q['marker'];
        }

        $items = [];
        $seenPrefixes = [];
        foreach ($this->collectObjects($bucket) as $obj) {
            $k = $obj['key'];
            if ($prefix !== '' && !str_starts_with($k, $prefix)) {
                continue;
            }
            $rest = $prefix === '' ? $k : substr($k, strlen($prefix));
            if ($delimiter !== '') {
                $pos = strpos($rest, $delimiter);
                if ($pos !== false) {
                    $cp = $prefix . substr($rest, 0, $pos + strlen($delimiter));
                    if (!isset($seenPrefixes[$cp])) {
                        $seenPrefixes[$cp] = true;
                        $items[] = ['name' => $cp, 'type' => 'prefix', 'obj' => null];
                    }
                    continue;
                }
            }
            $items[] = ['name' => $k, 'type' => 'content', 'obj' => $obj];
        }
        usort($items, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        if ($after !== '') {
            $items = array_values(array_filter($items, static fn (array $it): bool => strcmp($it['name'], $after) > 0));
        }
        $truncated = false;
        if (count($items) > $maxKeys) {
            $truncated = true;
            $items = array_slice($items, 0, $maxKeys);
        }
        $lastName = $items !== [] ? $items[count($items) - 1]['name'] : '';
        $enc = static fn (string $s): string => $encoding ? rawurlencode($s) : $s;

        $contentsXml = '';
        $prefixesXml = '';
        $count = 0;
        foreach ($items as $it) {
            if ($it['type'] === 'prefix') {
                $prefixesXml .= '<CommonPrefixes><Prefix>' . self::xml($enc($it['name'])) . '</Prefix></CommonPrefixes>';
                $count++;
                continue;
            }
            $obj = $it['obj'];
            $contentsXml .= '<Contents><Key>' . self::xml($enc((string) $obj['key'])) . '</Key>'
                . '<LastModified>' . self::isoDate((int) $obj['modified']) . '</LastModified>'
                . '<ETag></ETag><Size>' . (int) $obj['size'] . '</Size><StorageClass>STANDARD</StorageClass></Contents>';
            $count++;
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Name>' . self::xml((string) $bucket['name']) . '</Name>'
            . '<Prefix>' . self::xml($enc($prefix)) . '</Prefix>'
            . ($encoding ? '<EncodingType>url</EncodingType>' : '')
            . '<MaxKeys>' . $maxKeys . '</MaxKeys>'
            . '<IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>';
        if ($v2) {
            $xml .= '<KeyCount>' . $count . '</KeyCount>'
                . (isset($q['continuation-token']) ? '<ContinuationToken>' . self::xml((string) $q['continuation-token']) . '</ContinuationToken>' : '')
                . ($truncated && $lastName !== '' ? '<NextContinuationToken>next:' . self::xml($enc($lastName)) . '</NextContinuationToken>' : '')
                . (isset($q['start-after']) ? '<StartAfter>' . self::xml($enc((string) $q['start-after'])) . '</StartAfter>' : '');
        } else {
            $xml .= '<Marker>' . self::xml($enc((string) ($q['marker'] ?? ''))) . '</Marker>'
                . ($truncated && $lastName !== '' ? '<NextMarker>' . self::xml($enc($lastName)) . '</NextMarker>' : '');
        }
        $xml .= $contentsXml . $prefixesXml . '</ListBucketResult>';
        return $this->xmlResponse($xml);
    }

    // ------------------------------------------------------------------
    // Object HEAD / GET / PUT / DELETE / COPY
    // ------------------------------------------------------------------

    private function headObject(Request $request, array $bucket, string $key): Response
    {
        try {
            $virtual = $this->resolveKey($bucket, $key);
            $node = $this->app->fs->rawGet($virtual);
        } catch (\Throwable) {
            return $this->errorXml(404, 'NoSuchKey', 'The specified key does not exist.', $request, '/' . $key);
        }
        if ($node->isDir) {
            return $this->errorXml(404, 'NoSuchKey', 'The specified key does not exist.', $request, '/' . $key);
        }
        $r = new Response();
        $r->headers['Content-Type'] = StaticController::mimeType($key);
        $r->headers['Content-Length'] = (string) max(0, $node->size);
        $r->headers['Last-Modified'] = self::httpDate($node->modified);
        $r->headers['Accept-Ranges'] = 'bytes';
        $r->headers['ETag'] = '""';
        return $r;
    }

    private function getObject(Request $request, array $bucket, string $key): Response
    {
        try {
            $virtual = $this->resolveKey($bucket, $key);
            $node = $this->app->fs->rawGet($virtual);
        } catch (\Throwable) {
            return $this->errorXml(404, 'NoSuchKey', 'The specified key does not exist.', $request, '/' . $key);
        }
        if ($node->isDir) {
            return $this->errorXml(404, 'NoSuchKey', 'The specified key does not exist.', $request, '/' . $key);
        }
        try {
            [$link] = $this->app->fs->rawLink($virtual, ['header' => $request->headers, 'ip' => $request->clientIp()]);
        } catch (\Throwable $e) {
            return $this->errorXml(404, 'NoSuchKey', $e->getMessage(), $request, '/' . $key);
        }
        $size = max(0, (int) $node->size);
        $rangeHeader = trim($request->header('range'));
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $invalidRange = false;
        if ($rangeHeader !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                $suffix = (int) $m[2];
                $start = max(0, $size - $suffix);
                $end = $size - 1;
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start < 0 || $start > $end || $start >= $size) {
                $invalidRange = true;
            } else {
                $status = 206;
            }
        }
        if ($invalidRange) {
            $resp = $this->errorXml(416, 'InvalidRange', 'The requested range is not satisfiable', $request, '/' . $key);
            $resp->headers['Content-Range'] = 'bytes */' . $size;
            return $resp;
        }
        if ($size === 0) {
            $start = 0;
            $end = -1;
        }
        $length = $end - $start + 1;
        $filename = Path::base($key);
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && isset($link['path']) && is_file((string) $link['path'])) {
            $file = (string) $link['path'];
            $resp = new Response();
            $resp->status = $status;
            $resp->headers['Content-Type'] = StaticController::mimeType($key);
            $resp->headers['Content-Disposition'] = self::contentDisposition($filename);
            $resp->headers['Accept-Ranges'] = 'bytes';
            $resp->headers['Last-Modified'] = self::httpDate($node->modified);
            $resp->headers['ETag'] = '"' . md5_file($file) . '"';
            $resp->headers['Content-Length'] = (string) max(0, $length);
            if ($status === 206) {
                $resp->headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
            }
            $resp->stream = static function () use ($file, $start, $length): void {
                $fh = fopen($file, 'rb');
                if ($fh === false) {
                    return;
                }
                fseek($fh, $start);
                $remaining = $length;
                while ($remaining > 0 && !feof($fh)) {
                    $chunk = fread($fh, (int) min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                    if (connection_aborted()) {
                        break;
                    }
                }
                fclose($fh);
            };
            return $resp;
        }
        // Remote link: proxy through curl (Range is forwarded).
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            return $this->errorXml(500, 'InternalError', 'empty link', $request, '/' . $key);
        }
        $upHeaders = (array) ($link['headers'] ?? []);
        $resp = new Response();
        $resp->status = $status;
        $resp->headers['Content-Type'] = StaticController::mimeType($key);
        $resp->headers['Content-Disposition'] = self::contentDisposition($filename);
        $resp->headers['Accept-Ranges'] = 'bytes';
        $resp->headers['Last-Modified'] = self::httpDate($node->modified);
        if ($status === 206) {
            $resp->headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
            $resp->headers['Content-Length'] = (string) max(0, $length);
        } elseif ($size > 0) {
            $resp->headers['Content-Length'] = (string) $size;
        }
        $resp->stream = static function () use ($url, $upHeaders, $rangeHeader): void {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                $reqHeaders = [];
                foreach ($upHeaders as $k => $v) {
                    $reqHeaders[] = $k . ': ' . $v;
                }
                if ($rangeHeader !== '') {
                    $reqHeaders[] = 'Range: ' . $rangeHeader;
                }
                $reqHeaders[] = 'Expect:';
                $respHeaders = [];
                $upStatus = 0;
                $headerDone = false;
                curl_setopt_array($ch, [
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => 0,
                    CURLOPT_HTTPHEADER => $reqHeaders,
                    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders, &$upStatus, &$headerDone): int {
                        $len = strlen($line);
                        $trim = trim($line);
                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trim, $m)) {
                            $respHeaders = [];
                            $upStatus = (int) $m[1];
                            $headerDone = false;
                            return $len;
                        }
                        if ($trim === '') {
                            if (!$headerDone && !headers_sent()) {
                                if ($upStatus > 0) {
                                    http_response_code($upStatus);
                                }
                                foreach ($respHeaders as $k => $v) {
                                    if (in_array($k, ['content-type', 'content-length', 'content-range', 'etag', 'last-modified'], true)) {
                                        header($k . ': ' . $v);
                                    }
                                }
                            }
                            $headerDone = true;
                            return $len;
                        }
                        $pos = strpos($line, ':');
                        if ($pos !== false) {
                            $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                        }
                        return $len;
                    },
                    CURLOPT_WRITEFUNCTION => static function ($ch, string $data): int {
                        echo $data;
                        if (ob_get_level() > 0) {
                            @ob_flush();
                        }
                        @flush();
                        return connection_aborted() ? 0 : strlen($data);
                    },
                ]);
                curl_exec($ch);
                curl_close($ch);
                return;
            }
            $headers = '';
            foreach ($upHeaders as $k => $v) {
                $headers .= $k . ': ' . $v . "\r\n";
            }
            if ($rangeHeader !== '') {
                $headers .= 'Range: ' . $rangeHeader . "\r\n";
            }
            $ctx = stream_context_create(['http' => ['header' => $headers, 'timeout' => 60, 'ignore_errors' => true]]);
            $in = @fopen($url, 'rb', false, $ctx);
            if ($in !== false) {
                fpassthru($in);
                fclose($in);
            }
        };
        return $resp;
    }

    private function checkContentMd5(Request $request, string $data): bool
    {
        $md5Header = trim($request->header('content-md5'));
        if ($md5Header === '') {
            return true;
        }
        return hash_equals($md5Header, base64_encode(md5($data, true)));
    }

    private function putFile(array $bucket, string $key, string $sourceFile, int $mtime, string $contentType = ''): void
    {
        if (str_ends_with($key, '/')) {
            $dirKey = rtrim($key, '/');
            if ($dirKey === '') {
                return;
            }
            $virtualDir = $this->resolveKey($bucket, $dirKey);
            $this->ensureDir($bucket, $virtualDir);
            return;
        }
        $virtual = $this->resolveKey($bucket, $key);
        $parent = Path::dir($virtual);
        $this->ensureDir($bucket, $parent);
        $this->app->fs->rawPut($parent, Path::base($virtual), $sourceFile, $mtime > 0 ? $mtime : time());
    }

    private function putObject(Request $request, array $bucket, string $key, string $body): Response
    {
        if (!$this->checkContentMd5($request, $body)) {
            return $this->errorXml(400, 'BadDigest', 'The Content-MD5 you specified did not match what we received.', $request, '/' . $key);
        }
        $tmp = null;
        try {
            $mtime = time();
            foreach (['x-amz-meta-mtime', 'mtime'] as $h) {
                $v = trim($request->header($h));
                if ($v !== '' && is_numeric($v)) {
                    $mtime = (int) floor((float) $v);
                    if ($mtime <= 0) {
                        $mtime = time();
                    }
                    break;
                }
            }
            if (str_ends_with($key, '/')) {
                $this->putFile($bucket, $key, '', $mtime);
                $r = new Response();
                $r->headers['ETag'] = '"' . md5('') . '"';
                return $r;
            }
            $tmp = tempnam($this->app->config->tempDir, 's3put_');
            if ($tmp === false || file_put_contents($tmp, $body) === false) {
                return $this->errorXml(500, 'InternalError', 'failed to buffer upload', $request, '/' . $key);
            }
            $this->putFile($bucket, $key, $tmp, $mtime, (string) $request->header('content-type'));
            $r = new Response();
            $r->headers['ETag'] = '"' . md5($body) . '"';
            return $r;
        } catch (\InvalidArgumentException $e) {
            return $this->errorXml(400, 'InvalidArgument', $e->getMessage(), $request, '/' . $key);
        } catch (\Throwable $e) {
            if (self::isNotFound($e)) {
                return $this->errorXml(404, 'NoSuchBucket', $e->getMessage(), $request, '/' . $key);
            }
            return $this->errorXml(500, 'InternalError', $e->getMessage(), $request, '/' . $key);
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function materialize(string $virtual): array
    {
        [$link] = $this->app->fs->rawLink($virtual, []);
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && isset($link['path']) && is_file((string) $link['path'])) {
            return [(string) $link['path'], false];
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '' || !function_exists('curl_init')) {
            throw new \RuntimeException('source driver returned no downloadable link');
        }
        $tmp = tempnam($this->app->config->tempDir, 's3src_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        $fh = fopen($tmp, 'wb');
        $ch = curl_init($url);
        $reqHeaders = [];
        foreach ((array) ($link['headers'] ?? []) as $k => $v) {
            $reqHeaders[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_HTTPHEADER => $reqHeaders,
            CURLOPT_FILE => $fh,
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fh);
        if ($ok === false || $status >= 400) {
            @unlink($tmp);
            throw new \RuntimeException('failed to download source object, status: ' . $status);
        }
        return [$tmp, true];
    }

    private function copyObject(Request $request, array $dstBucket, string $dstKey): Response
    {
        $rawSource = trim($request->header('x-amz-copy-source'));
        $source = rawurldecode($rawSource);
        $source = ltrim($source, '/');
        $slash = strpos($source, '/');
        if ($slash === false) {
            return $this->errorXml(400, 'InvalidArgument', 'Invalid copy source', $request, '/' . $dstKey);
        }
        $srcBucketName = substr($source, 0, $slash);
        $srcKey = substr($source, $slash + 1);
        $srcBucket = $this->bucketByName($srcBucketName);
        if ($srcBucket === null) {
            return $this->errorXml(404, 'NoSuchBucket', 'The specified copy source bucket does not exist', $request, '/' . $srcKey);
        }
        try {
            $srcVirtual = $this->resolveKey($srcBucket, $srcKey);
            $srcNode = $this->app->fs->rawGet($srcVirtual);
            if ($srcNode->isDir) {
                throw new \RuntimeException('object not found');
            }
        } catch (\Throwable) {
            return $this->errorXml(404, 'NoSuchKey', 'The specified copy source does not exist.', $request, '/' . $srcKey);
        }
        $tmp = null;
        try {
            [$file, $cleanup] = $this->materialize($srcVirtual);
            $tmp = $cleanup ? $file : null;
            $this->putFile($dstBucket, $dstKey, $file, $srcNode->modified > 0 ? $srcNode->modified : time());
            $etag = '"' . md5_file($file) . '"';
            $xml = '<?xml version="1.0" encoding="UTF-8"?><CopyObjectResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
                . '<LastModified>' . self::isoDate($srcNode->modified) . '</LastModified><ETag>' . self::xml($etag) . '</ETag></CopyObjectResult>';
            return $this->xmlResponse($xml);
        } catch (\InvalidArgumentException $e) {
            return $this->errorXml(400, 'InvalidArgument', $e->getMessage(), $request, '/' . $dstKey);
        } catch (\Throwable $e) {
            return $this->errorXml(500, 'InternalError', $e->getMessage(), $request, '/' . $dstKey);
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function deleteKeyInternal(array $bucket, string $key): void
    {
        if ($key === '') {
            throw new \RuntimeException('empty key');
        }
        $trimmedKey = rtrim($key, '/');
        if ($trimmedKey === '') {
            return;
        }
        $virtual = $this->resolveKey($bucket, $trimmedKey);
        try {
            $this->app->fs->rawGet($virtual);
        } catch (\Throwable $e) {
            if (self::isNotFound($e)) {
                return;
            }
            throw $e;
        }
        $this->app->fs->rawRemove($virtual);
    }

    private function deleteObject(Request $request, array $bucket, string $key): Response
    {
        try {
            $this->deleteKeyInternal($bucket, $key);
            $r = new Response();
            $r->status = 204;
            return $r;
        } catch (\InvalidArgumentException $e) {
            return $this->errorXml(400, 'InvalidArgument', $e->getMessage(), $request, '/' . $key);
        } catch (\Throwable $e) {
            if (self::isNotFound($e)) {
                $r = new Response();
                $r->status = 204;
                return $r;
            }
            return $this->errorXml(500, 'InternalError', $e->getMessage(), $request, '/' . $key);
        }
    }

    private function deleteMulti(Request $request, array $bucket, string $body): Response
    {
        if (!$this->checkContentMd5($request, $body)) {
            return $this->errorXml(400, 'BadDigest', 'The Content-MD5 you specified did not match what we received.', $request);
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return $this->errorXml(400, 'MalformedXML', 'The XML you provided was not well-formed or did not validate against our published schema', $request);
        }
        $xp = new \DOMXPath($dom);
        $quietNodes = $xp->query('//*[local-name()="Quiet"]');
        $quiet = $quietNodes !== false && $quietNodes->length > 0 && strtolower(trim($quietNodes->item(0)->textContent)) === 'true';
        $deletedXml = '';
        $errorXml = '';
        $objects = $xp->query('//*[local-name()="Object"]');
        if ($objects !== false) {
            foreach ($objects as $objNode) {
                $keyNodes = $xp->query('./*[local-name()="Key"]', $objNode);
                if ($keyNodes === false || $keyNodes->length === 0) {
                    continue;
                }
                $key = trim($keyNodes->item(0)->textContent);
                try {
                    $this->deleteKeyInternal($bucket, $key);
                    if (!$quiet) {
                        $deletedXml .= '<Deleted><Key>' . self::xml($key) . '</Key></Deleted>';
                    }
                } catch (\Throwable $e) {
                    $errorXml .= '<Error><Key>' . self::xml($key) . '</Key><Code>InternalError</Code><Message>'
                        . self::xml($e->getMessage()) . '</Message></Error>';
                }
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . $deletedXml . $errorXml . '</DeleteResult>';
        return $this->xmlResponse($xml);
    }

    // ------------------------------------------------------------------
    // Multipart uploads
    // ------------------------------------------------------------------

    private function uploadsFile(): string
    {
        return $this->app->config->dataDir . DIRECTORY_SEPARATOR . 's3_uploads.json';
    }

    /** @return array<string,array<string,mixed>> */
    private function readUploads(): array
    {
        $file = $this->uploadsFile();
        if (!is_file($file)) {
            return [];
        }
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return [];
        }
        flock($fp, LOCK_SH);
        $raw = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * @param callable(array<string,array<string,mixed>>&): mixed $fn
     */
    private function mutateUploads(callable $fn): mixed
    {
        $file = $this->uploadsFile();
        $fp = fopen($file, 'c+');
        if ($fp === false) {
            throw new \RuntimeException('failed to open uploads state');
        }
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            $data = [];
        }
        try {
            $result = $fn($data);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        return $result;
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir . '/' . $e;
            is_dir($p) ? $this->removeDirRecursive($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function multipartTtl(): int
    {
        $s3 = $this->app->config->get('s3', []);
        $v = is_array($s3) ? (string) ($s3['multipart_ttl'] ?? '') : '';
        if ($v !== '' && preg_match('/^(\d+(?:\.\d+)?)(h|m|s|ms)$/i', trim($v), $m)) {
            return match (strtolower($m[2])) {
                'h' => (int) ((float) $m[1] * 3600),
                'm' => (int) ((float) $m[1] * 60),
                's' => (int) (float) $m[1],
                'ms' => (int) ((float) $m[1] / 1000),
                default => 86400,
            };
        }
        return 86400;
    }

    private function cleanupUploads(): void
    {
        $file = $this->uploadsFile();
        if (!is_file($file)) {
            return;
        }
        $ttl = max(1, $this->multipartTtl());
        $now = time();
        $this->mutateUploads(function (array &$data) use ($ttl, $now): void {
            foreach ($data as $id => $st) {
                $last = (int) ($st['last_activity'] ?? $st['created'] ?? 0);
                if ($last > 0 && $now - $last > $ttl) {
                    $dir = (string) ($st['dir'] ?? '');
                    if ($dir !== '') {
                        $this->removeDirRecursive($dir);
                    }
                    unset($data[$id]);
                }
            }
        });
    }

    private function metaFromRequest(Request $request): array
    {
        $meta = [];
        $ct = trim($request->header('content-type'));
        if ($ct !== '') {
            $meta['content-type'] = $ct;
        }
        return $meta;
    }

    private function createMultipartUpload(Request $request, array $bucket, string $key): Response
    {
        try {
            $this->resolveKey($bucket, $key);
        } catch (\InvalidArgumentException $e) {
            return $this->errorXml(400, 'InvalidArgument', $e->getMessage(), $request, '/' . $key);
        }
        $uploadId = bin2hex(random_bytes(16));
        $dir = $this->app->config->tempDir . DIRECTORY_SEPARATOR . 's3-multipart-' . $uploadId;
        if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return $this->errorXml(500, 'InternalError', 'failed to create multipart temp dir', $request, '/' . $key);
        }
        $now = time();
        $this->mutateUploads(function (array &$data) use ($uploadId, $bucket, $key, $dir, $now, $request): void {
            $data[$uploadId] = [
                'bucket' => (string) $bucket['name'],
                'key' => $key,
                'dir' => $dir,
                'meta' => $this->metaFromRequest($request),
                'created' => $now,
                'last_activity' => $now,
                'parts' => new \stdClass(),
            ];
        });
        $xml = '<?xml version="1.0" encoding="UTF-8"?><InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Bucket>' . self::xml((string) $bucket['name']) . '</Bucket><Key>' . self::xml($key) . '</Key><UploadId>'
            . self::xml($uploadId) . '</UploadId></InitiateMultipartUploadResult>';
        return $this->xmlResponse($xml);
    }

    private function uploadPart(Request $request, array $bucket, string $key, string $uploadId, int $partNumber, string $body): Response
    {
        if ($partNumber < 1 || $partNumber > 10000) {
            return $this->errorXml(400, 'InvalidArgument', 'Part number must be an integer between 1 and 10000, inclusive', $request, '/' . $key);
        }
        if (!$this->checkContentMd5($request, $body)) {
            return $this->errorXml(400, 'BadDigest', 'The Content-MD5 you specified did not match what we received.', $request, '/' . $key);
        }
        $upload = $this->readUploads()[$uploadId] ?? null;
        if ($upload === null || ($upload['bucket'] ?? '') !== (string) $bucket['name'] || ($upload['key'] ?? '') !== $key) {
            return $this->errorXml(404, 'NoSuchUpload', 'The specified upload does not exist.', $request, '/' . $key);
        }
        $dir = (string) $upload['dir'];
        if (!is_dir($dir)) {
            return $this->errorXml(404, 'NoSuchUpload', 'The specified upload does not exist.', $request, '/' . $key);
        }
        $fileName = sprintf('part-%05d', $partNumber);
        $partPath = $dir . DIRECTORY_SEPARATOR . $fileName;
        if (file_put_contents($partPath, $body) === false) {
            return $this->errorXml(500, 'InternalError', 'failed to store part', $request, '/' . $key);
        }
        $md5 = md5($body);
        $now = time();
        $this->mutateUploads(function (array &$data) use ($uploadId, $fileName, $partNumber, $md5, $body, $now): void {
            if (!isset($data[$uploadId])) {
                return;
            }
            $parts = (array) ($data[$uploadId]['parts'] ?? []);
            $parts[(string) $partNumber] = [
                'file' => $fileName,
                'size' => strlen($body),
                'md5' => $md5,
                'updated' => $now,
            ];
            $data[$uploadId]['parts'] = $parts;
            $data[$uploadId]['last_activity'] = $now;
        });
        $r = new Response();
        $r->headers['ETag'] = '"' . $md5 . '"';
        return $r;
    }

    private function uploadPartCopy(Request $request, array $bucket, string $key, string $uploadId, int $partNumber): Response
    {
        $upload = $this->readUploads()[$uploadId] ?? null;
        if ($upload === null || ($upload['bucket'] ?? '') !== (string) $bucket['name'] || ($upload['key'] ?? '') !== $key) {
            return $this->errorXml(404, 'NoSuchUpload', 'The specified upload does not exist.', $request, '/' . $key);
        }
        $source = ltrim(rawurldecode(trim($request->header('x-amz-copy-source'))), '/');
        $slash = strpos($source, '/');
        if ($slash === false) {
            return $this->errorXml(400, 'InvalidArgument', 'Invalid copy source', $request, '/' . $key);
        }
        $srcBucket = $this->bucketByName(substr($source, 0, $slash));
        $srcKey = substr($source, $slash + 1);
        if ($srcBucket === null) {
            return $this->errorXml(404, 'NoSuchBucket', 'The specified copy source bucket does not exist', $request, '/' . $srcKey);
        }
        try {
            $srcVirtual = $this->resolveKey($srcBucket, $srcKey);
            $srcNode = $this->app->fs->rawGet($srcVirtual);
            if ($srcNode->isDir) {
                throw new \RuntimeException('object not found');
            }
        } catch (\Throwable) {
            return $this->errorXml(404, 'NoSuchKey', 'The specified copy source does not exist.', $request, '/' . $srcKey);
        }
        $range = trim($request->header('x-amz-copy-source-range'));
        $tmpCleanup = null;
        try {
            [$file, $cleanup] = $this->materialize($srcVirtual);
            if ($cleanup) {
                $tmpCleanup = $file;
            }
            $data = (string) file_get_contents($file);
            if ($range !== '' && preg_match('/^bytes=(\d+)-(\d+)$/', $range, $m)) {
                $start = (int) $m[1];
                $length = (int) $m[2] - $start + 1;
                if ($start < 0 || $length < 0 || $start > strlen($data)) {
                    throw new \RuntimeException('invalid copy source range');
                }
                $data = substr($data, $start, $length);
            }
            $dir = (string) $upload['dir'];
            if (!is_dir($dir)) {
                return $this->errorXml(404, 'NoSuchUpload', 'The specified upload does not exist.', $request, '/' . $key);
            }
            $fileName = sprintf('part-%05d', $partNumber);
            file_put_contents($dir . DIRECTORY_SEPARATOR . $fileName, $data);
            $md5 = md5($data);
            $now = time();
            $this->mutateUploads(function (array &$data2) use ($uploadId, $fileName, $partNumber, $md5, $data, $now): void {
                if (!isset($data2[$uploadId])) {
                    return;
                }
                $parts = (array) ($data2[$uploadId]['parts'] ?? []);
                $parts[(string) $partNumber] = ['file' => $fileName, 'size' => strlen($data), 'md5' => $md5, 'updated' => $now];
                $data2[$uploadId]['parts'] = $parts;
                $data2[$uploadId]['last_activity'] = $now;
            });
            $xml = '<?xml version="1.0" encoding="UTF-8"?><CopyPartResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
                . '<LastModified>' . self::isoDate($now) . '</LastModified><ETag>"' . $md5 . '"</ETag></CopyPartResult>';
            return $this->xmlResponse($xml);
        } catch (\Throwable $e) {
            return $this->errorXml(500, 'InternalError', $e->getMessage(), $request, '/' . $key);
        } finally {
            if ($tmpCleanup !== null && is_file($tmpCleanup)) {
                @unlink($tmpCleanup);
            }
        }
    }

    private function completeMultipartUpload(Request $request, array $bucket, string $key, string $uploadId, string $body): Response
    {
        $upload = $this->readUploads()[$uploadId] ?? null;
        if ($upload === null || ($upload['bucket'] ?? '') !== (string) $bucket['name'] || ($upload['key'] ?? '') !== $key) {
            return $this->errorXml(404, 'NoSuchUpload', 'The specified upload does not exist.', $request, '/' . $key);
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return $this->errorXml(400, 'MalformedXML', 'The XML you provided was not well-formed', $request, '/' . $key);
        }
        $xp = new \DOMXPath($dom);
        $partNodes = $xp->query('//*[local-name()="Part"]');
        $requested = [];
        if ($partNodes !== false) {
            foreach ($partNodes as $pn) {
                $numNodes = $xp->query('./*[local-name()="PartNumber"]', $pn);
                $etagNodes = $xp->query('./*[local-name()="ETag"]', $pn);
                $n = $numNodes !== false && $numNodes->length > 0 ? (int) trim($numNodes->item(0)->textContent) : 0;
                $e = $etagNodes !== false && $etagNodes->length > 0 ? trim($etagNodes->item(0)->textContent, " \t\r\n\"") : '';
                $requested[] = ['number' => $n, 'etag' => $e];
            }
        }
        if ($requested === []) {
            return $this->errorXml(400, 'MalformedXML', 'complete multipart upload has no parts', $request, '/' . $key);
        }
        for ($i = 1; $i < count($requested); $i++) {
            if ($requested[$i]['number'] <= $requested[$i - 1]['number']) {
                return $this->errorXml(400, 'InvalidPartOrder', 'The list of parts was not in ascending order.', $request, '/' . $key);
            }
        }
        $parts = (array) ($upload['parts'] ?? []);
        $ordered = [];
        $concat = '';
        foreach ($requested as $rp) {
            $stored = $parts[(string) $rp['number']] ?? ($parts[$rp['number']] ?? null);
            if (!is_array($stored)) {
                return $this->errorXml(400, 'InvalidPart', 'One or more of the specified parts could not be found.', $request, '/' . $key);
            }
            if (strtolower((string) ($stored['md5'] ?? '')) !== strtolower($rp['etag'])) {
                return $this->errorXml(400, 'InvalidPart', 'The specified part ETag did not match.', $request, '/' . $key);
            }
            $ordered[] = $stored;
            $concat .= (string) hex2bin((string) $stored['md5']);
        }
        $dir = (string) $upload['dir'];
        $combined = tempnam($this->app->config->tempDir, 's3complete_');
        if ($combined === false) {
            return $this->errorXml(500, 'InternalError', 'failed to create temp file', $request, '/' . $key);
        }
        try {
            $out = fopen($combined, 'wb');
            $total = 0;
            foreach ($ordered as $stored) {
                $partPath = $dir . DIRECTORY_SEPARATOR . (string) $stored['file'];
                $in = @fopen($partPath, 'rb');
                if ($in === false) {
                    fclose($out);
                    throw new \RuntimeException('missing uploaded part file');
                }
                $copied = stream_copy_to_stream($in, $out);
                fclose($in);
                if ($copied === false) {
                    fclose($out);
                    throw new \RuntimeException('failed to assemble parts');
                }
                $total += (int) $copied;
            }
            fclose($out);
            $contentType = (string) (($upload['meta']['content-type'] ?? '') ?: '');
            $this->putFile($bucket, $key, $combined, time(), $contentType);
            $finalEtag = '"' . md5($concat) . '-' . count($ordered) . '"';
            // Remove upload bookkeeping + temp dir
            $this->mutateUploads(function (array &$data) use ($uploadId): void {
                unset($data[$uploadId]);
            });
            $this->removeDirRecursive($dir);
            $host = (string) ($request->headers['host'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost'));
            $xml = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
                . '<Location>http://' . self::xml($host) . '/s3/' . self::xml((string) $bucket['name']) . '/' . self::xml($key) . '</Location>'
                . '<Bucket>' . self::xml((string) $bucket['name']) . '</Bucket><Key>' . self::xml($key) . '</Key><ETag>'
                . self::xml($finalEtag) . '</ETag></CompleteMultipartUploadResult>';
            return $this->xmlResponse($xml);
        } catch (\Throwable $e) {
            return $this->errorXml(500, 'InternalError', $e->getMessage(), $request, '/' . $key);
        } finally {
            if (is_file($combined)) {
                @unlink($combined);
            }
        }
    }

    private function abortMultipartUpload(Request $request, array $bucket, string $key, string $uploadId): Response
    {
        $dir = null;
        $this->mutateUploads(function (array &$data) use ($uploadId, &$dir): void {
            if (isset($data[$uploadId])) {
                $dir = (string) ($data[$uploadId]['dir'] ?? '');
                unset($data[$uploadId]);
            }
        });
        if ($dir !== null && $dir !== '') {
            $this->removeDirRecursive($dir);
        }
        $r = new Response();
        $r->status = 204;
        return $r;
    }

    private function listParts(Request $request, array $bucket, string $key, string $uploadId): Response
    {
        $upload = $this->readUploads()[$uploadId] ?? null;
        if ($upload === null || ($upload['bucket'] ?? '') !== (string) $bucket['name'] || ($upload['key'] ?? '') !== $key) {
            return $this->errorXml(404, 'NoSuchUpload', 'The specified upload does not exist.', $request, '/' . $key);
        }
        $parts = (array) ($upload['parts'] ?? []);
        ksort($parts, SORT_NUMERIC);
        $partsXml = '';
        foreach ($parts as $num => $st) {
            $partsXml .= '<Part><PartNumber>' . (int) $num . '</PartNumber><LastModified>'
                . self::isoDate((int) ($st['updated'] ?? time())) . '</LastModified><ETag>"'
                . self::xml((string) ($st['md5'] ?? '')) . '"</ETag><Size>' . (int) ($st['size'] ?? 0) . '</Size></Part>';
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListPartsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Bucket>' . self::xml((string) $bucket['name']) . '</Bucket><Key>' . self::xml($key) . '</Key>'
            . '<UploadId>' . self::xml($uploadId) . '</UploadId><PartNumberMarker>0</PartNumberMarker>'
            . '<NextPartNumberMarker>0</NextPartNumberMarker><MaxParts>1000</MaxParts><IsTruncated>false</IsTruncated>'
            . $partsXml . '</ListPartsResult>';
        return $this->xmlResponse($xml);
    }

    private function listMultipartUploads(array $bucket): Response
    {
        $uploads = $this->readUploads();
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListMultipartUploadsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Bucket>' . self::xml((string) $bucket['name']) . '</Bucket><KeyMarker></KeyMarker><UploadIdMarker></UploadIdMarker>'
            . '<NextKeyMarker></NextKeyMarker><NextUploadIdMarker></NextUploadIdMarker><MaxUploads>1000</MaxUploads><IsTruncated>false</IsTruncated>';
        foreach ($uploads as $id => $st) {
            if (($st['bucket'] ?? '') !== (string) $bucket['name']) {
                continue;
            }
            $xml .= '<Upload><Key>' . self::xml((string) ($st['key'] ?? '')) . '</Key><UploadId>' . self::xml((string) $id)
                . '</UploadId><Initiator><ID>openlist</ID><DisplayName>openlist</DisplayName></Initiator>'
                . '<Owner><ID>openlist</ID><DisplayName>openlist</DisplayName></Owner><StorageClass>STANDARD</StorageClass>'
                . '<Initiated>' . self::isoDate((int) ($st['created'] ?? time())) . '</Initiated></Upload>';
        }
        $xml .= '</ListMultipartUploadsResult>';
        return $this->xmlResponse($xml);
    }
}
