<?php
function sandbox_fields(array $order): void {
    field('到达时间','arrival',$order['arrival'],'date',true);
    field('离开时间','departure',$order['departure'],'date',true);
    field('入住人数','guest_count',(string)$order['guest_count'],'number',true);
}
function sandbox_panel(): void {
    sandbox_lock();
    $tr='sandbox_text';
    ?>
    <section class="card"><h2><?= $tr('虚拟订单测试','仮想予約テスト','Virtual orders') ?></h2>
    <p><?= $tr('仅限模拟资料，禁止上传。可分批登记，每批最多10人。链接24小时后失效。','架空データ専用・添付不可。1回10名まで分割登録可能。リンクは24時間有効です。','Synthetic data only. No uploads. Split parties into submissions of up to 10. Links expire after 24 hours.') ?></p>
    <form method="post"><?= csrf_field() ?><div class="grid">
    <label class="field"><?= $tr('酒店','ホテル','Hotel') ?><select name="hotel_id" required>
    <?php foreach(hotels() as $h): ?><option value="<?= (int)$h['id'] ?>" <?= $h['id']===current_hotel()['id']?'selected':'' ?>><?= e($h['name']) ?></option><?php endforeach; ?>
    </select></label>
    <?php sandbox_fields(['arrival'=>date('Y-m-d'),'departure'=>date('Y-m-d',strtotime('+1 day')),'guest_count'=>2]); ?>
    </div><button name="action" value="sandbox_create"><?= $tr('创建虚拟订单','仮想予約を作成','Create virtual order') ?></button></form></section>
    <?php foreach(sandbox_dirs() as $token=>$dir):
        $copy=new SQLite3($dir.'/hotel.sqlite',SQLITE3_OPEN_READONLY);
        $order=$copy->querySingle('SELECT i.*,h.name FROM invitations i JOIN hotels h ON h.id=i.hotel_id',true);
        $done=(int)$copy->querySingle('SELECT SUM(guest_count) FROM bookings');
        $copy->close();
        $url=explode('?',hotel_url(['id'=>$order['hotel_id'],'slug'=>'demo']))[0].'?demo='.$token;
        ?>
        <section class="card"><h3><?= e($order['name']) ?> · <?= $done ?>/<?= (int)$order['guest_count'] ?></h3>
        <p><?= $tr('过期时间','有効期限','Expires') ?>: <?= date('Y-m-d H:i',$order['expires_at']) ?> JST</p>
        <?php if($order['status']==='active'): ?>
        <a href="<?= e($url) ?>" target="_blank" rel="noreferrer" style="overflow-wrap:anywhere"><?= e($url) ?></a>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
        <div class="grid"><?php sandbox_fields($order); ?></div>
        <button name="action" value="sandbox_reschedule"><?= $tr('模拟改期','予約変更','Reschedule') ?></button>
        <button class="secondary" name="action" value="sandbox_cancel" formnovalidate><?= $tr('模拟取消','予約取消','Cancel order') ?></button></form>
        <?php else: echo $tr('已取消','キャンセル済み','Cancelled'); endif; ?></section>
    <?php endforeach; ?>
    <form method="post"><?= csrf_field() ?><button class="danger" name="action" value="sandbox_cleanup"><?= $tr('清除全部测试数据','テストデータを全削除','Clear all test data') ?></button></form>
    <?php
}
