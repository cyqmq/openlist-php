# 配置说明

## 环境变量

| 变量 | 说明 |
| --- | --- |
| `OPENLIST_DATA` | 数据目录，默认 `<项目>/data` |
| `OPENLIST_ADMIN_PASSWORD` | 首次创建管理员时使用的密码（仅当数据库中还没有管理员） |
| `OPENLIST_BASE_PATH` | 反向代理子路径，例如 `/openlist`；未设置时从 `config.json` 的 `site_url` 路径部分推导 |
| `OPENLIST_S3_ENABLE` | 覆盖 `config.json` 的 `s3.enable`（`true`/`false`） |
| `OPENLIST_S3_PORT` | 覆盖 `s3.port`；设为 `-1` 表示挂载到单端口 `/s3`，正数表示使用 `public/s3.php` 独立入口监听该端口 |
| `OPENLIST_S3_MULTIPART_TTL` | 覆盖 `s3.multipart_ttl`（如 `24h`、`30m`） |
| `OPENLIST_MCP_ENABLE` | 覆盖 `config.json` 的 `mcp.enable`（`true`/`false`），启用 `/mcp` MCP 服务端 |

## config.json 与存储配置

`config.json` 与 OpenList 的格式一致（`database.db_file`、`table_prefix`、`jwt_secret`、`token_expires_in`、`site_url`、`cdn`、`scheme`、`temp_dir`、`dist_dir`、`cors` 等）。PHP 版实际使用的字段：

| 字段 | 说明 |
| --- | --- |
| `database.db_file` | SQLite 文件路径；相对路径先按项目根目录、再按数据目录解析。**新建配置时写入绝对路径** |
| `database.table_prefix` | 表前缀，默认 `x_` |
| `jwt_secret` | JWT 签名密钥（首次启动随机生成） |
| `token_expires_in` | 登录 token 有效小时数，默认 48 |
| `site_url` | 对外访问地址，可带子路径；为空时用请求 Host / X-Forwarded-* 推导 |
| `cdn` | 个性化 `index.html` 中的 `cdn` 变量；PHP 版不把 `assets/` 重定向到 CDN |
| `temp_dir` | 上传/跨存储复制临时目录，默认 `<数据目录>/temp` |
| `dist_dir` | 前端构建目录，默认 `<项目>/public/dist` |
| `cors.allow_origins/methods/headers` | CORS 响应头 |
| `s3.enable` / `s3.port` / `s3.multipart_ttl` | 内置 S3 服务端开关、端口（`-1` 启用 `/s3` 单端口挂载；正数表示 S3 独立端口，需用 `public/s3.php` 路由启动，默认 `5246` 与原版一致）、分片临时文件过期时间（默认 `24h`） |
| `mcp.enable` | 启用 `/mcp` MCP 服务端（默认 `false`），仅管理员可访问 |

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
