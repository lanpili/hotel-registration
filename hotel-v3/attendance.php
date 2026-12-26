<?php
declare(strict_types=1);

// Local-only audit: never export or replay decisions with a restored invitation.
function attendance_init(SQLite3 $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS attendance_log(
        id INTEGER PRIMARY KEY, invitation_id INTEGER NOT NULL, hotel_id INTEGER NOT NULL,
        stay_code TEXT NOT NULL, action TEXT NOT NULL, actor TEXT NOT NULL, reason TEXT NOT NULL,
        registered INTEGER, expected INTEGER NOT NULL, binding TEXT, occurred_at INTEGER NOT NULL,
        guest_agreed INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS attendance_history ON attendance_log(invitation_id,id);
        CREATE TABLE IF NOT EXISTS attendance_keys(
            id TEXT PRIMARY KEY, hotel_id INTEGER NOT NULL, issued_by INTEGER NOT NULL,
            issued_at INTEGER NOT NULL, revoked_at INTEGER, revoked_by INTEGER);");
}

function attendance_watch(SQLite3 $db): void {
    attendance_init($db);
    // A new event advances the revision even if a subsequent edit restores the same total.
    $db->exec("CREATE TEMP TRIGGER attendance_order AFTER UPDATE ON main.invitations
        WHEN OLD.source='hostex' AND (OLD.revision IS NOT NEW.revision OR OLD.token IS NOT NEW.token
        OR OLD.guest_count IS NOT NEW.guest_count OR OLD.arrival IS NOT NEW.arrival
        OR OLD.departure IS NOT NEW.departure OR OLD.status IS NOT NEW.status
        OR OLD.hotel_id IS NOT NEW.hotel_id OR OLD.order_id IS NOT NEW.order_id
        OR OLD.source IS NOT NEW.source OR OLD.expires_at IS NOT NEW.expires_at)
        BEGIN
            INSERT INTO attendance_log(invitation_id,hotel_id,stay_code,action,actor,reason,expected,occurred_at)
            VALUES(OLD.id,OLD.hotel_id,OLD.order_id,'invalidate','system','order',OLD.guest_count,strftime('%s','now'));
        END");
}

function attendance_state(array $row): array {
    $id=$row['id'];
    $registered=invitation_progress($id);
    $expected=$row['guest_count'];
    $binding=hash('sha256',json_encode([$row['token'],$id,$row['hotel_id'],$row['order_id'],$row['revision'],
        $row['arrival'],$row['departure'],$row['expires_at'],$registered,$expected],JSON_THROW_ON_ERROR));
    global $db;
    $last=!$db->querySingle("SELECT 1 FROM sqlite_master WHERE name='attendance_log'") ? [] : rows('SELECT id,action,binding FROM attendance_log WHERE invitation_id=:id ORDER BY id DESC LIMIT 1',compact('id'))[0]??[];
    $confirmed=($last['action']??null)==='confirm' && $last['binding']===$binding ? $registered : null;
    return ['hotel_id'=>$row['hotel_id'],'stay_code'=>$row['order_id'],'invitation_id'=>$id,
        'revision'=>hash('sha256',$binding.':'.($last['id']??0)),'registered'=>$registered,'expected'=>$expected,
        'confirmed'=>$confirmed,'remaining'=>$confirmed===null?max(0,$expected-$registered):0,'binding'=>$binding];
}

function attendance_snapshot(int $hotel,string $stay): array {
    $row=rows("SELECT i.* FROM invitations i JOIN hotels h ON h.id=i.hotel_id
        WHERE i.hotel_id=:hotel AND i.order_id=:stay AND i.source='hostex' AND i.status='active'
        AND h.active=1 AND i.expires_at>:now",compact('hotel','stay')+['now'=>time()])[0]??null;
    if (!$row || invitation_checkout($row['departure'])<=time() || !invitation_token_validity($row['token']))
        throw new DomainException('not_found',404);
    return attendance_state($row);
}

function attendance_count(int $id): ?int {
    global $db;
    if (!$db->querySingle("SELECT 1 FROM sqlite_master WHERE type='table' AND name='attendance_log'")) return null;
    $row=rows("SELECT i.* FROM invitations i JOIN hotels h ON h.id=i.hotel_id WHERE i.id=:id
        AND i.source='hostex' AND i.status='active' AND h.active=1 AND i.expires_at>:now",compact('id')+['now'=>time()])[0]??null;
    if (!$row || invitation_checkout($row['departure'])<=time() || !invitation_token_validity($row['token'])) return null;
    return attendance_state($row)['confirmed'];
}

// Caller holds BEGIN IMMEDIATE through authentication, read, audit and outbox.
function attendance_change(array $input,string $actor): array {
    $action=$input['action']??'';
    $reason=$input['reason']??null;
    if (!in_array($action,['confirm','revoke'],true) || !is_string($reason) || !preg_match('/[^\s\p{C}]/u',$reason)
        || mb_strlen($reason)>300 || ($action==='confirm' && ($input['guest_agreed']??null)!==true))
        throw new DomainException('invalid',422);
    $s=attendance_snapshot($input['hotel_id'],$input['stay_code']);
    if (array_key_exists('expected',$input) && $input['expected']!==$s['expected']) throw new DomainException('conflict',409);
    foreach (['invitation_id','registered','revision'] as $key)
        if (($input[$key]??null)!==$s[$key]) throw new DomainException('conflict',409);
    if ($s['registered']<1 || $s['registered']>=$s['expected'] || ($action==='confirm')!==($s['confirmed']===null))
        throw new DomainException('conflict',409);
    $id=$s['invitation_id'];
    query('INSERT OR IGNORE INTO hx_changed VALUES(:id)',compact('id'));
    query('INSERT INTO hostex_dirty VALUES(:id,1) ON CONFLICT(invitation_id) DO UPDATE SET generation=generation+1',compact('id'));
    unset($s['revision'],$s['confirmed'],$s['remaining']);
    $s['agreed']=(int)($action==='confirm');
    query('INSERT INTO attendance_log(invitation_id,hotel_id,stay_code,action,actor,reason,registered,expected,binding,occurred_at,guest_agreed)
        VALUES(:invitation_id,:hotel_id,:stay_code,:action,:actor,:reason,:registered,:expected,:binding,:now,:agreed)',
        $s+compact('action','actor','reason')+['now'=>time()]);
    return attendance_snapshot($input['hotel_id'],$input['stay_code']);
}

// A grant ID is public metadata. Only a verifier in the private integration
// directory can authenticate a random bearer; the grant must also remain live.
function attendance_issue(int $hotel,int $admin): string {
    if (!rows('SELECT id FROM hotels WHERE id=:hotel AND active=1',compact('hotel')))
        throw new DomainException('not_found',404);
    $id=bin2hex(random_bytes(16));
    $token='at_'.$id.'.'.bin2hex(random_bytes(32));
    $path=integration_secret_dir(true).'/attendance-'.$id;
    $file=@fopen($path,'xb');
    if (!$file) throw new RuntimeException('storage');
    try {
        if (!chmod($path,0600) || fwrite($file,hash('sha256',$token))!==64 || !fflush($file))
            throw new RuntimeException('storage');
        query('INSERT INTO attendance_keys(id,hotel_id,issued_by,issued_at) VALUES(:id,:hotel,:admin,:now)',
            compact('id','hotel','admin')+['now'=>time()]);
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    } finally { fclose($file); }
    return $token;
}

function attendance_authorize(string $header,int $hotel): string {
    global $db;
    if (!preg_match('/^Bearer (at_([a-f0-9]{32})\.[a-f0-9]{64})$/D',$header,$m)
        || !$db->querySingle("SELECT 1 FROM sqlite_master WHERE name='attendance_keys'"))
        throw new DomainException('unauthorized',401);
    $id=$m[2];
    $grant=rows('SELECT hotel_id FROM attendance_keys WHERE id=:id AND revoked_at IS NULL',compact('id'))[0]??null;
    if (!$grant) throw new DomainException('unauthorized',401);
    $path=integration_secret_dir().'/attendance-'.$id;
    if (is_link($path) || !hash_equals((string)@file_get_contents($path),hash('sha256',$m[1])))
        throw new DomainException('unauthorized',401);
    if ($grant['hotel_id']!==$hotel) throw new DomainException('forbidden',403);
    return 'bot:'.$id;
}

// admin.php verifies HTTPS, CSRF and the session before dispatch.
function attendance_admin(string $action): void {
    global $db;
    $admin=(int)$_SESSION['admin_id'];
    $hotel=filter_var($_POST['hotel_id']??null,FILTER_VALIDATE_INT);
    if (!$hotel || $hotel<1) throw new DomainException('invalid',422);
    attendance_init($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($action==='attendance_issue') {
            $token=attendance_issue($hotel,$admin);
        } elseif ($action==='attendance_disable') {
            $id=input($_POST,'key_id',32);
            query('UPDATE attendance_keys SET revoked_at=:now,revoked_by=:admin
                WHERE id=:id AND hotel_id=:hotel AND revoked_at IS NULL',compact('admin','id','hotel')+['now'=>time()]);
            if ($db->changes()!==1) throw new DomainException('conflict',409);
        } elseif (in_array($action,['attendance_confirm','attendance_revoke'],true)) {
            attendance_change([
                'action'=>$action==='attendance_confirm'?'confirm':'revoke','hotel_id'=>$hotel,
                'stay_code'=>input($_POST,'stay_code',128),'revision'=>input($_POST,'revision',64),
                'invitation_id'=>filter_var($_POST['invitation_id']??null,FILTER_VALIDATE_INT),
                'registered'=>filter_var($_POST['registered']??null,FILTER_VALIDATE_INT),
                'guest_agreed'=>($_POST['guest_agreed']??null)==='1','reason'=>$_POST['reason']??null,
            ],'admin:'.$admin);
        } else throw new DomainException('invalid',422);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    if (isset($token)) $_SESSION['attendance_once']=[$admin,$hotel,$token];
    if (isset($id)) {
        try { @unlink(integration_secret_dir().'/attendance-'.$id); } catch (Throwable) { /* Already revoked. */ }
    }
}

function attendance_panel(): void {
    global $db;
    $initialized=(bool)$db->querySingle("SELECT 1 FROM sqlite_master WHERE name='attendance_log'");
    $names=array_column(hotels(),'name','id');
    $once=$_SESSION['attendance_once']??null;
    unset($_SESSION['attendance_once']);
    $labels=[
        'confirm'=>desk_text('确认实际人数','実人数を確定','Confirm attendance'),
        'revoke'=>desk_text('撤销确认','確定を取り消す','Revoke confirmation'),
        'invalidate'=>desk_text('自动失效','自動失効','Invalidated'),
    ];
    $page=max(1,min(100000,(int)($_GET['attendance_page']??1)));
    $stays=rows("SELECT i.* FROM invitations i JOIN hotels h ON h.id=i.hotel_id
        JOIN bookings b ON b.invitation_id=i.id AND b.deleted_at IS NULL
        WHERE i.status='active' AND i.source='hostex' AND h.active=1 AND i.expires_at>:now
        AND i.departure>=:today GROUP BY i.id HAVING SUM(b.guest_count) BETWEEN 1 AND i.guest_count-1
        ORDER BY i.arrival,i.id LIMIT 51 OFFSET :offset",['now'=>time(),'today'=>date('Y-m-d'),'offset'=>($page-1)*50]);
    ?>
    <section class="card">
    <h2><?=desk_text('实际入住人数','実際の宿泊人数','Actual attendance')?></h2>
    <p class="help"><?=desk_text('仅当客人明确同意实际人数少于预订人数时确认。登记数和预订数保持不变，进度视为完成。订单或登记人数变动后需重新确认。',
        '予約より少ない人数であることにゲストが明示的に同意した場合のみ確定してください。登録数・予約数は変えずに完了とし、予約や登録人数が変わると再確認が必要です。',
        'Confirm only after the guest explicitly agrees fewer people are attending. Progress becomes complete without changing registered or expected counts. Reconfirm after reservation or registration changes.')?></p>
    <?php foreach (array_slice($stays,0,50) as $row):
        if (invitation_checkout($row['departure'])<=time() || !invitation_token_validity($row['token'])) continue;
        $s=attendance_state($row);
        $action=$s['confirmed']===null?'confirm':'revoke'; ?>
        <details><summary><?=e($names[$s['hotel_id']].' · '.$s['stay_code'].' · '.$row['arrival'])?> ·
            <?=$s['registered']?>/<?=$s['expected']?> · <?=$action==='confirm'?desk_text('待确认','未確定','Pending'):desk_text('已确认','確定済み','Confirmed')?></summary>
        <form method="post"><?=csrf_field()?>
            <?php foreach (['hotel_id','stay_code','invitation_id','registered','revision'] as $field): ?>
                <input type="hidden" name="<?=$field?>" value="<?=e($s[$field])?>">
            <?php endforeach ?>
            <?php if ($action==='confirm'): ?>
                <label><input type="checkbox" name="guest_agreed" value="1" required>
                    <?=desk_text('客人已明确同意以下实际入住人数：','ゲストが明示的に同意した実人数：','The guest explicitly agreed to this actual count:')?> <?=$s['registered']?></label>
            <?php endif ?>
            <label><?=desk_text('原因（不含个人信息）','理由（個人情報を除く）','Reason (no personal information)')?>
                <input name="reason" maxlength="300" required></label>
            <button name="action" value="attendance_<?=$action?>"><?=$labels[$action]?></button>
        </form></details>
    <?php endforeach ?>
    <?php if (!$stays): ?><p><?=desk_text('暂无待处理订单。','対象の予約はありません。','No eligible stays.')?></p><?php endif ?>
    <?php if ($page>1): ?><a href="?view=integration&amp;attendance_page=<?=$page-1?>#module-attendance"><?=desk_text('上一页','前へ','Previous')?></a><?php endif ?>
    <?php if (count($stays)>50): ?><a href="?view=integration&amp;attendance_page=<?=$page+1?>#module-attendance"><?=desk_text('下一页','次へ','Next')?></a><?php endif ?>
    <h3><?=desk_text('机器人独立授权','ボット専用権限','Separate bot access')?></h3>
    <p class="help"><?=desk_text('每个密钥仅可查询、确认和撤销一家酒店的实际人数。请勿使用中继密钥。',
        '各キーは1施設の実人数の照会・確定・取り消し専用です。中継キーとは異なります。',
        'Each key can read, confirm and revoke attendance for one hotel only. Do not use the relay key.')?> · attendance_api.php</p>
    <?php if ($once && $once[0]===(int)$_SESSION['admin_id'] && in_array($_SERVER['HTTPS']??'',['on','1'],true)): ?>
        <p><?=e($names[$once[1]]??$once[1])?> · <?=desk_text('仅显示一次','一度だけ表示','Shown once')?></p>
        <textarea readonly><?=e($once[2])?></textarea>
    <?php endif ?>
    <form method="post"><?=csrf_field()?>
        <select name="hotel_id" required><option value=""><?=desk_text('选择酒店','施設を選択','Choose hotel')?></option>
        <?php foreach (hotels() as $h) if ($h['active']): ?><option value="<?=$h['id']?>"><?=e($h['name'])?></option><?php endif ?></select>
        <button name="action" value="attendance_issue"><?=desk_text('生成专用密钥','専用キーを発行','Issue dedicated key')?></button>
    </form>
    <?php foreach (($initialized ? rows('SELECT * FROM attendance_keys WHERE revoked_at IS NULL ORDER BY issued_at DESC') : []) as $key): ?>
        <form method="post"><?=csrf_field()?>
            <input type="hidden" name="hotel_id" value="<?=$key['hotel_id']?>">
            <input type="hidden" name="key_id" value="<?=e($key['id'])?>">
            <?=e(($names[$key['hotel_id']]??$key['hotel_id']).' · '.substr($key['id'],0,8).' · '.date('Y-m-d H:i',$key['issued_at']))?>
            <button name="action" value="attendance_disable"><?=desk_text('撤销密钥','キーを無効化','Revoke key')?></button>
        </form>
    <?php endforeach ?>
    <details><summary><?=desk_text('最近操作记录','最近の操作履歴','Recent attendance history')?></summary>
    <?php foreach (($initialized ? rows('SELECT * FROM attendance_log ORDER BY id DESC LIMIT 30') : []) as $entry): ?>
        <p><?=e(implode(' · ',[date('Y-m-d H:i:s',$entry['occurred_at']),$names[$entry['hotel_id']]??$entry['hotel_id'],
            $entry['stay_code'],$labels[$entry['action']],$entry['actor'],($entry['registered']??'—').'/'.$entry['expected'],$entry['reason']]))?></p>
    <?php endforeach ?></details>
    </section>
    <?php
}
