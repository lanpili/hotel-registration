<?php
require __DIR__.'/app.php';
require __DIR__.'/backup.php';
require_once __DIR__.'/uploads.php';
require __DIR__.'/auto_backup.php';
require_once __DIR__.'/updater.php';
require_once __DIR__.'/update_feed.php';
require_once __DIR__.'/integration.php';
require_once __DIR__.'/delivery.php';
header('Cache-Control: no-store');
$message='';$error=false;
$view=is_string($_GET['view']??null)?$_GET['view']:(isset($_GET['date'])||isset($_GET['q'])||isset($_GET['sort'])||isset($_GET['export'])||isset($_GET['page'])?'records':'home');
if($view==='settings')$view='hotels';
$hasHotels=(bool)rows('SELECT id FROM hotels LIMIT 1');
if(!$hasHotels&&in_array($view,['home','orders','monthly','records','deleted'],true))$view='hotels';
$action=$_POST['action']??'';
$hasAdmin=(int)$db->querySingle('SELECT COUNT(*) FROM admins')>0;
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        check_upload_request();csrf();
        if($action==='setup'){
            if($hasAdmin)throw new RuntimeException(t('管理员已设置，请登录。'));
            $username=input($_POST,'username',100);
            if($username==='')throw new RuntimeException(t('请输入用户名。'));
            $password=$_POST['password']??'';
            if(!valid_password($password)||$password!==($_POST['confirm']??''))throw new RuntimeException(t('密码至少6位，仅限数字和英文字母，且两次输入一致。'));
            $hash=password_hash($password,PASSWORD_DEFAULT);
            query('INSERT INTO admins(username,password_hash) SELECT :user,:hash WHERE NOT EXISTS (SELECT 1 FROM admins)',['user'=>$username,'hash'=>$hash]);
            if($db->changes()!==1)throw new RuntimeException(t('管理员已设置，请登录。'));
            session_regenerate_id(true);$_SESSION['admin_id']=$db->lastInsertRowID();$_SESSION['auth_stamp']=$hash;
            unset($_SESSION['admin_hotel_id']);desk_log('setup');
            header('Location: admin.php?view=settings');exit;
        }elseif($action==='login'){
            $address=(string)($_SERVER['REMOTE_ADDR']??'unknown');
            $throttle=rows('SELECT * FROM login_throttle WHERE address=:address',['address'=>$address])[0]??['failures'=>0,'blocked_until'=>0];
            if((int)$throttle['blocked_until']>time())throw new RuntimeException(t('请稍后再试。'));
            $user=rows('SELECT * FROM admins WHERE username=:name',['name'=>input($_POST,'username',100)])[0]??null;
            $password=$_POST['password']??'';
            if(!$user||!is_string($password)||!password_verify($password,$user['password_hash'])){
                $failures=(int)$throttle['failures']+1;
                query('INSERT OR REPLACE INTO login_throttle(address,failures,blocked_until) VALUES(:address,:failures,:until)', ['address'=>$address,'failures'=>$failures>=5?0:$failures,'until'=>$failures>=5?time()+60:0]);
                throw new RuntimeException(t('账号或密码不正确。'));
            }
            query('DELETE FROM login_throttle WHERE address=:address',['address'=>$address]);
            session_regenerate_id(true);$_SESSION['admin_id']=$user['id'];$_SESSION['auth_stamp']=$user['password_hash'];
            desk_log('login');header('Location: admin.php');exit;
        }else{
            require_admin();
            if(is_string($action)&&str_starts_with($action,'integration_')&&!in_array($_SERVER['HTTPS']??'',['on','1'],true))throw new RuntimeException('HTTPS required');
            if($action==='logout'){desk_log('logout');$_SESSION=[];session_destroy();header('Location: admin.php');exit;}
            $auditBooking=null;
            if(in_array($action,['manage_files','assign_file','delete_file','add_roster_guest','edit','delete','restore','purge'],true))$auditBooking=require_booking_hotel((int)($_POST['id']??0));
            if(in_array($action,['orders_import','orders_clear'],true)){
                $view='orders';$orderHotel=(int)($_POST['hotel_id']??0);
                if($orderHotel<1||!rows('SELECT id FROM hotels WHERE id=:id',['id'=>$orderHotel])||
                   (isset($_GET['hotel_id'])&&(int)$_GET['hotel_id']!==$orderHotel))throw new RuntimeException(t('输入内容过长或格式错误。'));
                $_GET['hotel_id']=$orderHotel;
                require_once __DIR__.'/orders.php';
                orders_action($action,$orderHotel);
                $message=t('操作完成。');
            }elseif(is_string($action)&&str_starts_with($action,'backup_extra_')){
                // The transfer handler audits successful exports, downloads and restores.
                // A transport chunk is not a separate administrator operation.
                $view='backup';backup_action($action);
            }elseif($action==='save_system_name'){
                $systemName=input($_POST,'system_name',100);
                if($systemName==='')throw new RuntimeException(t('系统名称不能为空。'));
                query('INSERT INTO settings(key,value) VALUES(:key,:value) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['key'=>'system_name','value'=>$systemName]);
                $view='hotels';$message=t('系统名称已保存。');
            }elseif($action==='add_hotel'||$action==='save_hotel'){
                $id=(int)($_POST['id']??0);$name=input($_POST,'name',100);$slug=input($_POST,'slug',60);
                if($name==='')throw new RuntimeException(t('酒店名称不能为空。'));
                if(!$id&&!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',$slug))throw new RuntimeException(t('酒店名称和链接名称不能为空，链接名称请用英文小写、数字和短横线。'));
                $values=['name'=>$name,'slug'=>$slug,'address'=>input($_POST,'address',300),'phone'=>input($_POST,'phone',100),'map'=>google_map_url(input($_POST,'map_url',2048)),'embed'=>google_map_url(input($_POST,'map_embed',8000),true)];
                if($id){unset($values['slug']);query('UPDATE hotels SET name=:name,address=:address,phone=:phone,map_url=:map,map_embed=:embed WHERE id=:id',$values+['id'=>$id]);if($db->changes()!==1)throw new RuntimeException(t('输入内容过长或格式错误。'));$view='hotels';}
                else{query('INSERT INTO hotels(name,slug,folder_key,address,phone,map_url,map_embed,created_at) VALUES(:name,:slug,:folder,:address,:phone,:map,:embed,:created)',$values+['folder'=>$slug,'created'=>date('c')]);$newHotelId=(int)$db->lastInsertRowID();if(default_hotel_id()===0)query('INSERT INTO settings(key,value) VALUES(:key,:value) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['key'=>'default_hotel_id','value'=>(string)$newHotelId]);$_SESSION['admin_hotel_id']=$newHotelId;$currentHotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>$newHotelId])[0];$view='hotels';}
                $message=t('设置已保存。');
            }elseif($action==='deactivate_hotel'||$action==='activate_hotel'){
                $id=(int)($_POST['id']??0);$hotel=rows('SELECT id,active FROM hotels WHERE id=:id',['id'=>$id])[0]??null;
                if(!$hotel)throw new RuntimeException(t('输入内容过长或格式错误。'));
                $active=$action==='activate_hotel'?1:0;
                query('UPDATE hotels SET active=:active WHERE id=:id',['active'=>$active,'id'=>$id]);
                $view='hotels';$message=t($active?'酒店登记已重新开放。':'酒店已停用，记录和照片仍保留。');
            }elseif($action==='delete_hotel'){
                $id=(int)($_POST['id']??0);
                $db->exec('BEGIN IMMEDIATE');
                try{
                    $hotel=rows('SELECT id FROM hotels WHERE id=:id',['id'=>$id])[0]??null;
                    if(!$hotel)throw new RuntimeException(t('输入内容过长或格式错误。'));
                    if((int)rows('SELECT COUNT(*) AS total FROM bookings WHERE hotel_id=:id',['id'=>$id])[0]['total']>0)throw new RuntimeException(t('此酒店已有登记记录，不能删除；请停用以保留历史记录。'));
                    query('DELETE FROM hotels WHERE id=:id',['id'=>$id]);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                if(isset($dir)&&is_dir($dir))@rmdir($dir);
                $remainingHotels=hotels();
                if($remainingHotels){$currentHotel=$remainingHotels[0];$_SESSION['admin_hotel_id']=(int)$currentHotel['id'];}
                else{$currentHotel=['id'=>0,'name'=>'','slug'=>'','address'=>'','phone'=>'','map_url'=>'','map_embed'=>'','active'=>0,'folder_key'=>''];unset($_SESSION['admin_hotel_id']);}
                $view='hotels';$message=t('酒店已删除。');
            }elseif($action==='settings'){
                $id=(int)($_POST['hotel_id']??current_hotel()['id']);
                $values=['name'=>input($_POST,'hotel_name',100),'address'=>input($_POST,'hotel_address',300),'phone'=>input($_POST,'hotel_phone',100),'map'=>google_map_url(input($_POST,'hotel_map_url',2048)),'embed'=>google_map_url(input($_POST,'hotel_map_embed',8000),true)];
                if($values['name']==='')throw new RuntimeException(t('输入内容过长或格式错误。'));
                query('UPDATE hotels SET name=:name,address=:address,phone=:phone,map_url=:map,map_embed=:embed WHERE id=:id',$values+['id'=>$id]);
                $message=t('设置已保存。');$view='hotels';
            }elseif($action==='check_online_update'){
                $view='update';check_online_update();
            }elseif($action==='stage_online_update'){
                $view='update';stage_online_update();
            }elseif($action==='prepare_update'){
                $view='update';prepare_update($_FILES['update_zip']??[]);
            }elseif($action==='install_update'){
                $user=rows('SELECT password_hash FROM admins WHERE id=:id',['id'=>(int)$_SESSION['admin_id']])[0];
                $password=$_POST['current_password']??'';
                if(!is_string($password)||!password_verify($password,$user['password_hash']))throw new RuntimeException(t('账号或密码不正确。'));
                $installed=install_pending_update();$_SESSION['update_success']=$installed;
                desk_log('install_update');header('Location: admin.php?view=update');exit;
            }elseif($action==='integration_retention'){
                $days=input($_POST,'retention',3);
                if(!in_array($days,['0','30','90','180','365'],true))throw new RuntimeException(t('输入内容过长或格式错误。'));
                put_setting('integration_retention',$days);$view='integration';$message=t('设置已保存。');
            }elseif($action==='integration_settings'){
                $api=isset($_POST['api_enabled'])?'1':'0';$webhook=isset($_POST['webhook_enabled'])?'1':'0';
                
                $draftUrl=$url=input($_POST,'webhook_url',2048);
                try{
                    if($url!==''){
                        [,,$url]=integration_endpoint($url);
                        if($webhook==='1')integration_target($url);
                    }
                    if($webhook==='1'&&!$url)throw new RuntimeException('missing_url');
                    if($webhook==='1'&&!integration_secret())throw new RuntimeException('missing_secret');
                }catch(RuntimeException $err){
                    $messages=[
                        'invalid_target'=>['请输入公网域名或 HTTPS 地址，不含账号、查询参数或 # 片段。','公開ドメインまたは HTTPS URL を入力してください。認証情報、クエリ、フラグメントは使用できません。'],
                        'missing_url'=>['请填写接收地址。','送信先を入力してください。'],
                        'missing_secret'=>['请先取消勾选 Webhook 保存地址，再生成 Webhook Secret。','Webhook を無効にして保存し、Secret を生成してください。'],
                        'dns_failed'=>['无法解析公网 IPv4 地址，请检查域名或 DNS 设置。','公開 IPv4 アドレスを解決できません。DNS を確認してください。'],
                        'address_forbidden'=>['接收地址必须指向公网服务器。','公開サーバーを指定してください。']
                    ];
                    throw new RuntimeException($messages[$err->getMessage()][$lang==='ja'?1:0]??'Webhook URL');
                }
                $draftUrl=$url;
                $db->exec('BEGIN IMMEDIATE');
                try{
                    put_setting('integration_webhook_url',$url);
                    put_setting('integration_api',$api);
                    put_setting('integration_webhook',$webhook);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                $view='integration';$message=t('设置已保存。');
            }elseif($action==='integration_token'){
                $ids=array_values(array_unique(array_map('intval',$_POST['hotel_ids']??[])));$known=array_map('intval',array_column(hotels(),'id'));$ids=array_values(array_intersect($ids,$known));if(!$ids||empty($_POST['read_names']))throw new RuntimeException(t('请选择酒店。'));
                $plain=rtrim(strtr(base64_encode(random_bytes(36)),'+/','-_'),'=');query('INSERT INTO integration_tokens(read_names,token_hash,hotel_ids,created_at) VALUES(1,:hash,:hotels,:created)',['hash'=>hash('sha256',$plain),'hotels'=>json_encode($ids),'created'=>date('c')]);$newToken=$plain;$view='integration';
            }elseif($action==='integration_secret'){
                $view='integration';
                $secret=bin2hex(random_bytes(32));
                try{integration_save_secret($secret);}
                catch(RuntimeException $err){
                    if($err->getMessage()==='secret_write')throw new RuntimeException($lang==='ja'
                        ?'非公開フォルダーに書き込めません。PHP の書き込み権限と open_basedir を確認してください。'
                        :'无法写入网站外的密钥目录，请检查 PHP 写入权限和 open_basedir 限制。');
                    throw new RuntimeException($lang==='ja'
                        ?'Web 公開領域外に専用フォルダーを作成し、Web PHP と CRON の ARASHI_SECRET_DIR に同じ絶対パスを指定してください。'
                        :'无法确定安全目录。请在网站根目录外创建专用目录，并为 Web PHP 和 CRON 设置相同的 ARASHI_SECRET_DIR 绝对路径。');
                }
                $newSecret=$secret;
            }elseif($action==='integration_revoke'){
                query('UPDATE integration_tokens SET revoked_at=:now WHERE id=:id AND revoked_at IS NULL',['now'=>date('c'),'id'=>(int)($_POST['token_id']??0)]);$view='integration';
            }elseif($action==='integration_delete_token'){
                $view='integration';
                $id=filter_var($_POST['token_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!$id)throw new RuntimeException(t('输入内容过长或格式错误。'));
                $db->exec('BEGIN IMMEDIATE');
                try{
                    query('DELETE FROM integration_tokens WHERE id=:id AND revoked_at IS NOT NULL',['id'=>$id]);
                    if($db->changes()!==1)throw new RuntimeException($lang==='ja'?'取り消し済みの Token のみ削除できます。':'只能删除已撤销的 Token。');
                    query('DELETE FROM integration_rate WHERE bucket=:bucket',['bucket'=>(string)$id]);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                $message=$lang==='ja'?'Token を削除しました。':'Token 已删除。';
            }elseif(in_array($action,['integration_test','integration_retry'],true)){
                $view='integration';
                $rowId=(int)($_POST['event_row_id']??0);
                [$status,$result]=delivery_once($action==='integration_test'?'test':'retry',$rowId);
                $error=$result!=='';
                $message=delivery_message($status,$result);
            }elseif($action==='backup_settings'){
                $schedule=input($_POST,'schedule',10);$retention=input($_POST,'retention',2);
                if(!in_array($schedule,['off','daily','weekly','monthly'],true)||!ctype_digit($retention)||(int)$retention<1||(int)$retention>60)throw new RuntimeException(t('输入内容过长或格式错误。'));
                put_setting('auto_backup_schedule',$schedule);put_setting('auto_backup_retention',$retention);
                trim_auto_backups();
                $message=t('设置已保存。');$view='backup';
            }elseif($action==='manage_files'){
                $id=(int)($_POST['id']??0);$guests=booking_guests($id);$bookingHotel=rows('SELECT hotel_id FROM bookings WHERE id=:id',['id'=>$id])[0]??null;
                if(!$guests||!$bookingHotel)throw new RuntimeException(t('输入内容过长或格式错误。'));
                $uploads=validated_uploads();$replacement=(int)($_POST['replacement_id']??0);
                if(!$uploads||($replacement && count($uploads)!==1))throw new RuntimeException(t('替换时请选择一份文件；补传可选择多份。'));
                $saved=[];$old=null;$db->exec('BEGIN IMMEDIATE');
                try{
                    if($replacement){$old=rows('SELECT f.* FROM files f JOIN guests g ON g.id=f.guest_id WHERE f.id=:file AND g.booking_id=:booking',['file'=>$replacement,'booking'=>$id])[0]??null;if(!$old)throw new RuntimeException(t('输入内容过长或格式错误。'));}
                    $target=$old?(int)$old['guest_id']:(int)($_POST['owner_id']??$guests[0]['id']);
                    if(!in_array($target,array_map('intval',array_column($guests,'id')),true))throw new RuntimeException(t('输入内容过长或格式错误。'));
                    store_uploads($uploads,$target,$saved,(int)$bookingHotel['hotel_id']);
                    if($old)query('DELETE FROM files WHERE id=:id',['id'=>$replacement]);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');foreach($saved as $path)if(is_file($path))unlink($path);throw $err;}
                if($old && is_file(guest_file_path($old['stored_name'],$id)))unlink(guest_file_path($old['stored_name'],$id));
                $message=t('文件已保存。');$view='edit';$_GET['id']=$id;
            }elseif($action==='assign_file'){
                $id=(int)($_POST['id']??0);$fileId=(int)($_POST['file_id']??0);$target=(int)($_POST['owner_id']??0);
                query('UPDATE files SET guest_id=:target WHERE id=:file AND guest_id IN (SELECT id FROM guests WHERE booking_id=:booking) AND EXISTS (SELECT 1 FROM guests WHERE id=:target AND booking_id=:booking)',['file'=>$fileId,'target'=>$target,'booking'=>$id]);
                if($db->changes()!==1)throw new RuntimeException(t('输入内容过长或格式错误。'));
                $message=t('记录已保存。');$view='edit';$_GET['id']=$id;
            }elseif($action==='delete_file'){
                $id=(int)($_POST['id']??0);$fileId=(int)($_POST['file_id']??0);
                $file=rows('SELECT f.* FROM files f JOIN guests g ON g.id=f.guest_id WHERE f.id=:file AND g.booking_id=:booking',['file'=>$fileId,'booking'=>$id])[0]??null;
                if(!$file)throw new RuntimeException(t('输入内容过长或格式错误。'));
                query('DELETE FROM files WHERE id=:id',['id'=>$fileId]);if(is_file(guest_file_path($file['stored_name'],$id)))unlink(guest_file_path($file['stored_name'],$id));
                $message=t('操作完成。');$view='edit';$_GET['id']=$id;
            }elseif($action==='password'){
                $current=rows('SELECT * FROM admins WHERE id=:id',['id'=>(int)$_SESSION['admin_id']])[0];
                $old=$_POST['current_password']??'';$password=$_POST['password']??'';
                if(!is_string($old)||!password_verify($old,$current['password_hash']))throw new RuntimeException(t('账号或密码不正确。'));
                if(!valid_password($password)||$password!==($_POST['confirm']??''))throw new RuntimeException(t('密码至少6位，仅限数字和英文字母，且两次输入一致。'));
                $hash=password_hash($password,PASSWORD_DEFAULT);query('UPDATE admins SET password_hash=:hash WHERE id=:id',['hash'=>$hash,'id'=>(int)$_SESSION['admin_id']]);$_SESSION['auth_stamp']=$hash;session_regenerate_id(true);$message=t('密码已更新。');$view='password';
            }elseif($action==='add_roster_guest'){
                $id=(int)($_POST['id']??0);$view='edit';$_GET['id']=$id;
                $db->exec('BEGIN IMMEDIATE');
                try{
                    $booking=rows('SELECT guest_count,hotel_id,arrival,departure FROM bookings WHERE id=:id',['id'=>$id])[0]??null;
                    $existing=count(booking_guests($id));
                    if(!$booking||$existing>=10||($booking['guest_count']!==null&&$existing>=(int)$booking['guest_count']))throw new RuntimeException(t('输入内容过长或格式错误。'));
                    save_roster_guest($id,roster_guest([]));
                    $eventId=integration_emit('registration.updated',$id);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                delivery_on_commit($eventId);
                $message=t('记录已保存。');
            }elseif($action==='edit'){
                $id=(int)($_POST['id']??0);
                [$arrival,$departure]=dates($_POST);$room=input($_POST,'room',100);$remarks=input($_POST,'remarks',2000);
                $guestCount=guest_count($_POST);$view='edit';$_GET['id']=$id;
                $actualArrival=roster_datetime($_POST,'actual_arrival');$actualDeparture=roster_datetime($_POST,'actual_departure');
                if($actualDeparture!==''&&($actualArrival===''||$actualDeparture<=$actualArrival))throw new RuntimeException(t('离开时间必须晚于到达时间。'));
                $db->exec('BEGIN IMMEDIATE');
                $copies=[];
                try{
                    $source=require_booking_hotel($id);
                    $originalGuests=booking_guests($id);
                    $valid=[];foreach($originalGuests as $guest){$data=$_POST['guests'][$guest['id']]??null;if(!is_array($data))throw new RuntimeException(t('请填写所有必填项。'));$valid[$guest['id']]=roster_guest($data);}
                    if(count($valid)>$guestCount)throw new RuntimeException(t('输入内容过长或格式错误。'));
                    $target=(int)($_POST['target_hotel']??$source['hotel_id']);
                    if($target!==$source['hotel_id']){
                        if(!rows('SELECT id FROM hotels WHERE active=1 AND id=:target',compact('target'))||$source['deleted_at']!==null)throw new RuntimeException('invalid_hotel');
                        $dir=hotel_file_dir($target);
                        if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('file_transfer');
                        foreach(rows('SELECT f.stored_name FROM files f JOIN guests g ON f.guest_id=g.id WHERE g.booking_id=:id',compact('id')) as $file){
                            $name=$file['stored_name'];
                            if(!preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)$/D',$name))throw new RuntimeException('file_transfer');
                            $from=guest_file_path($name,$id);
                            $to=$dir.'/'.$name;
                            if(file_exists($to))throw new RuntimeException('file_exists');
                            $copies[$to]=$from;
                            if(!copy($from,$to)||hash_file('sha256',$from)!==hash_file('sha256',$to))throw new RuntimeException('file_transfer');
                        }
                        query('UPDATE bookings SET hotel_id=:target WHERE id=:id',compact('target','id'));
                    }
                    query('UPDATE bookings SET arrival=:arrival,departure=:departure,room=:room,remarks=:remarks,guest_count=:count,actual_arrival=:actualArrival,actual_departure=:actualDeparture WHERE id=:id',compact('arrival','departure','room','remarks','actualArrival','actualDeparture','id')+['count'=>$guestCount]);foreach($valid as $guestId=>$data)save_roster_guest($id,$data,$guestId);
                    $savedBooking=rows('SELECT * FROM bookings WHERE id=:id',compact('id'))[0];
                    $changed=$source!==$savedBooking||$originalGuests!==booking_guests($id);
                    $eventId=$changed?integration_emit('registration.updated',$id):null;
                    $db->exec('COMMIT');
                }catch(Throwable $err){
                    $db->exec('ROLLBACK');
                    foreach($copies as $to=>$from)if(is_file($to))unlink($to);
                    throw $err;
                }
                delivery_on_commit($eventId);
                foreach($copies as $from)unlink($from);
                $_SESSION['admin_hotel_id']=$target;
                $_GET['hotel_id']=$target;
                $message=t('记录已保存。');
            }elseif(in_array($action,['delete','restore','purge'],true)){
                $id=(int)($_POST['id']??0);
                if($action==='delete'||$action==='restore'){
                    $db->exec('BEGIN IMMEDIATE');
                    try{
                        if($action==='delete')query('UPDATE bookings SET deleted_at=:now WHERE id=:id AND deleted_at IS NULL',['now'=>date('c'),'id'=>$id]);
                        else query('UPDATE bookings SET deleted_at=NULL WHERE id=:id AND deleted_at IS NOT NULL',['id'=>$id]);
                        $eventId=$db->changes()?integration_emit($action==='delete'?'registration.deleted':'registration.restored',$id):null;
                        $db->exec('COMMIT');
                    }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                    delivery_on_commit($eventId);
                }
                else{
                    $db->exec('BEGIN IMMEDIATE');
                    try{$files=rows('SELECT f.stored_name,b.hotel_id FROM files f JOIN guests g ON g.id=f.guest_id JOIN bookings b ON b.id=g.booking_id WHERE b.id=:id AND b.deleted_at IS NOT NULL',['id'=>$id]);query('DELETE FROM bookings WHERE id=:id AND deleted_at IS NOT NULL',['id'=>$id]);$db->exec('COMMIT');}catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                    foreach($files as $file){$path=hotel_file_dir((int)$file['hotel_id']).'/'.$file['stored_name'];if(preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)$/',$file['stored_name'])&&is_file($path))unlink($path);}
                }
                $message=t('操作完成。');
            }elseif($action==='restore_backup'){
                $actor=rows('SELECT id,username FROM admins WHERE id=:id',['id'=>(int)$_SESSION['admin_id']])[0];
                restore_backup($_FILES['backup']??[]);desk_log('restore_backup',null,null,'ok',$actor);
                $_SESSION=[];session_destroy();header('Location: admin.php');exit;
            }
            if(is_string($action)){
                $auditHotel=$auditBooking['hotel_id']??null;
                if(in_array($action,['activate_hotel','deactivate_hotel','delete_hotel','save_hotel'],true))$auditHotel=$id;
                elseif($action==='add_hotel')$auditHotel=$newHotelId;
                elseif(in_array($action,['orders_import','orders_clear'],true))$auditHotel=$orderHotel;
                desk_log($action,$auditHotel,$auditBooking['id']??null,$error?'error':'ok');
            }
        }
    }catch(Throwable $err){$error=true;$message=$err instanceof RuntimeException?$err->getMessage():t('保存失败，请稍后重试。');error_log('Hotel admin: '.get_class($err));}
}
$authorized=admin();
if($authorized && !empty($_SESSION['update_success'])){$message=t('更新完成。').' v'.$_SESSION['update_success'];unset($_SESSION['update_success']);}
if($authorized){
    run_auto_backup();
    if($view==='home'||$view==='integration'){
        try{desk_trim_delivered();}catch(Throwable){error_log('Hotel: delivery log cleanup failed');}
    }
}
if($authorized && isset($_GET['auto_download'])){
    $name=input($_GET,'auto_download',100);
    $allowed=array_column(auto_backup_list(),'name');
    if(!in_array($name,$allowed,true)){http_response_code(404);exit;}
    desk_log('download_backup');header('Content-Type: application/zip');header('Cache-Control: no-store');header('Content-Disposition: attachment; filename="'.$name.'"');readfile(PRIVATE_DIR.'/backups/'.$name);exit;
}
if($authorized && isset($_GET['download_backup'])){
    try{$zip=make_backup();desk_log('download_backup');header('Content-Type: application/zip');header('Cache-Control: no-store');header('Content-Disposition: attachment; filename="hotel-backup-'.date('Ymd-His').'.zip"');readfile($zip);unlink($zip);exit;}catch(Throwable $err){$error=true;$message=$err instanceof RuntimeException?$err->getMessage():t('保存失败，请稍后重试。');error_log('Backup failed: '.get_class($err));}
}
$search=input($_GET,'q',150);$date=input($_GET,'date',10);$deleted=$view==='deleted';
$explicitHotelSelection=isset($_GET['hotel_id']);
$hasHotels=(bool)rows('SELECT id FROM hotels LIMIT 1');
$requestedHotelId=(int)($_GET['hotel_id']??($authorized?($_SESSION['admin_hotel_id']??default_hotel_id()):current_hotel()['id']));
$selectedHotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>$requestedHotelId])[0]??null;
if($authorized&&!$selectedHotel&&$explicitHotelSelection){http_response_code(404);exit('Hotel not found');}
if($authorized&&!$selectedHotel&&$hasHotels){$selectedHotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>default_hotel_id()])[0]??rows('SELECT * FROM hotels ORDER BY id LIMIT 1')[0]??null;}
if(!$selectedHotel)$selectedHotel=current_hotel();
$selectedHotelId=(int)$selectedHotel['id'];
if($authorized&&$selectedHotelId>0)$_SESSION['admin_hotel_id']=$selectedHotelId;
elseif($authorized)unset($_SESSION['admin_hotel_id']);
$sort=($_GET['sort']??'latest')==='arrival'?'arrival':'latest';
$order=$sort==='arrival'?'b.arrival ASC, b.id DESC':'b.id DESC';
$where='b.deleted_at IS '.($deleted?'NOT ':'').'NULL AND b.hotel_id=:hotel';$params=['hotel'=>$selectedHotelId];

if($search!==''){$where.=" AND (b.reference LIKE :q ESCAPE '\' OR EXISTS(SELECT 1 FROM guests g WHERE g.booking_id=b.id AND (g.name LIKE :q ESCAPE '\' OR g.passport LIKE :q ESCAPE '\' OR g.contact LIKE :q ESCAPE '\')))";$params['q']='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';}
$mode=is_string($_GET['mode']??null)&&isset(desk_modes()[$_GET['mode']])?$_GET['mode']:'arrival';
$end=input($_GET,'end',10);

$flag=is_string($_GET['flag']??null)&&isset(desk_flags()[$_GET['flag']])?$_GET['flag']:'';
if($flag!=='')$where.=' AND '.desk_flag_sql($flag);
$where.=desk_date_filter($date,$end,$mode,$params);
$filters=['flag'=>$flag,'view'=>$view,'q'=>$search,'hotel_id'=>$selectedHotelId,'date'=>$date,'end'=>$end,'sort'=>$sort,'mode'=>$mode];
if(str_ends_with($where,' AND 0')){$message=desk_text('请检查日期范围。','日付範囲を確認してください。','Check the date range.');$error=true;}
if($authorized&&$view==='monthly'&&isset($_GET['xlsx'])){
    require_once __DIR__.'/monthly.php';
    try{
        monthly_download($selectedHotelId);
    }catch(Throwable){http_response_code(422);echo e(t('输入内容过长或格式错误。'));}
    exit;
}
if($authorized && isset($_GET['export'])){
    desk_log('records_csv',$selectedHotelId);
    header('Content-Type: text/csv; charset=utf-8');header('Cache-Control: no-store');header('Content-Disposition: attachment; filename="hotel-records-'.date('Ymd').'.csv"');echo "\xEF\xBB\xBF";$out=fopen('php://output','w');
    $headers=['登记编号','到达时间','离开时间','入住人数','房间号','姓名','国籍','地址','联系方式','性别','年龄','护照号码','备注'];fputcsv($out,array_map('t',$headers),',','"','');
    foreach(rows('SELECT b.reference,b.arrival,b.departure,b.guest_count,b.room,g.name,g.nationality,g.address,g.contact,g.sex,g.age,g.passport,b.remarks FROM bookings b JOIN guests g ON g.booking_id=b.id WHERE '.$where.' ORDER BY '.$order.', g.id ASC',$params) as $record){$record['nationality']=nationality_label($record['nationality']);$record=array_map(static function($v){$text=(string)$v;return preg_match('/^[\s]*[=+@-]/u',$text)?"'".$text:$text;},array_values($record));fputcsv($out,$record,',','"','');}fclose($out);exit;
}
head('后台管理',true);
notice($message,$error);
if(!$authorized): ?>
<section class="card login"><h2><?= e(t($hasAdmin?'管理员登录':'首次设置')) ?></h2>
<?php if(!$hasAdmin): ?><p class="help"><?= e(t('请设置管理员用户名和密码。密码至少6位，仅限数字和英文字母。')) ?></p><?php endif; ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $hasAdmin?'login':'setup' ?>"><div class="grid">

<?php field('账号','username','','text',true); field('密码','password','','password',true); if(!$hasAdmin)field('确认密码','confirm','','password',true); ?>
</div><div class="actions"><button type="submit"><?= e(t($hasAdmin?'登录':'创建管理员')) ?></button><?php if($hasHotels): ?><a href="index.php"><?= e(t('入住登记')) ?></a><?php endif; ?></div></form></section>
<?php else: ?>
<?php admin_nav($view==='edit'?'records':$view);desk_queue_alert(); ?>
<?php if(!empty($_SESSION['audit_failed'])){notice(desk_text('有操作未能写入日志。','操作履歴を保存できませんでした。','An audit entry could not be saved.'),true);unset($_SESSION['audit_failed']);} ?>
<?php if($view==='home'):
    require_once __DIR__.'/orders.php';desk_home($selectedHotelId);
elseif($view==='orders'): ?>
<div data-panel="orders"><?php require_once __DIR__.'/orders.php';orders_panel($selectedHotelId); ?></div>
<?php elseif($view==='monthly'): ?>
<div data-panel="monthly"><?php require_once __DIR__.'/monthly.php';monthly_panel($selectedHotelId); ?></div>
<?php elseif($view==='audit'):desk_audit();elseif($view==='hotels'): ?>
<section class="card"><h2><?= e(t('系统名称')) ?></h2><p class="help"><?= e(t('后台页眉显示名称；不影响客人看到的酒店名称。')) ?></p><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_system_name"><div class="grid"><label class="field"><span><?= e(t('系统名称')) ?></span><input type="text" name="system_name" value="<?= e(setting('system_name')) ?>" maxlength="100"></label></div><div class="actions"><button class="secondary"><?= e(t('保存')) ?></button></div></form></section>
<section class="card"><h2><?= e(t('酒店管理')) ?></h2><p class="help"><?= e(t('可使用同一管理员账号管理多家酒店。每家酒店有独立登记链接、资料和照片目录。')) ?></p><?php if(!$hasHotels): ?><p class="notice"><?= e(t('尚未添加酒店。请先添加第一家酒店；它将使用原登记链接。')) ?></p><?php endif; ?>
<h3><?= e(t('添加酒店')) ?></h3><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add_hotel"><div class="grid"><?php field('酒店名称','name');field('链接名称','slug'); ?><small class="help full"><?= e(t('链接名称请用英文小写、数字和短横线，例如 kuramae；链接：')) ?> <?= e(current_script_directory()) ?>/index.php?hotel=…</small><?php field('酒店地址','address');field('酒店电话','phone'); ?><label class="field"><span><?= e(t('Google地图链接')) ?></span><input type="url" name="map_url"></label><label class="field full"><span><?= e(t('地图嵌入代码')) ?></span><textarea name="map_embed"></textarea></label></div><div class="actions"><button><?= e(t('添加酒店')) ?></button></div></form></section>
<?php $hotelList=hotels();$defaultHotelId=default_hotel_id();foreach($hotelList as $hotel): $hotelId=(int)$hotel['id'];$bookingCount=(int)rows('SELECT COUNT(*) AS total FROM bookings WHERE hotel_id=:id',['id'=>$hotelId])[0]['total'];$isDefault=$hotelId===$defaultHotelId;$isActive=(int)$hotel['active']===1; ?>
<section class="card hotel-card"><div class="summary"><h3><?= e($hotel['name']) ?> <span class="help">#<?= $hotelId ?></span> <span class="status-pill <?= $isActive?'active':'inactive' ?>"><?= e(t($isActive?'营业中':'已停用')) ?></span></h3></div>
<div class="actions">
<?php if($isActive): ?><a class="button" target="_blank" rel="noopener" href="<?= e(hotel_url($hotel)) ?>"><?= e(t('打开入住登记页面')) ?></a><button class="secondary" type="button" data-copy-link="<?= e(hotel_url($hotel)) ?>"><?= e(t('复制链接')) ?></button><?php else: ?><span class="help"><?= e(t('登记链接已暂停')) ?></span><?php endif; ?>
<a class="button secondary" href="admin.php?view=records&amp;hotel_id=<?= $hotelId ?>"><?= e(t('查看登记记录')) ?>（<?= $bookingCount ?>）</a>
<form class="inline" method="post" data-confirm="<?= e(t($isActive?'停用后该登记链接将无法提交新登记，记录和照片保留。':'重新开放此酒店的登记链接？')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $isActive?'deactivate_hotel':'activate_hotel' ?>"><input type="hidden" name="id" value="<?= $hotelId ?>"><button class="secondary"><?= e(t($isActive?'停用酒店':'重新启用')) ?></button></form>
<?php if($bookingCount===0): ?><form class="inline" method="post" data-confirm="<?= e(t('删除后无法恢复。仅无登记记录的酒店可以删除。确认删除？')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="delete_hotel"><input type="hidden" name="id" value="<?= $hotelId ?>"><button class="danger"><?= e(t('删除酒店')) ?></button></form><?php endif; ?>
</div><p class="help"><?= e(t('固定登记链接')) ?>：<code><?= e(hotel_url($hotel)) ?></code></p>
<?php if($bookingCount>0): ?><p class="help"><?= e(t('此酒店已有登记记录，不能删除；请停用以保留历史记录。')) ?></p><?php endif; ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_hotel"><input type="hidden" name="id" value="<?= $hotelId ?>"><div class="grid"><?php field('酒店名称','name',$hotel['name']); ?><label class="field"><span><?= e(t('链接名称')) ?></span><input value="<?= e($isDefault?t('原链接'):$hotel['slug']) ?>" readonly><small class="help"><?= e(t($isDefault?'此酒店继续使用原登记链接。':'创建后不可修改，避免旧登记链接失效。')) ?></small></label><?php field('酒店地址','address',$hotel['address']);field('酒店电话','phone',$hotel['phone']); ?><label class="field"><span><?= e(t('Google地图链接')) ?></span><input type="url" name="map_url" value="<?= e($hotel['map_url']) ?>"></label><label class="field full"><span><?= e(t('地图嵌入代码')) ?></span><textarea name="map_embed"><?= e($hotel['map_embed']) ?></textarea></label></div><div class="actions"><button class="secondary"><?= e(t('保存')) ?></button></div></form></section>
<?php endforeach; ?>
<script>document.querySelectorAll('[data-copy-link]').forEach(button=>button.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(button.dataset.copyLink);const old=button.textContent;button.textContent=<?= json_encode(t('已复制'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;setTimeout(()=>button.textContent=old,1600);}catch(error){window.prompt(<?= json_encode(t('复制链接'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,button.dataset.copyLink);}}));</script>
<?php elseif($view==='settings'): ?>
<section class="card"><h2><?= e(t('酒店设置')) ?>：<?= e(current_hotel()['name']) ?></h2><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="hotel_id" value="<?= (int)current_hotel()['id'] ?>"><div class="grid"><?php field('酒店名称','hotel_name',current_hotel()['name']);field('酒店电话','hotel_phone',current_hotel()['phone']);field('酒店地址','hotel_address',current_hotel()['address']); ?>
<label class="field"><span><?= e(t('Google地图链接')) ?></span><input type="url" name="hotel_map_url" value="<?= e(current_hotel()['map_url']) ?>" maxlength="2048" placeholder="https://maps.app.goo.gl/…"></label>
<label class="field full"><span><?= e(t('地图嵌入代码')) ?></span><textarea name="hotel_map_embed" maxlength="8000"><?= e(current_hotel()['map_embed']) ?></textarea><small class="help"><?= e(t('在Google地图中找到酒店，点击分享→嵌入地图→复制HTML，粘贴到这里。也可以只粘贴嵌入链接。')) ?></small></label>
</div><div class="actions"><button><?= e(t('保存')) ?></button></div></form></section>
<?php elseif($view==='integration'): ?>
<?php define('HOTEL_ADMIN_GUIDE', true); require __DIR__.'/webhook_guide.php'; ?>
<section class="card integration"><h2><?= e(t('外部系统对接')) ?></h2><p class="help"><?= e(t('GET API 仅返回记录事实；新安装保持关闭。测试事件只有管理员主动触发时才会投递。')) ?></p>
<?php if(isset($newToken)): ?><div class="notice">API Token（<?= e(t('仅显示一次')) ?>）：<code><?= e($newToken) ?></code></div><?php unset($newToken);endif; ?>
<?php if(isset($newSecret)): ?><div class="notice">Webhook Secret（<?= e(t('仅显示一次')) ?>）：<code><?= e($newSecret) ?></code></div><?php unset($newSecret);endif; ?>
<form class="integration-stack" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="integration_settings"><label class="integration-option"><input type="checkbox" name="api_enabled" <?= integration_enabled('api')?'checked':'' ?>> <?= e(t('启用只读 API')) ?></label><label class="integration-option"><input type="checkbox" name="webhook_enabled" <?= integration_enabled('webhook')?'checked':'' ?>> <?= e(t('启用 Webhook')) ?></label><label class="field"><span><?= e(t('Webhook HTTPS URL')) ?></span><input name="webhook_url" placeholder="https://example.com/webhook" value="<?= e($draftUrl??setting('integration_webhook_url')) ?>" maxlength="2048"><small><?= $lang==='ja'?'ドメインのみの場合は HTTPS のルートに送信します。':'只填域名会自动补全 HTTPS 并使用根路径。接收端有专用路径时请填写完整地址。' ?></small></label><button><?= e(t('保存')) ?></button></form>
<div class="integration-actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="integration_secret"><button class="secondary"><?= e(t('生成/轮换 Webhook Secret')) ?></button></form>
<form method="post"><?= csrf_field() ?><button class="secondary" name="action" value="integration_test"><?= $lang==='ja'?'接続テスト':'测试连接' ?></button></form>
</div></section>
<section class="card integration"><h3><?= e(t('创建 API Token')) ?></h3><form class="integration-stack" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="integration_token"><label class="integration-option"><input required type="checkbox" name="read_names"><?= $lang==="ja"?"全宿泊者の氏名の読み取りを許可":"允许读取全部入住人姓名" ?></label><?php foreach(hotels() as $hotel): ?><label class="integration-option"><input type="checkbox" name="hotel_ids[]" value="<?= (int)$hotel['id'] ?>"> <?= e($hotel['name']) ?>（ID <?= (int)$hotel['id'] ?>）</label><?php endforeach; ?><button><?= e(t('生成 Token')) ?></button></form>
<h3><?= e(t('Token')) ?></h3>
<?php foreach(rows('SELECT id,hotel_ids,revoked_at FROM integration_tokens ORDER BY id DESC') as $token):
    $revoked=$token['revoked_at']!==null;
    $confirm=$lang==='ja'?'この取り消し済みの Token を完全に削除しますか？':'确定永久删除这条已撤销的 Token 记录吗？';
?>
<div class="integration-row">
    <span>#<?= (int)$token['id'] ?> <?= $lang==='ja'?'ホテル':'酒店' ?> <?= e($token['hotel_ids']) ?> <?= e(t($revoked?'已撤销':'有效')) ?></span>
    <form class="inline" method="post" <?php if($revoked): ?>data-confirm="<?= e($confirm) ?>"<?php endif; ?>>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $revoked?'integration_delete_token':'integration_revoke' ?>">
        <input type="hidden" name="token_id" value="<?= (int)$token['id'] ?>">
        <button class="danger"><?= e(t($revoked?'删除':'撤销')) ?></button>
    </form>
</div>
<?php endforeach; ?>
</section>
<section class="card integration"><h3><?= $lang==='ja'?'配信状況':'投递状态' ?></h3>
<?php
$retryLocale=['zh'=>0,'ja'=>1,'en'=>2][$lang]??0;
$cronState=rows("SELECT value FROM integration_settings WHERE key='cron_status'")[0]['value']??['暂无运行记录','実行記録なし','No runs recorded'][$retryLocale];
$workerPath=__DIR__.'/integration_worker.php';
$workerCommand="/usr/local/bin/php '".str_replace("'", "'\\''", $workerPath)."'";
$dispatchMode=match(true){
    function_exists('register_shutdown_function')&&function_exists('fastcgi_finish_request')=>'FastCGI',
    function_exists('register_shutdown_function')&&function_exists('litespeed_finish_request')=>'LiteSpeed',
    default=>$lang==='ja'?'即時送信（短いタイムアウト）':'立即投递（短超时）'
};
?>
<p><?= $lang==='ja'?'保存後の送信方式（Cron 不要）':'保存后的投递方式（无需 Cron）' ?> · <?= e($dispatchMode) ?></p>
<p class="help"><?= $lang==='ja'?'登録・編集・削除・復元の保存後に送信します。失敗した場合は手動で再送できます。':'新增、修改、删除和恢复登记后自动投递。失败时可在下方手动重发。' ?></p>
<details><summary><?= e(['自动补发（可选）','自動再送（任意）','Automatic retries (optional)'][$retryLocale]) ?></summary>
<p><?= e(['最近一次 CLI 队列运行','直近の CLI 実行','Last CLI run'][$retryLocale]) ?> · <?= e($cronState) ?></p>
<p class="help"><?= e(['仅检查配置（不会发送事件）','設定の確認のみ（イベントは送信されません）','Configuration check only (no events sent)'][$retryLocale]) ?></p>
<code><?= e($workerCommand) ?> --check</code>
<p class="help"><?= e(['自动补发（可选）：此命令会实际发送待投递事件。仅在需要时设置 Cron 每分钟运行一次。','自動再送（任意）：未配信のイベントを実際に送信します。必要な場合のみ Cron で毎分実行してください。','Live automatic retries (optional): this command can deliver pending events. Schedule it with Cron every minute only if needed.'][$retryLocale]) ?></p>
<code><?= e($workerCommand) ?></code>
</details>
<?php $stats=rows('SELECT max(delivered_at) ok,max(failed_at) bad,count(case when delivered_at is null then 1 end) pending FROM integration_outbox')[0]; ?>
<div class="integration-stats">
<?php foreach(['ok'=>['最近成功','最終成功'],'bad'=>['最近失败','最終失敗'],'pending'=>['积压','未配信']] as $key=>$labels): ?>
<div><?= e($labels[$lang==='ja'?1:0]) ?><strong><?= e((string)($stats[$key]??'—')) ?></strong></div>
<?php endforeach; ?></div>
<?php desk_queue(); ?></section>
<?php elseif($view==='update'): ?>
<section class="card"><h2><?= e(t('系统更新')) ?></h2><p class="help"><?= e(t('当前版本')) ?>：v<?= e(APP_VERSION) ?></p><p class="muted"><?= e(t('只上传可信来源提供的专用更新ZIP。安装前下载完整备份；程序更新不会修改登记数据、照片和酒店设置。')) ?></p>
<p class="help">PHP <?= e(PHP_VERSION) ?> · <?= $lang==='ja'?'更新元':'更新源' ?> <a href="<?= e(UPDATE_FEED_URL) ?>latest.json" target="_blank" rel="noreferrer">GitHub · lanpili/hotel-registration · updates</a></p>
<form method="post" action="admin.php?view=update"><?= csrf_field() ?><input type="hidden" name="action" value="check_online_update"><div class="actions"><button class="secondary"><?= e(t('检查更新')) ?></button></div></form>
<?php if($online=online_update_status()): ?>
<p class="help"><?= $lang==='ja'?'最終確認':'上次检查' ?> <?= e(date('Y-m-d H:i:s T',$online['checked_at'])) ?></p>
<?php
    $newer=version_compare($online['version'],APP_VERSION,'>');
    $compatible=version_compare(PHP_VERSION,$online['min_php'],'>=');
    $notes=$online['notes'][$lang]?:($online['notes']['en']?:$online['notes']['zh']);
?>
<h3><?= e(t($newer?'发现新版本':'没有可用的新版本。')) ?><?= $newer?'：v'.e($online['version']):'' ?></h3>
<p class="help"><?= e(t('发布版本')) ?>：v<?= e($online['version']) ?> · <?= e(t('最低PHP版本')) ?>：<?= e($online['min_php']) ?></p>
<?php if($notes!==''): ?><p class="help"><?= nl2br(e($notes)) ?></p><?php endif; ?>
<?php if($newer && !$compatible): notice(t('服务器PHP版本不满足更新要求。'),true);
elseif($newer && class_exists('ZipArchive')): ?>
<form method="post" action="admin.php?view=update"><?= csrf_field() ?><input type="hidden" name="action" value="stage_online_update"><div class="actions"><button><?= e(t('下载并预览')) ?></button></div></form>
<?php endif;endif; ?>
<hr>
<?php if(!class_exists('ZipArchive')): notice(t('更新需要ZIP组件。'),true); else: ?>
<form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="prepare_update"><label class="field"><span><?= e(t('上传更新包')) ?></span><input name="update_zip" type="file" accept=".zip" required></label><div class="actions"><button><?= e(t('校验并预览')) ?></button></div></form>
<?php $pending=pending_update();if($pending): ?>
<hr><h3><?= e(t('更新包版本')) ?>：v<?= e($pending['version']) ?></h3><p class="help"><?= count($pending['files']) ?> <?= e(t('程序文件')) ?></p>
<details><summary><?= e(t('程序文件')) ?></summary><ul><?php foreach(array_keys($pending['files']) as $path): ?><li><?= e($path) ?></li><?php endforeach; ?></ul></details>
<p class="help"><?= e(t('请在更新前复制保存恢复密钥。后台打不开时，可使用独立恢复入口恢复旧程序。')) ?></p>
<label class="field"><span><?= e(t('恢复密钥')) ?></span><input value="<?= e(update_recovery_key()) ?>" readonly autocomplete="off"></label><p><a href="recovery.php" target="_blank" rel="noopener"><?= e(t('独立恢复入口')) ?></a></p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="install_update"><label class="field"><span><?= e(t('当前密码')) ?></span><input name="current_password" type="password" autocomplete="current-password" required></label><div class="actions"><button><?= e(t('确认安装')) ?></button></div></form>
<?php endif;endif; ?></section>
<?php elseif($view==='password'): ?>
<section class="card"><h2><?= e(t('修改密码')) ?></h2><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="password"><div class="grid"><?php field('当前密码','current_password','','password',true);field('新密码','password','','password',true);field('确认密码','confirm','','password',true); ?></div><div class="actions"><button><?= e(t('保存')) ?></button></div></form></section>
<?php elseif($view==='backup'): ?>
<div data-panel="backup"><?php backup_panel(); ?></div>
<section class="card"><h2><?= e(t('完整备份')) ?></h2><p class="muted"><?= e(t('备份包含数据库、酒店设置、管理员和全部上传文件。')) ?></p><div class="notice"><?= e(t('完整备份 ZIP 未加密，包含登记资料和护照文件。请保存在非公开、安全的位置；恢复演练请使用独立测试副本。')) ?></div><a class="button" href="?view=backup&download_backup=1"><?= e(t('下载完整备份')) ?></a></section>
<section class="card"><h2><?= e(t('自动备份')) ?></h2><p class="help"><?= e(t('按日本时间，每个周期最多备份一次；后台访问或定时任务会执行到期备份。')) ?></p><p class="help"><?= e(t('无人访问时，后台的备份设置不会自行运行；请在 Sakura 设置定时任务，每天调用 maintenance.php。')) ?></p><p class="help"><?= e(t('自动备份按份数保留，不按容量限制；护照文件较多时请留意服务器空间。')) ?></p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="backup_settings"><div class="grid">
<label class="field"><span><?= e(t('自动备份')) ?></span><select name="schedule"><?php foreach(['off'=>'不自动备份','daily'=>'每天','weekly'=>'每周','monthly'=>'每月'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= auto_backup_schedule()===$value?'selected':'' ?>><?= e(t($label)) ?></option><?php endforeach; ?></select></label>
<label class="field"><span><?= e(t('保留份数')) ?></span><input name="retention" type="number" min="1" max="60" value="<?= auto_backup_retention() ?>" required></label></div><div class="actions"><button><?= e(t('保存')) ?></button></div></form>
<p class="help"><?= e(t('最近自动备份')) ?>：<?= e(setting('auto_backup_last_time')?:t('尚未自动备份')) ?></p>
<?php if(setting('auto_backup_error')!=='')notice(t('自动备份失败，请检查服务器空间和权限。'),true); ?>
<?php foreach(auto_backup_list() as $backup): ?><div class="actions"><span class="help"><?= e($backup['name']) ?> · <?= round($backup['size']/1024/1024,2) ?> MB</span><a class="button secondary" href="?auto_download=<?= e($backup['name']) ?>"><?= e(t('下载')) ?></a></div><?php endforeach; ?>
</section>
<section class="card"><h2><?= e(t('恢复')) ?></h2><p class="help"><?= $lang==='ja'?'新版のZIPバックアップを選択してください。復元前に現在のデータを自動バックアップします。復元後はバックアップ内の管理者情報で再ログインしてください。':'选择新版 ZIP 备份。恢复前会自动保存当前完整备份，恢复后请使用备份中的管理员账号重新登录。' ?></p><form method="post" enctype="multipart/form-data" data-confirm="<?= e($lang==='ja'?'現在のデータを選択したバックアップで上書きしますか？':'确认使用此备份覆盖新版当前数据？') ?>"><?= csrf_field() ?><input type="hidden" name="action" value="restore_backup"><input type="file" name="backup" accept=".zip" required><div class="actions"><button class="danger"><?= e(t('恢复')) ?></button></div></form></section>
<?php elseif($view==='edit'):
$booking=rows('SELECT * FROM bookings WHERE id=:id AND hotel_id=:hotel',['id'=>(int)($_GET['id']??0),'hotel'=>$selectedHotelId])[0]??null;
if($booking): $editGuests=booking_guests((int)$booking['id']);$guestLabels=[];foreach($editGuests as $i=>$guest)$guestLabels[(int)$guest['id']]=roster_guest_label($guest,$i); ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><section class="card"><h2><?= e(t('编辑')) ?> · <?= e($booking['reference']) ?></h2><div class="grid"><label class="field"><?= e(t('选择酒店')) ?><select name="target_hotel"><?php foreach(hotels() as $choice): ?><option value="<?= (int)$choice['id'] ?>" <?= $booking['hotel_id']===$choice['id']?'selected':'' ?>><?= e($choice['name']) ?></option><?php endforeach; ?></select></label><input type="hidden" name="hotel_id" value="<?= (int)$booking['hotel_id'] ?>"><?php field('到达时间','arrival',$booking['arrival'],'datetime-local',true);field('离开时间','departure',$booking['departure'],'datetime-local',true);foreach(['actual_arrival'=>'实际到达时间','actual_departure'=>'实际离开时间'] as $key=>$label): ?><label class="field"><span><?= e(rt($label)) ?></span><input type="datetime-local" name="<?= e($key) ?>" value="<?= e($booking[$key]) ?>"></label><?php endforeach; count_field($booking['guest_count']);field('房间号','room',$booking['room']); ?><label class="field full"><span><?= e(t('备注')) ?></span><textarea name="remarks" maxlength="2000"><?= e($booking['remarks']) ?></textarea></label></div></section>
<?php foreach($editGuests as $guest): $prefix='guests['.$guest['id'].']'; ?><section class="card"><h2><?= e($guestLabels[$guest['id']]) ?></h2><div class="grid"><?php roster_mode_field($prefix.'[passport_mode]',$guest['passport_mode']);foreach(['name'=>'姓名','nationality'=>'国籍','address'=>'地址','contact'=>'联系方式','passport'=>'护照号码','age'=>'年龄'] as $key=>$label)field($label,$prefix.'['.$key.']',(string)($guest[$key]??''),$key==='age'?'number':'text');roster_place_field('前一晚住宿地',$prefix.'[previous_place]',$guest['previous_place']);roster_place_field('下一目的地',$prefix.'[next_place]',$guest['next_place']); ?><label class="field"><span><?= e(t('性别')) ?></span><select name="<?= e($prefix) ?>[sex]"><?php foreach([''=>'请选择','male'=>'男','female'=>'女','other'=>'其他'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= $v===$guest['sex']?'selected':'' ?>><?= e(t($label)) ?></option><?php endforeach; ?></select></label></div></section><?php endforeach; ?><div class="actions"><button><?= e(t('保存')) ?></button><a class="button secondary" href="admin.php"><?= e(t('取消')) ?></a></div></form>
<?php if(count($editGuests)<($booking['guest_count']??10)): ?><form class="actions" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add_roster_guest"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><button class="secondary"><?= e(rt('补录同行者')) ?></button></form><?php endif; ?>
<section class="card"><h2><?= e(t('补传或替换文件')) ?></h2>
<?php $editFiles=rows('SELECT f.* FROM files f JOIN guests g ON g.id=f.guest_id WHERE g.booking_id=:id ORDER BY f.id',['id'=>(int)$booking['id']]); ?>
<div class="file-previews"><?php foreach($editFiles as $file): ?><article class="file-preview">
<?php if(str_starts_with($file['mime'],'image/')): ?><button type="button" class="preview-open" data-preview="file.php?id=<?= (int)$file['id'] ?>" data-name="<?= e($file['original_name']) ?>"><img src="file.php?id=<?= (int)$file['id'] ?>" alt="<?= e($file['original_name']) ?>" loading="lazy"></button><?php else: ?><a class="pdf-preview" target="_blank" rel="noopener" href="file.php?id=<?= (int)$file['id'] ?>">PDF</a><?php endif; ?>
<p class="preview-name"><?= e($file['original_name']) ?></p><p class="help"><?= e($guestLabels[$file['guest_id']]??'') ?></p>
<?php if(count($editGuests)>1): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="assign_file"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><input type="hidden" name="file_id" value="<?= (int)$file['id'] ?>"><label class="field"><span><?= e(rt('文件归属')) ?></span><select name="owner_id"><?php foreach($guestLabels as $id=>$label): ?><option value="<?= $id ?>" <?= $id===(int)$file['guest_id']?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><button class="secondary"><?= e(rt('重新关联文件')) ?></button></form><?php endif; ?>
<form method="post" data-confirm="<?= e(t('确认删除此文件？')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="delete_file"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><input type="hidden" name="file_id" value="<?= (int)$file['id'] ?>"><button class="danger"><?= e(t('删除')) ?></button></form></article><?php endforeach; ?></div>
<div id="feedback" class="notice error" hidden role="alert"></div>
<form id="fileUploadForm" method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="manage_files"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><input type="hidden" name="upload_count" value="0">
<div class="grid"><label class="field"><span><?= e(t('补传或替换文件')) ?></span><select name="replacement_id"><option value="0"><?= e(t('补传文件')) ?></option><?php foreach($editFiles as $file): ?><option value="<?= (int)$file['id'] ?>"><?= e(t('替换文件').'：'.$file['original_name']) ?></option><?php endforeach; ?></select></label>
<label class="field"><span><?= e(rt('文件归属')) ?></span><select name="owner_id"><?php foreach($guestLabels as $id=>$label): ?><option value="<?= $id ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
<label class="field"><span><?= e(t('护照照片或PDF')) ?></span><input id="passportFiles" type="file" name="documents[0][]" multiple accept="image/jpeg,image/png,image/webp,application/pdf"><small class="help"><?= e(t('替换时请选择一份文件；补传可选择多份。')) ?></small></label></div>
<p id="uploadStatus" class="help" aria-live="polite"></p><div id="filePreviews" class="file-previews"></div><div class="actions"><button id="submitButton"><?= e(t('保存')) ?></button></div></form></section>
<script>const copy=<?= json_encode(upload_messages(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>;const uploadLimits=<?= json_encode(upload_limits()) ?>;</script><script src="assets/uploads.js?v=<?= e(APP_VERSION) ?>"></script>
<script>document.getElementById('fileUploadForm').addEventListener('submit',event=>{if(!hotelUploads.ready()){event.preventDefault();return;}const files=hotelUploads.files();if(!files.length || (event.target.elements.replacement_id.value!=='0' && files.length!==1)){event.preventDefault();document.getElementById('feedback').textContent=<?= json_encode(t('替换时请选择一份文件；补传可选择多份。'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;document.getElementById('feedback').hidden=false;return;}const transfer=new DataTransfer();for(const file of files)transfer.items.add(file);document.getElementById('passportFiles').files=transfer.files;event.target.elements.upload_count.value=String(files.length);});</script>
<?php endif; else:
$count=(int)(rows('SELECT COUNT(*) AS total FROM bookings b WHERE '.$where,$params)[0]['total']??0);$pages=max(1,(int)ceil($count/10));$page=min($pages,max(1,(int)($_GET['page']??1)));$records=rows('SELECT b.* FROM bookings b WHERE '.$where.' ORDER BY '.$order.' LIMIT :limit OFFSET :offset',array_merge($params,['limit'=>10,'offset'=>($page-1)*10])); ?>
<form class="card" method="get"><input type="hidden" name="view" value="<?= e($view) ?>"><?php desk_filters($filters); ?><div class="grid search sort-search"><label class="field"><span><?= e(t('选择酒店')) ?></span><select name="hotel_id" onchange="this.form.requestSubmit()"><?php foreach(hotels() as $hotel): ?><option value="<?= (int)$hotel['id'] ?>" <?= (int)$hotel['id']===$selectedHotelId?'selected':'' ?>><?= e($hotel['name']) ?></option><?php endforeach; ?></select></label><label class="field"><span><?= e(t('搜索')) ?></span><input name="q" value="<?= e($search) ?>" placeholder="<?= e(t('搜索姓名、护照、联系方式或登记编号')) ?>" maxlength="150"><small class="help"><?= e(t('关键词使用包含匹配；记录量很大时搜索可能变慢。')) ?></small></label><label class="field"><span><?= e(t('排序方式')) ?></span><select name="sort" onchange="this.form.requestSubmit()"><option value="latest" <?= $sort==='latest'?'selected':'' ?>><?= e(t('最新登记')) ?></option><option value="arrival" <?= $sort==='arrival'?'selected':'' ?>><?= e(t('到达时间（由早到晚）')) ?></option></select></label></div><div class="actions"><button><?= e(t('搜索')) ?></button><a class="button secondary" href="?<?= e(http_build_query($filters+['export'=>1])) ?>"><?= e(t('导出CSV')) ?></a><span class="help"><?= e($selectedHotel['name']) ?> · <?= $count ?> <?= e(t('条记录')) ?></span></div></form>

<?php if(!$records): ?><div class="card empty"><?= e(t('没有符合条件的记录。')) ?></div><?php endif; ?>
<?php foreach($records as $booking):$guests=booking_guests((int)$booking['id']); ?>
<article class="card record"><div class="summary"><div><div class="reference"><?= e($booking['reference']) ?></div><h2><?= e(implode(' · ',array_column($guests,'name'))) ?></h2><div class="meta"><?= e(str_replace('T',' ',$booking['arrival'])) ?> → <?= e(str_replace('T',' ',$booking['departure'])) ?><?= $booking['room']!==''?' · '.e(t('房间号')).' '.e($booking['room']):'' ?></div></div><div class="actions"><a class="button secondary" href="?view=edit&amp;hotel_id=<?= $selectedHotelId ?>&amp;id=<?= (int)$booking['id'] ?>"><?= e(t('编辑')) ?></a><?php foreach($deleted?['restore'=>'恢复','purge'=>'彻底删除']:['delete'=>'删除'] as $act=>$label): ?><form class="inline" method="post" <?= $act==='restore'?'':'data-confirm="'.e(t($act==='purge'?'确认彻底删除记录和文件？无法恢复。':'确认删除？可以在已删除记录中恢复。')).'"' ?>><?= csrf_field() ?><input type="hidden" name="hotel_id" value="<?= $selectedHotelId ?>"><input type="hidden" name="action" value="<?= e($act) ?>"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><button class="<?= $act==='restore'?'secondary':'danger' ?>"><?= e(t($label)) ?></button></form><?php endforeach; ?></div></div>
<p class="meta"><?= e(t('入住人数')) ?>：<?= $booking['guest_count'] === null ? e(t('未填写')) : (int)$booking['guest_count'].' '.e(t('人')) ?></p>
<details><summary><?= e(rt('住宿者名簿')) ?></summary>
<?php $labels=[];foreach($guests as $index=>$guest): $labels[$guest['id']]=roster_guest_label($guest,$index); ?><div class="guest-summary"><h3><?= e($labels[$guest['id']]) ?></h3><div class="details"><?php foreach(['nationality'=>'国籍','passport'=>'护照号码','contact'=>'联系方式','address'=>'地址','sex'=>'性别','age'=>'年龄','previous_place'=>'前一晚住宿地','next_place'=>'下一目的地'] as $key=>$label):$value=$guest[$key];if($key==='nationality')$value=nationality_label($value);if($key==='sex')$value=t(['male'=>'男','female'=>'女','other'=>'其他'][$value]??'未填写'); ?><div><strong><?= e(rt($label)) ?></strong><?= e($value===null||$value===''?t('未填写'):$value) ?></div><?php endforeach; ?></div></div><?php endforeach; ?>
<?php if($booking['remarks']!==''): ?><p class="help"><?= e(t('备注')) ?>：<?= nl2br(e($booking['remarks'])) ?></p><?php endif; ?>
<?php $bookingFiles=rows('SELECT f.id,f.original_name,f.mime,f.guest_id FROM files f JOIN guests g ON g.id=f.guest_id WHERE g.booking_id=:id ORDER BY f.id',['id'=>(int)$booking['id']]); if($bookingFiles): ?>
<div class="file-previews admin-previews">
    <?php foreach($bookingFiles as $file): $fileUrl='file.php?id='.(int)$file['id']; ?>
    <article class="file-preview"><p class="help"><?= e($labels[$file['guest_id']]??'') ?></p>
        <?php if(in_array($file['mime'],['image/jpeg','image/png','image/webp'],true)): ?>
            <button type="button" class="preview-open" data-preview="<?= e($fileUrl) ?>" data-name="<?= e($file['original_name']) ?>" aria-label="<?= e(t('放大查看').'：'.$file['original_name']) ?>"><img src="<?= e($fileUrl) ?>" alt="<?= e($file['original_name']) ?>" loading="lazy"></button>
        <?php else: ?>
            <a class="pdf-preview" href="<?= e($fileUrl) ?>" target="_blank" rel="noopener">PDF</a>
        <?php endif; ?>
        <div class="preview-name"><?= e($file['original_name']) ?></div>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>
</details></article>
<?php endforeach; ?><nav class="pagination"><?php foreach([-1=>'上一页',1=>'下一页'] as $delta=>$label):if($page+$delta>=1&&$page+$delta<=$pages): ?><a class="button secondary" href="?<?= e(http_build_query($filters+['page'=>$page+$delta])) ?>"><?= e(t($label)) ?></a><?php endif;endforeach; ?><span class="help"><?= $page ?> / <?= $pages ?></span></nav>
<?php endif; endif; ?>
<script>document.querySelectorAll('form[data-confirm]').forEach(form=>form.addEventListener('submit',event=>{if(!confirm(form.dataset.confirm))event.preventDefault();}));</script>
<?php if($authorized): ?>
<dialog id="imagePreview" class="image-dialog" aria-labelledby="previewCaption">
    <form method="dialog"><button type="submit" class="secondary" aria-label="<?= e(t('关闭')) ?>"><?= e(t('关闭')) ?> ×</button></form>
    <img id="previewImage" alt="">
    <p id="previewCaption" class="preview-name"></p>
</dialog>
<script src="assets/admin-preview.js"></script>
<?php endif; ?>
<?php foot(!$authorized,false,false); ?>
