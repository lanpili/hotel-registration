<?php
const MAX_NEW_FILES = 100;
const MAX_UPLOAD_BYTES = 200 * 1024 * 1024;
function ini_bytes(string $value): int {
    $value=trim($value);$number=(float)$value;
    return (int)($number * (match(strtolower(substr($value,-1))){'g'=>1024**3,'m'=>1024**2,'k'=>1024,default=>1}));
}
function upload_limits(): array {
    $post=ini_bytes(ini_get('post_max_size')?:'0');$upload=ini_bytes(ini_get('upload_max_filesize')?:'0');
    return ['count'=>min(MAX_NEW_FILES,max(1,(int)ini_get('max_file_uploads'))),'total'=>min(MAX_UPLOAD_BYTES,$post>0?max(1,$post-1024*1024):MAX_UPLOAD_BYTES),'image'=>min(2*1024*1024,$upload>0?$upload:2*1024*1024),'pdf'=>min(10*1024*1024,$upload>0?$upload:10*1024*1024)];
}
function check_upload_request(): void {
    $post=ini_bytes(ini_get('post_max_size')?:'0');
    if($post>0 && (int)($_SERVER['CONTENT_LENGTH']??0)>$post)throw new RuntimeException(t('上传总大小超过服务器限制，请减少文件后重试。'));
}
function upload_messages(): array {
    return ['file'=>t('图片最大2MB，PDF最大10MB。'),'processing'=>t('正在处理图片…'),'ready'=>t('文件已准备好。'),'failed'=>t('图片处理失败，请换成JPG、PNG或WEBP。'),'remove'=>t('移除'),'compressed'=>t('已压缩'),'unsupported'=>t('仅支持JPG、PNG、WEBP或PDF。'),'pending'=>t('请重新选择失败文件，或确认移除后再提交。'),'confirmRemove'=>t('确认不上传此文件？'),'summary'=>t('已选择 {count} 份，总大小 {size}；上限 {maxCount} 份／{maxSize}。'),'limit'=>t('文件数量或总大小超过上限，请减少文件。')];
}
function validated_uploads(int $index=0,bool $checkCount=true): array {
    $names=$_FILES['documents']['name'][$index]??[];
    if(!is_array($names))throw new RuntimeException(t('上传失败，请重新选择文件。'));
    $out=[];$total=0;$limits=upload_limits();
    foreach($names as $slot=>$name){
        $error=$_FILES['documents']['error'][$index][$slot]??UPLOAD_ERR_NO_FILE;
        if($error===UPLOAD_ERR_NO_FILE)continue;
        $tmp=$_FILES['documents']['tmp_name'][$index][$slot]??'';
        if($error!==UPLOAD_ERR_OK||!is_uploaded_file($tmp))throw new RuntimeException(t('上传失败，请重新选择文件。'));
        $size=filesize($tmp);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
        if(!$size||$size>10*1024*1024||!isset($extensions[$mime])||($mime!=='application/pdf'&&!getimagesize($tmp)))throw new RuntimeException(t('文件仅支持JPG、PNG、WEBP或PDF，单个最大10MB。'));
        if($mime!=='application/pdf'&&$size>2*1024*1024)throw new RuntimeException(t('图片最大2MB，PDF最大10MB。'));
        if($size>($mime==='application/pdf'?$limits['pdf']:$limits['image']))throw new RuntimeException(t('上传总大小超过服务器限制，请减少文件后重试。'));
        $total+=$size;
        $out[]=['tmp'=>$tmp,'mime'=>$mime,'size'=>$size,'name'=>mb_substr(basename((string)$name),0,200),'ext'=>$extensions[$mime]];
        if(count($out)>$limits['count']||$total>$limits['total'])throw new RuntimeException(t('上传总大小超过服务器限制，请减少文件后重试。'));
    }
    if($checkCount && isset($_POST['upload_count']) && (!is_string($_POST['upload_count']) || !ctype_digit($_POST['upload_count']) || (int)$_POST['upload_count']!==count($out)))throw new RuntimeException(t('上传失败，请重新选择文件。'));
    return $out;
}
// The DB transaction owns the newly moved paths until commit. Never reuse an old name.
function move_registration_file(array $file,int $hotelId,array &$saved): array {
    if(!$hotelId)throw new RuntimeException(t('上传失败，请重新选择文件。'));
    $dir=hotel_file_dir($hotelId);
    if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException(t('上传失败，请重新选择文件。'));
    do{$stored=date('Ymd-His').'-'.bin2hex(random_bytes(16)).'.'.$file['ext'];$target=$dir.'/'.$stored;}while(file_exists($target));
    if(!move_uploaded_file($file['tmp'],$target))throw new RuntimeException(t('上传失败，请重新选择文件。'));
    $saved[]=$target;
    return ['stored'=>$stored,'name'=>$file['name'],'mime'=>$file['mime'],'size'=>$file['size']];
}
function store_uploads(array $uploads,int $guestId,array &$saved,?int $hotelId=null): void {
    foreach($uploads as $file){
        $data=move_registration_file($file,(int)$hotelId,$saved);
        query('INSERT INTO files(guest_id,stored_name,original_name,mime,size) VALUES(:guest,:stored,:name,:mime,:size)',
            ['guest'=>$guestId]+$data);
    }
}
