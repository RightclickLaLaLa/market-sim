'use strict';
const promptText=document.querySelector('#agent-prompt-text');
if(promptText.dataset.template)promptText.value=promptText.dataset.template.replaceAll('{ORIGIN}',location.origin);
document.querySelector('#copy-agent-prompt').addEventListener('click',async()=>{
 const status=document.querySelector('#copy-agent-status');
 try{await navigator.clipboard.writeText(promptText.value);status.textContent='接入指令複製好了，裡面沒有金鑰。';}
 catch{promptText.focus();promptText.select();status.textContent='指令已經選好了，手動複製就好，裡面沒有金鑰。';}
});

const eventPromptText=document.querySelector('#event-agent-prompt-text');
if(eventPromptText.dataset.template)eventPromptText.value=eventPromptText.dataset.template.replaceAll('{ORIGIN}',location.origin);
document.querySelector('#copy-event-agent-prompt').addEventListener('click',async()=>{
 const status=document.querySelector('#copy-event-agent-status');
 try{await navigator.clipboard.writeText(eventPromptText.value);status.textContent='事件 Agent 指令複製好了，裡面沒有金鑰。';}
 catch{eventPromptText.focus();eventPromptText.select();status.textContent='事件 Agent 指令已經選好了，手動複製就好，裡面沒有金鑰。';}
});

// Highlight the table-of-contents entry for the section being read.
const links=[...document.querySelectorAll('.agent-index a')],sections=links.map(a=>document.querySelector(a.getAttribute('href'))).filter(Boolean);
const mark=()=>{let cur=sections[0];for(const s of sections)if(s.getBoundingClientRect().top<160)cur=s;links.forEach(a=>a.setAttribute('aria-current',String(a.getAttribute('href')==='#'+cur.id)))};
addEventListener('scroll',mark,{passive:true});mark();
