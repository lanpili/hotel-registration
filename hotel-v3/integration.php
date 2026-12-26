<?php
function integration_enabled(string $key): bool {return setting('integration_'.$key)==='1';}

// Use the same physical site path in HTTP and cron, even for a subdomain.
function integration_secret_dir(bool $create=false):string {
    $configured=getenv('ARASHI_SECRET_DIR');
    $public=null;
    for($path=__DIR__;dirname($path)!==$path;$path=dirname($path)){
        if(in_array(strtolower(basename($path)),['www','public_html','htdocs','httpdocs'],true))$public=$path;
    }
    $root=realpath(($_SERVER['DOCUMENT_ROOT']??'')?:__DIR__);
    if(!$root||(!$configured&&!$public))throw new RuntimeException('secret_dir');
    $candidate=$configured?:dirname($public).'/.arashi-'.substr(hash('sha256',__DIR__),0,20);
    if(!str_starts_with($candidate,DIRECTORY_SEPARATOR)&&!preg_match('~^[A-Za-z]:[\\\\/]~',$candidate))
        throw new RuntimeException('secret_dir');
    $outside=static function(string $dir)use($root,$public):void {
        foreach(array_filter([$root,$public,__DIR__]) as $base){
            if(str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower($base.DIRECTORY_SEPARATOR)))
                throw new RuntimeException('secret_dir');
        }
    };
    $outside($candidate);
    if(!$configured&&$create&&!is_dir($candidate)&&!@mkdir($candidate,0700)&&!is_dir($candidate))
        throw new RuntimeException('secret_write');
    $dir=@realpath($candidate);
    if(!$dir||!is_dir($dir)||is_link($candidate))throw new RuntimeException('secret_dir');
    $outside($dir);
    if(!$configured&&DIRECTORY_SEPARATOR==='/'&&(@fileperms($dir)&0077)!==0)
        throw new RuntimeException('secret_write');
    return $dir;
}
function integration_save_secret(string $secret): void {
    $dir=integration_secret_dir(true);
    $tmp=@tempnam($dir,'key');
    if(!$tmp)throw new RuntimeException('secret_write');
    try{
        if(dirname($tmp)!==$dir||!@chmod($tmp,0600)||@file_put_contents($tmp,$secret)!==64||!@rename($tmp,$dir.'/arashi.key'))
            throw new RuntimeException('secret_write');
    }finally{
        if(is_file($tmp))@unlink($tmp);
    }
}
function integration_secret(): string {
    try{$file=integration_secret_dir().'/arashi.key';}
    catch(RuntimeException){return '';}
    $s=is_link($file)?false:@file_get_contents($file);
    return is_string($s)&&preg_match('/^[a-f0-9]{64}$/D',$s)?$s:'';
}
function integration_endpoint(string $input):array {
    $url=trim($input);
    if(!str_contains($url,'://'))$url='https://'.$url;
    if(!preg_match('~\Ahttps://([a-z0-9.-]+\.[a-z]{2,63})(?::([1-9]\d{0,4}))?(/[a-z0-9/_.-]*)?\z~i',$url,$m)
        ||!filter_var($m[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))throw new RuntimeException('invalid_target');
    $host=strtolower($m[1]);
    $port=(int)(($m[2]??'')?:443);
    $path=$m[3]??'/';
    if($port>65535||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$path))throw new RuntimeException('invalid_target');
    return [$host,$port,'https://'.$host.($port===443?'':':'.$port).$path];
}
function integration_target(string $url): array {
    [$host,$port]=integration_endpoint($url);
    $ips=gethostbynamel($host)?:[];
    if(!$ips)throw new RuntimeException('dns_failed');
    foreach($ips as $ip){
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)
           ||preg_match('/^(?:0\.|100\.(?:6[4-9]|[789]\d|1[01]\d|12[0-7])\.|192\.0\.|192\.88\.99\.|198\.(?:18|19|51)\.|203\.0\.113\.|(?:22[4-9]|23\d)\.|168\.63\.129\.16$)/',$ip))
            throw new RuntimeException('address_forbidden');
    }
    return [$host,$ips[0],$port];
}
function integration_queue(string $type,int $id,array $data): ?string {
    if(!integration_enabled('webhook'))return null;
    $hex=bin2hex(random_bytes(16));
    $hex[12]='4';$hex[16]='89ab'[random_int(0,3)];
    $event=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split($hex,4));
    $now=date('c');
    $payload=json_encode(['version'=>'1.0','event_id'=>$event,'event'=>$type,'timestamp'=>$now,'data'=>(object)$data],JSON_THROW_ON_ERROR);
    $revision=$data['revision']??0;
    query('INSERT INTO integration_outbox(event_id,event_type,booking_id,revision,payload,created_at,available_at)
        VALUES(:event,:type,:id,:revision,:payload,:now,:now)',compact('event','type','id','revision','payload','now'));
    return $event;
}
// Never expose the invite URL, random code, guest details or external identifier in a webhook.
function integration_invitation(array $b,bool $detail=false):?array {
    if(empty($b['invitation_id']))return null;
    $row=rows("SELECT i.id,i.source,i.order_id,i.status,i.expires_at,i.arrival,i.departure,i.guest_count,
        (SELECT COALESCE(SUM(x.guest_count),0) FROM bookings x WHERE x.invitation_id=i.id AND x.hotel_id=i.hotel_id AND x.deleted_at IS NULL) AS registered
        FROM invitations i WHERE i.id=:id AND i.hotel_id=:hotel",['id'=>(int)$b['invitation_id'],'hotel'=>(int)$b['hotel_id']])[0]??null;
    if(!$row)throw new RuntimeException('Invalid registration association');
    $info=['id'=>(int)$row['id'],'registered'=>(int)$row['registered'],'expected'=>(int)$row['guest_count'],
        'dates_changed'=>substr($b['arrival'],0,10)!==$row['arrival']||substr($b['departure'],0,10)!==$row['departure']];
    if($detail){
        if($row['status']==='active' && min($row['expires_at'],(int)strtotime($row['departure'].' 11:00:00 Asia/Tokyo'))<=time())$row['status']='expired';
        $info+=['source'=>$row['source'],'order_id'=>$row['order_id'],'status'=>$row['status']];
    }
    return $info;
}
function integration_emit(string $type,int $id,?array $unused=null):?string {
    $b=rows('SELECT * FROM bookings WHERE id=:id',compact('id'))[0];
    [$b['arrival'],$b['departure']]=roster_period($b);
    $last=rows('SELECT * FROM integration_changes WHERE booking_id=:id ORDER BY revision DESC LIMIT 1',compact('id'))[0]??null;
    $rev=($last['revision']??0)+1;
    $loc=['hotel_id'=>$b['hotel_id'],'check_in'=>substr($b['arrival'],0,10),'check_out'=>substr($b['departure'],0,10)];
    $old=$last?['hotel_id'=>$last['hotel_id'],'check_in'=>$last['cin'],'check_out'=>$last['cout']]:null;
    if($old===$loc)$old=null;
    $count=count(integration_names($id));
    $data=['registration_id'=>$b['reference'],'revision'=>$rev,'guest_count'=>$count]+$loc;
    if($binding=integration_invitation($b))$data['invitation']=$binding;
    if($old)$data['previous']=$old;
    query('INSERT INTO integration_changes(booking_id,ref,revision,hotel_id,cin,cout,stamp,deleted,old_hotel,old_in,old_out)
        VALUES(:id,:ref,:rev,:hotel_id,:check_in,:check_out,:stamp,:deleted,:oh,:oi,:oo)',
        $loc+['id'=>$id,'ref'=>$b['reference'],'rev'=>$rev,'stamp'=>date('c'),'deleted'=>$b['deleted_at'],
        'oh'=>$old['hotel_id']??null,'oi'=>$old['check_in']??null,'oo'=>$old['check_out']??null]);
    return integration_queue($type,$id,$data);
}
function integration_names(int $id):array {
    return array_values(array_filter(array_column(rows('SELECT name FROM guests WHERE booking_id=:id ORDER BY id',compact('id')),'name'),fn($v)=>trim($v)!==''));
}
