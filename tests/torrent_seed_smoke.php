<?php

declare(strict_types=1);

/** Torrent + unified transfer seed smoke test (mock source server on 5262). */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockSrc = rtrim($argv[3] ?? 'http://127.0.0.1:5262', '/');
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-seed-fixture';
$pass = 0;
$fail = 0;
function sck(bool $cond, string $label, mixed $debug = null): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($debug !== null) echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function sr(string $m, string $u, mixed $j = null, array $h = []): array
{
    $ch = curl_init($u);
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($j !== null) { $list[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $list]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['body' => (string) $b, 'json' => json_decode((string) $b, true)];
}
function sa(string $m, string $p, mixed $j = null): array
{
    global $base, $token;
    return sr($m, $base . $p, $j, ['Authorization: ' . $token]);
}
function srm(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? srm($p) : @unlink($p);
    }
    @rmdir($dir);
}
function seedB64(array $seed): string
{
    return base64_encode((string) json_encode($seed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
$login = sr('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
sck($token !== '', 'admin login');
if ($token === '') exit(1);
srm($fixture);
mkdir($fixture . '/seed', 0777, true);
$dataBytes = 'seed-data-content-1234567890';
$otherBytes = 'second file!';
file_put_contents($fixture . '/seed/data.bin', $dataBytes);
file_put_contents($fixture . '/seed/other.txt', $otherBytes);
file_put_contents($fixture . '/seed/x.bin', 'test');
foreach (sa('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/ts') sa('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
sa('POST', '/api/admin/storage/create', ['mount_path' => '/ts', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
sa('POST', '/api/admin/setting/save', [['key' => 'seed_site_url', 'value' => $mockSrc], ['key' => 'seed_default_trackers', 'value' => "udp://tracker.one:80/announce\nhttps://tracker.two/announce"]]);

echo "== Single-file torrent generate/parse ==\n";
$r = sa('POST', '/api/fs/torrent/generate', ['path' => '/ts/seed/data.bin', 'with_cas' => false]);
$g = $r['json']['data'] ?? [];
$torrentData = (string) ($g['torrent_data'] ?? '');
sck(($r['json']['code'] ?? 0) === 200 && $torrentData !== '' && strlen((string) ($g['info_hash'] ?? '')) === 40 && ($g['file_name'] ?? '') === 'data.bin.torrent' && ($g['with_cas'] ?? true) === false, 'generate torrent returns data/info_hash/file_name', $g);
$r = sa('POST', '/api/fs/torrent/parse', ['torrent_data' => $torrentData]);
$p = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($p['name'] ?? '') === 'data.bin' && (int) ($p['total_size'] ?? 0) === strlen($dataBytes) && (int) ($p['piece_length'] ?? 0) === 10485760 && (int) ($p['piece_count'] ?? 0) === 1 && ($p['info_hash'] ?? '') === ($g['info_hash'] ?? 'x') && ($p['files'][0]['path'] ?? '') === 'data.bin' && ($p['has_cas'] ?? true) === false, 'parse generated torrent returns matching metadata/info_hash', $p);
$r = sa('POST', '/api/fs/torrent/parse', ['torrent_data' => '!!!notbase64']);
sck(($r['json']['code'] ?? 0) === 400, 'torrent parse rejects invalid base64', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/torrent/parse', ['torrent_data' => base64_encode('not a torrent')]);
sck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'failed to parse torrent'), 'torrent parse rejects malformed bencode', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/torrent/generate', ['path' => '/ts/seed/data.bin', 'with_cas' => true]);
$gc = $r['json']['data'] ?? [];
$r = sa('POST', '/api/fs/torrent/parse', ['torrent_data' => (string) ($gc['torrent_data'] ?? '')]);
$pc = $r['json']['data'] ?? [];
sck(($pc['has_cas'] ?? false) === true && ($pc['cas']['file_md5'] ?? '') === strtoupper(md5($dataBytes)) && ($pc['cas']['slice_md5'] ?? '') === strtoupper(md5($dataBytes)) && (int) ($pc['cas']['slice_size'] ?? 0) === 10485760 && ($pc['cas']['cloud'] ?? '') === '189', 'generate with_cas embeds x-cas metadata', $pc);

echo "== Torrent upload_parse ==\n";
$tmpTor = tempnam(sys_get_temp_dir(), 'olt_');
file_put_contents($tmpTor, base64_decode($torrentData));
$ch = curl_init($base . '/api/fs/torrent/upload_parse');
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_POSTFIELDS => ['torrent' => new CURLFile($tmpTor, 'application/x-bittorrent', 'data.torrent')]]);
$b = curl_exec($ch);
curl_close($ch);
$uj = json_decode((string) $b, true);
sck(($uj['code'] ?? 0) === 200 && ($uj['data']['info']['name'] ?? '') === 'data.bin' && ($uj['data']['torrent_data'] ?? '') === $torrentData, 'multipart torrent upload_parse returns info and base64 data', $uj ?? $b);
@unlink($tmpTor);

echo "== Seed generation (oss/torrent/cas) ==\n";
$r = sa('POST', '/api/fs/seed/generate', [
    'paths' => ['/ts/seed/data.bin', '/ts/seed/other.txt'], 'formats' => ['oss', 'torrent', 'cas'],
    'name' => 'bundle', 'comment' => 'hello seed', 'piece_size' => 16384, 'output_path' => '/ts/out',
    'trackers' => ['https://tracker.example/announce'],
]);
$gen = $r['json']['data'] ?? [];
$artifacts = $gen['artifacts'] ?? [];
$byFmt = [];
foreach ($artifacts as $a) { $byFmt[$a['format']] = $a; }
$seed = $gen['seed'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && count($artifacts) === 3 && isset($byFmt['oss'], $byFmt['torrent'], $byFmt['cas']) && ($byFmt['oss']['name'] ?? '') === 'bundle.oss' && ($byFmt['torrent']['name'] ?? '') === 'bundle.torrent' && ($byFmt['cas']['name'] ?? '') === 'bundle.cas' && ($byFmt['oss']['path'] ?? '') === '/ts/out/bundle.oss', 'seed generate writes three artifacts to output_path', $artifacts);
sck(($seed['name'] ?? '') === 'bundle' && count($seed['files'] ?? []) === 2 && ($seed['files'][0]['path'] ?? '') === 'data.bin' && ($seed['files'][0]['size'] ?? 0) === strlen($dataBytes) && strlen((string) ($seed['files'][0]['hashes']['md5'] ?? '')) === 32 && strlen((string) ($seed['files'][0]['hashes']['sha1'] ?? '')) === 40 && strlen((string) ($seed['files'][0]['hashes']['sha256'] ?? '')) === 64 && count($seed['files'][0]['hashes']['pieces']['sha1'] ?? []) === 1 && count($seed['files'][0]['hashes']['pieces']['md5'] ?? []) === 1 && ($seed['files'][0]['cas_slice_md5'] ?? '') !== '' && count($seed['global_pieces'] ?? []) === 1 && in_array('sha1', $seed['available_piece_hashes'] ?? [], true) && in_array('md5', $seed['available_piece_hashes'] ?? [], true), 'generated seed computes whole/piece/CAS hashes and global pieces', $seed);
$r = sa('POST', '/api/fs/list', ['path' => '/ts/out', 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
sck($names === ['bundle.cas', 'bundle.oss', 'bundle.torrent'], 'artifact files are visible in virtual filesystem', $names);

echo "== Seed parse / diagnose / capabilities ==\n";
$ossB64 = (string) ($byFmt['oss']['seed_data'] ?? '');
$torB64 = (string) ($byFmt['torrent']['seed_data'] ?? '');
$casB64 = (string) ($byFmt['cas']['seed_data'] ?? '');
$r = sa('POST', '/api/fs/seed/parse', ['seed_data' => $ossB64]);
$po = $r['json']['data'] ?? [];
$sum = strlen($dataBytes) + strlen($otherBytes);
sck(($r['json']['code'] ?? 0) === 200 && ($po['format'] ?? '') === 'oss' && ($po['seed']['name'] ?? '') === 'bundle' && count($po['files'] ?? []) === 2 && (int) ($po['total_size'] ?? 0) === $sum && ($po['conversions']['torrent']['feasible'] ?? false) === true && ($po['conversions']['cas']['feasible'] ?? false) === true && ($po['capabilities']['rapid_upload'] ?? false) === true && ($po['capabilities']['convert'] ?? false) === true && ($po['diagnostics']['torrent'] ?? null) === [], 'parse OSS seed returns files/conversions/capabilities', $po);
$r = sa('POST', '/api/fs/seed/parse', ['seed_data' => $torB64]);
$pt = $r['json']['data'] ?? [];
sck(($pt['format'] ?? '') === 'torrent' && count($pt['seed']['files'] ?? []) === 2 && ($pt['seed']['files'][1]['path'] ?? '') === 'other.txt' && (int) ($pt['total_size'] ?? 0) === $sum && ($pt['conversions']['torrent']['feasible'] ?? false) === true, 'parse torrent seed reads x-openlist and torrent metadata', $pt);
$r = sa('POST', '/api/fs/torrent/parse', ['torrent_data' => $torB64]);
$ptp = $r['json']['data'] ?? [];
$paths = array_column($ptp['files'] ?? [], 'path');
sck(($ptp['name'] ?? '') === 'bundle' && (int) ($ptp['piece_count'] ?? 0) === 1 && $paths === ['data.bin', 'other.txt'] && strlen((string) ($ptp['info_hash'] ?? '')) === 40, 'multi-file generated torrent parses with both paths', $ptp);
$r = sa('POST', '/api/fs/seed/parse', ['seed_data' => $casB64, 'format' => 'cas']);
$pcas = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($pcas['format'] ?? '') === 'cas' && count($pcas['files'] ?? []) === 2 && strlen((string) ($pcas['files'][0]['cas_slice_md5'] ?? '')) === 32 && strlen((string) ($pcas['files'][0]['hashes']['md5'] ?? '')) === 32, 'parse CAS base64 payload reconstructs seed files', $pcas);
$r = sa('POST', '/api/fs/seed/parse', ['seed_data' => '!!!']);
sck(($r['json']['code'] ?? 0) === 400, 'seed parse rejects bad base64', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/seed/diagnose', ['seed_data' => $ossB64]);
sck(($r['json']['code'] ?? 0) === 200 && isset($r['json']['data']['oss'], $r['json']['data']['torrent'], $r['json']['data']['cas']) && $r['json']['data']['torrent'] === [] && $r['json']['data']['cas'] === [], 'seed diagnose reports all targets feasible', $r['json'] ?? $r['body']);

$hashOnlySeed = [
    'format' => 'openlist-sharing-seed', 'version' => 1, 'name' => 'hashonly', 'piece_size' => 16384,
    'files' => [['path' => 'x.bin', 'size' => 4, 'hashes' => ['md5' => md5('test')]]],
];
$hashOnlyB64 = seedB64($hashOnlySeed);
$r = sa('POST', '/api/fs/seed/diagnose', ['seed_data' => $hashOnlyB64]);
$dg = $r['json']['data'] ?? [];
sck(($dg['torrent'] ?? []) !== [] && str_contains((string) ($dg['torrent'][0] ?? ''), 'missing SHA-1 piece hashes') && ($dg['cas'] ?? ['x']) === [], 'diagnose detects missing SHA-1 piece hashes but CAS single-slice feasible', $dg);

$r = sa('POST', '/api/fs/seed/capabilities', ['paths' => ['/ts/seed/data.bin']]);
$cap = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($cap['formats']['oss'] ?? false) && ($cap['formats']['torrent'] ?? false) && ($cap['formats']['cas'] ?? false) && count($cap['files'] ?? []) === 1 && ($cap['files'][0]['name'] ?? '') === 'data.bin' && (int) ($cap['estimated_traffic'] ?? 0) === strlen($dataBytes) && in_array('udp://tracker.one:80/announce', $cap['trackers'] ?? [], true) && isset($cap['default_matrix']), 'seed capabilities preflight reports formats, traffic and default trackers', $cap);
$r = sa('POST', '/api/fs/seed/capabilities', ['seed_data' => $ossB64, 'path' => '/ts/out', 'policy' => 'inherit']);
$caps = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($caps['driver'] ?? '') === 'Local' && ($caps['global_policy'] ?? '') === 'off' && ($caps['resolved_policy'] ?? '') === 'off' && count($caps['files'] ?? []) === 2 && ($caps['files'][0]['method'] ?? '') === 'rapid_upload' && ($caps['driver_supports']['cas_rapid'] ?? true) === false, 'seed capabilities for seed_data reports driver/method plan', $caps);

echo "== Seed convert ==\n";
$r = sa('POST', '/api/fs/seed/convert', ['seed_data' => $ossB64, 'format' => 'oss', 'target_format' => 'torrent']);
$cv = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($cv['convertible'] ?? false) === true && ($cv['format'] ?? '') === 'torrent' && ($cv['name'] ?? '') === 'bundle.torrent' && ($cv['data'] ?? '') !== '', 'convert OSS seed to torrent', $cv);
$r = sa('POST', '/api/fs/seed/convert', ['seed_data' => (string) ($cv['seed_data'] ?? ''), 'format' => 'torrent', 'target_format' => 'cas']);
sck(($r['json']['data']['convertible'] ?? false) === true && ($r['json']['data']['format'] ?? '') === 'cas', 'convert torrent seed to CAS', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/seed/convert', ['seed_data' => $hashOnlyB64, 'format' => 'oss', 'target_format' => 'torrent']);
sck(($r['json']['data']['convertible'] ?? true) === false && str_contains((string) ($r['json']['data']['diagnostics'][0] ?? ''), 'missing SHA-1 piece hashes'), 'convert without hashes is refused with diagnostics', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/seed/convert', ['seed_data' => $hashOnlyB64, 'format' => 'oss', 'target_format' => 'torrent', 'compute_missing' => true, 'file_base_path' => '/ts/seed', 'path' => '/ts/converted']);
$cm = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($cm['convertible'] ?? false) === true && ($cm['path'] ?? '') === '/ts/converted/hashonly.torrent', 'convert compute_missing rehashes VFS file and writes output', $cm);
$r = sa('POST', '/api/fs/list', ['path' => '/ts/converted', 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
sck(array_column($r['json']['data']['content'] ?? [], 'name') === ['hashonly.torrent'], 'compute_missing conversion artifact persisted', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/seed/convert', ['seed_data' => $ossB64, 'format' => 'oss', 'formats' => ['oss', 'cas'], 'selected_files' => [1], 'comment' => 'selected only']);
$sc = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && count($sc['artifacts'] ?? []) === 2 && strlen((string) ($sc['artifacts'][0]['seed_data'] ?? '')) > 0 && ($sc['format'] ?? '') === 'oss', 'convert supports multiple targets + selected_files', $sc);
$selDecoded = json_decode(base64_decode((string) ($sc['seed_data'] ?? '')), true);
sck(is_array($selDecoded) && count($selDecoded['files'] ?? []) === 1 && ($selDecoded['files'][0]['path'] ?? '') === 'other.txt' && ($selDecoded['comment'] ?? '') === 'selected only', 'selected_files conversion keeps only chosen file and comment', $selDecoded);

echo "== Seed update ==\n";
$r = sa('POST', '/api/fs/seed/update', [
    'seed_data' => $ossB64, 'format' => 'oss', 'comment' => 'updated comment',
    'trackers' => ['udp://updated:80'], 'channels' => [['driver' => 'Local', 'mount_path' => '/ts']],
    'file_comments' => ['data.bin' => 'first file'], 'remove_files' => ['other.txt'],
]);
$up = $r['json']['data'] ?? [];
$upSeed = $up['seed'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($up['format'] ?? '') === 'oss' && ($up['seed_data'] ?? '') !== '' && ($upSeed['comment'] ?? '') === 'updated comment' && ($upSeed['trackers'] ?? []) === ['udp://updated:80'] && ($upSeed['channels'][0]['driver'] ?? '') === 'Local' && count($upSeed['files'] ?? []) === 1 && ($upSeed['files'][0]['comment'] ?? '') === 'first file', 'seed update edits comment/trackers/channels/file comment and removes file', $up);
$upDecoded = json_decode(base64_decode((string) ($up['seed_data'] ?? '')), true);
sck(is_array($upDecoded) && count($upDecoded['files'] ?? []) === 1 && ($upDecoded['files'][0]['path'] ?? '') === 'data.bin', 'updated seed_data is re-encoded OSS JSON', $upDecoded);
$r = sa('POST', '/api/fs/seed/update', ['seed_data' => $torB64, 'format' => 'torrent', 'comment' => 'torrent comment']);
$ut = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($ut['format'] ?? '') === 'torrent' && ($ut['seed']['comment'] ?? '') === 'torrent comment', 'seed update re-encodes torrent with new comment', $ut);
$r = sa('POST', '/api/fs/seed/update', ['seed_data' => $ossB64, 'format' => 'oss', 'recalculate' => true, 'recalc_files' => [['path' => 'data.bin', 'source_path' => '/ts/seed/data.bin']]]);
$ur = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($ur['seed']['files'][0]['size'] ?? 0) === strlen($dataBytes) && strlen((string) ($ur['seed']['files'][0]['hashes']['sha1'] ?? '')) === 40, 'seed update recalculate rehashes from VFS source', $ur);
$r = sa('POST', '/api/fs/seed/update', ['seed_data' => $ossB64, 'format' => 'oss', 'update_only' => true, 'output_path' => '/ts/updated']);
$r2 = sa('POST', '/api/fs/seed/update_channels', ['seed_data' => $ossB64, 'format' => 'oss', 'channels' => [['driver' => 'S3']]]);
sck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['code'] ?? 0) === 200 && ($r2['json']['data']['seed']['channels'][0]['driver'] ?? '') === 'S3', 'update writes output and update_channels updates channel metadata', [$r['json']['data']['path'] ?? null, $r2['json']['data']['seed']['channels'] ?? null]);

echo "== Seed quick_save ==\n";
$transferSeed = [
    'format' => 'openlist-sharing-seed', 'version' => 1, 'name' => 'transfer', 'piece_size' => 10485760,
    'files' => [
        ['path' => 'hello.txt', 'size' => 21, 'hashes' => [], 'sources' => [['type' => 'openlist-direct', 'url' => $mockSrc . '/d/hello.txt']]],
        ['path' => 'nested/data.bin', 'size' => 9, 'hashes' => [], 'sources' => [['type' => 'openlist-direct', 'url' => $mockSrc . '/d/nested/data.bin']]],
    ],
];
$transferB64 = seedB64($transferSeed);
$r = sa('POST', '/api/fs/seed/quick_save', ['seed_data' => $transferB64, 'path' => '/ts/saved']);
$rList = sa('GET', '/api/fs/list?path=/ts&password=&refresh=true&page=1&per_page=0');
$rootNames = array_column($rList['json']['data']['content'] ?? [], 'name');
if (!in_array('saved', $rootNames, true)) {
    sa('POST', '/api/fs/mkdir', ['path' => '/ts/saved']);
}
$r = sa('POST', '/api/fs/seed/quick_save', ['seed_data' => $transferB64, 'path' => '/ts/saved']);
$qs = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && count($qs['results'] ?? []) === 2 && ($qs['results'][0]['method'] ?? '') === 'transfer' && (int) ($qs['results'][0]['size'] ?? 0) === 21 && ($qs['results'][1]['path'] ?? '') === 'nested/data.bin', 'quick_save transfers same-origin source files', $qs);
$r = sa('GET', '/api/fs/get?path=/ts/saved/hello.txt&password=')['json']['data'] ?? [];
$r2 = sr('GET', $base . '/p/ts/saved/hello.txt?sign=' . rawurlencode((string) ($r['sign'] ?? '')));
sck(($r['name'] ?? '') === 'hello.txt' && (int) ($r['size'] ?? 0) === 21 && ($r2['body'] ?? '') === 'seed transfer content', 'quick_save restored content is readable', ['meta' => $r, 'body' => $r2['body'] ?? '']);
$badSeed = $transferSeed;
$badSeed['files'] = [['path' => 'bad.txt', 'size' => 1, 'hashes' => [], 'sources' => [['type' => 'openlist-direct', 'url' => 'http://127.0.0.1:5260/d/hello.txt']]]];
$r = sa('POST', '/api/fs/seed/quick_save', ['seed_data' => seedB64($badSeed), 'path' => '/ts/saved']);
sck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'failed to save'), 'quick_save rejects cross-origin seed source (SSRF guard)', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/seed/rapid_upload', ['seed_data' => $ossB64, 'path' => '/ts/saved']);
sck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'failed to save'), 'rapid_upload reports unsupported without driver rapid upload', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/torrent/rapid_upload', ['torrent_data' => $torrentData, 'path' => '/ts/saved']);
sck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'rapid upload'), 'torrent rapid_upload rejects torrent without CAS', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/torrent/rapid_upload', ['torrent_data' => (string) ($gc['torrent_data'] ?? ''), 'path' => '/ts/saved']);
sck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'not supported'), 'torrent rapid_upload reports no supporting storage driver', $r['json'] ?? $r['body']);

echo "== Async seed generation task ==\n";
sa('POST', '/api/fs/mkdir', ['path' => '/ts/out']);
$r = sa('POST', '/api/fs/seed/generate', ['paths' => ['/ts/seed/data.bin'], 'formats' => ['oss'], 'name' => 'asyncseed', 'output_path' => '/ts/async', 'async' => true]);
$taskId = (string) ($r['json']['data']['task']['id'] ?? '');
sck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['async'] ?? false) === true && $taskId !== '', 'async seed generate returns task id', $r['json'] ?? $r['body']);
$doneState = '';
for ($i = 0; $i < 80; $i++) {
    $tr = sa('POST', '/api/task/seed_generate/info', ['tid' => $taskId]);
    $doneState = (string) ($tr['json']['data']['state'] ?? '');
    if (in_array($doneState, ['succeeded', 'failed', 'canceled'], true)) {
        break;
    }
    usleep(150000);
}
sck($doneState === 'succeeded', 'seed_generate background worker finishes task', $tr['json'] ?? null);
$r = sa('GET', '/api/fs/list?path=/ts/async&password=&refresh=true&page=1&per_page=0');
sck(array_column($r['json']['data']['content'] ?? [], 'name') === ['asyncseed.oss'], 'seed_generate task wrote artifact to output path', $r['json'] ?? $r['body']);
$r = sa('POST', '/api/fs/seed/generate', ['paths' => ['/ts/seed/data.bin'], 'formats' => ['oss'], 'async' => true]);
sck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'requires an output_path'), 'async seed generate requires output_path', $r['json'] ?? $r['body']);

echo "== Seed transit / update_channel ==\n";
sa('POST', '/api/fs/mkdir', ['path' => '/ts/transit']);
sa('POST', '/api/fs/mkdir', ['path' => '/ts/final']);
$r = sa('POST', '/api/fs/seed/quick_save', ['seed_data' => $transferB64, 'path' => '/ts/final', 'transit_path' => '/ts/transit']);
$qs2 = $r['json']['data'] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && count($qs2['results'] ?? []) === 2 && ($qs2['results'][0]['method'] ?? '') === 'transfer', 'quick_save via transit_path relays files to final folder', $qs2);
$r = sa('GET', '/api/fs/list?path=/ts/final&password=&refresh=true&page=1&per_page=0');
$finNames = array_column($r['json']['data']['content'] ?? [], 'name');
sort($finNames);
sck($finNames === ['hello.txt', 'nested'], 'transit relay created final files', $finNames);
$r = sa('GET', '/api/fs/list?path=/ts/final/nested&password=&refresh=true&page=1&per_page=0');
sck(array_column($r['json']['data']['content'] ?? [], 'name') === ['data.bin'], 'transit relay preserves nested paths', $r['json'] ?? $r['body']);
sa('POST', '/api/fs/mkdir', ['path' => '/ts/channel']);
$r = sa('POST', '/api/fs/seed/quick_save', ['seed_data' => $transferB64, 'path' => '/ts/channel', 'update_channel' => true]);
$chData = $r['json']['data'] ?? [];
$chSeed = $chData['seed'] ?? [];
$chFile = $chSeed['files'][0] ?? [];
sck(($r['json']['code'] ?? 0) === 200 && ($chSeed['channels'][0]['driver'] ?? '') === 'Local' && ($chSeed['channels'][0]['mount_path'] ?? '') === '/ts' && empty($chFile['missing_channels']) && ($chData['seed_data'] ?? '') !== '', 'update_channel records successful destination as seed channel', $chData);
$r = sa('POST', '/api/fs/seed/parse', ['seed_data' => (string) ($chData['seed_data'] ?? '')]);
sck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['seed']['channels'][0]['driver'] ?? '') === 'Local', 'updated seed_data parses back with channel metadata', $r['json']['data']['seed']['channels'] ?? ($r['json'] ?? $r['body']));

sa('POST', '/api/admin/setting/save', [['key' => 'seed_site_url', 'value' => ''], ['key' => 'seed_default_trackers', 'value' => '']]);
foreach (sa('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/ts') sa('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
srm($fixture);
sck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
