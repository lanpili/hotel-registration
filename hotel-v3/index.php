<?php
require __DIR__ . '/app.php';
require_once __DIR__ . '/uploads.php';
if((int)current_hotel()['active']!==1){http_response_code(410);head('入住登记');notice(t('此酒店当前已暂停登记，请联系酒店。'),true);foot();exit;}
$reference = strtoupper(bin2hex(random_bytes(16)));
$formIssuedAt = time();
$formSignature = registration_form_signature($reference,(int)current_hotel()['id'],$formIssuedAt);
head('入住登记');
?>
<section class="hero"><h1><?= e(t('入住登记')) ?></h1><p class="muted"><?= e(rt('由代表者一次填写所有住宿者资料。')) ?></p></section>
<div id="feedback" class="notice error" hidden role="alert"></div>
<div class="notice" role="status"><p><?= e(t('草稿隐私提醒：护照文件会暂存在当前浏览器最多24小时。请勿在公共或共享电脑上使用；离开前请清除暂存。')) ?></p><span id="draftStatus"><?= e(t('登记草稿保存在当前浏览器，刷新页面可恢复。')) ?></span> <button type="button" id="clearDraft" class="secondary"><?= e(t('清除暂存')) ?></button></div>
<form id="registration" method="post" action="submit.php" enctype="multipart/form-data">
    <input type="hidden" name="reference" value="<?= e($reference) ?>"><input type="hidden" name="form_issued_at" value="<?= $formIssuedAt ?>"><input type="hidden" name="form_signature" value="<?= e($formSignature) ?>"><input type="hidden" name="lang" value="<?= e($lang) ?>"><input type="hidden" name="hotel" value="<?= e(current_hotel()['slug']) ?>">
    <section class="card"><h2><?= e(t('住宿信息')) ?></h2><div class="grid">
        <?php field('到达时间','arrival','','datetime-local',true); field('离开时间','departure','','datetime-local',true); ?>
        <?php count_field(); ?>
        <label class="field full"><span><?= e(t('备注')) ?></span><textarea name="remarks" maxlength="2000"></textarea></label>
    </div></section>
    <div id="guests"></div>
    <div class="submit-bar"><button type="submit" id="submitButton"><?= e(t('提交登记')) ?></button></div>
</form>
<template id="guestTemplate"><section class="card guest-card">
    <div class="guest-head"><h2></h2></div>
    <div class="shared-copy" hidden><button type="button" class="secondary"><?= e(rt('沿用代表者相同资料')) ?></button><p class="help"><?= e(rt('复制国籍、住址、联系方式和前后行程，不复制姓名。')) ?></p></div>
    <div class="grid">
        <?php roster_mode_field('passport_mode','',true);field('姓名','name','','text',true); ?>
        <label class="field"><span><?= e(t('国籍')) ?> <b>*</b></span><select class="nationality-picker" aria-label="<?= e(t('国籍')) ?>"><option value=""><?= e(t('请选择')) ?></option><?php foreach(nationality_catalog() as $country): ?><option value="<?= e($country[0]) ?>"><?= e($country[$lang==='zh'?1:($lang==='ja'?2:0)]) ?></option><?php endforeach; ?></select><input name="nationality" type="text" required maxlength="100" autocomplete="country-name" placeholder="<?= e(t('请输入国籍')) ?>"><small class="help"><?= e(t('可选择常见国籍，也可直接填写。')) ?></small></label>
        <label class="field"><span><?= e(t('性别')) ?> <b>*</b></span><select name="sex" required><option value=""><?= e(t('请选择')) ?></option><?php foreach(['male'=>'男','female'=>'女','other'=>'其他'] as $v=>$label): ?><option value="<?= e($v) ?>"><?= e(t($label)) ?></option><?php endforeach; ?></select></label>
        <?php field('居住地址','address','','text',true);field('联系方式','contact','','text',true);field('年龄','age','','number',true);roster_place_field('前一晚住宿地','previous_place','',true);roster_place_field('下一目的地','next_place','',true); ?>
    </div>
    <div class="guest-documents" hidden>
      <p class="help copy-note" hidden><?= e(rt('即使上传护照，也请填写此人的姓名和国籍。')) ?></p>
      <label class="field"><span><?= e(t('护照照片或PDF')) ?> <b>*</b></span><input type="file" multiple accept="image/jpeg,image/png,image/webp,application/pdf"><small class="help"><?= e(t('可一次选择多份文件。图片自动压缩至2MB以内并显示预览，PDF最大10MB。')) ?></small></label>
      <p class="upload-status help" aria-live="polite"></p><div class="file-previews"></div>
    </div>
</section></template>
<section id="success" class="card success" hidden><h1><?= e(t('登记成功')) ?></h1><p><?= e(t('感谢您的配合，信息已保存。')) ?></p><p><?= e(t('登记编号')) ?></p><p id="successReference" class="reference"></p><a class="button" href="<?= e(hotel_url(current_hotel())) ?>"><?= e(t('继续登记')) ?></a></section>
<script>
const uploadLimits=<?= json_encode(upload_limits()) ?>;
const form=document.getElementById('registration'),guestList=document.getElementById('guests'),template=document.getElementById('guestTemplate'),feedback=document.getElementById('feedback');
const copy=<?= json_encode(upload_messages()+['submitting'=>t('提交中…'),'submit'=>t('提交登记'),'network'=>t('网络错误，请重试。'),'dates'=>t('离开时间必须晚于到达时间。'),'passport'=>rt('请上传该住客自己的护照副本。'),'modeNationality'=>rt('国籍与居住及护照情况不一致，请检查这两项。'),'draftSaved'=>t('已自动暂存。'),'draftRestored'=>t('已恢复上次未完成的登记。'),'draftError'=>t('暂存失败，请检查浏览器存储空间。'),'draftCleared'=>t('已清除暂存。'),'confirmClearDraft'=>t('确定清除当前浏览器中暂存的登记内容和文件吗？'),'representative'=>t('代表者资料'),'companion'=>rt('同行者')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="assets/uploads.js?v=<?= e((string)filemtime(__DIR__.'/assets/uploads.js')) ?>"></script>
<script>
const cards=[];
const draftStatus=document.getElementById('draftStatus'),draftKey='hotel-registration:'+form.elements.hotel.value,draftTtl=24*60*60*1000;
let restoringDraft=true,draftDisabled=false,draftTimer=null,draftDbPromise=null;
function openDraftDb(){
    if(draftDbPromise)return draftDbPromise;
    draftDbPromise=new Promise((resolve,reject)=>{
        const request=indexedDB.open('hotel-registration-local-drafts',1);
        request.onupgradeneeded=()=>request.result.createObjectStore('drafts');
        request.onsuccess=()=>resolve(request.result);
        request.onerror=()=>reject(request.error||new Error('IndexedDB unavailable'));
    });
    return draftDbPromise;
}
async function readDraft(){const db=await openDraftDb();return new Promise((resolve,reject)=>{const request=db.transaction('drafts','readonly').objectStore('drafts').get(draftKey);request.onsuccess=()=>resolve(request.result||null);request.onerror=()=>reject(request.error);});}
async function writeDraft(value){const db=await openDraftDb();return new Promise((resolve,reject)=>{const tx=db.transaction('drafts','readwrite');tx.objectStore('drafts').put(value,draftKey);tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);tx.onabort=()=>reject(tx.error||new Error('Draft save aborted'));});}
async function deleteDraft(){const db=await openDraftDb();return new Promise((resolve,reject)=>{const tx=db.transaction('drafts','readwrite');tx.objectStore('drafts').delete(draftKey);tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);tx.onabort=()=>reject(tx.error||new Error('Draft delete aborted'));});}
function scheduleDraftSave(){if(restoringDraft||draftDisabled)return;clearTimeout(draftTimer);draftTimer=setTimeout(()=>saveDraft().catch(()=>{draftStatus.textContent=copy.draftError;}),450);}
async function saveDraft(){
    if(restoringDraft||draftDisabled)return;
    const active=cards.filter(entry=>!entry.card.hidden);
    const value={version:1,savedAt:Date.now(),booking:{arrival:form.elements.arrival.value,departure:form.elements.departure.value,guest_count:form.elements.guest_count.value,remarks:form.elements.remarks.value},guests:active.map(entry=>({fields:Object.fromEntries(Object.entries(entry.fields).map(([key,input])=>[key,input.value])),files:entry.uploads.snapshot()}))};
    const hasContent=Object.values(value.booking).some(text=>text!=='')||value.guests.some(guest=>Object.values(guest.fields).some(text=>text!=='')||guest.files.length>0);
    if(!hasContent){await deleteDraft();return;}
    await writeDraft(value);draftStatus.textContent=copy.draftSaved;
}
async function restoreDraft(){
    try{
        const draft=await readDraft();
        if(!draft)return;
        if(draft.version!==1||!Number.isFinite(draft.savedAt)||Date.now()-draft.savedAt>draftTtl){await deleteDraft();return;}
        restoringDraft=true;
        for(const key of ['arrival','departure','guest_count','remarks'])if(typeof draft.booking?.[key]==='string')form.elements[key].value=draft.booking[key];
        syncGuests();
        for(let index=0;index<Math.min(cards.length,draft.guests?.length||0);index++){
            const entry=cards[index],saved=draft.guests[index];
            for(const [key,input] of Object.entries(entry.fields))if(typeof saved.fields?.[key]==='string')input.value=saved.fields[key];
            entry.sync(index<Number(form.elements.guest_count.value||1));
            if(Array.isArray(saved.files)&&saved.files.length)await entry.uploads.restore(saved.files);
        }
        draftStatus.textContent=copy.draftRestored;
    }catch(error){draftStatus.textContent=copy.draftError;}
    finally{restoringDraft=false;}
}
function makeCard(index){
    const card=template.content.firstElementChild.cloneNode(true), fields={};
    const docs=card.querySelector('.guest-documents'),file=docs.querySelector('input');
    const nationalityPicker=card.querySelector('.nationality-picker');
    card.querySelector('h2').textContent=index ? copy.companion+' '+index : copy.representative;
    for(const input of card.querySelectorAll('[name]')){
        const key=input.name;fields[key]=input;input.name=`guests[${index}][${key}]`;
        if(key==='age'){input.min='0';input.max='120';}
    }
    function syncNationalityPicker(){
        const value=fields.nationality.value.trim().toLocaleLowerCase();
        const option=Array.from(nationalityPicker.options).find(option=>option.value&&(option.value.toLocaleLowerCase()===value||option.textContent.trim().toLocaleLowerCase()===value));
        nationalityPicker.value=option?option.value:'';
    }
    nationalityPicker.addEventListener('change',()=>{if(nationalityPicker.value){fields.nationality.value=nationalityPicker.value;fields.nationality.dispatchEvent(new Event('input',{bubbles:true}));}});
    fields.nationality.addEventListener('input',syncNationalityPicker);
    const uploads=createHotelUploads(file,docs.querySelector('.file-previews'),docs.querySelector('.upload-status'));
    const share=card.querySelector('.shared-copy');share.hidden=index===0;
    share.querySelector('button').addEventListener('click',()=>{
        for(const key of ['nationality','address','contact','previous_place','next_place'])fields[key].value=cards[0].fields[key].value;
        syncNationalityPicker();
        scheduleDraftSave();
    });
    function sync(show){
        card.hidden=!show;
        const passport=fields.passport_mode.value==='copy';
        docs.hidden=!passport;
        card.querySelector('.copy-note').hidden=index===0;
        for(const [key,input] of Object.entries(fields)){
            input.disabled=!show;
        }
        syncNationalityPicker();
    }
    fields.passport_mode.addEventListener('change',()=>sync(!card.hidden));
    guestList.append(card);
    return {card,fields,uploads,sync,index};
}
function syncGuests(){
    const count=Number(form.elements.guest_count.value)||1;
    while(cards.length<count)cards.push(makeCard(cards.length));
    cards.forEach((entry,index)=>entry.sync(index<count));
}
form.elements.guest_count.addEventListener('change',syncGuests);
syncGuests();
form.addEventListener('input',scheduleDraftSave);
form.addEventListener('change',scheduleDraftSave);
window.addEventListener('hotel-uploads-updated',scheduleDraftSave);
window.addEventListener('pagehide',()=>{if(restoringDraft||draftDisabled)return;clearTimeout(draftTimer);saveDraft().catch(()=>{});});
document.getElementById('clearDraft').addEventListener('click',async()=>{if(!confirm(copy.confirmClearDraft))return;clearTimeout(draftTimer);try{await deleteDraft();draftStatus.textContent=copy.draftCleared;}catch(error){draftStatus.textContent=copy.draftError;}});
const submitButton=document.getElementById('submitButton');
submitButton.disabled=true;
restoreDraft().finally(()=>{submitButton.disabled=false;});
form.addEventListener('submit',async event=>{event.preventDefault();feedback.hidden=true;const button=document.getElementById('submitButton');const arrival=form.elements.arrival.value,departure=form.elements.departure.value;
if(departure<=arrival){feedback.textContent=copy.dates;feedback.hidden=false;return;}
 for(const entry of cards){if(entry.card.hidden)continue;if(entry.fields.passport_mode.value==='copy'&&entry.fields.nationality.value==='Japan'){feedback.textContent=entry.card.querySelector('h2').textContent+'：'+copy.modeNationality;feedback.hidden=false;entry.fields.nationality.focus();entry.card.scrollIntoView({behavior:'smooth',block:'center'});return;}}
const groups=cards.filter(entry=>!entry.card.hidden&&entry.fields.passport_mode.value==='copy');
for(const {uploads,card} of groups){
    if(!uploads.ready()||!uploads.files().length){feedback.textContent=uploads.ready()?copy.passport:copy.pending;feedback.hidden=false;card.scrollIntoView({block:'center'});return;}
}
const allFiles=groups.flatMap(entry=>entry.uploads.files());
if(allFiles.length>uploadLimits.count||allFiles.reduce((sum,file)=>sum+file.size,0)>uploadLimits.total){feedback.textContent=copy.limit;feedback.hidden=false;feedback.scrollIntoView({block:'center'});return;}
button.disabled=true;button.textContent=copy.submitting;
 try{const data=new FormData(form);data.set('upload_count',String(allFiles.length));for(const {index,uploads} of groups)for(const file of uploads.files())data.append(`documents[${index}][]`,file,file.name);const response=await fetch(form.action,{method:'POST',body:data});const result=await response.json();if(!response.ok||!result.ok)throw new Error(result.error||copy.network);draftDisabled=true;clearTimeout(draftTimer);await deleteDraft().catch(()=>{});document.getElementById('successReference').textContent=result.reference;document.getElementById('success').hidden=false;form.hidden=true;document.querySelector('.hero').hidden=true;window.scrollTo({top:0,behavior:'smooth'});}catch(error){feedback.textContent=error.message||copy.network;feedback.hidden=false;feedback.scrollIntoView({behavior:'smooth',block:'center'});}finally{button.disabled=false;button.textContent=copy.submit;}});
</script>
<?php foot(); ?>
