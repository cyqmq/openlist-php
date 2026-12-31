# 配置说明

## 环境变量

与 Go 版一致，`config.json` 的配置项支持用 `OPENLIST_*` 环境变量在运行时覆盖（不会写回 `config.json`）；嵌套字段使用 Go 结构体的 `envPrefix`，例如 `database.host` → `OPENLIST_DB_HOST`、`log.max_size` → `OPENLIST_LOG_MAX_SIZE`。空值会被忽略，非法整数/布尔值会被忽略并保留原配置。

| 变量 | 说明 |
| --- | --- |
| `OPENLIST_DATA` | 数据目录，默认 `<项目>/data`（PHP 版专用） |
| `OPENLIST_ADMIN_PASSWORD` | 首次创建管理员时使用的密码（仅当数据库中还没有管理员，PHP 版专用） |
| `OPENLIST_BASE_PATH` | 反向代理子路径，例如 `/openlist`；未设置时从 `config.json` 的 `site_url` 路径部分推导（PHP 版专用） |
| `OPENLIST_SITE_URL` / `OPENLIST_CDN` / `OPENLIST_FORCE` | 覆盖 `site_url`、`cdn`、`force` |
| `OPENLIST_JWT_SECRET` / `OPENLIST_TOKEN_EXPIRES_IN` | 覆盖 JWT 密钥与 token 有效小时数 |
| `OPENLIST_DB_TYPE` / `_HOST` / `_PORT` / `_USER` / `_PASS` / `_NAME` / `_FILE` / `_TABLE_PREFIX` / `_SSL_MODE` / `_DSN` | 覆盖 `database.*`；`type` 支持 `sqlite3`（默认）、`mysql`/`mariadb`、`postgres`/`postgresql`。MySQL/PostgreSQL 需启用 `pdo_mysql`/`pdo_pgsql`，通过 `SqlCompatPdo` 兼容层转换 SQLite 风格 SQL；当前环境无真实 MySQL/PostgreSQL 服务，未做真实数据库联调 |
| `OPENLIST_MEILISEARCH_HOST` / `_API_KEY` / `_INDEX` | 覆盖 `meilisearch.*`；`search_index=meilisearch` 时作为 Meilisearch 后端连接配置 |
| `OPENLIST_BLEVE_DIR` | 覆盖 `bleve_dir`；`search_index=bleve` 时可配合 `config.json` 的 `bleve.engine/endpoint/index/api_key/username/password` 使用外部搜索适配（见下） |
| `OPENLIST_SCHEME_ADDR` / `_HTTP_PORT` / `_HTTPS_PORT` / `_FORCE_HTTPS` / `_CERT_FILE` / `_KEY_FILE` / `_UNIX_FILE` / `_UNIX_FILE_PERM` / `_ENABLE_H2C` / `_ENABLE_H3` | 覆盖 `scheme.*`（PHP 版内置服务器实际只使用端口/HTTPS 推导，其余保存兼容） |
| `OPENLIST_TEMP_DIR` | 覆盖 `temp_dir` |
| `OPENLIST_LOG_ENABLE` / `_NAME` / `_MAX_SIZE` / `_MAX_BACKUPS` / `_MAX_AGE` / `_COMPRESS` / `_FILTER_ENABLE` | 覆盖 `log.*`（见下方日志配置） |
| `OPENLIST_TASKS_<TASK>_WORKERS` / `_MAX_RETRY` / `_TASK_PERSISTANT` | 覆盖 `tasks.download/transfer/upload/copy/move/decompress/decompress_upload.*`；另有 `OPENLIST_TASKS_ALLOW_RETRY_CANCELED` |
| `OPENLIST_CORS_ALLOW_ORIGINS` / `_ALLOW_METHODS` / `_ALLOW_HEADERS` | 逗号分隔列表，覆盖 `cors.*` |
| `OPENLIST_S3_ENABLE` / `_PORT` / `_SSL` / `_MULTIPART_TTL` | 覆盖 `s3.*`；`port=-1` 表示挂载到单端口 `/s3`，正数表示使用 `public/s3.php` 独立入口 |
| `OPENLIST_FTP_ENABLE` / `_LISTEN` / `_FIND_PASV_PORT_ATTEMPTS` / `_ACTIVE_TRANSFER_PORT_NON_20` / `_IDLE_TIMEOUT` / `_CONNECTION_TIMEOUT` / `_DISABLE_ACTIVE_MODE` / `_DEFAULT_TRANSFER_BINARY` / `_ENABLE_ACTIVE_CONN_IP_CHECK` / `_ENABLE_PASV_CONN_IP_CHECK` | 覆盖 `ftp.*` |
| `OPENLIST_FTP_PASV_PORTS` / `OPENLIST_FTP_LOGIN_MAX_FAILURES` / `OPENLIST_FTP_LOGIN_WINDOW` / `OPENLIST_FTP_LOGIN_LOCKOUT` / `OPENLIST_FTP_TLS_CERT` / `OPENLIST_FTP_TLS_KEY` | PHP 版独立 FTP 服务扩展：PASV 端口范围（`MIN-MAX`）、登录限流、显式 FTPS PEM 证书/私钥路径；也支持 `bin/ftp_server.php` 的 `--pasv-ports`、`--login-max-failures`、`--tls-cert`、`--tls-key` |
| `OPENLIST_SFTP_ENABLE` / `_LISTEN` | 覆盖 `sftp.*` |
| `OPENLIST_MCP_ENABLE` | 覆盖 `mcp.enable`，启用 `/mcp` MCP 服务端 |
| `OPENLIST_MCP_SSE_TIMEOUT` / `OPENLIST_MCP_SSE_HEARTBEAT` | PHP 版扩展：MCP 持久 SSE 超时/心跳秒数（也支持 `config.json` 的 `mcp.sse_timeout`/`mcp.sse_heartbeat`，默认 60/15，最大 3600/300） |
| `OPENLIST_PROXY_ADDRESS` / `OPENLIST_TLS_INSECURE_SKIP_VERIFY` / `OPENLIST_MAX_CONCURRENCY` / `OPENLIST_MAX_CONNECTIONS` / `OPENLIST_MAX_BLOCK_LIMIT` / `OPENLIST_MIN_FREE_MEMORY` / `OPENLIST_AUTO_MEMORY_LIMIT` / `OPENLIST_DELAYED_START` | 覆盖对应顶层字段 |
| `OPENLIST_7Z` / `OPENLIST_UNRAR` | PHP 版扩展：rar/7z 压缩包预览/解压使用的外部工具路径；未设置时从 PATH 查找 `7z`/`7zz`/`7za`/`unrar`；rar 优先 unrar，缺失时回退支持 RAR 的 7z；需要 `proc_open` 可执行 |

> 例如：`OPENLIST_LOG_ENABLE=true OPENLIST_LOG_NAME=/var/log/openlist.log OPENLIST_LOG_MAX_SIZE=20 OPENLIST_LOG_COMPRESS=true`。

## config.json 与存储配置

`config.json` 与 OpenList 的格式一致（`database.db_file`、`table_prefix`、`jwt_secret`、`token_expires_in`、`site_url`、`cdn`、`scheme`、`temp_dir`、`dist_dir`、`cors` 等）。PHP 版实际使用的字段：

| 字段 | 说明 |
| --- | --- |
| `database.type` | 数据库类型：`sqlite3`（默认）、`mysql`/`mariadb`、`postgres`/`postgresql`；后两者通过兼容层翻译 SQLite 风格 SQL，FTS5 `MATCH` 不可用，未在真实 MySQL/PostgreSQL 服务器联调 |
| `database.db_file` | SQLite 文件路径；相对路径先按项目根目录、再按数据目录解析。**新建配置时写入绝对路径**；非 SQLite 类型不使用 |
| `database.host` / `port` / `user` / `password` / `name` / `ssl_mode` / `dsn` | MySQL/PostgreSQL 连接字段；`dsn` 非空时可直接覆盖 PDO DSN；MySQL 需 `pdo_mysql`，PostgreSQL 需 `pdo_pgsql` |
| `database.table_prefix` | 表前缀，默认 `x_` |
| `jwt_secret` | JWT 签名密钥（首次启动随机生成） |
| `token_expires_in` | 登录 token 有效小时数，默认 48 |
| `site_url` | 对外访问地址，可带子路径；为空时用请求 Host / X-Forwarded-* 推导 |
| `cdn` | 个性化 `index.html` 中的 `cdn` 变量；PHP 版不把 `assets/` 重定向到 CDN |
| `temp_dir` | 上传/跨存储复制临时目录，默认 `<数据目录>/temp` |
| `dist_dir` | 前端构建目录，默认 `<项目>/public/dist` |
| `cors.allow_origins/methods/headers` | CORS 响应头 |
| `log.enable` / `name` / `max_size` / `max_backups` / `max_age` / `compress` | 日志开关、文件路径（相对路径按项目根目录解析，新建配置写入 `<数据目录>/log/log.log`）、单文件大小上限（MB）、最多保留备份数、备份最长保留天数（0 不按天清理）、是否 gzip 压缩轮转备份 |
| `log.filter.enable` / `log.filter.filters` | 访问日志过滤器数组 `{cidr, path, method}`；启用后任一过滤器满足其全部非空条件即跳过该请求日志。`path` 以 `/` 开头按前缀匹配，否则匹配路径中的 `/<path>` 子串；`method` 区分大小写；`cidr` 支持 IPv4/IPv6 CIDR |
| `tasks.*` / `ftp.*` / `sftp.*` | 与 Go 版同名配置项兼容保存，并通过对应 `OPENLIST_*` 环境变量覆盖；FTP/SFTP 独立服务读取部分对应参数 |
| `s3.enable` / `s3.port` / `s3.multipart_ttl` | 内置 S3 服务端开关、端口（`-1` 启用 `/s3` 单端口挂载；正数表示 S3 独立端口，需用 `public/s3.php` 路由启动，默认 `5246` 与原版一致）、分片临时文件过期时间（默认 `24h`） |
| `mcp.enable` | 启用 `/mcp` MCP 服务端（默认 `false`），仅管理员可访问 |
| `bleve.engine` / `endpoint` / `index` / `api_key` / `username` / `password` | `search_index=bleve` 的外部搜索适配：`engine=elasticsearch`/`opensearch`/`es` 使用 Elasticsearch/OpenSearch REST 服务；`engine=meilisearch` 复用 Meilisearch 后端；不配置或未知引擎时回退 SQLite FTS5 并在索引进度 `warning` 中说明。支持 `api_key` 或 Basic 认证 |

> 日志说明：启用 `log.enable` 后，HTTP 访问日志（方法/路径/状态码/耗时/客户端 IP/UA）与 PHP `error_log()` 错误日志写入 `log.name`；文件达到 `log.max_size` MB 时自动轮转（`log.max_backups`/`log.max_age` 清理旧备份，`log.compress=true` 使用 gzip）。日志目录不可写时回退到 PHP 默认 `error_log`。访问日志格式与 Go gin 默认格式不同，且未设置 `log.name` 的相对路径与 Go 一样按项目根目录解析。

> 启用 S3 服务端示例（随后在管理后台设置 `s3_access_key_id`、`s3_secret_access_key`、`s3_buckets`，或通过 `/api/admin/setting/save` 保存）：
>
> ```json
> // 单端口挂载：S3 endpoint = http://host:5244/s3
> "s3": {"enable": true, "port": -1, "ssl": false, "multipart_ttl": "24h"}
> // 独立端口：另起 php -S 0.0.0.0:5246 -t public public/s3.php（或 start-s3.bat / start-s3.sh）
> "s3": {"enable": true, "port": 5246, "ssl": false, "multipart_ttl": "24h"}
> ```
>
> 或启动时设置环境变量 `OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=-1`（单端口）或 `OPENLIST_S3_PORT=5246` 并额外启动 `public/s3.php`（独立端口）。bucket 映射示例：`s3_buckets = [{"name":"bucket1","path":"/local"}]`；单端口 S3 客户端 endpoint 填 `http://host:5244/s3`（path-style）或使用专用端口 `http://host:5246`。
>
> 启用 MCP 服务端示例：`config.json` 加 `"mcp": {"enable": true}`（或 `OPENLIST_MCP_ENABLE=true`），MCP 客户端连接 `http://host:5244/mcp` 并带管理员 `Authorization: <JWT 或管理员 token>`。

存储的 `addition` 字段直接复用 OpenList 驱动的 JSON 结构，例如：

```json
// Local
{"root_folder_path":"D:/data","show_hidden":true,"mkdir_perm":"777","recycle_bin_path":"delete permanently"}

// Alias：每行一个 name:target，target 是虚拟文件系统路径（另一个存储的挂载路径）
{"paths":"docs:/local/subdir\nmedia:/webdav/videos"}
```

`.balance` 负载均衡：挂载路径可写成 `/mnt`、`/mnt.balance`、`/mnt.balance2` 等共享同一虚拟路径的多个存储；访问 `/mnt/...` 时按完整挂载路径字典序排序后轮询选择（与原版 `op.GetBalancedStorage` 一致，计数器从 0 开始先自增，因此两个存储时首次命中 `.balance`），实际路径去掉虚拟挂载前缀。计数器持久化在 `<数据目录>/cache/balance/<sha256(虚拟挂载路径)>.counter`，可跨 PHP 请求/worker；存在更长前缀的普通挂载（如 `/mnt/deep`）时仍优先最长匹配且不推进父级轮询计数。非 `.balance` 挂载不受影响。

Alias 驱动在 PHP 版中支持主要冲突策略：`read_conflict_policy` = `first`（按固定顺序回退）/ `random` / `all`（合并去重）；`write_conflict_policy` 与 `put_conflict_policy` = `disabled` / `first` / `deterministic` / `deterministic_or_all` / `all` / `all_strict`，上传另支持 `random` / `quota` / `quota_strict`（按目标存储 `free_space` 选择）；`file_consistency_check`、`download_concurrency`、`download_part_size`、`provider_pass_through`、`details_pass_through` 仅保存不生效。只有一个 key 时根目录直接映射到目标；多个 key 时根目录显示为虚拟文件夹。

依赖其他挂载路径的驱动（`remote_path` / `paths` 填虚拟文件系统挂载路径）示例：

```json
// Crypt（加密后写入 /local/encrypted）
{"remote_path":"/local/encrypted","password":"my-password","salt":"my-salt","filename_encryption":"standard","directory_name_encryption":true,"encrypted_suffix":".bin","filename_encoding":"base64","thumbnail":false,"show_hidden":true}
// Chunk（把 /local 中的大文件分片保存为 [openlist_chunk]<name>/0,1,...）
{"remote_path":"/local","part_size":1048576,"chunk_large_file_only":false,"chunk_prefix":"[openlist_chunk]","custom_ext":"","store_hash":true,"num_list_workers":5,"thumbnail":false,"show_hidden":true}
// Strm（把 /local 中的媒体映射为 .strm）
{"paths":"/local","siteUrl":"https://example.com","PathPrefix":"/d","downloadFileTypes":"ass,srt,vtt,sub,strm","filterFileTypes":"mp4,mkv,flv,avi,wmv,ts,rmvb,webm,mp3,flac,aac,wav,ogg,m4a,wma,alac","minFileSize":0,"encodePath":true,"withoutUrl":false,"withSign":false}
```

WebDav 驱动 `addition` 示例：

```json
{"vendor":"other","address":"https://dav.example.com/remote.php/dav/files/user","username":"u","password":"p","root_folder_path":"/","tls_insecure_skip_verify":false}
```

S3 驱动 `addition` 示例（AWS S3 / MinIO / Cloudflare R2 等兼容服务通用）：

```json
{"root_folder_path":"/","bucket":"my-bucket","endpoint":"https://s3.us-east-1.amazonaws.com","region":"us-east-1","access_key_id":"AK...","secret_access_key":"...","session_token":"","custom_host":"","enable_custom_host_presign":false,"sign_url_expire":4,"placeholder":"","force_path_style":false,"list_object_version":"v1","remove_bucket":false,"add_filename_to_disposition":false,"enable_direct_upload":false,"direct_upload_host":"","user_agent":""}
```

> S3 协议说明：`force_path_style=true` 时访问 `endpoint/bucket/key`（MinIO、本地 mock 等通常需要）；`false` 时使用 `bucket.endpoint/key`。`region` 为空时默认 `openlist`（与原版一致）。目录通过空对象 `<dir>/.openlist` 占位（`placeholder` 可改）；列目录默认隐藏占位对象。`link` 返回带 `response-content-disposition` 的 SigV4 预签名 URL（有效期 `sign_url_expire` 小时，默认 4）；配置 `custom_host` 且 `enable_custom_host_presign=false` 时直接返回自定义域 URL（适用于 CDN/公开桶），`remove_bucket=true` 会从路径中去掉 bucket 段。

---
