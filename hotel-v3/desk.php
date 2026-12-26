<?php
declare(strict_types=1);

function desk_text(string $zh,string $ja,string $en): string {
    global $lang;
    return match($lang){'ja'=>$ja,'en'=>$en,default=>$zh};
}

function desk_modes(): array {
    return [
        'arrival'=>desk_text('到店','到着','Arrivals'),
        'departure'=>desk_text('退房','出発','Departures'),
        'stay'=>desk_text('在住（不含退房日）','滞在中（出発日を除く）','Staying overnight'),
        'related'=>desk_text('全部相关（含退房日）','関連する全件（出発日を含む）','All including departure'),
    ];
}

function desk_date_filter(string $start,string $end,string $mode,array &$params): string {
    if($start===''&&$end==='')return '';
    if($end==='')$end=$start;
    foreach([$start,$end] as $day){
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$day);
        if(!$dt||$dt->format('Y-m-d')!==$day||$end<$start)return ' AND 0';
    }
    $params['d1']=$start.'T00:00';
    $params['d2']=$end.'T23:59';
    return match($mode){
        'arrival'=>' AND b.arrival BETWEEN :d1 AND :d2',
        'departure'=>' AND b.departure BETWEEN :d1 AND :d2',
        'stay'=>desk_overnight($params,$start),
        default=>' AND b.arrival<=:d2 AND b.departure>=:d1',
    };
}
function desk_overnight(array &$params,string $day): string {
    $params['d1']=$day.'T23:59';
    return ' AND b.arrival<=:d2 AND b.departure>:d1 AND substr(b.arrival,1,10)<substr(b.departure,1,10)';
}
function desk_filters(array $filters): void {
    $today=new DateTimeImmutable('today');
    $quick=[
        [desk_text('今天','今日','Today'),$today,$today],
        [desk_text('明天','明日','Tomorrow'),$today->modify('+1 day'),$today->modify('+1 day')],
        [desk_text('本周','今週','This week'),$today->modify('monday this week'),$today->modify('sunday this week')],
        [desk_text('本月','今月','This month'),$today->modify('first day of this month'),$today->modify('last day of this month')],
    ]; ?>
    <div class="quick-links"><?php foreach($quick as [$label,$first,$last]): ?>
      <a href="?<?= e(http_build_query(['date'=>$first->format('Y-m-d'),'end'=>$first==$last?'':$last->format('Y-m-d')]+$filters)) ?>"><?= e($label) ?></a>
    <?php endforeach; ?><a href="?<?= e(http_build_query(['date'=>'','end'=>'','q'=>'','flag'=>'']+$filters)) ?>"><?= desk_text('重置','リセット','Reset') ?></a></div>
    <div class="grid">
      <label class="field"><?= desk_text('登记状态','登録状況','Record status') ?><select name="flag"><?php foreach(desk_flags() as $key=>$label): ?><option value="<?= $key ?>" <?= $filters['flag']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label class="field"><?= desk_text('日期类型' ,'日付の種類','Date type') ?><select name="mode"><?php foreach(desk_modes() as $value=>$label): ?><option value="<?= $value ?>" <?= $filters['mode']===$value?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label class="field"><?= desk_text('日期','日付','Date') ?><input type="date" name="date" value="<?= e($filters['date']) ?>"></label>
      <label class="field"><?= desk_text('至（可选）','終了日（任意）','Through (optional)') ?><input type="date" name="end" value="<?= e($filters['end']) ?>"></label>
    </div>
    <?php
}

// A fixed vocabulary keeps free text, guest details, search terms and secrets out of the log.
function desk_actions(): array {
    return [
        'setup'=>'创建管理员|管理者作成|Set up','login'=>'登录|ログイン|Sign in','logout'=>'退出|ログアウト|Sign out',
        'save_system_name'=>'系统名称|システム名|System name','settings'=>'酒店设置|施設設定|Property settings',
        'add_hotel'=>'新增酒店|施設作成|Add property','save_hotel'=>'修改酒店|施設変更|Edit property',
        'deactivate_hotel'=>'停用酒店|施設無効化|Disable property','activate_hotel'=>'启用酒店|施設有効化|Enable property',
        'delete_hotel'=>'删除酒店|施設削除|Delete property','password'=>'修改密码|パスワード変更|Change password',
        'edit'=>'编辑登记|登録編集|Edit registration','add_roster_guest'=>'补录同行者|同行者追加|Add guest',
        'manage_files'=>'上传或替换附件|添付更新|Upload or replace file','assign_file'=>'分配附件|添付割当|Assign file',
        'delete_file'=>'删除附件|添付削除|Delete file','delete'=>'删除登记|登録削除|Delete registration',
        'restore'=>'恢复登记|登録復元|Restore registration','purge'=>'彻底删除|完全削除|Purge registration',
        'records_csv'=>'登记 CSV|登録 CSV|Records CSV','roster_xlsx'=>'名簿 Excel|名簿 Excel|Roster Excel',
        'monthly_xlsx'=>'月报 Excel|月報 Excel|Monthly Excel','backup_settings'=>'备份设置|バックアップ設定|Backup settings',
        'download_backup'=>'下载备份|バックアップ取得|Download backup','restore_backup'=>'恢复备份|バックアップ復元|Restore backup',
        'backup_extra'=>'高级备份操作|詳細バックアップ操作|Advanced backup operation',
        'install_update'=>'安装更新|更新適用|Install update','integration_settings'=>'对接设置|連携設定|Integration settings',
        'integration_token'=>'生成令牌|トークン作成|Issue token','integration_secret'=>'更新密钥|シークレット変更|Update secret',
        'integration_revoke'=>'撤销令牌|トークン失効|Revoke token','integration_delete_token'=>'删除令牌|トークン削除|Remove token',
        'integration_retry'=>'补发|再送|Retry','integration_test'=>'测试连接|接続テスト|Test delivery',
        'integration_retention'=>'投递记录保留期|配信履歴保存期間|Delivery retention',
        'orders_import'=>'导入订单|予約取込|Import reservations','orders_clear'=>'清除快照|予約データ消去|Clear snapshot',
    ];
}
function desk_log(string $action,?int $hotel=null,?int $subject=null,string $outcome='ok',?array $actor=null): void {
    if(!isset(desk_actions()[$action]))return;
    try{
        $actor??=rows('SELECT id,username FROM admins WHERE id=:id',['id'=>(int)($_SESSION['admin_id']??0)])[0]??null;
        if(!$actor)return;
        query('INSERT INTO admin_audit (occurred_at,admin_id,operator,action,hotel_id,subject,outcome)
            VALUES(:at,:id,:operator,:action,:hotel,:subject,:outcome)',compact('action','hotel','subject','outcome')+
            ['at'=>date('c'),'id'=>$actor['id'],'operator'=>$actor['username']]);
    }catch(Throwable){error_log('Hotel: audit write failed');$_SESSION['audit_failed']=true;}
}
function desk_audit():void {
    require_admin();
    $names=desk_actions();$limit=30;
    $total=(int)rows('SELECT count(*) n FROM admin_audit')[0]['n'];
    $pages=max(1,(int)ceil($total/$limit));$page=min($pages,max(1,(int)($_GET['page']??1)));
    echo '<section class="card"><h2>'.desk_text('操作日志','操作履歴','Activity log').'</h2><p class="help">'.desk_text('编号为系统内部 ID。下载记录表示请求，不代表设备已保存。','番号は内部 ID。ダウンロード履歴は要求のみを示します。','Internal IDs. Download entries indicate requests, not receipt.').'</p>';
    foreach(rows('SELECT * FROM admin_audit ORDER BY id DESC LIMIT :n OFFSET :start',['n'=>$limit,'start'=>($page-1)*$limit]) as $item){
        $title=desk_text(...explode('|',$names[$item['action']]??'—|—|—'));
        echo '<div class="activity"><div><strong>'.e($title).'</strong> · '.e($item['operator']).' #'.(int)$item['admin_id'];
        if($item['hotel_id'])echo ' · '.desk_text('酒店','施設','Property').' #'.(int)$item['hotel_id'];
        if($item['subject'])echo ' · ID '.(int)$item['subject'];
        if($item['outcome']==='error')echo ' · '.desk_text('失败','失敗','Failed');
        echo '</div><time>'.e(date('Y-m-d H:i:s',strtotime($item['occurred_at']))).' JST</time></div>';
    }
    desk_pages('audit','page',$page,$pages);echo '</section>';
}
function desk_pages(string $view,string $key,int $page,int $pages,array $extra=[]):void {
    echo '<nav class="pagination">';
    foreach([-1=>'上一页',1=>'下一页'] as $delta=>$label){
        $next=$page+$delta;
        if($next>0&&$next<=$pages)echo '<a class="button secondary" href="?'.e(http_build_query(['view'=>$view,$key=>$next]+$extra)).($view==='integration'?'#queue':'').'">'.e(t($label)).'</a>';
    }
    echo '<span>'.$page.' / '.$pages.'</span></nav>';
}

function desk_flags():array {
    return [''=>desk_text('全部记录','全件','All records'),
        'ready'=>desk_text('基本资料齐全','基本情報あり','Basic fields complete'),
        'missing'=>desk_text('资料待补','記入不足','Incomplete'),
        'duplicate'=>desk_text('疑似重复','重複候補','Possible duplicates')];
}
function desk_flag_sql(string $flag):string {
    $missing="(b.guest_count<>(SELECT count(*) FROM guests g WHERE g.booking_id=b.id)
        OR EXISTS(SELECT 1 FROM guests g WHERE g.booking_id=b.id AND (
            trim(g.name)='' OR trim(g.contact)='' OR trim(g.nationality)='' OR trim(g.address)=''
            OR g.age IS NULL OR g.sex='' OR g.previous_place='' OR g.next_place='' OR g.passport_mode=''
            OR (g.passport_mode='copy' AND NOT EXISTS(SELECT 1 FROM files f WHERE f.guest_id=g.id)))))";
    // Same hotel + dates + a shared name is a review hint, never an automatic merge.
    return match($flag){
        'missing'=>$missing,'ready'=>"NOT $missing",
        'duplicate'=>"EXISTS(SELECT 1 FROM bookings other JOIN guests x ON x.booking_id=other.id
            JOIN guests y ON y.booking_id=b.id AND lower(trim(x.name))=lower(trim(y.name))
            WHERE other.hotel_id=b.hotel_id AND other.deleted_at IS NULL AND other.id<>b.id
            AND other.arrival BETWEEN substr(b.arrival,1,10)||'T00:00' AND substr(b.arrival,1,10)||'T23:59'
            AND substr(other.departure,1,10)=substr(b.departure,1,10) AND trim(x.name)<>'')",
        default=>'1',
    };
}
function desk_home(int $selected): void {
    require_admin();
    $today=date('Y-m-d'); $tomorrow=date('Y-m-d',strtotime('+1 day'));
    $flags=desk_flags();$hotels=hotels();
    usort($hotels,static fn($a,$b)=>($b['id']===$selected)<=>($a['id']===$selected)); ?>
    <div class="desk-home">
    <div class="desk-title"><h1><?= desk_text('今日概览','本日の概要','Today') ?></h1><time><?= e($today) ?> · JST</time></div>
    <p class="help"><?= desk_text('按预计日期统计登记组数，不代表订单或实际入住。点击数字查看明细。','予定日ごとの登録件数です。予約数や実績ではありません。件数から詳細へ。','Registration groups by scheduled date, not reservations or actual arrivals. Select a count to inspect.') ?></p>
    <div class="desk-grid">
    <?php foreach($hotels as $h):
        $id=(int)$h['id'];
        $range="b.arrival BETWEEN :first AND :last";
        $numbers=rows("SELECT count(CASE WHEN $range THEN 1 END) arrival,
            count(CASE WHEN b.departure BETWEEN :first AND :last THEN 1 END) departure,
            count(CASE WHEN b.arrival BETWEEN :next AND :finish THEN 1 END) tomorrow,
            count(CASE WHEN $range AND ".desk_flag_sql('missing')." THEN 1 END) missing,
            count(CASE WHEN $range AND ".desk_flag_sql('duplicate')." THEN 1 END) duplicate
            FROM bookings b WHERE b.hotel_id=:hotel AND b.deleted_at IS NULL AND
            (b.arrival BETWEEN :first AND :finish OR b.departure BETWEEN :first AND :last)",
            ['hotel'=>$id,'first'=>$today.'T00:00','last'=>$today.'T23:59','next'=>$tomorrow.'T00:00','finish'=>$tomorrow.'T23:59'])[0];
        $numbers['ready']=$numbers['arrival']-$numbers['missing'];
        $labels=['arrival'=>desk_text('今日到店','本日到着','Arriving today'),'departure'=>desk_text('今日退房','本日出発','Leaving today'),
            'tomorrow'=>desk_text('明日到店','明日到着','Arriving tomorrow'),'ready'=>$flags['ready'],'missing'=>$flags['missing'],'duplicate'=>$flags['duplicate']]; ?>
        <section class="card property"><div class="desk-title"><h2><?= e($h['name']) ?></h2><a href="?view=records&amp;hotel_id=<?= $id ?>"><?= desk_text('全部记录','全件','All records') ?> ›</a></div>
        <?php if(!$h['active']): ?><p class="help"><?= desk_text('已暂停登记','受付停止中','Registration paused') ?></p><?php endif; ?>
        <div class="metrics"><?php foreach($labels as $key=>$label):
            $query=['view'=>'records','hotel_id'=>$id,'mode'=>$key==='departure'?'departure':'arrival','date'=>$key==='tomorrow'?$tomorrow:$today,'flag'=>isset($flags[$key])?$key:'']; ?>
            <a class="metric" href="?<?= e(http_build_query($query)) ?>"><span><?= e($label) ?></span><strong data-kpi="<?= $key ?>"><?= (int)$numbers[$key] ?></strong></a>
        <?php endforeach; ?></div>
        <?php $summary=orders_summary($id,$today); ?>
        <a class="desk-row" href="?view=orders&amp;hotel_id=<?= $id ?>"><span><?= desk_text('今日订单核对','本日の予約照合','Today’s bookings') ?></span><b><?php
        if($summary===null)echo desk_text('无有效快照','有効なデータなし','No current data');
        else echo desk_text('匹配 / 待核对 / 未登记','一致 / 要確認 / 未登録','Matched / Review / Missing').' '.(int)$summary['matched'].' / '.(int)$summary['review'].' / '.(int)$summary['missing']; ?> ›</b></a>
        </section>
    <?php endforeach; ?></div>
    <p class="help"><?= desk_text('第二行按今天到店统计。齐全仅检查必填字段和附件记录，不等于证件已审核。疑似重复请人工确认。','下段は本日到着分。必須項目と添付記録のみを確認。旅券や重複は目視でご確認ください。','Second row: today’s arrivals. Field and attachment entries only. Check documents and possible duplicates manually.') ?></p>
    <section class="card status-strip">
      <?php $pending=(int)rows('SELECT count(*) n FROM integration_outbox WHERE delivered_at IS NULL')[0]['n']; ?>
      <a class="desk-row" href="?view=integration#queue"><span>Webhook</span><b><?= integration_enabled('webhook')?desk_text('待投递','未配信','Pending'):desk_text('未开启 · 积压','無効 · 未配信','Off · Pending') ?> <?= $pending ?> ›</b></a>
      <a class="desk-row" href="?view=backup"><span><?= desk_text('最近自动备份','前回の自動バックアップ','Last automatic backup') ?></span><b><?= setting('auto_backup_error')!==''?desk_text('失败','失敗','Failed'):e(setting('auto_backup_last_time')?date('Y-m-d H:i',strtotime(setting('auto_backup_last_time'))):'—') ?> ›</b></a>
    </section></div><?php
}

function desk_trim_delivered(): void {
    $days=(int)setting('integration_retention');
    if(!in_array($days,[30,90,180,365],true))return;
    query('DELETE FROM integration_outbox WHERE id IN (SELECT id FROM integration_outbox
           WHERE delivered_at IS NOT NULL AND delivered_at<:cutoff AND locked_at IS NULL ORDER BY delivered_at LIMIT 200)',
           ['cutoff'=>date('c',strtotime("-$days days"))]);
}
function desk_queue_alert():void {
    $alerts=rows('SELECT count(*) n FROM integration_outbox WHERE delivered_at IS NULL AND (attempts>=6 OR failed_at IS NOT NULL OR created_at<:since)',
                 ['since'=>date('c',time()-900)])[0]['n'];
    if($alerts)echo '<a role="alert" class="notice error queue-alert" href="?view=integration#queue">Webhook · '.desk_text('失败或积压超过 15 分钟','失敗または15分以上未配信','Failed or pending over 15 minutes').' · '.(int)$alerts.' ›</a>';
}
function desk_queue(): void {
    require_admin();
    $states=[
        'pending'=>[t('待投递事件'),'delivered_at IS NULL'],
        'waiting'=>[desk_text('等待投递','待機中','Waiting'),'delivered_at IS NULL AND attempts<6'],
        'exhausted'=>[desk_text('已耗尽','上限到達','Exhausted'),'delivered_at IS NULL AND attempts>=6'],
        'sent'=>[desk_text('已成功','配信済み','Delivered'),'delivered_at IS NOT NULL'],
    ];
    $state=is_string($_GET['queue_state']??null)&&isset($states[$_GET['queue_state']])?$_GET['queue_state']:'pending';
    $where=$states[$state][1];
    $n=rows("SELECT count(*) n FROM integration_outbox WHERE $where")[0]['n'];
    $pages=max(1,(int)ceil($n/20));$page=max(1,min($pages,(int)($_GET['queue_page']??1)));
    $recent=rows("SELECT count(*) n,count(delivered_at) ok FROM integration_outbox WHERE created_at>=:start AND event_type<>'webhook.test'",['start'=>date('c',time()-7*86400)])[0]; ?>
    <h3 id="queue"><?= desk_text('近 7 天新事件送达率','直近7日間の新規イベント配信率','Delivery of events created in the last 7 days') ?> · <?= $recent['n']?number_format(100*$recent['ok']/$recent['n'],1).'%':'—' ?> (<?= $recent['ok'] ?>/<?= $recent['n'] ?>)</h3>
    <p class="help"><?= desk_text('不含测试。下方为最早可重试时间，需已配置自动补发，或手动重发。','テストを除く。次回は再送可能時刻です。自動再送の設定または手動再送が必要です。','Excludes tests. Next time is eligibility, not a guarantee. Configure automatic retries or resend manually.') ?></p>
    <div class="quick-links"><?php foreach($states as $key=>[$label]): ?><a <?= $state===$key?'aria-current="page"':'' ?> href="?view=integration&amp;queue_state=<?= $key ?>#queue"><?= e($label) ?></a><?php endforeach; ?></div>
    <?php foreach(rows("SELECT id,event_type,attempts,last_error,delivered_at,available_at,locked_at FROM integration_outbox WHERE $where ORDER BY id DESC LIMIT 20 OFFSET :offset",['offset'=>($page-1)*20]) as $item):
        $kind=$item['delivered_at']?'sent':($item['attempts']>=6?'exhausted':'waiting');
        $when=$item['delivered_at']?:$item['available_at'];
        $busy=$item['locked_at']&&strtotime($item['locked_at'])>time()-90; ?>
        <div class="activity" data-delivery="<?= $kind ?>"><div>#<?= (int)$item['id'] ?> · <?= e($item['event_type']) ?> · <?= (int)$item['attempts'] ?>/6<br>
        <?= e($busy?desk_text('发送中','配信中','In progress'):$states[$kind][0]) ?> <?= e($item['last_error']) ?>
        <?php if(!$busy && $kind!=='exhausted' && $when): ?><time><?= $kind==='waiting'?desk_text('可重试','再送可能','Eligible'):'' ?> <?= e(date('Y-m-d H:i',strtotime($when))) ?> JST</time><?php endif; ?></div>
        <?php if($kind!=='sent'&&!$busy): ?><form class="inline" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="integration_retry"><input type="hidden" name="event_row_id" value="<?= (int)$item['id'] ?>"><button><?= e(t('手动重发')) ?></button></form><?php endif; ?></div>
    <?php endforeach;
    desk_pages('integration','queue_page',$page,$pages,['queue_state'=>$state]); ?>
    <form class="actions" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="integration_retention">
    <label class="field"><?= desk_text('成功记录自动清理（天）','配信済み履歴の自動削除（日）','Delete delivered rows after (days)') ?>
    <select name="retention"><?php $retention=(int)setting('integration_retention'); foreach([0,30,90,180,365] as $days): ?><option value="<?= $days ?>" <?= $retention===$days?'selected':'' ?>><?= $days?:desk_text('不清理','削除しない','Keep all') ?></option><?php endforeach; ?></select></label>
    <button><?= e(t('保存')) ?></button></form><?php
}
