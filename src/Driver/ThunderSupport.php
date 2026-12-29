<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Shared helpers for the Xunlei/Thunder driver family:
 * GCID hashing, device sign, custom user agents, S3 SigV4 uploads and
 * Content-Disposition generation.
 */
final class ThunderSupport
{
    private const S3_PART_SIZE = 5242880; // 5 MiB (s3manager.DefaultUploadPartSize)
    private const S3_MAX_PARTS = 10000;   // s3manager.MaxUploadParts

    public static function generateDeviceSign(string $deviceId, string $packageName, string $appId, string $appKey): string
    {
        $sha1 = sha1($deviceId . $packageName . $appId . $appKey);
        $md5 = md5($sha1);
        return 'div101.' . $deviceId . $md5;
    }

    /** Port of getGcid (block SHA1 chain). */
    public static function gcidFile(string $file): string
    {
        $size = (int) @filesize($file);
        $blockSize = 0x40000;
        while ($blockSize > 0 && $size / $blockSize > 0x200 && $blockSize < 0x200000) {
            $blockSize <<= 1;
        }
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open file for gcid: ' . $file);
        }
        $h1 = hash_init('sha1');
        while (!feof($fh)) {
            $remaining = $blockSize;
            $block = '';
            while ($remaining > 0 && !feof($fh)) {
                $chunk = fread($fh, min($remaining, 65536));
                if ($chunk === false) {
                    fclose($fh);
                    throw new \RuntimeException('failed to read file for gcid');
                }
                if ($chunk === '') {
                    break;
                }
                $block .= $chunk;
                $remaining -= strlen($chunk);
            }
            if ($block === '') {
                break;
            }
            hash_update($h1, hash('sha1', $block, true));
        }
        fclose($fh);
        return hash_final($h1);
    }

    /** ThunderBrowser BuildCustomUserAgent. */
    public static function browserUserAgent(string $appName, string $sdkVersion, string $clientVersion, string $appId): string
    {
        $ua = 'ANDROID-' . $appName . '/' . $clientVersion . ' ';
        $ua .= 'networkType/WIFI ';
        $ua .= 'appid/' . $appId . ' ';
        $ua .= 'deviceName/Xiaomi_M2004j7ac ';
        $ua .= 'deviceModel/M2004J7AC ';
        $ua .= 'OSVersion/13 ';
        $ua .= 'protocolVersion/301 ';
        $ua .= 'platformversion/10 ';
        $ua .= 'sdkVersion/' . $sdkVersion . ' ';
        $ua .= 'Oauth2Client/0.9 (Linux 4_9_337-perf-sn-uotan-gd9d488809c3d) (JAVA 0) ';
        return $ua;
    }

    /** ThunderX BuildCustomUserAgent. */
    public static function thunderXUserAgent(
        string $deviceId,
        string $clientId,
        string $appName,
        string $sdkVersion,
        string $clientVersion,
        string $userId
    ): string {
        $deviceSign = self::generateDeviceSign($deviceId, $appName, '1', 'appkey');
        $ua = 'ANDROID-' . $appName . '/' . $clientVersion . ' ';
        $ua .= 'protocolVersion/200 ';
        $ua .= 'accesstype/ ';
        $ua .= 'clientid/' . $clientId . ' ';
        $ua .= 'clientversion/' . $clientVersion . ' ';
        $ua .= 'action_type/ ';
        $ua .= 'networktype/WIFI ';
        $ua .= 'sessionid/ ';
        $ua .= 'deviceid/' . $deviceId . ' ';
        $ua .= 'providername/NONE ';
        $ua .= 'devicesign/' . $deviceSign . ' ';
        $ua .= 'refresh_token/ ';
        $ua .= 'sdkversion/' . $sdkVersion . ' ';
        $ua .= 'datetime/' . ((int) floor(microtime(true) * 1000)) . ' ';
        $ua .= 'usrno/' . $userId . ' ';
        $ua .= 'appname/' . $appName . ' ';
        $ua .= 'session_origin/ ';
        $ua .= 'grant_type/ ';
        $ua .= 'appid/ ';
        $ua .= 'clientip/ ';
        $ua .= 'devicename/Xiaomi_M2004j7ac ';
        $ua .= 'osversion/13 ';
        $ua .= 'platformversion/10 ';
        $ua .= 'accessmode/ ';
        $ua .= 'devicemodel/M2004J7AC ';
        return $ua;
    }

    /** Port of utils.GenerateContentDisposition. */
    public static function contentDisposition(string $fileName): string
    {
        $encodedName = str_replace('+', '%20', urlencode($fileName));
        $rfc5987 = '';
        $len = strlen($fileName);
        for ($i = 0; $i < $len; $i++) {
            $c = $fileName[$i];
            if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9')
                || $c === '-' || $c === '.' || $c === '_' || $c === '~') {
                $rfc5987 .= $c;
            } else {
                $rfc5987 .= sprintf('%%%02X', ord($c));
            }
        }
        return 'attachment; filename="' . $encodedName . '"; filename*=utf-8\'\'' . $rfc5987;
    }

    /**
     * Upload a local file to the Xunlei resumable S3 bucket using hand written
     * AWS SigV4 (single PUT for <= part size, multipart otherwise).
     *
     * @param array<string,mixed> $param resumable.params
     */
    public static function s3Upload(array $param, string $sourceFile, int $size): void
    {
        $accessKey = (string) ($param['access_key_id'] ?? '');
        $secretKey = (string) ($param['access_key_secret'] ?? '');
        $token = (string) ($param['security_token'] ?? '');
        $bucket = (string) ($param['bucket'] ?? '');
        $endpoint = (string) ($param['endpoint'] ?? '');
        $key = (string) ($param['key'] ?? '');

        $target = self::buildS3Target($endpoint, $bucket, $key);
        $uploader = static function (string $method, array $query, ?string $body, ?string $uploadFile, int $uploadSize) use ($target, $accessKey, $secretKey, $token): array {
            return self::signedS3Request($method, $target, $query, $body, $uploadFile, $uploadSize, $accessKey, $secretKey, $token);
        };

        if ($size <= self::S3_PART_SIZE) {
            if ($size === 0) {
                $uploader('PUT', [], '', null, 0);
            } else {
                $uploader('PUT', [], null, $sourceFile, $size);
            }
            return;
        }

        $partSize = self::S3_PART_SIZE;
        if ($size > self::S3_MAX_PARTS * self::S3_PART_SIZE) {
            $partSize = intdiv($size, self::S3_MAX_PARTS - 1);
            if ($partSize < 1) {
                $partSize = self::S3_PART_SIZE;
            }
        }

        $res = $uploader('POST', ['uploads' => ''], '', null, 0);
        if (!preg_match('#<UploadId>([^<]+)</UploadId>#', $res['body'], $m)) {
            throw new \RuntimeException('s3 init multipart failed: ' . mb_substr($res['body'], 0, 300));
        }
        $uploadId = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');

        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file: ' . $sourceFile);
        }
        $parts = [];
        $partNumber = 1;
        $offset = 0;
        try {
            while ($offset < $size) {
                $len = min($partSize, $size - $offset);
                fseek($fh, $offset);
                $data = '';
                $remaining = $len;
                while ($remaining > 0 && !feof($fh)) {
                    $chunk = fread($fh, min($remaining, 1048576));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $data .= $chunk;
                    $remaining -= strlen($chunk);
                }
                if (strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload part ' . $partNumber);
                }
                $up = $uploader('PUT', ['partNumber' => (string) $partNumber, 'uploadId' => $uploadId], $data, null, $len);
                $etag = trim((string) ($up['headers']['etag'] ?? ''));
                if ($etag === '') {
                    $etag = md5($data);
                }
                $parts[] = ['number' => $partNumber, 'etag' => $etag];
                $partNumber++;
                $offset += $len;
            }
        } finally {
            fclose($fh);
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload>';
        foreach ($parts as $p) {
            $etag = htmlspecialchars($p['etag'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xml .= '<Part><PartNumber>' . $p['number'] . '</PartNumber><ETag>' . $etag . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $uploader('POST', ['uploadId' => $uploadId], $xml, null, 0);
    }

    /**
     * @return array{scheme:string,hostHeader:string,path:string,url:string}
     */
    private static function buildS3Target(string $endpoint, string $bucket, string $key): array
    {
        // Mirror Go: endpoint = strings.TrimLeft(endpoint, bucket+".")
        $trimmed = $bucket !== '' ? ltrim($endpoint, $bucket . '.') : $endpoint;
        if ($trimmed === '') {
            $trimmed = $endpoint;
        }
        if (!preg_match('#^https?://#i', $trimmed)) {
            $trimmed = 'https://' . $trimmed;
        }
        $p = parse_url($trimmed);
        if (!is_array($p) || empty($p['host'])) {
            throw new \RuntimeException('invalid s3 endpoint: ' . $endpoint);
        }
        $scheme = strtolower((string) ($p['scheme'] ?? 'https'));
        $host = (string) $p['host'];
        $port = isset($p['port']) ? (int) $p['port'] : null;
        $basePath = (string) ($p['path'] ?? '');
        if ($bucket !== '' && !str_starts_with($host, $bucket . '.')) {
            $host = $bucket . '.' . $host;
        }
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }
        $hostHeader = $host . ($port !== null ? ':' . $port : '');
        $encodedKey = $key === '' ? '' : Path::encodePath(ltrim($key, '/'));
        $basePath = rtrim($basePath, '/');
        $path = ($basePath === '' ? '' : $basePath) . '/' . $encodedKey;
        if ($path === '') {
            $path = '/';
        }
        return [
            'scheme' => $scheme,
            'hostHeader' => $hostHeader,
            'path' => $path,
            'url' => $scheme . '://' . $hostHeader . $path,
        ];
    }

    /**
     * @param array{scheme:string,hostHeader:string,path:string,url:string} $target
     * @param array<string,string> $query
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private static function signedS3Request(
        string $method,
        array $target,
        array $query,
        ?string $body,
        ?string $uploadFile,
        int $uploadSize,
        string $accessKey,
        string $secretKey,
        string $sessionToken
    ): array {
        $canonicalQuery = self::canonicalQuery($query);
        $url = $target['url'] . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
        $payloadHash = $uploadFile !== null ? (string) hash_file('sha256', $uploadFile) : hash('sha256', $body ?? '');
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);

        $signHeaders = [
            'host' => $target['hostHeader'],
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        if ($sessionToken !== '') {
            $signHeaders['x-amz-security-token'] = $sessionToken;
        }
        ksort($signHeaders, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($signHeaders as $name => $value) {
            $value = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', array_keys($signHeaders));
        $region = 'xunlei';
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $canonicalRequest = $method . "\n" . $target['path'] . "\n" . $canonicalQuery . "\n"
            . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $headers = [
            'Host' => $target['hostHeader'],
            'X-Amz-Content-Sha256' => $payloadHash,
            'X-Amz-Date' => $amzDate,
            'Authorization' => $authorization,
        ];
        if ($sessionToken !== '') {
            $headers['X-Amz-Security-Token'] = $sessionToken;
        }
        if ($body !== null && str_contains($body, '<CompleteMultipartUpload')) {
            $headers['Content-Type'] = 'application/xml';
        }

        $options = ['timeout' => 300, 'follow' => false];
        if ($uploadFile !== null) {
            $options['upload_file'] = $uploadFile;
            $options['in_filesize'] = $uploadSize;
            $options['timeout'] = 0;
            $res = Http::request($method, $url, null, $headers, $options);
        } else {
            $res = Http::request($method, $url, $body, $headers, $options);
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('s3 upload failed, status: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
        }
        return $res;
    }

    /** @param array<string,string> $query */
    private static function canonicalQuery(array $query): string
    {
        if ($query === []) {
            return '';
        }
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[] = [rawurlencode((string) $k), rawurlencode((string) $v)];
        }
        usort($pairs, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
        $out = [];
        foreach ($pairs as [$k, $v]) {
            $out[] = $k . '=' . $v;
        }
        return implode('&', $out);
    }
}
