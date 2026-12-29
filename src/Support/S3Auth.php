<?php

declare(strict_types=1);

namespace OpenList\Support;

use OpenList\Http\Request;

/**
 * AWS Signature Version 4 verification for the built-in S3 server.
 * Supports Authorization-header signing and presigned query URLs.
 */
final class S3Auth
{
    /**
     * @param array<string,string> $credentials access key id => secret access key (empty = allow anonymous)
     * @param array<int,string> $pathCandidates canonical URI variants to try (raw, percent-encoded)
     * @return array{ok:bool,code:string,message:string,presigned:bool}
     */
    public static function verify(Request $request, array $pathCandidates, string $body, array $credentials): array
    {
        if ($credentials === []) {
            return ['ok' => true, 'code' => '', 'message' => '', 'presigned' => false];
        }
        $headers = [];
        foreach ($request->headers as $k => $v) {
            $headers[strtolower($k)] = trim((string) $v);
        }
        $rawQuery = '';
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $qpos = strpos($uri, '?');
        if ($qpos !== false) {
            $rawQuery = substr($uri, $qpos + 1);
        }
        $pairs = self::queryPairs($rawQuery);
        $qmap = [];
        foreach ($pairs as [$k, $v]) {
            $qmap[$k] = $v;
        }
        $presigned = isset($qmap['X-Amz-Signature']);
        $signature = '';
        $scope = '';
        $accessKey = '';
        $signedHeaders = '';
        $amzDate = '';
        $payloadHash = '';
        $canonicalQuery = '';
        $streamingPayload = '';

        if ($presigned) {
            foreach (['X-Amz-Algorithm', 'X-Amz-Credential', 'X-Amz-Date', 'X-Amz-Expires', 'X-Amz-SignedHeaders', 'X-Amz-Signature'] as $need) {
                if (!isset($qmap[$need]) || $qmap[$need] === '') {
                    return self::fail('AuthorizationQueryParametersError', 'Query-string authentication requires ' . $need);
                }
            }
            if ($qmap['X-Amz-Algorithm'] !== 'AWS4-HMAC-SHA256') {
                return self::fail('InvalidArgument', 'Unsupported signing algorithm');
            }
            $amzDate = $qmap['X-Amz-Date'];
            $signedHeaders = $qmap['X-Amz-SignedHeaders'];
            $signature = strtolower($qmap['X-Amz-Signature']);
            $credParts = explode('/', $qmap['X-Amz-Credential'], 2);
            $accessKey = (string) ($credParts[0] ?? '');
            $scope = (string) ($credParts[1] ?? '');
            $payloadHash = 'UNSIGNED-PAYLOAD';
            $filtered = [];
            foreach ($pairs as [$k, $v]) {
                if ($k === 'X-Amz-Signature') {
                    continue;
                }
                $filtered[] = [$k, $v];
            }
            $canonicalQuery = self::canonicalQuery($filtered);
            $expires = (int) $qmap['X-Amz-Expires'];
            $ts = strtotime($qmap['X-Amz-Date']);
            if ($ts === false) {
                return self::fail('AuthorizationQueryParametersError', 'Invalid X-Amz-Date');
            }
            if (time() > $ts + $expires + 5) {
                return self::fail('AccessDenied', 'Request has expired');
            }
            if ($expires < 1 || $expires > 604800) {
                return self::fail('AuthorizationQueryParametersError', 'X-Amz-Expires is out of range');
            }
        } else {
            $auth = $headers['authorization'] ?? '';
            if (preg_match('/^AWS4-HMAC-SHA256\s+Credential=([^,\s]+)\s*,\s*SignedHeaders=([^,\s]+)\s*,\s*Signature=([0-9a-fA-F]+)$/', $auth, $m)) {
                $credParts = explode('/', $m[1], 2);
                $accessKey = (string) ($credParts[0] ?? '');
                $scope = (string) ($credParts[1] ?? '');
                $signedHeaders = $m[2];
                $signature = strtolower($m[3]);
                $amzDate = $headers['x-amz-date'] ?? '';
                if ($amzDate === '') {
                    return self::fail('AccessDenied', 'Missing x-amz-date header');
                }
                $payloadHash = $headers['x-amz-content-sha256'] ?? '';
                if ($payloadHash === '') {
                    if (in_array($request->method, ['GET', 'HEAD', 'DELETE', 'OPTIONS'], true)) {
                        $payloadHash = hash('sha256', '');
                    } else {
                        return self::fail('AccessDenied', 'Missing x-amz-content-sha256 header');
                    }
                }
                $streamingPayload = '';
                if (in_array($payloadHash, ['STREAMING-AWS4-HMAC-SHA256-PAYLOAD', 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER', 'STREAMING-UNSIGNED-PAYLOAD-TRAILER'], true)) {
                    $streamingPayload = $payloadHash;
                } elseif ($payloadHash !== 'UNSIGNED-PAYLOAD' && !hash_equals($payloadHash, hash('sha256', $body))) {
                    return self::fail('XAmzContentSHA256Mismatch', 'The provided x-amz-content-sha256 header does not match the payload');
                }
                $canonicalQuery = self::canonicalQuery($pairs);
            } else {
                // AWS Signature Version 2 (header form, common with older clients).
                if (preg_match('/^AWS\s+([^:\s]+):(\S+)$/', $auth, $m)) {
                    $accessKey = $m[1];
                    $signature = $m[2];
                    if (!isset($credentials[$accessKey])) {
                        return self::fail('InvalidAccessKeyId', 'The AWS Access Key Id you provided does not exist in our records.');
                    }
                    $date = $headers['date'] ?? '';
                    if ($date === '' && isset($headers['x-amz-date'])) {
                        $date = $headers['x-amz-date'];
                    }
                    $resource = self::v2Resource($pathCandidates[0] ?? '', $pairs);
                    $sts = $request->method . "\n" . ($headers['content-md5'] ?? '') . "\n"
                        . ($headers['content-type'] ?? '') . "\n" . $date . "\n" . self::v2AmzHeaders($headers) . $resource;
                    $expected = base64_encode(hash_hmac('sha1', $sts, $credentials[$accessKey], true));
                    if (hash_equals($expected, $signature)) {
                        return ['ok' => true, 'code' => '', 'message' => '', 'presigned' => false];
                    }
                    return self::fail('SignatureDoesNotMatch', 'The request signature we calculated does not match the signature you provided.');
                }
                return self::fail('AccessDenied', 'Access Denied');
            }
        }

        $scopeBits = explode('/', $scope);
        if (count($scopeBits) !== 4) {
            return self::fail('AuthorizationHeaderMalformed', 'Malformed credential scope');
        }
        [$date, $region, $service, $terminal] = $scopeBits;
        if ($service !== 's3' || $terminal !== 'aws4_request') {
            return self::fail('AuthorizationHeaderMalformed', 'Invalid credential scope');
        }
        if ($date !== substr($amzDate, 0, 8)) {
            return self::fail('AuthorizationHeaderMalformed', 'Credential date does not match request date');
        }
        if (!isset($credentials[$accessKey])) {
            return self::fail('InvalidAccessKeyId', 'The AWS Access Key Id you provided does not exist in our records.');
        }
        $secret = $credentials[$accessKey];

        $names = array_values(array_unique(array_filter(explode(';', $signedHeaders))));
        sort($names, SORT_STRING);
        $signedHeadersNorm = implode(';', $names);
        $canonicalHeaders = '';
        foreach ($names as $name) {
            $value = $name === 'host' ? ($headers['host'] ?? (string) ($_SERVER['HTTP_HOST'] ?? '')) : ($headers[$name] ?? '');
            $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signingKey = self::signingKey($secret, $date, $region);
        foreach ($pathCandidates as $rawPath) {
            $canonicalRequest = $request->method . "\n" . $rawPath . "\n" . $canonicalQuery . "\n"
                . $canonicalHeaders . "\n" . $signedHeadersNorm . "\n" . $payloadHash;
            $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
            $expected = hash_hmac('sha256', $stringToSign, $signingKey);
            if (hash_equals($expected, $signature)) {
                $res = ['ok' => true, 'code' => '', 'message' => '', 'presigned' => $presigned];
                if ($streamingPayload !== '') {
                    $res['streaming'] = $streamingPayload;
                    $res['signing_key'] = bin2hex($signingKey);
                    $res['amz_date'] = $amzDate;
                    $res['scope'] = $scope;
                    $res['signature'] = $signature;
                }
                return $res;
            }
        }
        return self::fail('SignatureDoesNotMatch', 'The request signature we calculated does not match the signature you provided.');
    }

    /** @return array{ok:bool,code:string,message:string,presigned:bool} */
    private static function fail(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'presigned' => false];
    }

    /** @return array<int,array{0:string,1:string}> */
    public static function queryPairs(string $raw): array
    {
        $pairs = [];
        if ($raw === '') {
            return $pairs;
        }
        foreach (explode('&', $raw) as $part) {
            if ($part === '') {
                continue;
            }
            $pos = strpos($part, '=');
            $k = $pos === false ? $part : substr($part, 0, $pos);
            $v = $pos === false ? '' : substr($part, $pos + 1);
            $pairs[] = [rawurldecode(str_replace('+', ' ', $k)), rawurldecode(str_replace('+', ' ', $v))];
        }
        return $pairs;
    }

    /** @param array<int,array{0:string,1:string}> $pairs */
    public static function canonicalQuery(array $pairs): string
    {
        $enc = [];
        foreach ($pairs as [$k, $v]) {
            $enc[] = [rawurlencode($k), rawurlencode($v)];
        }
        usort($enc, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
        return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $enc));
    }

    private static function signingKey(string $secret, string $date, string $region): string
    {
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    /** @param array<int,array{0:string,1:string}> $pairs */
    private static function v2Resource(string $rawPath, array $pairs): string
    {
        $sub = [];
        $wanted = ['acl', 'delete', 'lifecycle', 'location', 'logging', 'notification', 'partNumber', 'policy', 'requestPayment', 'torrent', 'uploadId', 'uploads', 'versionId', 'versioning', 'versions', 'website'];
        foreach ($pairs as [$k, $v]) {
            if (in_array($k, $wanted, true)) {
                $sub[$k] = $v;
            }
        }
        $qs = '';
        if ($sub !== []) {
            ksort($sub);
            $parts = [];
            foreach ($sub as $k => $v) {
                $parts[] = $v === '' ? $k : $k . '=' . $v;
            }
            $qs = '?' . implode('&', $parts);
        }
        return rawurldecode($rawPath) . $qs;
    }

    /** @param array<string,string> $headers */
    private static function v2AmzHeaders(array $headers): string
    {
        $amz = [];
        foreach ($headers as $k => $v) {
            if (str_starts_with($k, 'x-amz-')) {
                $amz[$k] = trim(preg_replace('/\s+/', ' ', $v) ?? $v);
            }
        }
        ksort($amz);
        $out = '';
        foreach ($amz as $k => $v) {
            $out .= $k . ':' . $v . "\n";
        }
        return $out;
    }
}
