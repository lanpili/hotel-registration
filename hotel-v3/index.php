<?php
require __DIR__ . '/app.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/guest_messages.php';
$guestText=guest_messages();
if((int)current_hotel()['active']!==1){
    http_response_code(410);
    head('入住登记');
    notice(t('此酒店当前已暂停登记，请联系酒店。'),true);
    ?>
    <script>
    // Paused pages have no form or guest.js. Remember only a manual switch before navigation.
    for(const link of document.querySelectorAll('.guest-site .languages a')){
        link.addEventListener('click',event=>{
            if(event.defaultPrevented||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||event.button!==0)return;
            const code=new URL(link.href).searchParams.get('lang');
            if(!['zh','zh-TW','ko','ja','en'].includes(code))return;
            const path=new URL('.',location.href).pathname;
            try{document.cookie=`hotel_guest_lang=${code}; Path=${path}; Max-Age=15552000; SameSite=Lax`+
                (location.protocol==='https:'?'; Secure':'');}catch{/* The link still carries the language. */}
        });
    }
    </script>
    <?php
    foot();
    exit;
}
$reference = strtoupper(bin2hex(random_bytes(16)));
$formIssuedAt = time();
$formSignature = registration_form_signature($reference,(int)current_hotel()['id'],$formIssuedAt);
head('入住登记');
?>
<link rel="stylesheet" href="assets/guest.css?v=<?= e((string)filemtime(__DIR__.'/assets/guest.css')) ?>">
<section class="hero"><h1><?= e(t('入住登记')) ?></h1><p class="muted"><?= e(rt('由代表者一次填写所有住宿者资料。')) ?></p></section>
<div id="feedback" class="notice error" hidden role="alert"></div>
<div class="notice" id="draftBox">
    <p><?= e($guestText['privacy']) ?></p>
    <label class="check"><input id="saveFiles" type="checkbox" autocomplete="off"><?= e($guestText['saveFiles']) ?></label>
    <button type="button" id="checkReceipt" hidden><?= e($guestText['checkReceipt']) ?></button>
    <span id="draftStatus" role="status"></span> <button type="button" id="clearDraft" class="secondary"><?= e(t('清除暂存')) ?></button>
</div>
<form id="registration" novalidate method="post" action="submit.php" enctype="multipart/form-data">
    <input type="hidden" name="reference" value="<?= e($reference) ?>"><input type="hidden" name="form_issued_at" value="<?= $formIssuedAt ?>"><input type="hidden" name="form_signature" value="<?= e($formSignature) ?>"><input type="hidden" name="lang" value="<?= e($lang) ?>"><input type="hidden" name="hotel" value="<?= e(current_hotel()['slug']) ?>">
    <section class="card"><h2><?= e(t('住宿信息')) ?></h2><div class="grid">
        <?php field('到达时间','arrival','','datetime-local',true); field('离开时间','departure','','datetime-local',true); ?>
        <?php count_field(); ?>
        <label class="field full"><span><?= e(t('备注')) ?></span><textarea name="remarks" maxlength="2000"></textarea></label>
    </div></section>
    <div class="guest-overview" role="status">
        <strong id="guestProgress"></strong>
        <span id="uploadTotal"></span>
    </div>
    <div id="guests"></div>
    <div class="submit-bar"><button type="submit" id="submitButton"><?= e(t('提交登记')) ?></button></div>
</form>
<template id="guestTemplate"><details class="card guest-card" open>
    <summary><span class="guest-title"></span> <span class="guest-state"></span></summary>
    <div class="shared-copy" hidden><button type="button" class="secondary"><?= e(rt('沿用代表者相同资料')) ?></button><p class="help"><?= e(rt('复制国籍、住址、联系方式和前后行程，不复制姓名。')) ?></p></div>
    <div class="grid">
        <?php roster_mode_field('passport_mode','',true);field('姓名','name','','text',true); ?>
        <label class="field"><span><?= e(t('国籍')) ?> <b>*</b></span><select class="nationality-picker" aria-label="<?= e(t('国籍')) ?>"><option value=""><?= e(t('请选择')) ?></option><?php foreach(nationality_catalog() as $country): ?><option value="<?= e($country[0]) ?>"><?= e(nationality_label($country[0])) ?></option><?php endforeach; ?></select><input name="nationality" type="text" required maxlength="100" autocomplete="country-name" placeholder="<?= e(t('请输入国籍')) ?>"><small class="help"><?= e(t('可选择常见国籍，也可直接填写。')) ?></small></label>
        <label class="field"><span><?= e(t('性别')) ?> <b>*</b></span><select name="sex" required><option value=""><?= e(t('请选择')) ?></option><?php foreach(['male'=>'男','female'=>'女','other'=>'其他'] as $v=>$label): ?><option value="<?= e($v) ?>"><?= e(t($label)) ?></option><?php endforeach; ?></select></label>
        <?php field('居住地址','address','','text',true);field('联系方式','contact','','text',true);field('年龄','age','','number',true);roster_place_field('前一晚住宿地','previous_place','',true);roster_place_field('下一目的地','next_place','',true); ?>
    </div>
    <div class="guest-documents" hidden>
      <p class="help copy-note" hidden><?= e(rt('即使上传护照，也请填写此人的姓名和国籍。')) ?></p>
      <label class="field"><span><?= e(t('护照照片或PDF')) ?> <b>*</b></span><input type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf"><small class="help"><?= e(t('可一次选择多份文件。图片自动压缩至2MB以内并显示预览，PDF最大10MB。')) ?></small></label>
      <p class="reselect" hidden></p>
      <p class="upload-status help" aria-live="polite"></p><div class="file-previews"></div>
    </div>
</details></template>
<section id="success" class="card success" hidden><h1><?= e(t('登记成功')) ?></h1><p><?= e(t('感谢您的配合，信息已保存。')) ?></p><p><?= e(t('登记编号')) ?></p><p id="successReference" class="reference"></p><button type="button" id="saveReceipt"><?= e($guestText['saveReceipt']) ?></button> <a class="button" href="<?= e(hotel_url(current_hotel())) ?>"><?= e(t('继续登记')) ?></a></section>
<script>
const uploadLimits=<?= json_encode(upload_limits()) ?>;
const form=document.getElementById('registration'),guestList=document.getElementById('guests'),template=document.getElementById('guestTemplate'),feedback=document.getElementById('feedback');
const copy=<?= json_encode($guestText+upload_messages()+['hotelName'=>current_hotel()['name'],'referenceLabel'=>t('登记编号'),'guestCount'=>t('入住人数'),'submitting'=>t('提交中…'),'submit'=>t('提交登记'),'required'=>t('请填写所有必填项。'),'dates'=>t('离开时间必须晚于到达时间。'),'passport'=>rt('请上传该住客自己的护照副本。'),'modeNationality'=>rt('国籍与居住及护照情况不一致，请检查这两项。'),'draftSaved'=>t('已自动暂存。'),'draftRestored'=>t('已恢复上次未完成的登记。'),'draftError'=>t('暂存失败，请检查浏览器存储空间。'),'draftCleared'=>t('已清除暂存。'),'confirmClearDraft'=>t('确定清除当前浏览器中暂存的登记内容和文件吗？'),'representative'=>t('代表者资料'),'companion'=>rt('同行者')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="assets/uploads.js?v=<?= e((string)filemtime(__DIR__.'/assets/uploads.js')) ?>"></script>
<script src="assets/guest.js?v=<?= e((string)filemtime(__DIR__.'/assets/guest.js')) ?>"></script>
<?php foot(); ?>