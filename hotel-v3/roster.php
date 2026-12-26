<?php
function rt(string $zh): string {
    global $lang;
    if(($local=guest_locale($zh))!==null)return $local;
    $map=[
      '住宿者名簿'=>['宿泊者名簿','Guest register'],
      '保健所检查版'=>['保健所確認用','Public health inspection'],
      '同行者'=>['同行者','Accompanying guest'],
      '由代表者一次填写所有住宿者资料。'=>['代表者が全員分をまとめて入力してください。','The representative can complete one form for everyone.'],
      '居住及护照情况'=>['居住地・旅券の区分','Residence and passport'],
      '日本籍或在日本有住址'=>['日本国籍または日本国内に住所あり','Japanese citizen or resident in Japan'],
      '外国籍且在日本没有住址'=>['外国籍で日本国内に住所なし','Foreign citizen without an address in Japan'],
      '前一晚住宿地'=>['前泊地','Previous overnight location'],
      '下一目的地'=>['行先地','Next destination'],
      '沿用代表者相同资料'=>['代表者と同じ情報をコピー','Copy shared details from representative'],
      '复制国籍、住址、联系方式和前后行程，不复制姓名。'=>['国籍・住所・連絡先・前泊地・行先地をコピーします。氏名はコピーしません。','Copies nationality, address, contact and travel locations, but not the name.'],
      '请上传该住客自己的护照副本。'=>['この宿泊者本人の旅券の写しをアップロードしてください。','Upload a passport copy for this guest.'],
      '即使上传护照，也请填写此人的姓名和国籍。'=>['旅券の写しをアップロードする場合も、本人の氏名と国籍を入力してください。','Enter this guest’s name and nationality even when uploading a passport copy.'],
      '国籍与居住及护照情况不一致，请检查这两项。'=>['国籍と居住地・旅券の区分が一致しません。この2項目をご確認ください。','Nationality does not match the residence/passport selection. Check both fields.'],
      '待确认'=>['要確認','Needs review'],
      '护照副本参照'=>['旅券写し参照','See passport copy'],
      '住宿者'=>['宿泊者','Guest'],
      '补录同行者'=>['同行者を追加','Add accompanying guest'],
      '文件归属'=>['ファイルの対象者','Document owner'],
      '重新关联文件'=>['ファイルの紐づけを変更','Reassign document'],
      '请选择有效的起止日期。'=>['有効な開始日・終了日を指定してください。','Choose valid start and end dates.'],
      '导出前请核对住宿日期，删除取消或未入住的登记。'=>['出力前に宿泊日を確認し、キャンセル・不泊の登録を削除してください。','Verify dates and remove cancelled or no-show registrations before export.'],
      '开始日期'=>['開始日','Start date'],
      '结束日期'=>['終了日','End date'],
      '打印'=>['印刷','Print'],
      '下载Excel'=>['Excelをダウンロード','Download Excel'],
      '尚有资料待确认。'=>['未確認の項目があります。','Some details still need review.'],
      '资料齐全'=>['記載項目確認済み','Required fields present'],
    ];
    return $lang==='zh'?$zh:($map[$zh][$lang==='ja'?0:1]??t($zh));
}
function roster_guest(array $data,bool $public=false,bool $representative=false,int $guestNumber=0): array {
    $mode=input($data,'passport_mode',12);
    if(!in_array($mode,['','domestic','copy'],true)||($public&&$mode===''))throw new RuntimeException(t('请填写所有必填项。'));
    $values=['passport_mode'=>$mode];
    foreach(['name'=>300,'nationality'=>100,'address'=>300,'contact'=>300,'passport'=>60,'previous_place'=>300,'next_place'=>300] as $key=>$limit)$values[$key]=input($data,$key,$limit);
    $values['nationality']=normalize_nationality($values['nationality']);
    $values['sex']=input($data,'sex',10);$age=input($data,'age',3);
    if(!in_array($values['sex'],['','male','female','other'],true)||($age!==''&&(!ctype_digit($age)||(int)$age>120)))throw new RuntimeException(t('输入内容过长或格式错误。'));
    $values['age']=$age===''?null:(int)$age;
    if($public){
        $required=['name','nationality','address','contact','sex','age','previous_place','next_place'];
        foreach($required as $key)if($values[$key]===''||$values[$key]===null)throw new RuntimeException(t('请填写所有必填项。'));
        if($mode==='copy'&&$values['nationality']==='Japan'){
            $person=$representative?t('代表者资料'):rt('同行者').' '.max(1,$guestNumber-1);
            throw new RuntimeException($person.'：'.rt('国籍与居住及护照情况不一致，请检查这两项。'));
        }
    }
    return $values;
}
function save_roster_guest(int $booking,array $data,?int $id=null): int {
    global $db;
    $set=implode(',',array_map(static fn($key)=>"$key=:$key",array_keys($data)));
    if($id!==null){
        query("UPDATE guests SET $set WHERE id=:id AND booking_id=:booking",array_merge($data,['id'=>$id,'booking'=>$booking]));
        return $id;
    }
    $columns=implode(',',array_keys($data));$params=':'.implode(',:',array_keys($data));
    query("INSERT INTO guests(booking_id,$columns) VALUES(:booking,$params)",array_merge($data,['booking'=>$booking]));
    return $db->lastInsertRowID();
}
// Keep legacy columns intact. A partial correction can reuse the other endpoint
// only if the resulting interval is valid. Never mix in a malformed pair.
function roster_period(array $row): array {
    $a=$row['actual_arrival'];$b=$row['actual_departure'];
    if($a!==''||$b!==''){
        $a=$a===''?$row['arrival']:$a;
        $b=$b===''?$row['departure']:$b;
        if(roster_valid_time($a)&&roster_valid_time($b)&&$a<$b)return [$a,$b];
    }
    return [$row['arrival'],$row['departure']];
}

function roster_valid_time(string $value): bool {
    if(!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/',$value))return false;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value);
    return $date&&$date->format('Y-m-d\TH:i')===$value;
}

// Project the same dates before filtering, sorting and pagination.
function roster_bookings_sql(): string {
    global $db;
    static $registered=null;
    if($registered!==$db){
        $db->createFunction('stay_time',static function($index,$arrival,$departure,$actual_arrival,$actual_departure){
            return roster_period(compact('arrival','departure','actual_arrival','actual_departure'))[$index];
        },5,SQLITE3_DETERMINISTIC);
        $registered=$db;
    }
    return '(SELECT *,stay_time(0,arrival,departure,actual_arrival,actual_departure) AS stay_in,
                      stay_time(1,arrival,departure,actual_arrival,actual_departure) AS stay_out FROM bookings)';
}
function roster_mode_field(string $name,string $value='',bool $required=false): void {
    echo '<label class="field"><span>'.e(rt('居住及护照情况')).($required?' <b>*</b>':'').'</span><select name="'.e($name).'"'.($required?' required':'').'>';
    foreach([''=>'待确认','domestic'=>'日本籍或在日本有住址','copy'=>'外国籍且在日本没有住址'] as $key=>$label)echo '<option value="'.e($key).'"'.($key===$value?' selected':'').'>'.e(rt($label)).'</option>';
    echo '</select></label>';
}
function roster_place_field(string $label,string $name,string $value='',bool $required=false): void {
    echo '<label class="field"><span>'.e(rt($label)).($required?' <b>*</b>':'').'</span><input maxlength="300" name="'.e($name).'" value="'.e($value).'"'.($required?' required':'').'></label>';
}
function roster_guest_label(array $guest,int $index): string {
    return ($index===0?t('代表者资料'):rt('同行者').' '.$index).($guest['name']!==''?' · '.$guest['name']:'');
}
