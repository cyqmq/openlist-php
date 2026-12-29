<?php

declare(strict_types=1);

namespace OpenList\Http;

use OpenList\Support\RateLimiter;

/**
 * Extracts the uploaded file from a request.
 *
 * PHP only populates $_FILES for POST requests, but the OpenList frontend
 * uploads with "PUT /api/fs/form" (multipart/form-data). For those requests
 * the body is parsed incrementally from php://input into a temp file, with a
 * single-file stream scanner (no full-body buffering).
 */
final class MultipartParser
{
    /**
     * @return array{tmpFile:string, name:string, type:string, size:int, uploaded:bool}|null
     */
    public static function extractFile(Request $request, string $tmpDir, int $bytesPerSecond = -1): ?array
    {
        // Native upload (POST multipart) or if PHP already parsed it.
        if (!empty($_FILES['file']) && is_array($_FILES['file'])) {
            $f = $_FILES['file'];
            $tmp = (string) ($f['tmp_name'] ?? '');
            if ($tmp !== '' && is_file($tmp)) {
                return [
                    'tmpFile' => $tmp,
                    'name' => (string) ($f['name'] ?? ''),
                    'type' => (string) ($f['type'] ?? ''),
                    'size' => (int) ($f['size'] ?? filesize($tmp)),
                    'uploaded' => true,
                ];
            }
        }
        $ct = $request->header('content-type');
        if (!preg_match('/^multipart\/form-data/i', $ct)) {
            return null;
        }
        if (!preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $ct, $m)) {
            return null;
        }
        $boundary = $m[1] !== '' ? $m[1] : $m[2];
        return self::parseSinglePart((string) $boundary, $tmpDir, $bytesPerSecond);
    }

    private static function parseSinglePart(string $boundary, string $tmpDir, int $bytesPerSecond = -1): ?array
    {
        $in = @fopen('php://input', 'rb');
        if ($in === false) {
            return null;
        }
        $delim = "--" . $boundary;
        $buf = '';
        $state = 0; // 0 = before first boundary, 1 = headers, 2 = body
        $out = null;
        $tmp = '';
        $name = '';
        $type = 'application/octet-stream';
        $total = 0;

        while (!feof($in)) {
            $chunk = fread($in, 65536);
            if ($chunk === false) {
                break;
            }
            $buf .= $chunk;

            if ($state === 0) {
                $pos = strpos($buf, $delim);
                if ($pos === false) {
                    // Keep only a tail long enough to match a boundary split across chunks.
                    $keep = strlen($delim) + 4;
                    if (strlen($buf) > $keep) {
                        $buf = substr($buf, -$keep);
                    }
                    continue;
                }
                $buf = substr($buf, $pos + strlen($delim));
                if (str_starts_with($buf, '--')) {
                    break; // empty form
                }
                if (str_starts_with($buf, "\r\n")) {
                    $buf = substr($buf, 2);
                } elseif (str_starts_with($buf, "\n")) {
                    $buf = substr($buf, 1);
                }
                $state = 1;
            }

            if ($state === 1) {
                $pos = strpos($buf, "\r\n\r\n");
                $sepLen = 4;
                if ($pos === false) {
                    $pos = strpos($buf, "\n\n");
                    $sepLen = 2;
                }
                if ($pos === false) {
                    continue;
                }
                $headerBlock = substr($buf, 0, $pos);
                $buf = substr($buf, $pos + $sepLen);
                // Only the first part is needed; it is always the file in OpenList's uploader.
                foreach (preg_split('/\r?\n/', $headerBlock) ?: [] as $line) {
                    if (stripos($line, 'content-disposition:') === 0) {
                        if (preg_match('/filename="([^"]*)"/i', $line, $mm)) {
                            $name = $mm[1];
                        } elseif (preg_match('/filename\*=UTF-8\'\'([^;\s]+)/i', $line, $mm)) {
                            $name = rawurldecode($mm[1]);
                        }
                    } elseif (stripos($line, 'content-type:') === 0) {
                        $type = trim(substr($line, 13));
                    }
                }
                $tmp = tempnam($tmpDir, 'olphp_up_');
                if ($tmp === false) {
                    fclose($in);
                    return null;
                }
                $out = fopen($tmp, 'wb');
                if ($out === false) {
                    fclose($in);
                    @unlink($tmp);
                    return null;
                }
                $state = 2;
            }

            if ($state === 2) {
                $endMarker = "\r\n" . $delim;
                $pos = strpos($buf, $endMarker);
                if ($pos === false) {
                    $keep = strlen($endMarker) - 1;
                    if (strlen($buf) > $keep) {
                        $writeLen = strlen($buf) - $keep;
                        fwrite($out, substr($buf, 0, $writeLen));
                        RateLimiter::throttle($writeLen, $bytesPerSecond);
                        $total += $writeLen;
                        $buf = substr($buf, $writeLen);
                    }
                } else {
                    fwrite($out, substr($buf, 0, $pos));
                    RateLimiter::throttle($pos, $bytesPerSecond);
                    $total += $pos;
                    fclose($out);
                    fclose($in);
                    // The browser sends the real filename in the multipart header; File-Path
                    // is authoritative for the destination directory on the server side.
                    return [
                        'tmpFile' => $tmp,
                        'name' => $name,
                        'type' => $type !== '' ? $type : 'application/octet-stream',
                        'size' => $total,
                        'uploaded' => false,
                    ];
                }
            }
        }
        if ($out !== null) {
            fclose($out);
        }
        fclose($in);
        if ($tmp !== '' && is_file($tmp) && $total > 0) {
            return ['tmpFile' => $tmp, 'name' => $name, 'type' => $type, 'size' => $total, 'uploaded' => false];
        }
        if ($tmp !== '') {
            @unlink($tmp);
        }
        return null;
    }
}
