# 登记对接 v3.5.0

与 3.1.8 保持相同的 API 版本和 Webhook 格式。订单快照是独立可选输入，见 [ORDERS.md](ORDERS.md)。切勿把 API Token、证件或订单文件写进公开仓库。新版后台日期查询默认为到店，历史包含离店日的模式为 `mode=related`，只读 API 没有改变。

外部系统对接页可按待投递、等待、耗尽、已成功分页。近七天送达率按期间新建且已送达的非测试事件数 / 同期新建非测试事件总数计算。显示可重试时刻，并不代表已启用 Cron。后台提示曾失败未送达或积压超过 15 分钟的事件。成功记录默认永久保留；手动选 30 / 90 / 180 / 365 天后，概览、对接页或普通 CLI worker 每次至多清理 200 条过期已成功事件，不删除失败记录、增量版本或住客资料。`--check` 不会清理队列。

3.1.8 可直接在线更新到 3.5.0，见 README 的停写、备份、迁移与回退步骤。以下 3.0.9 说明是历史迁移路径，当前目标结构是 **3**，不是 2。

配置入口：管理员登录 → 外部系统对接 → Webhook 设置指南。按第 1–4 步完成首次设置，第 5–7 步说明自动回复核验、接收端与代理、故障和补发。指南仅在后台渲染；接收端程序和订单系统需单独部署。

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

HTTPS POST application/json。registration.created、registration.updated、registration.deleted、registration.restored 的 data 只含登记 ID、版本、网站房源、入住退房日期、实际人数及可选 previous。X-Arashi-Event 和 X-Arashi-Event-ID 与正文一致。验证 X-Arashi-Timestamp 的 Unix 秒时间窗（建议 300 秒），计算 hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret)，加 sha256= 前缀后恒时比较 X-Arashi-Signature。按 event_id 幂等处理，重试保留原始正文并重新签名。webhook.test 只应答。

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
    python tools/test-upgrade.py release/v3/online-v3-3.5.0

run.py 使用临时 SQLite 和 PHP CLI 模拟请求，临时副本替换 DNS 固定地址连接本地 TLS 接收器，提前到期模拟补发。正式服务器路由、实际 CRON 和 Hermes 需另验。后续版本构建后只将 online-v3-X.Y.Z 下的 ZIP 和 latest.json 一次提交到 GitHub updates 分支。main 保存源代码。发布不会自动安装。
