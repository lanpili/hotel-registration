<?php
declare(strict_types=1);
if(!defined('PRIVATE_DIR')){http_response_code(404);exit;}

const ORDERS_HEADER='hotel_id,hotel_slug,from,to,generated_at,complete,id,check_in,check_out,guest_count,guest_name';

function orders_csv(string $raw): array {
    if(str_starts_with($raw,"\xEF\xBB\xBF"))$raw=substr($raw,3);
    $lines=preg_split('/\r\n|\r|\n/',rtrim($raw,"\r\n"),2002);
    if(array_shift($lines)!==ORDERS_HEADER || !$lines || count($lines)>2000)throw new InvalidArgumentException('csv');
    $columns=explode(',',ORDERS_HEADER);
    $snapshot=null;$orders=[];
    foreach($lines as $line){
        if(strlen($line)>2048 || !preg_match('/^(?:(?:"(?:[^"]|"")*"|[^",]*),){10}(?:"(?:[^"]|"")*"|[^",]*)$/D',$line))
            throw new InvalidArgumentException('csv');
        $row=array_combine($columns,str_getcsv($line,',','"',''));
        foreach(['hotel_id','guest_count'] as $key){
            if((string)(int)$row[$key]!==$row[$key])throw new InvalidArgumentException('csv');
            $row[$key]=(int)$row[$key];
        }
        $row['complete']=$row['complete']==='true';
        $meta=array_slice($row,0,6);
        $snapshot??=$meta;
        if($snapshot!==$meta)throw new InvalidArgumentException('scope');
        $orders[]=array_slice($row,6);
    }
    return $snapshot+['orders'=>$orders];
}

function orders_action(string $action,int $hotelId): void {
    require_admin();csrf();
    if($hotelId<1 || ($_POST['hotel_id']??null)!==(string)$hotelId || !in_array($_GET['hotel_id']??$hotelId,[$hotelId,(string)$hotelId],true)
        || !rows('SELECT id FROM hotels WHERE id=:id',['id'=>$hotelId]))throw new RuntimeException(t('页面已失效，请刷新后重试。'));
    try{
        if($action==='orders_clear'){orders_store($hotelId,null);return;}
        $upload=$_FILES['orders_file']??[];
        if($action!=='orders_import' || ($upload['error']??null)!==UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])
            || $upload['size']>ORDERS_BYTES)throw new InvalidArgumentException('upload');
        $raw=@file_get_contents($upload['tmp_name'],false,null,0,ORDERS_BYTES+1);
        if($raw===false || strlen($raw)!==$upload['size'])throw new RuntimeException('storage');
        $data=match(strtolower(pathinfo($upload['name'],PATHINFO_EXTENSION))){
            'json'=>orders_json($raw),
            'csv'=>orders_csv($raw),
            default=>throw new InvalidArgumentException('upload'),
        };
        orders_sync($hotelId,$data);
    }catch(Throwable $e){
        $reason=$e instanceof InvalidArgumentException?$e->getMessage():'';
        throw new RuntimeException(match($reason){
            'scope'=>desk_text('请确认酒店编号、链接名称和快照完整性。','施設番号・スラッグ・データの完全性をご確認ください。','Check the hotel ID, slug and completeness.'),
            'stale','replay','time'=>desk_text('请上传 24 小时内生成的更新快照。','24時間以内の新しいデータを選択してください。','Use a newer snapshot generated within 24 hours.'),
            default=>desk_text('订单操作失败，请检查文件格式、大小及存储权限。','予約処理に失敗しました。形式、サイズ、保存権限をご確認ください。','Order operation failed. Check file format, size and storage permissions.'),
        });
    }
}

function orders_panel(int $hotelId): void {
    require_admin();
    $hotel=rows('SELECT name,slug FROM hotels WHERE id=:id',['id'=>$hotelId])[0]??null;
    if(!$hotel){notice(t('尚未添加酒店。请先添加第一家酒店；它将使用原登记链接。'));return;}
    $url='?view=orders&amp;hotel_id='.$hotelId;
    $day=is_string($_GET['orders_day']??null)?$_GET['orders_day']:'';
    try{$report=orders_report($hotelId,$day===''?null:$day);}catch(Throwable $e){$report=null;}
    ?>
    <section class="card">
      <h2><?= desk_text('订单核对','予約照合','Order matching') ?> · <?= e($hotel['name']) ?></h2>
      <nav class="actions"><?php foreach(hotels() as $h): ?>
        <a class="button secondary" href="?view=orders&amp;hotel_id=<?= (int)$h['id'] ?>" <?= $h['id']===$hotelId?'aria-current="page"':'' ?>><?= e($h['name']) ?></a>
      <?php endforeach; ?></nav>
      <p class="help"><?= desk_text('按预计入住日核对。仅供复核，不修改登记、不发消息。','到着予定日で照合します。登録の変更やメッセージ送信は行いません。','By scheduled arrival. Review only: no registration changes or messages.') ?></p>
      <form method="get">
        <input type="hidden" name="view" value="orders"><input type="hidden" name="hotel_id" value="<?= $hotelId ?>">
        <div class="actions"><label class="field"><span><?= desk_text('入住日期','到着日','Arrival date') ?></span>
          <input type="date" name="orders_day" value="<?= e($day) ?>"></label>
          <button><?= desk_text('筛选','絞り込む','Filter') ?></button>
          <a class="button secondary" href="<?= $url ?>"><?= desk_text('所有日期','全期間','All dates') ?></a>
        </div>
      </form>
      <details <?= !$report?'open':'' ?>><summary><?= desk_text('导入或清除快照','データの取込・消去','Import or clear snapshot') ?></summary>
        <p><code>hotel_id: <?= $hotelId ?> · hotel_slug: <?= e($hotel['slug']) ?></code></p>
        <p class="help"><?= desk_text('仅导入本店 24 小时内生成的完整有效订单，替换原快照（含其他日期）。','24時間以内のこの施設の有効な予約を全件取り込みます。範囲外を含む前回分は置き換わります。','Import a complete set of active bookings from the last 24 hours. Replaces this hotel’s entire snapshot, including other dates.') ?></p>
        <form method="post" action="<?= $url ?>" enctype="multipart/form-data">
          <?= csrf_field() ?><input type="hidden" name="action" value="orders_import"><input type="hidden" name="hotel_id" value="<?= $hotelId ?>">
          <label class="field"><span>CSV / JSON · UTF-8 · ≤ 1 MiB</span><input name="orders_file" type="file" accept=".csv,.json" required></label>
          <small class="help" style="overflow-wrap:anywhere">CSV: <code><?= ORDERS_HEADER ?></code><br>
          <?= desk_text('每行相同的酒店、入住日期范围和生成时间，complete 填 true。示例格式：','施設、到着日範囲、作成日時は全行で統一し、complete に true を指定。書式例：','Repeat the hotel, arrival range and timestamp on every row. Set complete to true. Format:') ?>
          <code>YYYY-MM-DD · YYYY-MM-DDThh:mm:ss+09:00</code></small>
          <div class="actions"><button><?= desk_text('导入快照','取り込む','Import snapshot') ?></button></div>
        </form>
        <form method="post" action="<?= $url ?>" data-confirm="<?= desk_text('清除此酒店的订单快照？','この施設の予約データを消去しますか？','Clear this hotel’s snapshot?') ?>">
          <?= csrf_field() ?><input type="hidden" name="action" value="orders_clear"><input type="hidden" name="hotel_id" value="<?= $hotelId ?>">
          <div class="actions"><button class="danger"><?= desk_text('清除快照','データ消去','Clear snapshot') ?></button></div>
        </form>
      </details>
    </section>
    <?php
    if(!$report){
        if($day!==''){notice(desk_text('所选日期没有可用快照。','指定日の有効なデータがありません。','No current snapshot for this date.'));return;}
        notice(desk_text('暂无可用快照。缺失、过期或恢复备份后，请重新导入。','有効なデータがありません。未取込・期限切れ・復元後は再度取り込んでください。','No usable snapshot. Import again if missing, expired or restored.'));
        return;
    }
    $labels=[
        'missing'=>desk_text('未登记','未登録','Not registered'),
        'review'=>desk_text('待复核','要確認','Review'),
        'matched'=>desk_text('已匹配','一致','Matched'),
    ];
    $issues=[
        'count'=>desk_text('人数不符','人数不一致','Headcount mismatch'),
        'roster'=>desk_text('名簿不完整','名簿に不備','Incomplete roster'),
        'duplicate'=>desk_text('疑似重复或同名','重複または同姓同名の可能性','Possible duplicate or namesake'),
        'name'=>desk_text('未找到预订人姓名线索','予約者名の一致なし','No booking name match'),
        'ambiguous'=>desk_text('同一日期组合有多个订单，未分配登记','同日程に複数の予約あり。未割当','Multiple orders for these dates; unassigned'),
        'date'=>desk_text('疑似日期错误','日程相違の可能性','Possible date error'),
    ]; ?>
    <section class="card">
      <h3><?= e($report['from']) ?> – <?= e($report['to']) ?></h3>
      <p class="help"><?= desk_text('生成时间','作成日時','Generated') ?>: <?= e($report['generated_at']) ?></p>
      <div class="metrics"><?php foreach($labels as $key=>$label): ?><div class="metric"><span><?= $label ?></span><strong><?= $report['summary'][$key] ?></strong></div><?php endforeach; ?></div>
    </section>
    <?php
    usort($report['rows'],static fn($a,$b)=>strcmp($a['check_in'],$b['check_in'])?:strcmp($a['id'],$b['id']));
    $pages=max(1,(int)ceil(count($report['rows'])/50));
    $page=max(1,min($pages,(int)($_GET['orders_page']??1)));
    foreach(array_slice($report['rows'],($page-1)*50,50) as $row): ?>
      <article class="card">
        <div class="summary"><h3><?= e($row['id']) ?> · <?= e($row['guest_name']) ?></h3><strong><?= $labels[$row['status']] ?></strong></div>
        <p><?= e($row['check_in']) ?> → <?= e($row['check_out']) ?> · <?= desk_text('登记人数 / 预订人数','登録人数 / 予約人数','Registered / booked') ?>: <?= $row['registered']??'—' ?> / <?= $row['guest_count'] ?></p>
        <?php if($row['issues']): ?><p class="notice"><?= implode(' · ',array_map(fn($key)=>$issues[$key],$row['issues'])) ?></p><?php endif; ?>
        <?php foreach(['references','date_candidates'] as $key):if(!$row[$key])continue; ?>
          <p><?= match(true){
              $key==='date_candidates'=>$issues['date'],
              count($row['references'])>1 && $row['status']==='matched'=>desk_text('分开登记','分割登録','Split registrations'),
              default=>desk_text('同日期登记','同日程の登録','Same-date registrations'),
          } ?>:
          <?php foreach($row[$key] as $ref): ?>
            <a href="?view=records&amp;hotel_id=<?= $hotelId ?>&amp;q=<?= rawurlencode($ref) ?>"><?= e($ref) ?></a>
          <?php endforeach; ?></p>
        <?php endforeach; ?>
      </article>
    <?php endforeach;
    if($pages>1)desk_pages('orders','orders_page',$page,$pages,['hotel_id'=>$hotelId,'orders_day'=>$day]);
}
