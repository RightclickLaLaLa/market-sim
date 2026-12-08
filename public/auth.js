'use strict';
/* 登入和註冊頁：同一張表單，按上面的按鈕切換。 */
let mode='login';
function switchMode(next){
 mode=next;const reg=mode==='register',text=(id,s)=>$(id).textContent=s;
 $('#login-tab').setAttribute('aria-pressed',!reg);$('#register-tab').setAttribute('aria-pressed',reg);$('#password').autocomplete=reg?'new-password':'current-password';
 text('#auth-heading',reg?'建立你的投資帳號':'歡迎回來');text('#auth-description',reg?'只需名稱與密碼；註冊即取得 10 萬虛擬本金。':'登入後繼續你的投資挑戰。');text('#wall-submit',reg?'建立帳號並登入':'登入市場');text('#wall-error','')}
$('#login-tab').onclick=()=>switchMode('login');$('#register-tab').onclick=()=>switchMode('register');
$('#wall-form').onsubmit=async e=>{
 e.preventDefault();const button=$('#wall-submit');button.disabled=true;$('#wall-error').textContent='';
 try{await post({action:mode,name:$('#name').value.trim(),password:$('#password').value});location.assign('./')}
 catch(err){$('#wall-error').textContent=err.message;button.disabled=false}};
if(new URLSearchParams(location.search).get('auth')==='register')switchMode('register');
