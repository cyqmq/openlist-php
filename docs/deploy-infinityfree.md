# 部署教程 - InfinityFree

> 将 [cyqmq/openlist-php](https://github.com/cyqmq/openlist-php)（OpenList 的 PHP 移植版）部署到 **InfinityFree 免费托管**。
> 适用环境：PHP 8.1+（实测 8.4）、SQLite、LiteSpeed、FTP 上传。

---

## 前置要求

- 一个 [InfinityFree](https://www.infinityfree.com/) 免费账号（含 FTP 凭据：主机 `<ftp-host>:21`、用户名、密码）
- 一个已解析到该账号的站点（文档根目录为 `htdocs`），部署目标 URL 记为 `https://<your-site>/`
- PHP 8.1+（InfinityFree 默认提供，实测 8.4）
- PHP 基础扩展：`pdo_sqlite`、`sqlite3`、`curl`、`openssl`、`fileinfo`、`mbstring`、`zip`、`json`（InfinityFree 默认启用）
- 按需扩展（部分驱动/功能需要）：`bcmath`（SFTP 服务端/加密驱动/Mega/ProtonDrive/GitHub GPG）、`dom`/`xml`/`simplexml`/`libxml`（HTML/XML 解析）、`phar`/`zlib`（tar 压缩包）
- 若需挂载**在线云盘**驱动（WebDAV、S3 等），需出站网络可达对应云盘 API（InfinityFree 出站不受限，已实测）

> ⚠️ **安全提醒（先读再部署）**
> 1. 应用首次启动会自动创建管理员 `admin`，密码来自 `OPENLIST_ADMIN_PASSWORD`；**未设置时默认密码是 `admin`**。
> 2. 当前版本**不会在首次访问时弹出“设置管理员”向导**。请务必在首次公开访问前设置强密码（见步骤 4），或首次访问后立即登录并修改默认密码。
> 3. InfinityFree 是共享托管，`data/data.db` 中可能保存云盘 token/存储凭据。`data/` 必须禁止 Web 访问，并建议上线后通过教程末尾的验证清单确认。
> 4. **不要长期保留** `_extract.php`、`deploy.zip`、`deploy.zip.001` 等部署临时文件；解压完成后立即删除。
> 5. 不要把本教程中的 `<...>` 占位符（如 `<ftp-host>`、`<your-site>`）原样粘贴执行，请先替换为实际值。

---

## 步骤 1：获取 openlist-php 源码

```bash
# 方式一：git clone（需 GitHub 可达）
git clone --depth 1 https://github.com/cyqmq/openlist-php.git
cd openlist-php

# 方式二：下载 ZIP
curl -L -o openlist-php.zip https://codeload.github.com/cyqmq/openlist-php/zip/refs/heads/main
```

你需要用到其中的两个目录：`src/`（应用源码）与 `public/`（前端控制器 + 前端 `dist`）。
`tests/`、`bin/`、`composer.json`、`.git/` 不需要上传到 InfinityFree。

---

## 步骤 2：上传到 InfinityFree

InfinityFree 仅提供 FTP（无 SSH）。**注意单文件上传大小限制**：实测 **25MB 单文件会被静默拒绝**（curl 报成功但文件不存在），约 8MB 可正常上传。因此：

- 若直接上传 `src`+`public`（约 24MB 压缩包），**必须分块**（建议 4MB/块），上传后用 PHP 脚本合并；
- 或直接以 FTP 逐个上传文件（文件多、较慢，不推荐）。

推荐做法：把 `src/` 与 `public/` 打包为 `deploy.zip`，拆分为 4MB 分块上传到 `htdocs/`：

```bash
# 本地打包（只打包必要的两个目录）
# Windows PowerShell 可用压缩工具生成 deploy.zip；Linux/macOS:
zip -r deploy.zip src public

# 本地拆分（示例：Windows PowerShell）
$zip = "deploy.zip"; $chunk = 4*1024*1024
$bytes = [IO.File]::ReadAllBytes($zip); $total = $bytes.Length
$n = [Math]::Ceiling($total / $chunk)
for ($i=0; $i -lt $n; $i++) {
  $start = $i*$chunk; $len = [Math]::Min($chunk, $total-$start)
  $part = New-Object byte[] $len
  [Array]::Copy($bytes, $start, $part, 0, $len)
  [IO.File]::WriteAllBytes(("deploy.zip.{0:D3}" -f ($i+1)), $part)
}
```

```bash
# FTP 上传分块到 htdocs（推荐使用 netrc，避免把密码写进命令历史/进程列表）
# 1) 新建 ~/.netrc（Windows 用户目录同理），权限自行收紧：
#    machine <ftp-host> login <ftp-user> password <ftp-pass>
# 2) 上传：
curl --netrc-file ~/.netrc -T deploy.zip.001 ftp://<ftp-host>/htdocs/deploy.zip.001
curl --netrc-file ~/.netrc -T deploy.zip.002 ftp://<ftp-host>/htdocs/deploy.zip.002
# ... 依次上传所有分块
```

> 不建议使用 `ftp://USER:PASS@<ftp-host>/...`：密码会进入 shell 历史、进程列表和日志。

---

## 步骤 3：了解 open_basedir 限制（关键）

InfinityFree 的 PHP **`open_basedir` 只允许 `htdocs` 目录**（及 `/php_sessions`、`/home/uploads`、`/home/tmp`、`/var/www/errors`）。

**因此 `src/`、`data/`、`public/` 必须全部放在 `htdocs` 内**，不能像原生部署那样放在文档根的上一级。

最终目录结构（都在 `htdocs/` 下）：

```
htdocs/
├── index.php        # 前端控制器（自定义，见步骤 4）
├── .htaccess        # 重写规则（见步骤 5）
├── src/             # 应用源码（从 deploy.zip 解压）
├── public/          # 含 dist/ 前端
├── data/            # 运行时数据（config.json + data.db），由应用自动创建
├── assets/          # 前端静态资源（从 public/dist 复制，用于直接伺服）
├── images/
├── static/
├── streamer/
└── VERSION
```

> 注意：**不要把 `public/dist/index.html` 复制到 `htdocs/` 根目录**。页面必须由 `htdocs/index.php` 按 OpenList 规则注入站点配置后输出；直接放静态 `index.html` 可能被服务器当成首页，导致注入/路由失效。

---

## 步骤 4：编写自定义 index.php（并设置管理员初始密码）

因为 `open_basedir` 限制，需把应用基路径指向 `htdocs` 本身。`htdocs/index.php`：

```php
<?php
declare(strict_types=1);

// 【首次启动前使用】设置管理员初始密码（创建管理员后请删除或注释本行）
// 仅当数据库中还没有管理员时生效；之后修改密码请在后台进行。
// putenv('OPENLIST_ADMIN_PASSWORD=请替换为强密码');

require __DIR__ . '/src/autoload.php';

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OpenList PHP requires PHP 8.1+';
    exit;
}

try {
    $app = App::boot(__DIR__);            // 基路径 = htdocs
    $request = Request::fromGlobals($app->basePath);
    $response = $app->handle($request);
} catch (Throwable $e) {
    error_log('[openlist-php] fatal: ' . $e->getMessage());
    $response = Response::error('internal server error', 500);
}
$response->send();
```

**管理员初始化方式（二选一，推荐方式 A）：**

- **方式 A（推荐）**：首次访问前，取消上面 `putenv('OPENLIST_ADMIN_PASSWORD=...')` 的注释并填入强密码；访问一次站点创建管理员；确认能用该密码登录后，再删除/注释这一行。
- **方式 B**：不设置环境变量，首次访问后自动创建 `admin`/`admin`；**必须立即登录后台修改密码**，不要停留在默认密码状态。

> 如果 `htdocs/data/` 里已经存在 `data.db` 且已有管理员，`OPENLIST_ADMIN_PASSWORD` 不会再生效，请直接登录后修改密码。

---

## 步骤 5：编写 .htaccess

`htdocs/.htaccess`——重写 API/页面到 `index.php`，**禁止 web 访问内部目录/敏感文件**，并让静态资源由服务器直接伺服：

```apache
Options -Indexes

RewriteEngine On

# 传递 Authorization 头给 PHP
RewriteCond %{HTTP:Authorization} .
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

# 禁止 web 访问内部应用目录与敏感文件（不区分大小写）
RewriteRule ^(src|data|public)(/|$) - [F,L,NC]
RewriteRule (^|/)\. - [F,L,NC]
RewriteRule ^(composer\.json|composer\.lock)$ - [F,L,NC]

# 真实文件/目录（静态资源）直接伺服，绕过 PHP
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteCond %{REQUEST_URI} !^/index\.php
RewriteRule ^ - [L]

# 其余全部走前端控制器
RewriteCond %{REQUEST_URI} !^/index\.php
RewriteRule ^ index.php [QSA,L]
```

> ⚠️ 不要使用 `SetEnv` 指令——实测在 InfinityFree（LiteSpeed）上会导致 **500 "Something Went Wrong!"**。

---

## 步骤 6：合并分块并解压（完成后立即清理）

把分块合并为 `deploy.zip` 后用 PHP `ZipArchive` 解压到 `htdocs`（PHP 已启用 `zip` 扩展）。示例 `_extract.php`（放在 `htdocs/`，**建议加一次性 token 并只访问一次**）：

```php
<?php
// 一次性部署脚本：把 TOKEN 换成随机字符串，例如用 ?token=8f3c...
// 部署完成后必须立即删除本文件！
if (($_GET['token'] ?? '') !== 'REPLACE_WITH_RANDOM_TOKEN') {
    http_response_code(404);
    exit;
}

$ht = __DIR__;                      // htdocs
$zipPath = $ht . '/deploy.zip';

// 合并分块
$chunks = glob($ht . '/deploy.zip.[0-9][0-9][0-9]');
sort($chunks);
if (!empty($chunks)) {
    $out = fopen($zipPath, 'wb');
    foreach ($chunks as $c) { $in = fopen($c, 'rb'); stream_copy_to_stream($in, $out); fclose($in); }
    fclose($out);
}

// 解压到 htdocs（src/、public/）
$z = new ZipArchive();
if ($z->open($zipPath) !== true) { exit('ZIP_OPEN_FAIL'); }
$z->extractTo($ht);
$z->close();

// 复制前端静态资源到 htdocs 根（供直接伺服；不复制 index.html）
$dist = $ht . '/public/dist';
foreach (['assets','images','static','streamer','VERSION'] as $item) {
    $src = $dist . '/' . $item; $dst = $ht . '/' . $item;
    if (is_dir($src)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($src));
            $target = $dst . $rel;
            if ($f->isDir()) { @mkdir($target, 0775, true); }
            else { if (!is_dir(dirname($target))) @mkdir(dirname($target), 0775, true); @copy($f->getPathname(), $target); }
        }
    } elseif (is_file($src)) { @copy($src, $dst); }
}

echo 'DONE';
```

浏览器访问 `https://<your-site>/_extract.php?token=你的随机字符串`，看到 `DONE` 后**立即删除**以下文件（FTP 删除）：

- `htdocs/_extract.php`
- `htdocs/deploy.zip`
- `htdocs/deploy.zip.001`、`deploy.zip.002`……所有分块

> 若已预先写好 `index.php` 与 `.htaccess`，可直接在步骤 4/5 手动放置，解压脚本只负责 `src/`、`public/`、静态资源。解压脚本不会覆盖你已写好的 `index.php`/`.htaccess`。

---

## 步骤 7：首次访问并初始化

浏览器访问 `https://<your-site>/`：

1. 首次访问会经过 InfinityFree 的 **JS 安全挑战**（浏览器自动通过，正常现象）；
2. 之后进入 OpenList 前端：
   - 若步骤 4 使用了方式 A，管理员账号为 `admin`，密码为你设置的 `OPENLIST_ADMIN_PASSWORD`；
   - 若使用方式 B，默认账号 `admin` / `admin`，**立即登录并在后台修改密码**；
   - 当前版本不会提示“设置管理员账号密码”，默认管理员在应用首次启动时自动创建。
3. 改完密码后，删除 `htdocs/index.php` 中临时的 `putenv(...)` 行（如曾使用）；确认默认密码已无法登录。

`data/config.json` 与 `data/data.db` 会自动生成在 `htdocs/data/`（该目录已被 `.htaccess` 禁止 Web 访问）。

---

## 步骤 8：添加存储

后台 → **存储 → 添加**，选择驱动（openlist-php 内置大量驱动：`Local`、`Alias`、`WebDav`、`S3`、`AList V3`、`OneDrive`、`PikPak`、`Quark`、`Crypt`、`Chunk`、`Strm` 等），按需填写对应驱动的配置项（挂载路径、地址、凭据、根目录等），保存后状态应为 `work`，即可在对应挂载路径看到文件。

- `Local` 驱动的 `root_folder_path` 必须位于 PHP `open_basedir` 允许的路径内（通常是 `htdocs` 下的目录，或主机额外允许的 `/home/uploads` 等）。
- 也可通过应用内部接口写入存储（无需图形界面）：`$app->store->createStorage([...])`，其中 `addition` 为对应驱动的配置 JSON。**若写临时 PHP 脚本来执行，执行后立即删除。**

---

## 共享托管功能边界（InfinityFree 重要）

InfinityFree 是共享 PHP 托管，**没有 SSH、不能可靠运行常驻进程/CLI worker**，且 `proc_open`/`popen` 等函数可能被禁用。以下能力不可用或需要降级：

| 功能 | InfinityFree 上的情况 |
| --- | --- |
| 在线云盘驱动（WebDAV/S3/OneDrive 等） | 出站网络可用时可使用；需在存储配置中填写正确凭据 |
| `Local` / `Alias` / `Crypt` / `Chunk` / `Strm` / `Virtual` 等本地驱动 | 可用（`Local` 路径受 `open_basedir` 限制） |
| 后台 worker（`bin/worker.php`）与异步任务 | 通常无法自动拉起；`fs/move`、`fs/copy`、`archive/decompress`、离线下载、`seed_generate`、索引构建等可能卡在 pending/失败。若有 cron 权限可手动定时运行 `php bin/worker.php`（需确认主机允许执行 PHP CLI） |
| 简单 HTTP / 外部工具离线下载 | worker 不可用时无法执行；云盘原生离线下载同样依赖 worker |
| 在线转码与转码 worker | 需要 ffmpeg/ffprobe 与 worker，共享托管基本不可用（且单请求超时/内存受限） |
| 独立协议服务（FTP/SFTP/Emby WebSocket 网关/独立 S3 端口/MCP 常驻） | 无法在 InfinityFree 运行；主站 `/mcp` 可通过 HTTP 请求访问（需开启 `mcp.enable`，受请求超时限制），`/s3` 单端口同理 |
| 大文件上传/下载/解压 | 受 `upload_max_filesize`、`post_max_size`、`memory_limit`、`max_execution_time` 限制；建议先在主机面板确认这些值 |

> 如果后续需要异步任务、转码或独立 FTP/SFTP/Emby WebSocket 服务，建议迁移到 VPS 或支持常驻进程/cron 的托管环境。

---

## 上线后验证清单

部署完成后逐项确认：

```text
[ ] https://<your-site>/ping                 返回 pong
[ ] https://<your-site>/api/public/settings  返回 JSON（站点配置）
[ ] https://<your-site>/                     OpenList 前端正常加载（不是裸静态 index.html）
[ ] 管理员能用预期密码登录；默认 admin/admin 已不可登录
[ ] https://<your-site>/data/data.db         返回 403（不能下载数据库）
[ ] https://<your-site>/src/autoload.php     返回 403
[ ] https://<your-site>/public/index.php     返回 403
[ ] https://<your-site>/_extract.php         返回 404（已删除）
[ ] https://<your-site>/deploy.zip.001       返回 404（已删除）
[ ] 静态资源（/assets/...）由服务器直接返回，前端无 404
[ ] 后台创建一个 Local 存储，上传/下载/删除一个小文件成功
[ ] 若使用云盘驱动：保存后状态为 work，可列出目录
```

验证通过后，建议备份 `data/`（至少备份 `config.json` 与 `data.db`），并定期检查临时文件是否清理干净。

---

## 常见问题 / 注意事项

| 问题 | 说明 |
| --- | --- |
| **FTP 单文件大小限制** | 25MB 单文件会被静默拒绝；建议 ≤ 8MB，或分块上传后合并。 |
| **`open_basedir` 限制** | PHP 只能访问 `htdocs` 及主机允许目录，`src/`/`data/`/`public/` 必须放 `htdocs` 内。 |
| **`SetEnv` 导致 500** | InfinityFree（LiteSpeed）不支持 `SetEnv`，改用 `RewriteRule ... [E=...]`；管理员初始密码用 `putenv` 或首次登录后改密。 |
| **JS 安全挑战** | InfinityFree 对非浏览器请求返回 `aes.js` 挑战页；真实浏览器自动通过。 |
| **出站网络** | InfinityFree 出站不受限，可访问外部云盘 API（需挂在线云盘时）。 |
| **SQLite** | InfinityFree 提供 `pdo_sqlite`/`sqlite3`（已实测），无需额外配置。 |
| **无法使用 SSH** | 仅 FTP，无法用 Shell 解压，需用 PHP `ZipArchive` 脚本解压；解压后删除脚本与分块。 |
| **默认管理员密码** | 默认 `admin/admin` 仅在未设置 `OPENLIST_ADMIN_PASSWORD` 时出现；不要在公网暴露默认密码。 |
| **`.htaccess` 不生效？** | LiteSpeed 通常支持 `.htaccess`；若被主机禁用，需联系主机或改用其他托管，且不要上线含敏感 `data/` 的目录。 |

---

## 参考

- 项目仓库：[cyqmq/openlist-php](https://github.com/cyqmq/openlist-php)
- 项目 README（完整功能/限制说明）：仓库根目录 `README.md`
- 官方部署文档：[Deploy to Cloudflare Workers](https://doc.oplist.org/ecosystem/official_worker/guide_cfw)
- 官方 Worker 说明：[OpenList Worker Intro](https://doc.oplist.org/ecosystem/official_worker)
