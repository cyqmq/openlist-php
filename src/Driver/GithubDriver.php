<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/github (GitHub REST/GraphQL API as a full writable storage).
 *
 * Implements contents/tree/blob/commit/ref operations for path<->git-tree
 * based mkdir, upload (blob + tree + commit + ref update), rename, move (all
 * three tree rewriting branches), copy and remove; commit message templates;
 * optional GraphQL accurate modified times; optional OpenPGP commit signing
 * using openssl (RSA keys, unencrypted or S2K/AES encrypted).
 */
final class GithubDriver extends AbstractDriver
{
    private const API = 'https://api.github.com';
    private const TREE_MAX_ENTRIES = 1000;

    private string $rootFolder = '/';
    private string $token = '';
    private string $owner = '';
    private string $repo = '';
    private string $ref = '';
    private bool $accurateModifiedTime = false;
    private string $ghProxy = '';
    private string $gpgPrivateKey = '';
    private string $gpgKeyPassphrase = '';
    private string $committerName = '';
    private string $committerEmail = '';
    private string $authorName = '';
    private string $authorEmail = '';
    private string $mkdirMsg = '{{.UserName}} mkdir {{.ObjPath}}';
    private string $deleteMsg = '{{.UserName}} remove {{.ObjPath}}';
    private string $putMsg = '{{.UserName}} upload {{.ObjPath}}';
    private string $renameMsg = '{{.UserName}} rename {{.ObjPath}} to {{.TargetName}}';
    private string $copyMsg = '{{.UserName}} copy {{.ObjPath}} to {{.TargetPath}}';
    private string $moveMsg = '{{.UserName}} move {{.ObjPath}} to {{.TargetPath}}';
    private bool $isOnBranch = false;
    /** @var array{key:\OpenSSLAsymmetricKey,keyId:string}|null */
    private ?array $pgpKey = null;

    public static function info(): array
    {
        return self::metaInfo('GitHub API');
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();

        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->token = trim((string) ($this->addition['token'] ?? ''));
        $this->owner = trim((string) ($this->addition['owner'] ?? ''));
        $this->repo = trim((string) ($this->addition['repo'] ?? ''));
        $this->ref = trim((string) ($this->addition['ref'] ?? ''));
        $this->accurateModifiedTime = self::toBool($this->addition['accurate_modified_time'] ?? null, false);
        $this->ghProxy = trim((string) ($this->addition['gh_proxy'] ?? ''));
        $this->gpgPrivateKey = (string) ($this->addition['gpg_private_key'] ?? '');
        $this->gpgKeyPassphrase = (string) ($this->addition['gpg_key_passphrase'] ?? '');
        $this->committerName = (string) ($this->addition['committer_name'] ?? '');
        $this->committerEmail = (string) ($this->addition['committer_email'] ?? '');
        $this->authorName = (string) ($this->addition['author_name'] ?? '');
        $this->authorEmail = (string) ($this->addition['author_email'] ?? '');
        $this->mkdirMsg = $this->addition['mkdir_commit_message'] ?? '{{.UserName}} mkdir {{.ObjPath}}';
        $this->deleteMsg = $this->addition['delete_commit_message'] ?? '{{.UserName}} remove {{.ObjPath}}';
        $this->putMsg = $this->addition['put_commit_message'] ?? '{{.UserName}} upload {{.ObjPath}}';
        $this->renameMsg = $this->addition['rename_commit_message'] ?? '{{.UserName}} rename {{.ObjPath}} to {{.TargetName}}';
        $this->copyMsg = $this->addition['copy_commit_message'] ?? '{{.UserName}} copy {{.ObjPath}} to {{.TargetPath}}';
        $this->moveMsg = $this->addition['move_commit_message'] ?? '{{.UserName}} move {{.ObjPath}} to {{.TargetPath}}';

        if ($this->committerName !== '' && $this->committerEmail === '') {
            throw new \RuntimeException('committer email is required');
        }
        if ($this->committerName === '' && $this->committerEmail !== '') {
            throw new \RuntimeException('committer name is required');
        }
        if ($this->authorName !== '' && $this->authorEmail === '') {
            throw new \RuntimeException('author email is required');
        }
        if ($this->authorName === '' && $this->authorEmail !== '') {
            throw new \RuntimeException('author name is required');
        }

        foreach ([$this->mkdirMsg, $this->deleteMsg, $this->putMsg, $this->renameMsg, $this->copyMsg, $this->moveMsg] as $tpl) {
            if (substr_count($tpl, '{{') !== substr_count($tpl, '}}')) {
                throw new \RuntimeException('template: parse error');
            }
        }

        if ($this->ref === '') {
            $repoInfo = $this->getRepo();
            $this->ref = (string) ($repoInfo['default_branch'] ?? '');
            $this->isOnBranch = true;
        } else {
            try {
                $this->getBranchHead();
                $this->isOnBranch = true;
            } catch (\Throwable) {
                $this->isOnBranch = false;
            }
        }

        if ($this->gpgPrivateKey !== '') {
            if ($this->committerName === '' || $this->authorName === '') {
                $user = $this->getAuthenticatedUser();
                if ($this->committerName === '') {
                    $this->committerName = (string) ($user['name'] ?? '');
                    $this->committerEmail = (string) ($user['email'] ?? '');
                }
                if ($this->authorName === '') {
                    $this->authorName = (string) ($user['name'] ?? '');
                    $this->authorEmail = (string) ($user['email'] ?? '');
                }
            }
            $this->pgpKey = $this->loadPrivateKey($this->gpgPrivateKey, $this->gpgKeyPassphrase);
        }
    }

    // ------------------------------------------------------------------
    // Path / message helpers
    // ------------------------------------------------------------------

    private function repoPath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private static function goBase(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }
        return Path::base($path);
    }

    /**
     * @param array<string,string> $vars
     */
    private function renderMessage(string $template, array $vars): string
    {
        $allowed = ['UserName', 'ObjName', 'ObjPath', 'ParentName', 'ParentPath', 'TargetName', 'TargetPath'];
        if (preg_match_all('/\{\{\s*\.([A-Za-z0-9_]+)\s*\}\}/', $template, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                if (!in_array($m[1], $allowed, true)) {
                    throw new \RuntimeException("template: can't evaluate field " . $m[1]);
                }
            }
        }
        $out = preg_replace_callback(
            '/\{\{\s*\.([A-Za-z0-9_]+)\s*\}\}/',
            static fn (array $m): string => $vars[$m[1]] ?? '',
            $template
        );
        if ($out === null) {
            throw new \RuntimeException('template: render error');
        }
        return $out;
    }

    /** @param array<string,string> $vars */
    private function getMessage(string $template, array $vars, string $defaultOp): string
    {
        $vars += [
            'UserName' => '<system>',
            'ObjName' => '',
            'ObjPath' => '',
            'ParentName' => '',
            'ParentPath' => '',
            'TargetName' => '',
            'TargetPath' => '',
        ];
        return $this->renderMessage($template, $vars);
    }

    // ------------------------------------------------------------------
    // HTTP helpers
    // ------------------------------------------------------------------

    private static function statusText(int $code): string
    {
        $map = [
            200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
            301 => 'Moved Permanently', 302 => 'Found', 304 => 'Not Modified',
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
            405 => 'Method Not Allowed', 409 => 'Conflict', 422 => 'Unprocessable Entity',
            429 => 'Too Many Requests', 500 => 'Internal Server Error', 502 => 'Bad Gateway',
            503 => 'Service Unavailable', 504 => 'Gateway Timeout',
        ];
        return $code . ' ' . ($map[$code] ?? '');
    }

    /**
     * @param mixed $body
     * @param array<string,string> $extraHeaders
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function gh(
        string $method,
        string $url,
        mixed $body = null,
        array $extraHeaders = [],
        string $accept = 'application/vnd.github.object+json',
        int $timeout = 120
    ): array {
        $headers = [
            'Accept' => $accept,
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
        if ($this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        foreach ($extraHeaders as $k => $v) {
            $headers[$k] = $v;
        }
        $raw = null;
        if ($body !== null) {
            $raw = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($raw === false) {
                throw new \RuntimeException('failed to encode request body');
            }
            $headers['Content-Type'] = 'application/json';
        }
        return Http::request($method, $url, $raw, $headers, ['timeout' => $timeout, 'follow' => true]);
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string,json:mixed,error:string} $res
     */
    private function toErr(array $res): \RuntimeException
    {
        $status = self::statusText($res['status']);
        $json = $res['json'];
        if (is_array($json)) {
            if (array_key_exists('message', $json)) {
                return new \RuntimeException($status . ': ' . (string) $json['message']);
            }
            if ($json === [] || array_is_list($json)) {
                return new \RuntimeException($status);
            }
            return new \RuntimeException($status . ': ');
        }
        return new \RuntimeException($status);
    }

    private function encodeRefPath(string $ref): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $ref)));
    }

    // ------------------------------------------------------------------
    // Low level GitHub API
    // ------------------------------------------------------------------

    private function getContentApiUrl(string $repoPath): string
    {
        $repoPath = Path::fixAndClean('/' . ltrim($repoPath, '/'));
        return self::API . '/repos/' . $this->owner . '/' . $this->repo . '/contents' . Path::encodePath($repoPath);
    }

    /** @return array<string,mixed> */
    private function getObject(string $repoPath): array
    {
        $url = $this->getContentApiUrl($repoPath);
        $url .= '?ref=' . rawurlencode($this->ref);
        $res = $this->gh('GET', $url);
        if ($res['status'] !== 200) {
            throw $this->toErr($res);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('invalid json response');
        }
        return $res['json'];
    }

    /** @return array<string,mixed> */
    private function getTree(string $sha): array
    {
        $res = $this->gh('GET', self::API . '/repos/' . $this->owner . '/' . $this->repo . '/git/trees/' . rawurlencode($sha));
        if ($res['status'] !== 200) {
            throw $this->toErr($res);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('invalid json response');
        }
        return $res['json'];
    }

    /**
     * @param string $repoPath
     * @return array{0:array<string,mixed>,1:string}
     */
    private function getTreeDirectly(string $repoPath): array
    {
        $p = $this->getObject($repoPath);
        if (!array_key_exists('entries', $p) || !is_array($p['entries'])) {
            throw new \RuntimeException($repoPath . ' is not a folder');
        }
        $sha = (string) ($p['sha'] ?? '');
        $tree = $this->getTree($sha);
        if (!empty($tree['truncated'])) {
            throw new \RuntimeException('tree ' . $repoPath . ' is truncated');
        }
        return [$tree, $sha];
    }

    /**
     * @param array<int,mixed> $tree
     */
    private function newTree(string $baseSha, array $tree): string
    {
        $body = ['tree' => $tree];
        if ($baseSha !== '') {
            $body['base_tree'] = $baseSha;
        }
        $res = $this->gh('POST', self::API . '/repos/' . $this->owner . '/' . $this->repo . '/git/trees', $body);
        if ($res['status'] !== 201) {
            throw $this->toErr($res);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        return (string) ($json['sha'] ?? '');
    }

    private function commit(string $message, string $treeSha): void
    {
        $oldCommit = $this->getBranchHead();
        $body = [
            'message' => $message,
            'tree' => $treeSha,
            'parents' => [$oldCommit],
        ];
        $this->addCommitterAndAuthor($body);
        if ($this->pgpKey !== null) {
            $signature = $this->signCommit($body);
            $body['signature'] = $signature;
        }
        $res = $this->gh('POST', self::API . '/repos/' . $this->owner . '/' . $this->repo . '/git/commits', $body);
        if ($res['status'] !== 201) {
            throw $this->toErr($res);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $sha = (string) ($json['sha'] ?? '');
        $refUrl = self::API . '/repos/' . $this->owner . '/' . $this->repo . '/git/refs/heads/' . $this->encodeRefPath($this->ref);
        $res = $this->gh('PATCH', $refUrl, ['sha' => $sha, 'force' => false]);
        if ($res['status'] !== 200) {
            throw $this->toErr($res);
        }
    }

    private function getBranchHead(): string
    {
        $res = $this->gh('GET', self::API . '/repos/' . $this->owner . '/' . $this->repo . '/branches/' . $this->encodeRefPath($this->ref));
        if ($res['status'] !== 200) {
            throw $this->toErr($res);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        return (string) ($json['commit']['sha'] ?? '');
    }

    /** @return array<string,mixed> */
    private function getRepo(): array
    {
        $res = $this->gh('GET', self::API . '/repos/' . $this->owner . '/' . $this->repo);
        if ($res['status'] !== 200) {
            throw $this->toErr($res);
        }
        return is_array($res['json']) ? $res['json'] : [];
    }

    /** @return array<string,mixed> */
    private function getAuthenticatedUser(): array
    {
        $res = $this->gh('GET', self::API . '/user');
        if ($res['status'] !== 200) {
            throw $this->toErr($res);
        }
        return is_array($res['json']) ? $res['json'] : [];
    }

    /** @param array<string,mixed> $body */
    private function addCommitterAndAuthor(array &$body): void
    {
        if ($this->committerName !== '') {
            $body['committer'] = ['name' => $this->committerName, 'email' => $this->committerEmail];
        }
        if ($this->authorName !== '') {
            $body['author'] = ['name' => $this->authorName, 'email' => $this->authorEmail];
        }
    }

    private function putBlob(string $sourceFile, string $name, int $size): string
    {
        $contents = $size > 0 ? file_get_contents($sourceFile) : '';
        if ($contents === false) {
            throw new \RuntimeException('failed to read upload file');
        }
        $body = [
            'encoding' => 'base64',
            'content' => base64_encode($contents),
        ];
        $res = $this->gh(
            'POST',
            self::API . '/repos/' . $this->owner . '/' . $this->repo . '/git/blobs',
            $body,
            [],
            'application/vnd.github+json',
            300
        );
        if ($res['status'] !== 201) {
            $json = $res['json'];
            if (is_array($json)) {
                throw new \RuntimeException(self::statusText($res['status']) . ': ' . (string) ($json['message'] ?? ''));
            }
            throw new \RuntimeException(self::statusText($res['status']));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        return (string) ($json['sha'] ?? '');
    }

    // ------------------------------------------------------------------
    // Tree manipulation helpers
    // ------------------------------------------------------------------

    /**
     * @return array{0:string,1:string,2:string,3:array<string,mixed>}
     */
    private function copyWithoutRenewTree(string $srcRepo, string $dstRepo): array
    {
        $dst = $this->getObject($dstRepo);
        if (!array_key_exists('entries', $dst) || !is_array($dst['entries'])) {
            throw new \RuntimeException('not a folder');
        }
        $dstSha = (string) ($dst['sha'] ?? '');
        $srcParentPath = Path::dir($srcRepo);
        [$srcParentTree, $srcParentSha] = $this->getTreeDirectly($srcParentPath);
        $srcName = Path::base($srcRepo);
        $src = null;
        foreach ((array) ($srcParentTree['tree'] ?? []) as $t) {
            if (!is_array($t)) {
                continue;
            }
            if ((string) ($t['path'] ?? '') === $srcName) {
                if ((string) ($t['type'] ?? '') === 'commit') {
                    throw new \RuntimeException('cannot copy a submodule');
                }
                $src = $t;
                break;
            }
        }
        if ($src === null) {
            throw new \RuntimeException('object not found');
        }
        $newTree = [$src];
        $dstEntries = $dst['entries'];
        if (count($dstEntries) === 1 && (string) ($dstEntries[0]['name'] ?? '') === '.gitkeep') {
            $newTree[] = ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
        $newSha = $this->newTree($dstSha, $newTree);
        return [$dstSha, $newSha, $srcParentSha, $srcParentTree];
    }

    private function renewParentTrees(string $path, string $prevSha, string $curSha, string $until): string
    {
        while ($path !== $until) {
            $path = Path::dir($path);
            [$tree, $sha] = $this->getTreeDirectly($path);
            $newTreeEntry = null;
            foreach ((array) ($tree['tree'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['sha'] ?? '') === $prevSha) {
                    $newTreeEntry = $t;
                    $newTreeEntry['sha'] = $curSha;
                    break;
                }
            }
            if ($newTreeEntry === null) {
                throw new \RuntimeException('object not found');
            }
            $curSha = $this->newTree($sha, [$newTreeEntry]);
            $prevSha = $sha;
        }
        return $curSha;
    }

    /**
     * Port of getPathCommonAncestor.
     *
     * @return array{0:string,1:string,2:string,3:string,4:string}
     */
    private static function getPathCommonAncestor(string $a, string $b): array
    {
        $a = Path::fixAndClean($a);
        $b = Path::fixAndClean($b);
        $la = strlen($a);
        $lb = strlen($b);
        $idx = 1;
        while ($idx < $la && $idx < $lb) {
            if ($a[$idx] !== $b[$idx]) {
                break;
            }
            $idx++;
        }
        $aNextIdx = $idx;
        while ($aNextIdx < $la) {
            if ($a[$aNextIdx] === '/') {
                break;
            }
            $aNextIdx++;
        }
        $bNextIdx = $idx;
        while ($bNextIdx < $lb) {
            if ($b[$bNextIdx] === '/') {
                break;
            }
            $bNextIdx++;
        }
        while ($idx > 0) {
            if ($a[$idx] === '/') {
                break;
            }
            $idx--;
        }
        $ancestor = Path::fixAndClean(substr($a, 0, $idx));
        $aChildName = substr($a, $idx + 1, $aNextIdx - $idx - 1);
        $bChildName = substr($b, $idx + 1, $bNextIdx - $idx - 1);
        $aRest = substr($a, $idx + 1);
        $bRest = substr($b, $idx + 1);
        return [$ancestor, $aChildName, $bChildName, $aRest, $bRest];
    }

    // ------------------------------------------------------------------
    // Accurate modified times (GraphQL)
    // ------------------------------------------------------------------

    private static function quoteGraphQL(string $value): string
    {
        $q = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $q === false ? '""' : $q;
    }

    /**
     * @param array<int,Obj> $objs
     */
    private function fetchAccurateModifiedTimes(string $dir, array $objs): void
    {
        $token = trim($this->token);
        if (!$this->accurateModifiedTime || $token === '' || $objs === [] || count($objs) > 200) {
            return;
        }
        $histories = [];
        foreach ($objs as $i => $obj) {
            $repoPath = $this->repoPath($obj->path);
            $path = ltrim($repoPath, '/');
            $histories[] = 'p' . $i . ': history(first: 1, path: ' . self::quoteGraphQL($path) . ') { nodes { committedDate } }';
        }
        $query = "query {\n"
            . "\trepository(owner: " . self::quoteGraphQL($this->owner) . ", name: " . self::quoteGraphQL($this->repo) . ") {\n"
            . "\t\tcommit: object(expression: " . self::quoteGraphQL($this->ref . '^{commit}') . ") {\n"
            . "\t\t\t... on Commit {\n"
            . "\t\t\t\t" . implode("\n\t\t\t\t", $histories) . "\n"
            . "\t\t\t}\n"
            . "\t\t}\n"
            . "\t}\n"
            . "}";
        try {
            $res = $this->gh(
                'POST',
                self::API . '/graphql',
                ['query' => $query],
                [],
                'application/vnd.github+json',
                60
            );
        } catch (\Throwable) {
            return;
        }
        if ($res['status'] !== 200 || !is_array($res['json'])) {
            return;
        }
        $json = $res['json'];
        if (!empty($json['errors']) && is_array($json['errors'])) {
            return;
        }
        $commit = $json['data']['repository']['commit'] ?? null;
        if (!is_array($commit)) {
            return;
        }
        foreach ($objs as $i => $obj) {
            $key = 'p' . $i;
            $history = $commit[$key] ?? null;
            if (!is_array($history)) {
                continue;
            }
            $nodes = $history['nodes'] ?? null;
            if (!is_array($nodes) || $nodes === []) {
                continue;
            }
            $date = (string) ($nodes[0]['committedDate'] ?? '');
            if ($date !== '') {
                $obj->modified = Util::parseTime($date);
            }
        }
    }

    // ------------------------------------------------------------------
    // Obj conversion
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $entry */
    private function entryToObj(array $entry, string $internalPath): Obj
    {
        $o = new Obj();
        $o->id = (string) ($entry['sha'] ?? '');
        $o->name = (string) ($entry['name'] ?? Path::base($internalPath));
        $o->size = (int) ($entry['size'] ?? 0);
        $o->isDir = (string) ($entry['type'] ?? '') === 'dir';
        $o->modified = 0;
        $o->created = 0;
        $o->path = $internalPath;
        $o->provider = 'GitHub API';
        return $o;
    }

    /** @param array<string,mixed> $entry */
    private function treeEntryToObj(array $entry, string $internalDir): Obj
    {
        $name = (string) ($entry['path'] ?? '');
        return $this->entryToObj([
            'name' => $name,
            'size' => $entry['size'] ?? 0,
            'type' => (string) ($entry['type'] ?? '') === 'tree' ? 'dir' : (string) ($entry['type'] ?? ''),
            'sha' => $entry['sha'] ?? '',
        ], Path::join($internalDir, $name));
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /** @return array<int,Obj> */
    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $repoPath = $this->repoPath($dir);
        $obj = $this->getObject($repoPath);
        if (!array_key_exists('entries', $obj) || !is_array($obj['entries'])) {
            throw new \RuntimeException('not a folder');
        }
        $entries = $obj['entries'];
        if (count($entries) >= self::TREE_MAX_ENTRIES) {
            $tree = $this->getTree((string) ($obj['sha'] ?? ''));
            if (!empty($tree['truncated'])) {
                throw new \RuntimeException('tree ' . $repoPath . ' is truncated');
            }
            $ret = [];
            foreach ((array) ($tree['tree'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['path'] ?? '') === '.gitkeep') {
                    continue;
                }
                $ret[] = $this->treeEntryToObj($t, $dir);
            }
            return $ret;
        }
        $ret = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = (string) ($entry['name'] ?? '');
            if ($name === '' || $name === '.gitkeep') {
                continue;
            }
            $ret[] = $this->entryToObj($entry, Path::join($dir, $name));
        }
        $this->fetchAccurateModifiedTimes($dir, $ret);
        return $ret;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->provider = 'GitHub API';
            return $o;
        }
        $repoPath = $this->repoPath($path);
        $obj = $this->getObject($repoPath);
        $name = (string) ($obj['name'] ?? Path::base($path));
        $o = new Obj();
        $o->id = (string) ($obj['sha'] ?? '');
        $o->name = $name;
        $o->size = (int) ($obj['size'] ?? 0);
        $o->isDir = (string) ($obj['type'] ?? '') === 'dir';
        $o->modified = 0;
        $o->created = 0;
        $o->path = $path;
        $o->provider = 'GitHub API';
        return $o;
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $repoPath = $this->repoPath($path);
        $obj = $this->getObject($repoPath);
        if ((string) ($obj['type'] ?? '') === 'submodule') {
            throw new \RuntimeException('cannot download a submodule');
        }
        $url = (string) ($obj['download_url'] ?? '');
        if ($this->ghProxy !== '') {
            $pos = strpos($url, 'https://raw.githubusercontent.com');
            if ($pos !== false) {
                $url = substr($url, 0, $pos) . $this->ghProxy . substr($url, $pos + strlen('https://raw.githubusercontent.com'));
            }
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        if (!$this->isOnBranch) {
            throw new \RuntimeException('cannot write to non-branch reference');
        }
        $parentPath = $this->repoPath($parentDir);
        $parent = $this->getObject($parentPath);
        if (!array_key_exists('entries', $parent) || !is_array($parent['entries'])) {
            throw new \RuntimeException('not a folder');
        }
        $entries = $parent['entries'];
        $parentSha = (string) ($parent['sha'] ?? '');
        $subDirSha = $this->newTree('', [
            ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'content' => ''],
        ]);
        $newTree = [
            ['path' => $name, 'mode' => '040000', 'type' => 'tree', 'sha' => $subDirSha],
        ];
        if (count($entries) === 1 && (string) ($entries[0]['name'] ?? '') === '.gitkeep') {
            $newTree[] = ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
        $newSha = $this->newTree($parentSha, $newTree);
        $rootSha = $this->renewParentTrees($parentPath, $parentSha, $newSha, '/');
        $message = $this->getMessage($this->mkdirMsg, [
            'UserName' => '<system>',
            'ObjName' => $name,
            'ObjPath' => Path::join($parentPath, $name),
            'ParentName' => self::goBase($parentPath),
            'ParentPath' => $parentPath,
        ], 'mkdir');
        $this->commit($message, $rootSha);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        if (!$this->isOnBranch) {
            throw new \RuntimeException('cannot write to non-branch reference');
        }
        clearstatcache(true, $sourceFile);
        $size = (int) filesize($sourceFile);
        $blob = $this->putBlob($sourceFile, $name, $size);
        $parentPath = $this->repoPath($dstDir);
        $parent = $this->getObject($parentPath);
        if (!array_key_exists('entries', $parent) || !is_array($parent['entries'])) {
            throw new \RuntimeException('not a folder');
        }
        $entries = $parent['entries'];
        $parentSha = (string) ($parent['sha'] ?? '');
        $newTree = [
            ['path' => $name, 'mode' => '100644', 'type' => 'blob', 'sha' => $blob],
        ];
        if (count($entries) === 1 && (string) ($entries[0]['name'] ?? '') === '.gitkeep') {
            $newTree[] = ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
        $newSha = $this->newTree($parentSha, $newTree);
        $rootSha = $this->renewParentTrees($parentPath, $parentSha, $newSha, '/');
        $message = $this->getMessage($this->putMsg, [
            'UserName' => '<system>',
            'ObjName' => $name,
            'ObjPath' => Path::join($parentPath, $name),
            'ParentName' => self::goBase($parentPath),
            'ParentPath' => $parentPath,
        ], 'upload');
        $this->commit($message, $rootSha);
    }

    public function rename(string $path, string $newName): void
    {
        if (!$this->isOnBranch) {
            throw new \RuntimeException('cannot write to non-branch reference');
        }
        $srcRepo = $this->repoPath($path);
        $parentDir = Path::dir($srcRepo);
        $srcName = Path::base($srcRepo);
        [$tree, $treeSha] = $this->getTreeDirectly($parentDir);
        $newTree = [];
        $operated = false;
        foreach ((array) ($tree['tree'] ?? []) as $t) {
            if (!is_array($t)) {
                continue;
            }
            if ((string) ($t['path'] ?? '') === $srcName) {
                if ((string) ($t['type'] ?? '') === 'commit') {
                    throw new \RuntimeException('cannot rename a submodule');
                }
                $delCopy = $t;
                $delCopy['sha'] = null;
                $newTree[] = $delCopy;
                $moved = $t;
                $moved['path'] = $newName;
                $newTree[] = $moved;
                $operated = true;
                break;
            }
        }
        if (!$operated) {
            throw new \RuntimeException('object not found');
        }
        $newSha = $this->newTree($treeSha, $newTree);
        $rootSha = $this->renewParentTrees($parentDir, $treeSha, $newSha, '/');
        $message = $this->getMessage($this->renameMsg, [
            'UserName' => '<system>',
            'ObjName' => $srcName,
            'ObjPath' => $srcRepo,
            'ParentName' => self::goBase($parentDir),
            'ParentPath' => $parentDir,
            'TargetName' => $newName,
            'TargetPath' => Path::join($parentDir, $newName),
        ], 'rename');
        $this->commit($message, $rootSha);
    }

    public function remove(string $path, bool $isDir): void
    {
        if (!$this->isOnBranch) {
            throw new \RuntimeException('cannot write to non-branch reference');
        }
        $repo = $this->repoPath($path);
        $parentDir = Path::dir($repo);
        $name = Path::base($repo);
        [$tree, $treeSha] = $this->getTreeDirectly($parentDir);
        $trees = (array) ($tree['tree'] ?? []);
        $del = null;
        foreach ($trees as $t) {
            if (!is_array($t)) {
                continue;
            }
            if ((string) ($t['path'] ?? '') === $name) {
                if ((string) ($t['type'] ?? '') === 'commit') {
                    throw new \RuntimeException('cannot remove a submodule');
                }
                $del = $t;
                $del['sha'] = null;
                break;
            }
        }
        if ($del === null) {
            throw new \RuntimeException('object not found');
        }
        $newTree = [$del];
        if (count($trees) === 1) {
            $newTree[] = ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'content' => ''];
        }
        $newSha = $this->newTree($treeSha, $newTree);
        $rootSha = $this->renewParentTrees($parentDir, $treeSha, $newSha, '/');
        $message = $this->getMessage($this->deleteMsg, [
            'UserName' => '<system>',
            'ObjName' => $name,
            'ObjPath' => $repo,
            'ParentName' => self::goBase($parentDir),
            'ParentPath' => $parentDir,
        ], 'remove');
        $this->commit($message, $rootSha);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        if (!$this->isOnBranch) {
            throw new \RuntimeException('cannot write to non-branch reference');
        }
        $srcRepo = $this->repoPath($srcPath);
        $dstRepo = $this->repoPath($dstDir);
        if (str_starts_with($dstRepo, $srcRepo)) {
            throw new \RuntimeException('cannot copy parent dir to child');
        }
        [$dstSha, $newSha] = $this->copyWithoutRenewTree($srcRepo, $dstRepo);
        $rootSha = $this->renewParentTrees($dstRepo, $dstSha, $newSha, '/');
        $message = $this->getMessage($this->copyMsg, [
            'UserName' => '<system>',
            'ObjName' => Path::base($srcRepo),
            'ObjPath' => $srcRepo,
            'ParentName' => self::goBase(Path::dir($srcRepo)),
            'ParentPath' => Path::dir($srcRepo),
            'TargetName' => self::goBase($dstRepo),
            'TargetPath' => $dstRepo,
        ], 'copy');
        $this->commit($message, $rootSha);
        if ($newName !== '' && $newName !== Path::base($srcRepo)) {
            $this->rename(Path::join($dstDir, Path::base($srcRepo)), $newName);
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        if (!$this->isOnBranch) {
            throw new \RuntimeException('cannot write to non-branch reference');
        }
        $srcRepo = $this->repoPath($srcPath);
        $dstRepo = $this->repoPath($dstDir);
        if (str_starts_with($dstRepo, $srcRepo)) {
            throw new \RuntimeException('cannot move parent dir to child');
        }
        $srcName = Path::base($srcRepo);

        if (Path::dir($srcRepo) === $dstRepo) {
            if ($newName !== '' && $newName !== $srcName) {
                $this->rename($srcPath, $newName);
            }
            return;
        }

        if (str_starts_with($dstRepo, Path::dir($srcRepo))) {
            // e.g. /aa/1 -> /aa/bb/
            [$dstOldSha, $dstNewSha, $ancestorOldSha, $srcParentTree] = $this->copyWithoutRenewTree($srcRepo, $dstRepo);
            $srcParentPath = Path::dir($srcRepo);
            $dstRest = substr($dstRepo, strlen($srcParentPath));
            if ($dstRest !== '' && $dstRest[0] === '/') {
                $dstRest = substr($dstRest, 1);
            }
            $cut = explode('/', $dstRest, 2);
            $dstNextName = $cut[0] ?? '';
            if ($dstNextName === '') {
                throw new \RuntimeException('cannot move in place');
            }
            $dstNextPath = Path::join($srcParentPath, $dstNextName);
            $dstNextTreeSha = $this->renewParentTrees($dstRepo, $dstOldSha, $dstNewSha, $dstNextPath);
            $delSrc = null;
            $dstNextTree = null;
            foreach ((array) ($srcParentTree['tree'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['path'] ?? '') === $dstNextName) {
                    $dstNextTree = $t;
                    $dstNextTree['sha'] = $dstNextTreeSha;
                }
                if ((string) ($t['path'] ?? '') === $srcName) {
                    $delSrc = $t;
                    $delSrc['sha'] = null;
                }
                if ($delSrc !== null && $dstNextTree !== null) {
                    break;
                }
            }
            if ($delSrc === null || $dstNextTree === null) {
                throw new \RuntimeException('object not found');
            }
            $ancestorNewSha = $this->newTree($ancestorOldSha, [$delSrc, $dstNextTree]);
            $rootSha = $this->renewParentTrees($srcParentPath, $ancestorOldSha, $ancestorNewSha, '/');
        } elseif (str_starts_with($srcRepo, $dstRepo)) {
            // e.g. /aa/bb/1 -> /aa/
            $srcParentPath = Path::dir($srcRepo);
            [$srcParentTree, $srcParentOldSha] = $this->getTreeDirectly($srcParentPath);
            $srcParentTrees = (array) ($srcParentTree['tree'] ?? []);
            $src = null;
            foreach ($srcParentTrees as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['path'] ?? '') === $srcName) {
                    if ((string) ($t['type'] ?? '') === 'commit') {
                        throw new \RuntimeException('cannot move a submodule');
                    }
                    $src = $t;
                    break;
                }
            }
            if ($src === null) {
                throw new \RuntimeException('object not found');
            }
            $delSrc = $src;
            $delSrc['sha'] = null;
            $delSrcTree = [$delSrc];
            if (count($srcParentTrees) === 1) {
                $delSrcTree[] = ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'content' => ''];
            }
            $srcParentNewSha = $this->newTree($srcParentOldSha, $delSrcTree);
            $srcRest = substr($srcRepo, strlen($dstRepo));
            if ($srcRest !== '' && $srcRest[0] === '/') {
                $srcRest = substr($srcRest, 1);
            }
            if (!str_contains($srcRest, '/')) {
                throw new \RuntimeException('cannot move in place');
            }
            $srcCut = explode('/', $srcRest, 2);
            $srcNextName = $srcCut[0];
            if ($srcNextName === '') {
                throw new \RuntimeException('cannot move in place');
            }
            $srcNextPath = Path::join($dstRepo, $srcNextName);
            $srcNextTreeSha = $this->renewParentTrees($srcParentPath, $srcParentOldSha, $srcParentNewSha, $srcNextPath);

            [$ancestorTree, $ancestorOldSha] = $this->getTreeDirectly($dstRepo);
            $srcNextTree = null;
            foreach ((array) ($ancestorTree['tree'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['path'] ?? '') === $srcNextName) {
                    $srcNextTree = $t;
                    $srcNextTree['sha'] = $srcNextTreeSha;
                    break;
                }
            }
            if ($srcNextTree === null) {
                throw new \RuntimeException('object not found');
            }
            $ancestorNewSha = $this->newTree($ancestorOldSha, [$srcNextTree, $src]);
            $rootSha = $this->renewParentTrees($dstRepo, $ancestorOldSha, $ancestorNewSha, '/');
        } else {
            // e.g. /aa/1 -> /bb/
            [$dstOldSha, $dstNewSha, $srcParentOldSha, $srcParentTree] = $this->copyWithoutRenewTree($srcRepo, $dstRepo);
            $srcParentPath = Path::dir($srcRepo);
            $srcNewTree = null;
            $srcParentTrees = (array) ($srcParentTree['tree'] ?? []);
            foreach ($srcParentTrees as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['path'] ?? '') === $srcName) {
                    $srcNewTree = $t;
                    $srcNewTree['sha'] = null;
                    break;
                }
            }
            if ($srcNewTree === null) {
                throw new \RuntimeException('object not found');
            }
            $delSrcTree = [$srcNewTree];
            if (count($srcParentTrees) === 1) {
                $delSrcTree[] = ['path' => '.gitkeep', 'mode' => '100644', 'type' => 'blob', 'content' => ''];
            }
            $srcParentNewSha = $this->newTree($srcParentOldSha, $delSrcTree);

            [$ancestor, $srcChildName, $dstChildName] = self::getPathCommonAncestor($srcRepo, $dstRepo);
            $dstNextTreeSha = $this->renewParentTrees($dstRepo, $dstOldSha, $dstNewSha, Path::join($ancestor, $dstChildName));
            $srcNextTreeSha = $this->renewParentTrees($srcParentPath, $srcParentOldSha, $srcParentNewSha, Path::join($ancestor, $srcChildName));

            [$ancestorTree, $ancestorOldSha] = $this->getTreeDirectly($ancestor);
            $newTree = [0 => null, 1 => null];
            $srcBind = false;
            $dstBind = false;
            foreach ((array) ($ancestorTree['tree'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ((string) ($t['path'] ?? '') === $srcChildName) {
                    $t['sha'] = $srcNextTreeSha;
                    $newTree[0] = $t;
                    $srcBind = true;
                }
                if ((string) ($t['path'] ?? '') === $dstChildName) {
                    $t['sha'] = $dstNextTreeSha;
                    $newTree[1] = $t;
                    $dstBind = true;
                }
                if ($srcBind && $dstBind) {
                    break;
                }
            }
            if (!$srcBind || !$dstBind || $newTree[0] === null || $newTree[1] === null) {
                throw new \RuntimeException('object not found');
            }
            $ancestorNewSha = $this->newTree($ancestorOldSha, [$newTree[0], $newTree[1]]);
            $rootSha = $this->renewParentTrees($ancestor, $ancestorOldSha, $ancestorNewSha, '/');
        }

        $message = $this->getMessage($this->moveMsg, [
            'UserName' => '<system>',
            'ObjName' => $srcName,
            'ObjPath' => $srcRepo,
            'ParentName' => self::goBase(Path::dir($srcRepo)),
            'ParentPath' => Path::dir($srcRepo),
            'TargetName' => self::goBase($dstRepo),
            'TargetPath' => $dstRepo,
        ], 'move');
        $this->commit($message, $rootSha);
        if ($newName !== '' && $newName !== $srcName) {
            $this->rename(Path::join($dstDir, $srcName), $newName);
        }
    }

    // ------------------------------------------------------------------
    // OpenPGP signing (RSA, v4 secret key packet, OpenSSL)
    // ------------------------------------------------------------------

    /**
     * @return array{key:\OpenSSLAsymmetricKey,keyId:string}
     */
    private function loadPrivateKey(string $armoredKey, string $passphrase): array
    {
        $binary = $this->armorDecode($armoredKey);
        $packets = $this->readPackets($binary);
        $secretBody = null;
        foreach ($packets as [$tag, $body]) {
            if ($tag === 5) {
                $secretBody = $body;
                break;
            }
        }
        if ($secretBody === null) {
            throw new \RuntimeException('no keys found in key ring');
        }
        return $this->parseSecretKeyPacket($secretBody, $passphrase);
    }

    private function armorDecode(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (!preg_match('/-----BEGIN [^-]+-----\n(.*?)\n?-----END [^-]+-----/s', $text, $m)) {
            throw new \RuntimeException('openpgp: invalid argument: no armored data found');
        }
        $lines = explode("\n", $m[1]);
        $b64 = [];
        $inHeaders = true;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($inHeaders) {
                if ($line === '') {
                    $inHeaders = false;
                    continue;
                }
                if (str_contains($line, ':')) {
                    continue;
                }
                $inHeaders = false;
            }
            if ($line === '' || str_starts_with($line, '=')) {
                continue;
            }
            $b64[] = $line;
        }
        $raw = base64_decode(implode('', $b64), true);
        if ($raw === false) {
            throw new \RuntimeException('openpgp: invalid armor');
        }
        return $raw;
    }

    /** @return array<int,array{0:int,1:string}> */
    private function readPackets(string $data): array
    {
        $packets = [];
        $len = strlen($data);
        $pos = 0;
        while ($pos < $len) {
            $b = ord($data[$pos++]);
            if (($b & 0x80) === 0) {
                throw new \RuntimeException('openpgp: invalid packet header');
            }
            $newFmt = ($b & 0x40) !== 0;
            if ($newFmt) {
                $tag = $b & 0x3f;
                $body = '';
                while (true) {
                    if ($pos >= $len) {
                        throw new \RuntimeException('openpgp: truncated packet');
                    }
                    $o = ord($data[$pos++]);
                    if ($o < 192) {
                        $body .= substr($data, $pos, $o);
                        $pos += $o;
                        break;
                    }
                    if ($o <= 223) {
                        if ($pos >= $len) {
                            throw new \RuntimeException('openpgp: truncated packet');
                        }
                        $o2 = ord($data[$pos++]);
                        $plen = (($o - 192) << 8) + $o2 + 192;
                        $body .= substr($data, $pos, $plen);
                        $pos += $plen;
                        break;
                    }
                    if ($o === 255) {
                        if ($pos + 4 > $len) {
                            throw new \RuntimeException('openpgp: truncated packet');
                        }
                        $plen = unpack('N', substr($data, $pos, 4))[1];
                        $pos += 4;
                        $body .= substr($data, $pos, $plen);
                        $pos += $plen;
                        break;
                    }
                    // partial body length
                    $plen = 1 << ($o & 0x1f);
                    $body .= substr($data, $pos, $plen);
                    $pos += $plen;
                }
                $packets[] = [$tag, $body];
            } else {
                $tag = ($b >> 2) & 0x0f;
                $lenType = $b & 0x03;
                if ($lenType === 0) {
                    if ($pos >= $len) {
                        throw new \RuntimeException('openpgp: truncated packet');
                    }
                    $plen = ord($data[$pos++]);
                } elseif ($lenType === 1) {
                    if ($pos + 2 > $len) {
                        throw new \RuntimeException('openpgp: truncated packet');
                    }
                    $plen = unpack('n', substr($data, $pos, 2))[1];
                    $pos += 2;
                } elseif ($lenType === 2) {
                    if ($pos + 4 > $len) {
                        throw new \RuntimeException('openpgp: truncated packet');
                    }
                    $plen = unpack('N', substr($data, $pos, 4))[1];
                    $pos += 4;
                } else {
                    $plen = $len - $pos;
                }
                $body = substr($data, $pos, $plen);
                $pos += $plen;
                $packets[] = [$tag, $body];
            }
        }
        return $packets;
    }

    private static function parseMpi(string $data, int &$pos): string
    {
        if ($pos + 2 > strlen($data)) {
            throw new \RuntimeException('openpgp: truncated MPI');
        }
        $bits = unpack('n', substr($data, $pos, 2))[1];
        $pos += 2;
        $bytes = intdiv($bits + 7, 8);
        if ($pos + $bytes > strlen($data)) {
            throw new \RuntimeException('openpgp: truncated MPI');
        }
        $out = $bytes > 0 ? substr($data, $pos, $bytes) : '';
        $pos += $bytes;
        $out = ltrim($out, "\x00");
        return $out === '' ? "\x00" : $out;
    }

    private static function hexToBc(string $hex): string
    {
        $hex = ltrim($hex, '0');
        if ($hex === '') {
            return '0';
        }
        $dec = '0';
        $len = strlen($hex);
        for ($i = 0; $i < $len; $i++) {
            $v = hexdec($hex[$i]);
            $dec = bcadd(bcmul($dec, '16'), (string) $v);
        }
        return $dec;
    }

    private static function bytesToBc(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            return '0';
        }
        return self::hexToBc(bin2hex($bytes));
    }

    private static function bcToBytes(string $num): string
    {
        $num = bcadd($num, '0');
        if (bccomp($num, '0') <= 0) {
            return '';
        }
        $out = '';
        while (bccomp($num, '0') > 0) {
            $rem = (int) bcmod($num, '256');
            $out = chr($rem) . $out;
            $num = bcdiv($num, '256', 0);
        }
        return $out;
    }

    private static function modInverse(string $a, string $m): string
    {
        $a = bcmod($a, $m);
        if (bccomp($a, '0') < 0) {
            $a = bcadd($a, $m);
        }
        $oldR = $a;
        $r = $m;
        $oldS = '1';
        $s = '0';
        while (bccomp($r, '0') !== 0) {
            $q = bcdiv($oldR, $r, 0);
            [$oldR, $r] = [$r, bcsub($oldR, bcmul($q, $r))];
            [$oldS, $s] = [$s, bcsub($oldS, bcmul($q, $s))];
        }
        if (bccomp($oldR, '1') !== 0) {
            throw new \RuntimeException('openpgp: invalid RSA key');
        }
        $inv = bcmod($oldS, $m);
        if (bccomp($inv, '0') < 0) {
            $inv = bcadd($inv, $m);
        }
        return $inv;
    }

    private static function derLen(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = chr($len & 0xff) . $bytes;
            $len >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derInt(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . self::derLen(strlen($bytes)) . $bytes;
    }

    private static function derSeq(string $content): string
    {
        return "\x30" . self::derLen(strlen($content)) . $content;
    }

    /**
     * @return array{key:\OpenSSLAsymmetricKey,keyId:string}
     */
    private function parseSecretKeyPacket(string $body, string $passphrase): array
    {
        $len = strlen($body);
        $pos = 0;
        if ($len < 6) {
            throw new \RuntimeException('openpgp: invalid private key');
        }
        $version = ord($body[$pos++]);
        if ($version !== 4) {
            throw new \RuntimeException('unsupported gpg key version: ' . $version);
        }
        $pos += 4; // creation time
        $algo = ord($body[$pos++]);
        if (!in_array($algo, [1, 2, 3], true)) {
            throw new \RuntimeException('unsupported gpg key algorithm: ' . $algo);
        }
        $nBytes = self::parseMpi($body, $pos);
        $eBytes = self::parseMpi($body, $pos);
        $publicLen = $pos;
        if ($pos >= $len) {
            throw new \RuntimeException('no private key found');
        }
        $s2kUsage = ord($body[$pos++]);
        $plain = '';
        $expectedSha1 = null;
        $checkSum16 = null;
        if ($s2kUsage === 0) {
            $plain = substr($body, $pos);
        } else {
            if ($s2kUsage === 254 || $s2kUsage === 255) {
                if ($pos >= $len) {
                    throw new \RuntimeException('openpgp: truncated private key');
                }
                $symAlgo = ord($body[$pos++]);
                $s2kType = ord($body[$pos++]);
                $hashAlgo = ord($body[$pos++]);
                $salt = '';
                $count = 0;
                if ($s2kType === 1 || $s2kType === 3) {
                    if ($pos + 8 > $len) {
                        throw new \RuntimeException('openpgp: truncated S2K');
                    }
                    $salt = substr($body, $pos, 8);
                    $pos += 8;
                }
                if ($s2kType === 3) {
                    if ($pos >= $len) {
                        throw new \RuntimeException('openpgp: truncated S2K');
                    }
                    $c = ord($body[$pos++]);
                    $count = (16 + ($c & 15)) << (($c >> 4) + 6);
                }
                $hashName = match ($hashAlgo) {
                    2 => 'sha1',
                    3 => 'ripemd160',
                    8 => 'sha256',
                    9 => 'sha384',
                    10 => 'sha512',
                    11 => 'sha224',
                    default => 'sha1',
                };
                if (!in_array($hashName, hash_algos(), true)) {
                    $hashName = 'sha256';
                }
                $cipherInfo = match ($symAlgo) {
                    7 => ['aes-128-cfb', 16, 16],
                    8 => ['aes-192-cfb', 24, 16],
                    9 => ['aes-256-cfb', 32, 16],
                    2 => ['des-ede3-cfb', 24, 8],
                    3 => ['cast5-cfb', 16, 8],
                    4 => ['bf-cfb', 16, 8],
                    default => null,
                };
                if ($cipherInfo === null || !in_array($cipherInfo[0], openssl_get_cipher_methods(), true)) {
                    throw new \RuntimeException('unsupported gpg cipher: ' . $symAlgo);
                }
                [$cipher, $keyLen, $ivLen] = $cipherInfo;
                $key = self::deriveS2kKey($passphrase, $hashName, $s2kType, $salt, $count, $keyLen);
                if ($pos + $ivLen > $len) {
                    throw new \RuntimeException('openpgp: truncated private key IV');
                }
                $iv = substr($body, $pos, $ivLen);
                $pos += $ivLen;
                $enc = substr($body, $pos);
                $plain = openssl_decrypt($enc, $cipher, $key, OPENSSL_RAW_DATA, $iv);
                if ($plain === false) {
                    throw new \RuntimeException('password incorrect: decrypt failed');
                }
                if ($s2kUsage === 254) {
                    if (strlen($plain) < 20) {
                        throw new \RuntimeException('password incorrect');
                    }
                    $expectedSha1 = substr($plain, -20);
                    $plain = substr($plain, 0, -20);
                    if (!hash_equals(hash('sha1', $plain, true), $expectedSha1)) {
                        throw new \RuntimeException('password incorrect');
                    }
                } else {
                    if (strlen($plain) < 2) {
                        throw new \RuntimeException('password incorrect');
                    }
                    $check = unpack('n', substr($plain, -2, 2))[1];
                    $bodyPlain = substr($plain, 0, -2);
                    $sum = 0;
                    $blen = strlen($bodyPlain);
                    for ($i = 0; $i < $blen; $i++) {
                        $sum = ($sum + ord($bodyPlain[$i])) & 0xffff;
                    }
                    if ($sum !== $check) {
                        throw new \RuntimeException('password incorrect');
                    }
                    $plain = $bodyPlain;
                }
            } else {
                // Legacy v3-style: usage octet itself is a symmetric cipher id.
                $symAlgo = $s2kUsage;
                $cipherInfo = match ($symAlgo) {
                    7 => ['aes-128-cfb', 16, 16],
                    8 => ['aes-192-cfb', 24, 16],
                    9 => ['aes-256-cfb', 32, 16],
                    2 => ['des-ede3-cfb', 24, 8],
                    3 => ['cast5-cfb', 16, 8],
                    4 => ['bf-cfb', 16, 8],
                    default => null,
                };
                if ($cipherInfo === null) {
                    throw new \RuntimeException('unsupported gpg cipher: ' . $symAlgo);
                }
                [$cipher, $keyLen, $ivLen] = $cipherInfo;
                $key = substr(hash('md5', $passphrase, true), 0, $keyLen);
                if (strlen($key) < $keyLen) {
                    $key = str_pad($key, $keyLen, "\x00");
                }
                $iv = $pos + $ivLen <= $len ? substr($body, $pos, $ivLen) : '';
                $pos += $ivLen;
                $enc = substr($body, $pos);
                $plain = openssl_decrypt($enc, $cipher, $key, OPENSSL_RAW_DATA, $iv);
                if ($plain === false || strlen($plain) < 2) {
                    throw new \RuntimeException('password incorrect');
                }
                $plain = substr($plain, 0, -2);
            }
        }

        $spos = 0;
        $dBytes = self::parseMpi($plain, $spos);
        $pBytes = self::parseMpi($plain, $spos);
        $qBytes = self::parseMpi($plain, $spos);
        $uBytes = self::parseMpi($plain, $spos);

        $n = self::bytesToBc($nBytes);
        $e = self::bytesToBc($eBytes);
        $d = self::bytesToBc($dBytes);
        $p = self::bytesToBc($pBytes);
        $q = self::bytesToBc($qBytes);
        if (bccomp($p, '0') <= 0 || bccomp($q, '0') <= 0) {
            throw new \RuntimeException('openpgp: invalid RSA key');
        }
        $pm1 = bcsub($p, '1');
        $qm1 = bcsub($q, '1');
        $dP = bcmod($d, $pm1);
        $dQ = bcmod($d, $qm1);
        $qInv = self::modInverse(bcmod($q, $p), $p);

        $rsa = self::derSeq(
            self::derInt("\x00")
            . self::derInt(self::bcToBytes($n))
            . self::derInt(self::bcToBytes($e))
            . self::derInt(self::bcToBytes($d))
            . self::derInt(self::bcToBytes($p))
            . self::derInt(self::bcToBytes($q))
            . self::derInt(self::bcToBytes($dP))
            . self::derInt(self::bcToBytes($dQ))
            . self::derInt(self::bcToBytes($qInv))
        );
        $b64 = chunk_split(base64_encode($rsa), 64, "\n");
        $pem = "-----BEGIN RSA PRIVATE KEY-----\n" . $b64 . "-----END RSA PRIVATE KEY-----\n";
        while (openssl_error_string() !== false) {
            // clear queue
        }
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            $err = openssl_error_string();
            throw new \RuntimeException('openpgp: invalid RSA private key' . ($err ? ': ' . $err : ''));
        }

        $publicBody = substr($body, 0, $publicLen);
        $fingerprint = sha1("\x99" . pack('n', strlen($publicBody)) . $publicBody, true);
        $keyId = substr($fingerprint, -8);
        return ['key' => $key, 'keyId' => $keyId];
    }

    private static function deriveS2kKey(string $passphrase, string $hashName, int $s2kType, string $salt, int $count, int $keyLen): string
    {
        $material = $passphrase;
        if ($s2kType === 1 || $s2kType === 3) {
            $material = $salt . $passphrase;
        }
        $key = '';
        $prev = '';
        $round = 0;
        while (strlen($key) < $keyLen) {
            $round++;
            if ($s2kType === 3 && $count > 0) {
                $ctx = hash_init($hashName);
                if ($prev !== '') {
                    hash_update($ctx, $prev);
                }
                $remaining = $count;
                if ($material === '') {
                    // hash empty input count times effectively; update with empty bytes
                    $remaining = 0;
                }
                $mlen = strlen($material);
                while ($remaining > 0) {
                    $chunkLen = min($remaining, 8192);
                    $repeats = intdiv($chunkLen + $mlen - 1, $mlen);
                    $chunk = substr(str_repeat($material, $repeats), 0, $chunkLen);
                    hash_update($ctx, $chunk);
                    $remaining -= $chunkLen;
                }
                $digest = hash_final($ctx, true);
            } else {
                $input = $prev . $material;
                $digest = hash($hashName, $input, true);
            }
            $key .= $digest;
            $prev = $digest;
            if ($round > 32) {
                break;
            }
        }
        return substr($key, 0, $keyLen);
    }

    /** @param array<string,mixed> $body */
    private function signCommit(array &$body): string
    {
        if ($this->pgpKey === null) {
            throw new \RuntimeException('gpg key not loaded');
        }
        $author = isset($body['author']) && is_array($body['author']) ? $body['author'] : ['name' => '', 'email' => ''];
        $committer = isset($body['committer']) && is_array($body['committer']) ? $body['committer'] : ['name' => '', 'email' => ''];
        $body['author'] = $author;
        $body['committer'] = $committer;

        $now = time();
        $offset = (int) date('Z');
        $hour = intdiv($offset, 3600);
        $data = 'tree ' . (string) $body['tree'] . "\n";
        foreach ((array) ($body['parents'] ?? []) as $p) {
            $data .= 'parent ' . (string) $p . "\n";
        }
        $data .= sprintf(
            "author %s <%s> %d %+03d00\n",
            (string) ($body['author']['name'] ?? ''),
            (string) ($body['author']['email'] ?? ''),
            $now,
            $hour
        );
        $rfc = date('Y-m-d\TH:i:sP', $now);
        $body['author']['date'] = $rfc;
        $data .= sprintf(
            "committer %s <%s> %d %+03d00\n",
            (string) ($body['committer']['name'] ?? ''),
            (string) ($body['committer']['email'] ?? ''),
            $now,
            $hour
        );
        $body['committer']['date'] = $rfc;
        $data .= "\n" . (string) ($body['message'] ?? '');

        $rawSig = '';
        $ok = openssl_sign($data, $rawSig, $this->pgpKey['key'], OPENSSL_ALGO_SHA256);
        if (!$ok) {
            $err = openssl_error_string();
            throw new \RuntimeException('signing failed: ' . ($err ?: 'openssl_sign error'));
        }

        $hashedSubpackets = "\x05\x02" . pack('N', $now);
        $hashedLen = strlen($hashedSubpackets);
        $sigHeader = "\x04\x00\x01\x08" . pack('n', $hashedLen) . $hashedSubpackets;
        $hashedData = $data . $sigHeader . "\x04\xff" . pack('N', strlen($sigHeader));
        $digest = hash('sha256', $hashedData, true);
        $left16 = substr($digest, 0, 2);

        $keyId = $this->pgpKey['keyId'];
        $unhashed = "\x09\x10" . $keyId;

        $sigBytes = ltrim($rawSig, "\x00");
        if ($sigBytes === '') {
            $mpi = pack('n', 0);
        } else {
            $first = ord($sigBytes[0]);
            $bits = 0;
            while ($first > 0) {
                $bits++;
                $first >>= 1;
            }
            $bitLen = (strlen($sigBytes) - 1) * 8 + $bits;
            $mpi = pack('n', $bitLen) . $sigBytes;
        }

        $packetBody = $sigHeader
            . pack('n', strlen($unhashed))
            . $unhashed
            . $left16
            . $mpi;
        $plen = strlen($packetBody);
        if ($plen < 192) {
            $header = "\xc2" . chr($plen);
        } elseif ($plen < 8384) {
            $v = $plen - 192;
            $header = "\xc2" . chr(($v >> 8) + 192) . chr($v & 0xff);
        } else {
            $header = "\xc2\xff" . pack('N', $plen);
        }
        $packet = $header . $packetBody;

        $crc = 0xB704CE;
        $plenBytes = strlen($packet);
        for ($i = 0; $i < $plenBytes; $i++) {
            $crc ^= ord($packet[$i]) << 16;
            for ($j = 0; $j < 8; $j++) {
                $crc <<= 1;
                if (($crc & 0x1000000) !== 0) {
                    $crc ^= 0x1864CFB;
                }
            }
            $crc &= 0xffffff;
        }
        $crcBytes = chr(($crc >> 16) & 0xff) . chr(($crc >> 8) & 0xff) . chr($crc & 0xff);
        $armor = "-----BEGIN PGP SIGNATURE-----\n\n"
            . chunk_split(base64_encode($packet), 64, "\n")
            . '=' . base64_encode($crcBytes) . "\n"
            . "-----END PGP SIGNATURE-----\n";
        return $armor;
    }
}
