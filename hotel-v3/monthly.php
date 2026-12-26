<?php
declare(strict_types=1);

// Read-only admin module. The caller loads app.php and selects a property first.
function monthly_summary(): array {
    return ['groups'=>0,'nights'=>0,'guests'=>0,'guest_nights'=>0,'nations'=>[]];
}

// One joined cursor, retaining only the current registration's guest details.
function monthly_stays(string $first,string $until,int $hotelId): Generator {
    $filter=$hotelId ? ' AND b.hotel_id=:hotel' : '';
    $params=['first'=>$first,'until'=>$until];
    if($hotelId)$params['hotel']=$hotelId;
    $result=query("SELECT b.id,b.reference,b.hotel_id,b.arrival,b.departure,b.actual_arrival,
            b.actual_departure,b.guest_count,g.id AS guest_id,g.nationality,g.name
        FROM bookings b LEFT JOIN guests g ON g.booking_id=b.id
        WHERE b.deleted_at IS NULL $filter AND (
            (b.arrival>=:first AND b.arrival<:until) OR
            (b.departure>=:first AND b.departure<:until) OR
            (b.arrival<>'' AND b.arrival<:first AND b.departure>=:until) OR
            (b.actual_arrival>=:first AND b.actual_arrival<:until) OR
            (b.actual_departure>=:first AND b.actual_departure<:until) OR
            (b.actual_arrival<>'' AND b.actual_arrival<:first AND b.actual_departure>=:until))
        ORDER BY b.hotel_id,b.arrival,b.id,g.id",$params);
    $stay=null;
    while($row=$result->fetchArray(SQLITE3_ASSOC)){
        if(!$stay||$stay['id']!==$row['id']){
            if($stay)yield $stay;
            $stay=$row+['guests'=>[]];
        }
        if($row['guest_id']!==null)$stay['guests'][]=[$row['name'],normalize_nationality($row['nationality'])];
    }
    if($stay)yield $stay;
}

function monthly_valid_time(string $value): bool {
    if(!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/',$value))return false;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value);
    return $date&&$date->format('Y-m-d\TH:i')===$value;
}

// Mutually exclusive: never splice an actual timestamp with a scheduled one.
function monthly_period(array $stay,string $now,array &$issues): array {
    $a=$stay['actual_arrival'];$b=$stay['actual_departure'];
    if($a===''||$b==='')$issues[]='missing_actual';
    elseif(!monthly_valid_time($a)||!monthly_valid_time($b)||$b<=$a||$b>$now)$issues[]='invalid_actual';
    else return ['actual',substr($a,0,10),substr($b,0,10)];
    $a=$stay['arrival'];$b=$stay['departure'];
    if(!monthly_valid_time($a)||!monthly_valid_time($b)||$b<=$a){
        $issues[]='invalid_plan';
        return ['excluded','',''];
    }
    return ['planned',substr($a,0,10),substr($b,0,10)];
}

// Match only within one property. Hints never delete, merge or identify guests in the report.
function monthly_guests(array $stay,array &$review,array &$seen): array {
    $key=$stay['id'];$record=$review[$key];
    $period=$record['hotel_id'].'/'.$record['from'].'/'.$record['to'];
    $flag=static function(string $issue,?int $peer=null)use(&$review,$key):void {
        foreach([$key,$peer] as $id){
            if($id!==null&&!in_array($issue,$review[$id]['issues'],true))$review[$id]['issues'][]=$issue;
        }
    };
    $counts=array_count_values(array_column($stay['guests'],1));
    $missing=(int)$stay['guest_count']-count($stay['guests']);
    if($missing!==0)$flag('count_mismatch');
    if($missing>0)$counts['']=($counts['']??0)+$missing;
    if(isset($counts['']))$flag('missing_nation');
    $names=[];
    foreach($stay['guests'] as [$name]){
        $name=mb_strtolower(preg_replace('/\s+/u','',$name)??'');
        if($name===''){$flag('missing_name');continue;}
        $names[]=$name;
        $person=$record['hotel_id'].'/'.$name;
        if(isset($seen['same'][$period][$name]))$flag('duplicate',$seen['same'][$period][$name]);
        $seen['same'][$period][$name]=$key;
        // Adjacent registrations sharing a name may be parts of one stay.
        foreach(['from'=>'to','to'=>'from'] as $side=>$opposite){
            $date=$record[$side];
            if(isset($seen[$opposite][$date][$person]))$flag('split',$seen[$opposite][$date][$person]);
            $seen[$side][$date][$person]=$key;
        }
    }
    sort($names,SORT_STRING);
    // Different or incomplete rosters sharing dates may belong to one reservation.
    if(isset($seen['period'][$period])){
        [$peer,$roster]=$seen['period'][$period];
        if(!$names||$roster!==$names)$flag('split',$peer);
    }
    $seen['period'][$period]=[$key,$names];
    return $counts;
}

function monthly_report(string $month,int $hotelId): array {
    $first=$month.'-01';
    $until=(new DateTimeImmutable($first))->modify('+1 month')->format('Y-m-d');
    $empty=['actual'=>monthly_summary(),'planned'=>monthly_summary()];
    $now=date('Y-m-d\TH:i');
    $review=$seen=[];
    $properties=$occupied=[];
    foreach(hotels() as $hotel){
        $id=(int)$hotel['id'];
        if(!$hotelId||$hotelId===$id)$properties[$id]=['name'=>$hotel['name']]+$empty;
    }
    $total=$empty;
    foreach(monthly_stays($first,$until,$hotelId) as $stay){
        $id=(int)$stay['hotel_id'];
        if(!isset($properties[$id]))continue;
        $issues=[];
        [$mode,$from,$to]=monthly_period($stay,$now,$issues);
        $start=max($first,$from);$end=min($until,$to);
        if($mode==='excluded'){
            if(!in_array($month,array_map(static fn($key)=>substr($stay[$key],0,7),
                ['arrival','departure','actual_arrival','actual_departure']),true))continue;
        }elseif($from===$to&&$from>=$first&&$from<$until){
            $issues[]='zero_nights';$mode='excluded';
        }elseif($end<=$start)continue;
        $key=$stay['id'];
        $review[$key]=['hotel_id'=>$id,'reference'=>$stay['reference'],
            'mode'=>$mode,'from'=>$from,'to'=>$to,'issues'=>$issues];
        if($mode==='excluded')continue;
        $counts=monthly_guests($stay,$review,$seen);
        $nights=0;
        for($day=new DateTimeImmutable($start);$day->format('Y-m-d')<$end;$day=$day->modify('+1 day')){
            $occupied[$id][$mode][$day->format('d')]=true;
            $nights++;
        }
        $guests=array_sum($counts);
        $summary=&$properties[$id][$mode];
        $summary['groups']++;
        $summary['guests']+=$guests;
        $summary['guest_nights']+=$guests*$nights;
        foreach($counts as $nation=>$count){
            $summary['nations'][$nation]??=[0,0];
            $summary['nations'][$nation][0]+=$count;
            $summary['nations'][$nation][1]+=$count*$nights;
        }
        unset($summary);
    }
    foreach($properties as $id=>$property){
        foreach($empty as $mode=>$unused){
            $properties[$id][$mode]['nights']=count($occupied[$id][$mode]??[]);
            foreach(['groups','nights','guests','guest_nights'] as $key)$total[$mode][$key]+=$properties[$id][$mode][$key];
            foreach($property[$mode]['nations'] as $nation=>[$guests,$nights]){
                $total[$mode]['nations'][$nation]??=[0,0];
                $total[$mode]['nations'][$nation][0]+=$guests;
                $total[$mode]['nations'][$nation][1]+=$nights;
            }
        }
    }
    $review=array_filter($review,static fn($r)=>$r['issues']!==[]);
    return compact('properties','total','review');
}

function monthly_text(string $key): string {
    global $lang;
    static $labels=[
        'invalid'=>['月份或房源无效，请重新选择。','対象月または施設を選び直してください。','Invalid month or property. Please select again.'],
        'title'=>['月度统计报表','月次集計レポート','Monthly stay report'],
        'month'=>['统计月份','対象月','Month'],
        'hotel'=>['房源','施設','Property'],
        'scope'=>['统计范围','集計範囲','Scope'],
        'one'=>['所选房源','選択した施設','Selected property'],
        'all'=>['全部房源','すべての施設','All properties'],
        'total'=>['全部汇总','全施設合計','All properties · total'],
        'language'=>['语言','言語','Language'],
        'show'=>['查看报表','集計する','View report'],
        'actual'=>['实际住宿','宿泊実績','Actual stays'],
        'planned'=>['计划住宿（未确认）','宿泊予定（未確認）','Planned stays (unconfirmed)'],
        'excluded'=>['不计入','集計対象外','Excluded'],
        'groups'=>['预约相关登记组数','予約関連の登録組数','Registration groups'],
        'nights'=>['住宿日数','宿泊日数','Occupied nights'],
        'guests'=>['住宿人数','宿泊者数','Guests'],
        'guest_nights'=>['累计住宿人夜数','延べ宿泊者数','Guest-nights'],
        'mode'=>['类别','区分','Category'],
        'nation'=>['国籍','国籍','Nationality'],
        'unknown'=>['国籍不明','国籍不明','Unknown'],
        'review'=>['人工核对','要確認','Manual review'],
        'reference'=>['登记编号','受付番号','Registration ID'],
        'period'=>['入住 → 退房','到着 → 出発','Arrival → Departure'],
        'reason'=>['核对事项','確認事項','Review reason'],
        'missing_actual'=>['缺少实际到达或离开时间','実到着または実出発が未入力','Missing actual arrival or departure'],
        'invalid_actual'=>['实际时间无效或尚未到达该时间','実績日時が不正または未来','Invalid or future actual times'],
        'invalid_plan'=>['计划时间缺失或无效','予定日時が未入力または不正','Missing or invalid scheduled times'],
        'zero_nights'=>['同日离店，未过夜','日帰り・宿泊なし','Same-day departure, no overnight stay'],
        'missing_name'=>['缺少姓名','氏名未入力','Missing name'],
        'missing_nation'=>['缺少国籍','国籍未入力','Missing nationality'],
        'count_mismatch'=>['人数与名单不符','人数と名簿が不一致','Headcount differs from roster'],
        'duplicate'=>['疑似重复登记','重複登録の可能性','Possible duplicate registration'],
        'split'=>['疑似拆分预约','同一予約の分割登録の可能性','Possible split booking'],
        'none'=>['无相关记录','該当する記録はありません','No matching records'],
        'notes'=>['统计口径','集計方法','Counting rules'],
        'purpose'=>['仅供运营参考，不是法定申报表。登记组数按登记记录计，不等于预约订单数。','運営用の参考資料で、法定の届出書ではありません。登録組数は登録単位で、予約件数とは異なります。','For operations only, not a statutory filing. Registration groups are a count of submissions, not a booking count.'],
        'basis'=>['实际仅计已填写有效实际到达、离开时间且已离店的记录。其余仅按完整计划时间另列，不与实际相加。','実績は有効な実到着・実出発が入力済みで出発済みの記録のみ。その他は予定日時が揃う場合だけ予定に表示し、実績には加えません。','Actual stays require valid recorded arrival and departure times in the past. Other registrations with valid scheduled dates appear only under planned stays. Do not add the two.'],
        'cutoff'=>['按东京日期逐夜计算，不含退房日。同一房源同一晚只计一天，全部汇总按房源相加。跨月每月各计一组和该组人数，仅计算当月人夜。','日本時間で出発日を除き、同じ施設の同じ夜は1日として施設別に合算。月をまたぐ組数と人数は各月に計上し、延べ宿泊者数は当月の泊数×人数の合計です。','Tokyo dates, excluding checkout. Each property-night counts once. For stays spanning months, count groups and guests in each month. Guest-nights = guests × nights within the month, summed across groups.'],
        'quality'=>['人数取登记人数与名单行数较大者，未列明者归入国籍不明。同房源同日期同名、分组登记或同名连续入住仅提示核对，不自动合并。','人数は申告人数と名簿行数の多い方を使用し、名簿にない人は国籍不明です。同一施設・同日程の同名や別グループ、同名の連続滞在は自動統合せず確認対象とします。','Use the larger of declared headcount and roster size. Unlisted guests have unknown nationality. Matching names or different groups on the same dates and consecutive stays under the same name are flagged within a property, never merged.'],
    ];
    return $labels[$key][['zh'=>0,'ja'=>1,'en'=>2][$lang]];
}

// The HTML and workbook consume the same localized rows, including their counting rules.
function monthly_tables(array $report,bool $all): array {
    $summary=$report['properties'];
    foreach($summary as $id=>&$row)$row['name']='#'.$id.' · '.$row['name'];
    unset($row);
    if($all)$summary=[0=>['name'=>monthly_text('total')]+$report['total']]+$summary;
    $tables=[];
    $nations=[array_map('monthly_text',['hotel','mode','nation','guests','guest_nights'])];
    foreach(['actual','planned'] as $mode){
        $tables[$mode]=[array_map('monthly_text',['hotel','groups','nights','guests','guest_nights'])];
        foreach($summary as $row){
            $s=$row[$mode];
            $tables[$mode][]=[$row['name'],$s['groups'],$s['nights'],$s['guests'],$s['guest_nights']];
            arsort($s['nations']);
            foreach($s['nations'] as $nation=>[$count,$nights]){
                $label=$nation===''?monthly_text('unknown'):nationality_label((string)$nation);
                $nations[]=[$row['name'],monthly_text($mode),$label,$count,$nights];
            }
        }
    }
    $tables['nation']=$nations;
    $tables['review']=[array_map('monthly_text',['reference','hotel','mode','period','reason'])];
    foreach($report['review'] as $id=>$entry){
        $period=$entry['from']!==''?$entry['from'].' → '.$entry['to']:'—';
        $tables['review'][$id]=[$entry['reference'],$summary[$entry['hotel_id']]['name'],monthly_text($entry['mode']),
            $period,implode(' · ',array_map('monthly_text',$entry['issues']))];
    }
    $tables['notes']=[];
    foreach(['notes','purpose','basis','cutoff','quality'] as $note)$tables['notes'][]=[monthly_text($note)];
    return $tables;
}

function monthly_request(int $hotelId): ?array {
    $month=$_GET['month']??date('Y-m');
    $scope=$_GET['scope']??'one';
    if(!is_string($month)||!preg_match('/\A[1-9]\d{3}-(0[1-9]|1[0-2])\z/',$month)||$month==='9999-12'
        ||!in_array($scope,['one','all'],true)||$hotelId<1
        ||($_GET['hotel_id']??(string)$hotelId)!==(string)$hotelId
        ||!rows('SELECT id FROM hotels WHERE id=:id',['id'=>$hotelId]))return null;
    return [$month,$scope==='all'];
}

function monthly_panel(int $hotelId): void {
    global $lang;
    require_admin();
    $request=monthly_request($hotelId);
    if(!$request){notice(monthly_text('invalid'),true);return;}
    [$month,$all]=$request;
    $report=monthly_report($month,$all?0:$hotelId);
    $tables=monthly_tables($report,$all);
    ?>
    <style>
    .monthly{overflow-wrap:anywhere}.monthly .field,.monthly input,.monthly select{min-width:0}
    .monthly .grid{grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr))}
    .monthly h2 small{font-size:.8rem;color:var(--muted);font-weight:400}
    .monthly p{line-height:1.65;font-size:.9rem}.monthly .help{color:#455951}
    .monthly table{width:100%;border-collapse:collapse;font-size:.9rem;font-variant-numeric:tabular-nums}
    .monthly :is(td,th){padding:12px 10px;border-bottom:1px solid var(--line);text-align:left}
    .monthly th{background:#f3f6f3}.monthly .num{text-align:right;font-weight:600}
    .monthly .total{color:var(--green);background:#edf6f1;font-weight:bold}
    .monthly .planned h2,.monthly .review td:last-child{color:#895211}
    @media(max-width:700px){
      .monthly table,.monthly tbody,.monthly tr{display:block}.monthly thead{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}
      .monthly tr{padding:8px 0;border-bottom:1px solid var(--line)}
      .monthly td{display:flex;gap:12px;justify-content:space-between;text-align:right;padding:6px;border:0}
      .monthly td:before{content:attr(data-label);flex:0 0 38%;text-align:left;color:#455951;font-weight:400}
      .monthly .actions button{flex:1 1 auto;max-width:100%;white-space:normal}
    }
    </style>
    <div class="monthly">
    <section class="card">
    <h2><?= e(monthly_text('title')) ?></h2>
    <form method="get" action="admin.php">
        <input type="hidden" name="view" value="monthly">
        <div class="grid">
        <label class="field"><?= e(monthly_text('month')) ?><input name="month" type="month" value="<?= e($month) ?>" required></label>
        <label class="field"><?= e(monthly_text('hotel')) ?><select name="hotel_id">
        <?php foreach(hotels() as $h): ?><option value="<?= (int)$h['id'] ?>" <?= (int)$h['id']===$hotelId?'selected':'' ?>><?= e($h['name']) ?></option><?php endforeach; ?>
        </select></label>
        <label class="field"><?= e(monthly_text('scope')) ?><select name="scope">
            <option value="one"><?= e(monthly_text('one')) ?></option>
            <option value="all" <?= $all?'selected':'' ?>><?= e(monthly_text('all')) ?></option>
        </select></label>
        <label class="field"><?= e(monthly_text('language')) ?><select name="lang">
        <?php foreach(['zh'=>'简体中文','ja'=>'日本語','en'=>'English'] as $code=>$label): ?><option value="<?= $code ?>" <?= $code===$lang?'selected':'' ?>><?= $label ?></option><?php endforeach; ?>
        </select></label>
        </div>
        <div class="actions"><button><?= e(monthly_text('show')) ?></button><button class="secondary" name="xlsx" value="1"><?= e(rt('下载Excel')) ?> (.xlsx)</button></div>
    </form>
    <p><?= e(monthly_text('purpose')) ?></p><p class="help"><?= e(monthly_text('basis')) ?></p>
    </section>
    <?php foreach($tables as $type=>$data): if($type==='notes')continue; ?>
        <section class="card <?= $type ?>"><h2><?= e(monthly_text($type)) ?> <small><?= e($month) ?><?= $type==='review'?' · '.count($report['review']):'' ?></small></h2>
        <?php if(count($data)===1): ?><p><?= e(monthly_text('none')) ?></p>
        <?php else: $headers=$data[0];unset($data[0]); ?>
        <table><thead><tr><?php foreach($headers as $label): ?><th scope="col"><?= e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach($data as $index=>$row): ?>
            <tr<?= $all&&$row[0]===monthly_text('total')?' class="total"':'' ?>>
            <?php foreach($row as $i=>$value): ?>
                <td data-label="<?= e($headers[$i]) ?>"<?= is_int($value)?' class="num"':'' ?>>
                <?php if($type==='review'&&$i===0): ?><a href="admin.php?view=edit&amp;id=<?= (int)$index ?>&amp;hotel_id=<?= (int)$report['review'][$index]['hotel_id'] ?>"><?= e($value) ?></a>
                <?php else: ?><?= e($value) ?><?php endif; ?>
                </td>
            <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody></table><?php endif; ?></section>
    <?php endforeach; ?>
    <section class="card"><h2><?= e(monthly_text('notes')) ?></h2>
    <p><?= e(monthly_text('cutoff')) ?></p><p><?= e(monthly_text('quality')) ?></p></section>
    </div>
    <?php
}

function monthly_xml(string $value): string {
    return htmlspecialchars($value,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE|ENT_DISALLOWED,'UTF-8');
}

function monthly_sheet(string $type,string $title,array $rows): string {
    $widths=match($type){
        'notes'=>[105], 'review'=>[25,32,32,30,58], 'nation'=>[34,32,28,16,20], default=>[34,26,22,16,23],
    };
    $xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="2" topLeftCell="A3" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>';
    foreach($widths as $idx=>$width){
        $col=$idx+1;
        $xml.='<col min="'.$col.'" max="'.$col.'" width="'.$width.'" customWidth="1"/>';
    }
    $xml.='</cols><sheetData>';
    array_unshift($rows,[$title]);
    foreach($rows as $index=>$row){
        $n=$index+1;
        $height=$n<=2?26:match($type){'notes'=>70,'review'=>56,default=>32};
        $xml.='<row r="'.$n.'" ht="'.$height.'" customHeight="1">';
        foreach($row as $i=>$value){
            $ref=chr(65+$i).$n;
            // Only computed counts are numbers. Never interpret user text as a formula.
            if(is_int($value))$xml.='<c r="'.$ref.'" t="n"><v>'.$value.'</v></c>';
            else $xml.='<c r="'.$ref.'" s="'.($n<=2?1:0).'" t="inlineStr"><is><t xml:space="preserve">'.monthly_xml($value).'</t></is></c>';
        }
        $xml.='</row>';
    }
    $xml.='</sheetData>';
    if(count($widths)>1){
        $last=chr(64+count($widths));
        $xml.='<mergeCells count="1"><mergeCell ref="A1:'.$last.'1"/></mergeCells>';
    }
    return $xml.'</worksheet>';
}

function monthly_workbook(string $path,string $month,array $tables): void {
    $zip=new ZipArchive();
    if($zip->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException();
    $write=static function(string $name,string $xml)use($zip):void {
        if(!$zip->addFromString($name,'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$xml))throw new RuntimeException();
    };
    $rels='http://schemas.openxmlformats.org/package/2006/relationships';
    $office='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $main='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $mime='application/vnd.openxmlformats-officedocument.spreadsheetml.';
    $write('_rels/.rels','<Relationships xmlns="'.$rels.'"><Relationship Id="rId1" Type="'.$office.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $write('xl/styles.xml','<styleSheet xmlns="'.$main.'">
        <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts>
        <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF276450"/><bgColor indexed="64"/></patternFill></fill></fills>
        <borders count="1"><border/></borders>
        <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
        <cellXfs count="2"><xf xfId="0" numFmtId="0" fontId="0" fillId="0" borderId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
        <xf xfId="0" numFmtId="0" fontId="1" fillId="2" borderId="0" applyFill="1" applyFont="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf></cellXfs>
        <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $types='<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        .'<Override PartName="/xl/workbook.xml" ContentType="'.$mime.'sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="'.$mime.'styles+xml"/>';
    $book='<workbook xmlns="'.$main.'" xmlns:r="'.$office.'"><bookViews><workbookView/></bookViews><sheets>';
    $links='<Relationships xmlns="'.$rels.'"><Relationship Id="rStyles" Type="'.$office.'/styles" Target="styles.xml"/>';
    $n=0;
    foreach($tables as $type=>$rows){
        $n++;
        $name=monthly_text($type);
        $target='worksheets/sheet'.$n.'.xml';
        $types.='<Override PartName="/xl/'.$target.'" ContentType="'.$mime.'worksheet+xml"/>';
        $book.='<sheet name="'.monthly_xml($name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
        $links.='<Relationship Id="rId'.$n.'" Type="'.$office.'/worksheet" Target="'.$target.'"/>';
        $write('xl/'.$target,monthly_sheet($type,$month.' · '.monthly_text('title').' · '.$name,$rows));
    }
    $write('[Content_Types].xml',$types.'</Types>');
    $write('xl/workbook.xml',$book.'</sheets></workbook>');
    $write('xl/_rels/workbook.xml.rels',$links.'</Relationships>');
    if(!$zip->close())throw new RuntimeException();
}

function monthly_download(int $hotelId): void {
    require_admin();
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: text/plain; charset=utf-8');
    $request=monthly_request($hotelId);
    if(!$request){http_response_code(400);exit(monthly_text('invalid'));}
    if(!class_exists('ZipArchive')){http_response_code(503);exit(t('更新需要ZIP组件。'));}
    [$month,$all]=$request;
    $path=false;
    try{
        $report=monthly_report($month,$all?0:$hotelId);
        $path=@tempnam(PRIVATE_DIR,'monthly-');
        if(!$path||dirname($path)!==realpath(PRIVATE_DIR))throw new RuntimeException();
        monthly_workbook($path,$month,monthly_tables($report,$all));
        if(function_exists('desk_log'))desk_log('monthly_xlsx',$all?null:$hotelId);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="monthly-'.$month.'-'.($all?'all':$hotelId).'.xlsx"');
        readfile($path);
    }catch(Throwable $err){
        http_response_code(500);
        echo t('保存失败，请稍后重试。');
    }finally{
        if($path!==false&&is_file($path))unlink($path);
    }
    exit;
}
