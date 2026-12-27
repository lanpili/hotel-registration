<?php
define('GUEST_ENTRY',basename(__FILE__));
require __DIR__ . '/app.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/guest_messages.php';
$guestText=guest_messages();
$partyView=($invitation&&!$isDemo)?party_view($invitation):null;
$submitUrl='submit.php'.($isDemo?'?demo='.$_GET['demo']:'');
$continueUrl=hotel_url(current_hotel());
if($invitation){
    $scope=($isDemo?'sandbox:':'hotel-registration:').current_hotel()['slug'].':'.hash('sha256',$_GET[$linkKey].':'.$invitation['revision']);
}
if($partyView!==null){
    $guestText+=party_guest_messages()+['ageRange'=>t('年龄应为0到120。'),'dateInput'=>t('请选择完整的到达和离开时间。')];
    $limit=10;
    $selectedCount=(int)$partyView['guest_count'];
    $intro=$guestText['partyIntro'];
}elseif($invitation){
    $continueUrl='?'.http_build_query([$linkKey=>$_GET[$linkKey],'lang'=>$lang]);
    $registered=invitation_progress((int)$invitation['id']);
    $total=(int)$invitation['guest_count'];
    $remaining=max(0,$total-max($registered,invitation_occupied((int)$invitation['id'])));
    $selectedCount=$limit=min(10,$remaining);
    $intro=$guestText[$remaining?'split':'full'];
}else $intro=rt('由代表者一次填写所有住宿者资料。');
function guest_static_footer(): never {
    ?>
    <script>
    if(!new URL(location.href).searchParams.has('demo'))
    // Static pages do not load guest.js. Remember only a manual switch before navigation.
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
if((int)current_hotel()['active']!==1){
    http_response_code(410);
    head('入住登记');
    notice(t('此酒店当前已暂停登记，请联系酒店。'),true);
    guest_static_footer();
}
head('入住登记');
?>
<link rel="stylesheet" href="assets/guest.css?v=<?= e((string)filemtime(__DIR__.'/assets/guest.css')) ?>">
<?php if($isDemo)notice(sandbox_warning()); ?>
<?php if(!empty($partyView['locked'])): ?>
<section class="card success"><h1><?= e(t('登记成功')) ?></h1>
    <p id="partyProgress" role="status"><?= e(strtr($guestText['partyLocked'],['{count}'=>$selectedCount])) ?></p>
</section>
<?php guest_static_footer(); endif; ?>
<section class="hero<?= $partyView!==null?' party-hero':'' ?>"><h1><?= e(t('入住登记')) ?></h1><p class="muted"><?= e($intro) ?></p></section>
<?php if($invitation&&$partyView===null): ?>
<p class="notice" role="status" id="partyProgress"><?= e(strtr($guestText['party'],['{done}'=>$registered,'{total}'=>$total,'{left}'=>$remaining])) ?></p>
<?php if(!$remaining): ?>
<!-- A final submission may have committed just before a network interruption. -->
<p id="successReference" class="reference" role="status" hidden></p>
<script>
(async()=>{
    const key=<?= json_encode($scope.':receipt',JSON_HEX_TAG) ?>;
    const saved=JSON.parse(sessionStorage.getItem(key));
    if(!saved?.pending || Date.now()-saved.savedAt>86400000){sessionStorage.removeItem(key);return;}
    const body=new URLSearchParams({...saved.pending.token,action:'status',
        ...<?= json_encode(['hotel'=>current_hotel()['slug'],'lang'=>$lang,$linkKey=>$_GET[$linkKey]],JSON_HEX_TAG) ?>});
    const response=await fetch(<?= json_encode($submitUrl) ?>,{method:'POST',body});
    const result=await response.json();
    if(!response.ok||!result.received)return;
    const receipt=document.getElementById('successReference');
    receipt.textContent=(saved.pending.changed?<?= json_encode($guestText['conflict'],JSON_HEX_TAG) ?>:<?= json_encode(t('登记编号'),JSON_HEX_TAG) ?>)+' '+result.reference;
    receipt.hidden=false;
    sessionStorage.removeItem(key);
})().catch(()=>{}); // Keep the lookup credentials for a later reload.
</script>
<?php guest_static_footer(); endif; endif;
$reference = strtoupper(bin2hex(random_bytes(16)));
$formIssuedAt = time();
$formSignature = registration_form_signature($reference,(int)current_hotel()['id'],$formIssuedAt,$invitation);
?>
<div id="feedback" class="notice error" hidden role="alert"></div>
<div class="notice<?= $partyView!==null?' party-privacy':'' ?>" id="draftBox">
    <?php if($partyView!==null): ?>
    <p><?= e($guestText['partyPrivacy']) ?></p>
    <?php else: ?>
    <p><?= e($guestText[$invitation?'privateLink':'privacy']) ?></p>
    <?php if($invitation): ?><input id="saveFiles" type="checkbox" disabled hidden autocomplete="off">
    <?php else: ?><label class="check"><input id="saveFiles" type="checkbox" autocomplete="off"><?= e($guestText['saveFiles']) ?></label><?php endif; ?>
    <button type="button" id="checkReceipt" hidden><?= e($guestText['checkReceipt']) ?></button>
    <span id="draftStatus" role="status"></span> <button type="button" id="clearDraft" class="secondary"><?= e(t('清除暂存')) ?></button>
    <?php endif; ?>
</div>
<form id="registration"<?= $partyView!==null?' class="party-form"':'' ?><?= $invitation?' autocomplete="off" data-scope="'.e($scope).'"':'' ?> novalidate method="post" action="<?= e($submitUrl) ?>" enctype="multipart/form-data">
    <?php if($partyView!==null): ?><input type="hidden" name="party_version" value="<?= (int)$partyView['version'] ?>"><?php endif; ?>
    <?php if($invitation): ?><input type="hidden" name="<?= $linkKey ?>" value="<?= e($_GET[$linkKey]) ?>"><?php endif; ?>
    <input type="hidden" name="reference" value="<?= e($reference) ?>"><input type="hidden" name="form_issued_at" value="<?= $formIssuedAt ?>"><input type="hidden" name="form_signature" value="<?= e($formSignature) ?>"><input type="hidden" name="lang" value="<?= e($lang) ?>"><input type="hidden" name="hotel" value="<?= e(current_hotel()['slug']) ?>">
    <section class="card"><h2><?= e(t('住宿信息')) ?></h2><div class="grid">
        <?php field('到达时间','arrival',$partyView['arrival']??($invitation?$invitation['arrival'].'T16:00':''),'datetime-local',true);
              field('离开时间','departure',$partyView['departure']??($invitation?$invitation['departure'].'T11:00':''),'datetime-local',true); ?>
        <?php if(!$invitation): count_field();else: ?>
        <label class="field"><span><?= e(t('入住人数')) ?> <b>*</b></span><select name="guest_count" required>
            <?php for($n=1;$n<=$limit;$n++): ?><option value="<?= $n ?>"<?= $n===$selectedCount?' selected':'' ?>><?= $n ?> <?= e(t('人')) ?></option><?php endfor; ?>
        </select><?php if($partyView!==null): ?><small id="minimumCount" class="help" hidden><?= e($guestText['partyMinimum']) ?></small><?php endif; ?></label>
        <?php endif; ?>
        <label class="field full"><span><?= e(t('备注')) ?></span><textarea <?= $isDemo?'readonly':'' ?> name="remarks" maxlength="2000"><?= e($partyView['remarks']??'') ?></textarea></label>
    </div></section>
    <div class="guest-overview" role="status">
        <strong id="guestProgress"></strong>
        <span id="uploadTotal"></span>
    </div>
    <div id="guests"></div>
    <?php if($partyView!==null): ?><p id="duplicateWarning" class="notice" role="status" hidden><?= e($guestText['partyDuplicate']) ?></p><?php endif; ?>
    <div class="submit-bar">
        <label id="transfer" hidden><span><?= e($guestText['transfer']) ?></span>
            <progress></progress> <span class="percent"></span>
        </label>
        <?php if(!$invitation): ?><button type="button" id="saveLocal" class="secondary" hidden><?= e($guestText['saveLocal']) ?></button><?php endif; ?>
        <?php if($partyView!==null): ?>
        <span id="draftStatus" role="status"><?= $partyView['saved']?e($guestText['partySaved']):'' ?></span>
        <button type="button" id="saveParty" class="secondary"><?= e($guestText['partySave']) ?></button>
        <?php endif; ?>
        <button type="submit" id="submitButton"><?= e($partyView!==null?$guestText['partySubmit']:t('提交登记')) ?></button>
    </div>
</form>
<?php if($partyView!==null):
    // Keep the public projection explicit: never serialize stored numbers or file metadata.
    $publicKeys=array_flip(['name','passport_mode','nationality','sex','address','contact','age','previous_place','next_place','saved_files','passport_hint']);
    $publicGuests=array_map(static fn($guest)=>array_intersect_key($guest,$publicKeys),$partyView['guests']);
?>
<script id="partyGuests" type="application/json"><?= json_encode($publicGuests,JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php endif; ?>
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
      <?php if($partyView!==null): ?>
      <p class="saved-files" hidden></p>
      <p class="help"><?= e($guestText['partyEvidence']) ?></p>
      <?php endif; ?>
      <label class="field"><span><?= e(t('护照照片或PDF')) ?> <b>*</b></span><?php if(!$isDemo): ?><?php if($partyView!==null): ?><span class="party-picker"><?= e($guestText['partyPicker']) ?></span><?php endif; ?><input type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf"><?php endif; ?><small class="help"><?= e(t('可一次选择多份文件。图片自动压缩至2MB以内并显示预览，PDF最大10MB。')) ?></small></label>
      <p class="reselect" hidden></p>
      <p class="upload-status help" aria-live="polite"></p><div class="file-previews"></div>
    </div>
</details></template>
<section id="success" class="card success" hidden>
    <h1><?= e(t('登记成功')) ?></h1>
    <?php if($partyView!==null): ?><p id="partyProgress" role="status"></p>
    <?php else: ?><p><?= e(t('感谢您的配合，信息已保存。')) ?></p><?php endif; ?>
    <p><?= e(t('登记编号')) ?></p><p id="successReference" class="reference"></p>
    <button type="button" id="saveReceipt"><?= e($guestText['saveReceipt']) ?></button>
    <?php if($partyView===null): ?><a class="button" href="<?= e($continueUrl) ?>"><?= e(t('继续登记')) ?></a><?php endif; ?>
</section>
<script>
const demoPerson=<?= json_encode($isDemo?sandbox_person(0):null) ?>;
const uploadLimits=<?= json_encode(upload_limits()) ?>;
const form=document.getElementById('registration'),guestList=document.getElementById('guests'),template=document.getElementById('guestTemplate'),feedback=document.getElementById('feedback');
const copy=<?= json_encode($guestText+upload_messages()+['hotelName'=>current_hotel()['name'],'referenceLabel'=>t('登记编号'),'guestCount'=>t('入住人数'),'submitting'=>t('提交中…'),'submit'=>t('提交登记'),'required'=>t('请填写所有必填项。'),'dates'=>t('离开时间必须晚于到达时间。'),'passport'=>rt('请上传该住客自己的护照副本。'),'modeNationality'=>rt('国籍与居住及护照情况不一致，请检查这两项。'),'draftSaved'=>t('已自动暂存。'),'draftRestored'=>t('已恢复上次未完成的登记。'),'draftError'=>t('暂存失败，请检查浏览器存储空间。'),'draftCleared'=>t('已清除暂存。'),'confirmClearDraft'=>t('确定清除当前浏览器中暂存的登记内容和文件吗？'),'representative'=>t('代表者资料'),'companion'=>rt('同行者')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="assets/uploads.js?v=<?= e((string)filemtime(__DIR__.'/assets/uploads.js')) ?>"></script>
<script src="assets/guest.js?v=<?= e((string)filemtime(__DIR__.'/assets/guest.js')) ?>"></script>
<?php foot(); ?>