# OpenList PHP 移植版

把 [OpenList](https://github.com/OpenListTeam/OpenList)（AList 社区分支，Go 编写）的核心能力移植到 **PHP 8.1+** 的实现。无需 Composer、无需编译，上传即可运行在 PHP 内置服务器 / Apache / nginx + PHP-FPM 上。

这不是简单的接口模拟：数据层沿用 OpenList 的 SQLite 表结构、密码哈希、JWT 声明格式和 HMAC 下载签名，**PHP 版和 Go 原版可以共用同一个数据目录**（双向已验证）。前端直接使用官方 OpenList-Frontend v4.2.10 的构建产物（已内置于 `public/dist`）。

> 非官方移植项目，与 OpenListTeam 无隶属关系。许可证：AGPL-3.0（见 `LICENSE`）。

---

## 功能范围

### 已实现

| 模块 | 内容 |
| --- | --- |
| 认证 | `POST /api/auth/login`、`POST /api/auth/login/hash`、`GET /api/auth/logout`、`GET /api/me`、`POST /api/me/update`；兼容 OpenList 的密码哈希（static hash + salt）、HS256 JWT、管理员 `token` 直通；登录失败限流（5 次 / 5 分钟）；登出吊销（`data/revoked_tokens.json`）；**2FA（TOTP，RFC 6238）**：`GET /api/auth/2fa/generate`（返回 SVG 二维码 data URL + base32 secret）、`POST /api/auth/2fa/verify`、登录时校验 `otp_code`（缺失/错误返回 402），管理员 `cancel_2fa` 可重置；**LDAP 登录**：`POST /api/auth/login/ldap`（纯 PHP BER 客户端：ldap/ldaps、可选 StartTLS (`ldap_start_tls`)、`ldap_skip_tls_verify` 跳过证书校验、可选 manager 绑定、subtree 搜索 `(attr=%s)` 或 `(&(...)(...))`、用户 DN 简单绑定；首次登录按 `ldap_default_dir`/`ldap_default_permission` 自动注册，已有用户 `allow_ldap=false` 拒绝；失败计入 IP 限流）；**OIDC SSO 登录**：`GET /api/auth/sso?method=login` 读取 `sso_endpoint_name` 的 OIDC Discovery 并 302 到授权端点，`GET /api/auth/sso_callback` 校验 state（`data/sso_states.json`，5 分钟有效）→ 授权码换 token → userinfo；按 `sub` 复用用户、同用户名绑定 `sso_id`，`sso_auto_register=true` 时自动注册，返回带 `sso_postmessage_origin` 校验的 postMessage HTML（签发 OpenList JWT）；平台 `Github` 支持 GitHub OAuth 授权码流程，`Google`/`Microsoft` 复用 OIDC Discovery 流程（默认 accounts.google.com / login.microsoftonline.com/common/v2.0，`sso_endpoint_name` 可覆盖）；`Dingtalk`（JSON 换 token + `x-acs-dingtalk-access-token` / `contact/users/me`）、`Feishu`（`oauth/v3/token` + `authen/v1/user_info`）、`Casdoor`（`/api/login/oauth/access_token` + `/api/userinfo`）已支持；`get_sso_id` 绑定流程使用 `openlist_sso_binding` HttpOnly Cookie + HS256 state/proof JWT，`/api/me/update` 校验 proof 后写入 `sso_id`（已绑定其他用户返回 409）；`sso_get_token` 返回仅含 token 的 postMessage；`sso_compatibility_mode=true` 时回调地址改为 `/api/auth/{method}` 并重定向到 `/@manage?sso_id=` / `/@login?token=`；自动注册遵循 `sso_default_dir`/`sso_default_permission`，OIDC 用户名键可由 `sso_oidc_username_key` 配置；OIDC `id_token` 已支持验签（HS256/384/512 用 client_secret，RS/ES 用 `sso_jwt_public_key` 的 PEM/JWKS 或 Discovery 的 `jwks_uri`，并校验 `exp`/`nbf`/`aud`/`iss`）；**WebAuthn（FIDO2）**：`/api/authn/webauthn_begin_login|finish_login`、`/webauthn_begin_registration|finish_registration`、`/getcredentials`、`/delete_authn`，纯 PHP CBOR 解码 + COSE EC2（P-256/P-384/P-521）/RSA 公钥转 PEM + OpenSSL 验签，支持 ES256/ES384/ES512、RS256/RS384/RS512、Ed25519，支持 `none` 与 `packed` attestation 验签（`packed` 支持自证明签名及 `x5c` 证书链逐级签名/有效期/与凭据公钥匹配校验），challenge 文件一次性消费并检查 signCount；不支持其他非 packed attestation 格式；**SSH 公钥**已实现增删查（OpenSSH authorized_keys 校验 + `SHA256:` 指纹，表 `*_ssh_keys`） |
| 文件读取 | `fs/list`、`fs/get`、`fs/dirs`、`fs/search`（实时遍历，非索引）、`fs/link`（管理员）、`fs/other`（未实现占位） |
| 文件写入 | `fs/mkdir`、`fs/rename`、`fs/move`、`fs/copy`、`fs/remove`、`fs/batch_rename`、`fs/regex_rename`、`fs/recursive_move`、`fs/remove_empty_directory`、`fs/put`（原始 PUT 上传）、`fs/form`（`multipart/form-data`，含对 `PUT` 的流式解析，官方前端即用此方式上传）；**分片上传**：`/api/fs/multipart/init|chunk|complete|status|abort`（1MB 最小/上限 `multipart_chunk_size`MB，会话持久化在 `data/multipart/<upload_id>`，支持断点续传、状态查询、完成组装写回 VFS、取消清理），`/api/fs/get_direct_upload_info`（校验目录权限/覆盖/相对文件名，当前驱动不支持直传时返回 `null`） |
| 搜索索引 | SQLite FTS5 索引（附加表 `x_php_search_index`，trigram 分词 + `bin/indexer.php` 后台 worker）：`/api/admin/index/build|update|stop|clear|progress`；`search_index` 非 `none` 时 `fs/search` 走索引（含权限/meta/密码过滤、scope、分页），为 `none` 时回退实时遍历；短关键词（<3 字符）自动用 LIKE 回退（快照仍来自索引） |
| 压缩包 | `fs/archive/meta`、`fs/archive/list`、`fs/archive/decompress`（以后台 `decompress` 任务执行，支持 `inner_path`/`put_into_new_dir`/`overwrite`）、`/ae` 与 `/ad` 内文件流式提取（签名校验、HEAD、Content-Disposition）、`/api/public/archive_extensions`；格式：zip（`ext-zip` 的 ZipArchive）与 tar / tar.gz / tgz（PharData） |
| 后台任务 | 新增 `x_php_tasks` 表 + `bin/worker.php` CLI worker（创建任务时自动拉起）；`/api/task/{upload,copy,move,offline_download,...}/*` 全部兼容接口（`undone`、`done`、`info`、`cancel`、`delete`、`retry`、`cancel_some`、`delete_some`、`retry_some`、`clear_done`、`clear_succeeded`、`retry_failed`）；`fs/move`、`fs/copy`、`fs/archive/decompress` 返回任务并异步执行，上传支持 `As-Task: true` |
| 离线下载 | 内置纯 PHP **Simple HTTP** 工具：`/api/public/offline_download_tools` 按配置返回 `Simple HTTP` 及已启用的 `aria2`/`qBittorrent`/`Transmission`；`POST /api/fs/add_offline_download`（`urls`、`path`、`tool`、`delete_policy`，需权限位 bit2 且对目标目录可写）创建 `offline_download` 任务；Simple HTTP 用 curl（跟随重定向、流式写临时文件、进度/总字节上报）下载 http/https URL 后经 `Fs::rawPut` 写入任意存储驱动；外部工具通过 `/api/admin/setting/set_aria2`（`uri`/`secret`）、`set_qbit`（`url`/`seedtime`，支持 URL 内 userinfo Basic 登录）、`set_transmission`（`uri`/`seedtime`，自动处理 409 session id）配置，worker 通过各自 HTTP API 提交任务并把 Local 驱动目标目录解析为宿主机路径（非 Local 传虚拟路径）；失败任务可 `retry`；**云盘原生离线下载**已接入驱动能力：`115 Cloud`、`115 Open`、`123Pan`、`123 Open`、`GuangYaPan`、`PikPak`、`Thunder`、`ThunderX`、`ThunderBrowser` 作为工具出现在 `offline_download_tools`（按目标路径/已启用存储发现），worker 调驱动 `offlineDownload` 并可选轮询 `offlineDownloadStatus`；123 Open 无删除接口；真实云盘网络流程未用真实账号联调 |
| WebDAV 服务端 | `/dav`：HTTP Basic（OpenList 用户名密码）或 Bearer token/JWT 认证；`OPTIONS`、`PROPFIND`（Depth 0/1/infinity）、`GET`/`HEAD`（Range/206）、`PUT`、`MKCOL`、`DELETE`、`COPY`、`MOVE`、`LOCK`/`UNLOCK`、`PROPPATCH`；沿用用户 `base_path`、WebDAV 权限位（bit8 读 / bit9 写）、meta 密码/隐藏/读写权限；`LOCK`/`UNLOCK` 严格锁冲突（锁定路径/父目录深度 infinity/子路径冲突返回 423，写操作需 `If` 或 `Lock-Token` 匹配），`PROPPATCH` 死属性持久化到 `data/webdav_props.json` 并随 `PROPFIND` 返回，支持存储 `webdav_policy`=`native_proxy`/`302_redirect`/`use_proxy_url` |
| S3 服务端 | `/s3`（需 `config.json` 中 `s3.enable=true` 且 `s3.port=-1`；`s3.port>0` 时使用独立入口 `public/s3.php` / `start-s3.bat|start-s3.sh` 监听专用端口）：AWS SigV4（Authorization 头 + 预签名 URL）与 SigV2 头认证；`ListBuckets`、`HeadBucket`、`ListObjects` v1/v2（prefix/delimiter/marker/continuation-token/分页）、`HEAD/GET/PUT/DELETE` 对象（Range/206、Content-Disposition、Content-MD5 校验）、`CopyObject`、`DeleteMulti`、分片上传（Create/UploadPart/UploadPartCopy/Complete/Abort/ListParts/ListMultipartUploads，临时目录 `temp/s3-multipart-*`，`multipart_ttl` 过期清理）、`CreateBucket`/`DeleteBucket`（更新 `s3_buckets`，新建桶可用 `?path=` 或 `x-openlist-bucket-path` 指定 VFS 目录，默认 `/<bucket>`；非空桶删除返回 409）、流式 SigV4 `STREAMING-AWS4-HMAC-SHA256-PAYLOAD`（逐块校验 chunk-signature 后解码 aws-chunked 请求体）、`STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER`（校验 `AWS4-HMAC-SHA256-TRAILER` trailer 签名）、`STREAMING-UNSIGNED-PAYLOAD-TRAILER`（无签名 trailer 解码）；**版本控制（PHP 扩展）**：`GET/PUT /bucket?versioning`（Enabled/Suspended 存于 `s3_versioning`）、启用后 PUT/CompleteMultipartUpload 返回 `x-amz-version-id` 并归档旧版本到 `data/s3_versions/`，`GET/HEAD ?versionId=`、`DELETE ?versionId=`、`GET /bucket?versions`（含 DeleteMarker）、无 versionId DELETE 生成删除标记并在当前路径返回 404，Suspended 覆盖 `null` 版本并保留历史；bucket 通过设置项 `s3_buckets`（`[{"name":"bucket","path":"/local"}]`）映射到虚拟文件系统路径，凭据来自 `s3_access_key_id` / `s3_secret_access_key`（两者都为空时允许匿名访问，与原版一致） |
| MCP 服务端 | `/mcp`（Streamable HTTP，需 `config.json` 的 `"mcp":{"enable":true}` 或 `OPENLIST_MCP_ENABLE=true`）：仅管理员（OpenList JWT 或管理员 token）；校验 Origin、`Accept`、1 MiB 请求体限制；JSON-RPC 2.0 方法 `initialize`（协议版本 `2025-11-25`/`2025-06-18`，返回 `MCP-Session-Id`）、`ping`、`notifications/initialized`（202）、`tools/list`、`tools/call`；会话持久化在 `data/mcp_sessions.json`（30 分钟 TTL、全局 128/每用户 16 上限、LRU 淘汰，`DELETE /mcp` 删除会话）；工具：`openlist.fs.list`、`openlist.fs.get`、`openlist.fs.link`（复用用户权限/meta 密码/隐藏规则/签名 URL/相关视频），返回标准 MCP `content` + `structuredContent`；`initialize` 同时声明 `resources`/`prompts` 能力并提供 `resources/list`、`resources/templates/list`、`resources/read`、`prompts/list`、`prompts/get`（当前为空列表/找不到）；当 `Accept` 仅包含 `text/event-stream` 时返回单条 `event: message\ndata: <json>` SSE 响应，其余按 Go 原版返回 JSON |
| 独立协议服务 | 纯 PHP CLI 长驻服务（与主实例共用 `OPENLIST_DATA`，手动/进程管理器启动）：`bin/ftp_server.php`（明文 FTP：USER/PASS、PASV/EPSV/PORT、LIST/NLST/MLSD、SIZE/MDTM、RETR/REST、STOR/APPE、MKD/RMD/DELE/RNFR/RNTO；bit10 登录读、bit11 写/manage + Policy 检查；无 FTPS；Linux/Unix 检测到 `pcntl` 时每连接 `fork` 子进程并发，Windows 等无 `pcntl` 环境顺序处理）；`bin/sftp_server.php`（纯 PHP SSH2/SFTP v3：DH group14-sha256/sha1、aes128-ctr、hmac-sha2-256/sha1、RSA host key 持久化 `data/sftp_host_key.pem`、密码/已存 ssh-rsa 公钥/guest none 认证、SFTP v3 读写/目录/重命名/statvfs；同样有 `pcntl` 时 `fork` 并发，否则顺序处理）；`bin/emby_ws_server.php`（Emby `/@emby/embywebsocket`、`/@mediabrowser/embywebsocket` WebSocket 网关：完整 RFC6455 握手/帧解析、默认 30s `{"MessageType":"KeepAlive"}`（`--keepalive` 可调）、Ping/Pong/Close、多客户端并发、4KB 消息/90s 读取超时限制；需反向代理把 WebSocket 路径转到该端口） |
| 下载 | `/d/{path}`、`/p/{path}`（签名校验、Range / 206、HEAD、本地流式输出、远程远程代理并转发 Range）、`/sd/{shareId}/{path}`（分享下载，支持密码、次数限制） |
| 分享 | `share/list|get|create|update|delete|enable|disable`，以及 `fs/list|get` 的 `/@s/{sid}/...` 公开访问路径、目录分享、密码分享、过期与最大访问次数 |
| 元信息与权限 | `admin/meta/*`：路径密码、隐藏规则（正则）、readme/header、按用户/用户组读写限制、`write` / `w_sub` 内容写入绕过 |
| 管理后台 | `admin/storage/*`（增删改查、启停、load_all）、`admin/user/*`、`admin/driver/list|names|info`、`admin/setting/list|get|save|default|delete|reset_token` |
| 媒体库 | 轻量媒体库（附加 SQLite 表 `*_media_scan_paths` / `*_media_items` / `*_media_user_data`）：后台 `/api/admin/media/config/list|save`、`scan_paths` 增删改查/清空、`scan/start`（同步递归扫描虚拟文件系统，按 video/music/image/book 扩展名过滤并清理不存在项）、`scan/progress`、`items` 列表/修改隐藏与标题/删除/清空；公开 `/api/fs/media/list`、`item/{id}`、`folders`、`scan_paths`、`stream_url`（生成带签名的 `/p/...` 播放地址）、`progress`、`userdata`、`favorite`、`favorites`、`resume`（需 `media_enabled=true`）；**Emby 兼容接口** `/@emby` 与 `/@mediabrowser`（System/Info/Public、Users/AuthenticateByName 签发 OpenList JWT、Users、Items、item 详情、PlaybackInfo 返回签名 DirectStreamUrl、Videos/Audio stream 302 到签名 `/p`、userdata/playingitems/playeditems、Resume、FavoriteItems、`Users/{uid}/Items/{id}`、System/Info、Users/{uid}/Views、Items/Latest）；**OpenSubsonic/Subsonic 兼容接口** `/@rest`（ping、getMusicFolders、getArtists/getIndexes、getAlbumList2/getAlbumList、getAlbum、getSong、getMusicDirectory、getRandomSongs、search3/search2、stream 302、scrobble、star/unstar、getStarred2、getScanStatus/startScan、getUser、getOpenSubsonicExtensions；支持 JSON 与 XML，认证支持 `u+p` 明文/`enc:` 与 `apiKey`）；**STRM 生成**：`POST /api/admin/media/strm/generate`（按 media_type / scan_path_id 生成带签名播放 URL 的 `.strm`，支持 `media_strm_same_dir` 与媒体同目录或输出到 `media_strm_path` 并镜像目录结构、`media_strm_overwrite`、`media_strm_template` 中 `{{url}}`/`$url` 占位替换、`media_strm_on_scan` 自动扫描后生成），公开 `GET /api/fs/media/strm?id=` 返回条目 STRM 内容；**音乐 ID3v2.3/2.4 标签刮削**：无 NFO 的音乐条目读取 `TIT2`/`TPE1`/`TALB` 写入标题/歌手/专辑（Subsonic 歌曲/专辑接口优先使用这些标签）；`POST /api/admin/media/scrape/start` 读取媒体同目录同名 `.nfo`（`title`/`plot`/`outline`/`year`/`rating`）更新标题/简介/年份/评分，`GET /api/admin/media/scrape/stats` 返回统计，`POST /api/admin/media/clear_scrape` 清除刮削信息；`POST /api/admin/media/delete_invalid` 清理底层文件已不存在的条目；`GET /api/admin/media/export` 导出扫描路径与条目 JSON，`POST /api/admin/media/import` 从导出 JSON 恢复（保留 ID，事务替换）；**TMDB 在线刮削（仅视频/电影）**：配置 `media_tmdb_key`（可选 `media_tmdb_api_url`、`media_scrape_language`）后，无 NFO 的视频条目调用 `/3/search/movie` 取首条结果写入标题/简介/年份/评分/海报 URL；**书籍在线刮削**：配置 `media_book_source`（`douban`/`google`/`openlibrary`）后，无 NFO/ID3 的书籍条目抓取标题/简介/年份/评分/封面/作者（Douban 抓搜索页首条 subject 后解析页面，Google Books 用 `media_google_books_key`，Open Library 无需 key；`media_book_api_url` 可覆盖服务地址）；**媒体扩展**：公开 `/api/fs/media/albums|artists|album`（按 album + album_artist 聚合）、`/exif`（纯 PHP EXIF 摘要）、`/annotations` GET/POST（增量 upsert/delete，上限 500 条/8MB）；后台 `/api/admin/media/albums|album/items|album/update`（批量改专辑/封面/年份/流派/简介）、`items/cover`（multipart 上传 jpg/png/gif/webp，8MB 上限，返回 `thumb:/...`，支持 deferred/discard 与旧封面清理）、`export?format=zip` / `import`（zip 内含 media_export.json + covers，保留 ID/扩展字段与封面恢复，也兼容旧 JSON）；封面代理 `/api/public/media/proxy`（TMDB/豆瓣/Discogs 域名白名单 + 可选额外主机/网关，重定向逐跳校验、魔数嗅探、安全响应头）与本地缩略图 `/api/public/media/thumb`；**媒体应用密钥** `/api/me/appkey/*` 与 `/api/admin/media/appkey/*`（`olmp_` + AES-256-GCM 加密存储，兼容 Go 密钥格式，可作为 Subsonic apiKey / Emby api_key 或 Subsonic t+s 令牌校验）；**SSH 公钥**接口；**Subsonic 扩展**：`getCoverArt`、`getGenres`、`getSongsByGenre`、`getArtist`、`getArtistInfo2`、`getAlbumInfo2`、`getLyrics`（读取同目录 `.lrc`）、`getLyricsList`、`setRating`、`getPlaylists/createPlaylist/updatePlaylist/getPlaylist/deletePlaylist`、`getUsers/getUser`、`t+s`/`enc:` 认证；**Emby 扩展**：`Items/{id}/Images/Primary` 等图片路由、`ImageTags`、`PlayedItems` POST/DELETE；`/@emby/embywebsocket` 提供 RFC6455 握手（101 + Sec-WebSocket-Accept，缺少 Upgrade 返回 426）；完整持久帧/KeepAlive 循环由独立网关 `bin/emby_ws_server.php` 提供（见「独立协议服务」）；Emby/Subsonic 仍为常用兼容子集 |
| 在线转码 | 按原版 `internal/transcode` + `server/handles/transcode.go` 移植：`POST /api/transcode/play`（兼 `/api/fs/transcode`）按 `transcode_enabled`、大小 (`transcode_min_size_gb`)、后缀、编码、码率判定并 ffprobe 探测时长/编码信息，返回 `master_url`；按用户配额（3 活跃任务）复用未结束任务；输出格式支持 **HLS**（`/tc/{job}/{token}/master.m3u8`、`/{profile}/playlist.m3u8`、`/{profile}/seg-N.ts`，支持缺失切片短暂等待）、**MP4**（`/tc/{job}/{token}/video.mp4`）与 **DASH**（`/{profile}/manifest.mpd` + `*.m4s`）；播放 token 与 callback token 分离；远程 Worker 协议 `/api/transcode/worker/register|heartbeat|claim|segment|file|job/finish`（共享密钥鉴权、回调 token Bearer、profile/seq/name 校验、长轮询 claim、心跳取消列表），管理端 `/api/admin/transcode/workers|jobs|cancel`；状态持久化在 `data/transcode/state.json`，切片缓存 `data/transcode/cache`，带空闲任务回收与 2 小时后历史/缓存清理；内置本地 Worker `bin/transcode_worker.php`（`local`/`hybrid` 模式在播放请求后自动拉起一次，HLS 边转边上传切片，MP4/DASH 上传文件，也支持手动 `--url= --data= --once`）；**HLS 多 chunk 并发与预取**：按 `transcode_chunk_duration_sec`（默认 60s，按 segment_duration 对齐）切分 chunk，`transcode_max_chunk_concurrency` 控制并发 ffmpeg 进程上限，`transcode_chunk_prefetch`（默认 true）在 chunk ≥75% 就绪或空闲槽位时预启动后续 chunk，`transcode_chunk_idle_sec` 回收空闲进程但保留已产切片；`tcSegment` 请求缺失切片时向 `data/transcode/cache/<job>/<profile>/request.json` 写入 seek hint，worker 轮询该文件并优先启动目标 chunk（超并发时 LRU 淘汰最久未访问的运行中 chunk）；所有 chunk 完成后上传余下切片并标记最后一个切片 final；时长未知/单 chunk/MP4/DASH 仍走原路径 |
| Torrent / 种子 | 按 `pkg/torrent` + `server/handles/torrent.go` 移植：纯 PHP bencode；`/api/fs/torrent/parse`、`upload_parse`（multipart）、`generate`（单文件生成 `.torrent`，`with_cas` 注入 `x-cas`）、`rapid_upload`（无驱动支持时返回 400）；统一 seed API：`/api/fs/seed/parse|upload_parse|generate|convert|diagnose|capabilities|update|update_channels|quick_save|rapid_upload|offline_download`；支持 OpenList OSS JSON、标准 torrent（`x-openlist` 扩展）与 CAS base64 JSON 三种容器的解析/生成/互转，整文件与分片 MD5/SHA1/SHA256、CAS `sliceMd5`、`global_pieces`、hash matrix、selected_files、`compute_missing`（从 VFS 重新哈希）、comment/trackers/channels/file_comments/remove_files/recalculate 更新、输出到 VFS；`seed/generate` 支持后台异步任务（`seed_generate`，大文件或 `async=true`，需 `output_path`）以及 `seed_save` 任务处理；`quick_save` 支持 `transit_path` 中转后转存、`update_channel` 更新成功频道与 missing_channels、仅允许 `seed_site_url` 同源 `http(s)` 公开 source 下载（SSRF 防护）；**驱动秒传**：`189CloudPC`/`189CloudTV`/`AliyundriveOpen`/`BaiduNetdisk`/`QuarkOpen`/`115 Cloud`/`115 Open`/`123Pan`/`123 Open`/`PikPak`/`Thunder`/`ThunderX`/`ThunderBrowser` 实现 `rapidUploadByHashes`（md5/sha1/gcid，189pc 支持分片 MD5/CAS 摘要），`quick_save` 与 `seed/rapid_upload`/`torrent/rapid_upload` 优先调用驱动秒传（需要 proof_code 的 Aliyun/Quark 在可用时先取同源 source 作为内容），失败再回退到原中转/下载；`seed/capabilities` 返回 `driver_supports.cas_rapid/rapid_hash_algos/rapid_uses_pieces`；种子容器自身（.cas/.torrent）不参与秒传 |
| 公共接口 | `/ping`、`/robots.txt`、`/manifest.json`、`/favicon.ico`、`api/public/settings`、`init_status`、`init/setup`、`offline_download_tools`（按配置返回 Simple HTTP 及已启用的 aria2/qBittorrent/Transmission）、`archive_extensions`（`["zip","tar","tar.gz","tgz"]`）、`media_status`（随 `media_enabled` / `media_emby_enabled` / `media_subsonic_enabled` 返回）、`plugins`（空列表）等 |
| 前端 | 官方 OpenList-Frontend v4.2.10 构建产物；`index.html` 按 OpenList 的规则注入站点标题、图标、主色、`base_path`、自定义 head/body |
| 驱动（基础 13 个） | **Local**（完整读写、回收站、隐藏文件、磁盘用量）、**Alias**（多路径 key 映射 + 冲突策略：读 `first/random/all`；写/上传 `disabled/first/deterministic/deterministic_or_all/all/all_strict`，上传另支持 `random/quota/quota_strict`；`file_consistency_check`/下载并发等高级项仍未生效）、**WebDav**（客户端存储：PROPFIND 列表、GET 代理由 Basic Auth、MKCOL、PUT、DELETE、MOVE、COPY，支持 Range 透传）、**AList V3**（按原版 `drivers/alist_v3` 移植：通过远端 `/api` 挂载 AList V3 / OpenList（Go 版与 PHP 版均可）；自动登录、令牌重试、meta_password、透传 IP/UA、上传/复制/移动/重命名/删除/建目录；`forward_archive_requests` 暂仅保存）、**S3**（按原版 `drivers/s3` 移植：纯 curl + 自实现 AWS SigV4，支持 path-style/虚拟主机风格、ListObjects v1/v2、预签名下载链接、`custom_host`/`remove_bucket`/`add_filename_to_disposition`、session_token、目录占位 `.openlist`、CopyObject 实现文件/目录复制/移动/重命名、递归删除；大于 5GB 分片复制/上传与 Doge 临时凭证暂未实现）、**YandexDisk**（按原版 `drivers/yandex_disk` 移植：Yandex Disk REST API，在线 API / 本地 OAuth 刷新 refresh_token、遇到 UnauthorizedError 自动刷新并重试、分页列目录、排序、下载/上传链接、建目录/移动/重命名/复制/递归删除、`root_folder_path`；轮换后的 token 仅保存在当前存储实例内存中，未写回驱动存储表）、**Onedrive**（按原版 `drivers/onedrive` 移植：Microsoft Graph / OneDrive & SharePoint，在线 API / 本地 OAuth v2 刷新 refresh_token、InvalidAuthenticationToken 自动刷新重试、分页列目录、downloadUrl + custom_host、mkdir/move/rename/copy/delete、小文件 `/content` 上传 + 大于 4MB 的 `createUploadSession` 分块上传（chunk_size MB）、磁盘配额 details；轮换后的 token 同样仅保存在内存，支持 `directUploadTools`/`directUploadInfo` 直传会话）、**Cloudreve**（按原版 `drivers/cloudreve` 移植 Cloudreve V3 `/api/v3`：Cookie 会话登录与 401 自动重新登录、目录列表、缩略图与文件夹大小（`enable_thumb_and_folder_size`）、下载链接、建目录/移动/重命名/复制/删除、空文件创建、上传会话及 local/remote/onedrive/s3 四种上传策略（自动测试覆盖 local 分片）、存储用量 details；登录验证码（需外部 OCR）不支持）、**123 Open**（按原版 `drivers/123_open` 移植 123 云盘开放平台 API：在线 API / 开发者 ClientID+Secret 刷新 token、接口返回 401 时强制刷新并重试、`root_folder_id` 路径解析、分页列表、下载/直链（`DirectLink` 及 `auth_key` MD5 签名）、建目录/移动/重命名/秒传复制/回收站删除、SHA1/MD5 秒传 + 分片上传（multipart slice）+ upload_complete 轮询、配额 details；下载链接缓存与 token 持久化未实现）、**GoogleDrive**（按原版 `drivers/google_drive` 移植 Google Drive API v3：在线 API / 本地 OAuth v4 刷新 refresh_token、401 自动刷新重试、`root_folder_id` 路径解析、分页 files.list、快捷方式目标哈希补全、下载（Authorization 头代理）、mkdir/move/rename/delete、可恢复上传会话（小于 `chunk_size` MB 单次 PUT，否则 Content-Range 分块 308/200）、配额 details；复制与原版一致不支持，Service Account JSON 文件模式未实现，token 仅保存在内存）、**115 Open**（按原版 `drivers/115_open` 及 115-sdk-go v0.2.6 移植：纯 PHP BER/HTTP 客户端，无第三方 SDK 依赖；refresh_token 刷新与 code 99/401* 自动刷新重试、`root_folder_id` 路径解析、分页列表、User-Agent 透传下载链接、建目录/移动/重命名/复制/删除、SHA1+前 128KB 秒传与双向 `sign_check`（status 6/7/8）、Aliyun OSS 单次 PUT 上传（SigV1 + x-oss-callback/callback-var 头）、配额 details；token 轮换仅存内存，未实现 >5GB OSS 分片上传/断点续传、限速令牌桶为简单 sleep 节流；已接入云盘离线下载工具与秒传哈希接口）、**UrlTree**（按原版 `drivers/url_tree` 移植：从 `url_structure` 文本构建虚拟 URL 树，支持 `[FileName:][FileSize:][Modified:]Url`、嵌套文件夹、省略文件名取 URL 末段、可选 `head_size` HEAD 探测、`writable` 建目录/复制/移动/重命名/删除/put URL 节点；PHP 版 writable 修改仅在当前实例内存中生效，不持久化回 storage；`only_indices` 等配置仅元数据）、**OpenList**（按原版 `drivers/openlist` 移植：挂载远端 OpenList 实例的 `/api`，复用 AList V3 HTTP 协议实现，provider 为 `OpenList`；`pass_refresh_flag_to_upsteam` 仅保存未透传） |
| 驱动（新增 75 个，共 88 个） | 按 Go 原版 v4.2.10 `drivers/*` 全部移植并由 `DriverRegistry` 注册，驱动元数据由 Go 结构体标签抽取到 `src/Driver/DriverMeta.php`（`/api/admin/driver/names` 返回 88 个、`driver/list` 返回完整 common/additional/config）。**虚拟/协议/加密**：**Virtual**（随机文件/目录 + 生成流下载）、**Template**（骨架）、**Crypt**（rclone 兼容：scrypt、XSalsa20-Poly1305 secretbox、EME/AES-256 文件名、base64/base32/base32768、off/standard/obfuscate、目录名加密、版本后缀、`remote_path` 依赖另一挂载）、**Chunk**（分片拼接、Range 跨片、hash sidecar、`remote_path`）、**Strm**（媒体映射 `.strm`、字幕透传、可选本地 `.strm` 写入）、**FTP**（纯 PHP 原始 FTP 客户端：EPSV/PASV、MLSD/LIST、REST 范围、STOR/CRUD；无 FTPS）、**SFTP**（纯 PHP SSH2/SFTP v3：DH group14-sha256/sha1、aes128-ctr、hmac-sha2-256/sha1、密码/私钥认证、Range 流；需 bcmath）、**SMB**（纯 PHP SMB 2.0.2/2.1 + NTLMv2 客户端：列表/读写/流/CRUD/statfs；无 SMB3 加密）、**IPFS API**、**USS**（又拍云 REST v3）；**网盘/对象存储/分享**：**139Yun**、**115 Cloud**、**115 Share**、**123Pan**、**123PanShare**、**123PanLink**、**189Cloud**、**189CloudTV**、**189CloudPC**、**AliyundriveOpen**、**Aliyundrive**、**AliyundriveShare**、**AliDoc**、**BaiduNetdisk**、**BaiduPhoto**、**CtFile**、**Quark**、**QuarkOpen**、**QuarkTV**、**ChaoXingGroupDrive**、**GuangYaPan**、**Lanzou**、**ILanZou**、**Thunder**、**ThunderBrowser**、**ThunderX**、**Doubao**、**DoubaoNew**、**DoubaoShare**、**WoPan**、**WeiYun**、**WPS**、**MoPan**、**NeteaseMusic**、**LenovoNasShare**、**PikPak**、**PikPakShare**、**Cloudreve V4**、**HalalCloud**、**HalalCloudOpen**、**cloudflare_imgbed**、**Bunny Storage**、**Azure Blob Storage**、**FebBox**、**Terabox**、**OpenListShare**、**ProtonDrive**、**Dropbox**、**Mega_nz**、**GooglePhoto**、**Teldrive**、**Teambition**、**Degoo**、**OnedriveAPP**、**Onedrive Sharelink**；**开发者/媒体/索引**：**GitHub API**（contents/git-data/commit/可选 OpenPGP 签名）、**GitHub Releases**、**CNB Releases**、**MediaFire**、**Emby**（服务端客户端）、**KodBox**、**MediaTrack**、**Misskey**、**Seafile**、**AutoIndex**（HTML 目录索引解析）。下载 `link` 新增 `kind=stream` 生成流（供 Virtual/Chunk/Crypt 等依赖 `Fs` 的驱动使用）。**驱动能力接口**：13 个驱动实现 `rapidHashAlgos/rapidHashNeedsPieces/rapidUploadByHashes` 秒传（见 Torrent/种子）；9 个驱动实现 `offlineTools/offlineDownload/offlineDownloadStatus` 云盘离线下载（见离线下载）；S3、Onedrive、OnedriveAPP、OnedriveSharelink 实现 `directUploadTools/directUploadInfo`（`getDirectUploadInfo` 返回预签名 PUT 或上传会话，Local 等返回 null） |
| 缓存与限速 | 目录缓存（对 `no_cache=false` 的驱动生效，如 WebDav）：按 `cache_expiration`（分钟）与 `custom_cache_policies`（`pattern:minutes`，支持 `*`/`**`/`?`）缓存到 `data/cache/dir_*.json`；写操作自动清除对应存储缓存；`fs/list` 带 `refresh=true` 跳过缓存。链接缓存：设置 `link_cache_ttl`（秒，默认 0 关闭）后 `Fs::rawLink` 缓存非 Local 的链接与对象元数据到 `data/cache/links/`，写操作按存储 ID 失效；下载限速 `stream_max_client_download_speed`（字节/秒，-1 关闭）对本地/远程流式响应按块节流；`max_connections` 用 `data/locks/conn-*.lock` 限制并发下载连接（超限 503）；`stream_max_client_upload_speed` 对分片上传 chunk、`fs/put` 与 `fs/form` 流式上传逐块节流；刮削器自动生成缩略图仍未实现（支持上传自定义封面 + 本地缩略图访问） |

### 数据层兼容性

`data.db` 使用与 OpenList v4.2.10 相同的表：

- `x_users`、`x_storages`、`x_setting_items`、`x_meta`、`x_sharing_dbs`

并且已经实际验证：

- PHP 版直接打开 **Go OpenList 生成的数据目录**：管理员账号密码、JWT、设置项、存储、元信息、分享均可正常使用；
- **Go OpenList v4.2.10 二进制直接打开 PHP 版生成的数据目录**：能正常启动、登录、加载 Local/Alias 存储并列出文件；
- 同一路径、同一 `token` 设置下，PHP 计算的下载签名与 Go 逐字节一致；
- PHP 接受 Go 登录接口签发的 JWT 并正常鉴权（注意：Go 版只信任自己进程内签发过的 token，所以反向场景下 Go 会报 `token is invalidated`，这是 Go 版的进程内白名单行为，不是签名格式问题）。

**复用现有 OpenList 数据目录：**

```bash
OPENLIST_DATA=/path/to/existing-openlist-data php -S 0.0.0.0:5244 -t public public/index.php
```

注意事项：

- 首次启动时 PHP 版会在数据目录生成 `config.json`、`data.db`、`temp/`。生成的 `config.json` 中 `database.db_file` 和 `temp_dir` 写为**绝对路径**（与 Go 版在绝对 `--data` 下的行为一致），这也是 Go 版能直接打开该目录的原因；
- 不要把 Go 版和 PHP 版**同时**运行并写入同一个 `data.db`（SQLite 写并发问题，且两边缓存/状态不同步）；
- 若只想读取 Go 版数据，直接指向其数据目录即可，PHP 版不会改动已有的用户、存储、设置和元信息（只会补齐缺失的默认设置项）。

---

## 环境要求

- PHP **8.1+**（在 PHP 8.4.29 NTS / Windows 上测试通过）
- 必需扩展：`pdo`、`pdo_sqlite`、`json`
- 推荐扩展：`curl`（HTTP 驱动、远程文件代理、S3 驱动）、`openssl`（HTTPS 代理/加密驱动）、`bcmath`（SFTP DH 密钥交换、Mega/ProtonDrive/GitHub GPG 等大数运算）、`fileinfo`、`zip`（zip 压缩包预览/解压；tar/tar.gz 用内置 PharData，不依赖 ext-zip）
- 可选扩展：`mbstring`（无则自动回退到单字节函数）

Windows 下在 `php.ini` 中打开：

```ini
extension=pdo_sqlite
extension=sqlite3
extension=curl
extension=openssl
extension=fileinfo
extension=mbstring
extension=zip
```

---

## 快速开始

```bash
# 1. 进入项目目录（public/dist 已包含官方前端）
cd openlist-php

# 2. 启动 PHP 内置服务器
php -S 0.0.0.0:5244 -t public public/index.php

# 或者 Windows 双击 / 执行 start.bat
# 或者 Unix: ./start.sh 5244 0.0.0.0
```

打开 `http://127.0.0.1:5244`：

1. 首次启动自动创建管理员：用户名 `admin`，密码取环境变量 `OPENLIST_ADMIN_PASSWORD`；未设置时默认密码为 `admin`（**请立即在后台修改，或启动前设置环境变量**）。
2. 游客账号 `guest` 默认被禁用（与 OpenList 一致）。需要匿名浏览/公开分享时，在「用户」中编辑 `guest` 取消禁用。
3. 进入「存储」→「添加」→ 选择 `Local`，挂载路径如 `/local`，`root_folder_path` 填本机目录（例如 `D:/data` 或 `/srv/data`）即可浏览/上传/下载。

### 独立协议服务（CLI 常驻进程）

FTP/SFTP/Emby WebSocket 需要长连接或独立端口，作为与主实例共用 `OPENLIST_DATA` 的 CLI 进程启动（可交给 systemd/supervisor/计划任务）：

```bash
# 独立 S3 端口（主实例 s3.port 设为同一端口，见上文；也可用 start-s3.bat / start-s3.sh）
php -S 0.0.0.0:5246 -t public public/s3.php

# FTP 服务端（明文 FTP；用户需要权限位 bit10 才能登录、bit11 才能写入/管理）
php bin/ftp_server.php --data=/path/to/data --listen=0.0.0.0:2121 [--public-host=your.host]

# SFTP 服务端（SSH2/SFTP v3；密码或已上传的 SSH 公钥，权限位同上）
php bin/sftp_server.php --data=/path/to/data --listen=0.0.0.0:2222 [--host-key=/path/key.pem]

# Emby WebSocket 网关（把 /@emby/embywebsocket 与 /@mediabrowser/embywebsocket 代理到此端口）
php bin/emby_ws_server.php --data=/path/to/data --listen=127.0.0.1:8097 [--keepalive=30]
```

### 环境变量

| 变量 | 说明 |
| --- | --- |
| `OPENLIST_DATA` | 数据目录，默认 `<项目>/data` |
| `OPENLIST_ADMIN_PASSWORD` | 首次创建管理员时使用的密码（仅当数据库中还没有管理员） |
| `OPENLIST_BASE_PATH` | 反向代理子路径，例如 `/openlist`；未设置时从 `config.json` 的 `site_url` 路径部分推导 |
| `OPENLIST_S3_ENABLE` | 覆盖 `config.json` 的 `s3.enable`（`true`/`false`） |
| `OPENLIST_S3_PORT` | 覆盖 `s3.port`；设为 `-1` 表示挂载到单端口 `/s3`，正数表示使用 `public/s3.php` 独立入口监听该端口 |
| `OPENLIST_S3_MULTIPART_TTL` | 覆盖 `s3.multipart_ttl`（如 `24h`、`30m`） |
| `OPENLIST_MCP_ENABLE` | 覆盖 `config.json` 的 `mcp.enable`（`true`/`false`），启用 `/mcp` MCP 服务端 |

### 生产部署

**nginx + PHP-FPM：**

```nginx
server {
    listen 80;
    server_name example.com;

    root /var/www/openlist-php/public;
    index index.php;

    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    client_max_body_size 2048m;
    proxy_read_timeout 600s;
}
```

> 静态资源（`assets/`、`images/`、`static/`、`streamer/`）也由 PHP 入口输出（带长缓存头）。若追求静态文件性能，可在 nginx 中直接为 `/assets/` 等配置 `alias` 指向 `public/dist`，不影响 API。

**Apache：** 将 DocumentRoot 指向 `public/`，启用 `mod_rewrite` 且 `AllowOverride All`（`public/.htaccess` 已写好，包含 Authorization 头透传）。

**子路径部署：** 在 `config.json` 设置 `"site_url": "https://example.com/openlist"`，或在启动环境设置 `OPENLIST_BASE_PATH=/openlist`。

**php.ini 建议：** `memory_limit=512M`、`post_max_size` / `upload_max_filesize` 按需调大、`max_execution_time=0`（大文件代理/上传）。`fs/put` 和 `fs/form` 是流式/临时文件处理，不受 `upload_max_filesize` 限制，但需要可写的 `temp_dir` 和足够磁盘空间。

---

## 配置说明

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

## 测试

```bash
# 1) 单元测试（无需服务器）
php tests/unit.php

# 2) 启动一个全新的测试实例（使用独立数据目录）
#    Windows PowerShell:
$env:OPENLIST_DATA="$env:TEMP\olphp-smoke"; $env:OPENLIST_ADMIN_PASSWORD="admin123"
php -S 127.0.0.1:5245 -t public public/index.php

# 3) 端到端冒烟测试（127 项断言：认证、2FA TOTP、存储、列表、类型、分页、签名、Range/HEAD、
#    原始上传、multipart PUT、重命名、复制/移动/删除、后台任务/worker、
#    batch/regex rename、recursive move、remove empty dir、搜索、别名、分享、元信息权限等）
php tests/smoke.php http://127.0.0.1:5245 admin123

# 3.2) Alias 冲突策略测试（32 项断言：first/random/all 读，first/deterministic/all/all_strict/
#      disabled 写，deterministic/quota 上传；复用 /local 与 fixture）
php tests/alias_smoke.php http://127.0.0.1:5245 admin123

# 3.5) WebDAV 服务端 /dav 端到端测试（50 项断言，复用 /local 存储与上一步的 fixture）
php tests/webdav_server_test.php http://127.0.0.1:5245 admin123

# 3.6) 压缩包预览/解压 + SQLite FTS 搜索索引测试（40 项断言，需要 ext-zip 且先运行 smoke.php）
php tests/priority2_smoke.php http://127.0.0.1:5245 admin123

# 4) WebDav 存储驱动端到端测试（对 mock WebDAV 服务，35 项断言；复制/移动走后台任务、
#    包含目录缓存 refresh=false/true 的验证）
$env:MOCK_WEBDAV_ROOT="$env:TEMP\davroot"
php -S 127.0.0.1:5248 tests/mock_webdav.php
php tests/webdav_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5248/dav davuser davpass "$env:TEMP\openlist-php-fixture"
# 5) AList V3 / OpenList 存储驱动测试（25 项断言：需再启动一个 5246 端口的实例作为远端，
#    使用独立数据目录；测试会通过 HTTP API 挂载它并验证 AList V3 与 OpenList 驱动的读写/复制/移动/重命名/删除）
$env:OPENLIST_DATA="$env:TEMP\olphp-smoke-b"; $env:OPENLIST_ADMIN_PASSWORD="admin123"
php -S 127.0.0.1:5246 -t public public/index.php
php tests/alist_v3_smoke.php http://127.0.0.1:5245 http://127.0.0.1:5246 admin123

# 6) S3 存储驱动测试（48 项断言：对 mock S3 服务验证 SigV4、ListObjects v1/v2、
#    预签名下载、上传/建目录/重命名/复制/移动/删除、root_folder_path、custom_host、错误密钥）
$env:MOCK_S3_STATE="$env:TEMP\mock-s3-state"
php -S 127.0.0.1:5249 tests/mock_s3.php
php tests/priority2_s3_smoke.php http://127.0.0.1:5245 admin123

# 7) 内置 S3 服务端 /s3 测试（55 项断言：需以 OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=-1 启动实例，
#    或使用独立数据目录；测试自动创建 /s3data bucket 映射，验证 SigV4/预签名、ListObjects v1/v2、
#    对象读写、Range/416、CopyObject、DeleteMulti、分片上传/UploadPartCopy/Abort、流式 SigV4 aws-chunked、CreateBucket/DeleteBucket、S3Driver 互通）
$env:OPENLIST_S3_ENABLE="true"; $env:OPENLIST_S3_PORT="-1"
php tests/s3_server_smoke.php http://127.0.0.1:5245 admin123

# 8) YandexDisk 云盘驱动测试（32 项断言：对 mock Yandex API 验证在线刷新 token、401 自动刷新重试、
#    分页列出、上传/下载、建目录、复制/移动/重命名/递归删除、root_folder_path 与错误场景）
$env:MOCK_YANDEX_STATE="$env:TEMP\mock-yandex-state"
php -S 127.0.0.1:5250 tests/mock_yandex.php
php tests/yandex_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5250

# 9) Onedrive 云盘驱动测试（37 项断言：对 mock Graph API 验证在线刷新 token、401 自动刷新重试、
#    小文件上传 + 元数据、>4MB 分块上传会话、下载、目录/文件复制/移动/重命名/递归删除、
#    custom_host、root_folder_path、配额 details 与错误场景）
$env:MOCK_ONEDRIVE_STATE="$env:TEMP\mock-onedrive-state"
php -S 127.0.0.1:5251 tests/mock_onedrive.php
php tests/onedrive_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5251

# 10) Cloudreve V3 驱动测试（34 项断言：对 mock Cloudreve 验证 Cookie 过期 401 自动重登录、
#     local 策略分片上传、零字节文件创建、下载、目录/文件复制/移动/重命名/递归删除、
#     缩略图与文件夹大小、root_folder_path、用量 details 与错误场景）
$env:MOCK_CLOUDREVE_STATE="$env:TEMP\mock-cloudreve-state"
php -S 127.0.0.1:5252 tests/mock_cloudreve.php
php tests/cloudreve_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5252

# 11) 123 Open 云盘驱动测试（33 项断言：对 mock 123 API 验证在线刷新 token、API 401 强制刷新重试、
#     root_folder_id 路径解析、分片上传/SHA1+MD5 秒传复制、下载/直链 auth_key 签名、
#     目录/文件移动重命名回收站删除、配额 details 与错误场景）
$env:MOCK_123OPEN_STATE="$env:TEMP\mock-123open-state"
php -S 127.0.0.1:5253 tests/mock_123open.php
php tests/open123_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5253

# 12) GoogleDrive 云盘驱动测试（28 项断言：对 mock Drive v3 验证在线刷新 token、401 自动刷新重试、
#     小文件单次 PUT 与 >=chunk_size 的 Content-Range 分块上传（308/200）、下载代理、
#     建目录/移动/重命名/递归删除、root_folder_id、配额 details 与错误场景）
$env:MOCK_GDRIVE_STATE="$env:TEMP\mock-gdrive-state"
php -S 127.0.0.1:5254 tests/mock_gdrive.php
php tests/google_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5254

# 13) 离线下载（Simple HTTP 内置工具）测试（14 项断言：需启动一个静态 HTTP 源服务器，
#     测试会向该目录写入源文件；验证任务创建/下载/进度/失败/权限与工具校验）
$env:OFFLINE_SRC_DIR="$env:TEMP\openlist-php-offline-src"
php -S 127.0.0.1:5255 -t "$env:TEMP\openlist-php-offline-src"
php tests/offline_download_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5255

# 14) 媒体库核心 API + STRM + 刮削测试（48 项断言：扫描路径增删改查、同步扫描 video/music、公开列表/详情/文件夹/
#     stream_url 签名播放、STRM 同目录/输出目录生成与覆盖策略、本地 .nfo/音乐 ID3v2 刮削/统计/清除、TMDB 测试单独见 18、export/import 与 delete_invalid、播放进度/收藏/继续观看/批 userdata、隐藏/删除/清空）
php tests/media_smoke.php http://127.0.0.1:5245 admin123

# 15) Emby + Subsonic 兼容接口测试（37 项断言：Emby 公开信息/登录/Items/PlaybackInfo/stream 重定向/Resume/FavoriteItems/System Info/Views/Latest，
#     Subsonic ping/音乐目录/专辑/歌曲/getRandomSongs/getMusicDirectory/stream/star/scrobble/scanStatus，JSON 与 XML 响应）
php tests/emby_subsonic_smoke.php http://127.0.0.1:5245 admin123

# 16) LDAP 登录测试（14 项断言：需启动普通/StartTLS/LDAPS 三个 mock LDAP 服务；
#     验证禁用/错误密码/Manager 绑定+搜索+用户绑定/自动注册默认目录权限/allow_ldap 拒绝、
#     StartTLS 证书校验/跳过校验、LDAPS）
php tests/mock_ldap.php 13890
php tests/mock_ldap.php 13891 starttls
php tests/mock_ldap.php 13892 ldaps
php tests/ldap_smoke.php http://127.0.0.1:5245 admin123

# 17) OIDC SSO 登录测试（16 项断言：需启动 mock OIDC 服务 php -S 127.0.0.1:5256 tests/mock_oidc.php；
#     验证禁用/Discovery 跳转/state 校验/授权码换 token/userinfo/id_token 验签与坏签名拒绝/自动注册与复用/关闭自动注册拒绝/错误场景）
php -S 127.0.0.1:5256 tests/mock_oidc.php
php tests/sso_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5256

# 21) GitHub SSO 登录测试（6 项断言：需启动 php -S 127.0.0.1:5259 tests/mock_github.php；
#     验证授权跳转、回调换 token+api/user、JWT 鉴权、错误 code 拒绝）
php -S 127.0.0.1:5259 tests/mock_github.php
php tests/github_sso_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5259

# 22) WebAuthn 测试（13 项断言：软件 ES256 认证器注册/登录/验签、challenge 一次性消费、错误签名拒绝、凭据列表/删除、禁用 403）
php tests/webauthn_smoke.php http://127.0.0.1:5245 admin123

# 23) 在线转码 + Worker 协议测试（42 项断言：开关关闭/后缀与大小阈值、任务创建/复用/配额、
#     master/playlist/segment、worker register/claim/heartbeat/segment/file/finish、MP4/DASH 输出、
#     回调 token 校验、管理端取消）
php tests/transcode_smoke.php http://127.0.0.1:5245 admin123

# 24) Torrent + 种子测试（47 项断言：需启动 php -S 127.0.0.1:5262 tests/mock_source.php；
#     单/多文件 torrent 生成解析、CAS、seed generate（oss/torrent/cas）、parse、convert、diagnose、
#     capabilities、update、quick_save 同源传输与跨源拒绝、后台 seed_generate 任务、transit_path、update_channel）
php -S 127.0.0.1:5262 tests/mock_source.php
php tests/torrent_seed_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5262

# 25) 书籍在线刮削测试（7 项断言：需启动 php -S 127.0.0.1:5261 tests/mock_book.php；
#     验证 Douban 搜索+详情页、Google Books、Open Library 与坏 key 场景）
php -S 127.0.0.1:5261 tests/mock_book.php
php tests/book_scrape_smoke.php http://127.0.0.1:5245 admin123

# 26) SSO 扩展测试（23 项断言：需启动 php -S 127.0.0.1:5260 tests/mock_sso.php；
#     Dingtalk/Feishu/Casdoor、sso_default_dir/permission、get_sso_id Cookie+proof 绑定、
#     sso_get_token、compatibility_mode 与重复绑定 409）
php -S 127.0.0.1:5260 tests/mock_sso.php
php tests/sso_extra_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5260

# 27) 媒体扩展 + 媒体应用密钥 + SSH 公钥测试（90 项断言：需启动 php -S 127.0.0.1:5262 tests/mock_source.php；
#     专辑/艺术家聚合与专辑批量更新、批注、EXIF、封面上传/缩略图/代理、媒体 AppKey 与 Subsonic apiKey/t+s/Emby api_key、
#     Subsonic 扩展接口（封面/流派/艺术家/歌词/评分/播放列表/用户）、Emby 图片与已播状态、SSH 公钥 CRUD、zip 导出导入）
php -S 127.0.0.1:5262 tests/mock_source.php
php tests/media_extra_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5262

# 28) WebAuthn 扩展测试（16 项断言：ES384/RS256/Ed25519 注册与登录、packed 自证明 attestation 通过/错误签名拒绝、packed x5c 证书链通过/错误签名拒绝、不支持格式拒绝）
php tests/webauthn_more_smoke.php http://127.0.0.1:5245 admin123

# 29) 非驱动边角补全测试（44 项断言：需启动 php -S 127.0.0.1:5263 tests/mock_clients.php；
#     分片上传 init/chunk/status/complete/abort 与直传信息、aria2/qBittorrent/Transmission 离线下载工具、
#     LinkCache/RateLimiter 单元、WebDAV PROPPATCH 持久化/LOCK 423/锁令牌 PUT/use_proxy_url、
#     Emby websocket 101 握手）
php -S 127.0.0.1:5263 tests/mock_clients.php
php tests/priority5_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5263

# 30) 驱动全量接入测试（24 项断言：在已执行 smoke 的实例上运行；验证 88 个驱动 names/list
#     与 DriverMeta 字段一致、Virtual 列表/生成流下载、Chunk 分片/Range 跨片下载、
#     Strm 媒体映射与 .strm 内容、Crypt 文件名/目录名/数据加解密）
php tests/drivers_smoke.php http://127.0.0.1:5245 admin123

# 18) TMDB 在线刮削测试（5 项断言：需启动 php -S 127.0.0.1:5257 tests/mock_tmdb.php；
#     验证无 NFO 视频匹配 TMDB 首条结果并写入标题/简介/年份/评分/海报，坏 key 不写入）
php -S 127.0.0.1:5257 tests/mock_tmdb.php
php tests/tmdb_smoke.php http://127.0.0.1:5245 admin123

# 19) 115 Open 云盘驱动测试（15 项断言：需启动 mock 115 API + OSS 服务 php -S 127.0.0.1:5258 tests/mock_115open.php；
#     验证 token 刷新与 401 重试、OSS 签名上传回调、下载链接、建目录/重命名/复制/移动/删除、root_folder_id、坏 token 拒绝）
$env:MOCK_115OPEN_STATE="$env:TEMP\mock-115open-state"
php -S 127.0.0.1:5258 tests/mock_115open.php
php tests/open115_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5258

# 20) UrlTree 驱动测试（17 项断言：文本树解析、嵌套目录、大小/时间/直链、非法结构拒绝、
#     只读权限拒绝、writable 内存模式 mkdir/复制/移动/重命名/删除/put URL 节点）
php tests/urltree_smoke.php http://127.0.0.1:5245 admin123

# 31) MCP 服务端测试（56 项断言：以 OPENLIST_MCP_ENABLE=true 启动实例；管理员鉴权/非管理员拒绝、
#     Origin/Accept/JSON-RPC 错误码、initialize 协议协商与会话复用、ping、notifications/initialized、
#     tools/list、fs.list/get/link 调用（分页/刷新/权限/meta 签名/视频 related/代理 URL/失败场景）、
#     tools/call 错误、DELETE 删除会话、SSE 单事件响应、resources/prompts 列表与能力声明；
#     未启用时返回 403 MCP server is not enabled）
$env:OPENLIST_MCP_ENABLE="true"
php tests/mcp_smoke.php http://127.0.0.1:5245 admin123

# 32) S3 独立端口入口测试（14 项断言：主实例以 OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=5248 启动，
#     另起 php -S 127.0.0.1:5248 -t public public/s3.php（同一 OPENLIST_DATA）；
#     验证主端口 /s3 拒绝、独立端口签名 ListBuckets/错误密钥/PUT/HEAD/GET/Range/嵌套写入/
#     ListObjects v2/DELETE，以及对象落盘到映射的虚拟存储路径）
$env:OPENLIST_S3_ENABLE="true"; $env:OPENLIST_S3_PORT="5248"
php -S 127.0.0.1:5245 -t public public/index.php
php -S 127.0.0.1:5248 -t public public/s3.php
php tests/s3_standalone_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5248

# 33) 上传限速测试（7 项断言：stream_max_client_upload_speed=200000 时 256KB 的 fs/put 与
#     fs/form 上传耗时 >=1.0s 且内容/大小正确，结束后恢复 -1）
php tests/transfer_throttle_smoke.php http://127.0.0.1:5245 admin123

# 34) 独立 FTP 服务端测试（81 项断言：自包含临时数据目录 + 子进程；认证/无权限拒绝、CWD/PWD、PASV/EPSV
#     LIST/MLSD/NLST、SIZE/MDTM、RETR/REST、STOR/APPE、MKD/RMD、DELE、RNFR/RNTO（含跨目录）、
#     只读用户拒绝写、guest/disabled 拒绝）
php tests/ftp_server_smoke.php

# 35) 独立 SFTP 服务端测试（42 项断言：自包含临时数据目录 + 子进程，使用现有 pure-PHP SshClient/SftpClient；
#     密码/公钥/guest none 认证、realpath/stat/readDir、分块与偏移 READ、WRITE/覆盖/追加/稀疏写、
#     mkdir/rename/remove/rmdir、只读用户/无 FTP 权限/base_path 隔离、statvfs、READLINK 不支持）
php tests/sftp_server_smoke.php

# 36) Emby WebSocket 持久网关测试（16 项断言：自包含子进程；101 握手、1s KeepAlive、Ping/Pong、
#     text/binary 丢弃、分片帧、多客户端、404/426/405/400、oversize 1009、unmasked 1002、Close 回显、
#     禁用/启用热切换、ping 路由）
php tests/emby_ws_smoke.php

# 37) S3 签名 trailer + 版本控制测试（30 项断言：需 OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=-1 实例；
#     签名 trailer 校验通过/篡改拒绝、版本控制 Enabled/Suspended、PUT 双版本与 x-amz-version-id、
#     GET/HEAD ?versionId 旧版本、?versions 列表、删除标记/按 versionId 删除、悬挂配置恢复）
php tests/s3_advanced_smoke.php http://127.0.0.1:5245 admin123

# 38) 驱动秒传能力单元测试（15 项断言：无网络；13 个驱动的 rapidHashAlgos/rapidHashNeedsPieces、
#     AbstractDriver 默认 inert、Cloud189Crypto::sliceMd5FromPieces、缺哈希/缺内容前拒绝）
php tests/seed_rapid_smoke.php

# 39) 转码 chunk 调度测试（43 项断言：单元测试 + 假 ffmpeg/ffprobe 端到端；需主实例 5245 与同数据目录
#     的第二实例 5246；tcSegment seek hint、并发 chunk 进程、全局切片编号、预取/完成统计、单 chunk 回退）
php tests/transcode_chunk_smoke.php http://127.0.0.1:5245 admin123 <dataDir> http://127.0.0.1:5246

# 40) 驱动扩展能力测试（105 项断言：无网络/轻量本地；云盘离线工具名称与 normalizeTool、驱动秒传能力、
#     directUploadTools/S3 预签名、FsController getDirectUploadInfo 本地行为）
php tests/driver_caps_smoke.php

# 41) 驱动 token 回写持久化测试（9 项断言：无服务器，临时数据目录；AbstractDriver::persistAddition
#     合并写回 refresh_token/access_token、保留无关字段、可选 status、二次刷新不丢字段、未知 id 安全 no-op）
php tests/token_persistence_smoke.php
```

> 测试断言汇总（按需启动对应 mock/双实例/S3 环境）：单元 54、smoke 127、Alias 32、WebDAV 服务端 50、WebDav 驱动 35、AList V3/OpenList 25、S3 驱动 48、S3 服务端 55、S3 高级 30、Yandex 32、OneDrive 37、Cloudreve 34、123 Open 33、GoogleDrive 28、Simple HTTP 离线 14、媒体 48、Emby/Subsonic 37、LDAP 14、OIDC 16、GitHub SSO 6、WebAuthn 13、转码 42、转码 chunk 43、Torrent/种子 47、书籍 7、SSO 扩展 23、媒体扩展 90、WebAuthn 扩展 16、边角补全 44、TMDB 5、115 Open 15、UrlTree 17、驱动全量接入 24、驱动扩展能力 105、驱动秒传单元 15、MCP 服务端 56、S3 独立端口 14、上传限速 7、FTP 服务端 81、SFTP 服务端 42、Emby WebSocket 网关 16、token 持久化 9，累计约 **1526** 项。

> S3 服务端说明：`/s3` 挂载复用与 WebDAV 相同的虚拟文件系统和存储层；bucket 是虚拟路径映射（例如 `{"name":"bucket1","path":"/local"}`），不是独立物理容器。已支持 `CreateBucket`/`DeleteBucket`（可用 `?path=` 或 `x-openlist-bucket-path` 指定 VFS 目录，非空桶删除返回 409）、流式 SigV4 `STREAMING-AWS4-HMAC-SHA256-PAYLOAD` 逐块校验并解码 aws-chunked、`STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER` 的 `AWS4-HMAC-SHA256-TRAILER` 签名校验与 `STREAMING-UNSIGNED-PAYLOAD-TRAILER` 解码。独立端口通过 `public/s3.php`（`php -S 0.0.0.0:5246 -t public public/s3.php`，或 `start-s3.bat`/`start-s3.sh`；nginx/php-fpm 将 S3 端口 server block 全部交给该文件；主实例与独立入口需共用同一 `OPENLIST_DATA`）实现。PHP 扩展实现了基础版本控制（`?versioning`、`x-amz-version-id`、删除标记、`?versions`、`?versionId=` 读写删、版本文件存 `data/s3_versions/`，设置项 `s3_versioning`）；不持久化自定义对象元数据/Content-Type，GET 按扩展名推断 MIME；单次 PUT 与 UploadPart 在内存中缓冲请求体，大文件建议客户端使用分片上传并适当调大 `memory_limit`/`post_max_size`。建议生产环境使用 HTTPS 并在反向代理/防火墙层限制访问；`s3_access_key_id` 与 `s3_secret_access_key` 都留空时会关闭鉴权（仅建议内网调试时使用）。

> 云盘驱动参考原项目：`drivers/alist_v3` 是按上游 Go 源码（meta/config/接口路径/字段名/重试逻辑）1:1 移植的 PHP 版本；`drivers/s3` 同样参考上游 `meta.go`/`driver.go`/`util.go`（字段名、路径/占位符/复制语义保持一致，签名改为纯 PHP 实现）。项目与原版同为 AGPL-3.0，后续驱动（Cloudreve、123/115 Open 等）也会基于原版代码移植并在 README 标注来源。注意上游移动/复制接口不传 `overwrite` 时，目标已存在会报错（与原版驱动行为一致）。

> 2FA 说明：`GET /api/auth/2fa/generate` 返回 `qr`（`data:image/svg+xml;base64,...`）与 `secret`；`POST /api/auth/2fa/verify` 校验 6 位验证码后写入用户 `otp_secret`；之后登录必须带 `otp_code`。内置纯 PHP 二维码编码器（byte 模式、ECC L、版本 1-10、无 GD 依赖），已用 jsQR 验证可正确解码。

> 后台任务说明：Web 进程创建任务后会用当前的 `PHP_BINARY`（以及已加载的 `-c php.ini`）拉起 `bin/worker.php --data=<数据目录>`。若运行环境禁用了 `popen`/`exec`，请用 cron / systemd timer / 计划任务定期执行 `php bin/worker.php --data=<数据目录>`。worker 之间通过 `data/worker.lock` 串行化。

WebDAV 服务端说明：挂载地址为 `http://<host>:5244/dav`，用 OpenList 账号密码做 Basic 认证。权限位 `bit 8` 允许读取、`bit 9` 允许写入/改名/删除；**默认管理员权限 `0x71FF` 不包含 bit 9**（与原版一致），需要管理员在「用户」编辑里勾选「WebDAV 管理」后才能在 `/dav` 中写入；admin token 或管理员 JWT 走 `Authorization: Bearer <token>` 时同样按权限位校验。生产环境建议通过 HTTPS 暴露 `/dav`。

`tests/smoke.php` 会自动创建/清理测试存储和测试文件；若重复运行建议保持同一个实例即可（脚本会自行清理 `/local`、`/alias`、`/aliasone` 存储和 fixture 目录）。`tests/webdav_smoke.php` 需要 mock WebDAV 的根目录为空（或重启 mock 前清空 `MOCK_WEBDAV_ROOT`）。

另外使用无头 Edge 对官方前端做过实际验证：登录页、登录后的首页（挂载目录列表）、`/local` 目录列表、`/@manage` 管理后台均能正常渲染并调用本后端。

---

## 目录结构

```
openlist-php/
├─ public/
│  ├─ index.php          # 前端控制器（所有请求入口）
│  ├─ .htaccess          # Apache 重写
│  ├─ s3.php             # 独立 S3 端口入口（全部路径交给 S3 服务端）
│  └─ dist/              # 官方 OpenList-Frontend v4.2.10 构建产物
├─ src/
│  ├─ App.php            # 容器 + 路由分发 + CORS（对应 server/router.go）
│  ├─ Auth/              # Users（哈希/权限位）、Jwt、Auth（认证/限流/吊销）、Totp（RFC 6238）、Ldap（纯 PHP BER + StartTLS/LDAPS）、WebAuthn、MediaAppKey
│  ├─ Controller/        # Auth / Public / Fs / Admin / Share / Down / Static / Task / WebDav / Archive / S3Server / Mcp / Media / Emby / Subsonic / WebAuthn / Transcode / Torrent
│  ├─ Driver/            # DriverInterface、AbstractDriver、DriverMeta（88 个驱动元数据）、DriverRegistry 及全部 88 个驱动实现（含协议辅助类）
│  ├─ Fs/                # Obj、Types、Fs（虚拟路径/挂载解析/跨存储复制/缓存/链接缓存）、Policy、SharingService、TaskService、OfflineDownloadService、ArchiveService、IndexService、MediaService、MediaExtraService、MultipartService、TranscodeService、TranscodeChunkScheduler、TorrentService
│  ├─ Http/              # Request、Response、ApiException、MultipartParser
│  ├─ Protocol/          # FtpServer（独立 FTP 服务端协议实现）、SshServerTransport/SftpServer（独立 SFTP 服务端）、EmbyWsServer（独立 Emby WebSocket 网关）
│  └─ Support/           # Config、Store（SQLite 仓储）、Settings、Sign、Path、Util、Http（curl 封装）、QrCode、S3Auth、McpSessionStore、Bencode、ExifReader、MediaCover、LinkCache、RateLimiter
├─ bin/worker.php        # 后台任务 worker（由 TaskService 自动拉起，或手动/cron 运行）
├─ bin/indexer.php       # 搜索索引 worker（由 IndexService 自动拉起，或手动/cron 运行）
├─ bin/transcode_worker.php # 内置 FFmpeg 转码 worker（local/hybrid 模式自动拉起或手动运行；HLS 分 chunk 并发/seek 优先）
├─ bin/ftp_server.php    # 独立 FTP 服务端 CLI（纯 PHP，明文 FTP）
├─ bin/sftp_server.php   # 独立 SFTP 服务端 CLI（纯 PHP SSH2/SFTP v3）
├─ bin/emby_ws_server.php # 独立 Emby WebSocket 持久网关（RFC6455 + KeepAlive）
├─ tests/                # unit.php、smoke.php、alias_smoke.php、alist_v3_smoke.php、mock_webdav.php、webdav_smoke.php、webdav_server_test.php、priority2_smoke.php、mock_s3.php、priority2_s3_smoke.php、s3_server_smoke.php、mock_yandex.php、yandex_smoke.php、mock_onedrive.php、onedrive_smoke.php、mock_cloudreve.php、cloudreve_smoke.php、mock_123open.php、open123_smoke.php、mock_gdrive.php、google_smoke.php、offline_download_smoke.php、media_smoke.php、emby_subsonic_smoke.php、mock_ldap.php、ldap_smoke.php、mock_oidc.php、sso_smoke.php、mock_tmdb.php、tmdb_smoke.php、mock_115open.php、open115_smoke.php、urltree_smoke.php、mock_github.php、github_sso_smoke.php、webauthn_smoke.php、mock_sso.php、sso_extra_smoke.php、mock_book.php、book_scrape_smoke.php、mock_source.php、transcode_smoke.php、torrent_seed_smoke.php、media_extra_smoke.php、webauthn_more_smoke.php、mock_clients.php、priority5_smoke.php、drivers_smoke.php、mcp_smoke.php、s3_standalone_smoke.php、transfer_throttle_smoke.php、ftp_server_smoke.php、sftp_server_smoke.php、emby_ws_smoke.php、s3_advanced_smoke.php、seed_rapid_smoke.php、transcode_chunk_smoke.php、driver_caps_smoke.php、token_persistence_smoke.php
├─ data/                 # 运行时数据目录（git 忽略；含 config.json/data.db/temp）
├─ start.bat / start.sh
├─ start-s3.bat / start-s3.sh # 独立 S3 端口启动脚本（默认 5246）
└─ composer.json         # 仅声明依赖与 PSR-4 自动加载，实际运行不依赖 vendor
```

请求处理流程：`public/index.php` → `App::boot()`（加载配置、建库/迁移、补齐默认设置与账号）→ `App::handle(Request)`（鉴权、路由）→ Controller → `Fs`（虚拟路径 → 挂载存储 → 驱动）→ `Store`（SQLite）/ 文件系统。

对应的 Go 源码位置：

| PHP | Go（OpenList） |
| --- | --- |
| `src/Controller/FsController.php` | `server/handles/fsread.go`、`fsmanage.go`、`fsup.go`、`search.go` |
| `src/Controller/AdminController.php` | `server/handles/{storage,user,driver,setting,meta}.go` |
| `src/Controller/ShareController.php` + `src/Fs/SharingService.php` | `server/handles/sharing.go`、`internal/sharing`、`internal/op/sharing.go` |
| `src/Controller/DownController.php` | `server/handles/down.go` + `server/common/proxy.go` |
| `src/Fs/Fs.php` | `internal/fs` + `internal/op/{fs,path,storage}.go` |
| `src/Fs/Policy.php` | `server/common/check.go` |
| `src/Auth/*` + `src/Support/Sign.php` | `internal/model/user.go`、`server/common/auth.go`、`internal/sign`、`pkg/sign` |
| `src/Support/Store.php` | `internal/db` + GORM SQLite schema |
| `src/Support/Settings.php` | `internal/bootstrap/data/setting.go`、`internal/setting` |
| `src/Controller/StaticController.php` | `server/static/static.go` |
| `src/Driver/LocalDriver.php` | `drivers/local` |
| `src/Driver/AliasDriver.php` | `drivers/alias`（简化） |
| `src/Driver/WebDavDriver.php` | `drivers/webdav` |
| `src/Driver/AlistV3Driver.php` | `drivers/alist_v3` |
| `src/Driver/S3Driver.php` | `drivers/s3`（纯 PHP SigV4，未实现 >5GB 分片复制/上传与 Doge 凭证） |
| `src/Controller/S3ServerController.php` + `src/Support/S3Auth.php` + `public/s3.php` | `server/s3`、`server/s3.go`（仿 gofakes3：鉴权、List、对象、分片、bucket 创建删除、流式 SigV4；`/s3` 单端口 + `public/s3.php` 独立端口；未实现版本控制/签名 trailer） |
| `src/Controller/McpController.php` + `src/Support/McpSessionStore.php` | `server/mcp.go`、`server/mcp/*`（Streamable HTTP MCP：会话/initialize/ping/tools list/call，工具 fs.list/get/link） |
| `src/Driver/YandexDiskDriver.php` | `drivers/yandex_disk` |
| `src/Driver/OneDriveDriver.php` | `drivers/onedrive`（未实现 direct upload 工具与 token 持久化） |
| `src/Driver/CloudreveDriver.php` | `drivers/cloudreve`（V3 API；验证码登录暂不支持） |
| `src/Driver/Open123Driver.php` | `drivers/123_open`（开放平台 API；token 不回写、无 QPS 令牌桶/并发上传） |
| `src/Driver/GoogleDriveDriver.php` | `drivers/google_drive`（未实现复制、Service Account 文件与 token 持久化） |
| `src/Driver/Open115Driver.php` | `drivers/115_open`（未实现 OSS 分片上传/断点续传与 token 持久化） |
| `src/Driver/UrlTreeDriver.php` | `drivers/url_tree`（writable 修改不持久化） |
| `src/Driver/OpenListDriver.php` | `drivers/openlist`（复用 AList V3 协议实现） |
| `src/Driver/DriverMeta.php` + 其余 75 个 `*Driver.php` | `drivers/*` 全部 88 个驱动的元数据与实现（映射见下）；其中 13 个驱动含 `seed_rapid.go` 对应的 `rapidHashAlgos/rapidHashNeedsPieces/rapidUploadByHashes`，9 个驱动含云盘离线下载方法，S3/OneDrive/OnedriveAPP/OnedriveSharelink 含 direct upload 方法 |
| `src/Protocol/FtpServer.php` + `bin/ftp_server.php` | `server/ftp.go`、`server/ftp/*.go`（独立 FTP 服务端；顺序连接、明文） |
| `src/Protocol/SshServerTransport.php` + `SftpServer.php` + `bin/sftp_server.php` | `server/sftp.go`、`server/sftp/*.go`（独立 SSH2/SFTP v3 服务端；顺序连接） |
| `src/Protocol/EmbyWsServer.php` + `bin/emby_ws_server.php` | `server/handles/emby.go` `embyWebSocket`（RFC6455 握手/KeepAlive/持久帧） |
| `src/Fs/TranscodeChunkScheduler.php` + `bin/transcode_worker.php` | `internal/transcode/chunk_manager.go`、`local_runner.go`（HLS 分 chunk 并发/seek hint/预取/空闲回收） |
| `src/Auth/WebAuthn.php` + `src/Controller/WebAuthnController.php` | `server/handles/webauthn.go`、`internal/authn`（ES256/384/512、RS256/384/512、Ed25519、none/packed/x5c） |
| `src/Controller/AuthController.php` SSO 部分 | `server/handles/ssologin.go`、`server/handles/auth.go`（SSO/绑定流程） |
| `src/Controller/MediaController.php` + `src/Fs/MediaService.php` | `server/handles/media*.go`、`internal/media`（轻量媒体库/刮削/STRM） |
| `src/Controller/TranscodeController.php` + `src/Fs/TranscodeService.php` | `server/handles/transcode.go`、`internal/transcode`（HLS + worker 协议） |
| `src/Controller/TorrentController.php` + `src/Fs/TorrentService.php` + `src/Support/Bencode.php` | `server/handles/torrent.go`、`pkg/torrent`（torrent/OSS/CAS seed） |
| `src/Controller/EmbyController.php` + `src/Controller/SubsonicController.php` | `server/handles/emby.go`、`subsonic.go`（兼容子集） |
| `src/Fs/MediaExtraService.php` + `src/Auth/MediaAppKey.php` + `src/Support/ExifReader.php` + `src/Support/MediaCover.php` | `internal/media/appkey.go`、`server/handles/media_{album,extra,reader,exif,cover_upload}.go`、`sshkey.go` |
| `bin/transcode_worker.php` | `internal/transcode/local_runner.go`（FFmpeg 执行，PHP CLI 版） |

其余新增驱动文件与 Go `drivers/<slug>` 对应关系（元数据均由 `DriverMeta::info(<registry Name>)` 提供）：

```text
虚拟/协议：VirtualDriver=virtual、TemplateDriver=template、CryptDriver=crypt（+CryptCipher/CryptBase32768Data）、
  ChunkDriver=chunk、StrmDriver=strm、FtpDriver=ftp（+FtpRawClient）、SftpDriver=sftp（+SshClient/SftpClient）、
  SmbDriver=smb（+SmbClient）、IpfsApiDriver=ipfs_api、UssDriver=uss
国内网盘：Yun139Driver=139；Cloud115Driver=115、Share115Driver=115_share（+Cookie115Crypto）；
  Pan123Driver=123、Pan123ShareDriver=123_share、Pan123LinkDriver=123_link（+Pan123Support）；
  Cloud189Driver=189、Cloud189TvDriver=189_tv、Cloud189PcDriver=189pc（+Cloud189Http/Cloud189Crypto）；
  AliyundriveDriver=aliyundrive（+AliyundriveSecp256k1）、AliyundriveOpenDriver=aliyundrive_open、AliyundriveShareDriver=aliyundrive_share；
  AlidocDriver=alidoc；BaiduNetdiskDriver=baidu_netdisk、BaiduPhotoDriver=baidu_photo；CtfileDriver=ctfile（+CtfileApiException）；
  QuarkDriver=quark_uc、QuarkOpenDriver=quark_open、QuarkTvDriver=quark_uc_tv；ChaoxingDriver=chaoxing；GuangyapanDriver=guangyapan；
  LanzouDriver=lanzou、IlanzouDriver=ilanzou；ThunderDriver=thunder、ThunderBrowserDriver=thunder_browser、ThunderXDriver=thunderx（+ThunderSupport/ThunderApiException）；
  DoubaoDriver=doubao、DoubaoNewDriver=doubao_new、DoubaoShareDriver=doubao_share；WopanDriver=wopan；WeiyunDriver=weiyun；WpsDriver=wps；
  MopanDriver=mopan；NeteaseMusicDriver=netease_music；LenovonasShareDriver=lenovonas_share
国际/对象存储：PikpakDriver=pikpak、PikpakShareDriver=pikpak_share；CloudreveV4Driver=cloudreve_v4；
  HalalcloudDriver=halalcloud、HalalcloudOpenDriver=halalcloud_open（+HalalcloudProto/HalalcloudCid）；CloudflareImgbedDriver=cloudflare_imgbed；
  BunnyStorageDriver=bunny_storage；AzureBlobDriver=azure_blob；FebboxDriver=febbox；TeraboxDriver=terabox；OpenlistShareDriver=openlist_share；
  ProtonDriveDriver=proton_drive（+ProtonDriveCrypto）；DropboxDriver=dropbox；MegaDriver=mega；GooglePhotoDriver=google_photo；
  TeldriveDriver=teldrive；TeambitionDriver=teambition；DegooDriver=degoo；OnedriveAppDriver=onedrive_app；OnedriveSharelinkDriver=onedrive_sharelink
开发者/媒体：GithubDriver=github、GithubReleasesDriver=github_releases；CnbReleasesDriver=cnb_releases；MediafireDriver=mediafire；
  EmbyDriver=emby；KodboxDriver=kodbox；MediatrackDriver=mediatrack；MisskeyDriver=misskey；SeafileDriver=seafile；AutoindexDriver=autoindex
```

---

## 已知限制与差异（与 Go 原版相比）

除驱动、协议服务、媒体扩展与认证增强外，以下列出与 Go 原版仍存在的未实现项和差异：

- **驱动**：Go v4.2.10 的 88 个驱动已全部注册（13 个基础驱动 + 75 个新增，元数据由 `DriverMeta` 提供，`/api/admin/driver/list` 与 Go 结构体字段一致）。主要差异/简化：轮换 token/cookie 通过 `AbstractDriver::persistAddition()` 合并写回 `x_storages.addition`（YandexDisk、Onedrive、GoogleDrive、Open123、115 Open、AliyundriveOpen、Aliyundrive、AliyundriveShare、BaiduNetdisk、Dropbox、Cloudreve V4、HalalCloud、HalalCloudOpen、Febbox、WoPan、Degoo、PikPak、PikPakShare、MediaFire、Quark*、QuarkOpen、QuarkTV、ChaoXing、GuangYaPan、Lanzou、ILanZou 等；189PC/TV 仍使用临时状态文件；其余登录型驱动或仅内存 token 未回写）；多数云盘分片上传为顺序执行且不跨请求保留上传进度；115 Cloud 单次 OSS PutObject 上限 5GB；S3 驱动仍未实现 >5GB 分片复制/上传与 Doge 临时凭证；云盘后台定时刷新未调度（改为请求时刷新）；图形验证码 OCR 需配置 `ocr_api`；Crypt 纯 PHP scrypt 首次冷启动约 4 秒，派生密钥缓存到 `data/cache/crypt_keys/<sha256>.key`（0600）后后续请求约毫秒级（修改密码/盐会产生新缓存文件；如清空该目录会重新计算）；SFTP 需 `bcmath`、不支持带 passphrase 的 OpenSSH 格式私钥、不校验 host key；FTP 仅明文 FTP；SMB 仅 2.0.2/2.1 + NTLMv2（无 SMB3 加密/Kerberos）；Mega 不支持 402 hashcash 与下载 MAC 校验；ProtonDrive 不验证 OpenPGP 签名且不支持 ECC-only 账户；GitHub API 仅支持 RSA OpenPGP v4 签名密钥；Cloudreve V4 验证码登录需外部 OCR；直传工具已接入 S3/Onedrive/OnedriveAPP/OnedriveSharelink（Aliyundrive 直传仍不支持，Local 等 `get_direct_upload_info` 返回 `null`）；13 个云盘驱动的种子秒传与 9 个驱动的云盘离线下载按 Go 源码实现但未用真实云盘账号联调（仅通过本地能力/单元测试与现有 mock 回归）；GoogleDrive 复制与原版一致不支持且未实现 Service Account JSON；115 Share/AliyundriveShare/PikPakShare/Emby/AutoIndex 等只读驱动与原版一致不支持写入；Strm 的 `withSign` 未实现签名；Chunk/Crypt 依赖底层驱动的 Range 能力；
- **任务系统**：后台任务队列覆盖 `upload`、`copy`、`move`、`decompress`、`offline_download`、`seed_generate`、`seed_save`（`x_php_tasks` 表 + `bin/worker.php`，创建任务时通过 `popen`/`exec` 自动拉起；若 PHP 禁用了这些函数，可用 cron 定时执行 `php bin/worker.php`）。`fs/move`、`fs/copy`、`fs/archive/decompress` 返回任务并异步执行；上传加 `As-Task: true` 会入队；离线下载走内置 Simple HTTP 工具并上报进度/总字节；`seed/generate` 在大文件/`async=true` 时创建 `seed_generate` 任务并写入输出目录；转码任务不走 `x_php_tasks`，由独立转码调度器管理；取消是协作式的（排队中的任务立即取消，运行中的下载/大目录复制/移动无法中途打断），失败后可 `retry`；
- **搜索**：SQLite FTS5 索引已实现（见上），但 `search_index` 的 `bleve`/`meilisearch` 选项在 PHP 版中同样使用内置 FTS；不会在写入时自动更新索引，需要在后台手动 `build`/`update`（或 cron 定时运行 `php bin/indexer.php --data=<数据目录> --mode=build`）；索引 worker 与其他 worker 一样依赖 `popen`/`exec` 自动拉起；
- **压缩包**：支持 zip、tar、tar.gz、tgz 的预览与解压；**rar、7z 等格式不支持**（原生 `archive` 驱动提取未实现）；加密 zip 只能依赖系统 libzip 能力（AES 加密通常不支持）；`/ad` 与 `/ae` 行为相同（内部解压提取）；
- **协议服务端**：WebDAV 服务端 `/dav` 已实现常用方法及 `LOCK` 严格冲突拦截/锁令牌写保护、`PROPPATCH` 死属性持久化、存储 `webdav_policy`（`native_proxy`/`302_redirect`/`use_proxy_url`）；S3 服务端 `/s3` 已实现（`s3.port=-1` 时单端口挂载；`s3.port>0` 时通过独立入口 `public/s3.php` / `start-s3.*` 监听专用端口，需与主实例共用数据目录；支持 `PUT/DELETE bucket`（`?path=`/`x-openlist-bucket-path` 指定映射路径）；PHP 扩展的基础版本控制（`?versioning`/`x-amz-version-id`/删除标记/`?versions`/`?versionId=`，版本数据在 `data/s3_versions/`，设置 `s3_versioning`；不把 Pre-versioning 或 `null` 当前内容字面保持为 `null` 版本、Copy 源 versionId 不支持、ListObjectVersions 截断标记较基础、目录占位 key 不版本化）；流式 SigV4 校验 `STREAMING-AWS4-HMAC-SHA256-PAYLOAD`、`STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER`（`AWS4-HMAC-SHA256-TRAILER` 签名）及解码 `STREAMING-UNSIGNED-PAYLOAD-TRAILER`；自定义对象元数据/Content-Type 不跨请求持久化，GET 时按扩展名推断 MIME；单次 PUT/UploadPart 在内存缓冲）；MCP 服务端 `/mcp` 已实现（Streamable HTTP，管理员鉴权，initialize/ping/notifications/initialized/tools list/call，工具 `openlist.fs.list|get|link`；会话持久化在 `data/mcp_sessions.json`，30 分钟 TTL/全局 128/每用户 16 上限；`initialize` 声明 resources/prompts 能力并提供空列表/找不到；`Accept` 仅 `text/event-stream` 时返回单条 SSE 事件，不提供持久 SSE 推送；请求体 1 MiB 上限）；独立 **FTP 服务端**（`bin/ftp_server.php`，纯明文 FTP；Linux/Unix 有 `pcntl` 时每连接 fork 并发，Windows 等无 `pcntl` 时顺序连接；无 FTPS/MLST/MFMT/EPRT/HASH、无 PASV 端口范围、无登录限流/LDAP 回退、远程下载依赖 allow_url_fopen/stream wrapper）、**SFTP 服务端**（`bin/sftp_server.php`，纯 PHP SSH2/SFTP v3，仅 RSA host key、group14 sha1/sha256、aes128-ctr、hmac-sha2-256/sha1；有 `pcntl` 时 fork 并发，否则顺序连接；无 rekey/symlink/readlink、SETSTAT 忽略、上传在 CLOSE 才提交）、**Emby WebSocket 网关**（`bin/emby_ws_server.php`，独立进程完整 RFC6455/KeepAlive/Ping-Pong/Close/多客户端并发，4KB/90s 限制；主实例内仍仅做 101 握手；需反向代理路由 WebSocket 路径，仅 KeepAlive 不推送 Emby 会话事件，无 TLS）；FTP/SFTP 服务端用户需按权限位自行授权（默认管理员 `0x71FF` 不含 bit10/11）；
- **多媒体**：轻量媒体库核心已实现（扫描路径、同步扫描 video/music/image/book、公开列表/详情/专辑与艺术家聚合/文件夹/EXIF/批注/stream_url、播放进度/收藏/继续观看）；Emby `/@emby`、`/@mediabrowser` 与 Subsonic `/@rest` 已实现常用兼容子集（含封面图、流派、歌词、播放列表、评分、用户、已播状态、Subsonic `t+s` 令牌认证；无 WebSocket 会话推送）；STRM 生成、本地 NFO 刮削、音乐 ID3v2 标签读取、TMDB 在线刮削、书籍在线刮削（Douban/Google Books/Open Library）已实现；媒体封面上传/本地缩略图/白名单封面代理、媒体应用密钥、SSH 公钥、专辑批量编辑与 zip（含封面）导出/导入已实现（见上）；**在线转码与 Worker 协议** 已实现（HLS/MP4/DASH 输出 + 远程 pull worker + 内置 `bin/transcode_worker.php` + ffprobe 探测 + 空闲回收；**HLS 分 chunk 并发/seek hint/预取/空闲回收已实现**：按 `transcode_chunk_duration_sec` 切 chunk、最多 `transcode_max_chunk_concurrency` 个 ffmpeg 并发、`transcode_chunk_prefetch` 预启动、`transcode_chunk_idle_sec` 空闲 kill（保留已产切片）、LRU 淘汰、`tcSegment` 写 `request.json` seek hint 驱动目标 chunk 优先；时长未知/单 chunk/MP4/DASH 走单进程；自动测试使用假 ffmpeg/ffprobe，真实 ffmpeg 依赖 `-ss`/关键帧对齐行为未用真实视频自动化验证；本地模式需安装 ffmpeg/ffprobe）；**Torrent / 种子** 已实现（标准 `.torrent` 解析/生成、`x-cas`、OSS/torrent/CAS seed 解析/生成/转换/诊断/更新、同源公开 source 的 quick_save、`transit_path` 中转、`update_channel`、后台 `seed_generate`/`seed_save` 任务；13 个云盘驱动实现 `rapidUploadByHashes` 秒传（md5/sha1/gcid，189pc CAS 分片摘要），`quick_save`/`seed rapid_upload`/`torrent rapid_upload` 优先驱动秒传并回退原中转/下载，需要 proof_code 的驱动尽量取同源 source 内容；仍不支持路径映射、磁力离线下载、外部 torrent 客户端、上传侧自动生成 sidecar，云盘秒传未用真实账号验证；离线下载已实现内置 Simple HTTP、aria2/qBittorrent/Transmission 外部工具及 9 个云盘驱动的原生离线工具（115/115 Open/123Pan/123 Open/GuangYaPan/PikPak/Thunder/ThunderX/ThunderBrowser，含 123 Open 轮询/115 等状态查询；123 Open 无删除；真实云盘流程未用账号联调）；
- **分片上传与直传**：`/api/fs/multipart/init|chunk|complete|status|abort`（会话目录 `data/multipart/<upload_id>`，支持续传/状态/取消/完成组装）；`/api/fs/get_direct_upload_info` 已完成权限/覆盖/内容类型/跨挂载校验，并对 S3（预签名 PUT）、Onedrive/OnedriveAPP（Graph createUploadSession）、OnedriveSharelink（简单上传/上传会话）返回直传信息，其余驱动（含 Local）返回 `null`，客户端需走 `/fs/form` 或分片上传；S3/OneDrive 真实直传上传流程未联调；
- **认证增强**：2FA（TOTP）已实现（二维码为 SVG data URL，`otpauth://` 可被标准验证器扫描）；**LDAP 登录**已实现（`/api/auth/login/ldap`，纯 PHP BER 简单绑定 + 搜索 + 自动注册；支持 `ldap://`/`ldaps://`、StartTLS (`ldap_start_tls`)、`ldap_skip_tls_verify` 证书跳过校验；不支持 SASL/复杂过滤器）；**OIDC SSO 登录**已实现（`sso_login_platform=OIDC`、`Github`、`Google`、`Microsoft`、`Dingtalk`、`Feishu`、`Casdoor`；OIDC/Google/Microsoft 走 Discovery + 授权码 + userinfo + `id_token` 验签（HS/RS/ES，支持 `sso_jwt_public_key` PEM/JWKS 与 `jwks_uri`），Github 走 OAuth 授权码 + api/user，Dingtalk/Feishu/Casdoor 走各自 token/userinfo 接口；`get_sso_id` 绑定 proof + Cookie、`sso_get_token`、`sso_compatibility_mode`、`sso_default_dir`/`sso_default_permission` 已实现；`sso_organization_name`/`sso_application_name` 仅保存未使用）；**WebAuthn** 已实现（ES256/ES384/ES512、RS256/RS384/RS512、Ed25519；支持 `none`/`packed` 自证明/`packed x5c` 证书链验签；不支持其他 attestation 格式；可发现登录按凭据 ID 扫描用户）；**SSH 公钥**（用户/管理员增删查）与**媒体应用密钥**（创建/列表/删除、AES-GCM 加密存储、Subsonic/Emby 认证）已实现；WebDAV 服务端 Basic 认证与 Go 版一样只校验账号密码，不校验 2FA；
- **插件系统**：`/api/public/plugins` 返回空数组，`/api/admin/plugin/*` 未实现；
- **缓存与负载均衡**：目录缓存、链接缓存（`link_cache_ttl`，默认关闭）、下载限速、`max_connections` 并发槽与上传限速（`stream_max_client_upload_speed` 覆盖分片 chunk、`fs/put`、`fs/form` 流式上传）已实现（见上）；自动缩略图生成仍未实现；`.balance` 挂载仅按最长前缀取第一个，不做轮询均衡；
- **数据库**：仅 SQLite（通过 PDO SQLite）；`config.json` 的 MySQL/PostgreSQL 配置不支持；
- **Token 生命周期**：JWT 为无状态校验 + `data/revoked_tokens.json` 吊销；服务重启后 token 仍然有效（Go 版重启后旧 token 因进程内白名单失效）。如需强制失效可在后台重置 `jwt_secret`/修改用户密码；
- **`config.json` 的环境变量覆盖**：支持 `OPENLIST_DATA`、`OPENLIST_ADMIN_PASSWORD`、`OPENLIST_BASE_PATH`，以及 `OPENLIST_S3_ENABLE`、`OPENLIST_S3_PORT`、`OPENLIST_S3_MULTIPART_TTL`、`OPENLIST_MCP_ENABLE`；未实现 Go 版完整的 `OPENLIST_*` 配置环境变量映射；
- **初始化**：首次启动直接创建 `admin`（密码 `OPENLIST_ADMIN_PASSWORD` 或 `admin`），不走安装向导（`/api/public/init/setup` 已实现，但仅在无管理员时生效）。

性能方面：PHP 版每个请求都会重新加载已启用存储并初始化驱动（Local/Alias 几乎无开销；WebDav 只在操作时发请求，但 `init` 仍会执行）。高并发/大流量场景建议使用 nginx + PHP-FPM，或继续使用 Go 原版。

---

## 许可与致谢

- [OpenList](https://github.com/OpenListTeam/OpenList)（AGPL-3.0）：后端设计、数据模型、API 行为与部分文档文本的来源；
- [OpenList-Frontend](https://github.com/OpenListTeam/OpenList-Frontend) v4.2.10（AGPL-3.0）：`public/dist` 构建产物；
- 本项目为社区非官方 PHP 移植，同样以 AGPL-3.0 发布，详见 `LICENSE`。
