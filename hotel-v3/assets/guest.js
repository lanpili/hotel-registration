const cards=[], saveFiles=document.getElementById('saveFiles');
const invitationScope=form.dataset.scope;
const draftStatus=document.getElementById('draftStatus'),draftKey=invitationScope||'hotel-registration:'+form.elements.hotel.value,draftTtl=24*60*60*1000;
const tokenFields=['reference','form_issued_at','form_signature'];
const checkButton=document.getElementById('checkReceipt');
let pending=null;
// Invited guests may share a device. Never restore or persist their draft,
// just the same tab-local receipt lookup used when IndexedDB is blocked.
// Never put names, form fields or document data in Web Storage.
const receiptKey=draftKey+':receipt';
let receiptOnly=false;
async function loadLocalState(){
    let saved=null;
    try{saved=sessionStorage.getItem(receiptKey);}catch{/* IndexedDB may still work. */}
    if(!saved&&!invitationScope){
        try{return await readDraft();}catch{/* Try the per-tab store below. */}
    }
    receiptOnly=true;
    saveFiles.checked=false;
    draftStatus.textContent=invitationScope?'':copy.receiptOnly;
    if(!saved)return null;
    const item=JSON.parse(saved);
    return {version:2,savedAt:item.savedAt,pending:item.pending,guests:[]};
}
let epoch=0, dirty=false, restoringDraft=true,draftDisabled=false,draftTimer=null,draftDbPromise=null;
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
// Compare-and-swap in one IndexedDB transaction. A stale pagehide cannot
// resurrect cleared files or replace a pending request from another tab.
const tabId=form.elements.reference.value;
let revision=null, sequence=0;
const channel=!invitationScope&&typeof BroadcastChannel==='function' ? new BroadcastChannel(draftKey) : null;
async function writeDraft(value,force=false){
    if(receiptOnly){
        if(!value)sessionStorage.removeItem(receiptKey);
        else if(value.pending)sessionStorage.setItem(receiptKey,JSON.stringify({savedAt:value.savedAt,pending:value.pending}));
        return;
    }
    const generation=epoch;
    const db=await openDraftDb();
    return new Promise((resolve,reject)=>{
        const tx=db.transaction('drafts','readwrite');
        const store=tx.objectStore('drafts');
        const current=store.get(draftKey);
        const next=value ? `${tabId}:${++sequence}` : null;
        current.onsuccess=()=>{
            if(generation!==epoch || (!force && (current.result?.revision??null)!==revision)){
                tx.abort();return;
            }
            if(value)store.put({...value,revision:next},draftKey);
            else store.delete(draftKey);
        };
        tx.oncomplete=()=>{revision=next;resolve();};
        tx.onabort=()=>reject(tx.error||new Error(copy.staleDraft));
    });
}
function deleteDraft(force=false){return writeDraft(null,force);}
function draftFailure(error){
    return error?.message===copy.staleDraft ? copy.staleDraft : copy.draftError;
}
function uploadSummary(){
    const groups=cards.filter(entry=>!entry.card.hidden&&entry.fields.passport_mode.value==='copy');
    const files=groups.flatMap(entry=>entry.uploads.files());
    const bytes=files.reduce((sum,file)=>sum+file.size,0);
    return {groups,files,bytes,over:files.length>uploadLimits.count||bytes>uploadLimits.total};
}
function invalidField(input){
    return input.validationMessage || (input.required && !input.value.trim() ? copy.required : '');
}
function guestIssue({card,fields,uploads,expected}){
    for(const input of Object.values(fields)){
        const message=invalidField(input);
        if(message)return {input,message};
    }
    if(fields.passport_mode.value!=='copy')return null;
    if(['japan','日本','日本国'].includes(fields.nationality.value.trim().toLowerCase()))return {input:fields.nationality,message:copy.modeNationality};
    const input=card.querySelector('input[type=file]');
    if(!uploads.ready())return {input,message:copy.pending};
    if(expected)return {input,message:copy.reselect.replace('{count}',expected)};
    if(!uploads.files().length)return {input,message:copy.passport};
    return null;
}
function updateFiles(){
    let done=0, count=0;
    for(const entry of cards){
        if(entry.card.hidden)continue;
        ++count;
        const hint=entry.card.querySelector('.reselect');
        if(entry.uploads.files().length>=entry.expected)entry.expected=0;
        hint.hidden=!entry.expected;
        hint.textContent=entry.expected ? copy.reselect.replace('{count}',entry.expected) : '';
        const state=entry.card.querySelector('.guest-state'),complete=!guestIssue(entry);
        state.textContent=complete?copy.complete:copy.incomplete;
        state.classList.toggle('complete',complete);
        if(complete)++done;
    }
    document.getElementById('guestProgress').textContent=copy.progress.replace('{done}',done).replace('{count}',count);
    const {files,bytes,over}=uploadSummary(),total=document.getElementById('uploadTotal');
    const size=n=>n<1048576?`${Math.ceil(n/1024)} KB`:`${(n/1048576).toFixed(2)} MB`;
    total.textContent=copy.total+' · '+copy.summary.replace('{count}',files.length).replace('{size}',size(bytes))
        .replace('{maxCount}',uploadLimits.count).replace('{maxSize}',size(uploadLimits.total))+(over?' '+copy.limit:'');
    total.classList.toggle('over',over);
}
function saveSoon(){saveDraft().catch(error=>{draftStatus.textContent=draftFailure(error);});}
function scheduleDraftSave(){
    if(restoringDraft||draftDisabled)return;
    dirty=true;
    const firstEdit=pending && !pending.changed;
    if(pending)pending.changed=true;
    updateFiles();
    clearTimeout(draftTimer);
    // A reload may terminate asynchronous pagehide handlers. Mark the first
    // post-submit edit immediately, before the ordinary typing debounce.
    if(firstEdit)saveSoon();
    else draftTimer=setTimeout(saveSoon,350);
}
async function saveDraft(){
    if(restoringDraft||draftDisabled||!dirty)return;
    const generation=epoch;
    const active=cards.filter(entry=>!entry.card.hidden);
    const value={
        version:2, savedAt:Date.now(), pending, saveFiles:saveFiles.checked,
        booking:Object.fromEntries(['arrival','departure','guest_count','remarks'].map(key=>[key,form.elements[key].value])),
        guests:active.map(({fields,uploads,expected})=>({
            fields:Object.fromEntries(Object.entries(fields).map(([key,input])=>[key,input.value])),
            expected:fields.passport_mode.value==='copy'?Math.max(expected,uploads.files().length):0,
            files:saveFiles.checked && fields.passport_mode.value==='copy'?uploads.snapshot():[]
        }))
    };
    const hasContent=Object.values(value.booking).some(text=>text!=='')||value.guests.some(guest=>Object.values(guest.fields).some(text=>text!=='')||guest.files.length>0);
    if(!hasContent&&!pending){await deleteDraft();return;}
    await writeDraft(value);
    if(generation===epoch)draftStatus.textContent=invitationScope?'':(receiptOnly?copy.receiptOnly:copy.draftSaved);
}
async function restoreDraft(){
    const generation=epoch;
    try{
        const draft=await loadLocalState();
        if(generation!==epoch||!draft)return;
        revision=draft.revision??null;
        if(![1,2].includes(draft.version)||!Number.isFinite(draft.savedAt)||Date.now()-draft.savedAt>draftTtl){await deleteDraft();return;}
        if(draft.pending){
            pending=draft.pending;
            for(const key of tokenFields)form.elements[key].value=pending.token[key];
            checkButton.hidden=false;
        }
        saveFiles.checked=draft.version===2 && draft.saveFiles===true;
        // Legacy drafts did not collect consent. Drop their blobs, keep only counts.
        if(draft.version===1){
            for(const guest of draft.guests){guest.expected=guest.files?.length||0;guest.files=[];}
            await writeDraft({...draft,version:2,saveFiles:false});
            if(generation!==epoch)return;
        }
        for(const key of ['arrival','departure','guest_count','remarks'])if(typeof draft.booking?.[key]==='string')form.elements[key].value=draft.booking[key];
        syncGuests();
        for(let index=0;index<Math.min(cards.length,draft.guests?.length||0);index++){
            if(generation!==epoch)return;
            const entry=cards[index],saved=draft.guests[index];
            for(const [key,input] of Object.entries(entry.fields))if(typeof saved.fields?.[key]==='string')input.value=saved.fields[key];
            entry.sync(index<Number(form.elements.guest_count.value||1));
            entry.expected=Number(saved.expected)||0;
            if(saveFiles.checked && Array.isArray(saved.files)&&saved.files.length)await entry.uploads.restore(saved.files);
        }
        if(generation!==epoch)return;
        updateFiles();
        draftStatus.textContent=receiptOnly?copy.receiptOnly:copy.draftRestored;
        if(pending)await checkReceipt();
    }catch(error){draftStatus.textContent=copy.draftError;}
    finally{restoringDraft=false;}
}
function makeCard(index){
    const card=template.content.firstElementChild.cloneNode(true), fields={};
    const docs=card.querySelector('.guest-documents'),file=docs.querySelector('input');
    const nationalityPicker=card.querySelector('.nationality-picker');
    card.querySelector('.guest-title').textContent=index ? copy.companion+' '+index : copy.representative;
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
    if(demoPerson){
        nationalityPicker.disabled=true;
        for(const [key,input] of Object.entries(fields)){
            input.value=key==='name'?`Demo ${index+1}`:demoPerson[key];
            if(input.tagName==='SELECT'){
                for(const option of input.options)option.disabled=!option.selected;
            }else input.readOnly=true;
        }
    }
    const uploads=demoPerson?{files:()=>[],ready:()=>true,destroy:()=>{}}:createHotelUploads(file,docs.querySelector('.file-previews'),docs.querySelector('.upload-status'));
    const share=card.querySelector('.shared-copy');share.hidden=!!demoPerson||index===0;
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
    return {card,fields,uploads,sync,index,expected:0};
}
function syncGuests(){
    const count=Number(form.elements.guest_count.value)||1;
    while(cards.length<count)cards.push(makeCard(cards.length));
    cards.forEach((entry,index)=>entry.sync(index<count));
    updateFiles();
}
form.elements.guest_count.addEventListener('change',syncGuests);
syncGuests();
saveFiles.addEventListener('change',()=>{dirty=true;clearTimeout(draftTimer);saveSoon();});
form.addEventListener('input',scheduleDraftSave);
form.addEventListener('change',scheduleDraftSave);
window.addEventListener('hotel-uploads-updated',scheduleDraftSave);
window.addEventListener('pagehide',()=>{if(restoringDraft||draftDisabled)return;clearTimeout(draftTimer);saveDraft().catch(()=>{});});
const clearButton=document.getElementById('clearDraft');
function resetDraft(){
    ++epoch;
    clearTimeout(draftTimer);
    dirty=false;
    pending=null;
    checkButton.hidden=true;
    saveFiles.checked=false;
    for(const entry of cards)entry.uploads.destroy();
    cards.length=0;
    guestList.replaceChildren();
    form.reset();
    resetError();
    feedback.hidden=true;
    syncGuests();
}
channel?.addEventListener('message',event=>{
    if(event.data!=='clear'||draftDisabled)return;
    const restart=!!pending;
    resetDraft();
    revision=null;
    draftStatus.textContent=copy.draftCleared;
    if(restart)location.reload();
});
window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
clearButton.addEventListener('click',async()=>{
    const restart=!!pending;
    if(!confirm(restart?copy.pendingClear:copy.confirmClearDraft))return;
    resetDraft();
    try{await deleteDraft(true);channel?.postMessage('clear');draftStatus.textContent=copy.draftCleared;if(restart)location.reload();}
    catch{draftStatus.textContent=copy.draftError;}
});
const submitButton=document.getElementById('submitButton');
function showError(message){
    feedback.textContent=message;
    feedback.hidden=false;
    feedback.scrollIntoView({block:'center'});
}
function busy(value){
    form.inert=value;
    submitButton.disabled=value;
    checkButton.disabled=value;
    saveFiles.disabled=value||receiptOnly;
}
document.getElementById('saveReceipt').addEventListener('click',()=>{
    const reference=document.getElementById('successReference').textContent;
    const receipt=[copy.hotelName,copy.referenceLabel+': '+reference].join('\n');
    const link=document.createElement('a');
    link.href=URL.createObjectURL(new Blob([receipt],{type:'text/plain;charset=utf-8'}));
    link.download=`registration-${reference}.txt`;
    link.click();
    setTimeout(()=>URL.revokeObjectURL(link.href),30000);
});
async function received(reference,party){
    if(invitationScope&&party){
        document.getElementById('partyProgress').textContent=copy.party.replace('{done}',party.done).replace('{total}',party.total).replace('{left}',party.left);
        document.querySelector('#success a').hidden=!party.left;
    }
    draftDisabled=true;
    resetDraft();
    try{await deleteDraft();channel?.postMessage('clear');document.getElementById('draftBox').hidden=true;}
    catch{draftStatus.textContent=copy.draftError;}
    document.getElementById('successReference').textContent=reference;
    document.getElementById('success').hidden=false;
    form.hidden=true;
    document.querySelector('.hero').hidden=true;
    window.scrollTo({top:0});
}
async function checkReceipt(){
    const generation=epoch;
    busy(true);
    try{
        const body=new URLSearchParams({...pending.token,action:'status',hotel:form.elements.hotel.value,lang:form.elements.lang.value});
        if(demoPerson)body.set('demo',form.elements.demo.value);
        else if(form.elements.o)body.set('o',form.elements.o.value);
        else if(invitationScope)body.set('r',form.elements.r.value);
        const response=await fetch(form.action,{method:'POST',body});
        const result=await response.json();
        if(generation!==epoch)return;
        if(!response.ok||!result.ok){showError(result.error||copy.unconfirmed);return;}
        if(!result.received){showError(copy.notReceived);return;}
        if(pending.changed){showError(copy.conflict+' '+result.reference);return;}
        await received(result.reference,result.party);
    }catch{if(generation===epoch)showError(copy.unconfirmed);}
    finally{busy(false);}
}
// A language in a shared URL is a hint, not a saved user preference.
for(const link of document.querySelectorAll('.guest-site .languages a')){
    link.addEventListener('click',async event=>{
        if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||event.button!==0)return;
        event.preventDefault();
        if(submitButton.disabled||restoringDraft)return;
        const code=new URL(link.href).searchParams.get('lang');
        if(!['zh','zh-TW','ko','ja','en'].includes(code))return;
        const remember=()=>{
            if(demoPerson)return;
            const path=new URL('.',location.href).pathname;
            try{document.cookie=`hotel_guest_lang=${code}; Path=${path}; Max-Age=15552000; SameSite=Lax`+
                (location.protocol==='https:'?'; Secure':'');}catch{/* The link also carries the chosen language. */}
        };
        if(code===form.elements.lang.value){remember();return;}
        if(cards.some(entry=>!entry.uploads.ready())){showError(copy.pending);return;}
        if((receiptOnly&&dirty || !saveFiles.checked&&uploadSummary().files.length) && !confirm(copy.switchWarning))return;
        busy(true);
        clearTimeout(draftTimer);
        try{
            await saveDraft();
            dirty=false;
            remember();
            location.assign(link.href);
        }catch(error){busy(false);showError(draftFailure(error));}
    });
}
checkButton.addEventListener('click',checkReceipt);
busy(true);
restoreDraft().finally(()=>busy(false));
function resetError(){
    form.querySelector('.guest-error')?.remove();
    form.querySelector('[aria-invalid]')?.removeAttribute('aria-invalid');
}
function locate(input,message){
    const card=input.closest('.guest-card');
    if(card){
        card.open=true;
        message=card.querySelector('.guest-title').textContent+' · '+message;
    }
    feedback.hidden=false;
    feedback.textContent=message;
    input.setAttribute('aria-invalid','true');
    const error=document.createElement('span');
    error.className='guest-error';
    error.textContent=message;
    input.after(error);
    input.focus();
    input.scrollIntoView({block:'center'});
}
form.addEventListener('input',resetError);
form.addEventListener('submit',async event=>{
    event.preventDefault();
    if(submitButton.disabled||draftDisabled)return;
    resetError();
    feedback.hidden=true;
    const button=submitButton;
    const {arrival,departure,guest_count}=form.elements;
    for(const input of [arrival,departure,guest_count]){
        const message=invalidField(input);
        if(message)return locate(input,message);
    }
    if(departure.value<=arrival.value)return locate(departure,copy.dates);
    for(const entry of cards){
        if(entry.card.hidden)continue;
        const issue=guestIssue(entry);
        if(issue)return locate(issue.input,issue.message);
    }
    const {groups,files:allFiles,over}=uploadSummary();
    if(over)return locate(groups[groups.length-1].card.querySelector('input[type=file]'),copy.limit);
    const names=cards.filter(e=>!e.card.hidden).map(e=>e.fields.name.value.trim()).join(' · ');
    const review=[copy.review,copy.hotelName,arrival.value.replace('T',' ')+' → '+departure.value.replace('T',' '),
        copy.guestCount+': '+guest_count.value,names,document.getElementById('uploadTotal').textContent];
    if(!confirm(review.join('\n')))return;
    const data=new FormData(form);
    data.set('upload_count',String(allFiles.length));
    for(const {index,uploads} of groups)for(const file of uploads.files())data.append(`documents[${index}][]`,file,file.name);
    busy(true);
    clearButton.disabled=true;
    button.textContent=copy.submitting;
    clearTimeout(draftTimer);
    // Persist the signed request BEFORE sending. Never rotate it on a timeout,
    // language switch or correction, and never treat later edits as received.
    pending??={token:Object.fromEntries(tokenFields.map(key=>[key,data.get(key)])),changed:false};
    dirty=true;
    try{
        try{await saveDraft();}catch(error){showError(draftFailure(error));return;}
        checkButton.hidden=false;
        const response=await fetch(form.action,{method:'POST',body:data});
        const result=await response.json();
        if(!response.ok||!result.ok){showError(result.error||copy.unconfirmed);return;}
        await received(result.reference,result.party);
    }catch{showError(copy.unconfirmed);}
    finally{busy(false);clearButton.disabled=false;button.textContent=copy.submit;}
});