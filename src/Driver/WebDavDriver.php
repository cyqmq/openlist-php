<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;

/**
 * Port of drivers/webdav (a WebDAV *client* storage), built on ext-curl.
 *
 * Addition example:
 *   {"address":"https://dav.example.com/dav","username":"u","password":"p",
 *    "root_folder_path":"/","vendor":"other","tls_insecure_skip_verify":false}
 */
final class WebDavDriver extends AbstractDriver
{
    private string $base = '';
    private string $username = '';
    private string $password = '';
    private string $rootPath = '/';
    private bool $insecure = false;

    public static function info(): array
    {
        return self::makeInfo('WebDav', [
            'local_sort' => true,
            'default_root' => '/',
            'prefer_proxy' => true,
        ], [
            ['name' => 'vendor', 'type' => 'select', 'default' => 'other', 'options' => 'sharepoint,other', 'required' => false, 'help' => ''],
            ['name' => 'address', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'username', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'password', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'tls_insecure_skip_verify', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
        ]);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for the WebDav driver');
        }
        $address = trim((string) ($this->addition['address'] ?? ''));
        if ($address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->base = rtrim($address, '/');
        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $root = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->rootPath = $root;
        $this->insecure = in_array(strtolower((string) ($this->addition['tls_insecure_skip_verify'] ?? 'false')), ['1', 'true', 'yes'], true);
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . $actual);
        if ($this->rootPath === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootPath : Path::join($this->rootPath, $actual);
    }

    private function urlFor(string $remotePath): string
    {
        $segments = explode('/', trim($remotePath, '/'));
        $encoded = implode('/', array_map('rawurlencode', $segments));
        return $this->base . '/' . $encoded;
    }

    /**
     * @param array<int,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request(string $method, string $url, array $headers = [], ?string $body = null, ?string $uploadFile = null): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $auth = base64_encode($this->username . ':' . $this->password);
        $headers[] = 'Authorization: Basic ' . $auth;
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_SSL_VERIFYPEER => !$this->insecure,
            CURLOPT_SSL_VERIFYHOST => $this->insecure ? 0 : 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if ($uploadFile !== null) {
            $fh = @fopen($uploadFile, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open upload file');
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = (int) filesize($uploadFile);
            $opts[CURLOPT_TIMEOUT] = 0;
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($errno !== 0 || $result === false) {
            throw new \RuntimeException('webdav request failed: ' . $error);
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result];
    }

    /**
     * @return array<int,array{path:string,name:string,is_dir:bool,size:int,modified:int}>
     */
    private function propfind(string $remotePath, int $depth): array
    {
        $url = $this->urlFor($remotePath);
        $body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/><d:getcontentlength/><d:getlastmodified/><d:getetag/><d:getcontenttype/></d:prop></d:propfind>';
        $res = $this->request('PROPFIND', $url, ['Depth: ' . $depth, 'Content-Type: application/xml; charset=utf-8'], $body);
        if ($res['status'] === 404) {
            throw new \RuntimeException('object not found');
        }
        if ($res['status'] !== 207 && $res['status'] !== 200) {
            throw new \RuntimeException('webdav propfind failed, status: ' . $res['status']);
        }
        $entries = self::parseMultistatus($res['body']);
        $targetPath = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $targetNorm = rtrim('/' . ltrim($targetPath, '/'), '/');
        if ($targetNorm === '') {
            $targetNorm = '/';
        }
        $out = [];
        foreach ($entries as $e) {
            $hrefPath = rawurldecode((string) parse_url($e['href'], PHP_URL_PATH));
            if ($hrefPath === '') {
                $hrefPath = $e['href'];
            }
            $norm = rtrim('/' . ltrim($hrefPath, '/'), '/');
            if ($norm === '') {
                $norm = '/';
            }
            $name = $e['name'] !== '' ? $e['name'] : Path::base($norm);
            $out[] = [
                'path' => $norm,
                'name' => $name,
                'is_dir' => $e['is_dir'],
                'size' => $e['size'],
                'modified' => $e['modified'],
                'self' => $norm === $targetNorm,
            ];
        }
        return $out;
    }

    /**
     * @return array<int,array{href:string,name:string,is_dir:bool,size:int,modified:int}>
     */
    private static function parseMultistatus(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new \RuntimeException('invalid webdav multistatus response');
        }
        $xp = new \DOMXPath($dom);
        $responses = $xp->query('//*[local-name()="response"]');
        $out = [];
        if ($responses === false) {
            return [];
        }
        foreach ($responses as $response) {
            $hrefNodes = $xp->query('.//*[local-name()="href"]', $response);
            if ($hrefNodes === false || $hrefNodes->length === 0) {
                continue;
            }
            $href = trim($hrefNodes->item(0)->textContent);
            $isDir = false;
            $size = 0;
            $modified = 0;
            $name = '';
            $propstats = $xp->query('.//*[local-name()="propstat"]', $response);
            $props = [];
            if ($propstats !== false && $propstats->length > 0) {
                foreach ($propstats as $ps) {
                    $statusNode = $xp->query('.//*[local-name()="status"]', $ps);
                    $statusText = $statusNode !== false && $statusNode->length > 0 ? $statusNode->item(0)->textContent : '';
                    if ($statusText !== '' && !str_contains($statusText, ' 200 ')) {
                        continue;
                    }
                    $propNodes = $xp->query('.//*[local-name()="prop"]', $ps);
                    if ($propNodes !== false && $propNodes->length > 0) {
                        $props[] = $propNodes->item(0);
                    }
                }
            } else {
                $propNodes = $xp->query('.//*[local-name()="prop"]', $response);
                if ($propNodes !== false && $propNodes->length > 0) {
                    $props[] = $propNodes->item(0);
                }
            }
            foreach ($props as $prop) {
                foreach ($prop->childNodes as $child) {
                    if (!($child instanceof \DOMElement)) {
                        continue;
                    }
                    $ln = strtolower($child->localName);
                    if ($ln === 'resourcetype') {
                        foreach ($child->childNodes as $rc) {
                            if ($rc instanceof \DOMElement && strtolower($rc->localName) === 'collection') {
                                $isDir = true;
                            }
                        }
                    } elseif ($ln === 'getcontentlength') {
                        $size = (int) trim($child->textContent);
                    } elseif ($ln === 'getlastmodified') {
                        $ts = strtotime(trim($child->textContent));
                        if ($ts !== false) {
                            $modified = $ts;
                        }
                    } elseif ($ln === 'displayname') {
                        $name = trim($child->textContent);
                    }
                }
            }
            $out[] = ['href' => $href, 'name' => $name, 'is_dir' => $isDir, 'size' => $size, 'modified' => $modified];
        }
        return $out;
    }

    public function list(string $dir): array
    {
        $remote = $this->remotePath($dir);
        $entries = $this->propfind($remote, 1);
        $out = [];
        foreach ($entries as $e) {
            if (!empty($e['self'])) {
                continue;
            }
            $obj = new Obj();
            $obj->name = $e['name'];
            $obj->isDir = $e['is_dir'];
            $obj->size = $e['is_dir'] ? 0 : $e['size'];
            $obj->modified = $e['modified'];
            $obj->created = $e['modified'];
            $obj->path = Path::join($dir, $e['name']);
            $obj->id = $obj->path;
            $obj->provider = 'WebDav';
            $out[] = $obj;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . $path);
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'WebDav';
            return $obj;
        }
        $entries = $this->propfind($this->remotePath($path), 0);
        $found = null;
        foreach ($entries as $e) {
            if (!empty($e['self'])) {
                $found = $e;
                break;
            }
        }
        if ($found === null) {
            if ($entries === []) {
                throw new \RuntimeException('object not found');
            }
            $found = $entries[0];
        }
        $obj = new Obj();
        $obj->name = Path::base($path);
        $obj->isDir = (bool) $found['is_dir'];
        $obj->size = $found['is_dir'] ? 0 : (int) $found['size'];
        $obj->modified = (int) $found['modified'];
        $obj->created = $obj->modified;
        $obj->path = $path;
        $obj->id = $path;
        $obj->provider = 'WebDav';
        return $obj;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $this->remotePath($path);
        return [
            'kind' => 'remote',
            'url' => $this->urlFor($remote),
            'headers' => ['Authorization' => 'Basic ' . base64_encode($this->username . ':' . $this->password)],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        // MKCOL creates one collection; create intermediate collections as needed.
        $prefix = '';
        $segments = explode('/', trim($remote, '/'));
        $count = count($segments);
        foreach ($segments as $i => $seg) {
            $prefix .= '/' . $seg;
            if ($i < $count - 1) {
                // best-effort creation of parents
                try {
                    $this->request('MKCOL', $this->urlFor($prefix));
                } catch (\Throwable) {
                }
            }
        }
        $res = $this->request('MKCOL', $this->urlFor($remote));
        if (!in_array($res['status'], [200, 201, 204, 405], true)) {
            throw new \RuntimeException('webdav mkcol failed, status: ' . $res['status']);
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $remote = $this->remotePath(Path::join($dstDir, $name));
        $res = $this->request('PUT', $this->urlFor($remote), ['Content-Type: application/octet-stream'], null, $sourceFile);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('webdav put failed, status: ' . $res['status']);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath($path);
        $res = $this->request('DELETE', $this->urlFor($remote));
        if (!in_array($res['status'], [200, 204, 404], true)) {
            throw new \RuntimeException('webdav delete failed, status: ' . $res['status']);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $this->moveTo($path, Path::join(Path::dir($path), $newName));
    }

    private function moveTo(string $srcPath, string $dstPath): void
    {
        $src = $this->remotePath($srcPath);
        $dst = $this->remotePath($dstPath);
        $res = $this->request('MOVE', $this->urlFor($src), ['Destination: ' . $this->urlFor($dst), 'Overwrite: T']);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('webdav move failed, status: ' . $res['status']);
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        if (Path::isSubPath($srcPath, Path::join($dstDir, $newName))) {
            throw new \RuntimeException('the destination folder is a subfolder of the source folder');
        }
        $this->moveTo($srcPath, Path::join($dstDir, $newName));
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        if (Path::isSubPath($srcPath, Path::join($dstDir, $newName))) {
            throw new \RuntimeException('the destination folder is a subfolder of the source folder');
        }
        $src = $this->remotePath($srcPath);
        $dst = $this->remotePath(Path::join($dstDir, $newName));
        $res = $this->request('COPY', $this->urlFor($src), ['Destination: ' . $this->urlFor($dst), 'Overwrite: T', 'Depth: infinity']);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('webdav copy failed, status: ' . $res['status']);
        }
    }
}
