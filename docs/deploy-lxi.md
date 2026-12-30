# 部署教程 - LXI

> 将 [cyqmq/openlist-php](https://github.com/cyqmq/openlist-php)（OpenList 的 PHP 移植版）部署到 **LXI 托管**。
> 适用环境：PHP 8.1+（实测 8.3）、SQLite、Apache + mod_rewrite、SSH/SFTP。

---

## 前置要求

- 一个 LXI 托管账号（含 SFTP/SSH 凭据；网站域名记为 `https://<your-site>/`，SFTP 主机记为 `<sftp-host>:<port>`）
- 具备：
  - PHP 8.1+（实测 8.3）
  - SQLite（`pdo_sqlite`、`sqlite3`）
  - `curl`、`openssl`、`fileinfo`、`mbstring`、`zip`、`json`
  - Apache **mod_rewrite**（已实测可用）
  - PHP **opcache**（已实测开启）
- 按需扩展：`bcmath`（SFTP 服务端、Mega/ProtonDrive/GitHub GPG 等大数运算）、`dom`/`xml`/`simplexml`（HTML/XML 解析）、`phar`/`zlib`（tar 压缩包）；具体取决于你要使用的驱动/功能
- 若需挂载**在线云盘**驱动（WebDAV、S3 等）或使用在线刮削/离线下载，需出站网络可达对应服务

> ⚠️ **重要限制：LXI 出站网络被隔离。** 实测无法解析任何外网域名（`github.com`、`google.com` 等均 `Could not resolve host`），出站 TCP 也不通。
> **因此 LXI 上的 openlist-php 无法挂载需要外网 API 的在线云盘驱动**，仅适合本地/离线类存储（`Local`、`Alias`、`Crypt`、`Chunk`、`Strm`、`Virtual`、`Template`，以及不触发远程 HEAD 的 `UrlTree` 本地树），或作为独立的本地文件服务使用。

> ⚠️ **安全提醒（先读再部署）**
> 1. 应用首次启动会自动创建管理员 `admin`，密码来自 `OPENLIST_ADMIN_PASSWORD`；**未设置时默认密码是 `admin`**。
> 2. 当前版本**不会在首次访问时弹出“设置管理员”向导**。请务必在首次公开访问前通过 SSH 命令行预设管理员密码（见步骤 2/5），或首次访问后立即登录并修改默认密码。
> 3. `data/` 在文档根之外（`<base>/data`），但必须确保 PHP 用户可写、其他用户不可随意读取；共享主机上可能保存云盘 token，建议定期备份并限制权限。
> 4. 部署完成后删除上传的 `olphp-deploy.tgz`、临时脚本；确保 `public_html/` 中没有主机默认 `index.html`。
> 5. 不要把 `<...>` 占位符原样执行，请替换为实际值。

---

## 步骤 1：获取 openlist-php 源码

```bash
git clone --depth 1 https://github.com/cyqmq/openlist-php.git
cd openlist-php
# 或下载 ZIP：
# curl -L -o openlist-php.zip https://codeload.github.com/cyqmq/openlist-php/zip/refs/heads/main
```

---

## 步骤 2：上传到服务器并部署

LXI 支持 SFTP/SSH（示例 `ssh <user>@<sftp-host> -p <port>`，网站目录 `public_html`，与 `<base>/public_html` 同一物理目录，`<base>` 为应用基路径）。

**原生目录结构（应用默认基路径 = 文档根的上一级）**：

```
<base>/                          # 应用基路径（basePath）
├── src/                         # 应用源码
├── public/                      # 含 dist/ 前端、public/index.php、public/s3.php
├── data/                        # 运行时数据（config.json + data.db）
└── public_html/                 # Apache 文档根（DocRoot）
    ├── index.php                # 前端控制器（仓库默认 public/index.php，见步骤 3）
    ├── .htaccess                # 重写规则（见步骤 4）
    ├── assets/                  # 前端静态资源（从 public/dist 复制，用于直接伺服）
    ├── images/
    ├── static/
    ├── streamer/
    └── VERSION
```

上传并解压（示例：打包 `src`+`public` 为 `olphp-deploy.tgz`，SFTP 上传到 `<base>`，SSH 解压）：

```bash
# 本地打包（注意 clone 出来的目录名是 openlist-php）
tar -czf olphp-deploy.tgz -C openlist-php src public

# SFTP 上传 olphp-deploy.tgz 到 <base>（用你的 SFTP 客户端或 scp）
# SSH 解压 + 部署
ssh <user>@<sftp-host> -p <port> '
  cd <base>
  tar -xzf olphp-deploy.tgz
  mkdir -p public_html data

  # 只复制前端静态资源（不要复制 dist/index.html 到文档根！）
  for item in assets images static streamer VERSION; do
    if [ -e "public/dist/$item" ]; then cp -a "public/dist/$item" public_html/; fi
  done

  cp public/index.php public_html/index.php
  rm -f public_html/index.html
  chmod 775 data
'
```

> 如果 `public_html/` 里已有主机默认的占位页（如 `index.html`、`default.php`），请一并移除，避免抢占首页。
> 不要把 `public/dist/index.html` 放到 `public_html/` 根目录：OpenList 首页必须由 `public_html/index.php` 注入站点配置后输出；直接放静态 `index.html` 可能导致 Apache 优先返回它，绕过 PHP 注入/路由。

**预设管理员密码（推荐，在首次公开访问前执行）：**

```bash
ssh <user>@<sftp-host> -p <port>

# 登录到服务器后执行：
cd <base>
export OPENLIST_ADMIN_PASSWORD='请替换为强密码'
php -r 'require "src/autoload.php"; \OpenList\App::boot(getcwd());'
unset OPENLIST_ADMIN_PASSWORD
```

> 密码请避免包含单引号 `'`（或改用 shell 支持的方式传参）；该命令只创建一次管理员，后续再次执行不会覆盖已有密码。

该命令会初始化 `data/config.json`、`data/data.db` 并创建管理员 `admin`，密码使用 `OPENLIST_ADMIN_PASSWORD`。执行后即可直接使用该密码登录，不会暴露默认 `admin/admin`。

> 如果 SSH 环境没有 PHP CLI：可跳过此步，改为首次访问后立即登录 `admin/admin` 并修改密码；或在 `public_html/index.php` 的 `App::boot()` 之前临时加 `putenv('OPENLIST_ADMIN_PASSWORD=...')`，创建管理员后删除该行。
> 若数据库中已经存在管理员，再次设置 `OPENLIST_ADMIN_PASSWORD` 不会修改已有密码，请在后台修改。

---

## 步骤 3：index.php（仓库默认即可）

`public_html/index.php` 使用仓库默认 `public/index.php` 即可——它通过 `../src/autoload.php` 与 `dirname(__DIR__)`（即 `<base>`）定位：

```php
<?php
declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;

if (PHP_VERSION_ID < 80100) { http_response_code(500); echo 'OpenList PHP requires PHP 8.1+'; exit; }

try {
    $app = App::boot(dirname(__DIR__));   // 基路径 = <base>
    $request = Request::fromGlobals($app->basePath);
    $response = $app->handle($request);
} catch (Throwable $e) {
    error_log('[openlist-php] fatal: ' . $e->getMessage());
    $response = Response::error('internal server error', 500);
}
$response->send();
```

---

## 步骤 4：.htaccess

`public_html/.htaccess`——让静态资源由 Apache **直接伺服（绕过 PHP）**，其余走前端控制器：

```apache
Options -Indexes
DirectoryIndex index.php

RewriteEngine On

# 传递 Authorization 头给 PHP
RewriteCond %{HTTP:Authorization} .
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

# 真实文件/目录（静态资源）直接伺服，绕过 PHP
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteCond %{REQUEST_URI} !^/index\.php
RewriteRule ^ - [L]

# 其余全部走前端控制器
RewriteCond %{REQUEST_URI} !^/index\.php
RewriteRule ^ index.php [QSA,L]

# 静态资源长缓存（需 mod_headers，可选）
<IfModule mod_headers.c>
  <FilesMatch "\.(js|mjs|css|svg|png|jpg|jpeg|webp|gif|ico|avif|woff|woff2|ttf|otf|eot|wasm|mp4|webm|mp3)$">
    Header set Cache-Control "public, max-age=31536000, immutable"
  </FilesMatch>
</IfModule>
```

> 说明：
> - `Options -Indexes` 防止关闭首页/目录列表时泄漏文件列表；若主机不允许 `Options` 指令导致 500，可删除该行或改用主机面板设置。
> - `DirectoryIndex index.php` 确保 `/` 走 PHP 入口（同时已删除 `public_html/index.html`）。
> - LXI 的 Apache 支持 `SetEnv` 等指令（不同于 InfinityFree），但上面的 `E=` 方式更通用。若 `mod_headers` 不可用，`<IfModule>` 块会被安全跳过。
> - 不要把 `data/`、`src/` 放进 `public_html/`；本教程的 `src`/`data`/`public` 都在 `<base>` 下，文档根外，天然不可通过 Web 直接访问。

---

## 步骤 5：首次访问并验证

浏览器访问 `https://<your-site>/`：

- `/ping` 应返回 `pong`；
- `/api/public/settings` 应返回站点配置 JSON；
- 前端可访问（由 `index.php` 注入配置，不是静态 `dist/index.html`）；
- 管理员登录：
  - 若步骤 2 已通过 SSH 预设 `OPENLIST_ADMIN_PASSWORD`，用 `admin` + 你设置的强密码登录；
  - 若未预设，默认 `admin` / `admin`，**立即登录并在后台修改密码**；
  - 当前版本不会提示“设置管理员账号密码”，默认管理员在应用首次启动时自动创建。

应用会在 `<base>/data/` 自动生成 `config.json` 与 `data.db`。请确认 PHP 运行用户对 `<base>/data/` 可写（`chmod 775 data` 只是示例，需按主机实际用户/组调整）。

---

## 步骤 6：添加存储（仅限可用的驱动）

后台 → **存储 → 添加**。由于 LXI **出站隔离**：

- ✅ 可用本地/离线类驱动：
  - **Local**（本地文件）：将文件放在服务器磁盘上即可；
  - **Alias**（别名映射，可映射到 Local）；
  - **Crypt**（加密包装，`remote_path` 指向本地挂载）；
  - **Chunk**（分片拼接，`remote_path` 指向本地挂载）；
  - **Strm**（媒体 `.strm` 映射，`paths` 指向本地挂载）；
  - **Virtual**（虚拟随机文件）、**Template**（骨架）；
  - **UrlTree**：仅在不触发远程 HEAD/在线请求时可用（本地/离线 URL 树）；writable 修改仅当前实例内存生效。
- ❌ **需要外网 API 的在线云盘驱动不可用**（无法解析/连接其 API，如 WebDAV、S3、OneDrive、GoogleDrive、115/123/Quark/百度/阿里云盘等）；
- ❌ **在线刮削、云盘秒传/原生离线下载、外部工具离线下载、远程转码拉流、OIDC/LDAP 远端认证**等需要外网的增强功能不可用；
- ⚠️ **后台任务/转码/独立协议服务**：
  - LXI 有 SSH，可以手动或用 cron 运行 `php <base>/bin/worker.php --data=<base>/data`，让 `fs/move`、`fs/copy`、`archive/decompress`、`seed_generate` 等异步任务有 worker 执行（具体 cron 能力以套餐为准）；
  - 转码需要主机安装 `ffmpeg`/`ffprobe` 且能读取源文件；纯 Local 视频转码理论可行，但共享主机的 CPU/超时/磁盘限额可能不足；
  - 独立 FTP/SFTP/Emby WebSocket/S3 独立端口服务需要常驻进程和可监听端口，共享主机通常不允许，除非套餐明确支持；主站 `/mcp` 可通过 HTTP 访问（需开启 `mcp.enable`）。

> 若确实需要在 LXI 上挂载在线云盘，请改用能出站的托管（如 InfinityFree），参见《部署教程 - InfinityFree》。

---

## 上线后验证清单

```text
[ ] https://<your-site>/ping                 返回 pong
[ ] https://<your-site>/api/public/settings  返回 JSON
[ ] https://<your-site>/                     返回 OpenList 前端（由 index.php 输出）
[ ] 管理员能用预期密码登录；若使用默认密码则已立即修改
[ ] 外部访问 https://<your-site>/../data/data.db 不会成功（data 在文档根外）
[ ] https://<your-site>/index.html            不存在或不是裸静态 dist 页面（建议 404）
[ ] 静态资源（/assets/...）由 Apache 直接返回（不是经 index.php）
[ ] 后台创建 Local 存储，上传/下载/删除一个小文件成功
[ ] 如配置了异步任务：手动/cron 运行 worker 后任务能完成
```

验证通过后，删除上传的 `olphp-deploy.tgz` 以及任何临时脚本；建议备份 `data/`。

---

## 常见问题 / 注意事项

| 问题 | 说明 |
| --- | --- |
| **出站网络隔离** | LXI 无法解析/连接任何外网域名（github、google 等均失败），**不能挂在线云盘**；离线类驱动仍可用。 |
| **管理员默认密码** | 未设置 `OPENLIST_ADMIN_PASSWORD` 时默认 `admin/admin`；首次访问前用 SSH CLI 预设，或首次访问后立即改密。 |
| **mod_rewrite** | 已实测可用（LXI Apache 支持），前端控制器可正常路由。 |
| **opcache** | 已开启（`opcache.enable=On`）；更新源码后如遇旧代码缓存，按主机方式重载 PHP（或等待 `validate_timestamps` 生效）。 |
| **静态资源走 PHP 的坑** | 若 `.htaccess` 未配置文件直出，所有静态资源都会经 `index.php`（每次触发 PHP 启动）。用步骤 4 的规则可让 Apache 直接伺服。 |
| **`dist/index.html` 抢占首页** | 复制静态资源时不要复制 `index.html`；若已复制请删除，否则 Apache 可能返回未经 PHP 注入的静态页。 |
| **目录列表** | `.htaccess` 已加 `Options -Indexes`；若主机禁用 `Options` 导致 500，请删除该行并在面板关闭目录列表。 |
| **DNS 本地解析** | 部分环境下站点域名本地 DNS 解析异常，可用 `--resolve <your-site>:443:<IP>` 直连测试。 |
| **后台任务不执行** | 共享主机若无法自动拉起 worker，请用 cron/计划任务定时运行 `php <base>/bin/worker.php --data=<base>/data`（若套餐支持）。 |

---

## 参考

- 项目仓库：[cyqmq/openlist-php](https://github.com/cyqmq/openlist-php)
- 项目 README（完整功能/限制说明）：仓库根目录 `README.md`
- 官方部署文档：[Deploy to Cloudflare Workers](https://doc.oplist.org/ecosystem/official_worker/guide_cfw)
- 官方 Worker 说明：[OpenList Worker Intro](https://doc.oplist.org/ecosystem/official_worker)
