# 测试说明

> 从 README 拆分出的完整测试命令与断言汇总（按需启动对应 mock/双实例/S3 环境）。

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

# 6) S3 存储驱动测试（55 项断言：对 mock S3 服务验证 SigV4、ListObjects v1/v2、
#    预签名下载、上传/建目录/重命名/复制/移动/删除、root_folder_path、custom_host、错误密钥；
#    低阈值触发大文件 Multipart Upload 与 UploadPartCopy 分片复制并校验分片/范围/Abort 日志）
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

# 15) Emby + Subsonic 兼容接口测试（84 项断言：Emby 公开信息/System Ping/Endpoint、完整 UserDto/Policy/Configuration、
#     持久化设备令牌登录/按用户 ID 登录/Logout 失效、Users/Public/Query/Me/GUID、GET /Sessions、Items/Counts、
#     PlaybackInfo/stream 重定向/Resume/FavoriteItems、System Info/Views/Latest/Settings/DisplayPreferences、
#     Recommendations/Prefixes/根集合/Items 附加信息/Shows/Refresh 重扫/UserData 局部更新/旧版 delete 动作段/
#     System Configuration/Library VirtualFolders/Search Hints；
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

# 19) 115 Open 云盘驱动测试（23 项断言：需启动 mock 115 API + OSS 服务 php -S 127.0.0.1:5258 tests/mock_115open.php；
#     验证 token 刷新与 401 重试、轮换 token 持久化、小文件 OSS 签名 PUT 回调、下载链接、
#     建目录/重命名/复制/移动/删除、root_folder_id、坏 token 拒绝、低阈值触发顺序 OSS 分片上传、
#     注入分片失败后二次 PUT 复用 init/uploadId 跨请求续传且不重传已完成分片）
$env:MOCK_115OPEN_STATE="$env:TEMP\mock-115open-state"
php -S 127.0.0.1:5258 tests/mock_115open.php
php tests/open115_smoke.php http://127.0.0.1:5245 admin123 http://127.0.0.1:5258

# 20) UrlTree 驱动测试（17 项断言：文本树解析、嵌套目录、大小/时间/直链、非法结构拒绝、
#     只读权限拒绝、writable 内存模式 mkdir/复制/移动/重命名/删除/put URL 节点）
php tests/urltree_smoke.php http://127.0.0.1:5245 admin123

# 31) MCP 服务端测试（74 项断言：以 OPENLIST_MCP_ENABLE=true 启动实例；管理员鉴权/非管理员拒绝、
#     Origin/Accept/JSON-RPC 错误码、initialize 协议协商与会话复用、ping、notifications/initialized、
#     tools/list、fs.list/get/link 调用（分页/刷新/权限/meta 签名/视频 related/代理 URL/失败场景）、
#     tools/call 错误、DELETE 删除会话、resources/list/templates/read（server info/存储/媒体路径/fs 目录与文件元数据、
#     不泄露 addition）、resources/subscribe/unsubscribe（合法 URI/未知 URI/invalid params）、
#     prompts/list/get（4 个模板、参数校验）、请求体 >1MiB 413、resources.subscribe 能力声明；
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
#     mkdir/rename/remove/rmdir、只读用户/无 FTP 权限/base_path 隔离、statvfs、非符号链接 READLINK 返回 FAILURE）
php tests/sftp_server_smoke.php

# 36) Emby WebSocket 持久网关测试（16 项断言：自包含子进程；101 握手、1s KeepAlive、Ping/Pong、
#     text/binary 丢弃、分片帧、多客户端、404/426/405/400、oversize 1009、unmasked 1002、Close 回显、
#     禁用/启用热切换、ping 路由）
php tests/emby_ws_smoke.php

# 37) S3 签名 trailer + 版本控制测试（31 项断言：需 OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=-1 实例；
#     签名 trailer 校验通过/篡改拒绝、trailer 中 x-amz-meta-* 落库并在 HEAD 返回、
#     版本控制 Enabled/Suspended、PUT 双版本与 x-amz-version-id、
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

# 41) 驱动 token 回写持久化测试（11 项断言：无服务器，临时数据目录；AbstractDriver::persistAddition
#     合并写回 refresh_token/access_token、保留无关字段、可选 status、二次刷新不丢字段、未知 id 安全 no-op；
#     Weiyun setCookie 写回 cookies、ProtonDrive ReusableCredential 写回）
php tests/token_persistence_smoke.php

# 42) P0 管理 API 测试（21 项断言：需运行实例 + 传入其 OPENLIST_DATA 数据目录；9 个云盘离线
#     setting/set_* 辅助接口及校验、message/get|send（空 outbox 404 / 无等待驱动 500 / outbox 注入后
#     可取出）、manual scan 启动/递归计数 18/并发拒绝/停止/进度、归档代理 /ap（签名/无签名 401））
php tests/p0_apis_smoke.php http://127.0.0.1:5245 admin123 <dataDir>

# 43) 链接缓存模式单元测试（14 项断言：无服务器；LinkCacheMode 0/IP/UA/组合 key、redirect/proxy、
#     header UA 回退、OpenList/AList resolveLinkCacheMode passIp/passUa、Auto 元数据解析与 LinkCache 失效）
php tests/link_cache_mode_smoke.php

# 44) OSS 分片上传器测试（29 项断言：自包含启动 tests/mock_oss_multipart.php；V1 签名规范化、
#     autoPartSize、objectUrl（区域端点加 bucket 前缀/已带前缀/路径代理/无 scheme）、顺序分片/Complete 回调、
#     sequential+x-oss-enable-sha1、curl_multi 并发分片、瞬时 500 重试、SecurityTokenExpired 刷新、
#     失败后检查点跨调用续传、陈旧 uploadId 自动重启、空文件/参数校验）
php tests/oss_multipart_smoke.php

# 45) 配置环境变量 + 日志测试（36 项断言：无服务器，临时数据目录；OPENLIST_* 顶层/DB/MEILISEARCH/
#     SCHEME/LOG/TASKS/CORS/S3/FTP/SFTP/MCP/PROXY 映射与非法值忽略、env 不写回 config.json；
#     日志 name/轮转/max_backups/gzip/disable、访问日志 CR/LF 清洗、filter 前缀/相对路径/方法/CIDR IPv4+IPv6）
php tests/config_env_log_smoke.php

# 46) .balance 多存储轮询测试（13 项断言：无服务器，临时数据目录 + Local 存储；按完整挂载路径排序、
#     首次索引 1 与 Go 一致、跨 App/Fs 实例持久化计数器、三路 .balance/.balance2 循环、
#     最长前缀嵌套存储不推进父计数器、独立虚拟挂载计数器、路径段边界、rawList 交替后端）
php tests/balance_smoke.php

# 47) 上传检查点单元测试（12 项断言：无服务器，临时数据目录；UploadCheckpoint 缺失/保存/读取往返、
#     路径 cache/upload_checkpoint/<sha256>.json、不同 key 隔离、TTL 过期自动删除、损坏 JSON 清理、
#     delete 幂等、TTL 边界内仍可读取）
php tests/upload_checkpoint_smoke.php

# 48) RAR / 7z 外部工具解压测试（26 项断言：无服务器，临时数据目录 + Local 存储；测试内生成 fake
#     7z/unrar 包装脚本；验证扩展列表/isArchiveName、工具发现、7z meta/嵌套树/大小/单文件提取/缺失条目、
#     密码错误/正确密码、rar 优先 unrar 与回退 7z、7z/rar 解压到 VFS（含 new_dir 与 inner_path）、
#     工具缺失错误、7z 列表解析跳过 ../ 与时间转换）
php tests/archive_external_smoke.php

# 49) 索引自动更新钩子测试（20 项断言：无服务器，临时数据目录 + Local 存储；同步 build 后验证
#     handle_hook_after_writing=false/true、列表钩子补录新文件、覆盖更新大小、文件/目录重命名与递归子树、
#     跨目录移动、目录复制递归索引、progress is_done=false 保护、ignore_paths、auto_update_index/search_index 关闭）
php tests/index_auto_update_smoke.php

# 50) Strm withSign 测试（8 项断言：无服务器，临时数据目录；withSign 附加 ?sign= 且签名为编码前源路径、
#     路径绑定校验、withSign=false、withoutUrl、encodePath=false、link_expiration 过期时间）
php tests/strm_sign_smoke.php

# 51) 媒体缩略图/封面存储模式测试（21 项断言：自包含启动 tests/mock_media_cover.php（Google Books + 图片）；
#     临时数据目录 + Local 存储 + /imgs 挂载；验证 GD 300px JPEG 缩略图、store_thumbnail=false、
#     runtime/base64/local/samedir 四种模式、local/samedir 签名验证与 MediaCover 响应/重定向、
#     samedir overwrite 保护、远程封面下载 runtime 存储、空字节/非 URL/坏图安全处理、模式别名与扩展名）
php tests/media_thumb_smoke.php

# 52) Meilisearch 后端测试（27 项断言：自包含启动 tests/mock_meilisearch.php；临时数据目录 + Local 存储；
#     验证 OPENLIST_MEILISEARCH_* 配置、runWorker build 创建索引/settings/文档结构（id/parent_hash/
#     parent_path_hashes）、Bearer API key、搜索 parent/scope 过滤与权限、history 请求体、update 前缀删除重建、
#     clear、auto_update_index 写入 upsert/列表删除、空 index 报错、pathHierarchy）
php tests/meilisearch_smoke.php

# 53) MCP 持久 SSE 测试（25 项断言：自包含临时 OPENLIST_DATA + 空闲端口子进程；验证 GET /mcp 无 session 405、
#     无效 session 404、非 SSE Accept 406、SSE 头/retry/connected、keep-alive 心跳、通知队列推送、
#     resources.subscribe/unsubscribe 与媒体扫描路径变更触发的 notifications/resources/updated（含未订阅资源不通知）、
#     超时退出、事件队列/流标记清理、DELETE 清空队列并令 session 404）
php tests/mcp_stream_smoke.php

# 54) FTP 协议扩展测试（46 项断言：自包含临时数据目录 + 子进程；MLST/OPTS MLST、MFMT、EPRT IPv4/IPv6、
#     HASH SHA-256/SHA-1/MD5/SHA-512、PASV 端口范围、持久化登录限流、显式 FTPS AUTH TLS/PBSZ/PROT 加密数据通道）
php tests/ftp_protocol_smoke.php

# 55) SFTP 协议扩展测试（31 项断言：自包含临时数据目录 + 子进程；READLINK/SYMLINK、LSTAT/READDIR 符号链接、
#     越权/跨存储拦截、SETSTAT/FSETSTAT 截断/chmod/utimes、只读拒绝、posix-rename 扩展）
php tests/sftp_protocol_smoke.php

# 56) Emby WebSocket 会话事件测试（47 项断言：自包含临时数据目录 + 子进程；事件队列单元行为、HTTP 播放/进度/
#     收藏/已播放/会话能力/登出入队、网关 token 鉴权与广播、多客户端/用户过滤/管理员可见性、无效 token 401、
#     过期/未知/损坏事件处理、客户端关闭清理）
php tests/emby_events_smoke.php

# 57) S3 版本控制与对象元数据测试（86 项断言：自包含临时数据目录 + 直接控制器调用；验证 Content-Type/Cache-Control/
#     Content-Disposition/Content-Encoding/Content-Language/Expires/x-amz-meta-* 持久化与 GET/HEAD/Range/版本返回、
#     CopyObject COPY/REPLACE 与源 ?versionId、UploadPartCopy 源版本、ListObjectVersions 分页/截断/CommonPrefixes、
#     目录占位 key 版本化、Pre-versioning/null 版本与删除标记恢复）
php tests/s3_version_metadata_smoke.php

# 58) 插件管理 API 测试（38 项断言：自包含启动临时应用 + tests/mock_plugin_manifest.php；管理员鉴权、
#     /api/admin/plugin/list|get|install|update|toggle|delete|batch_save、/api/public/plugins 仅 enabled、
#     全字段安装/默认值/重复安装保留 created_at/default_config、manifest_url 安装及错误、批量导入两种格式、
#     JSON body/query id 删除、x_plugins 表结构与跨 Store 实例持久化）
php tests/plugin_api_smoke.php

# 59) OpenList-Worker 兼容接口测试（25 项断言：自包含临时应用；/health 原始 JSON、/healthz SQLite 就绪探测、
#     /api/public/env_check、/api/admin/kv/status、/api/admin/storage/refresh|refresh_one 查询/JSON id 优先级、
#     审计中间件记录 POST 用户/IP/状态/详情/UA/duration、audit logs 过滤/limit/排序、audit stats、audit cleanup 保留期，
#     以及未知非 API POST 的 405 failure 审计记录）
php tests/worker_compat_smoke.php

# 60) 云盘 token 刷新测试（47 项断言：自包含临时数据目录；Local 存储刷新成功并写 work 状态、
#     data/cache/token_refresh_last.json、CLI --json/--quiet/--storage-id、WebDav 真实 init 失败记录状态、
#     禁用存储跳过、cookie_expired、错误信息对 addition/token/JWT/Bearer 脱敏、cron 密钥 header/query/body/
#     错误密钥/环境变量回退、控制器成功/失败(HTTP 500)/鉴权响应）
php tests/token_refresh_smoke.php

# 61) MCP FS 变更通知测试（17 项断言：自包含临时数据目录 + Local 存储；无 sessions 文件零开销、
#     rawMakeDir/rawPut（普通、空格、中文路径及 URL 编码 URI）/rawRename/rawMoveTo/rawCopyTo/rawRemove
#     通知路径与祖先目录、失败变更不通知、无关订阅者隔离）
php tests/mcp_fs_notify_smoke.php

# 62) PHP 调试/诊断接口测试（27 项断言：自包含临时应用；/api/debug/info 公开摘要与管理员 db_state/issues/
#     last_token_refresh/身份、非管理员不泄露 db_state、/api/debug/diagnostics 管理员 PHP/扩展/OPcache/能力/
#     路径/工具/store/任务/插件/审计/MCP/媒体/配置摘要与 issues、/api/debug/routes、/api/debug/logs 脱敏
#     token/password/Bearer/api_key/AppKey/JWT 与行数上限、/api/task/refresh 管理员/cron 密钥与
#     /api/admin/token/refresh 路由接线）
php tests/debug_api_smoke.php

# 63) 云盘分片上传跨请求检查点扩展测试（47 项断言：自包含临时数据目录 + 回环 mock 服务；
#     UploadCheckpoint keyFor/forUpload 稳定键与隔离、TTL 过期/坏 JSON 清理、分片完成集合/下一分片、
#     Open123Driver 失败保存 preuploadID/uploadDomain/已完成分片、跨请求续传跳过已传分片不重复 create、
#     陈旧会话自动重新 create、完成后清理检查点）
php tests/upload_checkpoint_more_smoke.php

# 64) MySQL/PostgreSQL 方言与 SQLite 回归测试（82 项断言：自包含临时 SQLite；配置类型归一化、DSN 生成、
#     SQL 翻译（AUTOINCREMENT、INSERT OR REPLACE、ON CONFLICT、PRAGMA table_info、sqlite_master、
#     BEGIN IMMEDIATE、COLLATE NOCASE、MySQL LONGTEXT/索引文本、FTS5 虚拟表降级）、SQLite CRUD 回归、
#     缺失 pdo_mysql/pdo_pgsql 扩展时的明确错误；未连接真实 MySQL/PostgreSQL 服务）
php tests/db_driver_smoke.php

# 65) Emby 完整媒体模型测试（80 项断言：需运行实例；TV 路径推断 SxxExx/Season/Episode/type_tag=tv 顺序编号、
#     确定性合成 ID（Series/Season/Album/Artist/Playlist）、Shows/{id}/Seasons|Episodes、NextUp、
#     Episode PlaybackInfo/stream 与进度回写、Artists/Albums/Playlists/Children、Items 类型过滤与计数、
#     Views/Latest/Resume/Search Hints，同时保留 Movie 原有行为）
php tests/emby_media_model_smoke.php http://127.0.0.1:5245 admin123

# 66) Bleve 替代/外部搜索适配测试（54 项断言：自包含 mock Elasticsearch 服务；backend 解析
#     bleve->elasticsearch/opensearch/es/meilisearch/fallback warning、映射/ensureIndex、_bulk、
#     parent/scope 搜索、前缀/过滤删除、清空、认证头、错误处理、IndexService/SearchIndexSync 走外部后端）
php tests/bleve_adapter_smoke.php

# 67) 剩余驱动检查点/token 回写测试（92 项断言：自包含回环 mock GoogleDrive 服务；GoogleDrive 308 Range
#     偏移续传/检查点不含永久凭据、OneDrive/Mediafire/Terabox/Teldrive/Teambition/Cloud189Pc/Tv 检查点静态校验、
#     Cloud189 cookies/DoubaoNew/GooglePhoto/Yun139 token/cookie persistAddition 回写）
php tests/driver_checkpoint_token_smoke.php

# 68) 真实环境可选联调脚本（无断言；未配置环境变量时 4 项 SKIP、退出 0；OPENLIST_LIVE_FFMPEG=1 /
#     OPENLIST_LIVE_ARCHIVE=1 / OPENLIST_LIVE_S3_* / OPENLIST_LIVE_MEILISEARCH_HOST 按需启用真实 ffmpeg、
#     7z/unrar、S3、Meilisearch 联调；不计入下方断言总数）
php tests/live_integration_smoke.php
```

> 测试断言汇总（按需启动对应 mock/双实例/S3 环境）：单元 54、smoke 127、Alias 32、WebDAV 服务端 50、WebDav 驱动 35、AList V3/OpenList 25、S3 驱动 55、S3 服务端 55、S3 高级 31、S3 版本/元数据 86、Yandex 32、OneDrive 37、Cloudreve 34、123 Open 33、GoogleDrive 28、Simple HTTP 离线 14、媒体 48、Emby/Subsonic 84、Emby 媒体模型 80、LDAP 14、OIDC 16、GitHub SSO 6、WebAuthn 13、转码 42、转码 chunk 43、Torrent/种子 47、书籍 7、SSO 扩展 23、媒体扩展 90、WebAuthn 扩展 16、边角补全 44、TMDB 5、115 Open 23、UrlTree 17、驱动全量接入 24、驱动扩展能力 105、驱动秒传单元 15、MCP 服务端 74、MCP 持久 SSE 25、S3 独立端口 14、上传限速 7、FTP 服务端 81、FTP 协议扩展 46、SFTP 服务端 42、SFTP 协议扩展 31、Emby WebSocket 网关 16、Emby 事件广播 47、token 持久化 11、P0 管理 API 21、链接缓存模式 14、OSS 分片上传 29、配置环境变量与日志 36、`.balance` 轮询 13、上传检查点 12、RAR/7z 外部解压 26、索引自动更新 20、Strm withSign 8、媒体缩略图/封面 21、Meilisearch 后端 27、插件管理 API 38、Worker 兼容接口 25、云盘 token 刷新 47、MCP FS 变更通知 17、PHP 调试诊断 27、上传检查点扩展 47、数据库方言/回归 82、Bleve 外部搜索 54、驱动检查点/token 回写 92，累计约 **2580** 项（另有 live_integration_smoke.php 4 项默认可选 SKIP 不计入）。

> S3 服务端说明：`/s3` 挂载复用与 WebDAV 相同的虚拟文件系统和存储层；bucket 是虚拟路径映射（例如 `{"name":"bucket1","path":"/local"}`），不是独立物理容器。已支持 `CreateBucket`/`DeleteBucket`（可用 `?path=` 或 `x-openlist-bucket-path` 指定 VFS 目录，非空桶删除返回 409）、流式 SigV4 `STREAMING-AWS4-HMAC-SHA256-PAYLOAD` 逐块校验并解码 aws-chunked、`STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER` 的 `AWS4-HMAC-SHA256-TRAILER` 签名校验与 `STREAMING-UNSIGNED-PAYLOAD-TRAILER` 解码。独立端口通过 `public/s3.php`（`php -S 0.0.0.0:5246 -t public public/s3.php`，或 `start-s3.bat`/`start-s3.sh`；nginx/php-fpm 将 S3 端口 server block 全部交给该文件；主实例与独立入口需共用同一 `OPENLIST_DATA`）实现。PHP 扩展已补齐版本控制（`?versioning` Enabled/Suspended、`x-amz-version-id`、删除标记、`?versions`、`?versionId=` 读写删、CopyObject/UploadPartCopy 源 `?versionId=`、Pre-versioning/null 版本、ListObjectVersions 分页/截断/CommonPrefixes、目录占位 key 版本化，版本数据存 `data/s3_versions/`，设置项 `s3_versioning`）；自定义对象元数据与 Content-Type/Cache-Control/Content-Disposition/Content-Encoding/Content-Language/Expires/x-amz-meta-* 跨请求持久化并在 GET/HEAD 返回，旧对象无 metadata 时按扩展名推断 MIME（streaming trailer 中经签名校验的 x-amz-meta-* 与标准元数据头同样落库并在 GET/HEAD 返回）；单次 PUT 与 UploadPart 在内存中缓冲请求体，大文件建议客户端使用分片上传并适当调大 `memory_limit`/`post_max_size`。建议生产环境使用 HTTPS 并在反向代理/防火墙层限制访问；`s3_access_key_id` 与 `s3_secret_access_key` 都留空时会关闭鉴权（仅建议内网调试时使用）。

> 云盘驱动参考原项目：`drivers/alist_v3` 是按上游 Go 源码（meta/config/接口路径/字段名/重试逻辑）1:1 移植的 PHP 版本；`drivers/s3` 同样参考上游 `meta.go`/`driver.go`/`util.go`（字段名、路径/占位符/复制语义保持一致，签名改为纯 PHP 实现）。项目与原版同为 AGPL-3.0，后续驱动（Cloudreve、123/115 Open 等）也会基于原版代码移植并在 README 标注来源。注意上游移动/复制接口不传 `overwrite` 时，目标已存在会报错（与原版驱动行为一致）。

> 2FA 说明：`GET /api/auth/2fa/generate` 返回 `qr`（`data:image/svg+xml;base64,...`）与 `secret`；`POST /api/auth/2fa/verify` 校验 6 位验证码后写入用户 `otp_secret`；之后登录必须带 `otp_code`。内置纯 PHP 二维码编码器（byte 模式、ECC L、版本 1-10、无 GD 依赖），已用 jsQR 验证可正确解码。

> 后台任务说明：Web 进程创建任务后会用当前的 `PHP_BINARY`（以及已加载的 `-c php.ini`）拉起 `bin/worker.php --data=<数据目录>`。若运行环境禁用了 `popen`/`exec`，请用 cron / systemd timer / 计划任务定期执行 `php bin/worker.php --data=<数据目录>`。worker 之间通过 `data/worker.lock` 串行化。

WebDAV 服务端说明：挂载地址为 `http://<host>:5244/dav`，用 OpenList 账号密码做 Basic 认证。权限位 `bit 8` 允许读取、`bit 9` 允许写入/改名/删除；**默认管理员权限 `0x71FF` 不包含 bit 9**（与原版一致），需要管理员在「用户」编辑里勾选「WebDAV 管理」后才能在 `/dav` 中写入；admin token 或管理员 JWT 走 `Authorization: Bearer <token>` 时同样按权限位校验。生产环境建议通过 HTTPS 暴露 `/dav`。

`tests/smoke.php` 会自动创建/清理测试存储和测试文件；若重复运行建议保持同一个实例即可（脚本会自行清理 `/local`、`/alias`、`/aliasone` 存储和 fixture 目录）。`tests/webdav_smoke.php` 需要 mock WebDAV 的根目录为空（或重启 mock 前清空 `MOCK_WEBDAV_ROOT`）。

另外使用无头 Edge 对官方前端做过实际验证：登录页、登录后的首页（挂载目录列表）、`/local` 目录列表、`/@manage` 管理后台均能正常渲染并调用本后端。

---
