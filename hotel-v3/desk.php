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
        'arrival'=>' AND b.stay_in BETWEEN :d1 AND :d2',
        'departure'=>' AND b.stay_out BETWEEN :d1 AND :d2',
        'stay'=>desk_overnight($params,$start),
        default=>' AND b.stay_in<=:d2 AND b.stay_out>=:d1',
    };
}
function desk_overnight(array &$params,string $day): string {
    $params['d1']=$day.'T23:59';
    return ' AND b.stay_in<=:d2 AND b.stay_out>:d1 AND substr(b.stay_in,1,10)<substr(b.stay_out,1,10)';
}
function desk_filters(array $filters,int $count,string $hotelName): void {
    $deleted=$filters['view']==='deleted';
    $advanced=$filters['flag']!==''||$filters['mode']!=='arrival'||$filters['end']!==''||$filters['sort']!=='latest';
    $hotelId=(int)$filters['hotel_id']; ?>
    <form class="card record-tools" method="get" data-panel="records">
      <input type="hidden" name="view" value="<?= e($filters['view']) ?>">
      <div class="desk-title"><h2><?= e(t($deleted?'已删除记录':'登记记录')) ?></h2>
        <a href="?view=<?= $deleted?'records':'deleted' ?>&amp;hotel_id=<?= $hotelId ?>"><?= e(t($deleted?'登记记录':'已删除记录')) ?></a>
      </div>
      <div class="grid filter-main">
        <label class="field"><?= e(t('选择酒店')) ?><select name="hotel_id" onchange="this.form.requestSubmit()">
          <?php foreach(hotels() as $h): ?><option value="<?= (int)$h['id'] ?>" <?= (int)$h['id']===$hotelId?'selected':'' ?>><?= e($h['name']) ?></option><?php endforeach; ?>
        </select></label>
        <label class="field"><?= $filters['mode']==='arrival'?desk_text('入住日期','到着日','Arrival date'):desk_text('日期','日付','Date') ?><input type="date" name="date" value="<?= e($filters['date']) ?>"></label>
        <label class="field"><?= e(t('搜索')) ?><input name="q" type="search" value="<?= e($filters['q']) ?>" placeholder="<?= e(t('搜索姓名、护照、联系方式或登记编号')) ?>" maxlength="150"></label>
      </div>
      <details class="filter-more" <?= $advanced?'open':'' ?>><summary><?= desk_text('更多筛选','絞り込み','More filters') ?></summary>
        <div class="grid">
          <label class="field"><?= desk_text('日期类型','日付の種類','Date type') ?><select name="mode"><?php foreach(desk_modes() as $key=>$label): ?><option value="<?= $key ?>" <?= $filters['mode']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
          <label class="field"><?= desk_text('至（可选）','終了日（任意）','Through (optional)') ?><input type="date" name="end" value="<?= e($filters['end']) ?>"></label>
          <label class="field"><?= desk_text('登记状态','登録状況','Record status') ?><select name="flag"><?php foreach(desk_flags() as $key=>$label): ?><option value="<?= $key ?>" <?= $filters['flag']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
          <label class="field"><?= e(t('排序方式')) ?><select name="sort"><option value="latest"><?= e(t('最新登记')) ?></option><option value="arrival" <?= $filters['sort']==='arrival'?'selected':'' ?>><?= e(t('到达时间（由早到晚）')) ?></option></select></label>
        </div>
      </details>
      <div class="actions"><button><?= e(t('搜索')) ?></button>
        <a class="button secondary" href="?view=<?= $filters['view'] ?>&amp;hotel_id=<?= $hotelId ?>"><?= desk_text('重置','リセット','Reset') ?></a>
        <button class="secondary" name="export" value="1"><?= e(t('导出CSV')) ?></button>
      </div>
      <p class="help"><?= e($hotelName) ?> · <?= $count ?> <?= e(t('条记录')) ?></p>
    </form>
    <?php
}

function desk_settings(): void {
    require_admin();
    $links=['backup'=>desk_text('备份与恢复','バックアップと復元','Backup and restore'),'update'=>t('系统更新'),'password'=>t('修改密码'),
        'integration'=>t('外部系统对接'),'audit'=>desk_text('操作日志','操作履歴','Activity log')]; ?>
    <section class="card settings-list" data-panel="settings">
      <h2><?= desk_text('系统设置','システム設定','System settings') ?></h2>
      <?php foreach($links as $key=>$label): ?>
        <a href="admin.php?view=<?= $key ?>"><?= e($label) ?><span aria-hidden="true">›</span></a>
      <?php endforeach; ?>
    </section>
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
        'integration_token'=>'生成令牌|トークン作成|Issue token',
        'integration_revoke'=>'撤销令牌|トークン失効|Revoke token','integration_delete_token'=>'删除令牌|トークン削除|Remove token',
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
function desk_forget_read_key(int $id):void {
    // Missing external storage must not prevent revocation of a legacy hash.
    try{key_forget('read',$id);}catch(Throwable){/* Display also requires an active hash. */}
}
function desk_read_key_hotels():array {
    $used=[];
    foreach(rows('SELECT hotel_ids FROM integration_tokens WHERE revoked_at IS NULL') as $token){
        foreach((array)json_decode($token['hotel_ids'],true) as $hotel)$used[(int)$hotel]=true;
    }
    return $used;
}
function desk_pages(string $view,string $key,int $page,int $pages,array $extra=[]):void {
    echo '<nav class="pagination">';
    foreach([-1=>'上一页',1=>'下一页'] as $delta=>$label){
        $next=$page+$delta;
        if($next>0&&$next<=$pages)echo '<a class="button secondary" href="?'.e(http_build_query(['view'=>$view,$key=>$next]+$extra)).'">'.e(t($label)).'</a>';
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
        'duplicate'=>"EXISTS(SELECT 1 FROM ".roster_bookings_sql()." other JOIN guests x ON x.booking_id=other.id
            JOIN guests y ON y.booking_id=b.id AND lower(trim(x.name))=lower(trim(y.name))
            WHERE other.hotel_id=b.hotel_id AND other.deleted_at IS NULL AND other.id<>b.id
            AND other.stay_in BETWEEN substr(b.stay_in,1,10)||'T00:00' AND substr(b.stay_in,1,10)||'T23:59'
            AND substr(other.stay_out,1,10)=substr(b.stay_out,1,10) AND trim(x.name)<>'')",
        default=>'1',
    };
}
// Call under BEGIN IMMEDIATE, after re-reading both the booking and its property.
function desk_check_capacity(array $booking,int $count,int $hotel): void {
    if(empty($booking['invitation_id']))return;
    if($hotel!==(int)$booking['hotel_id'])throw new RuntimeException(desk_text(
        '关联订单的登记不能转移到其他房源。','予約に紐づく登録は別の施設に移動できません。','A linked registration cannot move to another property.'));
    $link=integration_invitation($booking,true);
    $current=$booking['deleted_at']===null?(int)$booking['guest_count']:0;
    if($link['registered']-$current+$count>$link['expected'])throw new RuntimeException(desk_text(
        '登记总人数不能超过订单人数。','登録人数が予約人数を超えます。','Registrations would exceed the reservation headcount.'));
}

function desk_has_invitations(int $hotel): bool {
    return (bool)rows('SELECT 1 FROM invitations WHERE hotel_id=:hotel LIMIT 1',compact('hotel'));
}

function desk_invitation_history(): string {
    return desk_text('此房源已有邀请，请停用以保留历史记录。','招待履歴があるため、削除せず無効にしてください。','This property has invitations. Deactivate it to preserve its history.');
}