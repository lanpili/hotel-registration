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
<h2><?= $tr('备份容量预检','バックアップ容量の確認','Backup capacity') ?></h2>
<?php $warning=auto_backup_warning();if($warning==='failed'): ?>
<p class="notice error" role="alert"><?= e(t('自动备份失败，请检查服务器空间和权限。')) ?></p>
<?php elseif($warning==='overdue'): ?>
<p class="notice error" role="alert"><?= $tr('本周期尚无成功的自动备份，可能已逾期。请检查定时任务和最近的备份。','今期の自動バックアップが確認できません。期限を過ぎている可能性があります。定期実行の設定と最新のバックアップをご確認ください。','Automatic backup may be overdue. No successful backup was recorded for this period. Check the scheduled task and the latest backup.') ?></p>
<?php endif; ?>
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
<p class="notice"><?= $tr('恢复后所有旧邀请链接失效。请核对订单后重新发送新链接。','復元すると以前の招待リンクはすべて無効になります。予約を確認し、新しいリンクを再送してください。','Restoring invalidates all previous invitation links. Verify reservations before sending new links.') ?></p>
<p class="help"><?= $tr('分卷只能解决传输限制，不会提高解压上限。恢复还需容纳当前数据的安全副本。','分割は転送用です。展開上限は変わりません。復元前の安全コピー用の空き容量も必要です。','Volumes address transfer limits only. Restore also needs space for a safety copy of current data.') ?></p>
</section>
<?php $saved=array_merge(backup_saved_list(true),auto_backup_list()); if($saved): ?>
<section class="card"><h2><?= $tr('恢复前副本与自动备份','復元前コピー・自動バックアップ','Pre-restore and automatic copies') ?></h2>
<p class="help"><?= $tr('恢复前的副本不参与自动轮换。请监控磁盘空间。','復元前のコピーは自動削除されません。空き容量をご確認ください。','Pre-restore copies are not rotated. Monitor disk space.') ?></p>
<?= $form ?><label class="field"><?= $tr('服务器上的明文 ZIP','サーバーの平文 ZIP','Unencrypted ZIP on server') ?><select name="saved">
<?php foreach($saved as $archive): ?><option value="<?= e($archive['name']) ?>"><?= e($archive['name']) ?> · <?= $mb($archive['size']) ?></option><?php endforeach; ?>
</select></label><div class="actions"><button name="action" value="backup_extra_saved_check"><?= $tr('恢复预检','復元前の確認','Check before restore') ?></button>
<button class="secondary" name="action" value="backup_extra_saved_download"><?= e(t('下载')) ?></button></div></form></section>
<?php endif; ?>
<section class="card" id="backup-transfer">
<h2><?= $tr('加密与分卷下载','暗号化・分割ダウンロード','Encryption and split downloads') ?></h2>
<p class="help"><?= $tr('在有效会话内完成。开始新传输将替换暂存文件，闲置约一小时后可被清理。','セッション中に完了してください。新しい転送で一時ファイルは置き換わり、約1時間後に削除対象になります。','Finish in this session. New transfers replace staged files; cleanup can remove them after one hour.') ?></p>
<?php if(!$sodium)notice(backup_text('加密与解密需要 PHP Sodium。','暗号化・復号には PHP Sodium が必要です。','Encryption and decryption require PHP Sodium.'),true); ?>
<?= $form ?><input type="hidden" name="action" value="backup_extra_create">
<div class="grid"><label class="field"><?= $tr('下载格式','ダウンロード形式','Download format') ?>
<select name="encrypt"><?php if($sodium): ?><option value="1"><?= $tr('加密','暗号化','Encrypted') ?> .hbk (Sodium)</option><?php endif; ?><option value="0"><?= $tr('未加密 ZIP','暗号化なし ZIP','Unencrypted ZIP') ?></option></select></label>
<label class="field"><?= $tr('分卷大小','分割サイズ','Volume size') ?><select name="volume"><option value="0"><?= $tr('单文件','単一ファイル','Single file') ?></option><?php foreach([1,8,32,64] as $size): ?><option value="<?= $size ?>"><?= $size ?> MiB</option><?php endforeach; ?></select></label>
<?php if($sodium): ?><label class="field"><?= $tr('加密密码（至少 12 位）','暗号化パスワード（12文字以上）','Encryption password (12+ characters)') ?><?= $pass ?></label><label class="field"><?= $tr('重复密码','再入力','Repeat password') ?><input type="password" name="repeat" autocomplete="new-password" maxlength="256"></label><?php endif; ?></div>
<p class="help"><?= $tr('密码遗失无法恢复。仅加密本次下载，自动和恢复前的副本仍为明文 ZIP。','パスワードを忘れると復元できません。暗号化は今回の取得のみで、自動・復元前コピーは平文 ZIP です。','Lost passwords cannot be recovered. Only this download is encrypted; automatic and pre-restore copies remain plain ZIP files.') ?></p>
<button <?= !$s['ok']?'disabled':'' ?>><?= $tr('生成备份','作成','Create backup') ?></button></form>
<?php if($state&&$state['kind']==='export'):
    $count=(int)ceil($state['size']/$state['part']); ?>
<h3><?= $tr('请下载所有分卷并保留原文件名','すべての分割ファイルを元の名前で保存してください','Download every volume without renaming') ?></h3>
<p style="overflow-wrap:anywhere">SHA-256: <?= e($state['sha256']) ?></p>
<?= $form ?><input type="hidden" name="action" value="backup_extra_part"><input type="hidden" name="id" value="<?= e($state['id']) ?>"><div class="actions">
<?php for($i=1;$i<=$count;$i++): ?><button class="secondary" name="index" value="<?= $i ?>"><?= $i ?> / <?= $count ?></button><?php endfor; ?></div></form>
<?php elseif($state&&$state['kind']==='checked'): ?>
<h3><?= $tr('已通过预检，尚未恢复','確認済み・未復元','Checked, not yet restored') ?></h3>
<p>Schema <?= $state['info']['schema'] ?> · <?= $mb($state['info']['total']) ?> · <?= $tr('附件','添付ファイル','Documents') ?>: <?= $state['info']['files'] ?></p>
<?= $form ?><input type="hidden" name="action" value="backup_extra_restore"><input type="hidden" name="id" value="<?= e($state['id']) ?>">
<?php if($state['encrypted']): ?><label class="field"><?= $tr('再次输入备份密码','パスワードを再入力','Re-enter backup password') ?><?= $pass ?></label><?php endif; ?>
<label><input required type="checkbox" name="confirm" value="1"> <?= $tr('确认覆盖当前资料。请用备份内的账号重新登录。','現在のデータを上書きし、バックアップのアカウントで再ログインします。','Overwrite current data and sign in again with the restored account.') ?></label>
<div class="actions"><button class="danger"><?= e(t('恢复')) ?></button></div></form>
<?php endif; if($state): ?>
<?= $form ?><button class="secondary" name="action" value="backup_extra_cancel"><?= $tr('删除暂存文件','一時ファイルを削除','Remove staged file') ?></button></form>
<?php endif; ?>
</section>
<section class="card"><h2><?= $tr('恢复 ZIP、加密文件或全部分卷','ZIP・暗号化ファイル・全分割ファイルの復元','Restore ZIP, encrypted file or all volumes') ?></h2>
<p class="help"><?= $tr('一次选择同一组全部分卷。自动分块上传后先校验，不会立即覆盖。','同じ組の全ファイルをまとめて選択してください。小分けに送信し、上書き前に検証します。','Select all volumes from one set together. Files upload in chunks for validation before any overwrite.') ?></p>
<form id="backup-upload" method="post" action="admin.php?view=backup"><?= csrf_field() ?>
<input type="hidden" name="action" value="backup_extra_check"><input type="hidden" name="id" value="">
<input type="file" multiple required>
<label class="field"><?= $tr('仅加密备份需要密码','暗号化ファイルのみパスワードが必要です','Password for encrypted backups only') ?><?= $pass ?></label>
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
