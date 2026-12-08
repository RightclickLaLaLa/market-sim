'use strict';
/* AI Agent 接入頁：填入本站網址、複製指令、標出正在讀的段落。 */
for(const box of $$('textarea[data-template]')){
 const status=box.nextElementSibling;box.value=box.dataset.template.replaceAll('{ORIGIN}',location.origin);
 $(`[data-copy="${box.id}"]`).onclick=async()=>{
  try{await navigator.clipboard.writeText(box.value);status.textContent='指令複製好了，裡面沒有金鑰。'}
  catch{box.focus();box.select();status.textContent='指令已經選好了，手動複製就好，裡面沒有金鑰。'}}}
const links=$$('.agent-index a'), mark=()=>{const here=links.findLast(a=>$(a.hash).getBoundingClientRect().top<160)||links[0];links.forEach(a=>a.setAttribute('aria-current',a===here))};
addEventListener('scroll',mark,{passive:true});mark();
