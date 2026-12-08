'use strict';
/* AI Agent 接入頁：填入本站網址、複製指令、標出正在讀的段落。 */
for(const box of $$('textarea[data-template]')){
 const status=box.nextElementSibling;box.value=box.dataset.template.replaceAll('{ORIGIN}',location.origin);
 $(`[data-copy="${box.id}"]`).onclick=async()=>{
  try{await navigator.clipboard.writeText(box.value);status.textContent='已複製指令，內容不含金鑰。'}
  catch{box.focus();box.select();status.textContent='請複製已選取的文字，內容不含金鑰。'}}}
const links=$$('.agent-index a'), mark=()=>{const here=links.findLast(a=>$(a.hash).getBoundingClientRect().top<160)||links[0];links.forEach(a=>a.setAttribute('aria-current',a===here))};
addEventListener('scroll',mark,{passive:true});mark();
