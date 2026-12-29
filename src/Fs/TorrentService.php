<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\App;
use OpenList\Support\Bencode;
use OpenList\Support\Path;

/**
 * Port of pkg/torrent + the JSON/CAS side of server/handles/torrent.go.
 *
 * Implements standard .torrent parse/generate, OpenList sharing seeds (OSS),
 * CAS payloads and conversion/diagnostics. Offline seed transfer/rapid-upload
 * against cloud drivers is intentionally limited to source HTTP saving here.
 */
final class TorrentService
{
    public const DEFAULT_PIECE_SIZE = 10485760;
    public const MAX_SEED_SIZE = 10485760;
    public const MAX_SEED_FILES = 100000;
    public const MAX_TORRENT_GEN_FILE_SIZE = 1073741824;

    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public static function casSliceSize(int $size): int
    {
        $default = 10485760;
        if ($size > $default * 2 * 999) {
            $v = (int) ceil(($size / 1999) / $default);
            return max(5, $v) * $default;
        }
        if ($size > $default * 999) {
            return $default * 2;
        }
        return $default;
    }

    private static function casPartCount(int $size, int $sliceSize): int
    {
        if ($size <= 0 || $sliceSize <= 0) {
            return 0;
        }
        return $size <= $sliceSize ? 1 : (int) ceil($size / $sliceSize);
    }

    /** @param array<int,string> $parts */
    private static function sliceMd5FromPieces(array $parts, string $fileMd5): string
    {
        if (count($parts) === 0) {
            return strtoupper($fileMd5);
        }
        if (count($parts) === 1) {
            return strtoupper((string) $parts[0]);
        }
        return strtoupper(md5(implode("\n", array_map('strtoupper', $parts))));
    }

    // ------------------------------------------------------------------
    // Torrent parse
    // ------------------------------------------------------------------

    /** @return array<string,mixed> internal torrent structure */
    public function decodeTorrent(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_SEED_SIZE) {
            throw new \RuntimeException('torrent data is too large (max 10MB)');
        }
        [$root, $infoRaw] = Bencode::decodeTorrent($bytes);
        if (!is_array($root) || array_is_list($root) && $root !== []) {
            throw new \RuntimeException('torrent: root is not a dict');
        }
        $info = $root['info'] ?? null;
        if (!is_array($info)) {
            throw new \RuntimeException('torrent: info is not a dict');
        }
        $name = (string) ($info['name'] ?? '');
        if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0") || $name === '.' || $name === '..') {
            throw new \RuntimeException('invalid torrent name');
        }
        $pieceLength = (int) ($info['piece length'] ?? 0);
        if ($pieceLength <= 0) {
            throw new \RuntimeException('invalid piece length');
        }
        $pieces = (string) ($info['pieces'] ?? '');
        if (strlen($pieces) % 20 !== 0) {
            throw new \RuntimeException('invalid pieces length');
        }
        $files = [];
        $total = 0;
        if (isset($info['files'])) {
            if (!is_array($info['files']) || count($info['files']) > self::MAX_SEED_FILES) {
                throw new \RuntimeException('invalid torrent file list');
            }
            foreach ($info['files'] as $f) {
                if (!is_array($f)) {
                    throw new \RuntimeException('invalid torrent file entry');
                }
                $len = (int) ($f['length'] ?? -1);
                if ($len < 0) {
                    throw new \RuntimeException('invalid file length');
                }
                $parts = $f['path'] ?? null;
                if (!is_array($parts) || $parts === []) {
                    throw new \RuntimeException('invalid file path');
                }
                $clean = [];
                foreach ($parts as $seg) {
                    $seg = (string) $seg;
                    if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, '/') || str_contains($seg, '\\') || str_contains($seg, "\0")) {
                        throw new \RuntimeException('invalid file path segment');
                    }
                    $clean[] = $seg;
                }
                $files[] = ['path' => implode('/', $clean), 'size' => $len];
                $total += $len;
            }
        } else {
            $len = (int) ($info['length'] ?? -1);
            if ($len < 0) {
                throw new \RuntimeException('invalid torrent length');
            }
            $files[] = ['path' => $name, 'size' => $len];
            $total = $len;
        }
        if ($total < 0) {
            throw new \RuntimeException('invalid total size');
        }
        if ($infoRaw === null) {
            $infoRaw = Bencode::encode($info);
        }
        $tor = [
            'name' => $name,
            'total_size' => $total,
            'piece_length' => $pieceLength,
            'piece_count' => intdiv(strlen($pieces), 20),
            'info_hash' => sha1($infoRaw),
            'files' => $files,
            'comment' => (string) ($root['comment'] ?? ''),
            'created_by' => (string) ($root['created by'] ?? ''),
            'creation_date' => (int) ($root['creation date'] ?? 0),
            'announce' => (string) ($root['announce'] ?? ''),
            'announce_list' => [],
            'pieces' => $pieces,
            'md5sum' => (string) ($info['md5sum'] ?? ''),
            'single' => !isset($info['files']),
            'x_openlist' => is_array($root['x-openlist'] ?? null) ? $root['x-openlist'] : null,
            'cas' => null,
        ];
        if (isset($root['announce-list']) && is_array($root['announce-list'])) {
            foreach ($root['announce-list'] as $tier) {
                if (!is_array($tier)) {
                    continue;
                }
                $urls = array_values(array_filter(array_map(static fn ($x) => is_string($x) ? $x : '', $tier), static fn ($x) => $x !== ''));
                if ($urls !== []) {
                    $tor['announce_list'][] = $urls;
                }
            }
        }
        if (isset($root['x-cas']) && is_array($root['x-cas'])) {
            $c = $root['x-cas'];
            $tor['cas'] = [
                'file_md5' => (string) ($c['file_md5'] ?? ''),
                'slice_md5' => (string) ($c['slice_md5'] ?? ''),
                'slice_md5s' => array_values(array_map('strval', (array) ($c['slice_md5s'] ?? []))),
                'slice_size' => (int) ($c['slice_size'] ?? 0),
                'cloud' => (string) ($c['cloud'] ?? ''),
            ];
        }
        return $tor;
    }

    /** @return array<string,mixed> ParseTorrentResp-shaped response */
    public function torrentResponse(array $tor): array
    {
        $resp = [
            'name' => $tor['name'],
            'total_size' => $tor['total_size'],
            'piece_length' => $tor['piece_length'],
            'piece_count' => $tor['piece_count'],
            'info_hash' => $tor['info_hash'],
            'files' => $tor['files'],
            'has_cas' => $tor['cas'] !== null,
        ];
        if ($tor['cas'] !== null) {
            $c = $tor['cas'];
            $resp['cas'] = [
                'file_md5' => $c['file_md5'], 'slice_md5' => $c['slice_md5'],
                'slice_size' => $c['slice_size'], 'cloud' => $c['cloud'],
            ];
        }
        return $resp;
    }

    /** @return array{data:string,info_hash:string,size:int} */
    public function generateTorrent(string $fileName, string $bytes, bool $withCas = false, int $pieceSize = 0, ?string $tracker = null): array
    {
        $pieceSize = $pieceSize > 0 ? $pieceSize : self::DEFAULT_PIECE_SIZE;
        $name = Path::base('/' . str_replace('\\', '/', $fileName));
        if ($name === '' || $name === '/') {
            $name = 'file.bin';
        }
        $pieces = '';
        $offset = 0;
        $total = strlen($bytes);
        while ($offset < $total || ($total === 0 && $offset === 0)) {
            $pieces .= sha1(substr($bytes, $offset, $pieceSize), true);
            $offset += $pieceSize;
            if ($total === 0) {
                break;
            }
        }
        $fileMd5 = strtoupper(md5($bytes));
        $info = ['length' => $total, 'name' => $name, 'piece length' => $pieceSize, 'pieces' => $pieces];
        if ($withCas) {
            $info['md5sum'] = strtolower($fileMd5);
        }
        $root = [
            'created by' => 'OpenList PHP',
            'creation date' => time(),
            'info' => $info,
        ];
        if ($tracker !== null && $tracker !== '') {
            $root['announce'] = $tracker;
        }
        if ($withCas) {
            $sliceSize = self::casSliceSize($total);
            $sliceMd5s = [];
            $off = 0;
            while ($off < $total || ($total === 0 && $off === 0)) {
                $sliceMd5s[] = strtoupper(md5(substr($bytes, $off, $sliceSize)));
                $off += $sliceSize;
                if ($total === 0) {
                    break;
                }
            }
            $root['x-cas'] = [
                'cloud' => '189',
                'file_md5' => $fileMd5,
                'slice_md5' => self::sliceMd5FromPieces($sliceMd5s, $fileMd5),
                'slice_size' => $sliceSize,
                'slice_md5s' => $sliceMd5s,
            ];
        }
        $data = Bencode::encode($root);
        return ['data' => $data, 'info_hash' => sha1(Bencode::encode($info)), 'size' => strlen($data)];
    }

    // ------------------------------------------------------------------
    // Seed normalization / validation / hashing helpers
    // ------------------------------------------------------------------

    private static function normFormat(string $format): string
    {
        $format = strtolower(ltrim(trim($format), '.'));
        if ($format === 'bt') {
            $format = 'torrent';
        }
        return $format;
    }

    /** @param array<string,mixed> $seed */
    private function fillAvailableHashes(array &$seed): void
    {
        $whole = [];
        $pieces = [];
        if (!empty($seed['global_pieces']) && is_array($seed['global_pieces'])) {
            $pieces['sha1'] = true;
        }
        foreach ((array) ($seed['files'] ?? []) as $f) {
            $h = is_array($f['hashes'] ?? null) ? $f['hashes'] : [];
            foreach (['md5', 'sha1', 'sha256'] as $a) {
                if ((string) ($h[$a] ?? '') !== '') {
                    $whole[$a] = true;
                }
            }
            if (is_array($h['pieces'] ?? null)) {
                foreach (['md5', 'sha1', 'sha256'] as $a) {
                    if (!empty($h['pieces'][$a])) {
                        $pieces[$a] = true;
                    }
                }
            }
        }
        $avail = [];
        $availP = [];
        foreach (['md5', 'sha1', 'sha256'] as $a) {
            if (!empty($whole[$a])) {
                $avail[] = $a;
            }
            if (!empty($pieces[$a])) {
                $availP[] = $a;
            }
        }
        $seed['available_hashes'] = $avail;
        $seed['available_piece_hashes'] = $availP;
    }

    /** @param array<string,mixed> $raw */
    private function normalizeSeed(array $raw): array
    {
        $seed = [
            'format' => (string) ($raw['format'] ?? 'openlist-sharing-seed'),
            'version' => (int) ($raw['version'] ?? 1),
            'name' => (string) ($raw['name'] ?? ''),
            'comment' => (string) ($raw['comment'] ?? ''),
            'created_at' => (string) ($raw['created_at'] ?? gmdate('Y-m-d\TH:i:s\Z')),
            'created_by' => (string) ($raw['created_by'] ?? ''),
            'piece_size' => (int) ($raw['piece_size'] ?? self::DEFAULT_PIECE_SIZE),
            'trackers' => array_values(array_filter(array_map('strval', (array) ($raw['trackers'] ?? [])), static fn ($x) => $x !== '')),
            'channels' => [],
            'files' => [],
        ];
        if ($seed['piece_size'] < 16384 || $seed['piece_size'] > 67108864) {
            $seed['piece_size'] = self::DEFAULT_PIECE_SIZE;
        }
        foreach ((array) ($raw['channels'] ?? []) as $ch) {
            if (is_array($ch) && (string) ($ch['driver'] ?? '') !== '') {
                $item = ['driver' => (string) $ch['driver']];
                if ((string) ($ch['mount_path'] ?? '') !== '') {
                    $item['mount_path'] = (string) $ch['mount_path'];
                }
                $seed['channels'][] = $item;
            }
        }
        if (isset($raw['global_pieces']) && is_array($raw['global_pieces'])) {
            $seed['global_pieces'] = array_values(array_map('strval', $raw['global_pieces']));
        }
        $files = $raw['files'] ?? null;
        if (!is_array($files) || count($files) === 0) {
            throw new \RuntimeException('seed must contain at least one file');
        }
        if (count($files) > self::MAX_SEED_FILES) {
            throw new \RuntimeException('seed exceeds maximum file count');
        }
        foreach ($files as $f) {
            if (!is_array($f)) {
                throw new \RuntimeException('seed file is not an object');
            }
            $path = str_replace('\\', '/', trim((string) ($f['path'] ?? '')));
            while (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }
            $path = ltrim($path, '/');
            if ($path === '' || $path === '.' || $path === '..') {
                throw new \RuntimeException('invalid seed file path');
            }
            foreach (explode('/', $path) as $seg) {
                if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, "\0")) {
                    throw new \RuntimeException('invalid seed file path');
                }
            }
            $size = (int) ($f['size'] ?? -1);
            if ($size < 0) {
                throw new \RuntimeException('invalid seed file size');
            }
            $hashes = is_array($f['hashes'] ?? null) ? $f['hashes'] : [];
            $normH = [];
            foreach (['md5', 'sha1', 'sha256', 'gcid'] as $a) {
                $v = strtolower((string) ($hashes[$a] ?? ''));
                if ($v !== '') {
                    $normH[$a] = $v;
                }
            }
            if (is_array($hashes['pieces'] ?? null)) {
                $pcs = [];
                foreach (['md5', 'sha1', 'sha256'] as $a) {
                    if (!empty($hashes['pieces'][$a]) && is_array($hashes['pieces'][$a])) {
                        $pcs[$a] = array_values(array_map(static fn ($x) => strtolower((string) $x), $hashes['pieces'][$a]));
                    }
                }
                if ($pcs !== []) {
                    $normH['pieces'] = $pcs;
                }
            }
            $item = ['path' => $path, 'size' => $size, 'hashes' => $normH];
            foreach (['modified', 'comment', 'cas_slice_md5', 'cas_create_time', 'cas_cloud'] as $k) {
                if ((string) ($f[$k] ?? '') !== '') {
                    $item[$k] = (string) $f[$k];
                }
            }
            if (isset($f['missing_channels']) && is_array($f['missing_channels'])) {
                $item['missing_channels'] = array_values(array_map('strval', $f['missing_channels']));
            }
            $sources = [];
            foreach ((array) ($f['sources'] ?? []) as $src) {
                if (!is_array($src) || (string) ($src['url'] ?? '') === '') {
                    continue;
                }
                $s = ['type' => (string) ($src['type'] ?? ''), 'url' => (string) $src['url']];
                foreach (['expires_at', 'share_id'] as $k) {
                    if ((string) ($src[$k] ?? '') !== '') {
                        $s[$k] = (string) $src[$k];
                    }
                }
                $sources[] = $s;
            }
            if ($sources !== []) {
                $item['sources'] = $sources;
            }
            $seed['files'][] = $item;
        }
        $this->fillAvailableHashes($seed);
        return $seed;
    }

    /** @param array<string,mixed> $seed */
    public function seedDiagnostics(array $seed): array
    {
        $out = [];
        foreach (['oss', 'torrent', 'cas'] as $fmt) {
            $out[$fmt] = $this->diagnoseConversion($seed, $fmt);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function diagnosticsFor(array $decoded): array
    {
        return $this->seedDiagnostics($decoded['seed']);
    }

    /**
     * @param array<string,mixed> $seed
     * @return array<int,string>
     */
    public function diagnoseConversion(array $seed, string $format): array
    {
        $format = self::normFormat($format);
        $diag = [];
        if ($format === 'torrent') {
            if (!empty($seed['global_pieces'])) {
                return [];
            }
            $pieceSize = (int) ($seed['piece_size'] ?? 0);
            if ($pieceSize <= 0) {
                return ['piece_size must be positive'];
            }
            $files = (array) ($seed['files'] ?? []);
            foreach ($files as $i => $f) {
                $pc = is_array($f['hashes']['pieces'] ?? null) ? ($f['hashes']['pieces']['sha1'] ?? []) : [];
                if (!is_array($pc) || count($pc) === 0) {
                    $diag[] = ($f['path'] ?? '') . ': missing SHA-1 piece hashes';
                }
                if (count($files) > 1 && $i < count($files) - 1 && ((int) $f['size'] % $pieceSize) !== 0) {
                    $diag[] = ($f['path'] ?? '') . ': piece boundary crosses the next file';
                }
            }
        } elseif ($format === 'cas') {
            foreach ((array) ($seed['files'] ?? []) as $f) {
                $md5 = (string) ($f['hashes']['md5'] ?? '');
                if (strlen($md5) !== 32) {
                    $diag[] = ($f['path'] ?? '') . ': missing whole-file MD5';
                    continue;
                }
                $size = (int) ($f['size'] ?? 0);
                $sliceSize = self::casSliceSize($size);
                if ($size <= $sliceSize || (string) ($f['cas_slice_md5'] ?? '') !== '') {
                    continue;
                }
                $parts = is_array($f['hashes']['pieces'] ?? null) ? ($f['hashes']['pieces']['md5'] ?? []) : [];
                if (!is_array($parts) || count($parts) !== self::casPartCount($size, $sliceSize)) {
                    $diag[] = ($f['path'] ?? '') . ': missing final slice MD5 or complete per-slice MD5s';
                }
            }
        } elseif ($format !== 'oss') {
            $diag[] = 'unsupported target format "' . $format . '"';
        }
        return $diag;
    }

    // ------------------------------------------------------------------
    // Seed encode / decode
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $seed */
    private function seedToBencodeDict(array $seed): array
    {
        $root = [
            'format' => (string) $seed['format'], 'version' => (int) $seed['version'], 'name' => (string) $seed['name'],
            'created_at' => (string) $seed['created_at'], 'created_by' => (string) $seed['created_by'],
            'piece_size' => (int) $seed['piece_size'],
        ];
        if ((string) ($seed['comment'] ?? '') !== '') {
            $root['comment'] = (string) $seed['comment'];
        }
        if (!empty($seed['trackers'])) {
            $root['trackers'] = array_values((array) $seed['trackers']);
        }
        $channels = [];
        foreach ((array) ($seed['channels'] ?? []) as $ch) {
            $item = ['driver' => (string) $ch['driver']];
            if ((string) ($ch['mount_path'] ?? '') !== '') {
                $item['mount_path'] = (string) $ch['mount_path'];
            }
            $channels[] = $item;
        }
        if ($channels !== []) {
            $root['channels'] = $channels;
        }
        $files = [];
        foreach ((array) $seed['files'] as $f) {
            $item = ['path' => (string) $f['path'], 'size' => (int) $f['size'], 'hashes' => $this->hashesToBencode((array) $f['hashes'])];
            foreach (['modified', 'comment', 'cas_slice_md5', 'cas_create_time', 'cas_cloud'] as $k) {
                if ((string) ($f[$k] ?? '') !== '') {
                    $item[$k] = (string) $f[$k];
                }
            }
            if (!empty($f['missing_channels'])) {
                $item['missing_channels'] = array_values((array) $f['missing_channels']);
            }
            $sources = [];
            foreach ((array) ($f['sources'] ?? []) as $src) {
                $s = ['type' => (string) $src['type'], 'url' => (string) $src['url']];
                foreach (['expires_at', 'share_id'] as $k) {
                    if ((string) ($src[$k] ?? '') !== '') {
                        $s[$k] = (string) $src[$k];
                    }
                }
                $sources[] = $s;
            }
            if ($sources !== []) {
                $item['sources'] = $sources;
            }
            $files[] = $item;
        }
        $root['files'] = $files;
        return $root;
    }

    /** @param array<string,mixed> $hashes */
    private function hashesToBencode(array $hashes): array
    {
        $out = [];
        foreach (['md5', 'sha1', 'sha256', 'gcid'] as $a) {
            if ((string) ($hashes[$a] ?? '') !== '') {
                $out[$a] = (string) $hashes[$a];
            }
        }
        if (!empty($hashes['pieces']) && is_array($hashes['pieces'])) {
            $p = [];
            foreach (['md5', 'sha1', 'sha256'] as $a) {
                if (!empty($hashes['pieces'][$a])) {
                    $p[$a] = array_values(array_map('strval', (array) $hashes['pieces'][$a]));
                }
            }
            if ($p !== []) {
                $out['pieces'] = $p;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $seed */
    private function encodeTorrentSeed(array $seed): string
    {
        $diag = $this->diagnoseConversion($seed, 'torrent');
        if ($diag !== []) {
            throw new \RuntimeException(implode('; ', $diag));
        }
        $pieceHex = (array) ($seed['global_pieces'] ?? []);
        if ($pieceHex === [] && count($seed['files']) === 1) {
            $pieceHex = (array) ($seed['files'][0]['hashes']['pieces']['sha1'] ?? []);
        }
        $piecesBin = '';
        foreach ($pieceHex as $hex) {
            $bin = @hex2bin((string) $hex);
            if ($bin === false) {
                throw new \RuntimeException('invalid SHA-1 piece hash');
            }
            $piecesBin .= $bin;
        }
        $pieceSize = (int) $seed['piece_size'];
        $files = (array) $seed['files'];
        if (count($files) === 1) {
            $f = $files[0];
            $info = [
                'length' => (int) $f['size'],
                'name' => Path::base('/' . (string) $f['path']),
                'piece length' => $pieceSize,
                'pieces' => $piecesBin,
            ];
            if ((string) ($f['hashes']['md5'] ?? '') !== '') {
                $info['md5sum'] = (string) $f['hashes']['md5'];
            }
        } else {
            $infoFiles = [];
            foreach ($files as $f) {
                $fi = ['length' => (int) $f['size'], 'path' => explode('/', (string) $f['path'])];
                if ((string) ($f['hashes']['md5'] ?? '') !== '') {
                    $fi['md5sum'] = (string) $f['hashes']['md5'];
                }
                $infoFiles[] = $fi;
            }
            $info = ['files' => $infoFiles, 'name' => (string) $seed['name'], 'piece length' => $pieceSize, 'pieces' => $piecesBin];
        }
        $root = ['created by' => (string) ($seed['created_by'] ?: 'OpenList PHP'), 'creation date' => time(), 'info' => $info, 'x-openlist' => $this->seedToBencodeDict($seed)];
        $trackers = array_values((array) ($seed['trackers'] ?? []));
        if ($trackers !== []) {
            $root['announce'] = (string) $trackers[0];
            $root['announce-list'] = array_map(static fn ($t) => [(string) $t], $trackers);
        }
        if ((string) ($seed['comment'] ?? '') !== '') {
            $root['comment'] = (string) $seed['comment'];
        }
        if ((string) ($seed['created_at'] ?? '') !== '') {
            $ts = strtotime((string) $seed['created_at']);
            if ($ts !== false) {
                $root['creation date'] = $ts;
            }
        }
        return Bencode::encode($root);
    }

    /** @param array<string,mixed> $seed */
    private function encodeCasSeed(array $seed): string
    {
        $diag = $this->diagnoseConversion($seed, 'cas');
        if ($diag !== []) {
            throw new \RuntimeException(implode('; ', $diag));
        }
        $entryFor = function (array $f): array {
            $size = (int) $f['size'];
            $cloud = (string) ($f['cas_cloud'] ?? '');
            $sliceSize = ($cloud === '' || $cloud === '189') ? self::casSliceSize($size) : max(self::DEFAULT_PIECE_SIZE, (int) ($f['slice_size'] ?? 0));
            $md5 = strtoupper((string) $f['hashes']['md5']);
            $sliceMd5 = strtoupper((string) ($f['cas_slice_md5'] ?? ''));
            $parts = [];
            $rawParts = is_array($f['hashes']['pieces'] ?? null) ? ($f['hashes']['pieces']['md5'] ?? []) : [];
            if ((int) ($seed['piece_size'] ?? 0) === $sliceSize && is_array($rawParts) && count($rawParts) === self::casPartCount($size, $sliceSize)) {
                $parts = array_map('strtoupper', $rawParts);
            }
            if ($sliceMd5 === '' && $parts !== []) {
                $sliceMd5 = self::sliceMd5FromPieces($parts, $md5);
            }
            if ($sliceMd5 === '') {
                $sliceMd5 = $md5;
            }
            $entry = [
                'name' => Path::base('/' . (string) $f['path']),
                'size' => $size, 'md5' => $md5, 'sliceMd5' => $sliceMd5,
                'create_time' => (string) ($f['cas_create_time'] ?? time()),
            ];
            if ($parts !== []) {
                $entry['partsMd5'] = $parts;
            }
            $entry['slice_size'] = $sliceSize;
            if ($cloud !== '') {
                $entry['cloud'] = $cloud;
            }
            return $entry;
        };
        $files = (array) $seed['files'];
        if (count($files) === 1) {
            $e = $entryFor($files[0]);
            $payload = $e;
            unset($payload['name']);
            $payload = ['name' => $e['name']] + $payload;
        } else {
            $entries = [];
            $total = 0;
            foreach ($files as $f) {
                $e = $entryFor($f);
                $entries[] = $e;
                $total += (int) $f['size'];
            }
            $payload = ['name' => (string) $seed['name'], 'size' => $total, 'files' => $entries];
        }
        if ((string) ($seed['comment'] ?? '') !== '') {
            $payload['comment'] = (string) $seed['comment'];
        }
        return base64_encode((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string,mixed> $seed
     * @return array{0:string,1:array<string,mixed>} [bytes, seed with available hashes]
     */
    public function encodeSeed(array $seed, string $format): array
    {
        $format = self::normFormat($format);
        $this->fillAvailableHashes($seed);
        if ($format === 'oss') {
            $seed['format'] = 'openlist-sharing-seed';
            $seed['version'] = 1;
            $bytes = (string) json_encode($seed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif ($format === 'torrent') {
            $bytes = $this->encodeTorrentSeed($seed);
        } elseif ($format === 'cas') {
            $bytes = $this->encodeCasSeed($seed);
        } else {
            throw new \RuntimeException('unsupported seed format "' . $format . '"');
        }
        if (strlen($bytes) > self::MAX_SEED_SIZE) {
            throw new \RuntimeException('seed exceeds ' . self::MAX_SEED_SIZE . ' bytes');
        }
        return [$bytes, $seed];
    }

    public function detectFormat(string $fileName, string $bytes): string
    {
        $ext = strtolower(ltrim((string) pathinfo($fileName, PATHINFO_EXTENSION), '.'));
        if ($ext === 'torrent' || $ext === 'bt') {
            return 'torrent';
        }
        if ($ext === 'cas') {
            return 'cas';
        }
        if ($ext === 'oss') {
            return 'oss';
        }
        $trim = ltrim($bytes);
        if ($trim !== '' && $trim[0] === 'd') {
            try {
                $this->decodeTorrent($bytes);
                return 'torrent';
            } catch (\Throwable) {
            }
        }
        $json = json_decode($trim, true);
        if (is_array($json)) {
            if ((string) ($json['format'] ?? '') === 'openlist-sharing-seed') {
                return 'oss';
            }
            if (isset($json['files']) && (isset($json['format']) || isset($json['version']))) {
                return 'oss';
            }
            return 'cas';
        }
        $decoded = base64_decode($trim, true);
        if ($decoded !== false && $decoded !== '') {
            $j = json_decode(trim($decoded), true);
            if (is_array($j)) {
                return (string) ($j['format'] ?? '') === 'openlist-sharing-seed' ? 'oss' : 'cas';
            }
        }
        return 'oss';
    }

    /** @return array{bytes:string,seed:array<string,mixed>,format:string} */
    public function decodeSeedBytes(string $bytes, string $formatHint = '', string $fileName = ''): array
    {
        if (strlen($bytes) > self::MAX_SEED_SIZE) {
            throw new \RuntimeException('seed exceeds ' . self::MAX_SEED_SIZE . ' bytes');
        }
        $format = self::normFormat($formatHint);
        if (!in_array($format, ['oss', 'torrent', 'cas'], true)) {
            $format = $this->detectFormat($fileName, $bytes);
        }
        if ($format === 'torrent') {
            $tor = $this->decodeTorrent($bytes);
            $seed = $this->seedFromTorrent($tor);
        } elseif ($format === 'oss') {
            $raw = json_decode($bytes, true);
            if (!is_array($raw)) {
                throw new \RuntimeException('decode OSS seed: invalid JSON');
            }
            if (isset($raw['format']) && (string) $raw['format'] !== 'openlist-sharing-seed') {
                throw new \RuntimeException('unsupported seed format');
            }
            $seed = $this->normalizeSeed($raw);
            $seed['format'] = 'openlist-sharing-seed';
            $seed['version'] = 1;
        } elseif ($format === 'cas') {
            $seed = $this->decodeCasBytes($bytes);
        } else {
            throw new \RuntimeException('unsupported seed format "' . $format . '"');
        }
        $this->fillAvailableHashes($seed);
        if (strlen((string) json_encode($seed)) > self::MAX_SEED_SIZE * 8) {
            throw new \RuntimeException('seed metadata is too large');
        }
        return ['bytes' => $bytes, 'seed' => $seed, 'format' => $format];
    }

    private function decodeCasBytes(string $bytes): array
    {
        $trim = trim($bytes);
        $decoded = base64_decode($trim, true);
        $jsonBytes = $decoded !== false && str_starts_with(ltrim($decoded), '{') ? $decoded : $trim;
        $payload = json_decode($jsonBytes, true);
        if (!is_array($payload)) {
            throw new \RuntimeException('decode CAS: invalid payload');
        }
        $entries = is_array($payload['files'] ?? null) ? $payload['files'] : [$payload];
        if (count($entries) > self::MAX_SEED_FILES) {
            throw new \RuntimeException('CAS seed exceeds file count limit');
        }
        $files = [];
        foreach ($entries as $e) {
            if (!is_array($e)) {
                throw new \RuntimeException('invalid CAS payload');
            }
            $name = (string) ($e['name'] ?? $payload['name'] ?? '');
            $size = (int) ($e['size'] ?? -1);
            $md5 = strtolower((string) ($e['md5'] ?? ''));
            if ($name === '' || $size < 0 || strlen($md5) !== 32) {
                throw new \RuntimeException('invalid CAS payload');
            }
            $parts = $e['partsMd5'] ?? ($e['slice_md5s'] ?? []);
            $parts = is_array($parts) ? array_values(array_map('strval', $parts)) : [];
            $sliceSize = self::casSliceSize($size);
            $sliceMd5 = strtolower((string) ($e['sliceMd5'] ?? ''));
            if ($sliceMd5 === '') {
                if ($size <= $sliceSize) {
                    $sliceMd5 = $md5;
                } elseif ($parts !== [] && count($parts) === self::casPartCount($size, $sliceSize)) {
                    $sliceMd5 = strtolower(self::sliceMd5FromPieces($parts, $md5));
                }
            }
            if (strlen($sliceMd5) !== 32) {
                throw new \RuntimeException('invalid CAS payload: missing sliceMd5');
            }
            $file = [
                'path' => $name, 'size' => $size,
                'hashes' => ['md5' => $md5],
                'cas_slice_md5' => $sliceMd5,
                'cas_create_time' => (string) ($e['create_time'] ?? ''),
                'cas_cloud' => (string) ($e['cloud'] ?? ''),
            ];
            if ($parts !== [] && count($parts) === self::casPartCount($size, $sliceSize)) {
                $file['hashes']['pieces'] = ['md5' => array_map('strtolower', $parts)];
            }
            $files[] = $file;
        }
        $seed = $this->normalizeSeed([
            'format' => 'openlist-sharing-seed', 'version' => 1,
            'name' => (string) ($payload['name'] ?? ($files[0]['path'] ?? '')),
            'comment' => (string) ($payload['comment'] ?? ''),
            'created_by' => 'OpenList CAS',
            'piece_size' => self::DEFAULT_PIECE_SIZE,
            'files' => $files,
        ]);
        foreach ($seed['files'] as &$f) {
            if (($f['cas_cloud'] ?? '') !== '' && ($f['cas_cloud'] ?? '') !== '189') {
                // non-189 payloads keep their declared slice size implicitly through parts validation
            }
        }
        unset($f);
        return $seed;
    }

    private function seedFromTorrent(array $tor): array
    {
        $files = [];
        $pieceHex = [];
        $pieces = (string) $tor['pieces'];
        for ($i = 0, $n = strlen($pieces); $i + 20 <= $n; $i += 20) {
            $pieceHex[] = bin2hex(substr($pieces, $i, 20));
        }
        if ($tor['x_openlist'] !== null) {
            $seed = $this->normalizeSeed($tor['x_openlist']);
            if ($seed['name'] === '') {
                $seed['name'] = $tor['name'];
            }
        } else {
            $trackers = [];
            if ($tor['announce'] !== '') {
                $trackers[] = $tor['announce'];
            }
            foreach ($tor['announce_list'] as $tier) {
                foreach ($tier as $u) {
                    if (!in_array($u, $trackers, true)) {
                        $trackers[] = $u;
                    }
                }
            }
            $createdAt = $tor['creation_date'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $tor['creation_date']) : gmdate('Y-m-d\TH:i:s\Z');
            if (count($tor['files']) === 1) {
                $f = $tor['files'][0];
                $hashes = [];
                if ($tor['md5sum'] !== '') {
                    $hashes['md5'] = strtolower($tor['md5sum']);
                }
                if ($tor['cas'] !== null) {
                    $hashes['md5'] = strtolower($tor['cas']['file_md5']);
                }
                if ($pieceHex !== []) {
                    $hashes['pieces'] = ['sha1' => $pieceHex];
                }
                $files[] = ['path' => $f['path'], 'size' => $f['size'], 'hashes' => $hashes];
            } else {
                $offset = 0;
                $pieceLen = (int) $tor['piece_length'];
                foreach ($tor['files'] as $idx => $f) {
                    $hashes = [];
                    $count = $f['size'] > 0 ? (int) ceil($f['size'] / $pieceLen) : 0;
                    $aligned = ($offset % $pieceLen === 0) && ($idx === count($tor['files']) - 1 || ($f['size'] % $pieceLen === 0));
                    $pieceOffset = $pieceLen > 0 ? intdiv($offset, $pieceLen) : 0;
                    if ($aligned && $pieceOffset + $count <= count($pieceHex)) {
                        $hashes['pieces'] = ['sha1' => array_slice($pieceHex, $pieceOffset, $count)];
                    }
                    $files[] = ['path' => $f['path'], 'size' => $f['size'], 'hashes' => $hashes];
                    $offset += $f['size'];
                }
            }
            $seed = $this->normalizeSeed([
                'format' => 'openlist-sharing-seed', 'version' => 1, 'name' => $tor['name'],
                'comment' => $tor['comment'], 'created_at' => $createdAt,
                'created_by' => $tor['created_by'] !== '' ? $tor['created_by'] : 'BitTorrent',
                'piece_size' => $tor['piece_length'], 'trackers' => $trackers, 'files' => $files,
            ]);
        }
        if ($pieceHex !== []) {
            $seed['global_pieces'] = $pieceHex;
        }
        $this->fillAvailableHashes($seed);
        return $seed;
    }

    /** @return array{bytes:string,seed:array<string,mixed>,format:string} */
    public function decodeSeedRequest(array $req): array
    {
        $seedData = (string) ($req['seed_data'] ?? '');
        if ($seedData === '') {
            throw new \RuntimeException('seed_data is required');
        }
        $bytes = base64_decode($seedData, true);
        if ($bytes === false) {
            throw new \RuntimeException('invalid base64 seed_data');
        }
        return $this->decodeSeedBytes($bytes, (string) ($req['format'] ?? ''), (string) ($req['file_name'] ?? ''));
    }

    /** @return array<string,mixed> ParseSeed-shaped response */
    public function parseSeedResponse(array $decoded): array
    {
        $seed = $decoded['seed'];
        $format = $decoded['format'];
        $hasSource = false;
        $hasRapid = false;
        $total = 0;
        foreach ($seed['files'] as $f) {
            $total += (int) $f['size'];
            if (!empty($f['sources'])) {
                $hasSource = true;
            }
            $h = $f['hashes'];
            if (($h['md5'] ?? '') !== '' || ($h['sha1'] ?? '') !== '' || ($h['sha256'] ?? '') !== '') {
                $hasRapid = true;
            }
        }
        $states = [];
        foreach (['oss', 'torrent', 'cas'] as $fmt) {
            if ($fmt === $format) {
                $states[$fmt] = ['feasible' => true, 'missing' => []];
            } else {
                $missing = $this->diagnoseConversion($seed, $fmt);
                $states[$fmt] = ['feasible' => $missing === [], 'missing' => $missing];
            }
        }
        return [
            'format' => $format,
            'seed' => $seed,
            'files' => $seed['files'],
            'total_size' => $total,
            'diagnostics' => $this->seedDiagnostics($seed),
            'conversions' => $states,
            'capabilities' => [
                'rapid_upload' => $hasRapid, 'offline_download' => $hasSource || $format === 'torrent',
                'transfer' => $hasSource, 'convert' => true, 'edit' => true, 'recalculate' => true,
            ],
            'direct_preview' => count($seed['files']) === 1 && $this->app->settings->getBool('seed_single_direct_preview'),
        ];
    }

    // ------------------------------------------------------------------
    // Virtual file reading / generation helpers
    // ------------------------------------------------------------------

    /** @return array{name:string,size:int,bytes:string} */
    public function readVirtualFile(string $path): array
    {
        $obj = $this->app->fs->rawGet($path);
        if ($obj->isDir) {
            throw new \RuntimeException('seed path must be a readable file: ' . $path);
        }
        if ($obj->size > self::MAX_TORRENT_GEN_FILE_SIZE) {
            throw new \RuntimeException('file is too large to generate a seed (max 1GB)');
        }
        [$link] = $this->app->fs->rawLink($path);
        $kind = (string) ($link['kind'] ?? '');
        if ($kind === 'local' && is_file((string) ($link['path'] ?? ''))) {
            $bytes = (string) file_get_contents((string) $link['path']);
            return ['name' => $obj->name, 'size' => strlen($bytes), 'bytes' => $bytes];
        }
        $url = (string) ($link['url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('storage cannot stream, seed generation failed');
        }
        $ch = curl_init($url);
        $headers = [];
        foreach ((array) ($link['header'] ?? ($link['headers'] ?? [])) as $k => $v) {
            if (is_string($k)) {
                $headers[] = $k . ': ' . (is_array($v) ? implode(', ', $v) : (string) $v);
            } else {
                $headers[] = (string) $v;
            }
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true]);
        $bytes = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($bytes === false || $status >= 400) {
            throw new \RuntimeException('failed to read file content: ' . ($err ?: ('HTTP ' . $status)));
        }
        return ['name' => $obj->name, 'size' => strlen((string) $bytes), 'bytes' => (string) $bytes];
    }

    /**
     * Expand requested VFS paths into [fullPath, relativePath, Obj] entries.
     *
     * @param array<int,string> $paths
     * @return array<int,array{full:string,rel:string,obj:Obj}>
     */
    public function expandPaths(array $paths, string $basePath = '/'): array
    {
        $out = [];
        $walk = function (string $dir, string $prefix) use (&$walk, &$out): void {
            $children = $this->app->fs->rawList($dir, false);
            foreach ($children as $obj) {
                $full = Path::join($dir, $obj->name);
                $rel = $prefix !== '' ? $prefix . '/' . $obj->name : $obj->name;
                if ($obj->isDir) {
                    $walk($full, $rel);
                } else {
                    $out[] = ['full' => $full, 'rel' => $rel, 'obj' => $obj];
                }
            }
        };
        foreach ($paths as $p) {
            $full = Path::fixAndClean(Path::joinBasePath($basePath, (string) $p));
            $obj = $this->app->fs->rawGet($full);
            if ($obj->isDir) {
                $name = $obj->name !== '' ? $obj->name : Path::base($full);
                $walk($full, '');
            } else {
                $out[] = ['full' => $full, 'rel' => $obj->name, 'obj' => $obj];
            }
        }
        return $out;
    }

    /**
     * Compute hashes for one file according to requested matrix/targets.
     *
     * @param array<string,mixed> $matrix
     * @param array<int,string> $formats
     * @param array<int,string> $casFormats
     * @return array<string,mixed> [hashes, cas_slice_md5, ...]
     */
    public function hashFile(string $bytes, int $pieceSize, array $matrix, array $formats): array
    {
        $wantMd5 = !empty($matrix['md5']['whole']);
        $wantSha1 = !empty($matrix['sha1']['whole']);
        $wantSha256 = !empty($matrix['sha256']['whole']);
        $piecesMd5 = !empty($matrix['md5']['pieces']);
        $piecesSha1 = !empty($matrix['sha1']['pieces']);
        $piecesSha256 = !empty($matrix['sha256']['pieces']);
        if (in_array('torrent', $formats, true)) {
            $wantSha1 = true;
            $piecesSha1 = true;
        }
        if (in_array('cas', $formats, true)) {
            $wantMd5 = true;
            $piecesMd5 = true;
        }
        $hashes = [];
        if ($wantMd5) {
            $hashes['md5'] = md5($bytes);
        }
        if ($wantSha1) {
            $hashes['sha1'] = sha1($bytes);
        }
        if ($wantSha256) {
            $hashes['sha256'] = hash('sha256', $bytes);
        }
        $pcs = [];
        if ($piecesSha1) {
            $arr = [];
            for ($off = 0, $n = strlen($bytes); $off < $n; $off += $pieceSize) {
                $arr[] = sha1(substr($bytes, $off, $pieceSize));
            }
            if (strlen($bytes) === 0) {
                $arr[] = sha1('');
            }
            $pcs['sha1'] = $arr;
        }
        if ($piecesMd5) {
            $casSize = self::casSliceSize(strlen($bytes));
            $arr = [];
            for ($off = 0, $n = strlen($bytes); $off < $n; $off += $casSize) {
                $arr[] = md5(substr($bytes, $off, $casSize));
            }
            if (strlen($bytes) === 0) {
                $arr[] = md5('');
            }
            $pcs['md5'] = $arr;
        }
        if ($piecesSha256) {
            $arr = [];
            for ($off = 0, $n = strlen($bytes); $off < $n; $off += $pieceSize) {
                $arr[] = hash('sha256', substr($bytes, $off, $pieceSize));
            }
            if (strlen($bytes) === 0) {
                $arr[] = hash('sha256', '');
            }
            $pcs['sha256'] = $arr;
        }
        if ($pcs !== []) {
            $hashes['pieces'] = $pcs;
        }
        $casSlice = '';
        if (in_array('cas', $formats, true)) {
            $casSize = self::casSliceSize(strlen($bytes));
            $arr = [];
            for ($off = 0, $n = strlen($bytes); $off < $n; $off += $casSize) {
                $arr[] = md5(substr($bytes, $off, $casSize));
            }
            if (strlen($bytes) === 0) {
                $arr[] = md5('');
            }
            $casSlice = strtolower(self::sliceMd5FromPieces($arr, $hashes['md5'] ?? ''));
        }
        return ['hashes' => $hashes, 'cas_slice_md5' => $casSlice];
    }

    /** @return array<int,array<string,mixed>> build artifacts from a fully hashed seed */
    public function buildArtifacts(array $seed, array $formats, string $outputPath, string $dstDir, string $baseUrl = ''): array
    {
        $artifacts = [];
        $used = [];
        $nameBase = Path::base('/' . (string) $seed['name']);
        if ($nameBase === '' || $nameBase === '/') {
            $nameBase = 'seed';
        }
        foreach ($formats as $reqFmt) {
            $fmt = self::normFormat((string) $reqFmt);
            if (!in_array($fmt, ['oss', 'torrent', 'cas'], true) || in_array($fmt, $used, true)) {
                continue;
            }
            $used[] = $fmt;
            [$bytes, $outSeed] = $this->encodeSeed($seed, $fmt);
            $fileName = $nameBase . '.' . $fmt;
            $artifact = [
                'format' => $fmt,
                'name' => $fileName,
                'file_name' => $fileName,
                'seed_data' => base64_encode($bytes),
                'size' => strlen($bytes),
            ];
            if ($outputPath !== '') {
                $artifact['path'] = Path::join($outputPath, $fileName);
                $this->writeVirtualFile($dstDir, $fileName, $bytes);
            }
            $artifacts[] = $artifact;
            $seed = $outSeed;
        }
        return $artifacts;
    }

    public function writeVirtualFile(string $dstDir, string $name, string $bytes): void
    {
        $dstDir = Path::fixAndClean($dstDir);
        $this->ensureVirtualDir($dstDir);
        $tmp = tempnam($this->app->config->tempDir, 'olseed_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        file_put_contents($tmp, $bytes);
        try {
            $this->app->fs->rawPut($dstDir, $name, $tmp, time());
        } finally {
            @unlink($tmp);
        }
    }

    public function ensureVirtualDir(string $path): void
    {
        $path = Path::fixAndClean($path);
        if ($path === '/') {
            return;
        }
        try {
            if ($this->app->fs->rawGet($path)->isDir) {
                return;
            }
        } catch (\Throwable) {
        }
        $parent = Path::dir($path);
        if ($parent !== $path) {
            $this->ensureVirtualDir($parent);
        }
        $this->app->fs->rawMakeDir($path);
    }

    public function deriveSeedName(array $paths): string
    {
        if (count($paths) === 1) {
            $base = Path::base('/' . ltrim((string) $paths[0], '/'));
            $base = pathinfo($base, PATHINFO_FILENAME) ?: $base;
            if ($base !== '' && $base !== '/' && $base !== '.') {
                return $base;
            }
        }
        return 'torrent';
    }

    /** @param array<string,mixed> $req */
    public function generateSeed(array $req, array $user): array
    {
        $paths = array_values(array_filter(array_map('strval', (array) ($req['paths'] ?? [])), static fn ($x) => trim($x) !== ''));
        if ($paths === [] || count($paths) > self::MAX_SEED_FILES) {
            throw new \RuntimeException('invalid seed file count');
        }
        $basePath = (string) ($user['base_path'] ?? '/');
        // Keep paths relative to base path; fs methods already expect absolute virtual paths.
        $entries = [];
        foreach ($paths as $p) {
            $full = Path::fixAndClean(Path::joinBasePath($basePath, $p));
            $obj = $this->app->fs->rawGet($full);
            if ($obj->isDir) {
                $sub = $this->expandPaths([$p], $basePath);
                foreach ($sub as $e) {
                    $entries[] = $e;
                }
            } else {
                $entries[] = ['full' => $full, 'rel' => $obj->name, 'obj' => $obj];
            }
        }
        if ($entries === []) {
            throw new \RuntimeException('no files found under the selected paths');
        }
        if (count($entries) > self::MAX_SEED_FILES) {
            throw new \RuntimeException('invalid seed file count');
        }
        $formats = [];
        foreach ((array) ($req['formats'] ?? []) as $f) {
            $n = self::normFormat((string) $f);
            if (in_array($n, ['oss', 'torrent', 'cas'], true) && !in_array($n, $formats, true)) {
                $formats[] = $n;
            }
        }
        if ($formats === []) {
            $n = self::normFormat((string) (($req['format'] ?? '') ?: $this->app->settings->get('seed_default_format', 'oss')));
            $formats = [in_array($n, ['oss', 'torrent', 'cas'], true) ? $n : 'oss'];
        }
        $pieceSize = (int) ($req['piece_size'] ?? 0);
        if ($pieceSize <= 0) {
            $pieceSize = self::DEFAULT_PIECE_SIZE;
        }
        if ($pieceSize < 16384 || $pieceSize > 67108864) {
            throw new \RuntimeException('piece_size must be between 16384 and 67108864');
        }
        $matrix = is_array($req['hash_matrix'] ?? null) ? $req['hash_matrix'] : [];
        if ($matrix === [] || (!isset($matrix['md5'], $matrix['sha1'], $matrix['sha256']) && empty($matrix['md5']) && empty($matrix['sha1']) && empty($matrix['sha256']))) {
            $def = json_decode($this->app->settings->get('seed_default_matrix', ''), true);
            $matrix = is_array($def) ? $def : ['md5' => ['whole' => true, 'pieces' => false], 'sha1' => ['whole' => true, 'pieces' => false], 'sha256' => ['whole' => true, 'pieces' => false]];
        }
        $name = trim((string) ($req['name'] ?? ''));
        if ($name === '') {
            $name = $this->deriveSeedName($paths);
        }
        $trackers = array_values(array_filter(array_map('strval', (array) ($req['trackers'] ?? [])), static fn ($x) => trim($x) !== ''));
        if ($trackers === [] && trim($this->app->settings->get('seed_default_trackers', '')) !== '') {
            foreach (preg_split('/\r?\n/', $this->app->settings->get('seed_default_trackers', '')) ?: [] as $line) {
                if (trim($line) !== '') {
                    $trackers[] = trim($line);
                }
            }
        }
        $channels = [];
        foreach ((array) ($req['channels'] ?? []) as $ch) {
            if (is_array($ch) && (string) ($ch['driver'] ?? '') !== '') {
                $item = ['driver' => (string) $ch['driver']];
                if ((string) ($ch['mount_path'] ?? '') !== '') {
                    $item['mount_path'] = (string) $ch['mount_path'];
                }
                $channels[] = $item;
            }
        }
        $fileComments = is_array($req['file_comments'] ?? null) ? $req['file_comments'] : [];
        $files = [];
        $globalPieces = [];
        $concat = '';
        foreach ($entries as $e) {
            $data = $this->readVirtualFile($e['full']);
            $bytes = $data['bytes'];
            $h = $this->hashFile($bytes, $pieceSize, $matrix, $formats);
            $f = ['path' => ltrim($e['rel'], '/'), 'size' => strlen($bytes), 'hashes' => $h['hashes']];
            if ((string) ($fileComments[$f['path']] ?? '') !== '') {
                $f['comment'] = (string) $fileComments[$f['path']];
            }
            if (in_array('cas', $formats, true)) {
                $f['cas_slice_md5'] = $h['cas_slice_md5'];
                $f['cas_create_time'] = (string) time();
            }
            $files[] = $f;
            if (in_array('torrent', $formats, true)) {
                $concat .= $bytes;
            }
        }
        if (in_array('torrent', $formats, true)) {
            for ($off = 0, $n = strlen($concat); $off < $n; $off += $pieceSize) {
                $globalPieces[] = sha1(substr($concat, $off, $pieceSize));
            }
            if (strlen($concat) === 0) {
                $globalPieces[] = sha1('');
            }
        }
        $seed = $this->normalizeSeed([
            'format' => 'openlist-sharing-seed', 'version' => 1, 'name' => $name,
            'comment' => (string) ($req['comment'] ?? ''), 'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'created_by' => (string) ($user['username'] ?? 'OpenList'), 'piece_size' => $pieceSize,
            'trackers' => $trackers, 'channels' => $channels, 'files' => $files,
            'global_pieces' => $globalPieces,
        ]);
        $this->fillAvailableHashes($seed);
        $outputPath = Path::fixAndClean(Path::joinBasePath($basePath, (string) (($req['output_path'] ?? '') ?: ($req['save_path'] ?? ''))));
        $hasOutput = trim((string) (($req['output_path'] ?? '') ?: ($req['save_path'] ?? ''))) !== '';
        $dstDir = $hasOutput ? Path::joinBasePath($basePath, (string) (($req['output_path'] ?? '') ?: ($req['save_path'] ?? ''))) : '';
        $artifacts = [];
        $used = [];
        foreach ($formats as $fmt) {
            [$bytes] = $this->encodeSeed($seed, $fmt);
            $fileName = Path::base('/' . $name) . '.' . $fmt;
            $artifact = ['format' => $fmt, 'name' => $fileName, 'file_name' => $fileName, 'seed_data' => base64_encode($bytes), 'size' => strlen($bytes)];
            if ($hasOutput) {
                $artifact['path'] = Path::join($outputPath, $fileName);
                $this->writeVirtualFile($dstDir, $fileName, $bytes);
            }
            $artifacts[] = $artifact;
        }
        return ['artifacts' => $artifacts, 'seed' => $seed];
    }

    /** @param array<string,mixed> $req */
    public function updateSeed(array $req, array $user): array
    {
        $decoded = $this->decodeSeedRequest($req);
        $seed = $decoded['seed'];
        $format = $decoded['format'];
        $raw = $decoded['bytes'];
        $changed = false;
        if (array_key_exists('comment', $req) && $req['comment'] !== null) {
            $seed['comment'] = (string) $req['comment'];
            $changed = true;
        }
        if (isset($req['trackers']) && is_array($req['trackers'])) {
            $seed['trackers'] = array_values(array_filter(array_map('strval', $req['trackers']), static fn ($x) => $x !== ''));
            $changed = true;
        }
        if (isset($req['channels']) && is_array($req['channels'])) {
            $channels = [];
            foreach ($req['channels'] as $ch) {
                if (is_array($ch) && (string) ($ch['driver'] ?? '') !== '') {
                    $item = ['driver' => (string) $ch['driver']];
                    if ((string) ($ch['mount_path'] ?? '') !== '') {
                        $item['mount_path'] = (string) $ch['mount_path'];
                    }
                    $channels[] = $item;
                }
            }
            $seed['channels'] = $channels;
            $changed = true;
        }
        if (isset($req['file_comments']) && is_array($req['file_comments'])) {
            foreach ($seed['files'] as &$f) {
                if (array_key_exists($f['path'], $req['file_comments'])) {
                    $f['comment'] = (string) $req['file_comments'][$f['path']];
                    $changed = true;
                }
            }
            unset($f);
        }
        if (isset($req['file_sources']) && is_array($req['file_sources'])) {
            foreach ($seed['files'] as &$f) {
                if (isset($req['file_sources'][$f['path']]) && is_array($req['file_sources'][$f['path']])) {
                    $sources = [];
                    foreach ($req['file_sources'][$f['path']] as $src) {
                        if (is_array($src) && (string) ($src['url'] ?? '') !== '') {
                            $sources[] = $src;
                        }
                    }
                    $f['sources'] = $sources;
                    $changed = true;
                }
            }
            unset($f);
        }
        if (!empty($req['remove_files']) && is_array($req['remove_files'])) {
            $rm = array_flip(array_map('strval', $req['remove_files']));
            $kept = [];
            foreach ($seed['files'] as $f) {
                if (!isset($rm[$f['path']])) {
                    $kept[] = $f;
                }
            }
            if ($kept === []) {
                throw new \RuntimeException('cannot remove all files from a seed');
            }
            $seed['files'] = $kept;
            $seed['global_pieces'] = [];
            $changed = true;
        }
        if (!empty($req['recalculate'])) {
            $pieceSize = (int) ($req['piece_size'] ?? 0);
            if ($pieceSize <= 0) {
                $pieceSize = (int) $seed['piece_size'];
            }
            if ($pieceSize < 16384 || $pieceSize > 67108864) {
                throw new \RuntimeException('piece_size must be between 16384 and 67108864');
            }
            $seed['piece_size'] = $pieceSize;
            $basePath = (string) ($user['base_path'] ?? '/');
            $map = [];
            foreach ((array) ($req['recalc_files'] ?? []) as $rf) {
                if (is_array($rf) && (string) ($rf['path'] ?? '') !== '' && (string) ($rf['source_path'] ?? '') !== '') {
                    $map[(string) $rf['path']] = (string) $rf['source_path'];
                }
            }
            if ($map === []) {
                throw new \RuntimeException('recalculate requires at least one source_path');
            }
            $matrix = is_array($req['hash_matrix'] ?? null) ? $req['hash_matrix'] : [];
            if ($matrix === []) {
                $matrix = ['md5' => ['whole' => true, 'pieces' => $format === 'cas'], 'sha1' => ['whole' => true, 'pieces' => $format === 'torrent'], 'sha256' => ['whole' => true, 'pieces' => false]];
            }
            $allFormats = [$format];
            foreach ($seed['files'] as &$f) {
                if (!isset($map[$f['path']])) {
                    continue;
                }
                $full = Path::fixAndClean(Path::joinBasePath($basePath, $map[$f['path']]));
                $data = $this->readVirtualFile($full);
                $h = $this->hashFile($data['bytes'], $pieceSize, $matrix, $allFormats);
                $f['size'] = strlen($data['bytes']);
                $f['hashes'] = $h['hashes'];
                if ($format === 'cas') {
                    $f['cas_slice_md5'] = $h['cas_slice_md5'];
                    $f['cas_create_time'] = '';
                }
            }
            unset($f);
            $seed['global_pieces'] = [];
            $this->fillAvailableHashes($seed);
            $changed = true;
        }
        if ($changed) {
            [$raw, $seed] = $this->encodeSeed($seed, $format);
        }
        $result = ['format' => $format, 'seed_data' => base64_encode($raw), 'seed' => $seed];
        $outPath = trim((string) (($req['output_path'] ?? '') ?: ($req['save_path'] ?? '')));
        if ($outPath !== '') {
            $basePath = (string) ($user['base_path'] ?? '/');
            $dstDir = Path::joinBasePath($basePath, $outPath);
            $fileName = Path::base('/' . (string) $seed['name']) . '.' . $format;
            $this->writeVirtualFile($dstDir, $fileName, $raw);
            $result['path'] = Path::join($dstDir, $fileName);
        }
        return $result;
    }

    /** @param array<string,mixed> $seed @param array<string,mixed> $f @return array<string,mixed> */
    public function buildSeedRapidRequest(array $seed, array $f, string $name, ?string $sourceFile = null): array
    {
        $hashes = is_array($f['hashes'] ?? null) ? $f['hashes'] : [];
        $pieces = is_array($hashes['pieces'] ?? null) ? $hashes['pieces'] : [];
        $whole = [];
        foreach (['md5', 'sha1', 'sha256'] as $a) {
            $v = strtolower(trim((string) ($hashes[$a] ?? '')));
            if ($v !== '') {
                $whole[$a] = $v;
            }
        }
        return [
            'name' => $name,
            'size' => (int) ($f['size'] ?? 0),
            'whole' => $whole,
            'slice_size' => (int) ($seed['piece_size'] ?? 0),
            'slice_md5s' => array_values(array_map('strval', (array) ($pieces['md5'] ?? []))),
            'slice_md5' => strtoupper(trim((string) ($f['cas_slice_md5'] ?? ''))),
            'slice_sha1s' => array_values(array_map('strval', (array) ($pieces['sha1'] ?? []))),
            'source_file' => $sourceFile,
        ];
    }

    /** @param array<string,mixed> $f */
    private function fetchSeedSource(string $src, array $f): string
    {
        $ch = curl_init($src);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        $bytes = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($bytes === false || $status >= 400 || ((int) ($f['size'] ?? 0) > 0 && strlen((string) $bytes) !== (int) $f['size'])) {
            throw new \RuntimeException('failed to download seed content');
        }
        return (string) $bytes;
    }

    /**
     * Plan/save seed files from their public source URLs.
     *
     * @param array<string,mixed> $req
     * @return array{status:int,data?:array<string,mixed>,error?:string}
     */
    public function quickSave(array $req, array $user, bool $rapidOnly = false): array
    {
        try {
            $decoded = $this->decodeSeedRequest($req);
        } catch (\Throwable $e) {
            return ['status' => 400, 'error' => $e->getMessage()];
        }
        $seed = $decoded['seed'];
        $basePath = (string) ($user['base_path'] ?? '/');
        $dstRaw = (string) ($req['path'] ?? '');
        if ($dstRaw === '') {
            return ['status' => 400, 'error' => 'path is required'];
        }
        $dstDir = Path::joinBasePath($basePath, $dstRaw);
        try {
            if (!$this->app->fs->rawGet($dstDir)->isDir) {
                return ['status' => 400, 'error' => 'not a folder'];
            }
        } catch (\Throwable) {
            return ['status' => 400, 'error' => 'not a folder'];
        }
        $selectedNames = array_flip(array_map('strval', (array) ($req['files'] ?? [])));
        $selectedIdx = [];
        foreach ((array) ($req['selected_files'] ?? []) as $i) {
            $selectedIdx[(int) $i] = true;
        }
        if ($selectedIdx !== []) {
            $max = count($seed['files']);
            foreach (array_keys($selectedIdx) as $i) {
                if ($i < 0 || $i >= $max) {
                    return ['status' => 400, 'error' => 'selected_files contains an invalid index'];
                }
            }
        }
        $site = rtrim((string) $this->app->settings->get('seed_site_url', ''), '/');
        $siteHost = $site !== '' ? (string) parse_url($site, PHP_URL_HOST) : '';
        $sitePort = $site !== '' ? (int) (parse_url($site, PHP_URL_PORT) ?? 0) : 0;
        $siteScheme = $site !== '' ? strtolower((string) parse_url($site, PHP_URL_SCHEME)) : '';
        $results = [];
        $failed = 0;
        foreach ($seed['files'] as $idx => $f) {
            if ($selectedNames !== [] && !isset($selectedNames[$f['path']])) {
                continue;
            }
            if ($selectedIdx !== [] && !isset($selectedIdx[$idx])) {
                continue;
            }
            $src = null;
            foreach ((array) ($f['sources'] ?? []) as $s) {
                $u = (string) ($s['url'] ?? '');
                if ($u === '' || !preg_match('#^https?://#i', $u)) {
                    continue;
                }
                $p = parse_url($u);
                if ($site === '') {
                    continue;
                }
                if (strtolower((string) ($p['scheme'] ?? '')) !== $siteScheme || (string) ($p['host'] ?? '') !== $siteHost || (int) ($p['port'] ?? 0) !== $sitePort) {
                    continue;
                }
                $src = $u;
                break;
            }
            $relPath = (string) $f['path'];
            $name = Path::base('/' . $relPath);
            $target = Path::join($dstDir, $relPath);
            $targetDir = Path::dir($target);
            $overwrite = array_key_exists('overwrite', $req)
                ? !in_array($req['overwrite'], [false, 'false', 0, '0', ''], true)
                : true;

            $rapidErr = null;
            $rapidAttempted = false;
            $rapidCtx = null;
            $isContainer = preg_match('/\.(cas\.torrent|torrent|cas)$/i', $name) === 1;
            try {
                $this->ensureVirtualDir($targetDir);
                [$driver, $actualDir, $storage] = $this->app->fs->resolve($targetDir);
                $algos = method_exists($driver, 'rapidHashAlgos') ? $driver->rapidHashAlgos() : [];
                $hashes = is_array($f['hashes'] ?? null) ? $f['hashes'] : [];
                $supported = false;
                foreach ($algos as $algo) {
                    if ((string) ($hashes[strtolower((string) $algo)] ?? '') !== '') {
                        $supported = true;
                        break;
                    }
                }
                if ($supported && method_exists($driver, 'rapidUploadByHashes')) {
                    if ($isContainer) {
                        $rapidErr = 'this seed describes a seed file itself, not the content inside it';
                    } else {
                        $rapidAttempted = true;
                        $rapidCtx = [$driver, $actualDir];
                        try {
                            $obj = $driver->rapidUploadByHashes($actualDir, $this->buildSeedRapidRequest($seed, $f, $name, null), $overwrite);
                            if ($obj !== null) {
                                $results[] = ['path' => $relPath, 'name' => $obj->name !== '' ? $obj->name : $name, 'method' => 'rapid_upload'];
                                continue;
                            }
                            $rapidErr = 'rapid upload was not confirmed';
                        } catch (\Throwable $e) {
                            $rapidErr = $e->getMessage();
                        }
                    }
                }
            } catch (\Throwable $e) {
                $rapidErr = $rapidErr ?? $e->getMessage();
            }

            if ($rapidOnly) {
                $bytesDownloaded = null;
                if ($rapidAttempted && $rapidCtx !== null && $rapidErr !== null && $src !== null
                    && (stripos($rapidErr, 'content') !== false || stripos($rapidErr, 'missing hash') !== false || stripos($rapidErr, 'proof') !== false)) {
                    try {
                        $bytesDownloaded = $this->fetchSeedSource($src, $f);
                        $tmp = tempnam($this->app->config->tempDir, 'olseedrapid_');
                        if ($tmp !== false) {
                            file_put_contents($tmp, $bytesDownloaded);
                            try {
                                $obj = $rapidCtx[0]->rapidUploadByHashes($rapidCtx[1], $this->buildSeedRapidRequest($seed, $f, $name, $tmp), $overwrite);
                                if ($obj !== null) {
                                    @unlink($tmp);
                                    $results[] = ['path' => $relPath, 'name' => $obj->name !== '' ? $obj->name : $name, 'method' => 'rapid_upload'];
                                    continue;
                                }
                            } catch (\Throwable $e) {
                                $rapidErr = $e->getMessage();
                            } finally {
                                @unlink($tmp);
                            }
                        }
                    } catch (\Throwable $e) {
                        $rapidErr = $rapidErr . '; ' . $e->getMessage();
                    }
                }
                $failed++;
                $results[] = [
                    'path' => $relPath,
                    'method' => 'unavailable',
                    'error' => $rapidErr !== null ? 'rapid upload failed: ' . $rapidErr : 'rapid upload is not supported by this storage',
                ];
                continue;
            }
            if ($src === null) {
                $failed++;
                $results[] = ['path' => $relPath, 'method' => 'unavailable', 'error' => $site === '' ? 'seed_site_url is not configured' : 'no usable source URL'];
                continue;
            }
            try {
                $bytes = $this->fetchSeedSource($src, $f);
            } catch (\Throwable $e) {
                $failed++;
                $results[] = ['path' => $relPath, 'method' => 'unavailable', 'error' => $e->getMessage()];
                continue;
            }
            // Proof-based drivers (AliyunDrive/Quark) need real content to compute proof_code.
            if ($rapidAttempted && $rapidCtx !== null && $rapidErr !== null && $bytes !== '') {
                $tmp = tempnam($this->app->config->tempDir, 'olseedrapid_');
                if ($tmp !== false) {
                    file_put_contents($tmp, $bytes);
                    try {
                        $obj = $rapidCtx[0]->rapidUploadByHashes($rapidCtx[1], $this->buildSeedRapidRequest($seed, $f, $name, $tmp), $overwrite);
                        if ($obj !== null) {
                            $results[] = ['path' => $relPath, 'name' => $obj->name !== '' ? $obj->name : $name, 'method' => 'rapid_upload'];
                            continue;
                        }
                    } catch (\Throwable) {
                        // Fall back to normal transfer below.
                    } finally {
                        @unlink($tmp);
                    }
                }
            }
            try {
                $this->writeVirtualFile($targetDir, $name, $bytes);
            } catch (\Throwable $e) {
                $failed++;
                $results[] = ['path' => $relPath, 'method' => 'unavailable', 'error' => $e->getMessage()];
                continue;
            }
            $results[] = ['path' => $relPath, 'method' => 'transfer', 'size' => strlen($bytes)];
        }
        if ($failed > 0) {
            return ['status' => 400, 'error' => $failed . '/' . count($results) . ' seed files failed to save', 'data' => ['results' => $results]];
        }
        return ['status' => 200, 'data' => ['results' => $results]];
    }
}
