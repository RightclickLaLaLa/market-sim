'use strict';
/* 進場頁：預設免密碼取名＋選頭像直接進入（像 Yahoo），也可切換管理員／舊帳號密碼登入與註冊。 */
let mode='quick', preset=null;
function renderAuthAvatars(){
 $('#auth-avatars').innerHTML=AVATARS.map(([id,label,file])=>`<button type="button" class="avatar-opt" data-auth-preset="${id}" aria-pressed="${preset===id}"><img src="avatars/presets/${file}" alt=""><span>${label}</span></button>`).join('')}
on('[data-auth-preset]',b=>{preset=preset===b.dataset.authPreset?null:b.dataset.authPreset;renderAuthAvatars()});
function switchMode(next){
 mode=next;const quick=mode==='quick',reg=mode==='register',text=(id,s)=>$(id).textContent=s;
 $('#quick-tab').setAttribute('aria-pressed',quick);$('#login-tab').setAttribute('aria-pressed',mode==='login');$('#register-tab').setAttribute('aria-pressed',reg);
 $('#auth-avatars').hidden=!quick;$('#password-wrap').hidden=quick;$('#password').required=!quick;$('#name').required=!quick;
 $('#name').maxLength=quick?12:40;$('#name').autocomplete=quick?'nickname':'username';$('#name').placeholder=quick?'輸入名字（也可以留空）':'';
 $('#password').autocomplete=reg?'new-password':'current-password';
 text('#auth-heading',quick?'直接開始玩':reg?'建立密碼帳號':'歡迎回來');
 text('#auth-description',quick?'不用設密碼，挑個頭像就能進場。':reg?'設定名稱與密碼，適合管理員或需要長期固定帳號的人。':'管理員或舊帳號登入。');
 text('#name-help',quick?'最多 12 個字，不用密碼，進場立刻送 10 萬虛擬本金。':'1–40 個字，可以用中文，登入時用同一個名稱。');
 text('#wall-submit',quick?'直接進場':reg?'建立帳號並登入':'登入市場');text('#wall-error','')}
$('#quick-tab').onclick=()=>switchMode('quick');$('#login-tab').onclick=()=>switchMode('login');$('#register-tab').onclick=()=>switchMode('register');
$('#wall-form').onsubmit=async e=>{
 e.preventDefault();const button=$('#wall-submit');button.disabled=true;$('#wall-error').textContent='';
 try{
  const payload=mode==='quick'?{action:'quick_start',name:$('#name').value.trim(),...(preset&&{preset})}:{action:mode,name:$('#name').value.trim(),password:$('#password').value};
  await post(payload);location.assign('./')
 }catch(err){$('#wall-error').textContent=err.message;button.disabled=false}};
renderAuthAvatars();
const q=new URLSearchParams(location.search);
switchMode(q.get('auth')==='register'?'register':q.get('mode')==='password'?'login':'quick');
