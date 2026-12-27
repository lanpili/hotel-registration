<?php
// One server-side form per dedicated stay. Fixed URLs and old split receipts have no read access.
function party_form(int $id): ?array {
    return rows('SELECT * FROM party_forms WHERE invitation_id=:id',compact('id'))[0]??null;
}
function party_booking(array $form): ?array {
    if(!$form['booking_id'])return null;
    return rows('SELECT b.* FROM bookings b JOIN invitations i ON i.id=b.invitation_id AND i.hotel_id=b.hotel_id
        WHERE b.id=:booking AND i.id=:id AND b.deleted_at IS NULL',
        ['booking'=>$form['booking_id'],'id'=>$form['invitation_id']])[0]??null;
}
function party_saved_files(int $id,?int $booking): array {
    $counts=[];
    if($booking){
        $people=rows('SELECT g.id,COUNT(f.id) AS n FROM guests g LEFT JOIN files f ON f.guest_id=g.id
            WHERE g.booking_id=:booking GROUP BY g.id ORDER BY g.id',compact('booking'));
        $counts=array_column($people,'n');
    }
    foreach(rows('SELECT slot,COUNT(*) AS n FROM party_files WHERE invitation_id=:id GROUP BY slot',compact('id')) as $item){
        $slot=(int)$item['slot'];
        $counts[$slot]=($counts[$slot]??0)+$item['n'];
    }
    return $counts;
}
function party_view(array $invitation): ?array {
    if(empty($invitation['party_mode']))return null;
    $id=(int)$invitation['id'];
    $form=party_form($id);
    if(!$form)return ['version'=>0,'locked'=>false,'saved'=>false,'guest_count'=>min(10,(int)$invitation['guest_count']),
        'arrival'=>$invitation['arrival'].'T16:00','departure'=>$invitation['departure'].'T11:00','remarks'=>'','guests'=>[]];
    if($form['locked']||($form['booking_id']&&!party_booking($form))){
        return ['version'=>$form['version'],'locked'=>true,'guest_count'=>$form['submitted_total']];
    }
    $data=json_decode($form['draft'],true,16,JSON_THROW_ON_ERROR);
    $counts=party_saved_files($id,$form['booking_id']);
    $guests=[];
    foreach($data['guests'] as $slot=>$person){
        // A stored document is never returned, even inside hidden inputs or JSON.
        $guest=array_intersect_key($person,array_flip(['name','nationality','address','contact','previous_place','next_place','sex','age','passport_mode']));
        $guest['saved_files']=$counts[$slot]??0;
        if(($person['passport']??'')!=='')$guest['passport_hint']='•••'.(mb_strlen($person['passport'])>3?mb_substr($person['passport'],-3):'');
        $guests[]=$guest;
    }
    return ['version'=>$form['version'],'locked'=>false,'saved'=>true,'guest_count'=>$data['guest_count'],
        'arrival'=>$data['arrival'],'departure'=>$data['departure'],'remarks'=>$data['remarks'],'guests'=>$guests];
}

function party_conflict(): never {
    http_response_code(409);
    throw new RuntimeException(t('页面已失效，请刷新后重试。'));
}
function party_history(int $id,int $version,string $action,array $snapshot,?string $key=null,?string $fingerprint=null): void {
    query('INSERT INTO party_history(invitation_id,version,action,created_at,request_id,fingerprint,snapshot)
        VALUES(:id,:version,:action,:now,:key,:fingerprint,:snapshot)',
        compact('id','version','action','key','fingerprint')+['now'=>date('c'),'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
}
// Only after the signed form has been validated. The caller owns rollback/cleanup.
function party_write(array $invitation,string $key,array &$saved,bool &$transaction): array {
    global $db;
    $id=(int)$invitation['id'];$hotel=(int)$invitation['hotel_id'];
    $action=input($_POST,'action',20);$v=input($_POST,'party_version',10);
    if(!in_array($action,['party_save','party_submit'],true)||!ctype_digit($v))party_conflict();
    $final=$action==='party_submit';$version=(int)$v;
    $count=guest_count($_POST);$remarks=input($_POST,'remarks',2000);
    $arrival=input($_POST,'arrival',16);$departure=input($_POST,'departure',16);
    if($final)[$arrival,$departure]=dates($_POST);
    elseif(($arrival!==''&&!roster_valid_time($arrival))||($departure!==''&&!roster_valid_time($departure)))throw new RuntimeException(t('请选择完整的到达和离开时间。'));
    $guests=$_POST['guests']??[];
    if(!is_array($guests)||array_diff_key($guests,array_fill(0,$count,1)))throw new RuntimeException(t('请填写所有必填项。'));
    $people=$uploads=[];$n=$size=0;$limits=upload_limits();
    for($slot=0;$slot<$count;$slot++){
        $person=$guests[$slot]??[];
        if(!is_array($person))throw new RuntimeException(t('请填写所有必填项。'));
        $people[$slot]=roster_guest($person,$final,$slot===0,$slot+1);
        $uploads[$slot]=validated_uploads($slot,false);
        $n+=count($uploads[$slot]);$size+=array_sum(array_column($uploads[$slot],'size'));
    }
    $names=$_FILES['documents']['name']??[];
    if(array_diff_key($_FILES,['documents'=>1])||!is_array($names)||array_diff_key($names,$people)||input($_POST,'upload_count',3)!==(string)$n)
        throw new RuntimeException(t('上传失败，请重新选择文件。'));
    if($n>$limits['count']||$size>$limits['total'])throw new RuntimeException(t('上传总大小超过服务器限制，请减少文件后重试。'));
    $hash=registration_submission_hash($hotel,$arrival,$departure,$remarks,$people,$uploads);
    $db->exec('BEGIN IMMEDIATE');$transaction=true;
    $fresh=invitation_resolve($invitation['token']);
    if(!$fresh||!$fresh['party_mode']||$fresh['id']!==$id||$fresh['hotel_id']!==$hotel||$fresh['revision']!==$invitation['revision']){
        http_response_code(410);throw new RuntimeException(t('页面已失效，请刷新后重试。'));
    }
    $form=party_form($id);
    if($form&&$form['booking_id']&&!party_booking($form))party_conflict();
    if(($form['version']??0)!==$version||!empty($form['locked'])){
        // Replaying the immediately preceding identical write is safe; never disclose an older snapshot.
        $last=rows('SELECT action,request_id,fingerprint FROM party_history WHERE invitation_id=:id AND version=:next',
            ['id'=>$id,'next'=>$version+1])[0]??null;
        if(!$last||$form['version']!==$version+1||$last['action']!==$action||$last['request_id']!==$key||$last['fingerprint']!==$hash)party_conflict();
        $reply=party_response($fresh,$form,$final);
        $db->exec('ROLLBACK');$transaction=false;
        return $reply;
    }
    if(!$form){
        if(rows('SELECT 1 FROM bookings WHERE invitation_id=:id LIMIT 1',compact('id')))party_conflict();
        query('INSERT INTO party_forms(invitation_id,reference,updated_at) VALUES(:id,:ref,:now)',
            ['id'=>$id,'ref'=>next_booking_reference(date('Ymd')),'now'=>date('c')]);
        $form=party_form($id);
    }
    $counts=party_saved_files($id,$form['booking_id']);
    $old=$form['draft']===''?[]:json_decode($form['draft'],true,16,JSON_THROW_ON_ERROR);
    if($n+array_sum($counts)>MAX_NEW_FILES)throw new RuntimeException(t('文件数量或总大小超过上限，请减少文件。'));
    foreach($counts as $slot=>$copies)if($slot>=$count&&$copies)throw new RuntimeException(party_guest_messages()['partyMinimum']);
    foreach($people as $slot=>$person){
        $previous=$old['guests'][$slot]??[];
        if((!empty($counts[$slot])||($previous['passport']??'')!=='')&&($previous['name']??'')!==$person['name'])party_conflict();
        if(($uploads[$slot]||$person['passport']!=='')&&$person['name']==='')throw new RuntimeException(t('请填写所有必填项。'));
        if($person['passport']==='')$people[$slot]['passport']=$old['guests'][$slot]['passport']??'';
        $hasFiles=($counts[$slot]??0)||$uploads[$slot];
        if($person['passport_mode']!=='copy'&&$hasFiles)throw new RuntimeException(party_guest_messages()['partyEvidence']);
        if($final&&$person['passport_mode']==='copy'&&!$hasFiles)throw new RuntimeException(rt('请上传该住客自己的护照副本。'));
        foreach($uploads[$slot] as $file){
            $item=move_registration_file($file,$hotel,$saved);
            query('INSERT INTO party_files(invitation_id,slot,stored_name,original_name,mime,size)
                VALUES(:id,:slot,:stored,:name,:mime,:size)',compact('id','slot')+$item);
        }
    }
    $data=compact('arrival','departure','remarks')+['guest_count'=>$count,'guests'=>$people];
    $data['ordered_at_save']=(int)$fresh['guest_count'];
    if($final)party_finalize($form,$data,$hotel,$key,$hash);
    else query('UPDATE party_forms SET draft=:data,version=version+1,updated_at=:now WHERE invitation_id=:id',
        ['data'=>json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'id'=>$id,'now'=>date('c')]);
    $current=party_form($id);
    $data['files']=party_saved_files($id,$current['booking_id']);
    party_history($id,$version+1,$action,$data,$key,$hash);
    $reply=party_response($fresh,$current,$final);
    if($fresh['expires_at']<=time()){http_response_code(410);throw new RuntimeException(t('页面已失效，请刷新后重试。'));}
    $db->exec('COMMIT');$transaction=false;
    return $reply;
}
function party_response(array $invitation,array $form,bool $final): array {
    if(!$final)return ['ok'=>true,'version'=>$form['version'],'view'=>party_view($invitation)];
    $n=(int)$form['submitted_total'];
    return ['ok'=>true,'reference'=>$form['reference'],'party'=>['done'=>$n,'total'=>$n,'left'=>0]];
}

function party_finalize(array $form,array $data,int $hotel,string $key,string $hash): void {
    global $db;
    $id=$form['invitation_id'];$booking=$form['booking_id'];$first=$booking===null;
    $values=['arrival'=>$data['arrival'],'departure'=>$data['departure'],'remarks'=>$data['remarks'],
        'count'=>$data['guest_count'],'key'=>$key,'hash'=>$hash,'id'=>$id,'hotel'=>$hotel];
    if($first){
        query('INSERT INTO bookings(reference,arrival,departure,remarks,created_at,guest_count,request_key,hotel_id,submission_hash,invitation_id,room)
            VALUES(:ref,:arrival,:departure,:remarks,:now,:count,:key,:hotel,:hash,:id,:room)',
            $values+['ref'=>$form['reference'],'now'=>date('c'),'room'=>setting('default_room_'.$hotel)]);
        $booking=$db->lastInsertRowID();$existing=[];
    }else{
        $existing=booking_guests($booking);
        // A correction must not silently remove someone from the official register.
        if(count($existing)>$data['guest_count']||$form['submitted_total']>$data['guest_count'])party_conflict();
        query("UPDATE bookings SET arrival=:arrival,departure=:departure,actual_arrival='',actual_departure='',remarks=:remarks,
            guest_count=:count,request_key=:key,submission_hash=:hash WHERE id=:booking AND hotel_id=:hotel AND invitation_id=:id AND deleted_at IS NULL",
            $values+compact('booking'));
        if($db->changes()!==1)party_conflict();
    }
    foreach($data['guests'] as $slot=>$person){
        $guest=save_roster_guest($booking,$person,$existing[$slot]['id']??null);
        // Promote only this slot's pending files, without moving bytes or re-creating old guest IDs.
        query('INSERT INTO files(guest_id,stored_name,original_name,mime,size)
            SELECT :guest,stored_name,original_name,mime,size FROM party_files WHERE invitation_id=:id AND slot=:slot ORDER BY id',
            compact('guest','id','slot'));
        query('DELETE FROM party_files WHERE invitation_id=:id AND slot=:slot',compact('id','slot'));
        if($person['passport_mode']==='copy'){
            $copies=rows('SELECT stored_name,size FROM files WHERE guest_id=:guest',compact('guest'));
            if(!$copies)throw new RuntimeException(rt('请上传该住客自己的护照副本。'));
            foreach($copies as $copy){
                $path=hotel_file_dir($hotel).'/'.$copy['stored_name'];
                if(!is_file($path)||is_link($path)||filesize($path)!==$copy['size'])throw new RuntimeException(t('上传失败，请重新选择文件。'));
            }
        }
    }
    query("UPDATE party_forms SET booking_id=:booking,version=version+1,locked=1,draft='',submitted_total=:count,updated_at=:now
        WHERE invitation_id=:id",compact('booking','id')+['count'=>$data['guest_count'],'now'=>date('c')]);
    integration_emit($first?'registration.created':'registration.updated',$booking);
}
function party_progress_total(int $id,int $original): int {
    $form=party_form($id);
    if(!$form||!$form['booking_id']||!($booking=party_booking($form)))return $original;
    $filed=max((int)$form['submitted_total'],(int)$booking['guest_count']);
    $last=party_last_snapshot($id,true);
    return $original>($last['ordered_at_save']??$original)?max($original,$filed):$filed;
}
function party_last_snapshot(int $id,bool $finalOnly=false): array {
    $actions=$finalOnly?"'party_submit'":"'party_submit','admin_edit'";
    $row=rows("SELECT snapshot FROM party_history WHERE invitation_id=:id AND action IN ($actions) ORDER BY version DESC LIMIT 1",compact('id'));
    return json_decode($row[0]['snapshot']??'{}',true,16,JSON_THROW_ON_ERROR);
}

function party_booking_snapshot(array $booking): array {
    [$arrival,$departure]=roster_period($booking);
    $guests=[];
    foreach(booking_guests((int)$booking['id']) as $guest){
        $guests[]=array_intersect_key($guest,array_flip(['name','nationality','address','contact','sex','age','passport',
            'previous_place','next_place','passport_mode']));
    }
    return compact('arrival','departure','guests')+['guest_count'=>(int)$booking['guest_count'],'remarks'=>$booking['remarks']];
}
function party_admin_action(string $action): void {
    global $db;
    require_admin();csrf();
    $hotel=(int)input($_POST,'hotel_id',16);$booking=(int)input($_POST,'id',16);
    $id=(int)input($_POST,'invitation_id',16);$version=input($_POST,'party_version',10);
    if($hotel<1||$id<1||!ctype_digit($version)||$hotel!==(int)current_hotel()['id']||
        !in_array($action,['party_reopen','party_rotate'],true))party_conflict();
    $db->exec('BEGIN IMMEDIATE');
    try{
        $invite=rows('SELECT * FROM invitations WHERE id=:id AND hotel_id=:hotel AND party_mode=1',compact('id','hotel'))[0]??null;
        $form=party_form($id);
        if(!$invite||!invitation_resolve($invite['token'])||!$form||$version!==(string)$form['version']||
           (int)$form['booking_id']!==$booking||($booking&&!party_booking($form)))party_conflict();
        if($action==='party_reopen'){
            if(!$form['locked']||!$booking)party_conflict();
            $snapshot=party_booking_snapshot(party_booking($form));
            query('UPDATE party_forms SET locked=0,draft=:draft WHERE invitation_id=:id',
                ['draft'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'id'=>$id]);
        }else{
            $token=strtr(base64_encode(random_bytes(12)),'+/','-_');
            query('UPDATE invitations SET token=:token,revision=revision+1 WHERE id=:id',compact('token','id'));
            if($invite['source']==='hostex')party_mark_dirty($id);
        }
        query('UPDATE party_forms SET version=version+1,updated_at=:now WHERE invitation_id=:id',['id'=>$id,'now'=>date('c')]);
        party_history($id,1+(int)$version,$action,['admin'=>(int)$_SESSION['admin_id']]);
        desk_log($action,$hotel,$booking?:null);
        $db->exec('COMMIT');
    }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
}
function party_mark_dirty(int $id): void {
    query('INSERT OR IGNORE INTO hx_changed(id) VALUES(:id)',compact('id'));
    query('INSERT INTO hostex_dirty(invitation_id,generation) VALUES(:id,1)
        ON CONFLICT(invitation_id) DO UPDATE SET generation=generation+1',compact('id'));
}
function party_buttons(array $form,int $hotel): void {
    $id=(int)$form['invitation_id'];
    $invite=rows('SELECT * FROM invitations WHERE id=:id AND hotel_id=:hotel',compact('id','hotel'))[0]??null;
    if(!$invite||!invitation_resolve($invite['token'])){
        echo '<span class="desk-warning">'.e(desk_text('链接已失效','リンクは無効です','Link inactive')).'</span>';
        return;
    }
    $actions=[];
    if($form['locked'])$actions['party_reopen']=[desk_text('允许修改这笔登记','この登録の修正を許可','Allow corrections'),
        desk_text('持有本团链接的人可查看和修改资料，再次完整提交后锁定。继续？','リンクを持つ方が閲覧・修正できます。再提出後にロックします。続けますか？','Anyone with this link can view and edit the form until resubmission. Continue?')];
    $actions['party_rotate']=[desk_text('作废旧链接并换发','旧リンクを無効にして再発行','Replace link'),
        desk_text('旧链接立即失效。请在同步后核对新链接，并私下发给代表者。不会自动发送消息。','旧リンクは直ちに無効になります。同期後に新しいリンクを確認し、代表者本人にお知らせください。自動送信しません。','The old link will stop working immediately. Verify the new link after sync and share privately with the representative. No message is sent.')];
    foreach($actions as $action=>[$label,$warning]){
        echo '<form method="post" class="inline" data-confirm="'.e($warning).'">'.csrf_field();
        foreach(['action'=>$action,'invitation_id'=>$id,'id'=>(int)$form['booking_id'],'hotel_id'=>$hotel,'party_version'=>$form['version']] as $name=>$value)
            echo '<input type="hidden" name="'.$name.'" value="'.e((string)$value).'">';
        echo '<button class="secondary">'.e($label).'</button></form> ';
    }
}
function party_delta(array $a,array $b): void {
    $rows=[];
    $add=static function($label,$old,$new,$secret=false)use(&$rows){
        if((string)$old===(string)$new)return;
        if($secret){$old=$old?'••••':'—';$new=$new?'•••• *':'—';}
        $rows[]='<tr><th scope="row">'.e($label).'</th><td>'.e((string)$old!==''?(string)$old:'—').'</td><td>'.e((string)$new!==''?(string)$new:'—').'</td></tr>';
    };
    foreach(['arrival'=>'入住日期','departure'=>'退房日期','guest_count'=>'入住人数','remarks'=>'备注'] as $field=>$label)
        $add(t($label),$a[$field]??null,$b[$field]??null);
    $fields=['name'=>'姓名','address'=>'地址','contact'=>'联系方式','passport'=>'护照号码','age'=>'年龄','sex'=>'性别','nationality'=>'国籍',
        'previous_place'=>desk_text('前一住宿地','前泊地','Previous stay'),'next_place'=>desk_text('下一住宿地','行先','Next stay'),
        'passport_mode'=>desk_text('证件类型','書類区分','Document type')];
    for($i=0;$i<max(count($a['guests']),count($b['guests']));$i++){
        $prefix='#'.($i+1).' · ';
        foreach($fields as $k=>$label)$add($prefix.t($label),$a['guests'][$i][$k]??null,$b['guests'][$i][$k]??null,in_array($k,['contact','passport'],true));
        $add($prefix.desk_text('证件附件','添付書類','Documents'),$a['files'][$i]??0,$b['files'][$i]??0);
    }
    if($rows)echo '<table class="party-changes"><thead><tr><th>'.e(desk_text('项目','項目','Field')).'</th><th>'.e(desk_text('修改前','変更前','Before')).'</th><th>'.e(desk_text('修改后','変更後','After')).'</th></tr></thead><tbody>'.implode('',$rows).'</tbody></table>';
}
function party_revisions(int $id,array $labels): void {
    $last=null;$items=[];
    foreach(rows('SELECT version,action,created_at,snapshot FROM party_history WHERE invitation_id=:id ORDER BY version DESC LIMIT 21',compact('id')) as $item)$items[]=$item;
    $html=[];
    foreach(array_reverse($items) as $item){
        $value=json_decode($item['snapshot'],true);$action=$item['action'];
        $actor=desk_text('代表者（专属链接）','代表者用リンク','Representative link');
        if(!in_array($action,['party_save','party_submit'],true)){
            $actor=desk_text('管理员','管理者','Administrator');
            if(isset($value['admin']))$actor.=' #'.(int)$value['admin'].' '.(rows('SELECT username FROM admins WHERE id=:id',['id'=>(int)$value['admin']])[0]['username']??'');
        }
        ob_start();
        echo '<details class="party-revision"><summary>'.e('#'.$item['version'].' · '.($labels[$action]??$action).' · '.$item['created_at'].' · '.$actor).'</summary>';
        if(isset($value['guests'])){if($last!==null)party_delta($last,$value);$last=$value;}
        echo '</details>'; $html[]=ob_get_clean();
    }
    echo implode('',array_slice(array_reverse($html),0,20));
}
function party_admin_card(array $booking): void {
    if(!$booking['invitation_id']||$booking['deleted_at']!==null)return;
    $id=(int)$booking['invitation_id'];$form=party_form($id);
    if(!$form||$form['booking_id']!==(int)$booking['id'])return;
    $hotel=(int)$booking['hotel_id'];
    $total=rows('SELECT guest_count FROM invitations WHERE id=:id AND hotel_id=:hotel',compact('id','hotel'))[0]['guest_count']??null;
    echo '<p class="meta">'.e($form['locked']?desk_text('已锁定','ロック済み','Locked'):desk_text('已开放修改，原登记保留','修正受付中・前回の登録は保持','Open for corrections; previous submission retained')).' · '.e($form['updated_at']).'</p>';
    if($total!==$form['submitted_total'])echo '<p class="desk-warning">'.e(desk_text('人数待核对：已提交 / 预订','人数要確認：提出済み / 予約','Verify headcount: submitted / booked')).' '.(int)$form['submitted_total'].' / '.(int)$total.'</p>';
    echo '<details><summary>'.e(desk_text('修改权限及记录','修正権限と履歴','Access and history')).'</summary>';
    party_buttons($form,$hotel);
    $labels=['party_save'=>desk_text('保存草稿','下書き保存','Draft saved'),'party_submit'=>desk_text('正式提交','提出','Submitted'),
        'party_reopen'=>desk_text('开放修改','修正を許可','Reopened'),'party_rotate'=>desk_text('换发链接','リンク再発行','Link replaced')];
    party_revisions($id,$labels);
    echo '</details>';
}
function party_drafts(int $hotel): void {
    if($hotel<1||!admin())return;
    $drafts=rows('SELECT p.*,i.arrival,i.departure,i.guest_count FROM party_forms p JOIN invitations i ON i.id=p.invitation_id
        WHERE p.booking_id IS NULL AND i.hotel_id=:hotel ORDER BY p.updated_at DESC LIMIT 50',compact('hotel'));
    if(!$drafts)return;
    echo '<details class="card"><summary>'.e(desk_text('尚未提交的团体草稿（最近 50 笔，不计入名簿）','未提出のグループ下書き（直近50件・名簿対象外）','Unsubmitted drafts (latest 50, not in roster)')).'</summary>';
    foreach($drafts as $form){
        $data=json_decode($form['draft'],true,16,JSON_THROW_ON_ERROR);
        $counts=party_saved_files($form['invitation_id'],null);$ready=0;
        foreach($data['guests'] as $slot=>$guest){
            $guest['age']=(string)($guest['age']??'');
            try{roster_guest($guest,true,$slot===0,$slot+1);if($guest['passport_mode']!=='copy'||($counts[$slot]??0))$ready++;}
            catch(RuntimeException){}
        }
        echo '<div><p>'.e($form['reference'].' · '.$form['arrival'].' → '.$form['departure'].' · '.($data['guests'][0]['name']??'')).'</p>';
        echo '<p class="meta">'.e(desk_text('已填','入力済み','Filled')).' '.$ready.'/'.(int)$data['guest_count'].' · '.e($form['updated_at']).'</p>';
        party_buttons($form,$hotel);echo '</div>';
    }
    echo '</details>';
}

// Admin edits invalidate every open tab. Mirror the corrected records rather than accepting stale values.
function party_admin_changed(array $booking): void {
    if(empty($booking['invitation_id']))return;
    $id=(int)$booking['invitation_id'];$form=party_form($id);
    if(!$form||$form['booking_id']!==(int)$booking['id'])return;
    $snapshot=party_booking_snapshot($booking);
    $snapshot['files']=party_saved_files($id,$booking['id']);
    $draft='';
    if(!$form['locked']){
        $prior=json_decode($form['draft'],true,16,JSON_THROW_ON_ERROR);
        // Three-way merge: never assign a new staff-created row to a pending document slot.
        $base=party_last_snapshot($id);
        $edit=$prior;
        $merge=static function($before,$guest,$staff){
            if($before===$staff)return $guest;
            if($guest!==$before&&$guest!==$staff)party_conflict();
            return $staff;
        };
        foreach(['arrival','departure','remarks'] as $field)$edit[$field]=$merge($base[$field],$prior[$field],$snapshot[$field]);
        if(count($snapshot['guests'])!==count($base['guests']))party_conflict();
        foreach($snapshot['guests'] as $slot=>$person){
            if(!isset($prior['guests'][$slot]))party_conflict();
            if($person['name']!==$base['guests'][$slot]['name']&&rows('SELECT 1 FROM party_files WHERE invitation_id=:id AND slot=:slot',compact('id','slot')))party_conflict();
            foreach($person as $field=>$value)$edit['guests'][$slot][$field]=$merge($base['guests'][$slot][$field]??null,$prior['guests'][$slot][$field]??null,$value);
        }
        $edit['guest_count']=max(count($edit['guests']),$snapshot['guest_count']);
        $draft=json_encode($edit,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }
    query('UPDATE party_forms SET version=version+1,draft=:draft,updated_at=:now WHERE invitation_id=:id',
          compact('draft','id')+['now'=>date('c')]);
    party_history($id,$form['version']+1,'admin_edit',$snapshot+['admin'=>(int)($_SESSION['admin_id']??0)]);
}