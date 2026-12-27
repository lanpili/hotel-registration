<?php
require __DIR__.'/app.php';
require_admin();
if(!hotels()){header('Location: admin.php?view=hotels');exit;}
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

function roster_export_rows(string $start,string $end,int $hotelId,string $fallbackRoom=''): array {
    $bookings=rows("SELECT * FROM ".roster_bookings_sql()." WHERE deleted_at IS NULL AND hotel_id=:hotel
        AND substr(stay_in,1,10)<=:end AND substr(stay_out,1,10)>=:start
        ORDER BY stay_in,id",['start'=>$start,'end'=>$end,'hotel'=>$hotelId]);
    $result=[];$groupIssues=desk_group_issues($bookings,$hotelId);
    foreach($bookings as $booking){
        $warnings=$groupIssues[$booking['invitation_id']]??[];
        $id=(int)$booking['id'];$guests=booking_guests($id);$documents=[];
        foreach(rows('SELECT f.guest_id,f.stored_name,f.size FROM files f JOIN guests g ON g.id=f.guest_id WHERE g.booking_id=:id',['id'=>$id]) as $file){
            $path=guest_file_path($file['stored_name'],$id);
            if(basename($file['stored_name'])===$file['stored_name']&&is_file($path)&&filesize($path)===(int)$file['size'])$documents[$file['guest_id']]=true;
        }
        $useDefault=trim($booking['room'])===''&&$fallbackRoom!=='';
        // A declared slot in a linked registration is not itself a guest.
        $expected=$booking['invitation_id']?max(1,count($guests)):max(1,count($guests),min(10,(int)$booking['guest_count']));
        for($i=0;$i<$expected;$i++){
            $guest=$guests[$i]??[];$issues=[];
            foreach($warnings as $code)$issues[]=desk_issue_label($code,true);
            $review=static function($value,string $label) use(&$issues): string {
                if($value===null||trim((string)$value)===''){$issues[]=$label;return '未記入';}
                return (string)$value;
            };
            if(!$guest)$issues[]='宿泊者情報';
            if((int)$booking['guest_count']!==count($guests))$issues[]='宿泊人数';
            $mode=$guest['passport_mode']??'';
            if($mode===''&&($guest['nationality']??'')==='Japan')$mode='domestic';
            if($mode==='')$issues[]='旅券対象区分';
            $hasCopy=isset($documents[$guest['id']??0]);
            if($mode==='copy'&&!$hasCopy)$issues[]='旅券写し';
            $identity=static function($value,string $label) use($mode,$hasCopy,$review): string {
                if($value!==null&&$value!=='')return (string)$value;
                if($mode==='copy'&&$hasCopy)return '旅券写し参照';
                return $review($value,$label);
            };
            if(!roster_valid_time($booking['stay_in'])||!roster_valid_time($booking['stay_out'])||$booking['stay_out']<=$booking['stay_in'])$issues[]='宿泊日時';
            $name=$identity($guest['name']??null,'氏名');
            $nation=$guest['nationality']??'';
            foreach(nationality_catalog() as $country)if($country[0]===$nation){$nation=$country[2];break;}
            $cells=[
                $booking['reference'],$i===0?'代表者':'同行者 '.$i,$name,
                $review($guest['address']??null,'住所'),$review($guest['contact']??null,'連絡先'),
                $review(['male'=>'男','female'=>'女','other'=>'その他'][$guest['sex']??'']??'','性別'),
                $review($guest['age']??null,'年齢'),
                $review($guest['previous_place']??null,'前泊地'),$review($guest['next_place']??null,'行先地'),
                str_replace('T',' ',$booking['stay_in']),str_replace('T',' ',$booking['stay_out']),
                $useDefault?$fallbackRoom:$review($booking['room'],'室名'),
                $mode==='domestic'?($nation?:'対象外'):$identity($nation,'国籍'),
                $mode==='domestic'?'対象外':$identity($guest['passport']??null,'旅券番号'),
                $mode==='domestic'?'対象外':($mode==='copy'&&$hasCopy?'保存済み':'要確認'),
            ];
            $cells[]=($issues?'要確認：'.implode('・',$issues):'不足項目なし').($useDefault?'（既定の室名を使用）':'');
            $result[]=['cells'=>$cells,'issues'=>$issues,'id'=>$id,'warnings'=>$warnings];
        }
    }
    return $result;
}
function send_roster_xlsx(array $rows,string $start,string $end): void {
    if(!class_exists('ZipArchive'))throw new RuntimeException(t('更新需要ZIP组件。'));
    $temp=tempnam(PRIVATE_DIR,'roster-');
    if($temp===false)throw new RuntimeException(t('保存失败，请稍后重试。'));
    try{
        $archive=new ZipArchive();
        if($archive->open($temp,ZipArchive::OVERWRITE)!==true)throw new RuntimeException(t('保存失败，请稍后重试。'));
        $decl='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $main='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $office='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $relationships='http://schemas.openxmlformats.org/package/2006/relationships';
        $sheet=['<worksheet xmlns="'.$main.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'];
        foreach([19,11,21,32,24,9,8,20,20,24,24,12,18,18,14,42] as $i=>$width){
            $col=$i+1;$sheet[]='<col min="'.$col.'" max="'.$col.'" width="'.$width.'" customWidth="1"/>';
        }
        $sheet[]='</cols><sheetData>';
        foreach($rows as $i=>$row){
            $sheet[]='<row r="'.($i+1).'">';
            foreach($row as $j=>$value){
                $safe=preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',(string)$value)??'';
                // Inline strings preserve leading zeros and never parse guest data as formulas.
                $sheet[]='<c r="'.chr(65+$j).($i+1).'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($safe,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</t></is></c>';
            }
            $sheet[]='</row>';
        }
        $sheet[]='</sheetData></worksheet>';
        $parts=[
          '[Content_Types].xml'=>'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
          '_rels/.rels'=>'<Relationships xmlns="'.$relationships.'"><Relationship Id="rId1" Type="'.$office.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
          'xl/workbook.xml'=>'<workbook xmlns="'.$main.'" xmlns:r="'.$office.'"><bookViews><workbookView/></bookViews><sheets><sheet name="宿泊者名簿" sheetId="1" r:id="rId1"/></sheets></workbook>',
          'xl/_rels/workbook.xml.rels'=>'<Relationships xmlns="'.$relationships.'"><Relationship Id="rId1" Type="'.$office.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
          'xl/worksheets/sheet1.xml'=>implode('',$sheet),
        ];
        foreach($parts as $name=>$xml)if(!$archive->addFromString($name,$decl.$xml))throw new RuntimeException(t('保存失败，请稍后重试。'));
        if(!$archive->close())throw new RuntimeException(t('保存失败，请稍后重试。'));
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="guest-register-'.$start.'-'.$end.'.xlsx"');
        readfile($temp);
    }finally{unlink($temp);}
}

$start=is_string($_GET['start']??'')?($_GET['start']??date('Y-m-01')):'';
$end=is_string($_GET['end']??'')?($_GET['end']??date('Y-m-d')):'';
$explicitHotelSelection=isset($_GET['hotel_id']);$hotelId=(int)($_GET['hotel_id']??$_SESSION['admin_hotel_id']??default_hotel_id());$hotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>$hotelId])[0]??null;
if(!$hotel&&!$explicitHotelSelection){$hotelId=default_hotel_id();$hotel=rows('SELECT * FROM hotels WHERE id=:id',['id'=>$hotelId])[0]??null;}
if(!$hotel){http_response_code(404);exit('Hotel not found');}
$hotelId=(int)$hotel['id'];$_SESSION['admin_hotel_id']=$hotelId;$address=$hotel['address'];$result=[];$error='';
$columns=['受付番号','区分','氏名','住所','連絡先','性別','年齢','前泊地','行先地','到着日時','出発日時','室名','国籍','旅券番号','旅券写し','記載状況'];
$meta=[['宿泊者名簿（保健所確認用）'],['施設名称',$hotel['name']?:'未設定'],['施設所在地',$address?:'未設定'],['対象期間',$start.' ～ '.$end]];
// A checked option is valid only for the exact room and property shown. Never
// take a room name from the query, copy it across hotels or update a past stay.
$defaultRoom=trim(setting('default_room_'.$hotelId));
$roomChoice=hash('sha256',$hotelId.':'.$defaultRoom);
$useDefault=$defaultRoom!==''&&($_GET['use_default_room']??null)===$roomChoice;
$xlsx=($_GET['format']??null)==='xlsx';
if(!desk_valid_range($start,$end)){
    http_response_code(422);$error=rt('请选择有效的起止日期。');
    if($xlsx)desk_log('roster_xlsx',$hotelId,null,'rejected');
}else try{
    $result=roster_export_rows($start,$end,$hotelId,$useDefault?$defaultRoom:'');
    if($xlsx){send_roster_xlsx(array_merge($meta,[$columns],array_column($result,'cells')),$start,$end);desk_log('roster_xlsx',$hotelId);exit;}
}catch(Throwable $err){
    if($xlsx)desk_log('roster_xlsx',$hotelId,null,'error');
    $error=$err instanceof RuntimeException?$err->getMessage():t('保存失败，请稍后重试。');
}
$incomplete=count(array_filter($result,static fn($entry)=>$entry['issues']!==[]));
$warningRows=[];
foreach($result as $entry)foreach($entry['warnings'] as $code)$warningRows[$code]=($warningRows[$code]??0)+1;
if($result)$scopeKey=desk_remember(['view'=>'roster','hotel_id'=>$hotelId,'start'=>$start,'end'=>$end,'use_default_room'=>$useDefault?$roomChoice:null]);
head(rt('住宿者名簿'),true);
admin_nav('roster');
?>
<style>
.roster-table-wrap{overflow:auto}.roster-table{border-collapse:collapse;width:100%;font-size:.82rem}.roster-table :is(th,td){border:1px solid #cbd5df;padding:.45rem;min-width:4rem;overflow-wrap:anywhere}.roster-table th{background:#eef3f8}.roster-table .review{background:#fff3d8}.print-title{font-size:1.25rem}
@page{size:A4 landscape;margin:9mm}@media print{.admin-toolbar,.roster-controls,body header,body footer,.roster-table .edit-cell{display:none!important}main{padding:0!important;max-width:none!important}.roster-table-wrap{overflow:visible}.roster-table{table-layout:fixed;font-size:7.5pt}.roster-table :is(th,td){min-width:0;padding:2px}.roster-table tr{break-inside:avoid}.roster-table thead{display:table-header-group}.roster-sheet{padding:0;border:0;box-shadow:none}}
</style>
<section class="card roster-controls">
<form method="get" id="roster-filters"><div class="grid"><label class="field"><span><?= e(t('选择酒店')) ?></span><select name="hotel_id" onchange="this.form.requestSubmit()"><?php foreach(hotels() as $item): ?><option value="<?= (int)$item['id'] ?>" <?= (int)$item['id']===$hotelId?'selected':'' ?>><?= e($item['name']) ?></option><?php endforeach; ?></select></label>
<label class="field"><span><?= e(rt('开始日期')) ?></span><input type="date" name="start" value="<?= e($start) ?>" required></label>
<label class="field"><span><?= e(rt('结束日期')) ?></span><input type="date" name="end" value="<?= e($end) ?>" required></label>
</div>
<?php if($defaultRoom!==''): ?>
<label class="roster-room"><input type="checkbox" name="use_default_room" value="<?= e($roomChoice) ?>" <?= $useDefault?'checked':'' ?> onchange="this.form.requestSubmit()">
<span><?= desk_text('仅在本次预览、打印和导出中，用以下默认室名补空白，不修改原登记：','空欄に次の既定の室名を使う（今回のプレビュー・印刷・出力のみ。登録内容は変更しません）：','Fill blank rooms in this preview, printout and export only. Saved records won’t change. Default room:') ?> <strong><?= e($defaultRoom) ?></strong></span></label>
<?php endif; ?>
<div class="actions"><button><?= e(t('搜索')) ?></button>
<button class="secondary" name="format" value="xlsx"><?= e(rt('下载Excel')) ?></button>
<button class="secondary" name="format" value="print"><?= e(rt('打印')) ?></button>
</div></form>
<p class="help" hidden id="roster-changed" role="status"><?= desk_text('条件已变更。点击搜索刷新预览，下载和打印将使用当前条件。','条件が変わりました。検索でプレビューを更新できます。出力と印刷には現在の条件が使われます。','Filters changed. Search to refresh the preview. Download and print use the current filters.') ?></p>
<div id="roster-status">
<p class="help"><?= desk_text('导出前请核对住宿日期和实际入住情况。','出力前に宿泊日と実際の宿泊状況をご確認ください。','Verify stay dates and actual attendance before export.') ?></p>
<?php foreach($warningRows as $code=>$total): ?><p class="desk-warning" role="status"><?= $total ?> · <?= e(desk_issue_label($code)) ?></p><?php endforeach; ?>
<?php if($incomplete): ?><p role="status"><?= $incomplete ?> · <?= e(rt('尚有资料待确认。')) ?></p><?php endif; ?>
<?php if($error!=='')notice($error,true); ?>
</div>
</section>
<?php if($error===''): ?><section class="card roster-sheet" lang="ja"><h1 class="print-title">宿泊者名簿（保健所確認用）</h1>
<?php foreach(array_slice($meta,1) as [$label,$value]): ?><p><?= e($label) ?>：<?= e($value) ?></p><?php endforeach; ?>
<div class="roster-table-wrap"><table class="roster-table"><thead><tr>
<?php foreach($columns as $column): ?><th scope="col"><?= e($column) ?></th><?php endforeach; ?><th class="edit-cell"><?= e(t('编辑')) ?></th>
</tr></thead><tbody>
<?php $previousId=null;foreach($result as $entry): ?>
<tr <?= $previousId!==$entry['id']?'id="desk-'.$entry['id'].'"':'' ?> <?= $entry['issues']?'class="review"':'' ?>>
<?php foreach($entry['cells'] as $value): ?><td><?= e($value) ?></td><?php endforeach; ?>
<td class="edit-cell"><a href="admin.php?view=edit&amp;hotel_id=<?= $hotelId ?>&amp;id=<?= $entry['id'] ?>&amp;desk_scope=<?= $scopeKey ?>"><?= e(t('编辑')) ?></a></td></tr>
<?php $previousId=$entry['id'];endforeach; ?>
<?php if(!$result): ?><tr><td colspan="17">対象期間の記録はありません。</td></tr><?php endif; ?>
</tbody></table></div></section><?php endif; ?>
<script>
(()=>{
    const form=document.getElementById('roster-filters'),sheet=document.querySelector('.roster-sheet');
    const filters=()=>new URLSearchParams(new FormData(form)).toString(),preview=filters();
    function checkPreview(){
        const changed=filters()!==preview;
        if(sheet)sheet.hidden=changed;
        document.getElementById('roster-status').hidden=changed;
        document.getElementById('roster-changed').hidden=!changed;
    }
    form.addEventListener('input',checkPreview);
    window.addEventListener('pageshow',checkPreview);
    window.addEventListener('beforeprint',checkPreview);
    <?php if($error===''&&($_GET['format']??null)==='print'): ?>
    window.addEventListener('load',()=>{
        const url=new URL(location.href);url.searchParams.delete('format');history.replaceState(null,'',url);
        if(filters()===preview)window.print();
    });
    <?php endif; ?>
})();
</script>
<?php foot(false); ?>
