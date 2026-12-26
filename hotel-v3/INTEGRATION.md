# 登记对接 v3.7.4

## 登记进度回传（可选）

系统设置 → 外部系统对接 → Hostex：先配置公开 HTTPS 根网址、令牌及房源映射，验证随机码模式和订单 Webhook，再启用登记进度。需要订单读取与自定义字段写入权限；可另选订单标签写入，以下三个标签名应专供本模块使用。保持每分钟运行 hostex_worker.php。升级默认不开启回传，不会自行安装定时任务。

- `{{cf.registration_link}}`：完整的随机网址，不要再加网址前缀。
- `{{cf.registration_status}}`：pending / partial / complete，对应未登记、部分登记、登记完成。
- `{{cf.registration_progress}}`：有效登记人数/订单人数，例如 2/3。
- `{{cf.registration_remaining}}`：剩余人数，例如 1。

只针对已关联的 Hostex 住宿。固定链接、模拟订单不回传。登记、人数变更、删除及恢复由本站记录待核对标记，外部请求不阻塞登记提交；保存成功不等于 Hostex 已同步。标记不进入备份，恢复后请重新核对。关闭回传不会清理已写入的字段和标签。进度不代表核验身份或实际到店。未配置消息发送、取消任务或催促逻辑；先使用自己的测试订单核实回读和模板效果，状态未知或同步异常时不要据此催促。

## Hostex 随机码专属链接

3.7.4 停用订单号直连。旧 `?o=` 不再接受登记；如已分发，请提前准备替代入口。原直连配置不会自动开启同步。核对权限、公开网址和映射后再启用随机码同步。旧 `?r=` 和线下固定链接保留。

Webhooks 入队优先于普通补漏任务，长批次每第四次按到期先后处理。服务器计划任务建议每分钟运行一次 `php /实际安装目录/hostex_worker.php`，使用与网站相同的 PHP 配置、权限和密钥目录。完整分段扫描结束后约 30 分钟再启动下一轮。后台显示的是 CLI 最近启动时间，不等于写回成功；升级不自动创建计划任务。启用后先核对字段回读与订单匹配，再测试消息模板 `{{cf.registration_link}}`；仅填写变量本身，不要重复拼接网址。

正式专属链接统一以订单退房日日本时间 11:00 为截止，旧链接同样适用，客人编辑登记日期不会延长有效期。虚拟订单仍使用独立的 24 小时期限。

Hostex 首次配置会建议填写当前 HTTPS 安装目录，已保存的网址优先。启用前请核对公网域名及房源映射。订单核对按退房日期分段，每段最多 28 天。启用后的「立即同步」会处理真实订单，并可能写入或更新 Hostex 的 registration_link 字段，不是只读测试。请先备份，保留原消息模板，核实两边订单和链接后再切换。

## 内置 Hostex 与虚拟登记（可选）

管理员打开「系统设置 → 外部系统对接」。两项功能均在现有网站运行，不需要另设服务器。主导航仍为登记记录、住宿者名簿、酒店管理和系统设置。不使用 Hostex 时保持关闭，固定链接和下方通用 API 可独立使用。

1. **先试填**：创建虚拟登记链接，仅用虚构姓名、日期和人数。不要输入真实凭据、证件或住客信息。测试与正式登记、名簿和外部同步隔离；链接有效期 24 小时，试完可立即清除。试填成功不代表 Hostex 授权、字段写入或消息模板已验证。
2. **权限与映射**：在受保护的 HTTPS 后台配置网站公网地址（含安装子目录）。按 Hostex 房源 ID 逐一匹配启用中的本地酒店，核对后再开启同步。仅授权所需的房源和订单读取、订单自定义字段 `registration_link` 的读写权限，另确认账号可配置 Webhook。不要按显示名称猜测映射。
3. **凭据**：Hostex API 令牌与 Webhook 密钥加密保存在服务端。将 `ARASHI_SECRET_DIR` 放在网站目录外，限制为运行账号可访问，确保 Web PHP 和定时任务使用同一目录。网站备份不含 Hostex 令牌；迁站或恢复后先检查授权和映射，必要时重新配置。不要在仓库、聊天、日志或测试样例中写入真实凭据。
4. **入站通知**：将 Hostex 的订单事件发往本站 HTTPS `hostex_webhook.php`，配置对应的校验密钥。它不同于下文登记完成后向外发送的 Webhook。只把通知当作同步触发信号，按订单回查状态并核对映射；不要凭通知正文改订单或联系客人。代理应保留校验所需的请求头和原始请求体，避免记录密钥、完整链接及正文。
5. **定时处理**：建议用站点运行账号通过 cron 定期执行 `php /绝对路径/hotel-v3/hostex_worker.php`，使用与网站兼容的 PHP CLI。检查执行结果及订单字段，不能只看 Webhook 返回码。由 Hostex 模板发送链接；确认普通及临近入住订单都能及时替换字段前，保留原固定链接模板。


## 订单专用登记链接（可选）

以下授权用于自建系统调用通用 API，不是 Hostex 令牌。3.6.0 升级沿用 schema 4，无需迁移。更早版本先打开后台完成迁移。历史记录优先使用有效的实际时间，缺失端沿用原日期；如果合成后的时间范围无效，就沿用原来的一对日期。仅在日期变化时追加纠正版本供增量查询，不补发 Webhook。原通用登记链接仍可用，订单链接不依赖 URL 重写，也不启用订单文件导入。

**授权**：启用外部系统 API，签发仅限目标房源的 Token。所有请求必须使用 HTTPS 和 `Authorization: Bearer <API_TOKEN>`。写入默认关闭；另在 Web PHP 进程环境中配置 `ARASHI_INVITATION_KEY`（例如由 `openssl rand -hex 32` 单独生成，至少 32 字符，与 Token 不同），重载 PHP 后由可信订单服务器在 POST 的 `X-Invitation-Key` 请求头传入。此密钥为本安装共享的附加写入凭证，不能扩大 Token 的房源范围。移除环境变量并重载即可关闭写入；不需新增菜单。代理须传递这两个头并由服务端正确设置 HTTPS。不要将凭证、链接或查询串记入日志、前端代码或仓库。

**创建或改期**：向安装目录下的 `invitation_api.php` 发送 POST，`Content-Type: application/json`，不带查询参数，正文不超过 4096 字节。例如：

```json
{"action":"upsert","hotel_id":1,"source":"ota","order_id":"001","arrival":"2099-01-01","departure":"2099-01-03","guest_count":4}
```

`hotel_id` 为正整数。`source` 和 `order_id` 为区分大小写的非个人标识字符串，各 1–128 个英文字母、数字或 `._:-`，保留前导零。仅传列出的字段，不传姓名、联系方式、房号或证件。`action` 默认 `upsert`，每次传完整住宿信息，东京日期 YYYY-MM-DD，离店晚于入住，订单总人数为 1–10000 的整数（每份登记仍限 1–10 人）。

成功 HTTP 200，`success:true`，`data` 包含 `id`、`arrival`、`departure`、`guest_count`、`progress`、`status`、`revision`、`expires_at`（Unix 秒）。仅成功的有效 upsert 返回 `data.url`，为同源根相对路径，例如安装在 `/stay` 时为 `/stay/?r=<16位随机码>`，根目录为 `/?r=<16位随机码>`。用已配置的 HTTPS API 地址作基准解析，例如 `new URL(data.url, apiEndpoint)`，校验同源后私下发送给该订单住客。不要按请求 Host 或转发头拼接。链接是持有即用的凭证。

同一 `(hotel_id,source,order_id)` 重试返回同一链接，初始版本 1；更改日期或人数时版本加一，不改已有登记。订单退房日当天日本时间 11:00（含整点，适用于既有正式链接） 自动失效（`expired`），时间流逝和进度变化不增加版本。不能提交已过期的住宿期；改至有效住宿期可恢复原链接。停用房源期间链接不可用。

**取消**：同一 POST 地址和双凭证，正文 `{"action":"cancel","hotel_id":1,"source":"ota","order_id":"001"}`。首次取消版本加一，重复取消幂等；`cancelled` 不可恢复，旧请求不能重新激活。重新预订使用新订单标识。

**查询进度**：`GET invitation_api.php?hotel_id=1&source=ota&order_id=001`，仅需对应房源 Bearer，不返回链接。`progress` 是关联且未软删除的登记人数之和，不是表单数，也不做姓名去重。仅按成功响应判断，勿因查询失败自动催填。接口不返回住客个人资料。

错误结构 `success:false`、`error.code`、`error.request_id`。400 参数不合法或住宿期已过，401 Token 无效，403 HTTPS、开关、房源或写入授权不足，404 订单不存在或房源不可用，405 方法不支持，409 已取消不可改或人数小于已登记人数，413 正文过大，429 超出每 Token 每分钟 120 次的共享额度，503 维护中。

恢复备份会保留登记关联，但轮换所有专属链接，原链接失效。恢复后先核实外部订单状态、重新授权，再向仍然有效的订单签发并分发新链接。

## 原登记查询与 Webhook

原 API 版本和 Webhook 格式不变。后台日期查询默认为到店，历史包含离店日的模式为 `mode=related`。

外部系统对接页可按待投递、等待、耗尽、已成功分页。近七天送达率按期间新建且已送达的非测试事件数 / 同期新建非测试事件总数计算。显示可重试时刻，并不代表已启用 Cron。后台提示曾失败未送达或积压超过 15 分钟的事件。成功记录默认永久保留；手动选 30 / 90 / 180 / 365 天后，登记记录、对接页或普通 CLI worker 每次至多清理 200 条过期已成功事件，不删除失败记录、增量版本或住客资料。`--check` 不会清理队列。

升级前见 README 的停写、备份、迁移与回退步骤。以下 3.0.9 说明是历史迁移路径，当前目标结构是 **4**。

配置入口：管理员登录 → 系统设置 → 外部系统对接 → Webhook 设置指南。按第 1–4 步完成首次设置，第 5–7 步说明自动回复核验、接收端与代理、故障和补发。指南仅在后台渲染；接收端程序和订单系统需单独部署。

## 升级和回退

仅用于 V3。首次从 3.0.9 升级时，旧更新器拒绝 api 子目录。停写并做完整备份，解压部署 ZIP，把 hotel-v3 内的程序和 api 目录复制到 /arashi，保留原 private 并确保禁止外部访问。检查 PHP 8.1.34+、SQLite3、mbstring、fileinfo、zip、curl、HTTPS、Apache rewrite 和 Authorization 转发。先打开后台，事务迁移到 schema 2，旧记录建立版本 1，未知修改时间为 null，不创建历史通知。回退须停写，保留当前库副本，恢复配套的 3.0.9 程序和迁移前 private/migration-snapshots 快照及对应附件。已有新写入时先核对差异，直接恢复快照会丢失新记录。后台整库恢复会清除对接授权及队列，重新配置并全量核对。

在后台逐房源核对本地 ID 和外部系统的映射，不能根据列表顺序推断。

v3.1.4 在 www、public_html、htdocs、httpdocs 的同级按安装路径自动创建 .arashi- 开头的私有目录，首次生成时创建。迁移或改路径时请安全转移密钥。显式配置优先。其他布局请将 ARASHI_SECRET_DIR 在 Web PHP 和 CLI 同时指向 Web 根之外的同一绝对目录，仅运行账户可读写，权限 0700。后台外部系统对接生成独立 Secret，保存 HTTPS 公网域名和路径，单填域名自动补全 HTTPS 根路径，默认 443，可指定端口，只连接公网 IPv4，拒绝 IP 字面量、查询参数和重定向。开启 Webhook 并保存后，另点「测试连接」才会发送 webhook.test。开启 API，勾选姓名权限及房源生成 Token，轮换时创建新 Token 切换后撤销旧 Token。禁止代理或调试日志记录凭据、正文及查询串。

## Webhook 即时投递和可选补发

v3.1.7 沿用 schema 2。升级不会重置地址、密钥、Token 或队列。后台「测试连接」对已保存的地址立即 POST 一次 webhook.test。手动重发立即尝试指定队列项，保持原事件 ID 和正文。两者都不等待 Cron。仅 2xx 表示接收端已接受。无响应时显示脱敏故障码，不显示响应正文。失败事件留在队列，可手动重发；仅配置可选任务后才会自动重试。

新增、修改（含补录同行者）、软删除、恢复与对应事件同事务落库。仅在提交成功后投递该事件，不扫描其他积压，不依赖 Cron、exec 或独立 CLI。关闭 Webhook、事务回滚或重复恢复/删除时不投递。发送失败不撤销登记。若进程意外终止，未送达记录仍可在后台手动重发。

支持 FastCGI 或 LiteSpeed 结束响应的环境先返回完整页面，再由当前 PHP 请求投递；普通 CGI 或结束响应失败时立即同步尝试一次，cURL 连接超时 1 秒、总超时 2 秒。其他投递连接超时 2 秒、总超时 5 秒。系统 DNS 解析、SQLite 等待不包含在 cURL 时间内。投递方式显示服务器能力，不代表接收成功。

在「外部系统对接 → 投递状态」复制本机生成的绝对路径。先在 SSH 运行带 --check 的命令检查 CLI 配置，该模式不发请求、不消费队列。config_ok 只表示启用状态、URL、密钥可读性和 cURL 可用。secret_unavailable 时核对 CLI 的目录、用户权限、open_basedir 及 ARASHI_SECRET_DIR，不要轮换密钥。

    /usr/local/bin/php '/home/ACCOUNT/www/homepage/arashi/integration_worker.php' --check

仅如需自动补发失败或遗漏的事件，在 Sakura 控制面板命令栏填写实际部署路径，不带 --check，时间栏单独设置，建议每分钟一次。正常投递不需要配置此项。

    /usr/local/bin/php '/home/ACCOUNT/www/homepage/arashi/integration_worker.php'

首次运行会投递已有到期事件，包括之前的测试事件。每次最多 20 条。空闲情况下按分钟执行的等待最多约 60 秒加网络耗时。失败后等待 1、5、15、30、60 分钟，耗尽后手动重发开启新一轮。租约 90 秒。后台最近一次 CLI 队列运行显示东京时间和本轮结果，不能据此区分人工执行与定时执行。已配置自动补发但长期无记录时请核对 Cron 路径、PHP CLI 版本和扩展。maintenance.php 只做备份。

## 只读查询

    GET /arashi/api/v1/registrations?registration_id=demo-001
    Authorization: Bearer <API_TOKEN>

    GET /arashi/api/v1/registrations?hotel_id=2&check_in=2027-01-10&check_out=2027-01-13&page=1&limit=50
    Authorization: Bearer <API_TOKEN>

示例响应节选

    {"success":true,"version":"1.0","total":2,"page":1,"limit":50,"has_more":false,"data":[{"registration_id":"demo-001","revision":1,"guest_count":2,"guest_names":["Example Mei Lin","Example Kai Lin"]},{"registration_id":"demo-002","revision":1,"guest_count":1,"guest_names":["Example Hana Cho"]}]}

每 Token 每分钟 120 次。入住及退房日可以单独查，东京日期精确匹配。ID 不存在或不可见返回 404。普通列表仅有效记录。错误包含 error.code 和 error.request_id。空结果或失败不能直接催填。

增量使用 hotel_id 和 updated_since=2027-01-01T00%3A00%3A00%2B09%3A00，含边界。limit 默认 50 最大 100。按不可变 sequence 排序，total 为版本条目数。翻页固定所有条件及首次 snapshot，递增 page。完成后持久化每房源 snapshot，下一轮以 after 传入，保持原时间下界，去掉 snapshot 并从第 1 页开始。按 registration_id 和 revision 去重。superseded 表示旧版本，仅保留定位，按 ID 取最新事实。deleted 含 deleted_at，moved 表示移出授权范围，均清除旧计数。对 previous 和当前住宿期分别重查。整库恢复后重置游标。

## Webhook

HTTPS POST application/json。registration.created、registration.updated、registration.deleted、registration.restored 的 data 包含登记 ID、版本、网站房源、登记日期、人数及可选 previous。关联登记另含 `invitation`（`id`、`registered`、`expected`、`dates_changed`）。按登记编号授权回查有效详情可得 `invitation.source`、`order_id`、`status`。`arrival_at`、`departure_at` 采用统一登记日期时间，不表示已到店或退房。X-Arashi-Event 和 X-Arashi-Event-ID 与正文一致。验证 X-Arashi-Timestamp 的 Unix 秒时间窗（建议 300 秒），计算 hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret)，加 sha256= 前缀后恒时比较 X-Arashi-Signature。按 event_id 幂等处理，重试保留原始正文并重新签名。webhook.test 只应答。

Fictional test vector (secret `test-secret`, timestamp `1700000000`, body `{"version":"1.0","event_id":"demo-event","event":"webhook.test","timestamp":"2027-01-08T09:00:00+09:00","data":{"registration_id":"demo-001","revision":1,"hotel_id":2,"check_in":"2027-01-10","check_out":"2027-01-13","guest_count":2}}`): expected signature is `sha256=fb7891a98ec3a244a3cac462b1c1888887831bf8ebc4033d7ab4fc07db166210`. Reproduce by HMAC-SHA256 over UTF-8 bytes of `1700000000.` immediately followed by the exact JSON body, key `test-secret`.

Hermes 收到事件先按 ID 回查，再查同住宿期全部表。每天东京中午独立查入住日，跨日按对话分别查两天。由 Hermes 查唯一有效订单并核对日期、房源、全部姓名与去重人数，保留同名人员。条件一致时任一姓名匹配完整姓或名至少两字母，或连续中日韩两字即可。部分匹配本身不能作为催填依据，冲突转人工。

## 验证及发布

PHP CLI 在 PATH，Python 3.11+ 安装 cryptography 和 requests 后从仓库根目录执行

    python -m unittest discover -s hotel-v3/tests -v
    python hotel-v3/tests/secret_dir.py
    python hotel-v3/tests/token_delete.py
    php hotel-v3/tests/targets.php
    python hotel-v3/tests/run.py
    php tools/build-release-v3.php
    python tools/test-upgrade.py release/v3/online-v3-3.7.4

run.py 使用临时 SQLite 和 PHP CLI 模拟请求，临时副本替换 DNS 固定地址连接本地 TLS 接收器，提前到期模拟补发。正式服务器路由、实际 CRON 和 Hermes 需另验。后续版本构建后只将 online-v3-X.Y.Z 下的 ZIP 和 latest.json 一次提交到 GitHub updates 分支。main 保存源代码。发布不会自动安装。