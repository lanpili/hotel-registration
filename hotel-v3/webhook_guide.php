<?php
// Read-only help. No direct route, settings, tokens or form controls.
if (!defined('HOTEL_ADMIN_GUIDE') || !function_exists('require_admin')) {
    http_response_code(404);
    exit;
}
require_admin();
$guideLocale = ['zh'=>0, 'ja'=>1, 'en'=>2][$lang] ?? 0;
$guideTitle = ['Webhook 设置指南', 'Webhook 設定ガイド', 'Webhook setup guide'][$guideLocale];
$guideIntro = [
    '首次设置请按 1–4 的顺序操作。已正常投递？无需重新生成密钥。',
    '初回は 1〜4 の順に設定します。配信中のシステムでは鍵を再生成しないでください。',
    'Start with steps 1–4. If delivery works, do not regenerate the secret.'
][$guideLocale];
$guideSteps = [
    [
        ['准备接收端，先保存地址', '受信先を用意して URL を保存', 'Prepare the receiver and save the URL'],
        ['这是登记网站向外发送通知的地址，不是登记表、管理页或 Hostex 消息入口。先按第 6 步部署接收端，确保有有效的 HTTPS 证书和公网 IPv4（A 记录），两端自动校时。',
         '登録サイトから通知を送る宛先です。登録フォーム、管理画面、Hostex のメッセージ受信先とは別です。先に手順 6 の受信側を準備し、公開 IPv4（A レコード）、HTTPS 証明書、両側の時刻同期を確認します。',
         'Use a dedicated receiver, not the guest form, admin page or Hostex message endpoint. Prepare step 6 first. Check public IPv4 (A record), HTTPS certificate and clock sync on both servers.'],
        ['首次设置时，先不勾选「启用 Webhook」。填写完整地址（例如 https://hooks.example.com/arashi/webhook），保留其他开关的原值，点「保存」再核对。只填域名会发到根目录。不能用 IP、查询参数、账号、片段或跳转。',
         '初回は Webhook をオフにし、他の設定は変えずに完全な URL（例 https://hooks.example.com/arashi/webhook）を入力して保存・再確認します。ドメインだけではルート宛てになります。IP、クエリ、認証情報、フラグメント、リダイレクトは不可です。',
         'On first setup leave Webhook off, preserve other switches, enter the full URL (e.g. https://hooks.example.com/arashi/webhook), save and recheck. A bare domain targets /. No IP literals, queries, credentials, fragments or redirects.']
    ],
    [
        ['配对 Webhook Secret', 'Webhook Secret を共有', 'Pair the Webhook Secret'],
        ['首次点击「生成/轮换 Webhook Secret」。只显示一次，请立即通过私密终端录入接收端。使用原样的 64 位文本，不要转为二进制或加换行。不要放在网址、聊天、截图或日志中。',
         '初回のみ Webhook Secret を生成し、一度だけ表示される 64 文字を安全な端末から受信側に登録します。バイナリに変換せず、改行も付けません。URL・チャット・画像・ログに残さないでください。',
         'Generate the secret once and transfer it privately to the receiver while visible. Use all 64 characters as text without hex decoding or newlines. Never include secrets in URLs, chats, screenshots or logs.'],
        ['生成按钮不是查看按钮。再次点击会替换现用密钥。轮换时同步更新接收端，再测试连接并检查积压。网站端密钥目录须在 Web 根目录之外，PHP 有读写权限；自定义 ARASHI_SECRET_DIR 时先创建绝对目录，Web 和 CLI 使用同一路径。',
         '再生成すると現在の鍵が置き換わります。受信側も更新し、テスト後に未配信を確認します。鍵の保存先は公開領域外で PHP が読み書きできる場所です。ARASHI_SECRET_DIR を指定する場合は事前に作成し、Web と CLI に同じ絶対パスを設定します。',
         'Generating again replaces the current key. Update the receiver, test and check the backlog. Use a PHP-writable directory outside the web root. If setting ARASHI_SECRET_DIR, create it first and use the same absolute path for PHP web and CLI.']
    ],
    [
        ['开启只读 API，授权要核对的酒店', '読み取り専用 API と対象施設を設定', 'Enable read-only API access'],
        ['只收通知可以跳过。要核对姓名和人数，勾选「启用只读 API」并保存。在「创建 API Token」勾选「允许读取全部入住人姓名」和所需酒店，核对每个 ID 后点「生成 Token」。只显示一次，单独交给核查程序，不要误填为 Secret。',
         '通知だけなら不要です。氏名と人数を照合するには、読み取り専用 API を有効にして保存します。Token 作成欄で全宿泊者の氏名の読み取りを許可し、必要な施設と ID を確認して発行します。一度だけ表示される Token は照合側に渡します。Secret とは別です。',
         'Skip for notifications only. To check names and counts, enable and save the read-only API. Under Create API Token allow reading guest names, select only the intended hotel IDs and generate. Save the one-time token separately for the verifier; it is not the Secret.'],
        ['用 HTTPS GET 查询下方示例路径，替换安装目录和登记编号。请求头用 Authorization: Bearer <API_TOKEN>。先核对 success、酒店、日期和总条数，再读完所有分页。换 Token 时先验证新授权，再撤销旧的。',
         '下記のパスと登録番号を置き換え、HTTPS GET と Authorization: Bearer <API_TOKEN> で照会します。success、施設、期間、総件数を確認し全ページを取得します。更新時は新しい Token を確認してから古いものを取り消します。',
         'Use HTTPS GET with Authorization: Bearer <API_TOKEN>. Replace the installation path and reference below. Check success, hotel, dates and total across all pages. Verify a replacement token before revoking the old one.']
    ],
    [
        ['启用、保存，再测试连接', '有効化・保存・接続テスト', 'Enable, save and test'],
        ['接收端就绪后，勾选「启用 Webhook」并保存。重新打开本页核对开关和地址，再点「测试连接」。保存本身不发送测试。webhook.test 只验签应答，不登记、不联系客人。',
         '受信準備ができたら Webhook を有効にして保存します。再度画面を開き、設定と URL を確認して「接続テスト」を押します。保存だけではテストされません。webhook.test は署名確認と応答のみで、登録・ゲスト連絡は行いません。',
         'Enable Webhook, save and reopen this page to verify the URL and switches. Click Test connection separately. For webhook.test verify the signature and acknowledge only. Never register or message a guest.'],
        ['核对 HTTP 2xx、「最近成功」时间、积压及接收端同一时间的验签日志。2xx 仅代表对方接受请求，不代表已匹配订单或客人已收到回复。正常登记保存后立即投递，无需网站 Cron。',
         'HTTP 2xx、最終成功時刻、未配信件数、受信側の署名検証時刻を照合します。2xx は受理のみで、予約照合や返信完了は意味しません。通常の登録は保存後すぐに送信され、サイト側の Cron は不要です。',
         'Compare HTTP 2xx, last success time, backlog and receiver verification logs. Acceptance does not prove a booking match or guest reply. Normal delivery follows a committed save without website Cron.']
    ],
    [
        ['验证登记与自动回复', '登録と自動返信の確認', 'Verify registration and replies'],
        ['在隔离环境关闭客人发信，用虚拟资料验证新增、修改、原样保存、软删除、恢复。原样保存不应多发。各事件只通知变更，不含姓名；删除、恢复及测试都不能直接触发回复。旧住宿期也要重新核查。',
         'ゲスト送信を止めたテスト環境で架空情報を使い、新規・編集・変更なしの保存・削除・復元を確認します。変更なしでは再送しません。通知に氏名は含みません。削除・復元・テストを直接返信の理由にせず、変更前の期間も再確認します。',
         'In staging with guest messaging off, test create, edit, unchanged save, soft delete and restore with fictitious data. An unchanged save must not emit again. Events omit names. Never reply directly to delete, restore or test events. Recheck any previous stay.'],
        ['自动回复由外部系统执行，不是本站开关。将网站酒店 ID 一一对应到 Hostex 房源 ID。Hermes 用只读 API 回查有效登记及同住宿期全部表单，对照唯一有效订单、完整会话、实际抵达日、退房日、预订人姓名和全部人数（含儿童、婴儿）。跨日要查预订日和实际抵达日。',
         '返信はサイト外で設定します。施設 ID と Hostex 物件 ID を対応付け、Hermes が読み取り専用 API で有効な登録を全件照会します。有効な予約が一つだけか、会話全体、実際の到着日、出発日、予約者名、乳幼児を含む全員の人数を照合します。日をまたぐ場合は予約開始日も確認します。',
         'Replies are configured outside this site. Map each hotel ID to its Hostex property ID. Hermes must read all active forms for the stay and check one valid booking, full thread, actual arrival, checkout, booker name and all guests including children and infants. Check both booked and actual arrival dates for late arrivals.'],
        ['其他条件全符时，可按既定规则用完整姓或名匹配（至少两个字母，中日韩姓名可匹配连续两字）；不能仅按姓名合并同名客人。核实全员完成后在原会话按客人语言确认一次。按订单去重，发送前重查，发送后回读。未齐、冲突、已回复、接口失败或发送结果不明都不自动发确认，交管理员核查。',
         '他の条件がすべて一致する場合に限り姓または名の一致を使います。同名だけで統合しません。全員の登録確認後、元の会話に同じ言語で一度だけ返信します。予約単位で重複を防ぎ、送信前後に再確認します。不足、矛盾、返信済み、障害、送信結果不明なら送信せず管理者が確認します。',
         'Only accept a matching name component when all other checks pass. Do not merge people just by name. Confirm once per booking in the original thread and guest language. Recheck before sending and read back afterwards. Hold incomplete, conflicting, already answered or uncertain cases for review.']
    ],
    [
        ['技术配置：Hermes 接收端与反向代理', '技術設定：Hermes 受信側とリバースプロキシ', 'Technical setup: Hermes receiver and proxy'],
        ['以下为独立适配器部署示例，不是网站内置服务。将已审核的接收程序和服务单元安装到接收主机。仅监听本机或可信内网；只授予验签密钥和持久队列写权限。核查程序单独保管只读 Token。已有配套安装工具时，在接收机私密终端执行下方命令；如工具缺失，先部署，勿在网站服务器执行。',
         '別途用意するアダプターの例です。監査した受信プログラムとサービスを受信ホストに配置し、ローカルまたは信頼する LAN のみで待ち受けます。受信側には署名鍵と永続キューへの書き込みだけを許可し、API Token は照合側で保管します。専用ツールを導入済みの場合のみ受信側の安全な端末で実行してください。',
         'This example uses a separate adapter, not bundled with the site. Install the reviewed receiver and service units on the receiving host. Bind only locally or on a trusted LAN. Limit the receiver to the signing secret and durable queue; keep the API token with the verifier. Run the example setup only on a private receiver terminal with the matching tools installed.'],
        ['在已有 HTTPS 虚拟主机加入下方 nginx 示例（同机代理；异机改为受防火墙保护的内网地址）。保留原始正文及四个请求头。先检查配置再重载。不要覆盖其他 /webhook 路由，不要把 Hermes 管理面板暴露到公网。',
         '既存の HTTPS サーバーに下の nginx 設定を追加します。別ホストの場合は保護された LAN 宛てに変更します。生の本文と 4 ヘッダーを保持し、検証後に再読み込みします。既存の /webhook を置換せず、Hermes 管理画面は公開しません。',
         'Add the nginx example inside the existing HTTPS server. For separate hosts use a firewalled private upstream. Preserve raw bytes and the four headers. Validate before reloading. Keep /webhook separate and never expose the Hermes dashboard.'],
        ['接收端校验时间戳（建议 ±300 秒），以 Secret 对「时间戳 + 英文句点 + 原始正文」计算 HMAC-SHA256，带 sha256= 前缀恒时比对。事件类型和 ID 必须与正文相同，按 event_id 去重。业务事件持久入队后返回 2xx，再唤醒 Hermes；不要等待订单查询完成。',
         '時刻差（目安 ±300 秒）を確認し、時刻・ピリオド・生の本文の順に連結して Secret で HMAC-SHA256 を計算します。sha256= を付け定時間比較し、本文とイベント名・ID を照合します。event_id で重複を排除し、永続化後に 2xx を返して Hermes を起動します。',
         'Check time skew (suggested ±300 s). Compute HMAC-SHA256 with the Secret over timestamp, a dot and raw bytes; compare sha256= plus lowercase hex in constant time. Match event and ID to the body, deduplicate by event_id and return 2xx after durable enqueue. Wake Hermes separately.']
    ],
    [
        ['投递失败与安全重发', '配信エラーと再送', 'Diagnose and retry'],
        ['域名错误先查公网 A 记录和端口。TLS 错误查证书链与域名；404/405 查路径与 POST；401 查密钥、签名头、正文和时钟。API 返回 401 查 Token 及 Authorization 转发；403 查 HTTPS、API 开关和酒店权限；429 降频后重试。',
         'DNS は公開 A レコードとポート、TLS は証明書とドメイン、404/405 はパスと POST、401 は署名鍵・ヘッダー・本文・時刻を確認します。API の 401 は Token と Authorization 転送、403 は HTTPS・有効化・施設権限を確認し、429 は間隔を空けます。',
         'Check public A records and ports for DNS issues, certificate chain and hostname for TLS, path and POST for 404/405, signing key, headers, body and clock for 401. For API 401 check token and Authorization forwarding; for 403 check HTTPS, enablement and hotel scope. Back off on 429.'],
        ['secret_unavailable 先查目录权限、open_basedir 和运行账号，不要直接轮换。curl_missing 需启用 PHP cURL。超时先查接收端是否已入队。投递失败不会撤销登记；排除故障后仅对相应待投递事件点「手动重发」。不要让客人重复登记。',
         'secret_unavailable は権限、open_basedir、実行者を確認し、安易に再生成しません。curl_missing は PHP cURL を有効化します。タイムアウト時は受信済みか確認します。失敗しても登録は残ります。復旧後、対象の未配信分のみ手動で再送します。再登録は不要です。',
         'For secret_unavailable check permissions, open_basedir and process identity before rotating. Enable PHP cURL for curl_missing. On timeout check the receiver queue first. Failed delivery does not undo registration. Fix the cause and manually retry only the affected pending item. Do not ask guests to resubmit.'],
        ['网站自动补发是可选项。先用本页投递状态中的 --check 命令检查配置，不会发送。确需补发时按服务器实际路径配置每分钟运行一次（去掉 --check）。最多尝试 6 次，失败间隔 1、5、15、30、60 分钟。最近失败时间是历史记录，是否仍积压请看待投递列表。',
         '自動再送は任意です。配信状況の --check は確認のみです。必要な場合だけ実際のパスで --check を外し毎分実行します。最大 6 回、再試行の間隔は 1、5、15、30、60 分です。過去の失敗時刻ではなく未配信一覧を確認してください。',
         'Automatic retries are optional. The --check command under delivery status does not send. If needed, schedule the actual command without --check every minute. Up to six attempts, with delays of 1, 5, 15, 30 and 60 minutes. A historical failure time is not a backlog; check pending events.']
    ]
];
$guideExamples = [
    3 => '/arashi/api/v1/registrations?registration_id=demo-001',
    5 => "registration.created · registration.updated\nregistration.deleted · registration.restored",
    6 => <<<'EXAMPLE'
# Hermes · Linux / systemd
/root/arashi-hook-setup
systemctl is-active arashi-hook.service arashi-wake.path
hermes cron list

# nginx · HTTPS server { ... }
location = /arashi/webhook {
    if ($request_method != POST) { return 405; }
    if ($args != "") { return 400; }
    client_max_body_size 16k;
    access_log off;
    proxy_pass_request_headers off;
    proxy_set_header Host $host;
    proxy_set_header Content-Type $content_type;
    proxy_set_header X-Arashi-Event $http_x_arashi_event;
    proxy_set_header X-Arashi-Event-ID $http_x_arashi_event_id;
    proxy_set_header X-Arashi-Timestamp $http_x_arashi_timestamp;
    proxy_set_header X-Arashi-Signature $http_x_arashi_signature;
    proxy_next_upstream off;
    proxy_cache off;
    proxy_pass http://127.0.0.1:9122;
}
EXAMPLE
];
?>
<section class="card integration setup-guide" id="webhook-guide">
<h2><?= e($guideTitle) ?></h2>
<p><?= e($guideIntro) ?></p>
<?php foreach ($guideSteps as $index=>$step): $number=$index+1; ?>
<details>
<summary><span><?= $number ?></span><?= e($step[0][$guideLocale]) ?></summary>
<?php foreach (array_slice($step,1) as $paragraph): ?>
<p><?= e($paragraph[$guideLocale]) ?></p>
<?php endforeach; ?>
<?php if (isset($guideExamples[$number])): ?><pre><code><?= e($guideExamples[$number]) ?></code></pre><?php endif; ?>
</details>
<?php endforeach; ?>
</section>
