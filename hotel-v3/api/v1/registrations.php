<?php
ini_set('display_errors','0');
// Use the existing CGI Authorization forwarding path; each handler authenticates independently.
if (array_key_exists('route', $_GET)) {
    if ($_GET['route'] === 'relay') {
        require dirname(__DIR__, 2).'/relay_api.php';
        exit;
    }
    http_response_code(400);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function fail_api(int $status,string $code):never {
    http_response_code($status);
    echo json_encode(['success'=>false,'error'=>['code'=>$code,'request_id'=>bin2hex(random_bytes(12))]]);
    exit;
}
set_exception_handler(fn(Throwable $e)=>fail_api(500,'internal_error'));
set_error_handler(static function(){throw new RuntimeException('runtime');});
if($_SERVER['REQUEST_METHOD']!=='GET')fail_api(405,'method_not_allowed');
if(!in_array($_SERVER['HTTPS']??'',['on','1'],true))fail_api(403,'https_required');
if(!preg_match('/^Bearer ([A-Za-z0-9_-]{40,120})$/D',(($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== '' ? $_SERVER['HTTP_AUTHORIZATION'] : ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')),$match))fail_api(401,'unauthorized');
date_default_timezone_set('Asia/Tokyo');
$base=dirname(__DIR__,2);
require $base.'/integration.php';
require_once $base.'/roster.php';
$lock=fopen($base.'/private/update.lock','c');
if(!flock($lock,LOCK_SH|LOCK_NB)||is_file($base.'/private/update-maintenance.json'))fail_api(503,'maintenance');
$db=new SQLite3($base.'/private/hotel.sqlite',SQLITE3_OPEN_READWRITE);
$db->enableExceptions(true);
$db->busyTimeout(5000);
function rows(string $sql,array $args=[]):array {
    global $db;
    $s=$db->prepare($sql);
    foreach($args as $k=>$v)$s->bindValue(':'.$k,$v,is_int($v)?SQLITE3_INTEGER:SQLITE3_TEXT);
    $r=$s->execute();$out=[];
    while($row=$r->fetchArray(SQLITE3_ASSOC))$out[]=$row;
    return $out;
}
$db->exec('BEGIN IMMEDIATE');
$legacyEnabled=$db->querySingle("SELECT value FROM settings WHERE key='integration_api'")==='1';
$token=rows('SELECT id,hotel_ids,read_names FROM integration_tokens WHERE token_hash=:h AND revoked_at IS NULL',['h'=>hash('sha256',$match[1])])[0]??null;
if($token && !$legacyEnabled)fail_api(403,'api_disabled');
if(!$token && is_file($base.'/bot_key.php')){
    require_once $base.'/bot_key.php';
    if(bot_allowed($match[1],'read',$legacyEnabled))$token=['id'=>-1,'read_names'=>1,'hotel_ids'=>json_encode(array_column(rows('SELECT id FROM hotels'),'id'))];
}
if(!$token && !$legacyEnabled)fail_api(403,'api_disabled');
if(!$token)fail_api(401,'unauthorized');
if(!$token['read_names'])fail_api(403,'scope_required');
$ids=array_map('intval',json_decode($token['hotel_ids'],true,16,JSON_THROW_ON_ERROR));
$bucket=$token['id'];
rows('INSERT INTO integration_rate VALUES(:bucket,1,:next) ON CONFLICT(bucket) DO UPDATE SET
 hits=CASE WHEN expires_at<=:now THEN 1 ELSE hits+1 END,expires_at=CASE WHEN expires_at<=:now THEN :next ELSE expires_at END',
 ['bucket'=>$bucket,'next'=>time()+60,'now'=>time()]);
$hits=rows('SELECT hits FROM integration_rate WHERE bucket=:bucket',compact('bucket'))[0]['hits'];
if($hits>120)fail_api(429,'rate_limited');
$q=$_GET;
foreach($q as $k=>$v){
    if(!is_string($v)||$v===''||!in_array($k,['registration_id','hotel_id','check_in','check_out','updated_since','page','limit','snapshot','after'],true))fail_api(400,'invalid_query');
    if(in_array($k,['hotel_id','page','limit','snapshot','after'])&&!preg_match('/^(0|[1-9]\d{0,14})$/D',$v))fail_api(400,'invalid_number');
}
function local_time_api(?string $v):?string {
    if(!$v||!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:\d\d)?$/D',$v))return null;
    try{$d=new DateTimeImmutable($v);if(DateTimeImmutable::getLastErrors())return null;
        return $d->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('c');}catch(Throwable){return null;}
}
foreach(['check_in','check_out'] as $key)if(isset($q[$key])&&
    (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$q[$key],$m)||!checkdate($m[2],$m[3],$m[1])))fail_api(400,'invalid_date');
$id=$q['registration_id']??null;
$h=(int)($q['hotel_id']??0);
$inc=isset($q['updated_since']);
if(!$id&&(!$h||!($inc||isset($q['check_in'])||isset($q['check_out']))))fail_api(400,'scope_required');
if(isset($q['hotel_id'])&&!in_array($h,$ids,true))fail_api(403,'hotel_forbidden');
$page=(int)($q['page']??1);$limit=(int)($q['limit']??50);
if(!$page||!$limit||$limit>100||(!$inc&&(isset($q['snapshot'])||isset($q['after']))))fail_api(400,'invalid_pagination');
$max=(int)$db->querySingle('SELECT max(seq) FROM integration_changes');
$snapshot=(int)($q['snapshot']??$max);
$where=[];$args=[];
if($inc){
    $s=$q['updated_since'];
    if(!preg_match('/T\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D',$s)||!local_time_api($s))fail_api(400,'invalid_updated_since');
    if($snapshot>$max||($q['after']??0)>$snapshot)fail_api(400,'invalid_snapshot');
    $where[]='seq<=:snap AND seq>:after AND julianday(c.stamp)>=julianday(:since)';
    $args=['snap'=>$snapshot,'after'=>(int)($q['after']??0),'since'=>$s];
}else{
    $where[]='c.seq=(SELECT max(seq) FROM integration_changes WHERE booking_id=c.booking_id)';
    if(!$id)$where[]='c.deleted IS NULL';
}
if($id){$where[]='c.ref=:ref';$args['ref']=$id;}
$allowed=implode(',',$ids);
$current=["c.hotel_id IN ($allowed)"];$old=["c.old_hotel IN ($allowed)"];
foreach(['hotel_id'=>['hotel_id','old_hotel'],'check_in'=>['cin','old_in'],'check_out'=>['cout','old_out']] as $key=>[$a,$b]){
    if(!isset($q[$key]))continue;
    $current[]="c.$a=:$key";$old[]="c.$b=:$key";$args[$key]=$q[$key];
}
$where[]='(('.implode(' AND ',$current).')'.($inc?' OR ('.implode(' AND ',$old).')':'').')';
$from=' FROM integration_changes c WHERE '.implode(' AND ',$where);
$total=rows('SELECT count(*) n'.$from,$args)[0]['n'];
if($id&&!$total)fail_api(404,'registration_not_found');
$data=[];
foreach(rows('SELECT c.*'.$from.' ORDER BY seq LIMIT :lim OFFSET :off',$args+['lim'=>$limit,'off'=>($page-1)*$limit]) as $c){
    $r=['registration_id'=>$c['ref'],'revision'=>$c['revision'],'hotel_id'=>$c['hotel_id'],'check_in'=>$c['cin'],'check_out'=>$c['cout'],'updated_at'=>local_time_api($c['stamp'])];
    if($inc)$r['sequence']=$c['seq'];
    if($c['old_hotel']&&in_array($c['old_hotel'],$ids,true)){
        $prev=['hotel_id'=>$c['old_hotel'],'check_in'=>$c['old_in'],'check_out'=>$c['old_out']];
        if(!in_array($c['hotel_id'],$ids,true)){
            $data[]=$prev+$r+['status'=>'moved'];continue;
        }
        $r['previous']=$prev;
    }
    if($c['deleted']!==null){$data[]=$r+['status'=>'deleted','deleted_at'=>local_time_api($c['deleted'])];continue;}
    $bid=$c['booking_id'];
    $b=rows('SELECT h.name,b.hotel_id,b.invitation_id,b.arrival,b.departure,b.guest_count,b.created_at,b.actual_arrival,b.actual_departure FROM bookings b JOIN hotels h ON h.id=b.hotel_id
        WHERE b.id=:bid AND b.hotel_id=:hotel AND b.deleted_at IS NULL AND NOT EXISTS(SELECT 1 FROM integration_changes WHERE booking_id=:bid AND seq>:seq)',
        ['bid'=>$bid,'hotel'=>$c['hotel_id'],'seq'=>$c['seq']])[0]??null;
    if(!$b){if(!$inc)fail_api(500,'inconsistent_record');$data[]=$r+['status'=>'superseded'];continue;}
    [$b['arrival'],$b['departure']]=roster_period($b);
    if($binding=integration_invitation($b,true))$r['invitation']=$binding;
    $names=integration_names($bid);$issues=[];
    if(!$names||count($names)<rows('SELECT count(*) n FROM guests WHERE booking_id=:bid',compact('bid'))[0]['n'])$issues[]='guest_names_missing';
    if(count($names)!==$b['guest_count'])$issues[]='guest_count_mismatch';
    $created=local_time_api($b['created_at']);
    if(!$created)$issues[]='created_at_missing';
    if(!$r['updated_at'])$issues[]='updated_at_unknown';
    $data[]=$r+['status'=>'active','hotel_name'=>$b['name'],'created_at'=>$created,'arrival_at'=>local_time_api($b['arrival']),
        'departure_at'=>local_time_api($b['departure']),'guest_count'=>count($names),'declared_guest_count'=>$b['guest_count'],
        'guest_names'=>$names,'guest_names_romanized'=>array_fill(0,count($names),null),'booker_name'=>null,'data_issues'=>$issues];
}
$db->exec('COMMIT');
echo json_encode(['success'=>true,'version'=>'1.0','has_more'=>$page*$limit<$total]+compact('total','page','limit','data')+($inc?compact('snapshot'):[]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
