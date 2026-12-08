'use strict';
/* AI 幫你玩頁面：一鍵複製連接網址、複製 AI 指令、標出閱讀段落。 */
const urlBtn=$('[data-copy-url]'), urlCode=$('#mcp-url'), urlStatus=$('#copy-url-status');
if(urlBtn&&urlCode){
 urlCode.textContent=location.origin+'/mcp.php';
 urlBtn.onclick=async()=>{
  try{await navigator.clipboard.writeText(urlCode.textContent);urlStatus.textContent='網址複製好了！貼到 AI 工具的連接器設定就能用。'}
  catch{urlStatus.textContent='請手動複製上面那串網址。'}}}
for(const box of $$('textarea[data-template]')){
 const status=box.nextElementSibling;box.value=box.dataset.template.replaceAll('{ORIGIN}',location.origin);
 $(`[data-copy="${box.id}"]`).onclick=async()=>{
  try{await navigator.clipboard.writeText(box.value);status.textContent='指令複製好了，裡面沒有金鑰，直接貼給 AI 就好。'}
  catch{box.focus();box.select();status.textContent='指令已經選好了，手動複製就好。'}}}
const devBox=$('.agent-dev');
if(devBox&&location.hash&&devBox.querySelector(location.hash))devBox.open=true;
const links=$$('.agent-index a'), mark=()=>{const here=links.findLast(a=>$(a.hash)?.getBoundingClientRect().top<160)||links[0];links.forEach(a=>a.setAttribute('aria-current',a===here))};
addEventListener('scroll',mark,{passive:true});mark();
