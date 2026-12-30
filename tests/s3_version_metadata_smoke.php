<?php

declare(strict_types=1);

/**
 * Self-contained test for S3 server object metadata persistence, versioned
 * CopyObject sources, ListObjectVersions pagination, placeholder versioning and
 * pre-versioning / null-version / delete-marker behaviour.
 *
 * Boots App with a temporary data dir and Local storage; no HTTP server needed.
 * Usage: php tests/s3_version_metadata_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Controller\S3ServerController;
use OpenList\Http\Request;
use OpenList\Http\Response;

$passed = 0;
$failed = 0;
function s3mvcheck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

function s3mvrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? s3mvrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

function s3mvbody(Response $resp): string
{
    if ($resp->stream !== null) {
        // The S3 stream writers call ob_flush(); use a non-flushable buffer so
        // the body stays captured instead of leaking to stdout.
        $flags = PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_REMOVABLE;
        ob_start(null, 0, $flags);
        ($resp->stream)($resp);
        return (string) ob_get_clean();
    }
    return $resp->body;
}

/** @return array{status:int,headers:array<string,string>,body:string} */
function s3mvcall(string $method, string $path, array $query = [], array $headers = [], ?string $body = null): array
{
    global $controller;
    $req = new Request();
    $req->method = strtoupper($method);
    $req->path = $path;
    $req->rawPath = $path;
    $req->query = $query;
    $req->headers = [];
    foreach ($headers as $k => $v) {
        $req->headers[strtolower((string) $k)] = trim((string) $v);
    }
    $req->remoteAddr = '127.0.0.1';
    if ($body !== null) {
        $req->setRawBody($body);
    }
    $resp = $controller->handle($req, true);
    $norm = [];
    foreach ($resp->headers as $k => $v) {
        $norm[strtolower((string) $k)] = (string) $v;
    }
    return ['status' => $resp->status, 'headers' => $norm, 'body' => s3mvbody($resp)];
}

function s3mvput(string $bucket, string $key, string $body, array $headers = []): array
{
    return s3mvcall('PUT', '/' . $bucket . '/' . $key, [], $headers, $body);
}

function s3mvget(string $bucket, string $key, array $query = [], array $headers = []): array
{
    return s3mvcall('GET', '/' . $bucket . '/' . $key, $query, $headers);
}

function s3mvhead(string $bucket, string $key, array $query = [], array $headers = []): array
{
    return s3mvcall('HEAD', '/' . $bucket . '/' . $key, $query, $headers);
}

function s3mvdel(string $bucket, string $key, array $query = []): array
{
    return s3mvcall('DELETE', '/' . $bucket . '/' . $key, $query);
}

/** @return array{versions:array<int,array<string,mixed>>,nextKey:string,nextVersion:string,truncated:bool,keyMarker:string,versionMarker:string} */
function s3mvversions(string $bucket, array $query = []): array
{
    $r = s3mvcall('GET', '/' . $bucket, array_merge(['versions' => ''], $query));
    $out = [
        'status' => $r['status'],
        'raw' => $r['body'],
        'versions' => [],
        'nextKey' => '',
        'nextVersion' => '',
        'truncated' => false,
        'keyMarker' => '',
        'versionMarker' => '',
    ];
    if ($r['status'] !== 200) {
        return $out;
    }
    $prev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $ok = $dom->loadXML($r['body'], LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) {
        return $out;
    }
    $xp = new DOMXPath($dom);
    $text = static function (DOMXPath $xp, string $query, ?DOMNode $ctx = null): string {
        $nodes = $ctx !== null ? $xp->query($query, $ctx) : $xp->query($query);
        return ($nodes !== false && $nodes->length > 0) ? trim($nodes->item(0)->textContent) : '';
    };
    $out['nextKey'] = $text($xp, '//*[local-name()="NextKeyMarker"]');
    $out['nextVersion'] = $text($xp, '//*[local-name()="NextVersionIdMarker"]');
    $out['truncated'] = $text($xp, '//*[local-name()="IsTruncated"]') === 'true';
    $out['keyMarker'] = $text($xp, '//*[local-name()="KeyMarker"]');
    $out['versionMarker'] = $text($xp, '//*[local-name()="VersionIdMarker"]');
    $nodes = $xp->query('//*[local-name()="Version" or local-name()="DeleteMarker"]');
    if ($nodes !== false) {
        foreach ($nodes as $n) {
            $out['versions'][] = [
                'kind' => $n->localName,
                'key' => $text($xp, './*[local-name()="Key"]', $n),
                'versionId' => $text($xp, './*[local-name()="VersionId"]', $n),
                'isLatest' => $text($xp, './*[local-name()="IsLatest"]', $n) === 'true',
                'etag' => $text($xp, './*[local-name()="ETag"]', $n),
                'size' => (int) $text($xp, './*[local-name()="Size"]', $n),
            ];
        }
    }
    return $out;
}

function s3mvsetversioning(string $bucket, string $status): array
{
    $xml = '<?xml version="1.0" encoding="UTF-8"?><VersioningConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<Status>' . htmlspecialchars($status, ENT_XML1) . '</Status></VersioningConfiguration>';
    return s3mvcall('PUT', '/' . $bucket, ['versioning' => ''], ['Content-Type' => 'application/xml'], $xml);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-s3mv-' . bin2hex(random_bytes(4));
$data = $tmp . DIRECTORY_SEPARATOR . 'data';
$fixtureM = $tmp . DIRECTORY_SEPARATOR . 'root-meta';
$fixtureP = $tmp . DIRECTORY_SEPARATOR . 'root-pre';
mkdir($data, 0777, true);
mkdir($fixtureM, 0777, true);
mkdir($fixtureP, 0777, true);
putenv('OPENLIST_DATA=' . $data);
$_ENV['OPENLIST_DATA'] = $data;
$_SERVER['OPENLIST_DATA'] = $data;
putenv('OPENLIST_S3_ENABLE=true');
$_ENV['OPENLIST_S3_ENABLE'] = 'true';
$_SERVER['OPENLIST_S3_ENABLE'] = 'true';
putenv('OPENLIST_S3_PORT=-1');
$_ENV['OPENLIST_S3_PORT'] = '-1';
$_SERVER['OPENLIST_S3_PORT'] = '-1';
putenv('OPENLIST_LOG_ENABLE=false');
$_ENV['OPENLIST_LOG_ENABLE'] = 'false';
$_SERVER['OPENLIST_LOG_ENABLE'] = 'false';

$app = App::boot($root);
$app->store->createStorage([
    'mount_path' => '/s3meta',
    'order' => 0,
    'driver' => 'Local',
    'addition' => json_encode(['root_folder_path' => $fixtureM, 'show_hidden' => true]),
    'status' => 'work',
    'disabled' => false,
]);
$app->store->createStorage([
    'mount_path' => '/s3pre',
    'order' => 0,
    'driver' => 'Local',
    'addition' => json_encode(['root_folder_path' => $fixtureP, 'show_hidden' => true]),
    'status' => 'work',
    'disabled' => false,
]);
$app->settings->set('s3_access_key_id', '');
$app->settings->set('s3_secret_access_key', '');
$app->settings->set('s3_buckets', json_encode([
    ['name' => 'mbucket', 'path' => '/s3meta'],
    ['name' => 'pbucket', 'path' => '/s3pre'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$app->settings->set('s3_versioning', '{}');
$controller = new S3ServerController($app);

echo "== Metadata / response headers (unversioned) ==\n";
$metaHeaders = [
    'Content-Type' => 'application/x-custom',
    'Cache-Control' => 'max-age=60',
    'Content-Disposition' => 'inline; filename="custom.bin"',
    'Content-Encoding' => 'identity',
    'Content-Language' => 'zh-CN',
    'Expires' => 'Wed, 21 Oct 2030 07:28:00 GMT',
    'X-Amz-Meta-Author' => 'Alice',
    'X-Amz-Meta-Color' => 'Blue',
];
$mb = 'metadata body';
$r = s3mvput('mbucket', 'meta.txt', $mb, $metaHeaders);
s3mvcheck($r['status'] === 200 && ($r['headers']['etag'] ?? '') === '"' . md5($mb) . '"' && @file_get_contents($fixtureM . '/meta.txt') === $mb, 'PUT object with metadata writes object and ETag', $r);

$r = s3mvhead('mbucket', 'meta.txt');
$h = $r['headers'];
s3mvcheck(
    $r['status'] === 200
    && ($h['content-type'] ?? '') === 'application/x-custom'
    && ($h['cache-control'] ?? '') === 'max-age=60'
    && ($h['content-disposition'] ?? '') === 'inline; filename="custom.bin"'
    && ($h['content-encoding'] ?? '') === 'identity'
    && ($h['content-language'] ?? '') === 'zh-CN'
    && ($h['expires'] ?? '') === 'Wed, 21 Oct 2030 07:28:00 GMT'
    && ($h['x-amz-meta-author'] ?? '') === 'Alice'
    && ($h['x-amz-meta-color'] ?? '') === 'Blue'
    && ($h['content-length'] ?? '') === (string) strlen($mb),
    'HEAD returns persisted Content-Type, headers and x-amz-meta-*',
    $h
);

$r = s3mvget('mbucket', 'meta.txt');
$h = $r['headers'];
s3mvcheck(
    $r['status'] === 200
    && $r['body'] === $mb
    && ($h['content-type'] ?? '') === 'application/x-custom'
    && ($h['content-disposition'] ?? '') === 'inline; filename="custom.bin"'
    && ($h['cache-control'] ?? '') === 'max-age=60'
    && ($h['content-language'] ?? '') === 'zh-CN'
    && ($h['x-amz-meta-author'] ?? '') === 'Alice'
    && ($h['x-amz-meta-color'] ?? '') === 'Blue',
    'GET returns persisted metadata headers and body',
    $h
);

$r = s3mvget('mbucket', 'meta.txt', [], ['Range' => 'bytes=0-3']);
s3mvcheck($r['status'] === 206 && $r['body'] === 'meta' && ($r['headers']['content-type'] ?? '') === 'application/x-custom' && ($r['headers']['x-amz-meta-author'] ?? '') === 'Alice', 'Range GET still returns persisted metadata headers', $r);

$r = s3mvput('mbucket', 'meta.txt', 'replaced', ['Content-Type' => 'text/plain']);
$r2 = s3mvget('mbucket', 'meta.txt');
s3mvcheck(
    $r['status'] === 200
    && $r2['status'] === 200
    && $r2['body'] === 'replaced'
    && ($r2['headers']['content-type'] ?? '') === 'text/plain'
    && !isset($r2['headers']['cache-control'])
    && !isset($r2['headers']['x-amz-meta-author'])
    && !isset($r2['headers']['x-amz-meta-color'])
    && str_contains((string) ($r2['headers']['content-disposition'] ?? ''), "filename*=utf-8''meta.txt"),
    'overwrite replaces metadata and falls back to generated Content-Disposition',
    $r2
);

file_put_contents($fixtureM . '/legacy.png', 'PNGDATA');
$r = s3mvget('mbucket', 'legacy.png');
$r2 = s3mvhead('mbucket', 'legacy.png');
s3mvcheck($r['status'] === 200 && $r['body'] === 'PNGDATA' && ($r['headers']['content-type'] ?? '') === 'image/png' && ($r2['headers']['content-type'] ?? '') === 'image/png', 'legacy object without metadata falls back to MIME type by extension', $r['headers']);

$r = s3mvput('mbucket', 'noct.json', '{}');
$r2 = s3mvget('mbucket', 'noct.json');
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && ($r2['headers']['content-type'] ?? '') === 'application/json', 'PUT without Content-Type falls back to extension MIME', $r2['headers']);

$r = s3mvput('mbucket', 'clear.txt', 'old', ['Content-Type' => 'text/x-old', 'X-Amz-Meta-Old' => 'yes']);
$r = s3mvdel('mbucket', 'clear.txt');
$r2 = s3mvput('mbucket', 'clear.txt', 'fresh');
$r3 = s3mvget('mbucket', 'clear.txt');
s3mvcheck($r['status'] === 204 && $r2['status'] === 200 && $r3['status'] === 200 && $r3['body'] === 'fresh' && !isset($r3['headers']['x-amz-meta-old']) && ($r3['headers']['content-type'] ?? '') === 'text/plain; charset=utf-8', 'DELETE clears metadata and later PUT starts clean', $r3['headers']);

$r = s3mvput('mbucket', 'src.bin', 'source-data', ['Content-Type' => 'application/x-source', 'Cache-Control' => 'no-transform', 'X-Amz-Meta-Tag' => 'source-tag']);
$r2 = s3mvcall('PUT', '/mbucket/dst.dat', [], ['x-amz-copy-source' => rawurlencode('/mbucket/src.bin')]);
$r3 = s3mvget('mbucket', 'dst.dat');
$h = $r3['headers'];
s3mvcheck(
    $r['status'] === 200 && $r2['status'] === 200
    && $r3['status'] === 200 && $r3['body'] === 'source-data'
    && ($h['content-type'] ?? '') === 'application/x-source'
    && ($h['cache-control'] ?? '') === 'no-transform'
    && ($h['x-amz-meta-tag'] ?? '') === 'source-tag',
    'CopyObject preserves source metadata and Content-Type',
    $h
);

$r = s3mvcall('PUT', '/mbucket/rep.dat', [], [
    'x-amz-copy-source' => rawurlencode('/mbucket/src.bin'),
    'x-amz-metadata-directive' => 'REPLACE',
    'Content-Type' => 'application/x-replaced',
    'X-Amz-Meta-Tag' => 'replaced-tag',
]);
$r2 = s3mvget('mbucket', 'rep.dat');
$h = $r2['headers'];
s3mvcheck(
    $r['status'] === 200
    && $r2['status'] === 200 && $r2['body'] === 'source-data'
    && ($h['content-type'] ?? '') === 'application/x-replaced'
    && ($h['x-amz-meta-tag'] ?? '') === 'replaced-tag'
    && !isset($h['cache-control']),
    'CopyObject with x-amz-metadata-directive REPLACE uses request metadata',
    $h
);

$r = s3mvcall('PUT', '/mbucket/badcopy.txt', [], ['x-amz-copy-source' => 'no-slash']);
s3mvcheck($r['status'] === 400 && str_contains($r['body'], 'InvalidArgument'), 'CopyObject rejects malformed copy source with 400', $r['body']);
$r = s3mvcall('PUT', '/mbucket/badcopy2.txt', [], ['x-amz-copy-source' => rawurlencode('/mbucket/not-there.bin')]);
s3mvcheck($r['status'] === 404 && str_contains($r['body'], 'NoSuchKey'), 'CopyObject missing source returns 404 NoSuchKey', $r['body']);
$r = s3mvcall('PUT', '/mbucket/badcopy3.txt', [], ['x-amz-copy-source' => rawurlencode('/mbucket/src.bin'), 'x-amz-metadata-directive' => 'BOGUS']);
s3mvcheck($r['status'] === 400 && str_contains($r['body'], 'InvalidArgument'), 'CopyObject invalid metadata directive returns 400', $r['body']);

echo "== Pre-versioning null version + metadata ==\n";
$r = s3mvput('pbucket', 'pre.txt', 'pre-body', ['Content-Type' => 'text/x-pre', 'X-Amz-Meta-Gen' => 'first']);
s3mvcheck($r['status'] === 200 && !isset($r['headers']['x-amz-version-id']), 'pre-versioning PUT has no version id header', $r['headers']);
$r = s3mvput('pbucket', 'pre-del.txt', 'pre-del-body', ['Content-Type' => 'text/x-predel', 'X-Amz-Meta-Pre' => 'old']);
s3mvcheck($r['status'] === 200, 'create second pre-versioning object', $r);

$r = s3mvsetversioning('pbucket', 'Enabled');
s3mvcheck($r['status'] === 200, 'enable versioning on pbucket', $r['body']);

$r = s3mvget('pbucket', 'pre.txt');
$h = $r['headers'];
s3mvcheck(
    $r['status'] === 200 && $r['body'] === 'pre-body'
    && ($h['x-amz-version-id'] ?? '') === 'null'
    && ($h['content-type'] ?? '') === 'text/x-pre'
    && ($h['x-amz-meta-gen'] ?? '') === 'first',
    'pre-versioning current object is null version and keeps metadata',
    $h
);
$r2 = s3mvhead('pbucket', 'pre.txt');
s3mvcheck(
    $r2['status'] === 200 && ($r2['headers']['x-amz-version-id'] ?? '') === 'null'
    && ($r2['headers']['content-type'] ?? '') === 'text/x-pre'
    && ($r2['headers']['x-amz-meta-gen'] ?? '') === 'first'
    && ($r2['headers']['content-length'] ?? '') === '8',
    'HEAD pre-versioning current object returns null version + metadata',
    $r2['headers']
);
$r = s3mvget('pbucket', 'pre.txt', ['versionId' => 'null']);
s3mvcheck(
    $r['status'] === 200 && $r['body'] === 'pre-body'
    && ($r['headers']['x-amz-version-id'] ?? '') === 'null'
    && ($r['headers']['x-amz-meta-gen'] ?? '') === 'first',
    'GET ?versionId=null serves pre-versioning object with metadata',
    $r['headers']
);
$lv = s3mvversions('pbucket', ['prefix' => 'pre.txt']);
s3mvcheck(
    count($lv['versions']) === 1
    && $lv['versions'][0]['kind'] === 'Version'
    && $lv['versions'][0]['versionId'] === 'null'
    && $lv['versions'][0]['isLatest'] === true,
    'ListObjectVersions shows pre-versioning object as latest null version',
    $lv['versions']
);

$r = s3mvput('pbucket', 'pre.txt', 'v2-body', ['Content-Type' => 'text/x-v2', 'X-Amz-Meta-Gen' => 'second']);
$v2 = (string) ($r['headers']['x-amz-version-id'] ?? '');
s3mvcheck($r['status'] === 200 && $v2 !== '' && $v2 !== 'null', 'overwriting pre-versioning object creates generated version', $r['headers']);
$r = s3mvput('pbucket', 'pre.txt', 'v3-body', ['Content-Type' => 'text/x-v3', 'X-Amz-Meta-Gen' => 'third']);
$v3 = (string) ($r['headers']['x-amz-version-id'] ?? '');
s3mvcheck($r['status'] === 200 && $v3 !== '' && $v3 !== $v2 && $v3 !== 'null', 'second generated version has distinct id', $r['headers']);

$r = s3mvget('pbucket', 'pre.txt');
s3mvcheck($r['status'] === 200 && $r['body'] === 'v3-body' && ($r['headers']['x-amz-version-id'] ?? '') === $v3 && ($r['headers']['content-type'] ?? '') === 'text/x-v3' && ($r['headers']['x-amz-meta-gen'] ?? '') === 'third', 'GET current returns latest version content and metadata', $r);
$r = s3mvget('pbucket', 'pre.txt', ['versionId' => 'null']);
s3mvcheck($r['status'] === 200 && $r['body'] === 'pre-body' && ($r['headers']['x-amz-version-id'] ?? '') === 'null' && ($r['headers']['content-type'] ?? '') === 'text/x-pre' && ($r['headers']['x-amz-meta-gen'] ?? '') === 'first', 'archived pre-versioning null version keeps old metadata', $r);
$r = s3mvget('pbucket', 'pre.txt', ['versionId' => $v2]);
s3mvcheck($r['status'] === 200 && $r['body'] === 'v2-body' && ($r['headers']['content-type'] ?? '') === 'text/x-v2' && ($r['headers']['x-amz-meta-gen'] ?? '') === 'second', 'older generated version keeps its own metadata', $r);
$lv = s3mvversions('pbucket', ['prefix' => 'pre.txt']);
$lvOk = count($lv['versions']) === 3
    && $lv['versions'][0]['versionId'] === $v3 && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['versionId'] === $v2 && $lv['versions'][1]['isLatest'] === false
    && $lv['versions'][2]['versionId'] === 'null' && $lv['versions'][2]['isLatest'] === false;
s3mvcheck($lvOk, 'ListObjectVersions orders newest first and marks only current latest', $lv['versions']);

echo "== CopyObject with source versionId / URL encoding ==\n";
$r = s3mvcall('PUT', '/pbucket/copy-v2.dat', [], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt') . '?versionId=' . $v2]);
$r2 = s3mvget('pbucket', 'copy-v2.dat');
$h = $r2['headers'];
s3mvcheck(
    $r['status'] === 200
    && str_contains($r['body'], '<CopyObjectResult')
    && ($r['headers']['x-amz-copy-source-version-id'] ?? '') === $v2
    && $r2['status'] === 200 && $r2['body'] === 'v2-body'
    && ($h['content-type'] ?? '') === 'text/x-v2'
    && ($h['x-amz-meta-gen'] ?? '') === 'second',
    'CopyObject ?versionId reads source version content and metadata',
    ['copy' => $r['headers'], 'get' => $h]
);

$r = s3mvcall('PUT', '/pbucket/copy-null.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt') . '?versionId=null']);
$r2 = s3mvget('pbucket', 'copy-null.txt');
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'pre-body' && ($r2['headers']['content-type'] ?? '') === 'text/x-pre' && ($r2['headers']['x-amz-meta-gen'] ?? '') === 'first', 'CopyObject ?versionId=null copies null version with metadata', $r2);

$r = s3mvcall('PUT', '/pbucket/copy-encoded.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt?versionId=' . $v2)]);
$r2 = s3mvget('pbucket', 'copy-encoded.txt');
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'v2-body' && ($r2['headers']['x-amz-meta-gen'] ?? '') === 'second', 'CopyObject handles fully percent-encoded ?versionId= query', $r);

$r = s3mvcall('PUT', '/pbucket/copy-encsep.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt') . '?versionId%3D' . $v2]);
$r2 = s3mvget('pbucket', 'copy-encsep.txt');
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'v2-body', 'CopyObject handles percent-encoded query separator', $r);

$r = s3mvput('pbucket', 'dir space/q+name.txt', 'special-v1', ['Content-Type' => 'text/x-special', 'X-Amz-Meta-Special' => 'one']);
$sv1 = (string) ($r['headers']['x-amz-version-id'] ?? '');
$r = s3mvput('pbucket', 'dir space/q+name.txt', 'special-v2', ['Content-Type' => 'text/x-special2', 'X-Amz-Meta-Special' => 'two']);
$sv2 = (string) ($r['headers']['x-amz-version-id'] ?? '');
$r = s3mvcall('PUT', '/pbucket/copy-special.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/dir space/q+name.txt') . '?versionId=' . $sv1]);
$r2 = s3mvget('pbucket', 'copy-special.txt');
s3mvcheck(
    $r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'special-v1'
    && ($r2['headers']['content-type'] ?? '') === 'text/x-special'
    && ($r2['headers']['x-amz-meta-special'] ?? '') === 'one',
    'CopyObject decodes spaces/slashes/plus in key with versionId',
    $r2
);
$r = s3mvcall('PUT', '/pbucket/copy-special2.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/dir space/q+name.txt?versionId=' . $sv2)]);
$r2 = s3mvget('pbucket', 'copy-special2.txt');
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'special-v2' && ($r2['headers']['x-amz-meta-special'] ?? '') === 'two', 'CopyObject handles fully encoded source with special key and versionId', $r2);

// Direct parser checks for keys containing an encoded '?' (illegal filename on Windows).
$parse = new ReflectionMethod(S3ServerController::class, 'parseCopySource');
$parse->setAccessible(true);
$p1 = $parse->invoke($controller, rawurlencode('/bucket/q?name.txt') . '?versionId=abc');
$p2 = $parse->invoke($controller, rawurlencode('/bucket/q?name.txt?versionId=abc'));
$p3 = $parse->invoke($controller, rawurlencode('/bucket/q?name.txt'));
s3mvcheck(
    is_array($p1) && ($p1['bucket'] ?? '') === 'bucket' && ($p1['key'] ?? '') === 'q?name.txt' && ($p1['versionId'] ?? '') === 'abc'
    && is_array($p2) && ($p2['bucket'] ?? '') === 'bucket' && ($p2['key'] ?? '') === 'q?name.txt' && ($p2['versionId'] ?? '') === 'abc'
    && is_array($p3) && ($p3['bucket'] ?? '') === 'bucket' && ($p3['key'] ?? '') === 'q?name.txt' && ($p3['versionId'] ?? null) === null,
    'parseCopySource separates ?versionId= before URL-decoding key (raw and encoded forms)',
    [$p1, $p2, $p3]
);
$p4 = $parse->invoke($controller, rawurlencode('/bucket/pre.txt') . '?versionId%3Dabc');
s3mvcheck(is_array($p4) && ($p4['versionId'] ?? '') === 'abc', 'parseCopySource accepts percent-encoded query separator', $p4);

$r = s3mvcall('PUT', '/pbucket/copy-badv.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt') . '?versionId=no-such-version']);
s3mvcheck($r['status'] === 404 && str_contains($r['body'], 'NoSuchVersion'), 'CopyObject unknown source versionId returns 404 NoSuchVersion', $r['body']);

echo "== Multipart metadata and UploadPartCopy version source ==\n";
$r = s3mvcall('POST', '/pbucket/multi.bin', ['uploads' => ''], ['Content-Type' => 'application/x-multi', 'Cache-Control' => 'private', 'X-Amz-Meta-Part' => 'yes']);
preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m);
$uploadId = $m[1] ?? '';
s3mvcheck($r['status'] === 200 && $uploadId !== '', 'CreateMultipartUpload with metadata', $r['body']);
$r = s3mvcall('PUT', '/pbucket/multi.bin', ['partNumber' => '1', 'uploadId' => $uploadId], [], 'multipart-data');
$partEtag = (string) ($r['headers']['etag'] ?? '');
$complete = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>'
    . htmlspecialchars($partEtag, ENT_XML1) . '</ETag></Part></CompleteMultipartUpload>';
$r = s3mvcall('POST', '/pbucket/multi.bin', ['uploadId' => $uploadId], ['Content-Type' => 'application/xml'], $complete);
$r2 = s3mvget('pbucket', 'multi.bin');
$h = $r2['headers'];
s3mvcheck(
    $r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'multipart-data'
    && ($h['content-type'] ?? '') === 'application/x-multi'
    && ($h['cache-control'] ?? '') === 'private'
    && ($h['x-amz-meta-part'] ?? '') === 'yes'
    && !empty($r['headers']['x-amz-version-id']),
    'CompleteMultipartUpload persists metadata and version id',
    $h
);

$r = s3mvcall('POST', '/pbucket/mpcopy.bin', ['uploads' => ''], ['Content-Type' => 'application/x-mpcopy']);
preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m);
$up2 = $m[1] ?? '';
$r = s3mvcall('PUT', '/pbucket/mpcopy.bin', ['partNumber' => '1', 'uploadId' => $up2], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt') . '?versionId=' . $v2]);
preg_match('#<ETag>([^<]+)</ETag>#', $r['body'], $m);
$partEtag2 = $m[1] ?? '';
s3mvcheck($r['status'] === 200 && str_contains($r['body'], '<CopyPartResult') && $partEtag2 === '"' . md5('v2-body') . '"', 'UploadPartCopy reads source versionId content', $r['body']);
$complete2 = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>'
    . htmlspecialchars($partEtag2, ENT_XML1) . '</ETag></Part></CompleteMultipartUpload>';
$r = s3mvcall('POST', '/pbucket/mpcopy.bin', ['uploadId' => $up2], ['Content-Type' => 'application/xml'], $complete2);
$r2 = s3mvget('pbucket', 'mpcopy.bin');
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && $r2['body'] === 'v2-body' && ($r2['headers']['content-type'] ?? '') === 'application/x-mpcopy', 'Complete multipart after UploadPartCopy version source', $r2);

echo "== Pre-versioning DELETE / null version / delete markers ==\n";
$r = s3mvdel('pbucket', 'pre-del.txt');
$pdm = (string) ($r['headers']['x-amz-version-id'] ?? '');
s3mvcheck($r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && $pdm !== '' && $pdm !== 'null' && !file_exists($fixtureP . '/pre-del.txt'), 'DELETE under Enabled archives pre-versioning object as null and creates marker', $r);
$r = s3mvget('pbucket', 'pre-del.txt');
s3mvcheck($r['status'] === 404 && str_contains($r['body'], 'NoSuchKey') && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && ($r['headers']['x-amz-version-id'] ?? '') === $pdm, 'GET current after pre-versioning delete marker returns 404 + marker headers', $r);
$r = s3mvget('pbucket', 'pre-del.txt', ['versionId' => 'null']);
s3mvcheck($r['status'] === 200 && $r['body'] === 'pre-del-body' && ($r['headers']['x-amz-version-id'] ?? '') === 'null' && ($r['headers']['content-type'] ?? '') === 'text/x-predel' && ($r['headers']['x-amz-meta-pre'] ?? '') === 'old', 'archived null version readable after delete marker', $r);
$lv = s3mvversions('pbucket', ['prefix' => 'pre-del.txt']);
s3mvcheck(
    count($lv['versions']) === 2
    && $lv['versions'][0]['kind'] === 'DeleteMarker' && $lv['versions'][0]['versionId'] === $pdm && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['kind'] === 'Version' && $lv['versions'][1]['versionId'] === 'null' && $lv['versions'][1]['isLatest'] === false,
    'ListObjectVersions shows delete marker latest and archived null version',
    $lv['versions']
);
$r = s3mvdel('pbucket', 'pre-del.txt', ['versionId' => $pdm]);
$r2 = s3mvget('pbucket', 'pre-del.txt');
s3mvcheck(
    $r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true'
    && $r2['status'] === 200 && $r2['body'] === 'pre-del-body'
    && ($r2['headers']['x-amz-version-id'] ?? '') === 'null'
    && ($r2['headers']['content-type'] ?? '') === 'text/x-predel'
    && ($r2['headers']['x-amz-meta-pre'] ?? '') === 'old',
    'deleting marker version restores archived null version + metadata',
    $r2
);
$lv = s3mvversions('pbucket', ['prefix' => 'pre-del.txt']);
s3mvcheck(count($lv['versions']) === 1 && $lv['versions'][0]['versionId'] === 'null' && $lv['versions'][0]['isLatest'] === true, 'restored null version listed as latest', $lv['versions']);

$r = s3mvdel('pbucket', 'pre.txt');
$marker = (string) ($r['headers']['x-amz-version-id'] ?? '');
s3mvcheck($r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && $marker !== '' && !file_exists($fixtureP . '/pre.txt'), 'DELETE current versioned object creates delete marker and removes file', $r);
$r = s3mvget('pbucket', 'pre.txt');
s3mvcheck($r['status'] === 404 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && ($r['headers']['x-amz-version-id'] ?? '') === $marker, 'GET current while delete marker latest returns 404 with marker headers', $r);
$r = s3mvget('pbucket', 'pre.txt', ['versionId' => $v2]);
s3mvcheck($r['status'] === 200 && $r['body'] === 'v2-body' && ($r['headers']['x-amz-meta-gen'] ?? '') === 'second', 'older version still readable while marker is current', $r);
$lv = s3mvversions('pbucket', ['prefix' => 'pre.txt']);
s3mvcheck(
    count($lv['versions']) === 4
    && $lv['versions'][0]['kind'] === 'DeleteMarker' && $lv['versions'][0]['versionId'] === $marker && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['versionId'] === $v3 && $lv['versions'][1]['isLatest'] === false
    && $lv['versions'][2]['versionId'] === $v2 && $lv['versions'][2]['isLatest'] === false
    && $lv['versions'][3]['versionId'] === 'null' && $lv['versions'][3]['isLatest'] === false,
    'ListObjectVersions includes delete marker + all versions with latest flags',
    $lv['versions']
);
$r = s3mvcall('PUT', '/pbucket/copy-dm.txt', [], ['x-amz-copy-source' => rawurlencode('/pbucket/pre.txt') . '?versionId=' . $marker]);
s3mvcheck($r['status'] === 404 && str_contains($r['body'], 'NoSuchKey') && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true', 'CopyObject from delete marker version returns 404 with marker header', $r);

$r = s3mvdel('pbucket', 'pre.txt', ['versionId' => $marker]);
$r2 = s3mvget('pbucket', 'pre.txt');
s3mvcheck($r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && $r2['status'] === 200 && $r2['body'] === 'v3-body' && ($r2['headers']['x-amz-version-id'] ?? '') === $v3 && ($r2['headers']['x-amz-meta-gen'] ?? '') === 'third', 'deleting marker version restores latest object version with metadata', $r2);
$r = s3mvdel('pbucket', 'pre.txt', ['versionId' => 'null']);
$r2 = s3mvget('pbucket', 'pre.txt', ['versionId' => 'null']);
$r3 = s3mvget('pbucket', 'pre.txt', ['versionId' => $v3]);
s3mvcheck($r['status'] === 204 && $r2['status'] === 404 && $r3['status'] === 200 && $r3['body'] === 'v3-body', 'DELETE ?versionId=null removes old null version only', [$r2['status'], $r3['status']]);
$r = s3mvdel('pbucket', 'pre.txt', ['versionId' => $v3]);
$r2 = s3mvget('pbucket', 'pre.txt');
s3mvcheck($r['status'] === 204 && $r2['status'] === 200 && $r2['body'] === 'v2-body' && ($r2['headers']['x-amz-version-id'] ?? '') === $v2 && ($r2['headers']['content-type'] ?? '') === 'text/x-v2', 'deleting current version restores previous version with metadata', $r2);
$r = s3mvdel('pbucket', 'pre.txt', ['versionId' => $v2]);
$r2 = s3mvget('pbucket', 'pre.txt');
$r3 = s3mvget('pbucket', 'pre.txt', ['versionId' => $v2]);
s3mvcheck($r['status'] === 204 && $r2['status'] === 404 && !isset($r2['headers']['x-amz-delete-marker']) && $r3['status'] === 404 && str_contains($r3['body'], 'NoSuchVersion'), 'deleting last version removes object without leaving delete marker', [$r2, $r3]);
$lv = s3mvversions('pbucket', ['prefix' => 'pre.txt']);
s3mvcheck(count($lv['versions']) === 0, 'no versions remain for fully deleted key', $lv['versions']);

echo "== Suspended versioning (null replace / null delete marker) ==\n";
$r = s3mvput('pbucket', 'susp.txt', 'enabled-original', ['Content-Type' => 'text/x-a', 'X-Amz-Meta-Stage' => 'A']);
$va = (string) ($r['headers']['x-amz-version-id'] ?? '');
$r = s3mvsetversioning('pbucket', 'Suspended');
$r2 = s3mvcall('GET', '/' . 'pbucket', ['versioning' => '']);
s3mvcheck($r['status'] === 200 && $r2['status'] === 200 && str_contains($r2['body'], '<Status>Suspended</Status>'), 'PUT ?versioning Suspended persists', $r2['body']);

$r = s3mvput('pbucket', 'susp.txt', 'suspended-null', ['Content-Type' => 'text/x-susp', 'X-Amz-Meta-Stage' => 'S']);
$r2 = s3mvget('pbucket', 'susp.txt');
$r3 = s3mvget('pbucket', 'susp.txt', ['versionId' => $va]);
s3mvcheck(
    $r['status'] === 200 && ($r['headers']['x-amz-version-id'] ?? '') === 'null'
    && $r2['status'] === 200 && $r2['body'] === 'suspended-null'
    && ($r2['headers']['x-amz-version-id'] ?? '') === 'null'
    && ($r2['headers']['content-type'] ?? '') === 'text/x-susp'
    && ($r2['headers']['x-amz-meta-stage'] ?? '') === 'S'
    && $r3['status'] === 200 && $r3['body'] === 'enabled-original'
    && ($r3['headers']['x-amz-meta-stage'] ?? '') === 'A',
    'suspended PUT creates null version with metadata while old version stays readable',
    ['put' => $r['headers'], 'get' => $r2['headers'], 'old' => $r3['headers']]
);
$lv = s3mvversions('pbucket', ['prefix' => 'susp.txt']);
s3mvcheck(
    count($lv['versions']) === 2
    && $lv['versions'][0]['versionId'] === 'null' && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['versionId'] === $va && $lv['versions'][1]['isLatest'] === false,
    'ListObjectVersions reports suspended null version as latest',
    $lv['versions']
);
$r = s3mvput('pbucket', 'susp.txt', 'suspended-null2', ['Content-Type' => 'text/x-susp2', 'X-Amz-Meta-Stage' => 'S2']);
$r2 = s3mvget('pbucket', 'susp.txt', ['versionId' => 'null']);
$lv = s3mvversions('pbucket', ['prefix' => 'susp.txt']);
s3mvcheck(
    $r['status'] === 200 && ($r['headers']['x-amz-version-id'] ?? '') === 'null'
    && $r2['status'] === 200 && $r2['body'] === 'suspended-null2'
    && ($r2['headers']['content-type'] ?? '') === 'text/x-susp2'
    && ($r2['headers']['x-amz-meta-stage'] ?? '') === 'S2'
    && count($lv['versions']) === 2 && $lv['versions'][0]['versionId'] === 'null',
    'second suspended PUT replaces previous null version and metadata',
    ['get' => $r2, 'list' => $lv['versions']]
);
$r = s3mvdel('pbucket', 'susp.txt', ['versionId' => 'null']);
$r2 = s3mvget('pbucket', 'susp.txt');
s3mvcheck($r['status'] === 204 && $r2['status'] === 200 && $r2['body'] === 'enabled-original' && ($r2['headers']['x-amz-version-id'] ?? '') === $va && ($r2['headers']['x-amz-meta-stage'] ?? '') === 'A', 'deleting suspended null version restores previous versioned object', $r2);

$r = s3mvput('pbucket', 'susp.txt', 'susp3', ['Content-Type' => 'text/x-susp3', 'X-Amz-Meta-Stage' => 'S3']);
$r = s3mvdel('pbucket', 'susp.txt');
s3mvcheck($r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && ($r['headers']['x-amz-version-id'] ?? '') === 'null' && !file_exists($fixtureP . '/susp.txt'), 'suspended DELETE creates null delete marker', $r);
$r = s3mvget('pbucket', 'susp.txt');
s3mvcheck($r['status'] === 404 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && ($r['headers']['x-amz-version-id'] ?? '') === 'null', 'GET current with suspended null delete marker returns 404 + headers', $r);
$r2 = s3mvget('pbucket', 'susp.txt', ['versionId' => $va]);
$lv = s3mvversions('pbucket', ['prefix' => 'susp.txt']);
s3mvcheck(
    $r2['status'] === 200 && $r2['body'] === 'enabled-original'
    && count($lv['versions']) === 2
    && $lv['versions'][0]['kind'] === 'DeleteMarker' && $lv['versions'][0]['versionId'] === 'null' && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['versionId'] === $va && $lv['versions'][1]['isLatest'] === false,
    'suspended null delete marker listed latest, old version still readable',
    $lv['versions']
);
$r = s3mvdel('pbucket', 'susp.txt', ['versionId' => 'null']);
$r2 = s3mvget('pbucket', 'susp.txt');
s3mvcheck($r['status'] === 204 && $r2['status'] === 200 && $r2['body'] === 'enabled-original' && ($r2['headers']['x-amz-version-id'] ?? '') === $va, 'deleting suspended null marker restores previous version', $r2);

// Suspended placeholder object.
$r = s3mvput('pbucket', 'sfolder/', '', ['Content-Type' => 'application/x-sfolder', 'X-Amz-Meta-Dir' => 's']);
$lv = s3mvversions('pbucket', ['prefix' => 'sfolder/']);
s3mvcheck(
    $r['status'] === 200 && ($r['headers']['x-amz-version-id'] ?? '') === 'null' && is_dir($fixtureP . '/sfolder')
    && count($lv['versions']) === 1 && $lv['versions'][0]['key'] === 'sfolder/' && $lv['versions'][0]['versionId'] === 'null',
    'suspended placeholder PUT stores null version',
    ['put' => $r['headers'], 'list' => $lv['versions']]
);
$r = s3mvdel('pbucket', 'sfolder/');
$lv = s3mvversions('pbucket', ['prefix' => 'sfolder/']);
s3mvcheck(
    $r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && ($r['headers']['x-amz-version-id'] ?? '') === 'null'
    && count($lv['versions']) === 1 && $lv['versions'][0]['kind'] === 'DeleteMarker' && $lv['versions'][0]['key'] === 'sfolder/',
    'suspended placeholder DELETE stores null delete marker',
    $lv['versions']
);
$r = s3mvdel('pbucket', 'sfolder/', ['versionId' => 'null']);
$lv = s3mvversions('pbucket', ['prefix' => 'sfolder/']);
s3mvcheck($r['status'] === 204 && count($lv['versions']) === 0 && !is_dir($fixtureP . '/sfolder'), 'deleting suspended placeholder null marker removes placeholder', $lv['versions']);

echo "== Versioned placeholder keys ==\n";
$r = s3mvsetversioning('mbucket', 'Enabled');
s3mvcheck($r['status'] === 200, 'enable versioning on mbucket', $r['body']);

$r = s3mvput('mbucket', 'folder/', '', ['Content-Type' => 'application/x-dir', 'X-Amz-Meta-Dir' => 'one']);
$ph1 = (string) ($r['headers']['x-amz-version-id'] ?? '');
s3mvcheck($r['status'] === 200 && $ph1 !== '' && $ph1 !== 'null' && ($r['headers']['etag'] ?? '') === '"' . md5('') . '"' && is_dir($fixtureM . '/folder'), 'versioned placeholder PUT returns generated version id', $r);
$lv = s3mvversions('mbucket', ['prefix' => 'folder/']);
s3mvcheck(
    count($lv['versions']) === 1
    && $lv['versions'][0]['key'] === 'folder/' && $lv['versions'][0]['versionId'] === $ph1
    && $lv['versions'][0]['isLatest'] === true && $lv['versions'][0]['size'] === 0,
    'ListObjectVersions includes versioned placeholder key',
    $lv['versions']
);
$r = s3mvget('mbucket', 'folder/');
$h = $r['headers'];
s3mvcheck(
    $r['status'] === 200 && $r['body'] === ''
    && ($h['x-amz-version-id'] ?? '') === $ph1
    && ($h['content-type'] ?? '') === 'application/x-dir'
    && ($h['x-amz-meta-dir'] ?? '') === 'one'
    && ($h['content-length'] ?? '') === '0',
    'GET current versioned placeholder returns zero bytes + metadata',
    $h
);
$r = s3mvget('mbucket', 'folder/', ['versionId' => $ph1]);
s3mvcheck($r['status'] === 200 && $r['body'] === '' && ($r['headers']['x-amz-version-id'] ?? '') === $ph1 && ($r['headers']['x-amz-meta-dir'] ?? '') === 'one', 'GET ?versionId placeholder version', $r);
$r = s3mvhead('mbucket', 'folder/', ['versionId' => $ph1]);
s3mvcheck($r['status'] === 200 && ($r['headers']['content-length'] ?? '') === '0' && ($r['headers']['content-type'] ?? '') === 'application/x-dir' && ($r['headers']['x-amz-version-id'] ?? '') === $ph1, 'HEAD placeholder version returns size 0 + metadata', $r['headers']);
$r = s3mvhead('mbucket', 'folder/');
s3mvcheck($r['status'] === 200 && ($r['headers']['content-length'] ?? '') === '0' && ($r['headers']['x-amz-version-id'] ?? '') === $ph1, 'HEAD current placeholder returns size 0 + version id', $r['headers']);

$r = s3mvput('mbucket', 'folder/', '', ['Content-Type' => 'application/x-dir2', 'X-Amz-Meta-Dir' => 'two']);
$ph2 = (string) ($r['headers']['x-amz-version-id'] ?? '');
$lv = s3mvversions('mbucket', ['prefix' => 'folder/']);
$rOld = s3mvget('mbucket', 'folder/', ['versionId' => $ph1]);
s3mvcheck(
    $r['status'] === 200 && $ph2 !== '' && $ph2 !== $ph1
    && count($lv['versions']) === 2
    && $lv['versions'][0]['versionId'] === $ph2 && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['versionId'] === $ph1 && $lv['versions'][1]['isLatest'] === false
    && $rOld['status'] === 200 && ($rOld['headers']['x-amz-meta-dir'] ?? '') === 'one',
    'second placeholder PUT creates another version and keeps old metadata',
    ['ph2' => $ph2, 'list' => $lv['versions'], 'oldHeaders' => $rOld['headers']]
);

$r = s3mvdel('mbucket', 'folder/');
$pm = (string) ($r['headers']['x-amz-version-id'] ?? '');
$r2 = s3mvget('mbucket', 'folder/');
$r3 = s3mvget('mbucket', 'folder/', ['versionId' => $ph2]);
$lv = s3mvversions('mbucket', ['prefix' => 'folder/']);
s3mvcheck(
    $r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && $pm !== '' && !is_dir($fixtureM . '/folder')
    && $r2['status'] === 404 && ($r2['headers']['x-amz-delete-marker'] ?? '') === 'true' && ($r2['headers']['x-amz-version-id'] ?? '') === $pm
    && $r3['status'] === 200 && $r3['body'] === '' && ($r3['headers']['x-amz-version-id'] ?? '') === $ph2
    && count($lv['versions']) === 3
    && $lv['versions'][0]['kind'] === 'DeleteMarker' && $lv['versions'][0]['versionId'] === $pm && $lv['versions'][0]['isLatest'] === true
    && $lv['versions'][1]['versionId'] === $ph2 && $lv['versions'][1]['isLatest'] === false
    && $lv['versions'][2]['versionId'] === $ph1 && $lv['versions'][2]['isLatest'] === false,
    'placeholder DELETE creates delete marker, removes dir, keeps versions',
    ['delete' => $r['headers'], 'get' => $r2, 'old' => $r3['status'], 'list' => $lv['versions']]
);

$r = s3mvdel('mbucket', 'folder/', ['versionId' => $pm]);
$r2 = s3mvget('mbucket', 'folder/');
$lv = s3mvversions('mbucket', ['prefix' => 'folder/']);
s3mvcheck(
    $r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && is_dir($fixtureM . '/folder')
    && $r2['status'] === 200 && $r2['body'] === '' && ($r2['headers']['x-amz-version-id'] ?? '') === $ph2 && ($r2['headers']['x-amz-meta-dir'] ?? '') === 'two'
    && count($lv['versions']) === 2 && $lv['versions'][0]['versionId'] === $ph2 && $lv['versions'][0]['isLatest'] === true,
    'deleting placeholder marker restores previous placeholder version + metadata',
    ['get' => $r2, 'list' => $lv['versions']]
);
$r = s3mvdel('mbucket', 'folder/', ['versionId' => $ph1]);
$lv = s3mvversions('mbucket', ['prefix' => 'folder/']);
s3mvcheck($r['status'] === 204 && count($lv['versions']) === 1 && $lv['versions'][0]['versionId'] === $ph2 && $lv['versions'][0]['isLatest'] === true, 'delete old placeholder version leaves current intact', $lv['versions']);

// Non-empty placeholder directory must not recursively delete children.
$r = s3mvput('mbucket', 'folder2/', '', ['Content-Type' => 'application/x-dir']);
$phf = (string) ($r['headers']['x-amz-version-id'] ?? '');
$r = s3mvput('mbucket', 'folder2/child.txt', 'child');
$r = s3mvdel('mbucket', 'folder2/');
$pm2 = (string) ($r['headers']['x-amz-version-id'] ?? '');
$rChild = s3mvget('mbucket', 'folder2/child.txt');
$rCur = s3mvget('mbucket', 'folder2/');
s3mvcheck(
    $r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true'
    && @file_get_contents($fixtureM . '/folder2/child.txt') === 'child'
    && $rChild['status'] === 200 && $rChild['body'] === 'child'
    && $rCur['status'] === 404 && ($rCur['headers']['x-amz-delete-marker'] ?? '') === 'true',
    'placeholder DELETE does not recursively delete nested child objects',
    ['delete' => $r['headers'], 'child' => $rChild['status'], 'cur' => $rCur]
);
$r = s3mvdel('mbucket', 'folder2/', ['versionId' => $pm2]);
$rCur = s3mvget('mbucket', 'folder2/');
s3mvcheck(
    $r['status'] === 204 && $rCur['status'] === 200 && $rCur['body'] === ''
    && ($rCur['headers']['x-amz-version-id'] ?? '') === $phf
    && @file_get_contents($fixtureM . '/folder2/child.txt') === 'child',
    'deleting placeholder marker restores placeholder while children remain',
    $rCur
);

echo "== ListObjectVersions pagination ==\n";
$ids = [];
foreach ([['page/a.txt', 'a1'], ['page/a.txt', 'a2'], ['page/b.txt', 'b1'], ['page/b.txt', 'b2'], ['page/b.txt', 'b3'], ['page/c.txt', 'c1']] as $spec) {
    $r = s3mvput('mbucket', $spec[0], $spec[1]);
    $ids[] = (string) ($r['headers']['x-amz-version-id'] ?? '');
}
// Reassign named variables for clarity in expected ordering.
[$a1, $a2, $b1, $b2, $b3, $c1] = $ids;
$expected = [$a2, $a1, $b3, $b2, $b1, $c1];

$p1 = s3mvversions('mbucket', ['prefix' => 'page/', 'max-keys' => '2']);
s3mvcheck(
    $p1['status'] === 200 && $p1['truncated'] === true
    && count($p1['versions']) === 2
    && $p1['versions'][0]['key'] === 'page/a.txt' && $p1['versions'][0]['versionId'] === $a2 && $p1['versions'][0]['isLatest'] === true
    && $p1['versions'][1]['key'] === 'page/a.txt' && $p1['versions'][1]['versionId'] === $a1
    && $p1['nextKey'] === 'page/a.txt' && $p1['nextVersion'] === $a1,
    'ListObjectVersions max-keys=2 page 1 truncates mid-key with NextKeyMarker/NextVersionIdMarker',
    ['versions' => $p1['versions'], 'nextKey' => $p1['nextKey'], 'nextVersion' => $p1['nextVersion'], 'raw' => $p1['raw']]
);

$got = [];
$page = $p1;
$pages = 0;
while ($page['status'] === 200 && $page['truncated'] && $pages < 10) {
    foreach ($page['versions'] as $v) {
        $got[] = $v['versionId'];
    }
    $pages++;
    $page = s3mvversions('mbucket', [
        'prefix' => 'page/',
        'max-keys' => '2',
        'key-marker' => $page['nextKey'],
        'version-id-marker' => $page['nextVersion'],
    ]);
}
if ($page['status'] === 200) {
    foreach ($page['versions'] as $v) {
        $got[] = $v['versionId'];
    }
    $pages++;
}
s3mvcheck(
    $got === $expected && $page['status'] === 200 && $page['truncated'] === false
    && $page['nextKey'] === '' && $page['nextVersion'] === ''
    && $page['keyMarker'] === 'page/b.txt' && $page['versionMarker'] === $b2,
    'pagination with key-marker + version-id-marker resumes across keys without duplicates',
    ['got' => $got, 'expected' => $expected, 'lastPage' => $page]
);

$r = s3mvversions('mbucket', ['prefix' => 'page/', 'key-marker' => 'page/a.txt']);
$gotKeys = array_map(static fn (array $v): string => $v['key'], $r['versions']);
s3mvcheck(
    $r['status'] === 200 && $r['truncated'] === false
    && $r['keyMarker'] === 'page/a.txt' && $r['versionMarker'] === ''
    && count($r['versions']) === 4
    && !in_array('page/a.txt', $gotKeys, true)
    && $gotKeys === ['page/b.txt', 'page/b.txt', 'page/b.txt', 'page/c.txt'],
    'key-marker without version-id-marker skips the whole key',
    ['keys' => $gotKeys]
);

$r = s3mvversions('mbucket', ['prefix' => 'page/', 'key-marker' => 'page/a.txt', 'version-id-marker' => $a2]);
$gotIds = array_map(static fn (array $v): string => $v['versionId'], $r['versions']);
s3mvcheck(
    $r['status'] === 200 && $gotIds === [$a1, $b3, $b2, $b1, $c1]
    && $r['keyMarker'] === 'page/a.txt' && $r['versionMarker'] === $a2,
    'version-id-marker starts after the specified version of key-marker',
    $gotIds
);

// Delimiter/CommonPrefixes pagination interleaves prefix entries with keys.
$r = s3mvput('mbucket', 'pdir/root.txt', 'r1');
$r = s3mvput('mbucket', 'pdir/root.txt', 'r2');
$pr2 = (string) ($r['headers']['x-amz-version-id'] ?? '');
$r = s3mvput('mbucket', 'pdir/sub/x.txt', 'x1');
$pg1 = s3mvversions('mbucket', ['prefix' => 'pdir/', 'delimiter' => '/', 'max-keys' => '1']);
$pg2 = s3mvversions('mbucket', ['prefix' => 'pdir/', 'delimiter' => '/', 'max-keys' => '1', 'key-marker' => $pg1['nextKey'], 'version-id-marker' => $pg1['nextVersion']]);
$pg3 = s3mvversions('mbucket', ['prefix' => 'pdir/', 'delimiter' => '/', 'max-keys' => '1', 'key-marker' => $pg2['nextKey'], 'version-id-marker' => $pg2['nextVersion']]);
s3mvcheck(
    $pg1['status'] === 200 && $pg1['truncated'] === true && count($pg1['versions']) === 1 && $pg1['versions'][0]['versionId'] === $pr2 && $pg1['nextKey'] === 'pdir/root.txt'
    && $pg2['status'] === 200 && $pg2['truncated'] === true && count($pg2['versions']) === 1 && $pg2['versions'][0]['key'] === 'pdir/root.txt' && $pg2['nextKey'] === 'pdir/root.txt'
    && $pg3['status'] === 200 && $pg3['truncated'] === false && count($pg3['versions']) === 0
    && str_contains($pg3['raw'], '<CommonPrefixes><Prefix>pdir/sub/</Prefix></CommonPrefixes>'),
    'ListObjectVersions paginates CommonPrefixes as one item',
    ['p1' => $pg1, 'p2' => $pg2, 'p3' => $pg3]
);

// Cleanup temp workspace.
unset($controller, $app);
gc_collect_cycles();
s3mvrmdir($tmp);
s3mvcheck(!is_dir($tmp), 'cleanup temporary workspace');

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
