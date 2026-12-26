<?php
declare(strict_types=1);

function key_once(string $token):void {
    key_box($token);
}
function key_controls(string $kind,int|string $id):void {
    if (!function_exists('key_available')) require_once __DIR__.'/key_display.php';
    try { $available=key_available($kind,$id); } catch(Throwable) { $available=false; }
    if (!$available) {
        echo '<small>'.e(desk_text('无法查看原文。旧密钥仍可使用；仅在需要时撤销并重新生成。','再表示できません。既存のキーは引き続き使用できます。必要な場合のみ失効・再発行してください。','Unavailable for display. Existing keys still work. Revoke and replace only if needed.')).'</small>';
        return;
    }
    key_box('', $kind, (string)$id);
}
function key_box(string $token,string $kind='',string $id=''):void {
    static $started=false;
    $tr=static fn($z,$j,$en)=>e(desk_text($z,$j,$en));
    if (!$started) {
        $started=true; ?>
<style>
[data-key-box]{display:flex;flex-wrap:wrap;align-items:center;gap:8px;min-width:0;max-width:100%;margin:8px 0}
[data-key-box] input{flex:1 1 10rem;min-width:0;width:10rem;max-width:100%;font:16px monospace;box-sizing:border-box}
[data-key-box] button,.key-dialog button{min-height:44px;padding:8px 14px}.key-dialog{width:min(340px,90vw);box-sizing:border-box;padding:20px;border:0;border-radius:16px;color:inherit;background:var(--card,#fff)}
.key-dialog::backdrop{background:#15223870}.key-dialog input{width:100%;box-sizing:border-box;font-size:16px;margin:12px 0}.key-dialog footer{display:flex;justify-content:flex-end;gap:10px;margin:0}
</style>
<script>
(()=>{
 const timers=new WeakMap(), boxes=()=>document.querySelectorAll('[data-key-box]');
 function hide(box){
   clearTimeout(timers.get(box));const f=box.querySelector('input');f.type='password';
   if(box.dataset.keyKind)f.value='';
   const b=box.querySelector('[data-toggle]');b.textContent=b.dataset.show;b.setAttribute('aria-pressed','false');
 }
 function show(box){
   if(document.hidden)return hide(box);
   boxes().forEach(other=>{if(other!==box)hide(other)});
   box.querySelector('input').type='text';const b=box.querySelector('[data-toggle]');
   b.textContent=b.dataset.hide;b.setAttribute('aria-pressed','true');timers.set(box,setTimeout(()=>hide(box),30000));
 }
 function ask(box){
   if(document.querySelector('.key-dialog'))return;
   const d=document.createElement('dialog');d.className='key-dialog';
   d.innerHTML=`<form method="dialog"><label><?= $tr('输入管理员密码查看密钥（30 秒后隐藏）','管理者パスワードを入力（30秒後に非表示）','Enter the admin password to reveal for 30 seconds') ?><input type="password" required autocomplete="current-password" autofocus></label><p role="alert"></p><footer><button type="button" class="secondary"><?= $tr('取消','キャンセル','Cancel') ?></button><button type="submit"><?= $tr('显示','表示','Show') ?></button></footer></form>`;
   document.body.append(d);const pass=d.querySelector('input'),submit=d.querySelector('[type=submit]');
   d.querySelector('button').onclick=()=>d.close();d.onclose=()=>{pass.value='';d.remove()};
   d.querySelector('form').onsubmit=async e=>{
     e.preventDefault();if(submit.disabled)return;submit.disabled=true;
     try{
       const body=new URLSearchParams({csrf:box.dataset.csrf,kind:box.dataset.keyKind,id:box.dataset.id,password:pass.value});pass.value='';
       const res=await fetch('key_reveal.php',{method:'POST',body,credentials:'same-origin',mode:'same-origin',redirect:'error',cache:'no-store'});
       const v=await res.json();if(!res.ok||!v.ok||typeof v.token!=='string'||!v.token)throw Error();
       if(!d.open||document.hidden)return;
       box.querySelector('input').value=v.token;d.close();show(box);
     }catch{d.querySelector('p').textContent='<?= $tr('无法显示，请检查密码或稍后再试。','表示できません。パスワードを確認し、後でお試しください。','Cannot reveal key. Check the password or try again later.') ?>';pass.focus()}
     finally{submit.disabled=false}
   };d.showModal();
 }
 document.addEventListener('click',e=>{const b=e.target.closest('[data-key-box] [data-toggle]');if(!b)return;e.preventDefault();
   const box=b.closest('[data-key-box]');if(box.querySelector('input').type==='text')hide(box);else if(box.dataset.keyKind)ask(box);else show(box);
 });
 function mask(){boxes().forEach(hide);document.querySelector('.key-dialog')?.close()}
 document.addEventListener('visibilitychange',()=>{if(document.hidden)mask()});window.addEventListener('pagehide',mask);
})();
</script>
    <?php } ?>
<span data-key-box <?php if($kind!==''): ?>data-key-kind="<?= e($kind) ?>" data-id="<?= e($id) ?>" data-csrf="<?= e($_SESSION['csrf']) ?>"<?php endif; ?>>
<input type="password" aria-label="<?= $tr('密钥','キー','Key') ?>" readonly autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="••••••••••••" value="<?= e($token) ?>">
<button type="button" class="secondary" data-toggle aria-pressed="false" data-show="<?= $tr('显示','表示','Show') ?>" data-hide="<?= $tr('隐藏','非表示','Hide') ?>"><?= $tr('显示','表示','Show') ?></button></span>
<?php }
