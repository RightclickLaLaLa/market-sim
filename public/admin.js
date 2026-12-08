'use strict';
/* 管理員的功能：展示控制（發消息、展示模式、開一局）、登入紀錄、發放資金、市場時鐘、終止市場事件。
   另外還有每個人都能用的 API 金鑰頁。權限由伺服器檢查，這裡只負責畫面。 */
const isAdmin=()=>state?.user?.role==='admin';

/* ---- 展示控制 ---- */
let newsReadyAt=0;
function renderAdminNews(){
 $('#admin-news').hidden=!isAdmin();if(!isAdmin())return;
 const c=current(),wait=Math.ceil((newsReadyAt-Date.now())/1000),left=state.competition.lively_until?Math.ceil((Date.parse(state.competition.lively_until)-marketMs())/60000):0,lively=left>0,r=state.round,now=roundNow(r,wallMs()),running=now?.phase==='running';
 const news=(target,name)=>`<div class="admin-news-row"><b>${esc(name)}</b>${[['positive','up','好消息'],['negative','down','壞消息']].map(([k,cls,label])=>`<button type="button" class="${cls}" data-news="${k}" data-news-target="${target}">${label}</button>`).join('')}</div>`;
 morph($('#admin-news-buttons'),(indexView||c.is_etf?'':news(c.symbol,c.name))+news('all','全市場'));
 morph($('#admin-round'),running?`<b>第 ${r.number} 局：${now.manual?'已進行 ':''}${roundClock(now)}<small>${now.manual?'隨時按右邊結束並公布名次':'時間到自動公布名次，也可提早結束'}</small></b><button type="button" class="primary" data-round="stop">結束這一局</button>`
  :'<b>比一局<small>大家從 0% 開始，可自己決定何時結束</small></b><div class="admin-round-btns"><button type="button" class="primary" data-round="manual">手動結束</button><button type="button" data-round="5">5 分鐘</button><button type="button" data-round="10">10 分鐘</button></div>');
 morph($('#admin-lively'),`<b>展示模式${lively?`：還有 ${left} 分鐘`:''}<small>${lively?'消息變多、漲跌變大，時間到自動恢復':'讓 15 分鐘內看得到明顯漲跌，大盤平均漲約 4%'}</small></b><button type="button" class="${lively?'':'primary'}" data-lively="${lively?0:1}">${lively?'結束':'開始 20 分鐘'}</button>`);
 $('#admin-news-wait').textContent=wait>0?`${wait} 秒後可以再發布`:lively?'每則約漲或跌 3–5%':'每則約漲或跌 2–3%';
 $$('#admin-news button').forEach(b=>b.disabled=busy||!state.worker_online||b.dataset.news&&wait>0)}
const control=(payload,done)=>act('#admin-news-error',async()=>{const d=await api(payload);done?.(d);await refreshAfterWrite()});
on('[data-news]',b=>control({action:'admin_publish_news',target:b.dataset.newsTarget,sentiment:b.dataset.news,idempotency_key:crypto.randomUUID()},({intervention:n})=>{newsReadyAt=Date.now()+31000;seenNews?.add(n.event_id);notify('已發布：'+n.event.title)}));
on('[data-lively]',({dataset:{lively}})=>control({action:'admin_set_lively',on:lively==='1'},()=>notify(lively==='1'?'展示模式開始，20 分鐘後自動結束。':'展示模式已結束。')));
on('[data-round]',({dataset:{round}})=>control({action:'admin_set_round',minutes:round==='stop'?null:round==='manual'?0:Number(round)}));

/* ---- 管理頁 ---- */
let members=[];
async function load(resource,errorBox,show){try{show(await server({resource}))}catch(e){$(errorBox).textContent=e.message}}
const options=(select,list)=>{const keep=select.value;select.innerHTML=list.map(([v,label])=>`<option value="${esc(v)}">${esc(label)}</option>`).join('');if(list.some(([v])=>String(v)===keep))select.value=keep;return keep};
function loadAdmin(){
 if(!isAdmin())return;
 load('logins','#login-summary',d=>{
  $('#login-summary').textContent=`現在在線上 ${d.online} 人　今天登入 ${d.today} 人`;
  morph($('#login-log'),table(['時間','玩家','方式','裝置','最後在線'],d.logins.map(l=>[date(l.at),esc(l.name),{quick:'直接開始',register:'註冊',login:'密碼登入'}[l.kind],esc(l.device),date(l.last_seen_at)]),'還沒有登入紀錄。'))});
 load('admin','#grant-error',d=>{
  members=d.members;options($('#grant-user'),members.map(m=>[m.username,m.name===m.username?m.name:m.name+' / '+m.username]));showGrantBalance();
  morph($('#admin-members'),table(['帳號','姓名','現金','持股市值','初始本金','累計發放','總資產'],members.map(m=>[esc(m.username),esc(m.name),...[m.cash_cents,m.holdings_value_cents,m.initial_cash_cents,m.grants_cents,m.equity_cents].map(money)])));
  morph($('#admin-grants'),table(['時間','收款帳號','發放金額','原因','管理員'],d.grants.map(g=>[date(g.created_at),esc(g.username),money(g.amount_cents),esc(g.reason),esc(g.actor_username)]),'還沒有發放紀錄。'));
  grant.resume()});
 loadClock()}
function showGrantBalance(){const m=members.find(m=>m.username===$('#grant-user').value);$('#grant-balances').textContent=m?`可用現金 ${money(m.cash_cents)} / 持股市值 ${money(m.holdings_value_cents)} / 累計發放 ${money(m.grants_cents)}`:'選一個參賽帳號'}
$('#grant-user').onchange=showGrantBalance;

/** 重要操作分兩步：先檢查，再確認。送出後如果斷線，會記住同一筆內容，重試也不會做兩次。
    id 是表單前綴；check() 回傳要送出的內容（有錯就丟出訊息）；text() 是確認文字；done() 是成功之後。 */
function twoSteps(id,{names,check,text,fill,done}){
 const part=x=>$(`#${id}-${x}`),key=()=>`market-${id}-${state.user.id}`,fields=()=>part('form').querySelectorAll('input,select,textarea');let payload=null,unsure=false;
 const show=()=>{fields().forEach(x=>x.disabled=!!payload);part('review').hidden=part('back').hidden=!payload;part('back').disabled=unsure;part('submit').textContent=names[unsure?2:payload?1:0];if(payload)part('review').textContent=text(payload)};
 const saved=()=>JSON.parse(sessionStorage.getItem(key())||'null');
 const reset=()=>{payload=null;unsure=false;sessionStorage.removeItem(key());show()};
 part('back').onclick=()=>{if(!unsure)reset()};
 part('form').onsubmit=e=>{
  e.preventDefault();if(!isAdmin())return;
  if(!payload){try{payload=check();part('error').textContent='';show()}catch(x){part('error').textContent=x.message}return}
  act(`#${id}-error`,async()=>{
   sessionStorage.setItem(key(),JSON.stringify(payload));
   try{const d=await api(payload);reset();await done(d)}catch(x){if(x.uncertain){unsure=true;show()}else reset();throw x}},`#${id}-submit`)};
 return {saved,reset,resume(){const p=saved();if(p&&!payload){payload=p;unsure=true;fill(p);show()}}}}
const grant=twoSteps('grant',{names:['檢查發放內容','確認發放','再確認一次這筆發放'],
 check(){
  const amount=Number($('#grant-amount').value),reason=$('#grant-reason').value.trim();
  if(!Number.isSafeInteger(amount)||amount<1||amount>100000||!reason)throw new Error('填 1–100,000 元的整數金額和發放原因。');
  return {action:'admin_grant',username:$('#grant-user').value,amount_cents:amount*100,reason,idempotency_key:crypto.randomUUID()}},
 text:p=>`確認發放給 ${p.username}：${money(p.amount_cents)}。原因：${p.reason}`,
 fill(p){$('#grant-user').value=p.username;$('#grant-amount').value=p.amount_cents/100;$('#grant-reason').value=p.reason},
 async done(){notify('發好了，紀錄也更新了。');await refreshAfterWrite();loadAdmin()}});

function loadClock(){load('market_clock','#clock-now',({clock:c,rates,changes})=>{
 const s=Math.max(0,c.ahead_seconds),lead=s>=86400?`${Math.floor(s/86400)} 天 ${Math.floor(s%86400/3600)} 小時`:s>=3600?`${Math.floor(s/3600)} 小時 ${Math.floor(s%3600/60)} 分`:Math.round(s/60)+' 分',select=$('#clock-rate-select');
 $('#clock-now').textContent=`目前 ${c.rate}×　市場時間 ${date(c.market_time)}　領先真實時間 ${lead}`;
 if(!options(select,rates.map(x=>[x,x===1?'1×（真實速度）':`${x}×（一個交易日約 ${x>=60?Math.round(1440/x)+' 分鐘':Math.round(240/x)/10+' 小時'}）`])))select.value=c.rate;
 morph($('#clock-changes'),table(['真實時間','市場時間','調整','原因','管理員'],changes.map(x=>[date(x.wall_time),date(x.market_time),`${x.old_rate}× → ${x.new_rate}×`,esc(x.reason),esc(x.actor)]),'還沒調過倍率。'))})}
$('#clock-form').onsubmit=e=>{
 e.preventDefault();const rate=Number($('#clock-rate-select').value),reason=$('#clock-reason').value.trim();
 if(rate===clockRate()){$('#clock-error').textContent='倍率沒有改變。';return}
 if(confirm(`把市場時間改成 ${rate}× 嗎？${rate>1?'加速時市場時間會越跑越前面，之後不能倒回來。':'市場時間會保留目前的超前，之後照真實速度走。'}`))act('#clock-error',async()=>{await api({action:'admin_set_clock_rate',rate,reason});$('#clock-reason').value='';await refreshAfterWrite();loadClock();notify(`市場時鐘已改為 ${rate}×。`)},'#clock-submit')};

/* ---- 市場事件：外部 Agent 發布的事件，管理員可以提早終止 ---- */
let eventRows=[],ending=null;
const endEvent=twoSteps('end-event',{names:['檢查終止內容','確認終止事件','再確認一次終止結果'],
 check(){const reason=$('#end-event-reason').value.trim(),n=[...reason].length;if(n<5||n>300)throw new Error('終止原因要寫 5–300 字。');return {action:'admin_cancel_market_event',event_id:ending,reason}},
 text:()=>'終止後，從下一次報價起，這個事件就不再影響股價。已經發生的股價、成交和資金不會改回來。',
 fill(p){ending=p.event_id;$('#end-event-reason').value=p.reason},
 async done(){$('#market-event-dialog').close();await loadMarketEvents()}});
async function loadMarketEvents(){
 if(!isAdmin())return;
 $('#market-events-error').textContent='';
 await load('admin_market_events','#market-events-error',d=>{eventRows=d.interventions;renderMarketEvents()})}
function renderMarketEvents(){
 const left=endEvent.saved(),live=x=>['scheduled','active'].includes(x.status),small=x=>`<small>${esc(x)}</small>`;
 if(left&&eventRows.some(x=>x.event_id===left.event_id&&!live(x)))endEvent.reset();
 $('#market-event-pending').hidden=!endEvent.saved();$('#market-event-pending-text').textContent=`上次終止事件還沒確認：${left?.event_id}。重試會用原本的事件和原因。`;
 $('#market-event-count').textContent=`${eventRows.filter(live).length} 則待生效／影響中`;
 morph($('#market-event-list'),table(['事件／對象','發布者／金鑰','方向／影響','生效／到期','管理原因／狀態','操作'],eventRows.map(x=>[`<strong>${esc(x.title)}</strong>${small({market:'全市場',sector:'產業',company:'公司'}[x.scope]+' · '+x.target_id)}${small(x.event_id)}`,esc(x.actor_name)+small(x.key_label),
  `${{positive:'利多',negative:'利空',neutral:'中性'}[x.sentiment]}／${{low:'低',medium:'中',high:'高'}[x.strength]||'無'}${small((x.impact_bps>0?'+':'')+x.impact_bps+' bps')}`,date(x.active_at)+small('至 '+date(x.expires_at)),
  esc(x.reason)+small({scheduled:'待生效',active:'影響中',expired:'已到期',cancelled:'已終止'}[x.status])+(x.cancel_reason?small('終止：'+x.cancel_reason):''),live(x)?`<button type="button" data-end-market-event="${esc(x.event_id)}">終止事件</button>`:'—']),'還沒有管理員 Agent 的事件。建好市場事件金鑰後，外部 Agent 照指南預檢再發布。'))}
function openEndEvent(id){
 if(!endEvent.saved()){endEvent.reset();ending=id;$('#end-event-reason').value=''}else endEvent.resume();
 $('#end-event-target').textContent='事件 '+ending;$('#end-event-error').textContent='';$('#market-event-dialog').showModal()}
on('[data-end-market-event]',b=>openEndEvent(b.dataset.endMarketEvent));
on('#retry-market-event',()=>openEndEvent());
on('#refresh-market-events',loadMarketEvents);
setInterval(()=>{if(location.hash==='#market-events'&&!document.hidden)loadMarketEvents()},5000);

/* ---- API 金鑰 ---- */
const scopeName={read:'只能查看',trade:'查看與交易',market_events:'市場事件'};
function showScopeHelp(){$('#key-scope-help').textContent={market_events:'只有管理員能用：可以發布和終止市場事件，不能交易、看別人的持股或發錢。撤銷金鑰不會終止已經發布的事件。',trade:'Agent 可以用你的錢買賣和撤單，不能發錢或發布事件。',read:'只能看行情和你自己的資產，不能下單或發布事件。'}[$('#key-scope').value]}
function renderKeys(){
 const me=!!state.user,option=$('#key-scope option[value=market_events]');
 $('#keys-guest').hidden=me;['#key-form','#key-list','#api-activity','#api-keys .key-list-heading'].forEach(x=>$(x).hidden=!me);
 option.hidden=option.disabled=!isAdmin();if(option.disabled&&option.selected)$('#key-scope').value='read';showScopeHelp()}
function loadKeys(){
 if(!state?.user)return;
 load('api_keys','#key-list',d=>morph($('#key-list'),d.keys.map(k=>`<article class="key-row"><div><strong>${esc(k.label)}</strong><span class="badge">${scopeName[k.scope]}</span><p class="muted">建立：${date(k.created_at)}<br>最後使用：${k.last_used_at?date(k.last_used_at):'還沒用過'}<br>狀態：${k.revoked_at?'已撤銷':'使用中'}</p></div>${k.revoked_at?'':`<button type="button" data-revoke="${k.id}">撤銷金鑰</button>`}</article>`).join('')||'<p class="empty">還沒有金鑰。填好名稱、選好權限就能建立。</p>'));
 load('api_activity','#api-activity-table',d=>morph($('#api-activity-table'),table(['時間','金鑰','操作','結果','成交編號'],d.activity.map(x=>[date(x.created_at),esc(x.key_label),`<code>${esc(x.method)} ${esc(x.resource)}</code>`,x.status_code,x.order_id]),'還沒有 Agent 呼叫。用客戶端的 doctor 或 bootstrap 測一次連線，紀錄就會出現在這裡。')))}
$('#key-scope').onchange=showScopeHelp;
on('#refresh-api-activity',loadKeys);
$('#key-form').onsubmit=e=>{
 e.preventDefault();if(!$('#key-secret').hidden){$('#key-error').textContent='先把顯示中的金鑰存好並隱藏。';return}
 act('#key-error',async()=>{const d=await api({action:'create_api_key',...Object.fromEntries(new FormData(e.target))});$('#key-token').value=d.token;$('#key-secret').hidden=false;$('#key-copy-status').textContent='';$('#key-token').select();loadKeys()},'#key-create')};
on('#key-copy',async()=>{const input=$('#key-token');input.select();try{await navigator.clipboard.writeText(input.value);$('#key-copy-status').textContent='金鑰已複製。'}catch{$('#key-copy-status').textContent='沒辦法自動複製，金鑰已經選好了，手動複製就好。'}});
on('#key-dismiss',()=>{$('#key-token').value='';$('#key-secret').hidden=true;$('#key-create').focus()});
on('[data-revoke]',b=>act('#key-error',async()=>{await api({action:'revoke_api_key',id:Number(b.dataset.revoke)});loadKeys();notify('金鑰撤銷了，它不能再碰你的帳號。')}));
