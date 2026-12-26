# Hotel Registration V3

Current version: **3.5.0**. V3 is an independent, fresh installation. It does not import an existing application's database or records.

## 从 3.1.8 升级与验收

3.5.0 是一次累积更新，包含 3.1.9 修复、3.2 手机体验、3.3 订单核对、3.4 月报、3.5 日志和备份管理，不需要逐版安装。

1. 安排维护时段，暂停外部写入及队列任务。确认有数据库快照、附件和升级临时文件所需空间。保留网站目录、完整数据库、`private` 及站外对接密钥的受保护副本。旧版生成 ZIP 成功不等于可恢复：先在隔离副本演练，不要在正式网站试恢复。
2. 管理后台 → 系统更新 → 检查更新。确认版本、备份和恢复密钥后再安装。程序更新不会更改对接密钥或重发历史事件。首次请求先保存迁移前 SQLite 快照，再执行结构 2 → 3。数据库迁移失败时停止写入并查日志。
3. 检查概览、各酒店记录、原附件、管理员日志、月报及已配置的 Webhook，再恢复服务。**回退**时停写，保留新库和新附件；配套恢复旧程序、旧数据库和同期附件，单独核对迁移后的新增记录。`recovery.php` 只回退程序。网站搬迁或整库恢复不同于更新，恢复后应重配外部授权并重新对账。
4. 订单核对是可选项。对照源平台的完整有效订单，确认日期范围及房源再导入。没有有效快照不估算未登记数；核对结果不触发消息、开锁或订单修改。

## 后台使用

- 登录默认显示概览。今日到店、退房和明日到店按东京时间、预计日期和登记组数计；第二行仅针对今日到店。资料齐全指表单必填项及附件记录，不是证件真伪或实际到店证明。同房源、同住宿日期出现同名人员只提示复核，绝不自动合并。
- 登记记录可按到店、退房、在住（不含离店日）、全部相关（含离店日）查日期或区间，排序不再排除历史。CSV 按相同条件逐人导出。原本依赖包含退房日的日期筛选请显式使用 `mode=related`。对接程序请优先使用只读 API。
- 「更多」包含酒店设置、已删除、备份、更新、外部系统对接、操作日志、密码与退出。日志记录管理员、时间、动作和内部 ID；不记录住客正文、证件、搜索词、令牌或密码。下载日志表示请求，不代表文件已保存。日志保存在当前数据库，不因恢复旧备份覆盖。
- 月报用于经营核对；登记组数、实际住客、订单有不同口径。正式提交前仍需核对跨月、分开登记、取消、重复和实际住宿情况。

## Local use

The V3 application, database, and uploaded documents are stored under hotel-v3/private. First startup creates only the V3 schema and no hotel. Set the first administrator, then add the first hotel in Hotel management.

## Deployment

PHP **8.1.34 or later** is required, with SQLite3, Fileinfo, Mbstring, and ZIP extensions. PHP cURL is additionally required for online update checks; manual ZIP updates do not require cURL. Use HTTPS and allow PHP to write to private.

The deployment ZIP has a top-level hotel-v3/ directory. Put that directory at the desired URL location. For example, if the public URL should be /arashi/admin.php, the PHP files must end up directly in the server's /arashi/ directory, not /arashi/hotel-v3/.

## V3 database upgrades

The application version and V3 database schema version are separate. The current schema is version **3**. Version 3 adds a nullable submission fingerprint, an independent administrator activity log and report indexes. Existing registrations are not resubmitted. Release 3.1.0 added opt-in external integration tables through a forward-only, transactional migration. It does not backfill or transmit historical registration events.

For a future V3 schema change, increase APP_SCHEMA_VERSION and add every sequential, forward-only step to schema_migrations.php. Each step runs in a transaction. Before applying a step, V3 saves a private SQLite snapshot. Restoring an older V3-format backup applies the same registered V3 migration steps to a temporary copy before restore. Do not use this mechanism to import another application's data.

Sign in and open **External system integration → Webhook setup guide** for setup and troubleshooting. The source repository contains the API reference in INTEGRATION.md. Integration remains disabled until configured by an administrator.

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
