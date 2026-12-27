<?php
require __DIR__.'/app.php';
require __DIR__.'/backup.php';
require_once __DIR__.'/uploads.php';
require __DIR__.'/auto_backup.php';
require_once __DIR__.'/updater.php';
require_once __DIR__.'/update_feed.php';
require_once __DIR__.'/integration.php';
function registration_module(string $name):void {
    if(in_array($name,['hostex','relay'],true)){
        require_once __DIR__.'/relay.php';
        require_once __DIR__.'/relay_panel.php';
        require_once __DIR__.'/hostex.php';
        require_once __DIR__.'/hostex_sync.php';
        require_once __DIR__.'/hostex_panel.php';
    }
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
// Return only aggregate status. Never run normal page maintenance or a sync here.
if (isset($_GET['hx_status'])) {
    if ($_SERVER['REQUEST_METHOD']!=='GET' || !in_array($_SERVER['HTTPS']??'',['on','1'],true) || !admin()) {
        http_response_code(403);exit;
    }
    session_write_close();
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    registration_module('hostex');
    try {
        if (empty(hx_config()['enabled'])) { http_response_code(409);exit; }
        $reader=new SQLite3(PRIVATE_DIR.'/hostex.sqlite',SQLITE3_OPEN_READONLY);
        $reader->enableExceptions(true);
        $reader->busyTimeout(500);
        hx_status_fragment(hx_health($reader));
    } catch (Throwable) { http_response_code(503); }
    exit;
}
$message='';$error=false;
$view=$_GET['view']??'records';
if(!in_array($view,['records','deleted','edit','hotels','settings','backup','update','password','integration','audit'],true)){
    $view='records';
    // Retired views must not trigger a download on fallback.
    unset($_GET['export'],$_GET['auto_download'],$_GET['download_backup']);
}
$hasHotels=(bool)rows('SELECT id FROM hotels LIMIT 1');
if(!$hasHotels&&in_array($view,['records','deleted','edit'],true))$view='hotels';
// Do not propagate retired views through the language switcher.
if(isset($_GET['view'])&&$_GET['view']!==$view)$_GET['view']=$view;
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
            unset($_SESSION['admin_hotel_id'],$_SESSION['desk_scopes']);desk_log('setup');
            header('Location: admin.php?view=hotels');exit;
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
            unset($_SESSION['desk_scopes']);desk_log('login');header('Location: admin.php');exit;
        }else{
            require_admin();
            if(in_array($action,['party_reopen','party_rotate'],true)){
                if(!function_exists('party_admin_action')){http_response_code(404);exit;}
                party_admin_action($action);
                $hotelId=(int)($_POST['hotel_id']??$_GET['hotel_id']??$_SESSION['admin_hotel_id']??0);
                $url='admin.php?view=records&hotel_id='.$hotelId;
                if((desk_recall($hotelId)['view']??null)==='records'){
                    $url=desk_list_url('records',$hotelId,$_GET['desk_scope'],max(1,(int)($_GET['page']??1)));
                }
                header('Location: '.$url,true,303);exit;
            }
            if($action==='filter_records'){
                $view=($_POST['view']??'')==='deleted'?'deleted':'records';
                $_GET=['view'=>$view]+array_intersect_key($_POST,array_flip(['hotel_id','q','date','end','mode','flag','sort','export']));
            }
            if($action==='revoke_invitation_credential'){
                $id=$_POST['credential_id']??null;
                if(!in_array($_SERVER['HTTPS']??'',['on','1'],true) || !integration_enabled('api')
                    || ($_POST['confirm']??null)!=='1' || !is_string($id) || (int)$id<1 || (string)(int)$id!==$id){
                    http_response_code(403);exit;
                }
                query('UPDATE integration_tokens SET revoked_at=:at WHERE id=:id AND revoked_at IS NULL',
                    ['at'=>date('c'),'id'=>(int)$id]);
                header('Location: admin.php?view=integration',true,303);exit;
            }
            if(is_string($action) && str_starts_with($action,'sandbox_')){http_response_code(410);exit;}
            if(is_string($action) && preg_match('/^(hostex|relay)_/', $action,$match)){
                $module=$match[1];
                $view='integration';
                if(!in_array($_SERVER['HTTPS']??'',['on','1'],true))throw new RuntimeException('HTTPS required');
                registration_module($module);
                try{
                    switch ($module) {
                        case 'hostex': hostex_admin($action); break;
                        case 'relay': relay_admin($action); break;
                    }
                }catch(Throwable $failure){
                    throw new RuntimeException(desk_text('操作未完成，请检查配置和输入。','設定と入力内容を確認してください。','Action failed. Check settings and input.'));
                }
                header('Location: admin.php?view=integration#module-'.$module,true,303);exit;
            }
            if($action==='logout'){desk_log('logout');$_SESSION=[];session_destroy();header('Location: admin.php');exit;}
            $auditBooking=null;
            if(in_array($action,['manage_files','assign_file','delete_file','add_roster_guest','edit','delete','restore','purge'],true))$auditBooking=require_booking_hotel((int)($_POST['id']??0));
            if(is_string($action)&&str_starts_with($action,'orders_')){http_response_code(410);exit;}
            if(is_string($action)&&str_starts_with($action,'backup_extra_')){
                // The transfer handler audits successful exports, downloads and restores.
                // A transport chunk is not a separate administrator operation.
                $view='backup';backup_action($action);
            }elseif($action==='save_system_name'){
                $systemName=input($_POST,'system_name',100);
                if($systemName==='')throw new RuntimeException(t('系统名称不能为空。'));
                query('INSERT INTO settings(key,value) VALUES(:key,:value) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['key'=>'system_name','value'=>$systemName]);
                $view='settings';$message=t('系统名称已保存。');
            }elseif($action==='add_hotel'||$action==='save_hotel'){
                $id=filter_var($_POST['id']??0,FILTER_VALIDATE_INT);
                if($id===false || ($action==='add_hotel' ? $id!==0 : $id<=0))throw new RuntimeException(t('输入内容过长或格式错误。'));
                $view='hotels';
                if(!$id)$addDraft=array_filter(array_intersect_key($_POST,array_flip(['name','slug','address','phone','default_room','map_url','map_embed'])),'is_string');
                $name=input($_POST,'name',100);$slug=input($_POST,'slug',60);
                if($name==='')throw new RuntimeException(t('酒店名称不能为空。'));
                if(!$id&&!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',$slug))throw new RuntimeException(t('酒店名称和链接名称不能为空，链接名称请用英文小写、数字和短横线。'));
                $values=['name'=>$name,'slug'=>$slug,'address'=>input($_POST,'address',300),'phone'=>input($_POST,'phone',100),'map'=>google_map_url(input($_POST,'map_url',2048)),'embed'=>google_map_url(input($_POST,'map_embed',8000),true)];
                $room=array_key_exists('default_room',$_POST)?input($_POST,'default_room',100):null;
                $db->exec('BEGIN IMMEDIATE');
                try{
                    if($id){
                        unset($values['slug']);
                        query('UPDATE hotels SET name=:name,address=:address,phone=:phone,map_url=:map,map_embed=:embed WHERE id=:id',$values+['id'=>$id]);
                        if($db->changes()!==1)throw new RuntimeException(t('输入内容过长或格式错误。'));
                    }else{
                        if(rows('SELECT id FROM hotels WHERE slug=:slug OR folder_key=:slug',['slug'=>$slug]))throw new RuntimeException(desk_slug_taken());
                        query('INSERT INTO hotels(name,slug,folder_key,address,phone,map_url,map_embed,created_at) VALUES(:name,:slug,:folder,:address,:phone,:map,:embed,:created)',$values+['folder'=>$slug,'created'=>date('c')]);
                        $newHotelId=(int)$db->lastInsertRowID();
                        if(default_hotel_id()===0)put_setting('default_hotel_id',(string)$newHotelId);
                    }
                    if($room!==null)put_setting('default_room_'.($id?:$newHotelId),$room);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                if(!$id){
                    $_SESSION['admin_hotel_id']=$newHotelId;
                    $currentHotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>$newHotelId])[0];
                }
                $view='hotels';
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
                    if(desk_has_invitations($id))throw new RuntimeException(desk_invitation_history());
                    query('DELETE FROM hotels WHERE id=:id',['id'=>$id]);
                    query('DELETE FROM settings WHERE key=:key',['key'=>'default_room_'.$id]);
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
                    $booking=require_booking_hotel($id);
                    $existing=count(booking_guests($id));
                    if(!$booking||$existing>=10||($booking['guest_count']!==null&&$existing>=(int)$booking['guest_count']))throw new RuntimeException(t('输入内容过长或格式错误。'));
                    desk_check_capacity($booking,max($existing+1,(int)$booking['guest_count']),(int)$booking['hotel_id']);
                    save_roster_guest($id,roster_guest([]));
                    integration_emit('registration.updated',$id);
                    $db->exec('COMMIT');
                }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                $message=t('记录已保存。');
            }elseif($action==='edit'){
                $id=(int)($_POST['id']??0);
                [$arrival,$departure]=dates($_POST);$room=input($_POST,'room',100);$remarks=input($_POST,'remarks',2000);
                $guestCount=guest_count($_POST);$view='edit';$_GET['id']=$id;
                $db->exec('BEGIN IMMEDIATE');
                $copies=[];
                try{
                    $source=require_booking_hotel($id);
                    $originalGuests=booking_guests($id);
                    $valid=[];foreach($originalGuests as $guest){$data=$_POST['guests'][$guest['id']]??null;if(!is_array($data))throw new RuntimeException(t('请填写所有必填项。'));$valid[$guest['id']]=roster_guest($data);}
                    if(count($valid)>$guestCount)throw new RuntimeException(t('输入内容过长或格式错误。'));
                    $target=(int)($_POST['target_hotel']??$source['hotel_id']);
                    desk_check_capacity($source,$guestCount,$target);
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
                    query("UPDATE bookings SET arrival=:arrival,departure=:departure,room=:room,remarks=:remarks,guest_count=:count,actual_arrival='',actual_departure='' WHERE id=:id",compact('arrival','departure','room','remarks','id')+['count'=>$guestCount]);foreach($valid as $guestId=>$data)save_roster_guest($id,$data,$guestId);
                    $savedBooking=rows('SELECT * FROM bookings WHERE id=:id',compact('id'))[0];
                    $changed=$source!==$savedBooking||$originalGuests!==booking_guests($id);
                    if($changed)integration_emit('registration.updated',$id);
                    $db->exec('COMMIT');
                }catch(Throwable $err){
                    $db->exec('ROLLBACK');
                    foreach($copies as $to=>$from)if(is_file($to))unlink($to);
                    throw $err;
                }
                foreach($copies as $from)unlink($from);
                $_SESSION['admin_hotel_id']=$target;
                $_GET['hotel_id']=$target;
                $message=t('记录已保存。');
            }elseif(in_array($action,['delete','restore','purge'],true)){
                $id=(int)($_POST['id']??0);
                if($action==='delete'||$action==='restore'){
                    $db->exec('BEGIN IMMEDIATE');
                    try{
                        $booking=require_booking_hotel($id);
                        if($action==='restore')desk_check_capacity($booking,(int)$booking['guest_count'],(int)$booking['hotel_id']);
                        if($action==='delete')query('UPDATE bookings SET deleted_at=:now WHERE id=:id AND deleted_at IS NULL',['now'=>date('c'),'id'=>$id]);
                        else query('UPDATE bookings SET deleted_at=NULL WHERE id=:id AND deleted_at IS NOT NULL',['id'=>$id]);
                        if($db->changes())integration_emit($action==='delete'?'registration.deleted':'registration.restored',$id);
                        $db->exec('COMMIT');
                    }catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                }
                else{
                    $db->exec('BEGIN IMMEDIATE');
                    try{require_booking_hotel($id);$files=rows('SELECT f.stored_name,b.hotel_id FROM files f JOIN guests g ON g.id=f.guest_id JOIN bookings b ON b.id=g.booking_id WHERE b.id=:id AND b.deleted_at IS NOT NULL',['id'=>$id]);query('DELETE FROM bookings WHERE id=:id AND deleted_at IS NOT NULL',['id'=>$id]);$db->exec('COMMIT');}catch(Throwable $err){$db->exec('ROLLBACK');throw $err;}
                    foreach($files as $file){$path=hotel_file_dir((int)$file['hotel_id']).'/'.$file['stored_name'];if(preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.(jpg|png|webp|pdf)$/',$file['stored_name'])&&is_file($path))unlink($path);}
                }
                $message=t('操作完成。');
            }elseif($action==='restore_backup'){
                backup_preview_upload($_FILES['backup']??[]);
            }
            if(is_string($action)){
                $auditHotel=$auditBooking['hotel_id']??null;
                if(in_array($action,['activate_hotel','deactivate_hotel','delete_hotel','save_hotel'],true))$auditHotel=$id;
                elseif($action==='add_hotel')$auditHotel=$newHotelId;
                desk_log($action,$auditHotel,$auditBooking['id']??null,$error?'error':'ok');
            }
        }
    }catch(Throwable $err){$error=true;$message=$err instanceof RuntimeException?$err->getMessage():t('保存失败，请稍后重试。');error_log('Hotel admin: '.get_class($err));}
}
$authorized=admin();
if($authorized && !empty($_SESSION['update_success'])){$message=t('更新完成。').' v'.$_SESSION['update_success'];unset($_SESSION['update_success']);}
if($authorized){
    run_auto_backup();
}
if($authorized && isset($_GET['auto_download'])){
    $name=input($_GET,'auto_download',100);
    $allowed=array_column(auto_backup_list(),'name');
    if(!in_array($name,$allowed,true)){http_response_code(404);exit;}
    desk_log('download_backup');header('Content-Type: application/zip');header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');header('Content-Disposition: attachment; filename="'.$name.'"');readfile(PRIVATE_DIR.'/backups/'.$name);exit;
}
if($authorized && isset($_GET['download_backup'])){
    try{$zip=make_backup();desk_log('download_backup');header('Content-Type: application/zip');header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');header('Content-Disposition: attachment; filename="hotel-backup-'.date('Ymd-His').'.zip"');readfile($zip);unlink($zip);exit;}catch(Throwable $err){$error=true;$message=$err instanceof RuntimeException?$err->getMessage():t('保存失败，请稍后重试。');error_log('Backup failed: '.get_class($err));}
}
$deleted=$view==='deleted';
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
$listView=in_array($view,['records','deleted'],true);
$scope=$authorized?desk_recall($selectedHotelId):null;
$expiredScope=$listView&&isset($_GET['desk_scope'])&&($scope['view']??null)!==$view;
$criteria=$listView&&!$expiredScope?($scope??$_GET):[];
unset($_GET['q']);
$search=is_string($criteria['q']??null)?mb_substr(trim($criteria['q']),0,150):'';
$sort=($criteria['sort']??'latest')==='arrival'?'arrival':'latest';
$order=$sort==='arrival'?'b.stay_in ASC, b.id DESC':'b.id DESC';
$where='b.deleted_at IS '.($deleted?'NOT ':'').'NULL AND b.hotel_id=:hotel';$params=['hotel'=>$selectedHotelId];

if($search!==''){$where.=" AND (b.reference LIKE :q ESCAPE '\' OR EXISTS(SELECT 1 FROM guests g WHERE g.booking_id=b.id AND (g.name LIKE :q ESCAPE '\' OR g.passport LIKE :q ESCAPE '\' OR g.contact LIKE :q ESCAPE '\')))";$params['q']='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';}
$mode=is_string($criteria['mode']??null)&&isset(desk_modes()[$criteria['mode']])?$criteria['mode']:'arrival';
$date=is_string($criteria['date']??'')?($criteria['date']??''):null;
$end=is_string($criteria['end']??'')?($criteria['end']??''):null;

$flag=is_string($criteria['flag']??null)&&isset(desk_flags()[$criteria['flag']])?$criteria['flag']:'';
if($flag!=='')$where.=' AND '.desk_flag_sql($flag,$deleted);
$dateClause=desk_date_filter($date,$end,$mode,$params);
$where.=$dateClause??' AND 0';
$filters=['flag'=>$flag,'view'=>$view,'q'=>$search,'hotel_id'=>$selectedHotelId,'date'=>$date,'end'=>$end,'sort'=>$sort,'mode'=>$mode];
$csv=$authorized && $listView && isset($_GET['export']);
if($authorized&&$expiredScope){
    http_response_code(409);$where.=' AND 0';$error=true;
    $message=desk_text('筛选条件已失效，请重新搜索。','絞り込み条件が無効です。再検索してください。','Filters expired. Please search again.');
}elseif($dateClause===null){
    $message=desk_text('请检查日期范围。','日付範囲を確認してください。','Check the date range.');$error=true;
    if($csv){http_response_code(422);desk_log('records_csv',$selectedHotelId,null,'rejected');}
}elseif($csv){
    try{
        $records=rows('SELECT b.reference,b.stay_in,b.stay_out,b.guest_count,b.room,g.name,g.nationality,g.address,g.contact,g.sex,g.age,g.passport,b.remarks FROM '.roster_bookings_sql().' b JOIN guests g ON g.booking_id=b.id WHERE '.$where.' ORDER BY '.$order.', g.id ASC',$params);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hotel-records-'.date('Ymd').'.csv"');
        echo "\xEF\xBB\xBF";$out=fopen('php://output','w');
        $headers=['登记编号','到达时间','离开时间','入住人数','房间号','姓名','国籍','地址','联系方式','性别','年龄','护照号码','备注'];
        if(fputcsv($out,array_map('t',$headers),',','"','')===false)throw new RuntimeException();
        foreach($records as $record){
            $record['nationality']=nationality_label($record['nationality']);
            $record=array_map(static function($v){$text=(string)$v;return preg_match('/^[\s]*[=+@-]/u',$text)?"'".$text:$text;},array_values($record));
            if(fputcsv($out,$record,',','"','')===false)throw new RuntimeException();
        }
        fclose($out);desk_log('records_csv',$selectedHotelId);exit;
    }catch(Throwable){
        desk_log('records_csv',$selectedHotelId,null,'error');
        if(headers_sent())exit;
        http_response_code(500);$message=t('保存失败，请稍后重试。');$error=true;
    }
}
if($authorized&&$listView&&!$error){
    $_GET['desk_scope']=$scopeKey=desk_remember($filters);
    if($action==='filter_records'){
        header('Location: '.desk_list_url($view,$selectedHotelId,$scopeKey,1),true,303);exit;
    }
}elseif($authorized&&$listView){$scopeKey='';}
head('后台管理',true);
notice($message,$error);
if(!$authorized): ?>
<section class="card login"><h2><?= e(t($hasAdmin?'管理员登录':'首次设置')) ?></h2>
<?php if(!$hasAdmin): ?><p class="help"><?= e(t('请设置管理员用户名和密码。密码至少6位，仅限数字和英文字母。')) ?></p><?php endif; ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $hasAdmin?'login':'setup' ?>"><div class="grid">

<?php field('账号','username','','text',true); field('密码','password','','password',true); if(!$hasAdmin)field('确认密码','confirm','','password',true); ?>
</div><div class="actions"><button type="submit"><?= e(t($hasAdmin?'登录':'创建管理员')) ?></button><?php if($hasHotels): ?><a href="index.php"><?= e(t('入住登记')) ?></a><?php endif; ?></div></form></section>
<?php else: ?>
<?php admin_nav($view); ?>
<?php if(!empty($_SESSION['audit_failed'])){notice(desk_text('有操作未能写入日志。','操作履歴を保存できませんでした。','An audit entry could not be saved.'),true);unset($_SESSION['audit_failed']);} ?>
<?php if($view==='audit'):desk_audit();elseif($view==='hotels'): ?>
<section class="card"><h2><?= e(t('酒店管理')) ?></h2><p class="help"><?= e(t('可使用同一管理员账号管理多家酒店。每家酒店有独立登记链接、资料和照片目录。')) ?></p><?php if(!$hasHotels): ?><p class="notice"><?= e(t('尚未添加酒店。请先添加第一家酒店；它将使用原登记链接。')) ?></p><?php endif; ?>
<?php
$hotelList=hotels();$defaultHotelId=default_hotel_id();
$draft=$error?($addDraft??[]):[];
$usedLinks=array_values(array_unique(array_merge(array_column($hotelList,'slug'),array_column($hotelList,'folder_key'))));
$linkBase=hotel_url(['id'=>$defaultHotelId===0?0:-1,'slug'=>'']);
?>
<details id="hotel-add" class="hotel-fold"<?= $draft?' open':'' ?>><summary><?= e(t('添加酒店')) ?></summary><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add_hotel">
<p class="help" id="copy-hotel-note" hidden><strong></strong> · <?= desk_text('已复制地址、电话和地图，请核对后再添加。','住所・電話・地図をコピーしました。追加前にご確認ください。','Address, phone and map copied. Check them before adding the hotel.') ?></p>
<div class="grid">
  <label class="field"><span><?= e(t('酒店名称')) ?> <b>*</b></span>
    <input name="name" required maxlength="100" value="<?= e($draft['name']??'') ?>">
  </label>
  <label class="field"><span><?= e(t('链接名称')) ?> <b>*</b></span>
    <input id="new-slug" name="slug" required maxlength="60" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="kuramae" autocapitalize="none" spellcheck="false" autocomplete="off" value="<?= e($draft['slug']??'') ?>" aria-describedby="slug-rule slug-error">
    <small class="help" id="slug-rule"><?= desk_text('用小写字母、数字和短横线，创建后不可修改。','半角英小文字・数字・ハイフンを使用。作成後は変更できません。','Use lowercase letters, digits and hyphens. Cannot be changed later.') ?></small>
    <small id="slug-error" role="alert"></small>
  </label>
  <div class="help full hotel-preview"><?= e(t('固定登记链接')) ?> · <output for="new-slug" data-base="<?= e($linkBase) ?>"><?= e($linkBase.($defaultHotelId===0?'':'…')) ?></output></div>
  <?php field('酒店地址','address',$draft['address']??''); ?>
  <label class="field"><span><?= e(t('酒店电话')) ?></span><input type="tel" name="phone" maxlength="100" value="<?= e($draft['phone']??'') ?>"></label>
  <?php desk_default_room_field(null,$draft['default_room']??''); ?>
  <label class="field"><span><?= e(t('Google地图链接')) ?></span><input type="url" name="map_url" maxlength="2048" value="<?= e($draft['map_url']??'') ?>"></label>
  <label class="field full"><span><?= e(t('地图嵌入代码')) ?></span><textarea name="map_embed" maxlength="8000"><?= e($draft['map_embed']??'') ?></textarea></label>
</div>
<div class="actions"><button type="submit"><?= e(t('添加酒店')) ?></button>
<button type="button" class="secondary" id="clear-hotel" hidden><?= desk_text('清空表单','入力をクリア','Clear form') ?></button></div></form></details></section>
<?php foreach($hotelList as $hotel): $hotelId=(int)$hotel['id'];$bookingCount=(int)rows('SELECT COUNT(*) AS total FROM bookings WHERE hotel_id=:id',['id'=>$hotelId])[0]['total'];$isDefault=$hotelId===$defaultHotelId;$isActive=(int)$hotel['active']===1; ?>
<details class="card hotel-card hotel-fold" id="hotel-<?= $hotelId ?>"<?= $error && $action==='save_hotel' && ($id??0)===$hotelId?' open':'' ?>>
<summary>
  <span class="hotel-title"><?= e($hotel['name']) ?><small class="help">#<?= $hotelId ?> · <?= e(t('登记记录')) ?> <?= $bookingCount ?></small></span>
  <span class="status-pill <?= $isActive?'active':'inactive' ?>"><?= e(t($isActive?'营业中':'已停用')) ?></span>
</summary>
<div class="actions">
<?php if($isActive): ?><a class="button" target="_blank" rel="noopener" href="<?= e(hotel_url($hotel)) ?>"><?= e(t('打开入住登记页面')) ?></a><button class="secondary" type="button" data-copy-link="<?= e(hotel_url($hotel)) ?>"><?= e(t('复制链接')) ?></button><?php else: ?><span class="help"><?= e(t('登记链接已暂停')) ?></span><?php endif; ?>
<button type="button" class="secondary" data-copy-hotel hidden><?= desk_text('复制添加','コピーして追加','Duplicate') ?></button>
<a class="button secondary" href="admin.php?view=records&amp;hotel_id=<?= $hotelId ?>"><?= e(t('查看登记记录')) ?>（<?= $bookingCount ?>）</a>
</div><p class="help"><?= e(t('固定登记链接')) ?>：<code><?= e(hotel_url($hotel)) ?></code></p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_hotel"><input type="hidden" name="id" value="<?= $hotelId ?>"><div class="grid"><?php field('酒店名称','name',$hotel['name']); ?><label class="field"><span><?= e(t('链接名称')) ?></span><input value="<?= e($isDefault?t('原链接'):$hotel['slug']) ?>" readonly><small class="help"><?= e(t($isDefault?'此酒店继续使用原登记链接。':'创建后不可修改，避免旧登记链接失效。')) ?></small></label><?php field('酒店地址','address',$hotel['address']);field('酒店电话','phone',$hotel['phone']);desk_default_room_field($hotelId); ?><label class="field"><span><?= e(t('Google地图链接')) ?></span><input type="url" name="map_url" value="<?= e($hotel['map_url']) ?>"></label><label class="field full"><span><?= e(t('地图嵌入代码')) ?></span><textarea name="map_embed"><?= e($hotel['map_embed']) ?></textarea></label></div><div class="actions"><button class="secondary"><?= e(t('保存')) ?></button></div></form>
<div class="actions hotel-maintenance">
<form class="inline" method="post" data-confirm="<?= e(t($isActive?'停用后该登记链接将无法提交新登记，记录和照片保留。':'重新开放此酒店的登记链接？')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $isActive?'deactivate_hotel':'activate_hotel' ?>"><input type="hidden" name="id" value="<?= $hotelId ?>"><button class="secondary"><?= e(t($isActive?'停用酒店':'重新启用')) ?></button></form>
<?php $hasLinks=$bookingCount===0&&desk_has_invitations($hotelId);if($bookingCount===0&&!$hasLinks): ?><form class="inline" method="post" data-confirm="<?= e(t('删除后无法恢复。仅无登记记录的酒店可以删除。确认删除？')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="delete_hotel"><input type="hidden" name="id" value="<?= $hotelId ?>"><button class="danger"><?= e(t('删除酒店')) ?></button></form><?php endif; ?>
</div>
<?php if($bookingCount>0): ?><p class="help"><?= e(t('此酒店已有登记记录，不能删除；请停用以保留历史记录。')) ?></p><?php elseif($hasLinks): ?><p class="help"><?= e(desk_invitation_history()) ?></p><?php endif; ?>
</details>
<?php endforeach; ?>
<script>
(() => {
    const panel = document.getElementById('hotel-add');
    const form = panel.querySelector('form');
    const note = document.getElementById('copy-hotel-note');
    const clear = document.getElementById('clear-hotel');
    const fields = [...form.querySelectorAll('input:not([type=hidden]),textarea')];
    const slug = form.elements.namedItem('slug');
    const output = form.querySelector('output');
    const used = new Set(<?= json_encode($usedLinks,JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE) ?>);
    function preview() {
        const message = slug.validity.patternMismatch ? <?= json_encode(desk_text('格式不正确，请参考 kuramae-1。','形式を確認してください（例：kuramae-1）。','Use a format like kuramae-1.')) ?>
            : used.has(slug.value) ? <?= json_encode(desk_slug_taken()) ?> : '';
        slug.setCustomValidity(message);
        document.getElementById('slug-error').textContent = message;
        const base = output.dataset.base;
        output.textContent = base.endsWith('?hotel=') ? base + (message || !slug.value ? '…' : slug.value) : base;
    }
    slug.addEventListener('input', preview);
    preview();
    function resetDraft() {
        if (fields.some(field => field.value) && !confirm(<?= json_encode(desk_text('要放弃正在填写的新酒店资料吗？','入力中の新しいホテルの情報を破棄しますか？','Discard the new hotel details you entered?')) ?>)) return false;
        for (const field of fields) field.value = '';
        note.hidden = true;
        preview();
        return true;
    }
    clear.hidden = false;
    clear.addEventListener('click', () => {
        if (resetDraft()) form.elements.namedItem('name').focus();
    });
    document.querySelectorAll('[data-copy-hotel]').forEach(button => {
        button.hidden = false;
        button.addEventListener('click', () => {
            if (!resetDraft()) return;
            const source = button.closest('.hotel-card').querySelector('[value="save_hotel"]').form.elements;
            for (const key of ['address','phone','map_url','map_embed']) {
                form.elements.namedItem(key).value = source.namedItem(key).defaultValue;
            }
            note.querySelector('strong').textContent = source.namedItem('name').defaultValue;
            note.hidden = false;
            panel.open = true;
            form.elements.namedItem('name').focus({preventScroll:true});
            panel.scrollIntoView({block:'start'});
        });
    });
})();
</script>
<script>document.querySelectorAll('[data-copy-link]').forEach(button=>button.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(button.dataset.copyLink);const old=button.textContent;button.textContent=<?= json_encode(t('已复制'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;setTimeout(()=>button.textContent=old,1600);}catch(error){window.prompt(<?= json_encode(t('复制链接'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,button.dataset.copyLink);}}));</script>
<?php elseif($view==='settings'):desk_settings(); ?>
<section class="card"><h2><?= e(t('系统名称')) ?></h2><p class="help"><?= e(t('后台页眉显示名称；不影响客人看到的酒店名称。')) ?></p><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_system_name"><div class="grid"><label class="field"><span><?= e(t('系统名称')) ?></span><input type="text" name="system_name" value="<?= e(setting('system_name')) ?>" maxlength="100"></label></div><div class="actions"><button class="secondary"><?= e(t('保存')) ?></button></div></form></section>
<form class="settings-logout" method="post" action="admin.php"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="secondary"><?= e(t('退出登录')) ?></button></form>
<?php elseif($view==='integration'): ?>
<?php if(in_array($_SERVER['HTTPS']??'',['on','1'],true)): ?>
<div id="module-hostex"><?php registration_module('hostex'); hostex_panel(); ?></div>
<div id="module-relay"><?php relay_panel(); ?></div>
<?php if(integration_enabled('api') && ($credentials=rows('SELECT id,created_at FROM integration_tokens WHERE revoked_at IS NULL ORDER BY id'))): ?>
<section class="card"><h2><?= e(desk_text('现有邀请凭据','既存の招待用認証情報','Existing invitation credentials')) ?></h2>
<?php foreach($credentials as $credential): ?>
<form method="post" class="actions"><?= csrf_field() ?>
<input type="hidden" name="action" value="revoke_invitation_credential">
<input type="hidden" name="credential_id" value="<?= (int)$credential['id'] ?>">
<label><input type="checkbox" name="confirm" value="1" required> <?= e(desk_text('确认永久撤销','永久に無効にすることを確認','Confirm permanent revocation of')) ?> #<?= (int)$credential['id'] ?> · <?= e($credential['created_at']) ?></label>
<button class="danger"><?= e(desk_text('撤销','無効にする','Revoke')) ?></button></form>
<?php endforeach; ?></section>
<?php endif; ?>
<?php else: ?><p class="help"><?= e(desk_text('请通过 HTTPS 使用模拟登记和 Hostex 对接。','テスト登録と Hostex 連携には HTTPS が必要です。','Use HTTPS for test registrations and Hostex.')) ?></p><?php endif; ?>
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
<section class="card"><h2><?= e(t('自动备份')) ?></h2><p class="help"><?= e(t('按日本时间，每个周期最多备份一次；后台访问或定时任务会执行到期备份。')) ?></p><p class="help"><?= e(t('无人访问时，后台的备份设置不会自行运行；请在 Sakura 设置定时任务，每天调用 maintenance.php。')) ?></p><p class="help"><?= e(t('自动备份按份数保留，不按容量限制；护照文件较多时请留意服务器空间。')) ?></p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="backup_settings"><div class="grid">
<label class="field"><span><?= e(t('自动备份')) ?></span><select name="schedule"><?php foreach(['off'=>'不自动备份','daily'=>'每天','weekly'=>'每周','monthly'=>'每月'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= auto_backup_schedule()===$value?'selected':'' ?>><?= e(t($label)) ?></option><?php endforeach; ?></select></label>
<label class="field"><span><?= e(t('保留份数')) ?></span><input name="retention" type="number" min="1" max="60" value="<?= auto_backup_retention() ?>" required></label></div><div class="actions"><button><?= e(t('保存')) ?></button></div></form>
<p class="help"><?= e(t('最近自动备份')) ?>：<?= e(setting('auto_backup_last_time')?:t('尚未自动备份')) ?></p>
</section>
<p class="help"><?= e(desk_text('选择新版 ZIP 备份或旧版 HBK。预检不会写入登记；核对后再决定是否确认使用此备份覆盖当前资料。',
    'ZIPバックアップを選択してください。旧 HBK も使用できます。事前確認ではデータを変更しません。復元時は「現在のデータを上書きしますか」を確認してください。',
    'Choose a ZIP backup or a legacy HBK. Preview does not change records. Only confirm “Overwrite the current data” after checking the contents.')) ?></p>
<div data-panel="backup"><?php backup_panel(); ?></div>
<?php elseif($view==='edit'):
$booking=rows('SELECT * FROM '.roster_bookings_sql().' WHERE id=:id AND hotel_id=:hotel',['id'=>(int)($_GET['id']??0),'hotel'=>$selectedHotelId])[0]??null;
[$backUrl,$backLabel]=desk_back_link($selectedHotelId,(int)($_GET['id']??0),$scope); ?>
<p><a class="desk-back" href="<?= e($backUrl) ?>"><?= e($backLabel) ?></a></p>
<?php if(!$booking)notice(desk_text('当前酒店未找到这条登记。','この施設に該当する登録がありません。','Registration not found for this hotel.'),true);
if($booking): $editGuests=booking_guests((int)$booking['id']);$guestLabels=[];foreach($editGuests as $i=>$guest)$guestLabels[(int)$guest['id']]=roster_guest_label($guest,$i); ?>
<?php if(desk_pending_guests($booking,$editGuests)): ?><p class="desk-warning" role="status"><?= e(desk_issue_label('headcount')) ?></p><?php endif; ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><section class="card"><h2><?= e(t('编辑')) ?> · <?= e($booking['reference']) ?></h2><div class="grid"><label class="field"><?= e(t('选择酒店')) ?><select name="target_hotel" <?= !empty($booking['invitation_id'])?'disabled':'' ?>><?php foreach(hotels() as $choice): ?><option value="<?= (int)$choice['id'] ?>" <?= $booking['hotel_id']===$choice['id']?'selected':'' ?>><?= e($choice['name']) ?></option><?php endforeach; ?></select></label><input type="hidden" name="hotel_id" value="<?= (int)$booking['hotel_id'] ?>"><?php field('到达时间','arrival',$booking['stay_in'],'datetime-local',true);field('离开时间','departure',$booking['stay_out'],'datetime-local',true);count_field($booking['guest_count']);field('房间号','room',$booking['room']); ?><label class="field full"><span><?= e(t('备注')) ?></span><textarea name="remarks" maxlength="2000"><?= e($booking['remarks']) ?></textarea></label></div></section>
<?php foreach($editGuests as $guest): $prefix='guests['.$guest['id'].']'; ?><section class="card"><h2><?= e($guestLabels[$guest['id']]) ?></h2><div class="grid"><?php roster_mode_field($prefix.'[passport_mode]',$guest['passport_mode']);foreach(['name'=>'姓名','nationality'=>'国籍','address'=>'地址','contact'=>'联系方式','passport'=>'护照号码','age'=>'年龄'] as $key=>$label)field($label,$prefix.'['.$key.']',(string)($guest[$key]??''),$key==='age'?'number':'text');roster_place_field('前一晚住宿地',$prefix.'[previous_place]',$guest['previous_place']);roster_place_field('下一目的地',$prefix.'[next_place]',$guest['next_place']); ?><label class="field"><span><?= e(t('性别')) ?></span><select name="<?= e($prefix) ?>[sex]"><?php foreach([''=>'请选择','male'=>'男','female'=>'女','other'=>'其他'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= $v===$guest['sex']?'selected':'' ?>><?= e(t($label)) ?></option><?php endforeach; ?></select></label></div></section><?php endforeach; ?><div class="actions"><button><?= e(t('保存')) ?></button><a class="button secondary" href="<?= e($backUrl) ?>"><?= e(t('取消')) ?></a></div></form>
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
$count=(int)(rows('SELECT COUNT(*) AS total FROM '.roster_bookings_sql().' b WHERE '.$where,$params)[0]['total']??0);$pages=max(1,(int)ceil($count/10));$page=min($pages,max(1,(int)($_GET['page']??1)));$records=rows('SELECT b.* FROM '.roster_bookings_sql().' b WHERE '.$where.' ORDER BY '.$order.' LIMIT :limit OFFSET :offset',array_merge($params,['limit'=>10,'offset'=>($page-1)*10])); ?>
<?php desk_filters($filters,$count,$selectedHotel['name']);$groupIssues=desk_group_issues($records,$selectedHotelId); ?>
<?php if($view==='records'&&function_exists('party_drafts'))party_drafts((int)$selectedHotelId); ?>

<?php if(!$records): ?><div class="card empty"><?= e(t('没有符合条件的记录。')) ?></div><?php endif; ?>
<?php foreach($records as $booking):$guests=booking_guests((int)$booking['id']);$link=integration_invitation($booking,true);$pendingGuests=desk_pending_guests($booking,$guests); ?>
<article class="card record" id="desk-<?= (int)$booking['id'] ?>"><div class="summary"><div><div class="reference"><?= e($booking['reference']) ?></div><h2><?= e(implode(' · ',array_column($guests,'name'))) ?></h2><div class="meta"><?= e(str_replace('T',' ',$booking['stay_in'])) ?> → <?= e(str_replace('T',' ',$booking['stay_out'])) ?><?= $booking['room']!==''?' · '.e(t('房间号')).' '.e($booking['room']):'' ?></div></div><div class="actions"><a class="button secondary" href="?view=edit&amp;hotel_id=<?= $selectedHotelId ?>&amp;id=<?= (int)$booking['id'] ?>&amp;desk_scope=<?= $scopeKey ?>&amp;page=<?= $page ?>"><?= e(t('编辑')) ?></a><?php foreach($deleted?['restore'=>'恢复','purge'=>'彻底删除']:['delete'=>'删除'] as $act=>$label): ?><form class="inline" method="post" <?= $act==='restore'?'':'data-confirm="'.e(t($act==='purge'?'确认彻底删除记录和文件？无法恢复。':'确认删除？可以在已删除记录中恢复。')).'"' ?>><?= csrf_field() ?><input type="hidden" name="hotel_id" value="<?= $selectedHotelId ?>"><input type="hidden" name="action" value="<?= e($act) ?>"><input type="hidden" name="id" value="<?= (int)$booking['id'] ?>"><button class="<?= $act==='restore'?'secondary':'danger' ?>"><?= e(t($label)) ?></button></form><?php endforeach; ?></div></div>
<p class="meta"><?= e(t('入住人数')) ?>：<?= $booking['guest_count'] === null ? e(t('未填写')) : (int)$booking['guest_count'].' '.e(t('人')) ?>
<?php if($link&&(!$pendingGuests||$link['registered']<$link['expected'])): ?> · <?= desk_text('已登记','登録済み','Registered') ?> <?= $link['registered'] ?>/<?= $link['expected'] ?><?php endif; ?></p>
<?php $issues=$groupIssues[$booking['invitation_id']]??[];
if($pendingGuests)$issues[]='headcount';
if(trim($booking['room'])==='')$issues[]='room';
foreach($issues as $issue): ?><p class="desk-warning"><?= e(desk_issue_label($issue)) ?></p><?php endforeach; ?>
<?php if(function_exists('party_admin_card'))party_admin_card($booking); ?>
<details><summary><?= e(rt('住宿者名簿')) ?></summary>
<?php if($link&&$link['order_id']!==''): ?><p class="meta"><?= desk_text('订单号','予約番号','Order reference') ?> · <?= e($link['order_id']) ?></p><?php endif; ?>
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
<?php endforeach; ?><nav class="pagination"><?php foreach([-1=>'上一页',1=>'下一页'] as $delta=>$label):if($page+$delta>=1&&$page+$delta<=$pages): ?><a class="button secondary" href="<?= e(desk_list_url($view,$selectedHotelId,$scopeKey,$page+$delta)) ?>"><?= e(t($label)) ?></a><?php endif;endforeach; ?><span class="help"><?= $page ?> / <?= $pages ?></span></nav>
<?php endif; endif; ?>
<script>document.querySelectorAll('form[data-confirm]').forEach(form=>form.addEventListener('submit',event=>{if(!confirm(form.dataset.confirm))event.preventDefault();}));</script>
<?php if($authorized): ?>
<dialog id="imagePreview" class="image-dialog" aria-labelledby="previewCaption">
    <form method="dialog"><button type="submit" class="secondary" aria-label="<?= e(t('关闭')) ?>"><?= e(t('关闭')) ?> ×</button></form>
    <img id="previewImage" alt="">
    <p id="previewCaption" class="preview-name"></p>
</dialog>
<?php if($listView&&!empty($scopeKey)): ?><span hidden id="desk-position" data-key="<?= e($scopeKey).'-'.(int)$page ?>"></span><?php endif; ?>
<script src="assets/admin-preview.js?v=<?= e(APP_VERSION) ?>"></script>
<?php endif; ?>
<?php foot(!$authorized,false,false); ?>