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

function desk_valid_range(?string $start,?string $end): bool {
    foreach([$start,$end] as $day){
        if(!is_string($day)||!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/',$day,$parts)
            ||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))return false;
    }
    return $start<=$end;
}
function desk_date_filter(?string $start,?string $end,string $mode,array &$params): ?string {
    if($start===''&&$end==='')return '';
    if($end==='')$end=$start;
    if(!desk_valid_range($start,$end))return null;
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
// Search terms can contain passport or contact data. Keep tab-specific filters
// in the signed-in session, never in navigation URLs or the audit log.
function desk_remember(array $filters): string {
    $filters['admin']=(int)$_SESSION['admin_id'];
    $scopes=$_SESSION['desk_scopes']??[];
    $key=array_search($filters,$scopes,true);
    if($key===false)$key=bin2hex(random_bytes(16));
    unset($scopes[$key]);
    $scopes[$key]=$filters;
    $_SESSION['desk_scopes']=array_slice($scopes,-32,null,true);
    return $key;
}
function desk_recall(int $hotelId): ?array {
    $key=$_GET['desk_scope']??null;
    $scope=is_string($key)?($_SESSION['desk_scopes'][$key]??null):null;
    if(!$scope||$scope['admin']!==(int)$_SESSION['admin_id']||$scope['hotel_id']!==$hotelId)return null;
    return $scope;
}
function desk_list_url(string $view,int $hotelId,string $scope,int $page): string {
    return 'admin.php?'.http_build_query(['view'=>$view,'hotel_id'=>$hotelId,'desk_scope'=>$scope,'page'=>$page]);
}
function desk_back_link(int $hotelId,int $id,?array $scope): array {
    if(!$scope)return ['admin.php?view=records&hotel_id='.$hotelId,t('登记记录')];
    if($scope['view']==='roster'){
        $url='roster_export.php?'.http_build_query(array_intersect_key($scope,array_flip(['hotel_id','start','end','use_default_room'])));
        $label=desk_text('返回住宿者名簿','宿泊者名簿に戻る','Back to guest register');
    }else{
        $url=desk_list_url($scope['view'],$hotelId,$_GET['desk_scope'],max(1,(int)($_GET['page']??1)));
        $label=desk_text('返回筛选结果','絞り込み結果に戻る','Back to filtered results');
    }
    return [$url.'#desk-'.$id,$label];
}
function desk_filters(array $filters,int $count,string $hotelName): void {
    $deleted=$filters['view']==='deleted';
    $advanced=$filters['flag']!==''||$filters['mode']!=='arrival'||$filters['end']!==''||$filters['sort']!=='latest';
    $hotelId=(int)$filters['hotel_id']; ?>
    <form class="card record-tools" method="post" action="admin.php" data-panel="records">
      <?= csrf_field() ?><input type="hidden" name="action" value="filter_records">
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

function desk_slug_taken(): string {
    return desk_text('链接名称已被使用，请换一个。','このリンク名は使用中です。別の名前を入力してください。','This link name is taken. Choose another.');
}

function desk_default_room_field(?int $hotelId=null,string $draft=''): void {
    $room=$hotelId===null?$draft:setting('default_room_'.$hotelId); ?>
    <label class="field"><span><?= desk_text('默认室名（可选）','既定の室名（任意）','Default room (optional)') ?></span>
      <input name="default_room" maxlength="100" value="<?= e($room) ?>">
      <small class="help"><?= desk_text('仅填写已确认适用于新登记的室名。可逐条修改，不更改旧登记。','新規登録に使う室名が確定している場合のみ入力してください。個別に変更でき、既存の登録には影響しません。','Use only a confirmed room name for new registrations. You can edit it per stay. Existing records won’t change.') ?></small>
    </label>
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
        'party_reopen'=>'重新开放同行登记|グループ登録を再開|Reopen group registration',
        'party_rotate'=>'重置代表者凭据|代表者の認証情報を再発行|Reset representative credentials',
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
        if($item['outcome']==='rejected')echo ' · '.desk_text('日期无效，未导出','日付が無効なため出力せず','Not exported: invalid dates');
        echo '</div><time>'.e(date('Y-m-d H:i:s',strtotime($item['occurred_at']))).' JST</time></div>';
    }
    desk_pages('audit','page',$page,$pages);echo '</section>';
}
function desk_pages(string $view,string $key,int $page,int $pages,array $extra=[]):void {
    echo '<nav class="pagination">';
    foreach([-1=>'上一页',1=>'下一页'] as $delta=>$label){
        $next=$page+$delta;
        if($next>0&&$next<=$pages)echo '<a class="button secondary" href="?'.e(http_build_query(['view'=>$view,$key=>$next]+$extra)).'">'.e(t($label)).'</a>';
    }
    echo '<span>'.$page.' / '.$pages.'</span></nav>';
}

// Compare the full active group, including stays outside the current page or
// date range. A cancellation or a split date is a warning, not a deletion.
function desk_group_issues(array $bookings,int $hotel): array {
    $ids=array_unique(array_filter(array_map('intval',array_column($bookings,'invitation_id'))));
    $issues=[];
    foreach(array_chunk($ids,500) as $batch){
        $sql="SELECT i.id,i.status,count(DISTINCT substr(b.stay_in,1,10)) AS arrivals,
                    count(DISTINCT substr(b.stay_out,1,10)) AS departures
            FROM invitations i LEFT JOIN ".roster_bookings_sql()." b
              ON b.invitation_id=i.id AND b.hotel_id=i.hotel_id AND b.deleted_at IS NULL
            WHERE i.hotel_id=:hotel AND i.id IN (".implode(',',$batch).") GROUP BY i.id";
        foreach(rows($sql,compact('hotel')) as $group){
            if($group['status']==='cancelled')$issues[$group['id']][]='cancelled';
            if($group['arrivals']>1||$group['departures']>1)$issues[$group['id']][]='dates';
        }
    }
    return $issues;
}
function desk_issue_label(string $code,bool $sheet=false):string {
    $labels=match($code){
        'cancelled'=>['订单取消，核实是否入住','予約キャンセル：宿泊の有無を確認してください','Reservation cancelled. Verify actual attendance.'],
        'dates'=>['同团日期不同','同じグループで宿泊日が異なります','Different stay dates in this group'],
        'headcount'=>['仅修改人数不会完成新增住客的登记。请补齐住客资料。',
            '人数を変更しただけでは宿泊者は登録されません。追加の宿泊者情報を入力してください。',
            'Changing the headcount alone does not register additional guests. Complete each guest’s details.'],
        'room'=>['室名待补','室名が未記入です','Room not recorded'],
    };
    return $sheet?$labels[1]:desk_text(...$labels);
}

function desk_pending_guests(array $booking,array $guests): bool {
    if(empty($booking['invitation_id']))return false;
    if(count($guests)!==(int)$booking['guest_count'])return true;
    foreach($guests as $guest)if(trim($guest['name'])==='')return true;
    return false;
}

function desk_flags():array {
    return [''=>desk_text('全部记录','全件','All records'),
        'ready'=>desk_text('基本资料齐全','基本情報あり','Basic fields complete'),
        'review'=>desk_text('需人工核对','要確認','Needs review'),
        'missing'=>desk_text('资料待补','記入不足','Incomplete'),
        'duplicate'=>desk_text('疑似重复','重複候補','Possible duplicates')];
}
function desk_flag_sql(string $flag,bool $deleted=false):string {
    $missing="(trim(b.room)='' OR b.guest_count<>(SELECT count(*) FROM guests g WHERE g.booking_id=b.id)
        OR EXISTS(SELECT 1 FROM guests g WHERE g.booking_id=b.id AND (
            trim(g.name)='' OR trim(g.contact)='' OR trim(g.nationality)='' OR trim(g.address)=''
            OR g.age IS NULL OR g.sex='' OR g.previous_place='' OR g.next_place='' OR g.passport_mode=''
            OR (g.passport_mode='copy' AND NOT EXISTS(SELECT 1 FROM files f WHERE f.guest_id=g.id)))))";
    // Partition once per hotel, not once per booking. Count active guests, not
    // bookings: repeated names on one form are also review hints. A deleted
    // row can match a live guest, but cannot cause a warning on a live row.
    $activeOnly=$deleted?'':' AND candidate.deleted_at IS NULL';
    return match($flag){
        'review'=>"EXISTS(SELECT 1 FROM invitations iv LEFT JOIN party_forms pf ON pf.invitation_id=iv.id
            WHERE iv.id=b.invitation_id AND iv.hotel_id=b.hotel_id AND (iv.status='cancelled' OR pf.locked=0 OR pf.submitted_total<>iv.guest_count))",
        'missing'=>$missing,'ready'=>"NOT $missing",
        'duplicate'=>"b.id IN (SELECT booking_id FROM (
            SELECT g.booking_id,candidate.deleted_at IS NULL AS active,
                sum(candidate.deleted_at IS NULL) OVER (PARTITION BY lower(trim(g.name)),
                    substr(candidate.stay_in,1,10),substr(candidate.stay_out,1,10)) AS matches
            FROM ".roster_bookings_sql()." candidate JOIN guests g ON g.booking_id=candidate.id
            WHERE candidate.hotel_id=:hotel $activeOnly AND trim(g.name)<>''
        ) WHERE matches>active)",
        default=>'1',
    };
}
// Call under BEGIN IMMEDIATE, after re-reading both the booking and its property.
function desk_check_capacity(array $booking,int $count,int $hotel): void {
    if(empty($booking['invitation_id']))return;
    if($hotel!==(int)$booking['hotel_id'])throw new RuntimeException(desk_text(
        '关联订单的登记不能转移到其他房源。','予約に紐づく登録は別の施設に移動できません。','A linked registration cannot move to another property.'));
    // Capacity reserves declared slots in all other active split submissions.
    // It is not the same as the progress count of completed guest details.
    $invitation=rows('SELECT i.party_mode,i.guest_count,
        (SELECT coalesce(sum(b.guest_count),0) FROM bookings b WHERE b.invitation_id=i.id
         AND b.hotel_id=i.hotel_id AND b.deleted_at IS NULL AND b.id<>:booking) AS other_slots
        FROM invitations i WHERE i.id=:id AND i.hotel_id=:hotel',
        ['id'=>(int)$booking['invitation_id'],'hotel'=>$hotel,'booking'=>(int)$booking['id']])[0]??null;
    if(!$invitation)throw new RuntimeException(t('输入内容过长或格式错误。'));
    if(!empty($invitation['party_mode'])){
        // A representative may already have submitted more people than the old
        // reservation listed. Never manufacture an extra person by changing a number.
        if($count!==count(booking_guests((int)$booking['id'])))throw new RuntimeException(desk_text(
            '人数必须与已登记的住客一致。新增住客时，请开放修改并由代表者补齐资料。',
            '人数は登録済みの宿泊者数に合わせてください。追加する場合は修正を許可し、代表者に追加入力を依頼してください。',
            'The count must match the submitted guests. To add guests, reopen the form for the representative.'));
        return;
    }
    if($invitation['other_slots']+$count>$invitation['guest_count'])throw new RuntimeException(desk_text(
        '登记总人数不能超过订单人数。','登録人数が予約人数を超えます。','Registrations would exceed the reservation headcount.'));
}

function desk_has_invitations(int $hotel): bool {
    return (bool)rows('SELECT 1 FROM invitations WHERE hotel_id=:hotel LIMIT 1',compact('hotel'));
}

function desk_invitation_history(): string {
    return desk_text('此房源已有邀请，请停用以保留历史记录。','招待履歴があるため、削除せず無効にしてください。','This property has invitations. Deactivate it to preserve its history.');
}