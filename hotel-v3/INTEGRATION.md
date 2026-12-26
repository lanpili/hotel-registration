# 登记对接 v4.0.0

## v4 接入顺序

1. 在「系统设置 → 外部系统对接」核对 HTTPS 公开目录及房源映射。先让订单同步稳定运行，校验字段、标签和最近 CLI 时间。Sakura 的分字段设置填 `*/5` 到「分」，其他时间填 `*`，星期全选；命令栏只放后台生成的 PHP 和脚本绝对路径。不要把时间表达式放进命令栏。
2. Hostex 自动化 → 发送入住信息 → 编辑对应房源的消息。将整条旧登记网址换成单独一行 `{{cf.registration_link}}`，不要再拼域名，也不要填订单号。可设入住前 3 天 09:00，是否补发临时预约按需选择。应用到已有预约可能覆盖单独修改的待发内容，先核对这些预约是否已有链接。分别检查普通预约、临时预约的实际送达，不能把快捷消息预览当作正式自动化成功。空值或原样显示时暂停依赖该变量，核对映射、队列、字段及发送时序。演示订单仅供测试表单，不验证平台投递。
3. 需要外部机器人时才启用消息中转。它修改本站管理的 Hostex 事件订阅，**不替你关闭其他订阅**。若原来已有直连机器人，先让新接收程序仅记录测试结果，不允许它回复。只在比对同一消息 ID 并验证断线补收和去重后切换；同时只能有一个自动回复方。中转不负责替你发送消息，也不需要机器人主机提供公网入口。消息通知是账户级元数据，不等于酒店级登记授权，只能交给信任的接收端。
4. 在「机器人密钥 · 全部酒店」生成一把密钥，自动覆盖现有和新增酒店。按需分别勾选登记查询（含姓名）和消息及登记通知。查询需要启用只读 API，通知需要启用中转。两个本站接口使用同一 Bearer 密钥；Hostex 平台凭据必须独立配置。密钥仅在安全环境保存，禁止粘贴到聊天。再次显示需要管理员密码。既有旧密钥不会升级为全酒店授权，迁移后请逐一撤销。本站备份不包含站外机器人授权文件，恢复或克隆时须另行复核授权与酒店范围。
5. 用隔离的合成资料演练，再使用业主明确指定的测试订单。收到通知不代表已给客人发信。断线恢复要核对未处理队列与 Hostex 实际会话；超出保留时间要独立对账。停用时先停机器人消费和回复，再停中转，确认订单订阅仍在，并撤销不再使用的凭据。不要用停用整个 Hostex 连接代替停用消息通知。

### 人数以 Hostex 最新住宿为准

分批登记先合并事件，核实齐全后用客人语言仅确认一次。少人先问原因；未登齐只让剩余人员用原专属链接补登。客人明确确认少来且实到人数等于有效登记数后，再核对当前住宿及订单未变。仅当获授权并验证该渠道可只修改 Hostex 内部人数时，使用独立 Hostex 凭据仅写人数。核对响应、重新读取该住宿并等待本站同步一致后才能确认完成。渠道后续变化优先，不锁单，不重放旧决定。未验证、超员、答复不明、同步失败或不一致均转人工，绝不修改平台订单、费用、日期或门锁。 外部机器人使用 Hostex 授权调用 `PATCH /v3/reservations/{stay_code}`，只提交 `number_of_guests`，检查 HTTP 结果、error_code、回读及同步。本站两个权限都不能改订单。旧版少人确认不再生效；升级后请核对原有部分登记的订单并重新同步，避免错误催促。

## 登记进度回传（可选）

系统设置 → 外部系统对接 → Hostex：先配置公开 HTTPS 根网址、令牌及房源映射，验证随机码模式和订单 Webhook，再启用登记进度。需要订单读取与自定义字段写入权限；可另选订单标签写入，以下三个标签名应专供本模块使用。每 5 分钟运行 hostex_worker.php。升级默认不开启回传，不会自行安装定时任务。

- `{{cf.registration_link}}`：完整的随机网址，不要再加网址前缀。
- `{{cf.registration_status}}`：pending / partial / complete，对应未登记、部分登记、登记完成。
- `{{cf.registration_progress}}`：有效登记人数/订单人数，例如 2/3。
- `{{cf.registration_remaining}}`：剩余人数，例如 1。

只针对已关联的 Hostex 住宿。固定链接、模拟订单不回传。登记、人数变更、删除及恢复由本站记录待核对标记，外部请求不阻塞登记提交；保存成功不等于 Hostex 已同步。标记不进入备份，恢复后请重新核对。关闭回传不会清理已写入的字段和标签。进度不代表核验身份或实际到店。未配置消息发送、取消任务或催促逻辑；先使用自己的测试订单核实回读和模板效果，状态未知或同步异常时不要据此催促。

## Hostex 随机码专属链接

3.7.3 起停用订单号直连。旧 `?o=` 不再接受登记；如已分发，请提前准备替代入口。原直连配置不会自动开启同步。核对权限、公开网址和映射后再启用随机码同步。旧 `?r=` 和线下固定链接保留。

使用站点账户每 5 分钟执行一次 `php /实际安装目录/hostex_worker.php`。CLI 和网站须使用兼容的 PHP 版本和相同的密钥目录。近期 7 天每小时核对，未来一年每天东京时间 03:00 起分段补漏。任务拥堵或失败时可能延后。访问后台不再驱动同步。最近运行仅表示 CLI 启动，不等于所有任务成功。升级不会替你安装定时任务。

正式专属链接统一以订单退房日日本时间 11:00 为截止，旧链接同样适用，客人编辑登记日期不会延长有效期。虚拟订单仍使用独立的 24 小时期限。

Hostex 首次配置会建议填写当前 HTTPS 安装目录，已保存的网址优先。启用前请核对公网域名及房源映射。订单核对按退房日期分段，每段最多 28 天。启用后的「立即同步」会处理真实订单，并可能写入或更新 Hostex 的 registration_link 字段，不是只读测试。请先备份，保留原消息模板，核实两边订单和链接后再切换。

## 内置 Hostex 与虚拟登记（可选）

管理员打开「系统设置 → 外部系统对接」。两项功能均在现有网站运行，不需要另设服务器。主导航仍为登记记录、住宿者名簿、酒店管理和系统设置。不使用 Hostex 时保持关闭，固定链接和下方通用 API 可独立使用。

1. **先试填**：创建虚拟登记链接，仅用虚构姓名、日期和人数。不要输入真实凭据、证件或住客信息。测试与正式登记、名簿和外部同步隔离；链接有效期 24 小时，试完可立即清除。试填成功不代表 Hostex 授权、字段写入或消息模板已验证。
2. **权限与映射**：在受保护的 HTTPS 后台配置网站公网地址（含安装子目录）。按 Hostex 房源 ID 逐一匹配启用中的本地酒店，核对后再开启同步。仅授权所需的房源和订单读取、订单自定义字段 `registration_link` 的读写权限，另确认账号可配置 Webhook。不要按显示名称猜测映射。
3. **凭据**：Hostex API 令牌与 Webhook 密钥加密保存在服务端。将 `ARASHI_SECRET_DIR` 放在网站目录外，限制为运行账号可访问，确保 Web PHP 和定时任务使用同一目录。网站备份不含 Hostex 令牌；迁站或恢复后先检查授权和映射，必要时重新配置。不要在仓库、聊天、日志或测试样例中写入真实凭据。
4. **入站通知**：将 Hostex 的订单事件发往本站 HTTPS `hostex_webhook.php`，配置对应的校验密钥。它不同于下文登记完成后向外发送的 Webhook。只把通知当作同步触发信号，按订单回查状态并核对映射；不要凭通知正文改订单或联系客人。代理应保留校验所需的请求头和原始请求体，避免记录密钥、完整链接及正文。
5. **定时处理**：建议用站点运行账号通过 cron 每 5 分钟执行 `php /绝对路径/hotel-v3/hostex_worker.php`，使用与网站兼容的 PHP CLI。检查执行结果及订单字段，不能只看 Webhook 返回码。由 Hostex 模板发送链接；确认普通及临近入住订单都能及时替换字段前，保留原固定链接模板。


## 订单专用登记链接（可选）

以下授权用于自建系统调用通用 API，不是 Hostex 令牌。从旧版升级先打开后台完成 schema 5 迁移。历史记录优先使用有效的实际时间，缺失端沿用原日期；如果合成后的时间范围无效，就沿用原来的一对日期。仅在日期变化时追加纠正版本供增量查询，不补发 Webhook。原通用登记链接仍可用，订单链接不依赖 URL 重写，也不启用订单文件导入。

**授权**：启用外部系统 API，签发仅限目标房源的 Token。所有请求必须使用 HTTPS 和 `Authorization: Bearer <API_T...闭；另在 Web PHP 进程环境中配置 `ARASHI_INVITATION_KEY`（例如由 `openssl rand -hex 32` 单独生成，至少 32 字符，与 Token 不同），重载 PHP 后由可信订单服务器在 POST 的 `X-Invitation-Key` 请求头传入。此密钥为本安装共享的附加写入凭证，不能扩大 Token 的房源范围。移除环境变量并重载即可关闭写入；不需新增菜单。代理须传递这两个头并由服务端正确设置 HTTPS。不要将凭证、链接或查询串记入日志、前端代码或仓库。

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

## 兼容性

3.7.4 移除通用出站 Webhook，旧通知设置和待发队列不再使用。升级前停用旧 integration_worker.php 计划任务并保存完整站外备份。只读 API、酒店授权、登记历史及 Hostex 入站订单事件继续保留。

## 升级和回退

仅用于 V3。首次从 3.0.9 升级时，旧更新器拒绝 api 子目录。停写并做完整备份，解压部署 ZIP，把 hotel-v3 内的程序和 api 目录复制到 /arashi，保留原 private 并确保禁止外部访问。检查 PHP 8.1.34+、SQLite3、mbstring、fileinfo、zip、curl、HTTPS、Apache rewrite 和 Authorization 转发。先打开后台，事务迁移到 schema 2，旧记录建立版本 1，未知修改时间为 null，不创建历史通知。回退须停写，保留当前库副本，恢复配套的 3.0.9 程序和迁移前 private/migration-snapshots 快照及对应附件。已有新写入时先核对差异，直接恢复快照会丢失新记录。后台整库恢复会清除对接授权及队列，重新配置并全量核对。

在后台逐房源核对本地 ID 和外部系统的映射，不能根据列表顺序推断。

v3.1.4 在 www、public_html、htdocs、httpdocs 的同级按安装路径自动创建 .arashi- 开头的私有目录，首次生成时创建。迁移或改路径时请安全转移密钥。显式配置优先。其他布局请将 ARASHI_SECRET_DIR 在 Web PHP 和 CLI 同时指向 Web 根之外的同一绝对目录，仅运行账户可读写，权限 0700。开启 API，勾选姓名权限及房源生成 Token，轮换时创建新 Token 切换后撤销旧 Token。禁止代理或调试日志记录凭据、正文及查询串。

## 只读查询

    GET /arashi/api/v1/registrations?registration_id=demo-001
    Authorization: Bearer <API_TOKEN>

    GET /arashi/api/v1/registrations?hotel_id=2&check_in=2027-01-10&check_out=2027-01-13&page=1&limit=50
    Authorization: Bearer <API_TOKEN>

示例响应节选

    {"success":true,"version":"1.0","total":2,"page":1,"limit":50,"has_more":false,"data":[{"registration_id":"demo-001","revision":1,"guest_count":2,"guest_names":["Example Mei Lin","Example Kai Lin"]},{"registration_id":"demo-002","revision":1,"guest_count":1,"guest_names":["Example Hana Cho"]}]}

每 Token 每分钟 120 次。入住及退房日可以单独查，东京日期精确匹配。ID 不存在或不可见返回 404。普通列表仅有效记录。错误包含 error.code 和 error.request_id。空结果或失败不能直接催填。

增量使用 hotel_id 和 updated_since=2027-01-01T00%3A00%3A00%2B09%3A00，含边界。limit 默认 50 最大 100。按不可变 sequence 排序，total 为版本条目数。翻页固定所有条件及首次 snapshot，递增 page。完成后持久化每房源 snapshot，下一轮以 after 传入，保持原时间下界，去掉 snapshot 并从第 1 页开始。按 registration_id 和 revision 去重。superseded 表示旧版本，仅保留定位，按 ID 取最新事实。deleted 含 deleted_at，moved 表示移出授权范围，均清除旧计数。对 previous 和当前住宿期分别重查。整库恢复后重置游标。

## 验证及发布

PHP CLI 在 PATH，Python 3.11+ 安装 cryptography 和 requests 后从仓库根目录执行

    python -m unittest discover -s hotel-v3/tests -v
    python hotel-v3/tests/secret_dir.py
    python hotel-v3/tests/token_delete.py
    php hotel-v3/tests/targets.php
    python hotel-v3/tests/run.py
    php tools/build-release-v3.php
    python tools/test-upgrade.py release/v3/online-v3-4.0.0

run.py 使用隔离 SQLite 验证登记查询、授权、增量版本及事务回滚。生产定时任务和 Hostex 同步需单独验证。