# 登记对接 v3.1.0

## 升级和回退

仅用于 V3。首次从 3.0.9 升级时，旧更新器拒绝 api 子目录。停写并做完整备份，解压部署 ZIP，把 hotel-v3 内的程序和 api 目录复制到 /arashi，保留原 private 并确保禁止外部访问。检查 PHP 8.1.34+、SQLite3、mbstring、fileinfo、zip、curl、HTTPS、Apache rewrite 和 Authorization 转发。先打开后台，事务迁移到 schema 2，旧记录建立版本 1，未知修改时间为 null，不创建历史通知。回退须停写，保留当前库副本，恢复配套的 3.0.9 程序和迁移前 private/migration-snapshots 快照及对应附件。已有新写入时先核对差异，直接恢复快照会丢失新记录。后台整库恢复会清除对接授权及队列，重新配置并全量核对。

核对网站 ID 1 嵐ホテル鶯谷、2 嵐ホテル大塚。Hermes 对应 Hostex 12815184、12815185。网站以实际酒店表为准，未自动重编号。

v3.1.4 在 www、public_html、htdocs、httpdocs 的同级按安装路径自动创建 .arashi- 开头的私有目录，首次生成时创建。迁移或改路径时请安全转移密钥。显式配置优先。其他布局请将 ARASHI_SECRET_DIR 在 Web PHP 和 CLI 同时指向 Web 根之外的同一绝对目录，仅运行账户可读写，权限 0700。后台外部系统对接生成独立 Secret，保存 HTTPS 公网域名和路径，单填域名自动补全 HTTPS 根路径，默认 443，可指定端口，只连接公网 IPv4，拒绝 IP 字面量、查询参数和重定向。开启 Webhook 后发送 webhook.test。开启 API，勾选姓名权限及房源生成 Token，轮换时创建新 Token 切换后撤销旧 Token。禁止代理或调试日志记录凭据、正文及查询串。

    * * * * * /usr/local/bin/php /home/ACCOUNT/www/arashi/integration_worker.php

Sakura CRON 按分钟执行，空队列正常等待最多约一分钟加网络耗时，每轮最多 20 条，积压可能更久。常驻调度可每秒调用同一命令。仅提交后可见，关闭期间的新变更仅供补查。仅 2xx 成功，失败后等待 1、5、15、30、60 分钟，之后后台手动重发。租约 90 秒。启用前核对已有积压的接收方。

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

PHP CLI 在 PATH，Python 3.11 安装 cryptography 后从仓库根目录执行

    python -m unittest discover -s hotel-v3/tests -v
    python hotel-v3/tests/run.py
    php tools/build-release-v3.php

run.py 使用临时 SQLite 和 PHP CLI 模拟请求，临时副本替换 DNS 固定地址连接本地 TLS 接收器，提前到期模拟补发。正式服务器路由、实际 CRON 和 Hermes 需另验。后续版本构建后只将 online-v3-X.Y.Z 下的 ZIP 和 latest.json 一次提交到 GitHub updates 分支。main 保存源代码。发布不会自动安装。
