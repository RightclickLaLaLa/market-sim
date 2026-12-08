'use strict';
/* 網站的核心，最後載入。每秒向伺服器要一次最新狀態（state），再把畫面重畫一次：
   refresh() → render() → 簡單模式 simple.js 或進階模式 advanced.js。 這裡也管換頁和送出委託。 */
let state=null, selected=null, indexView=false; // 最新狀態、選到的股票、是不是在看大盤
let busy=false, trade=null, historyChart=null, eventArchive=[];
let refreshing=null, connectionFailed=false, lastGood=0, serverMs=0, who=null;

/* ---- 時間與連線 ---- */
const clockRate=()=>state?.clock?.rate||1;
const marketMs=()=>serverMs+(Date.now()-lastGood)*clockRate(); // 市場時間（可能比真實時間快）
const wallMs=()=>marketMs()-(state?.clock?.ahead_seconds||0)*1000; // 真實時間
const current=()=>state?.companies.find(c=>c.symbol===selected);
const freeCash=()=>state?.portfolio?.available_cash_cents||0;
const isFresh=()=>!connectionFailed&&state.worker_online&&Date.now()-lastGood<=6000&&(marketMs()-Date.parse(state.competition.last_tick_at))/clockRate()<=20000;
const canTrade=()=>!!state?.user&&!!state.membership&&state.competition.status==='active'&&isFresh();
function readyToTrade(){if(busy||!canTrade())return false;if(pendingOrder()){resumePending();return false}return true}
async function api(payload){try{return await post(payload)}catch(e){if(e.status===401)location.assign('?auth=login');throw e}}
/** 做一件會改資料的事：同時只做一件，期間鎖住 button，錯誤寫在 box（沒有就跳通知）。 */
async function act(box,work,button){
 if(busy)return;
 const lock=on=>{busy=on;if(button)$(button).disabled=on;render()};
 lock(true);if(box)$(box).textContent='';
 try{await work()}catch(e){if(box)$(box).textContent=e.message;else notify(e.message)}finally{lock(false)}}
/** 通知。to 是點了之後要去的頁面。 */
function notify(message,{tone='',to=''}={}){
 const n=$('#notice');n.textContent=message;Object.assign(n.dataset,{tone,to});n.hidden=false;
 clearTimeout(notify.timer);notify.timer=setTimeout(()=>n.hidden=true,tone?5000:8000)}
$('#notice').onclick=e=>{const n=e.currentTarget;n.hidden=true;if(n.dataset.to&&simpleMode)visit(n.dataset.to)};

function refresh(){return refreshing??=(async()=>{
 try{
  state=await server({view:'lite'});connectionFailed=false;lastGood=Date.now();serverMs=Date.parse(state.server_time);
  if(!current()){if(simpleMode&&!indexView){history.replaceState(history.state,'','#market');route();shownHash=location.hash}selected=state.companies[0].symbol}
  render();loadInsight(shownSymbol());
  const now=`${state.user?.id} ${state.user?.role}`;if(now!==who){who=now;loadPage()}
 }catch(e){if(!e.uncertain&&!e.status)console.error(e);connectionFailed=true;updateConnection()}finally{refreshing=null}})()}
async function refreshAfterWrite(){await refreshing;return refresh()}
const shownSymbol=()=>indexView?state.market_index?.symbol:selected;

/* ---- 畫面 ---- */
function render(){
 const s=state,c=current(),me=s.user,admin=me?.role==='admin';
 $('#competition-name').textContent=s.competition.name;
 $('#competition-context').textContent=s.competition.name+' · '+(s.competition.ends_at?'截止 '+date(s.competition.ends_at):'不限期');
 $('#competition-closed').hidden=s.competition.status==='active';
 $('#company-count').textContent=s.companies.length+' 檔';
 morph($('#account'),simpleMode?me?`<a href="#portfolio">${face(me.name,me.avatar)}<span>${esc(me.name)}</span></a>`:'<button type="button" class="start-top" data-start="login">開始玩</button>'
  :me?`<a href="#portfolio" class="account-badge">${face(me.name,me.avatar)}<span>${esc(me.name)}</span></a><button type="button" data-open-avatar>換頭像</button>${me.quick?'':'<button data-action="logout">登出</button>'}`:'<button type="button" class="start-top" data-start="login">免密碼開始</button><a href="?auth=login&amp;mode=password">密碼登入</a>');
 $('#onboarding').hidden=!me||!!s.membership;$('#guest-trade').hidden=!!me;
 document.body.toggleAttribute('data-admin',admin);
 for(const page of ['admin','market-events']){$(`#${page}-nav`).hidden=$(`#${page}-private`).hidden=!admin;$(`#${page}-denied`).hidden=admin}
 morph($('#ticket-stock'),s.companies.map(c=>`<option value="${c.symbol}">${symTag(c)} ${esc(c.name)}</option>`).join(''));$('#ticket-stock').value=selected;
 renderChart(s,c,indexView&&s.market_index);
 simpleMode?renderSimple(s):renderAdvanced(s);
 renderRound();renderAdminNews();renderInsight();renderKeys();addEvents(s.events);renderPending();
 if(!busy&&!trade?.unsure)trade?.live?.()}
function renderChart(s,c,ix){
 const {symbol,name}=ix||c,held=!ix&&holding(c);
 if(!historyChart){historyChart=new (simpleMode?SimpleChart:MarketHistoryChart)($('#chart'),{symbol,name});historyChart.onread=r=>{reading=r;renderSimpleHead(state)}}
 else historyChart.setSymbol(symbol,name);
 historyChart.updateQuote(ix?{symbol,reference_cents:ix.reference_cents,...(simpleMode&&{price_cents:ix.value_cents})}:c,s.competition.last_tick_at,held?Math.round(held.cost_basis_cents/held.quantity):null);
 historyChart.setTrades(ix?[]:s.orders);historyChart.setOrders(ix?[]:s.instructions||[])}
function updateConnection(){
 if(!state){$('#network').hidden=!connectionFailed;$('#network').textContent='連不上市場，正在自動重試。';return}
 const ended=state.competition.status!=='active',stale=!isFresh(),fast=clockRate()>1,seconds=Math.max(0,Math.ceil((Date.parse(state.competition.next_tick_at)-marketMs())/1000/clockRate())),locked=busy||!canTrade()||!!pendingOrder();
 $('#connection').textContent=ended?'競賽已結束':stale?'行情暫停更新':'市場運行中';
 $('#updated').hidden=$('#clock-rate').hidden=!fast;$('#updated').textContent='市場時間 '+date(state.server_time);$('#clock-rate').textContent=clockRate()+'× 加速';
 $('#countdown').textContent=ended?'只能看':fast&&seconds<=1?'每秒更新報價':`下次報價 ${seconds} 秒`;
 $('#network').hidden=!stale;$('#network').textContent=connectionFailed?'連不上市場，正在自動重試。':'行情沒有更新，先暫停交易，恢復後會自動繼續。';
 document.body.classList.toggle('is-stale',stale||ended);
 $$('#ticket-submit,[data-cancel-order],[data-position-side]').forEach(b=>b.disabled=locked||'blocked' in b.dataset)}

/* ---- 消息 ---- */
/** 一則消息對某檔股票是好是壞：對手的好消息，對這家是壞消息。 */
function newsFor(e,symbol){const fx=(e.effects||[]).find(x=>x.symbol===symbol),rival=fx?.kind==='competitor';return {rival,v:rival?fx.impact_bps:{positive:1,negative:-1}[e.sentiment]||0}}
const newsLive=e=>!e.cancelled_at&&Date.parse(e.expires_at)>marketMs();
function addEvents(list){
 eventArchive=[...new Map([...eventArchive,...list].map(e=>[e.id,e])).values()].sort((a,b)=>Date.parse(b.active_at)-Date.parse(a.active_at)).slice(0,100);
 morph($('#all-events'),simpleMode?simpleNews(eventArchive.slice(0,30)):eventsHTML(eventArchive))}

/* ---- 換頁：網址 # 後面是頁面名稱，例如 #market、#stock-RCAI、#portfolio ---- */
const VIEWS=['market','portfolio','leaderboard','events','analytics','api-keys','admin','market-events'],LOADERS={events:()=>server({resource:'events'}).then(d=>addEvents(d.events),()=>{}),leaderboard:loadBots,analytics:loadAnalytics,'api-keys':loadKeys,admin:loadAdmin,'market-events':loadMarketEvents};
let shownHash=null,homeScroll=0;
const stockOf=hash=>/^#stock-([A-Z]+)$/.exec(hash||'')?.[1], pageName=hash=>stockOf(hash)?'stock':VIEWS.find(v=>'#'+v===hash)||'market', viewName=()=>pageName(location.hash).replace('stock','market');
const loadPage=()=>{if(state)LOADERS[viewName()]?.()};
function route(){
 const view=viewName(),stock=stockOf(location.hash),body=document.body.dataset;
 if(stock)selectStock(stock);else if(simpleMode)indexView=true;
 body.view=view;body.page=view==='market'?indexView?'home':'stock':view;
 $$('.view').forEach(v=>v.hidden=v.id!==view);
 $$('nav a').forEach(a=>{const here=a.hash==='#'+view;markPage(a,here);if(here)$('#page-title').textContent=a.textContent});
 showMobile({portfolio:'account',leaderboard:simpleMode?'ranking':'',market:body.mobile==='trade'?'trade':'market'}[view]||'');
 loadPage()}
/** 顯示網址的頁面。from 是點到的格子，會長大變成那家公司，返回時再縮回去。 */
function go(from=null,instant=false){
 const before=shownHash,old=pageName(before),next=pageName(location.hash);if(before===location.hash)return;shownHash=location.hash;
 const update=()=>{route();if(state){render();loadInsight(shownSymbol())}if(simpleMode)scrollTo(0,next==='market'?homeScroll:0)};
 if(!simpleMode||instant){update();return}
 const order=['market','stock','portfolio','leaderboard','events'];$('#notice').hidden=true;
 if(from)move(update,{from,to:$('.detail'),way:'open'});
 else if(old==='stock'&&next==='market'&&scrollY<innerHeight)move(update,{from:$('.detail'),to:()=>$(`.tile[data-tile="${stockOf(before)}"]`),way:'shut'});
 else move(update,{way:old===next?'fade':order.indexOf(next)>order.indexOf(old)?'forward':'backward'})}
function visit(hash,from=null){if((location.hash||'#market')===hash){scrollTo({top:0,behavior:'smooth'});return}history.pushState({inside:true},'',hash);go(from)}
const markPage=(e,here)=>here?e.setAttribute('aria-current','page'):e.removeAttribute('aria-current');
function showMobile(mode){document.body.dataset.mobile=mode;$$('button[data-mobile]').forEach(b=>markPage(b,b.dataset.mobile===mode))}
function setMobile(mode){const hash={account:'#portfolio',ranking:'#leaderboard'}[mode]||'#market';if(simpleMode)visit(hash);else{showMobile(mode);location.hash=hash;scrollTo(0,0)}}
on('button[data-mobile]',b=>setMobile(b.dataset.mobile));
if(simpleMode){
 history.scrollRestoration='manual';
 addEventListener('scroll',()=>{document.body.toggleAttribute('data-scrolled',scrollY>96);if(document.body.dataset.page==='home'&&!moving)homeScroll=scrollY},{passive:true});
 on('a[href^="#"]:not(.skip)',(a,e)=>{if(!e.ctrlKey&&!e.metaKey){e.preventDefault();visit(a.hash)}})}
for(const type of ['popstate','hashchange'])addEventListener(type,e=>{
 const sheet=simpleMode&&location.hash!==shownHash&&$('dialog.sheet[open]');if(!sheet){go(null,e.hasUAVisualTransition);return}
 history.pushState({inside:true},'',shownHash||'#market');shownHash=location.hash;if(!busy)sheet.close()}); // 面板開著時按返回，只關面板

/* ---- 送出委託（兩種模式共用一個視窗） ---- */
/** next.payload 是要送出的內容；也可以給 prepare()，按下送出才算出內容，有問題就回傳錯誤訊息。 */
function openTrade(title,html,submit,next,back='返回修改'){
 const box=$('#trade-review');trade=next;$('#trade-title').textContent=title;box.innerHTML=html;box.onclick=box.oninput=null;
 $('#trade-error').textContent=next.unsure?'上次沒收到確認。重試會用同一筆委託，不會重複下單。':'';$('#trade-submit').textContent=submit;$('#trade-back').textContent=back;lockTrade();$('#trade-dialog').showModal()}
function lockTrade(){$('#trade-dialog').toggleAttribute('data-busy',busy);$$('#trade-dialog :is(button,input,select)').forEach(x=>x.disabled=busy||trade.unsure&&!x.matches('#trade-submit,[data-close]'))}
on('#trade-submit',async()=>{
 const error=trade.unsure?'':canTrade()?trade.prepare?.()||'':'行情還沒更新，等連線恢復再送出。';
 $('#trade-error').textContent=error;if(error||busy)return;
 const {payload}=trade,water=simpleMode&&payload.action==='order';busy=true;lockTrade();if(water)tide.rise(payload.side);
 try{
  savePending(payload); // 先記住，斷線後用同一個編號重試，伺服器不會重複成交
  const d=await api(payload),result=d.order||d.instruction;savePending(null);trade.unsure=false;await refreshAfterWrite();
  if(!water||!celebrate(payload,result)){$('#trade-dialog').close();notify(water?`沒有成交：${result.reason?reasonText(result.reason):'價格剛好變動'}。錢和股票都沒有動，可以再試一次。`:resultText(payload,result))}
 }catch(e){
  tide.fall();trade.unsure=!!e.uncertain;if(!e.uncertain)savePending(null);else $('#trade-submit').textContent='再確認一次這筆委託';
  $('#trade-error').textContent=e.message+(e.uncertain?' 還不確定有沒有送出，再試一次同一筆委託。':'')
 }finally{busy=false;lockTrade();renderPending()}});
on('#trade-back',()=>$('#trade-dialog').close());
$('#trade-dialog').addEventListener('cancel',e=>{if(busy)e.preventDefault()});
$('#trade-dialog').addEventListener('close',()=>{trade.live=null;setTimeout(()=>{if($('#trade-dialog').open)return;$('#trade-back').textContent='返回修改';delete $('#trade-dialog').dataset.side;tide.reset()},simpleMode?320:0)});
function resultText(p,r){
 const average=`均價 ${money(r.price_cents)}`,part=`成交 ${r.filled_quantity}/${r.quantity} 股，${average}`;
 if(p.action==='cancel_order')return `委託 #${p.instruction_id}：已撤銷`;
 if(r.status==='pending')return `委託 #${r.instruction_id} `+(r.filled_quantity>0?`已${part}，其餘委託中。`:'已送出，委託中。');
 if(r.status==='cancelled')return (r.filled_quantity>0?part:'委託已撤銷')+(r.reason?`；${reasonText(r.reason)}。`:'');
 return `${sideName[p.side]} ${p.quantity} 股已成交，${average}，手續費 ${money(r.fee_cents)}。`}
const pendingKey=()=>'market-pending-'+state.user?.id, pendingOrder=()=>state?.user?JSON.parse(sessionStorage.getItem(pendingKey())||'null'):null;
function savePending(payload){if(payload)sessionStorage.setItem(pendingKey(),JSON.stringify(payload));else sessionStorage.removeItem(pendingKey());renderPending()}
const pendingText=p=>p.action==='cancel_order'?`撤單 #${p.instruction_id}`:`${sideName[p.side]} ${p.symbol} ${p.quantity} 股 · ${p.order_type==='limit'?'限價 '+money(p.limit_price_cents):'市價'}`;
function renderPending(){const p=pendingOrder();$('#pending-order').hidden=!p||simpleMode&&busy;if(p)$('#pending-order-text').textContent='待確認：'+pendingText(p);updateConnection()}
function resumePending(){const p=pendingOrder();openTrade('確認待處理委託',esc(pendingText(p)),'再確認一次這筆委託',{payload:p,unsure:true})}
on('#retry-pending',resumePending);
on('[data-cancel-order]',b=>{const id=Number(b.dataset.cancelOrder);if(readyToTrade())openTrade('確認撤單',`撤銷委託 #${id}，退回還沒成交的圈存。`,'確認撤單',{payload:{action:'cancel_order',instruction_id:id}})});
on('[data-position-side]',({dataset:{positionSide:side,positionSymbol:symbol}})=>{
 if(!readyToTrade())return;const c=state.companies.find(c=>c.symbol===symbol);
 if(owns(c,side)<1)notify('沒有可以操作的股數，都被掛單圈存了。');else simpleMode?simpleOrder(symbol,side):quickOrder(c,side)});

/* ---- 其他 ---- */
on('[data-close]',b=>$('#'+b.dataset.close).close());
on('[data-action=join]',()=>act(null,async()=>{await api({action:'join'});await refreshAfterWrite();notify('已加入競賽。')}));
on('[data-action=logout]',()=>{if(!state.user.quick||confirm('這個帳號沒有密碼，登出後就回不來了。確定要登出嗎？'))act(null,async()=>{await api({action:'logout'});location.reload()})});
window.visualViewport?.addEventListener('resize',()=>document.body.classList.toggle('keyboard-open',innerHeight-visualViewport.height>150));
route();shownHash=location.hash;refresh();
setInterval(()=>{updateConnection();if(!document.hidden)refresh()},1000);
for(const [target,type] of [[document,'visibilitychange'],[window,'online']])target.addEventListener(type,()=>{if(!document.hidden)refresh()});
