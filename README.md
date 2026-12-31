# OpenList PHP 移植版

[OpenList](https://github.com/OpenListTeam/OpenList)（Go，v4.2.10 快照）的 **PHP 8.1+** 移植版。无需 Composer、无需编译，上传即可运行在 PHP 内置服务器 / Apache / nginx + PHP-FPM。

- 复用 OpenList 的 SQLite 表结构、密码哈希、JWT 声明、HMAC 下载签名（可与 Go 版共用数据目录）
- 前端使用官方 OpenList-Frontend v4.2.10（已内置 `public/dist`）
- **88 个驱动全部注册**（13 个基础 + 75 个新增）
- 协议服务：WebDAV `/dav`、S3 `/s3`（及独立端口入口）、MCP `/mcp`、独立 FTP/SFTP/Emby WebSocket 服务

> 非官方移植项目，与 OpenListTeam 无隶属关系。许可证：AGPL-3.0（见 `LICENSE`）。

---

## 快速开始

```bash
# 进入项目目录
cd openlist-php

# 启动（首次启动自动创建管理员 admin；密码取 OPENLIST_ADMIN_PASSWORD，未设置则为 admin）
OPENLIST_ADMIN_PASSWORD='请设置强密码' php -S 0.0.0.0:5244 -t public public/index.php
```

Windows 可双击 `start.bat`，Linux/macOS 可用 `./start.sh [port] [host]`。

打开 `http://127.0.0.1:5244`：
1. 用 `admin` + 上面设置的密码登录（**未设置环境变量时默认是 `admin`/`admin`，请立即修改**）。
2. 进入「存储」→「添加」，选择驱动并填写配置即可（如 `Local`：挂载 `/local`，`root_folder_path` 填本机目录）。

**环境要求**：PHP 8.1+；必需扩展 `pdo`、`pdo_sqlite`、`json`；使用 MySQL/PostgreSQL 时需启用 `pdo_mysql`/`pdo_pgsql`；推荐 `curl`、`openssl`、`bcmath`（部分加密/SFTP/GPG 功能）、`fileinfo`、`mbstring`、`zip`（tar 用内置 PharData）。运行时不依赖 `vendor/`。

**独立协议服务**（与主实例共用 `OPENLIST_DATA` 的 CLI 进程）：

```bash
php -S 0.0.0.0:5246 -t public public/s3.php                 # 独立 S3 端口（或 start-s3.bat/sh）
php bin/ftp_server.php  --data=/path/data --listen=0.0.0.0:2121   # 明文 FTP
php bin/sftp_server.php --data=/path/data --listen=0.0.0.0:2222   # SSH2/SFTP v3
php bin/emby_ws_server.php --data=/path/data --listen=127.0.0.1:8097  # Emby WebSocket 网关（KeepAlive/持久帧）
php bin/refresh_tokens.php --data=/path/data --json                 # 手动/定时刷新云盘 token 并回写状态
```

> FTP/SFTP 用户需授予权限位 bit10（登录/读）与 bit11（写/管理）；默认管理员 `0x71FF` 不含这两位。
> Emby WebSocket 网关需通过反向代理把 `/@emby/embywebsocket`、`/@mediabrowser/embywebsocket` 转发到该端口。

更多配置（`config.json`、环境变量、存储 `addition` 示例）见 [docs/config.md](docs/config.md)。

---

## 功能概览

| 模块 | 说明 |
| --- | --- |
| 认证 | 登录/哈希登录、2FA (TOTP)、LDAP (含 StartTLS/LDAPS)、OIDC/SSO 多平台、WebAuthn（ES/RS/Ed25519，none/packed/x5c）、媒体 AppKey、SSH 公钥 |
| 文件服务 | `fs/list/get/dirs/search`、mkdir/rename/move/copy/remove、批量/正则重命名、递归移动、删除空目录、`fs/put`、`fs/form`、分片上传 `/api/fs/multipart/*`、`get_direct_upload_info`（S3/Onedrive 等）；归档预览/解压 zip/tar/rar/7z（rar/7z 需外部 7z/unrar） |
| 下载与分享 | `/d`、`/p`（签名、Range/206、HEAD、本地/远程代理）、`/sd` 分享下载；目录/密码/过期/次数分享；下载限速与 `max_connections` |
| 驱动 | Local、Alias、WebDav、AList V3、S3、YandexDisk、Onedrive、Cloudreve、123 Open、GoogleDrive、115 Open、UrlTree、OpenList 等全部 **88 个驱动**；含 13 个云盘种子秒传、9 个云盘离线下载、S3/OneDrive 直传、115 Cloud/Open 大文件 OSS 分片上传（V1 签名/重试/token 刷新/回调/检查点/跨请求断点续传）、123 Open/Baidu/Aliyundrive/Open/PikPak/Quark/Open/Pan123/OneDrive/GoogleDrive/Mediafire/Terabox/Teldrive/Teambition/Cloud189Pc/Tv 分片上传跨请求检查点、S3 驱动分片上传/分片复制。详见 [docs/drivers.md](docs/drivers.md) |
| 协议服务端 | WebDAV `/dav`（LOCK/PROPPATCH 持久化/策略）；S3 `/s3` + `public/s3.php` 独立端口（流式 SigV4+签名 trailer、bucket 增删、完整版本控制、对象元数据与 trailer 元数据持久化）；MCP `/mcp`（tools/fs、持久 SSE、resources/prompts、resources/subscribe 与存储/媒体/FS 变更通知）；独立 FTP（MLST/MFMT/EPRT/HASH/PASV 范围/登录限流/显式 FTPS）、SFTP（symlink/readlink/SETSTAT）、Emby WS 网关（会话事件广播；HTTP 端持久化设备令牌/会话列表） |
| 离线下载 | 内置 Simple HTTP、aria2、qBittorrent、Transmission；115/115 Open/123Pan/123 Open/GuangYaPan/PikPak/Thunder/ThunderX/ThunderBrowser 原生离线工具 |
| 种子 / Torrent | `.torrent`/OSS/CAS 解析生成互转、seed 诊断/更新、quick_save、transit_path、同源 SSRF 校验、云盘秒传、后台 `seed_generate`/`seed_save` |
| 媒体 | 轻量媒体库、Emby `/@emby` 与 Subsonic `/@rest` 兼容子集（Emby 持久化设备令牌/`x_emby_devices`、完整 UserDto/Policy、`GET /Sessions`、真实剧集/分季/分集推断与合成 ID、专辑/艺术家/播放列表、Shows/NextUp/Children/PlaybackInfo 映射、Users/Public/Query/Me、Items/Counts、Settings/DisplayPreferences 等 Go 兼容路由）、STRM 生成、NFO/ID3/EXIF 读取、TMDB/书籍刮削、封面上传/代理/缩略图、图片自动缩略图与封面存储模式（base64/runtime/local/samedir）、专辑/艺术家/批注/播放进度/收藏 |
| 在线转码 | HLS/MP4/DASH + 远程 pull worker + 本地 `bin/transcode_worker.php`；HLS 分 chunk 并发、seek hint 优先、预取、LRU 淘汰与空闲回收 |
| 后台任务与索引 | `x_php_tasks` + `bin/worker.php`（upload/copy/move/decompress/offline_download/seed_*）；SQLite FTS5 索引 + 实际 Meilisearch 后端 + Elasticsearch/OpenSearch 外部适配（`search_index=bleve` 可配置 `bleve.engine`，未配置时回退 FTS5 并提示）+ `bin/indexer.php`；`auto_update_index` + `handle_hook_after_writing` 列表/写入自动更新钩子 |
| 管理增强 | 存储/用户/驱动/设置/元信息管理；插件管理（OpenList-Worker 兼容 `x_plugins`、manifest 安装、批量导入、前端 PluginEngine 加载）；审计日志 `audit/logs|stats|cleanup`、`/health`/`/healthz`、`env_check`、`kv/status`、`storage/refresh*` 等 Worker 兼容接口；PHP 调试/诊断 `/api/debug/info|diagnostics|routes|logs`（运行时/扩展/OPcache/路径/外部工具/SQLite/任务/插件/MCP/脱敏日志）；云盘 token 刷新 `/api/task/refresh`（管理员或 cron 密钥）、`/api/admin/token/refresh`、`bin/refresh_tokens.php`；驱动交互消息 `message/get|send`、手动递归扫描 `scan/start|stop|progress`（`bin/manual_scan.php`）、`setting/set_115|set_115_open|set_123_pan|set_123_open|set_pikpak|set_thunder|set_thunderx|set_thunder_browser|set_guangyapan` 辅助配置；`config.json` 日志轮转/访问过滤与完整 `OPENLIST_*` 环境变量映射 |
| 缓存与负载均衡 | 目录缓存、链接缓存（`link_cache_ttl`，默认关闭；按 `LinkCacheMode` 区分 proxy/redirect、IP、UA，含 Alias/AList/OpenList Auto resolver）、下载/上传限速（含 `fs/put`、`fs/form`、分片 chunk）、并发连接槽、`.balance` 多存储轮询（持久化计数器，跨请求生效） |
| 数据库 | SQLite 完整支持；MySQL/PostgreSQL 通过 `SqlDialect` + `SqlCompatPdo` 兼容层接入（DSN、建表、CRUD、SQLite 风格 SQL 翻译）；当前环境无真实 MySQL/PostgreSQL 服务，未做真实数据库联调 |

---

## 配置与部署

- 配置字段、环境变量、存储 `addition` 示例：[docs/config.md](docs/config.md)
- 共享托管部署教程：
  - [InfinityFree 部署](docs/deploy-infinityfree.md)
  - [LXI 部署](docs/deploy-lxi.md)
- 生产环境建议 nginx/Apache + PHP-FPM，开启 HTTPS，并将 `data/` 放在 Web 根目录之外或禁止访问。
- 可选环境变量：`OPENLIST_DATA`、`OPENLIST_ADMIN_PASSWORD`、`OPENLIST_BASE_PATH`、`OPENLIST_S3_ENABLE`、`OPENLIST_S3_PORT`、`OPENLIST_S3_MULTIPART_TTL`、`OPENLIST_MCP_ENABLE`。

> 共享主机若禁用 `proc_open`/`popen` 或无法运行 CLI，后台异步任务、离线下载 worker、转码和独立协议服务可能不可用；可用 cron 定时运行 `php bin/worker.php --data=<数据目录>`（如主机支持）。

---

## 测试

```bash
php tests/unit.php                 # 单元测试（54 项）
php tests/smoke.php                # 端到端冒烟（127 项，需先启动全新实例）
php tests/drivers_smoke.php        # 88 个驱动接入 + Virtual/Chunk/Strm/Crypt（24 项）
php tests/token_persistence_smoke.php  # token 回写持久化（11 项）
php tests/config_env_log_smoke.php     # OPENLIST_* 环境变量 + 日志/过滤/轮转（36 项）
php tests/balance_smoke.php            # .balance 多存储轮询均衡（13 项）
php tests/upload_checkpoint_smoke.php  # 上传 init 检查点/跨请求续传基础（12 项）
php tests/upload_checkpoint_more_smoke.php # 123 Open/Baidu/Aliyundrive/PikPak/Quark/Pan123 续传检查点（47 项）
php tests/driver_checkpoint_token_smoke.php # 剩余驱动检查点/token 回写（92 项）
php tests/db_driver_smoke.php          # SQLite 回归 + MySQL/PostgreSQL 方言/SQL 翻译（82 项）
php tests/emby_media_model_smoke.php   # Emby 真实剧集/分季/专辑/播放列表模型（80 项，需实例）
php tests/bleve_adapter_smoke.php      # Bleve 替代：Elasticsearch/OpenSearch 外部搜索适配（54 项）
php tests/live_integration_smoke.php   # 真实环境可选联调：ffmpeg/7z/S3/Meilisearch（默认 4 SKIP）
php tests/archive_external_smoke.php   # RAR/7z 外部工具解压（26 项，fake 7z/unrar）
php tests/index_auto_update_smoke.php  # 索引自动更新钩子（20 项）
php tests/strm_sign_smoke.php          # Strm withSign 链接签名（8 项）
php tests/media_thumb_smoke.php        # 媒体缩略图/封面存储模式（21 项）
php tests/meilisearch_smoke.php        # Meilisearch 实际搜索后端（27 项）
php tests/mcp_stream_smoke.php         # MCP 持久 SSE + 订阅通知队列（25 项）
php tests/mcp_fs_notify_smoke.php      # MCP 订阅 FS 写/删/改名/移动/复制通知（17 项）
php tests/token_refresh_smoke.php      # 云盘 token 刷新服务/CLI/cron 路由（47 项）
php tests/debug_api_smoke.php          # PHP 调试/诊断：info/diagnostics/routes/logs（27 项）
php tests/s3_version_metadata_smoke.php # S3 版本控制 + 对象元数据（86 项）
php tests/plugin_api_smoke.php          # 插件管理 API（OpenList-Worker 兼容，38 项）
php tests/worker_compat_smoke.php       # Worker 兼容：审计/healthz/env_check/kv 状态（25 项）
```

完整测试清单（FTP/SFTP/Emby WS/S3/MCP/转码/Torrent/媒体/SSO 等 mock 与多实例测试，累计约 **2580** 项断言；另有可选真实环境联调脚本默认 4 项 SKIP）见 [docs/testing.md](docs/testing.md)。

---

## 目录结构

```
openlist-php/
├─ public/            # index.php、.htaccess、s3.php（独立 S3 入口）、dist/（官方前端）
├─ src/
│  ├─ App.php         # 路由/容器/CORS
│  ├─ Auth/           # Users、Jwt、Auth、Totp、Ldap、WebAuthn、MediaAppKey
│  ├─ Controller/     # Auth/Public/Fs/Admin/Share/Down/Static/Task/WebDav/S3Server/Mcp/Media/Emby/Subsonic/Transcode/Torrent...
│  ├─ Driver/         # 88 个驱动 + DriverMeta + DriverRegistry
│  ├─ Fs/             # Fs、Policy、SharingService、TaskService、OfflineDownloadService、Archive/Index/Media/Multipart/Transcode/Torrent 服务
│  ├─ Http/           # Request、Response、MultipartParser
│  ├─ Protocol/       # 独立 FTP/SFTP/Emby WebSocket 协议实现
│  └─ Support/        # Config、Store、Settings、Sign、Path、Util、Http、S3Auth、McpSessionStore、LinkCache、RateLimiter 等
├─ bin/               # worker.php、indexer.php、transcode_worker.php、ftp/sftp/emby_ws 服务
├─ docs/              # 部署教程、配置、测试、驱动、限制说明
├─ tests/             # 单元/冒烟/mock 测试脚本
├─ data/              # 运行时数据（git 忽略）
├─ start.bat / start.sh
├─ start-s3.bat / start-s3.sh
└─ composer.json      # 仅声明 PSR-4/依赖，运行时不需要 vendor
```

---

## 已知限制（摘要）

- 云盘 token 刷新通过 `bin/refresh_tokens.php`（cron）或 `/api/task/refresh` 触发，未内置常驻定时器；多数驱动轮换凭据已回写。
- MySQL/PostgreSQL 兼容层已实现（`pdo_mysql`/`pdo_pgsql` + SQL 翻译），但当前环境无真实数据库服务器，尚未真实联调；FTS5 `MATCH` 在 MySQL/PostgreSQL 不可用，请使用 Meilisearch/Elasticsearch/OpenSearch。Go 内嵌 Bleve 未复刻，`search_index=bleve` 提供外部搜索适配/回退提示。
- 转码 chunk 调度、真实云盘、真实 7z/unrar、真实外部 S3、真实 Meilisearch 已提供可选 live 联调脚本（`tests/live_integration_smoke.php`），但当前环境无真实账号/工具/服务，自动化仍以 mock/fake 为主。
- 独立 FTP 仅明文、无登录限流/LDAP 回退；SFTP 仅 RSA host key 与有限算法集；Windows 无 `pcntl` 时顺序处理连接。
- Emby WebSocket 网关为独立进程并通过文件队列广播会话事件，同一事件单消费者/最多一次投递；MCP 支持持久 SSE 与 `resources.subscribe` 通知（存储/媒体扫描路径/FS 变更），但 PHP 内置单线程服务器在 SSE 存活期间无法并发处理其它请求。
- Emby 已支持真实剧集/分季/分集、专辑/艺术家/播放列表；HomeSections、歌词/字幕、远程图片/预告片/主题媒体及播放列表编辑等高级端点仍未完整实现。
- S3 版本控制基于文件清单实现，单次 PUT 在内存缓冲；streaming trailer 中预声明的 `x-amz-meta-*` 与标准元数据头会落库。
- 共享托管（InfinityFree/LXI）功能边界见相应部署教程；完整差异见 [docs/limitations.md](docs/limitations.md)。

---

## 许可与致谢

- [OpenList](https://github.com/OpenListTeam/OpenList)（AGPL-3.0）：后端设计、数据模型、API 行为与部分文档来源
- [OpenList-Frontend](https://github.com/OpenListTeam/OpenList-Frontend) v4.2.10（AGPL-3.0）：`public/dist`
- 本项目同为 AGPL-3.0，详见 `LICENSE`。
