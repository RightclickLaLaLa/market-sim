(() => {
 'use strict';
 const byId=id=>document.getElementById(id),esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),stamp=value=>value?new Date(value).toLocaleString('zh-TW',{timeZone:'Asia/Taipei',hour12:false}):'—';
 const states={scheduled:'待生效',active:'影響中',expired:'已到期',cancelled:'已終止'},scopes={market:'全市場',sector:'產業',company:'公司'},directions={positive:'利多',negative:'利空',neutral:'中性'},strengths={low:'低',medium:'中',high:'高',none:'無'};
 let user=null,rows=[],loading=null,lastLoaded=0,busy=false,operation=null,review=false,uncertain=false,opener=null;
 const dialog=byId('market-event-dialog');if(!dialog)return;
 const storageKey=()=>`market-event-cancel-${user?.id}`;
 function saved(){try{const value=JSON.parse(sessionStorage.getItem(storageKey())||'null');return value&&value.action==='admin_cancel_market_event'&&/^[a-f0-9-]{36}$/i.test(value.event_id)&&typeof value.reason==='string'?value:null;}catch{return null;}}
 function pending(){const payload=saved();byId('market-event-pending').hidden=!payload;if(payload)byId('market-event-pending-text').textContent='上次終止事件的結果尚未確認：'+payload.event_id+'。重試會沿用原本事件及原因。';return payload;}
 function render(){
  const focus=document.activeElement?.dataset.endMarketEvent,payload=saved(),found=payload&&rows.find(row=>row.event_id===payload.event_id);
  if(found&&['expired','cancelled'].includes(found.status)){sessionStorage.removeItem(storageKey());if(!dialog.open){operation=null;uncertain=false;review=false;}}
  const active=rows.filter(row=>['scheduled','active'].includes(row.status)).length;
  byId('market-event-count').textContent=`${active} 則待生效／影響中`;
  byId('market-event-list').innerHTML=rows.length?'<div class="table-wrap"><table><thead><tr>'+['事件／對象','發布者／金鑰','方向／影響','生效／到期','管理原因／狀態','操作'].map(label=>`<th scope="col">${label}</th>`).join('')+'</tr></thead><tbody>'+rows.map(row=>{
   const event=row.event||{},status=states[row.status]||'未知狀態',canEnd=['scheduled','active'].includes(row.status),impact=Number(row.impact_bps??event.impact_bps??0);
   return `<tr><td><strong>${esc(row.title??event.title)}</strong><small>${esc(scopes[row.scope??event.scope]||'事件')} · ${esc(row.target_id??event.target_id)}</small><small>${esc(row.event_id)}</small></td><td>${esc(row.actor_name)}<small>${esc(row.key_label)}</small></td><td>${esc(directions[row.sentiment??event.sentiment]||'—')}／${esc(strengths[row.strength??event.strength]||'—')}<small>${impact>0?'+':''}${impact} bps</small></td><td>${esc(stamp(row.active_at??event.active_at))}<small>至 ${esc(stamp(row.expires_at??event.expires_at))}</small></td><td>${esc(row.reason)}<small>${esc(status)}</small>${row.cancel_reason?`<small>終止：${esc(row.cancel_reason)}</small>`:''}</td><td>${canEnd?`<button type="button" data-end-market-event="${esc(row.event_id)}" ${busy||saved()?'disabled':''}>終止事件</button>`:'—'}</td></tr>`;
  }).join('')+'</tbody></table></div>':'<p class="empty">尚無管理員 Agent 事件。建立市場事件金鑰後，由外部 Agent 依指南預檢與發布。</p>';
  pending();if(focus&&!dialog.open)document.querySelector(`[data-end-market-event="${focus}"]`)?.focus({preventScroll:true});
 }
 async function load(){
  if(user?.role!=='admin'||loading)return loading;const owner=user.id;byId('market-events-error').textContent='';byId('refresh-market-events').disabled=true;
  loading=(async()=>{try{const response=await fetch('game-api.php?resource=admin_market_events',{cache:'no-store',signal:AbortSignal.timeout(12000)}),data=await response.json();if(!response.ok)throw new Error(data.error||'無法讀取事件紀錄');if(user?.id!==owner||user?.role!=='admin')return;rows=data.interventions||[];lastLoaded=Date.now();render();}catch(error){byId('market-events-error').textContent=error.message;}finally{loading=null;byId('refresh-market-events').disabled=false;}})();return loading;
 }
 function setUser(value){
  const changed=user?.id!==value?.id||user?.role!==value?.role;user=value;const allowed=user?.role==='admin';byId('market-events-denied').hidden=allowed;byId('market-events-private').hidden=!allowed;
  if(changed){rows=[];lastLoaded=0;operation=null;review=false;uncertain=false;byId('market-event-list').replaceChildren();}
  if(!allowed){if(dialog.open)dialog.close();byId('market-event-pending').hidden=true;return;}
  pending();if(location.hash==='#market-events'&&Date.now()-lastLoaded>=5000)load();
 }
 function open(payload,isRetry=false){
  if(user?.role!=='admin'||busy)return;opener=document.activeElement?.dataset.endMarketEvent;operation=payload;review=isRetry;uncertain=isRetry;
  byId('end-event-target').textContent='事件 '+payload.event_id;byId('end-event-reason').value=payload.reason||'';byId('end-event-reason').disabled=isRetry;
  byId('end-event-review').hidden=!isRetry;byId('end-event-review').textContent=isRetry?'將使用相同事件與原因重試；不會回改歷史股價或成交。':'';byId('end-event-error').textContent='';byId('end-event-submit').textContent=isRetry?'重試確認終止結果':'檢查終止內容';byId('end-event-back').hidden=!isRetry;byId('end-event-back').disabled=isRetry;dialog.showModal();
 }
 byId('market-event-list').addEventListener('click',event=>{const button=event.target.closest('[data-end-market-event]');if(!button)return;const previous=saved();if(previous){open(previous,true);return;}open({action:'admin_cancel_market_event',event_id:button.dataset.endMarketEvent,reason:''});});
 byId('retry-market-event').onclick=()=>{const payload=saved();if(payload)open(payload,true);};byId('refresh-market-events').onclick=load;
 byId('close-market-event').onclick=()=>dialog.close();byId('end-event-back').onclick=()=>{if(uncertain)return;review=false;byId('end-event-reason').disabled=false;byId('end-event-review').hidden=true;byId('end-event-back').hidden=true;byId('end-event-submit').textContent='檢查終止內容';};
 dialog.addEventListener('cancel',event=>{if(busy)event.preventDefault();});dialog.addEventListener('close',()=>{const target=opener&&document.querySelector(`[data-end-market-event="${opener}"]`);(target||byId('refresh-market-events')).focus({preventScroll:true});});
 byId('end-event-form').onsubmit=async event=>{
  event.preventDefault();if(busy||user?.role!=='admin'||!operation)return;const reason=byId('end-event-reason').value.trim();byId('end-event-error').textContent='';
  if(!review){if([...reason].length<5||[...reason].length>300){byId('end-event-error').textContent='終止原因須為 5–300 字。';return;}operation.reason=reason;review=true;byId('end-event-reason').disabled=true;byId('end-event-review').hidden=false;byId('end-event-review').textContent='確認終止後，下一批報價將不再套用此事件；既有股價、成交與資金不會回復。';byId('end-event-back').hidden=false;byId('end-event-submit').textContent='確認終止事件';return;}
  busy=true;sessionStorage.setItem(storageKey(),JSON.stringify(operation));byId('end-event-submit').disabled=true;byId('end-event-back').disabled=true;byId('close-market-event').disabled=true;
  try{
   let response,data;try{response=await fetch('game-api.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify(operation),signal:AbortSignal.timeout(12000)});data=await response.json();}catch{throw Object.assign(new Error('連線中斷，終止結果尚未確認。'),{uncertain:true});}
   if(!response.ok)throw Object.assign(new Error(data.error||'無法終止事件'),{uncertain:response.status>=500});
   if(data.ok!==true||data.intervention?.event_id!==operation.event_id||!['cancelled','expired'].includes(data.intervention?.status))throw Object.assign(new Error('回應缺少可確認的終止狀態。'),{uncertain:true});
   sessionStorage.removeItem(storageKey());uncertain=false;operation=null;dialog.close();lastLoaded=0;await load();
  }catch(error){uncertain=!!error.uncertain;byId('end-event-error').textContent=error.message+(uncertain?' 請重試同一個事件，或更新紀錄查詢狀態。':'');if(!uncertain){sessionStorage.removeItem(storageKey());review=false;byId('end-event-reason').disabled=false;byId('end-event-review').hidden=true;byId('end-event-back').hidden=true;}byId('end-event-submit').textContent=uncertain?'重試確認終止結果':'檢查終止內容';}
  finally{busy=false;byId('end-event-submit').disabled=false;byId('close-market-event').disabled=false;byId('end-event-back').disabled=uncertain;pending();render();}
 };
 window.addEventListener('hashchange',()=>{if(location.hash==='#market-events')load();});
 window.MarketEventsAdmin={setUser,refresh:load};
})();
