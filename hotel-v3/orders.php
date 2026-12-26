<?php
declare(strict_types=1);
if(!defined('PRIVATE_DIR')){http_response_code(404);exit;}

const ORDERS_BYTES=1048576;

function orders_json(string $text): array {
    if(strlen($text)>ORDERS_BYTES)throw new InvalidArgumentException('size');
    $data=json_decode($text,false,8,JSON_THROW_ON_ERROR);
    if(!is_array($data->orders??null))throw new InvalidArgumentException('orders');
    $data->orders=array_map(static fn(stdClass $order)=>(array)$order,$data->orders);
    return (array)$data;
}

function orders_day(mixed $day): bool {
    return is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$day,$parts)
        && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
}

function orders_validate(int $hotelId,array $s): int {
    if(count($s)!==7 || $hotelId<1 || ($s['hotel_id']??null)!==$hotelId || ($s['complete']??null)!==true
        || !is_string($s['hotel_slug']??null) || $s['hotel_slug']!==(rows('SELECT slug FROM hotels WHERE id=:id',['id'=>$hotelId])[0]['slug']??null))
        throw new InvalidArgumentException('scope');
    if(!orders_day($s['from']??null) || !orders_day($s['to']??null) || $s['from']>$s['to']
        || (new DateTimeImmutable($s['from']))->diff(new DateTimeImmutable($s['to']))->days>=366)
        throw new InvalidArgumentException('range');
    $at=$s['generated_at']??null;
    if(!is_string($at) || !preg_match('/^.{10}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D',$at)
        || !orders_day(substr($at,0,10)))throw new InvalidArgumentException('time');
    $epoch=(new DateTimeImmutable($at))->getTimestamp();
    if($epoch<time()-86400 || $epoch>time()+300)throw new InvalidArgumentException('stale');
    if(!is_array($s['orders']??null) || !array_is_list($s['orders']) || count($s['orders'])>2000)
        throw new InvalidArgumentException('orders');
    $ids=[];
    foreach($s['orders'] as $o){
        if(!is_array($o) || count($o)!==5 || !is_string($o['id']??null) || !preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$o['id'])
            || isset($ids[$o['id']]) || !orders_day($o['check_in']??null) || !orders_day($o['check_out']??null)
            || $o['check_in']<$s['from'] || $o['check_in']>$s['to'] || $o['check_out']<=$o['check_in']
            || !is_int($o['guest_count']??null) || $o['guest_count']<1 || $o['guest_count']>999
            || !is_string($o['guest_name']??null) || strlen($o['guest_name'])>300
            || !preg_match('/\p{L}/u',$o['guest_name']) || preg_match('/\p{C}/u',$o['guest_name']))
            throw new InvalidArgumentException('row');
        $ids[$o['id']]=true;
    }
    return $epoch;
}

const ORDERS_DIR=PRIVATE_DIR.'/orders';

// Restore deliberately drops integration_* settings. Never trust files without their live pointer.
function orders_key(int $hotelId): string { return 'integration_orders_'.$hotelId; }

function orders_pointer(int $hotelId): ?array {
    $raw=setting(orders_key($hotelId));
    if(!preg_match('/^(\d+):([a-f0-9]{64}):([a-f0-9]{32})$/D',$raw,$parts))return null;
    return [(int)$parts[1],$parts[2],ORDERS_DIR.'/'.$hotelId.'-'.$parts[3].'.json'];
}

// Writers (including restore) serialize on SQLite. Publish a new immutable file by
// committing its pointer, then remove only generations that predate this write.
function orders_store(int $hotelId,?array $snapshot): void {
    global $db;
    $db->exec('BEGIN IMMEDIATE');
    $target=null;
    try{
        if(is_link(ORDERS_DIR) || (!is_dir(ORDERS_DIR) && !@mkdir(ORDERS_DIR,0700)) || !@chmod(ORDERS_DIR,0700))
            throw new RuntimeException('storage');
        $old=glob(ORDERS_DIR.'/'.$hotelId.'-*.json');
        if($old===false)throw new RuntimeException('storage');
        if($snapshot===null){
            query('DELETE FROM settings WHERE key=:key',['key'=>orders_key($hotelId)]);
        }else{
            $epoch=orders_validate($hotelId,$snapshot);
            $data=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if(strlen($data)>ORDERS_BYTES)throw new InvalidArgumentException('size');
            $digest=hash('sha256',$data);
            $current=orders_pointer($hotelId);
            if($current && ($epoch<$current[0] || ($epoch===$current[0] && $digest!==$current[1])))
                throw new InvalidArgumentException('replay');
            $id=bin2hex(random_bytes(16));
            $path=ORDERS_DIR.'/'.$hotelId.'-'.$id.'.json';
            $file=@fopen($path,'xb');
            if(!$file)throw new RuntimeException('storage');
            $target=$path;
            try{
                if(!@chmod($path,0600) || @fwrite($file,$data)!==strlen($data) || !@fsync($file))throw new RuntimeException('storage');
            }finally{fclose($file);}
            query('INSERT OR REPLACE INTO settings(key,value) VALUES(:key,:value)',
                ['key'=>orders_key($hotelId),'value'=>"$epoch:$digest:$id"]);
        }
        $db->exec('COMMIT');
    }catch(Throwable $e){
        if($target!==null)@unlink($target);
        $db->exec('ROLLBACK');
        throw $e;
    }
    foreach($old as $path)if(!@unlink($path) && file_exists($path))error_log('Order snapshot cleanup failed');
}

function orders_sync(int $hotelId,array $snapshot): int {
    orders_store($hotelId,$snapshot);
    return count($snapshot['orders']);
}

/** Trusted adapter only. Do all paging outside the publication transaction. */
function orders_sync_pages(int $hotelId,string $from,string $to,callable $read): int {
    $slug=rows('SELECT slug FROM hotels WHERE id=:id',['id'=>$hotelId])[0]['slug']??null;
    $snapshot=['hotel_id'=>$hotelId,'hotel_slug'=>$slug,'from'=>$from,'to'=>$to,'complete'=>true,
        'generated_at'=>date('c'),'orders'=>[]];
    orders_validate($hotelId,$snapshot);
    $cursor=null;$seen=[];$total=null;
    do{
        $page=$read($hotelId,$slug,$from,$to,$cursor);
        if(!is_array($page) || count($page)!==9 || !array_key_exists('next',$page) || !is_int($page['total']??null)
            || $page['total']<0 || $page['total']>2000)throw new InvalidArgumentException('page');
        if($cursor===null){$total=$page['total'];$snapshot['generated_at']=$page['generated_at']??null;}
        foreach(['hotel_id','hotel_slug','from','to','generated_at'] as $key)
            if(($page[$key]??null)!==$snapshot[$key])throw new InvalidArgumentException('scope');
        $cursor=$page['next'];
        if($page['total']!==$total || ($page['complete']??null)!==($cursor===null)
            || ($cursor!==null && (!is_string($cursor) || $cursor==='' || strlen($cursor)>512 || isset($seen[$cursor]) || count($seen)>=99)))
            throw new InvalidArgumentException('page');
        $seen[$cursor]=true;
        unset($page['total'],$page['next']);
        $page['complete']=true;
        orders_validate($hotelId,$page);
        if(count($snapshot['orders'])+count($page['orders'])>$total)throw new InvalidArgumentException('count');
        array_push($snapshot['orders'],...$page['orders']);
    }while($cursor!==null);
    if(count($snapshot['orders'])!==$total)throw new InvalidArgumentException('count');
    return orders_sync($hotelId,$snapshot);
}

function orders_snapshot(int $hotelId): ?array {
    $pointer=orders_pointer($hotelId);
    if(!$pointer || is_link(ORDERS_DIR))return null;
    [$epoch,$digest,$path]=$pointer;
    if(is_link($path) || !is_file($path))return null;
    $data=@file_get_contents($path,false,null,0,ORDERS_BYTES+1);
    if($data===false || !hash_equals($digest,hash('sha256',$data)))return null;
    $snapshot=orders_json($data);
    return orders_validate($hotelId,$snapshot)===$epoch?$snapshot:null;
}

// Compare whole components, not arbitrary substrings. CJK also allows adjacent pairs.
function orders_name(string $name): array {
    $name=mb_strtolower(mb_convert_kana($name,'asKV','UTF-8'),'UTF-8');
    preg_match_all('/[\p{L}\p{M}]+/u',$name,$parts);
    $tokens=[];
    foreach($parts[0] as $part){
        if(mb_strlen($part,'UTF-8')>=2)$tokens[$part]=true;
        preg_match_all('/(?=([\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]{2}))/u',$part,$pairs);
        foreach($pairs[1] as $pair)$tokens[$pair]=true;
    }
    $compact=implode('',$parts[0]);
    sort($parts[0],SORT_STRING);
    return [$compact,$tokens,implode(' ',$parts[0])];
}

function orders_registrations(int $hotelId,string $from,string $to,string $firstEnd,string $lastEnd): array {
    $guests=rows('SELECT b.id,b.reference,b.guest_count,substr(b.arrival,1,10) AS start,
            substr(b.departure,1,10) AS end,g.name FROM bookings b LEFT JOIN guests g ON g.booking_id=b.id
            WHERE b.hotel_id=:hotel AND b.deleted_at IS NULL AND
            ((b.arrival>=date(:start,"-1 day") AND b.arrival<date(:end,"+2 days"))
            OR (b.departure>=:first AND b.departure<:last)) ORDER BY b.id,g.id LIMIT 5001',
            ['hotel'=>$hotelId,'start'=>$from,'end'=>$to,'first'=>$firstEnd,'last'=>$lastEnd.'Z']);
    if(count($guests)>5000)throw new RuntimeException('limit');
    $groups=[];
    foreach($guests as $g){
        $key=$g['start'].'/'.$g['end'];
        $groups[$key][$g['id']]??=['reference'=>$g['reference'],'declared'=>$g['guest_count'],'names'=>[]];
        if($g['name']!==null)$groups[$key][$g['id']]['names'][]=orders_name($g['name']);
    }
    return $groups;
}

// Only flag unassigned stays as possible date errors; never count them as a match.
function orders_date_candidates(array $order,array $unassigned): array {
    [, $tokens]=orders_name($order['guest_name']);
    $near=[];
    foreach(['-1 day','+1 day'] as $offset){
        $near[date('Y-m-d',strtotime($order['check_in'].' '.$offset)).'/'.date('Y-m-d',strtotime($order['check_out'].' '.$offset))]=true;
    }
    $refs=[];
    foreach($unassigned as $key=>$records){
        [$start,$end]=explode('/',$key);
        if($start!==$order['check_in'] && $end!==$order['check_out'] && !isset($near[$key]))continue;
        foreach($records as $record){
            foreach($record['names'] as [, $components]){
                if(array_intersect_key($tokens,$components)){
                    $refs[]=$record['reference'];
                    if(count($refs)>=50)return $refs;
                    break;
                }
            }
        }
    }
    return $refs;
}

function orders_compare(array $order,array $records,bool $ambiguous,array $dateCandidates): array {
    $issues=[];$seen=[];$references=[];$registered=0;$match=false;
    [, $tokens]=orders_name($order['guest_name']);
    if($dateCandidates)$issues['date']=true;
    if($ambiguous && $records){
        $issues['ambiguous']=true;
        $registered=null;
        $references=array_column(array_slice($records,0,50),'reference');
        $records=[];
    }
    foreach($records as $record){
        $references[]=$record['reference'];
        if(count($record['names'])!==$record['declared'])$issues['roster']=true;
        foreach($record['names'] as [$name,$components,$sorted]){
            if($name===''){$issues['roster']=true;continue;}
            $registered++;
            if(isset($seen[$name]) || isset($seen[$sorted]))$issues['duplicate']=true;
            $seen[$name]=$seen[$sorted]=true;
            if(array_intersect_key($tokens,$components))$match=true;
        }
    }
    if($records && !$match)$issues['name']=true;
    if($records && $registered!==$order['guest_count'])$issues['count']=true;
    $status=$issues?'review':($records?'matched':'missing');
    $issues=array_keys($issues);
    return $order+compact('status','registered','references','issues')+['date_candidates'=>$dateCandidates];
}

function orders_report(int $hotelId,?string $day=null): ?array {
    global $db;
    $db->exec('BEGIN');
    try{
        $snapshot=orders_snapshot($hotelId);
        if(!$snapshot || ($day!==null && (!orders_day($day) || $day<$snapshot['from'] || $day>$snapshot['to'])))return null;
        $summary=['missing'=>0,'review'=>0,'matched'=>0];$rows=[];$slots=[];$orders=[];
        foreach($snapshot['orders'] as $order){
            $key=$order['check_in'].'/'.$order['check_out'];
            $slots[$key]=($slots[$key]??0)+1;
            if($day===null || $order['check_in']===$day)$orders[]=$order;
        }
        $ends=array_column($orders,'check_out');
        $groups=$ends?orders_registrations($hotelId,$day??$snapshot['from'],$day??$snapshot['to'],min($ends),max($ends)):[];
        $unassigned=array_diff_key($groups,$slots);
        foreach($orders as $order){
            $key=$order['check_in'].'/'.$order['check_out'];
            $row=orders_compare($order,$groups[$key]??[],$slots[$key]>1,orders_date_candidates($order,$unassigned));
            $summary[$row['status']]++;
            $rows[]=$row;
        }
        unset($snapshot['orders']);
        return $snapshot+compact('summary','rows');
    }finally{$db->exec('ROLLBACK');}
}

function orders_summary(int $hotelId,string $day): ?array {
    try{return orders_report($hotelId,$day)['summary']??null;}catch(Throwable $e){return null;}
}

require_once __DIR__.'/orders_panel.php';
