<?php
declare(strict_types=1);

function backup_panel(): void {
    backup_gc();
    $s=backup_capacity();
    $mb=static fn($bytes)=>number_format($bytes/BACKUP_MIB,2).' MiB';
    $tr=static fn($zh,$ja,$en)=>e(backup_text($zh,$ja,$en));
    $state=$_SESSION['backup_transfer']??null;
    if($state&&!is_file($state['path'])){backup_clear();$state=null;}
    $sodium=backup_sodium();
    $form='<form method="post" action="admin.php?view=backup">'.csrf_field();
    $pass='<input type="password" name="passphrase" autocomplete="new-password" maxlength="256">';
    ?>
<section class="card">
<h2><?= $tr('完整 ZIP 备份','完全 ZIP バックアップ','Full ZIP backup') ?></h2>
<p class="notice"><?= $tr('ZIP 未加密，含证件和有效邀请链接。请仅存放在安全的非公开位置。','ZIP は非暗号化です。本人確認書類と有効な招待リンクが含まれます。非公開の安全な場所に保存してください。','ZIP files are not encrypted. They include identity documents and active invitation links. Store them privately and securely.') ?></p>
<?= $form ?><button name="action" value="backup_extra_now" <?= !$s['ok']?'disabled':'' ?>><?= $tr('立即备份到服务器','今すぐサーバーに保存','Back up now on server') ?></button></form>
<?php $warning=auto_backup_warning();if($warning==='failed'): ?>
<p class="notice error" role="alert"><?= e(t('自动备份失败，请检查服务器空间和权限。')) ?></p>
<?php elseif($warning==='overdue'): ?>
<p class="notice error" role="alert"><?= $tr('本周期尚无成功的自动备份，可能已逾期。请检查定时任务和最近的备份。','今期の自動バックアップが確認できません。期限を過ぎている可能性があります。定期実行の設定と最新のバックアップをご確認ください。','Automatic backup may be overdue. No successful backup was recorded for this period. Check the scheduled task and the latest backup.') ?></p>
<?php endif; ?>
<details <?= $s['warn']?'open':'' ?>><summary><?= $tr('容量与限制','容量と上限','Capacity and limits') ?></summary>
<p><?= $tr('解压后总量','展開後','Expanded') ?>: <?= $mb($s['total']) ?> / 512 MiB · SQLite: <?= $mb($s['db']) ?> / 64 MiB</p>
<p><?= $tr('附件','添付ファイル','Documents') ?>: <?= $s['files'] ?> / <?= BACKUP_MAX_FILES ?> · <?= $tr('每份最多','1件あたり最大','Per file') ?> 10 MiB</p>
<p><?= $tr('磁盘可用','ディスク空き','Disk free') ?>: <?= $s['free']===false?'—':$mb($s['free']) ?> · <?= $tr('PHP 单次上传预算','PHP の1回の送信上限（目安）','PHP upload budget per request') ?>: <?= $mb($s['upload']) ?></p>
<?php if(!$s['upload']): ?>
<p class="notice error"><?= $tr('PHP 上传已禁用或请求上限过低，请使用服务器副本恢复。','PHP のアップロードが無効、または上限が低すぎます。サーバーのコピーを使用してください。','PHP uploads are disabled or the request limit is too low. Use a server copy instead.') ?></p>
<?php elseif($s['total']>$s['upload']): ?>
<p class="notice"><?= $tr('备份可能超过单次上传限制。恢复时请使用下方分块上传。','1回の送信上限を超える可能性があります。復元時は下の分割送信を利用してください。','The backup may exceed the single upload limit. Use chunked upload below to restore it.') ?></p>
<?php endif; ?>
<?php if(!$s['ok'])notice(backup_limit_error()->getMessage(),true);
elseif($s['warn'])notice(backup_text('接近备份上限或磁盘空间有限，请尽快检查并保存副本。','上限間近または空き容量が不足しています。確認し、早めにコピーを保存してください。','Near a backup limit or low disk space. Check capacity and save a copy soon.'),true); ?>
</details>
</section>
<section class="card" id="backup-history"><h2><?= $tr('备份历史','バックアップ履歴','Backup history') ?></h2>
<p class="help"><?= $tr('仅自动备份按份数轮换。手动和恢复前副本需自行删除。','自動保存のみ世代管理されます。手動・復元前のコピーは手動で削除してください。','Retention applies only to automatic backups. Manual and pre-restore copies remain until deleted.') ?></p>
<?php $saved=backup_history();if(!$saved): ?><p><?= $tr('暂无备份','まだありません','No backups yet') ?></p><?php endif; ?>
<?php foreach($saved as $archive):
    $name=$archive['name'];
    $type=str_starts_with($name,'auto-')?$tr('自动','自動','Automatic'):(str_starts_with($name,'manual-')?$tr('手动','手動','Manual'):$tr('恢复前','復元前','Pre-restore'));
?>
<div style="overflow-wrap:anywhere"><strong><?= $type ?></strong> · <?= e($name) ?> · <?= $mb($archive['size']) ?></div>
<?= $form ?><input type="hidden" name="saved" value="<?= e($name) ?>"><div class="actions">
<button class="secondary" name="action" value="backup_extra_saved_download"><?= e(t('下载')) ?></button>
<button class="secondary" name="action" value="backup_extra_saved_check"><?= $tr('恢复预检','復元前の確認','Check before restore') ?></button>
</div></form>
<details><summary><?= $tr('删除副本','コピーを削除','Delete copy') ?></summary>
<?= $form ?><input type="hidden" name="saved" value="<?= e($name) ?>">
<label><input type="checkbox" required name="confirm_delete" value="1"> <?= $tr('永久删除','完全に削除','Permanently delete') ?> <?= e($name) ?></label>
<button class="danger" name="action" value="backup_extra_saved_delete"><?= $tr('确认删除','削除を確定','Confirm deletion') ?></button></form></details>
<?php endforeach; ?></section>
<section class="card" id="backup-transfer">
<h2><?= $tr('下载 ZIP','ZIP をダウンロード','Download ZIP') ?></h2>
<?= $form ?><input type="hidden" name="action" value="backup_extra_create">
<label class="field"><?= $tr('分卷大小','分割サイズ','Volume size') ?><select name="volume"><option value="0"><?= $tr('单文件','単一ファイル','Single file') ?></option><?php foreach([1,8,32,64] as $size): ?><option value="<?= $size ?>"><?= $size ?> MiB</option><?php endforeach; ?></select></label>
<button <?= !$s['ok']?'disabled':'' ?>><?= $tr('生成备份','作成','Create backup') ?></button></form>
<?php if($state&&$state['kind']==='export'):
    $count=(int)ceil($state['size']/$state['part']); ?>
<h3><?= $tr('请下载所有分卷并保留原文件名','すべての分割ファイルを元の名前で保存してください','Download every volume without renaming') ?></h3>
<p style="overflow-wrap:anywhere">SHA-256: <?= e($state['sha256']) ?></p>
<?= $form ?><input type="hidden" name="action" value="backup_extra_part"><input type="hidden" name="id" value="<?= e($state['id']) ?>"><div class="actions">
<?php for($i=1;$i<=$count;$i++): ?><button class="secondary" name="index" value="<?= $i ?>"><?= $i ?> / <?= $count ?></button><?php endfor; ?></div></form>
<?php elseif($state&&$state['kind']==='checked'): ?>
<h3><?= $tr('已通过预检，尚未恢复','確認済み・未復元','Checked, not yet restored') ?></h3>
<?php $info=$state['info']; ?>
<p><?= $tr('校验通过','検証済み','Verified') ?> · <?= e($info['created_at']?:'—') ?> · <?= $tr('版本','バージョン','Version') ?>: <?= e($info['version']?:'—') ?></p>
<p><?= $tr('酒店','ホテル','Hotels') ?>: <?= $info['hotels'] ?> · <?= $tr('登记记录','登録記録','Records') ?>: <?= $info['records'] ?> · <?= $tr('附件','添付ファイル','Documents') ?>: <?= $info['files'] ?></p>
<p>Schema <?= $state['info']['schema'] ?> · <?= $mb($state['info']['total']) ?></p>
<p class="notice"><?= $tr('仅恢复可信来源。系统先保存当前副本。新备份会恢复当时的邀请链接，旧备份将重新生成链接。迁移后请核对新网址并重新授权外部服务。','信頼できるファイルのみ復元してください。復元前に現在のデータを保存します。旧形式では招待リンクを再発行し、新形式では保存時のリンクに戻します。移行後は URL を確認し外部サービスを再認証してください。','Restore only trusted archives. A safety copy is saved first. New backups restore invitation links as of the snapshot; legacy links are reissued. After migration, check the new URL and reconnect external services.') ?></p>
<?= $form ?><input type="hidden" name="action" value="backup_extra_restore"><input type="hidden" name="id" value="<?= e($state['id']) ?>">
<?php if($state['encrypted']): ?><label class="field"><?= $tr('再次输入备份密码','パスワードを再入力','Re-enter backup password') ?><?= $pass ?></label><?php endif; ?>
<label><input required type="checkbox" name="confirm" value="1"> <?= $tr('确认覆盖当前资料。请用备份内的账号重新登录。','現在のデータを上書きし、バックアップのアカウントで再ログインします。','Overwrite current data and sign in again with the restored account.') ?></label>
<div class="actions"><button class="danger"><?= e(t('恢复')) ?></button></div></form>
<?php endif; if($state): ?>
<?= $form ?><button class="secondary" name="action" value="backup_extra_cancel"><?= $tr('删除暂存文件','一時ファイルを削除','Remove staged file') ?></button></form>
<?php endif; ?>
</section>
<section class="card"><h2><?= $tr('恢复 ZIP、旧版 HBK 或全部分卷','ZIP・旧 HBK・全分割ファイルの復元','Restore ZIP, legacy HBK or all volumes') ?></h2>
<p class="help"><?= $tr('一次选择同一组全部分卷。自动分块上传后先校验，不会立即覆盖。','同じ組の全ファイルをまとめて選択してください。小分けに送信し、上書き前に検証します。','Select all volumes from one set together. Files upload in chunks for validation before any overwrite.') ?></p>
<form id="backup-upload" method="post" action="admin.php?view=backup"><?= csrf_field() ?>
<input type="hidden" name="action" value="backup_extra_check"><input type="hidden" name="id" value="">
<input type="file" multiple required>
<?php if($sodium): ?><details><summary><?= $tr('旧版 HBK 密码','旧 HBK パスワード','Legacy HBK password') ?></summary><label class="field">HBK <?= $pass ?></label></details>
<?php else: ?><p><?= $tr('旧版 HBK 需要 PHP Sodium。','旧 HBK には PHP Sodium が必要です。','Legacy HBK requires PHP Sodium.') ?></p><?php endif; ?>
<button disabled><?= $tr('上传并预检','送信して確認','Upload and check') ?></button> <output aria-live="polite"></output>
<noscript><?= $tr('分块上传需要 JavaScript。','分割送信には JavaScript が必要です。','Chunked upload requires JavaScript.') ?></noscript></form>
<script>
(()=>{
    const form=document.getElementById('backup-upload'),button=form.querySelector('button'),status=form.querySelector('output');
    const chunkSize=<?= min($s['upload'],4*BACKUP_MIB) ?>,limit=<?= BACKUP_TRANSPORT ?>;
    const failure=<?= json_encode(backup_text('上传失败，请检查分卷、服务器限制和登录状态。','分割ファイル、サーバー上限、ログイン状態をご確認ください。','Upload failed. Check volumes, server limits and sign-in.')) ?>;
    if(!chunkSize){status.textContent=failure;return;}
    button.disabled=false;
    form.addEventListener('submit',async event=>{
        event.preventDefault();button.disabled=true;
        try{
            const input=form.querySelector('[type=file]');
            const files=[...input.files].sort((a,b)=>a.name<b.name?-1:a.name>b.name?1:0);
            let sha='',total=0,id='',offset=0;
            for(const [i,file] of files.entries()){
                const part=/^hotel-([a-f0-9]{64})\.(zip|hbk)\.(\d{4})-of-(\d{4})$/.exec(file.name);
                if(part){
                    if(+part[3]!==i+1||+part[4]!==files.length||(i&&part[1]!==sha))throw Error();
                    sha=part[1];
                }else if(files.length!==1)throw Error();
                total+=file.size;if(!file.size||total>limit)throw Error();
            }
            for(const file of files)for(let start=0;start<file.size;start+=chunkSize){
                const data=new FormData(),chunk=file.slice(start,start+chunkSize);
                for(const [k,v] of Object.entries({action:'backup_extra_chunk',csrf:form.elements.csrf.value,id,offset,total,sha256:sha}))data.append(k,v);
                data.append('backup',chunk,'volume.bin');
                const r=await fetch(form.getAttribute('action'),{method:'POST',body:data,credentials:'same-origin'});
                if(!r.ok)throw Error();
                const reply=await r.json();offset+=chunk.size;
                if(reply.offset!==offset||!reply.id||(id&&reply.id!==id))throw Error();
                id=reply.id;status.textContent=Math.floor(offset/total*100)+'%';
            }
            form.elements.namedItem('id').value=id;form.submit();
        }catch(error){status.textContent=failure;button.disabled=false;}
    });
})();
</script>
</section>
<?php
}