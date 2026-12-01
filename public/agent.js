'use strict';
const promptText=document.querySelector('#agent-prompt-text');
if(promptText.dataset.template)promptText.value=promptText.dataset.template.replaceAll('{ORIGIN}',location.origin);
document.querySelector('#copy-agent-prompt').addEventListener('click',async()=>{
 const status=document.querySelector('#copy-agent-status');
 try{await navigator.clipboard.writeText(promptText.value);status.textContent='已複製接入指令，內容不含金鑰。';}
 catch{promptText.focus();promptText.select();status.textContent='請複製已選取的指令文字，內容不含金鑰。';}
});

const eventPromptText=document.querySelector('#event-agent-prompt-text');
if(eventPromptText.dataset.template)eventPromptText.value=eventPromptText.dataset.template.replaceAll('{ORIGIN}',location.origin);
document.querySelector('#copy-event-agent-prompt').addEventListener('click',async()=>{
 const status=document.querySelector('#copy-event-agent-status');
 try{await navigator.clipboard.writeText(eventPromptText.value);status.textContent='已複製事件 Agent 指令，內容不含金鑰。';}
 catch{eventPromptText.focus();eventPromptText.select();status.textContent='請複製已選取的事件 Agent 指令，內容不含金鑰。';}
});
