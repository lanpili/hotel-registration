# Hotel Registration 4

**4.2.5**：所有已授权房源按房源 ID、订单及住宿编号独立处理。订单正式取消即静默停止行李寄存、门锁有效期调整、未登记提醒、登记确认及人数复核。保留历史，继续处理新咨询。空房答复须逐晚核对房态、渠道库存和限制。参考客户端不直接发信。

网站、后台三语说明与参考客户端按版本绑定。v4.2.5 仅配套 `relay-client-4.2.5.zip`，不查询独立更新源。升级网站后重新复制说明，先备份外部配置和队列，隔离核对版本、演练后再切换；不要覆盖定制机器人、清空历史或重复运行。

Current version: **4.2.5**. The application ID, installation folder and package prefixes retain `v3` for compatibility with installed updaters. Do not move the existing site. Hostex notifications are optional and disabled by default. See INTEGRATION.md before connecting a single consumer. Do not enable a second automatic responder.

## 从 3.1.8 / 3.5.0 / 3.5.1 / 3.6.0 / 3.7.0–3.7.4 升级与验收

**4.2 代表者登记**：Hostex 同步新建的 1–10 人订单及升级时尚无登记的有效同类订单使用一份团体表。由代表者填写所有住宿者（含儿童、婴儿），可调整申报人数。未完成时即使已经入住也能保存和继续。请私下发送专属链接，持有者均可跨设备访问未锁定资料，无需验证码。已保存证件不回显原件、不可移除，只能追加；有证件的位置不可直接减掉，遇到人员替换请联系管理员。全员提交后锁定，管理员可在登记记录逐笔开放，重新提交后再次锁定。原记录、附件与修订历史随备份保存。

固定链接不读取历史。已有分批记录、超过 10 人的新订单和普通第三方 API 邀请沿用原流程。已取消或已到预订退房日东京时间 11:00 的链接失效；上游改期或取消须先同步到本地。换发链接会立即使旧链接失效，核对 Hostex 同步结果后由管理员私发。升级前请停写并备份程序、数据库和附件；结构 6 不能仅靠覆盖旧程序回滚。

4.2.5 使用主数据库结构 6。保留原订单链接与登记关联。旧登记直查和通知领取接口已停用；升级网站不会自动替换外部机器人。请在「系统设置 → 外部系统对接」重新复制接入说明；先停止旧消费者，再启用新版，不能让两套程序同时回复。通知地址可直接读取明文标识，仅将完整说明交给可信 AI。无需登记网站密钥，Hostex 凭据仍须独立安全配置。

1. 安排维护时段，暂停外部写入及队列任务。确认有数据库快照、附件和升级临时文件所需空间。保留网站目录、完整数据库、`private` 及站外对接密钥的受保护副本。旧版生成 ZIP 成功不等于可恢复：先在隔离副本演练，不要在正式网站试恢复。
2. 管理后台 → 系统更新（新版在系统设置中） → 检查更新。确认版本、备份和恢复密钥后再安装。旧通用通知不会重发。结构 2 到 5 的旧库在首次请求时先保存迁移前 SQLite 快照，再逐步迁移至 6。数据库迁移失败时停止写入并查日志。
3. 检查各酒店记录、原附件、住宿者名簿、管理员日志及已配置的 Hostex 订单通知，再恢复服务。**回退**时停写，保留新库和新附件；配套恢复旧程序、旧数据库和同期附件，单独核对迁移后的新增记录。`recovery.php` 只回退程序。网站搬迁或整库恢复不同于更新，恢复后应重配外部授权并重新对账。
4. 不再接收订单快照。如曾自行配置计划任务，请先停止调用 `orders_import.php`。更新器覆盖三个旧入口并停用其功能，不删除历史私有快照、登记、附件和操作日志。订单匹配与提醒由外部系统负责。

## 后台使用

- 登录后直接进入登记记录。没有酒店时进入酒店管理。主导航依次为登记记录、住宿者名簿、酒店管理和系统设置。已删除记录及更多筛选在登记页。同房源、同住宿日期出现同名人员只提示复核，不自动合并。
- 登记记录可按到店、退房、在住（不含离店日）、全部相关（含离店日）查日期或区间，排序不再排除历史。CSV 按相同条件逐人导出。原本依赖包含退房日的日期筛选请显式使用 `mode=related`。仅在管理后台核对个人资料。
- 「系统设置」包含系统名称、备份、更新、外部系统对接、操作日志、密码与退出。日志记录管理员、时间、动作和内部 ID；不记录住客正文、证件、搜索词、令牌或密码。下载日志表示请求，不代表文件已保存。日志保存在当前数据库，不因恢复旧备份覆盖。
- 3.6.0 移除月度统计及其 Excel 导出。登录后，原月报和下载链接会打开登记记录，不再生成文件。历史导出日志、登记数据、名簿、CSV 导出和每月自动备份不受影响。升级包保留空壳 `monthly.php`，用于覆盖旧版文件。

## 订单专属登记（可选）

- 线下预约沿用酒店原链接。原有独立邀请系统可继续使用 `invitation_api.php`，新安装请在「系统设置 → 外部系统对接」启用内置 Hostex 模块。无需另设服务器。先核对房源映射和权限，再配置 Webhook 和定时任务。Hostex 负责向住客发消息。
- 同页的虚拟登记测试与正式记录、名簿及对外同步隔离。链接 24 小时后失效，也可手动清除。只用虚构资料，不要输入真实凭据或证件。详见 [对接指南](INTEGRATION.md)。
- `?r=…` 在原安装目录打开，不需要第三方短网址服务。网站目录应以 `index.php` 为默认页。通过 HTTPS 分发给对应同组住客，不要公开、在统计工具中收集或在日志中保留完整查询串。持有链接的人员可以登记，链接本身不是身份认证。禁止缓存登记页及提交响应。
- 自动选择酒店、预填订单日期和人数。客人可以修改日期、分次提交同行人；不回写原订单。请勿重复填写已经登记的人。登记进度表示已登记人数，不证明所有人的身份已经核验或已到店。
- 住宿日期在登记记录和名簿中只展示一套；申报前请修正变更、排除取消和未入住的登记。停用链接并不等于删除登记。名簿以有效登记为依据，不代表渠道订单总量。
- 授权查询登记详情可另取 `source`、`order_id` 和 `status`，不返回邀请凭证。`arrival_at`、`departure_at` 表示登记日期时间，不作为已到店或已退房的证明。外部系统应按登记编号回查后处理，不要因为日期变化丢弃关联。

## 住客语言与链接

每家酒店继续使用固定链接，默认店为 `index.php`，其他店为 `index.php?hotel=<slug>`。无需导入订单或创建不同语言的链接。按以下优先级选择语言：手动选择（同一站点目录的浏览器 Cookie，180 天，仅语言码）→ `lang` 参数 → 浏览器 `Accept-Language` 中权重最高的受支持语言 → 英语。支持简中、繁中、日语、英语、韩语。`zh-Hant`、港澳台默认繁中，`zh-Hans` 优先简中。后台语言独立，发送登记时使用表单显示语言。

普通链接切换前会尝试保存已编辑的文字草稿。专属链接不暂存个人资料或证件，仅在当前标签页暂存待核实的回执凭据。新版 ZIP 恢复时保留备份中的专属码。旧格式恢复会换发；网址变更时重新核对并更新外部链接。未选择暂存证件时，请按提示重新选择附件；不要在共用设备勾选证件暂存。浏览器禁用 Cookie 后不保证记住选择。
## Local use

The V3 application, database, and uploaded documents are stored under hotel-v3/private. First startup creates only the V3 schema and no hotel. Set the first administrator, then add the first hotel in Hotel management.

## Deployment

PHP **8.1.34 or later** is required, with SQLite3, Fileinfo, Mbstring, and ZIP extensions. PHP cURL is additionally required for online update checks; manual ZIP updates do not require cURL. Use HTTPS and allow PHP to write to private.

The deployment ZIP has a top-level hotel-v3/ directory. Put that directory at the desired URL location. For example, if the public URL should be /arashi/admin.php, the PHP files must end up directly in the server's /arashi/ directory, not /arashi/hotel-v3/.

## V3 database upgrades

The application version and V3 database schema version are separate. The current schema is version **6**. It adds group drafts, pending documents and history. Schema 5 removes the legacy outbound queue and its settings. Version 4 adds optional order invitations and a nullable association for each registration. Version 3 adds a nullable submission fingerprint, an independent administrator activity log and report indexes. Existing registrations are not resubmitted. Release 3.1.0 added opt-in external integration tables through a forward-only, transactional migration. It does not backfill or transmit historical registration events.

For a future V3 schema change, increase APP_SCHEMA_VERSION and add every sequential, forward-only step to schema_migrations.php. Each step runs in a transaction. Before applying a step, V3 saves a private SQLite snapshot. Restoring an older V3-format backup applies the same registered V3 migration steps to a temporary copy before restore. Do not use this mechanism to import another application's data.

3.7.4 移除通用出站 Webhook，旧通知设置和待发队列不再使用。升级前停用旧 integration_worker.php 计划任务并保存完整站外备份。4.1.0 停止提供登记资料直查及通知领取接口。保留登记历史、Hostex 入站事件和既有独立邀请对接。

使用站点账户每 5 分钟执行一次 `php /实际安装目录/hostex_worker.php`。CLI 和网站须使用兼容的 PHP 版本和相同的密钥目录。近期 7 天每小时核对，未来一年每天东京时间 03:00 起分段补漏。任务拥堵或失败时可能延后。访问后台不再驱动同步。最近运行仅表示 CLI 启动，不等于所有任务成功。升级不会替你安装定时任务。

## Backups and Sakura CRON

Full backups include the database, hotel settings, administrator hashes, and uploaded passport files. Automatic, pre-restore and plain ZIP files are **not encrypted**. For encrypted downloads choose the .hbk option (requires PHP Sodium) and store the passphrase separately. Never put downloads in a public web directory. Keep an off-site copy. Rehearse recovery in an isolated test site only.

For a multipart download, save every numbered part from one export. Select all parts together in the restore panel, provide the passphrase if encrypted, check the preview, then confirm restoration separately. A successful preview is not a restore. Volumes address HTTP transfer limits only. The unpacked limit is 512 MiB in total, 64 MiB for SQLite, 10 MiB per attachment. If over these limits, stop writes and plan a coordinated file-level backup and restore of the site, database, attachments and separate keys, not a partial ZIP. The current audit trail is preserved during application restore. Refresh the reservation input after restore.

If IndexedDB is unavailable, only a pending signed lookup is kept in sessionStorage for this tab, not form entries or documents. Keep the tab open until confirmation. When both browser stores are unavailable, submitting is blocked to avoid an untraceable retry.

The backup schedule in the admin page runs when an administrator visits the site. To ensure backups run when nobody visits, configure Sakura CRON to call maintenance.php. Example for this installation:

    /usr/local/bin/php /home/ACCOUNT/www/arashi/maintenance.php 1> /dev/null 2>&1

Verify the physical path in Sakura's file manager and adjust it if needed. A daily run at **03:00 Japan time** works for daily, weekly, or monthly backup settings; V3 creates an archive only when the selected period is due. In Sakura's schedule fields use minute 0, hour 3, day *, month *, and all weekdays. Do not set both hour and minute to *, which runs too frequently. maintenance.php only runs from the command line.

Automatic backups are retained by count, not by total disk usage. Monitor server capacity when many hotels or documents are stored.

## Guest privacy and search

Drafts use IndexedDB on this browser. Text is saved locally; document storage is opt-in. Expiry is checked when opening a draft, not by an always-running timer. Do not use a shared device. Clear the draft before leaving. A submitted form and a matched external reservation are separate events.

Record search uses substring matching for names, passport numbers, contacts, and references. It is suitable for ordinary small-to-medium SQLite installations; very large datasets may need a full-text search index.

The public form includes a low-friction honeypot against simple automated spam. It does not impose a strict per-IP quota because many guests may share a hotel network; persistent abuse may require hosting-level rate limiting.

## V3 updates

Use only an authorized distribution channel. A private repository does not permit anonymous downloads. The admin page also accepts a trusted backend update ZIP.
See INTEGRATION.md in the source repository for the first upgrade and release instructions.
## 4.2.1 · 更换主机或路径

1. 暂停写入和旧主机定时任务。备份页选择生成单一 ZIP，或在服务器上立即保存并下载。普通 ZIP、分卷均不加密，含管理员密码散列、证件、草稿和有效链接，切勿放在公共目录。请在 Web 服务器层禁止访问 private/，并从未登录的浏览器验证拒绝访问。保留独立站外副本。自动备份按设定份数轮换，手工及恢复前副本另行管理。
2. 新机安装同版或兼容新版，初始化管理员，进入备份页，上传 ZIP 或齐全的分卷。旧 HBK 仍须原密码及 Sodium。核对预检版本、日期、酒店、记录、附件及完整性后再确认。恢复会覆盖当前资料而非合并，完成后以备份中的管理员账号登录。仅导入可信来源。
3. 对照正式记录、名簿、草稿、证件和修订。恢复会回到备份时的邀请状态，复核此后取消、过期或换发的链接。若更换域名或路径，旧网址不会自动跳转；核实公开地址及房源映射，重新授权外部服务，复核专属链接、AI 通知和任务后只开启一套同步。网站原地在线升级与导入备份不同。
