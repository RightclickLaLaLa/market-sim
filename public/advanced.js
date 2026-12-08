'use strict';
/* 進階模式的畫面：股票清單、五檔、下單表單、委託／成交／持股、我的。
   下單的算法（bookWalk、maxShares）簡單模式也在用。 */
const reasonName={user_cancelled:'使用者撤單',maintenance_cover:'維持率不足，強制平倉',insufficient_cash:'可用資金不足',insufficient_margin:'保證金不足',insufficient_cash_at_fill:'成交時可用資金不足',insufficient_margin_at_fill:'成交時保證金不足',insufficient_shares:'現股可賣股數不足',insufficient_short:'空單可買回股數不足',insufficient_short_shares:'空單可買回股數不足',insufficient_collateral:'空單鎖定款不夠，找管理員處理',no_liquidity:'市場上沒有對手掛單',partial_no_liquidity:'對手掛單不夠，剩下的股數取消了',requote:'造市商更新報價',price_limit:'超出今日漲跌停',short_risk_error:'空單需管理員處理',cover_exceeds_locked_funds:'買回金額超出鎖定款',instruction_not_pending:'委託已不在委託簿上',expired_end_of_day:'ROD 當日有效，收盤後自動取消',fok_not_filled:'FOK 不能馬上全部成交，整筆取消',too_many_pending_orders:'同時最多保留 20 筆未成交委託',opposite_position_open:'同檔股票需先平倉反向部位'};
const reasonText=r=>reasonName[r]||'委託停止了，看一下可用資金和交易規則', note=text=>text?`<small class="instruction-reason">${text}</small>`:'';
const stock=x=>`${esc(x.company_name||x.name)} <small>${symTag(x)}</small>`;

/* ---- 下單的算法（跟伺服器一樣，送出前先算給玩家看） ---- */
const fee=amount=>Math.ceil(amount*399/1e6); // 手續費 0.0399%，無條件進位到分
const tickOf=p=>p<1000?1:p<5000?5:p<10000?10:p<50000?50:p<100000?100:500; // 升降單位（分）
const owns=(c,side)=>side==='sell'?c.available_quantity??c.owned_quantity??0:c.cover_quantity??0;
const bestPrice=(c,side)=>buying(side)?c.best_ask_cents:c.best_bid_cents;
/** 委託簿裡別人掛的單（最多 10 檔）：自己的掛單不會跟自己成交，要扣掉。 */
function bookLevels(c,side){
 const mine={};
 for(const i of state.instructions||[])if(i.symbol===c.symbol&&i.status==='pending'&&i.order_type==='limit'&&buying(i.side)!==buying(side))mine[i.limit_price_cents]=(mine[i.limit_price_cents]||0)+i.quantity-i.filled_quantity;
 return ((c.depth||c.book)?.[buying(side)?'asks':'bids']||[]).map(l=>({...l,quantity:l.quantity-(mine[l.price_cents]||0)})).filter(l=>l.quantity>0)}
/** 從最好的價格一檔一檔吃，q 股現在能成交多少。 */
function bookWalk(c,side,q,limit=null){
 let filled=0,amount=0,fees=0;
 for(const {price_cents:p,quantity} of bookLevels(c,side)){
  if(filled>=q||limit!==null&&(buying(side)?p>limit:p<limit))break;
  const n=Math.min(q-filled,quantity);filled+=n;amount+=n*p;fees+=fee(n*p)}
 return {filled,amount,fee:fees,avg:filled?Math.round(amount/filled):null}}
/** cash 最多能買（或放空）幾股。限價用限價算；市價照五檔一檔一檔算，ROD 剩下的用漲停價算。 */
function maxShares(c,{side,type='market',tif='IOC',price},cash,leverage=1){
 const each=p=>p/leverage+p*.000399+1;
 if(type==='limit')return price?Math.floor(cash/each(price)):0;
 let q=0;
 for(const l of bookLevels(c,side)){const n=Math.min(l.quantity,Math.floor(cash/each(l.price_cents)));q+=n;cash-=n*each(l.price_cents);if(n<l.quantity)break}
 return tif==='ROD'?q+Math.floor(cash/each(c.limit_up_cents)):q}
/** 一張委託的金額：w 是現在能成交的部分，rest 是剩下的股數，hold 是要先圈存的錢。 */
function costOf(c,{side,type,tif,q,price}){
 const limit=type==='limit',w=bookWalk(c,side,q,limit?price:null),rest=q-w.filled,amount=limit?q*price:w.amount,fees=limit?fee(amount):w.fee,up=rest*c.limit_up_cents;
 return {w,rest,fee:fees,total:side==='sell'?amount-fees:amount+fees,amount,hold:amount+fees+(!limit&&tif==='ROD'?up+fee(up):0)}}
const goodQuantity=q=>Number.isSafeInteger(q)&&q>0&&q<=1e6;
/** 委託有什麼問題；沒問題回傳空字串。 */
function problem(c,o){
 const {side,type,tif,q,price}=o;
 if(!goodQuantity(q))return '股數要是 1–1,000,000 的整數。';
 if(type==='limit'){
  if(!price)return '限價最少 1 元，最多到小數兩位。';
  const t=tickOf(price),low=price-price%t;
  if(price%t)return `限價要符合升降單位：這個價位每檔 ${price2(t)} 元，可改為 ${price2(low)} 或 ${price2(low+t)} 元。`;
  if(price<c.limit_down_cents||price>c.limit_up_cents)return `限價要在今天的漲跌停 ${price2(c.limit_down_cents)}–${price2(c.limit_up_cents)} 元之間。`}
 else if(!price&&tif!=='ROD')return '現在沒有對手掛單可以成交，可以改用限價單或市價 ROD。';
 if(!opening(side))return q>owns(c,side)?side==='sell'?'超過現股可賣股數。':'超過空單可買回股數。':'';
 const {hold,rest}=costOf(c,o);
 return hold<=freeCash()?'':type==='market'&&rest?`沒有馬上成交的股數用漲停價 ${price2(c.limit_up_cents)} 圈存，共需 ${money(hold)}，可用資金不夠。減少股數，或按「最大」。`:'可用資金不足（含手續費）。'}
const totalName={buy:'預估金額（含手續費）',cover:'預估金額（含手續費）',sell:'預估收入（扣手續費）',short:'預估自有保證金'};
/** 現在成交多少、剩下的會怎樣。 */
function outcome({side,type,tif},{w,rest}){
 return (w.filled?`目前委託簿可以馬上成交 ${w.filled} 股，均價約 ${price2(w.avg)}。`:'')
  +(rest<=0?'':{FOK:'不能一次全部成交，整筆會取消。',IOC:`剩下 ${rest} 股直接取消。`,ROD:`剩下 ${rest} 股掛到今天收盤${type==='market'&&opening(side)?'，先用漲停價圈存，成交後退差額':'，隨時可以撤單'}。`}[tif])
  +({short:'另鎖定放空收入。',cover:'由空單鎖定款支付。'}[side]||'')}
const centsOf=text=>/^\d+(\.\d{1,2})?$/.test(text.trim())&&Math.round(text*100)>=100?Math.round(text*100):null;
const orderPayload=(c,o)=>({action:'order',symbol:c.symbol,side:o.side,quantity:o.q,order_type:o.type,time_in_force:o.tif,...(o.type==='limit'&&{limit_price_cents:o.price}),idempotency_key:crypto.randomUUID()});

/* ---- 下單表單 ---- */
function ticketOrder(){
 const [side,type,tif]=['side','type','tif'].map(k=>$('#ticket-'+k).value);
 return {side,type,tif,q:Number($('#ticket-quantity').value),price:type==='limit'?centsOf($('#ticket-limit').value):bestPrice(current(),side)}}
function renderTicket(){
 const c=current();if(!c)return;
 const o=ticketOrder(),{side,type,tif,q,price}=o,t=costOf(c,{...o,q:goodQuantity(q)?q:0});
 $$('[data-ticket-side]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.ticketSide===side));
 $('#ticket-form').dataset.side=side;
 $('#ticket-limit').placeholder=`每檔 ${price2(tickOf(c.price_cents))} 元`;
 $('#ticket-limit-wrap').hidden=type!=='limit';
 $('#ticket-submit').textContent=state.user?`檢查${sideName[side]}委託`:'登入或註冊後就能下單';
 $('#ticket-symbol').textContent=symTag(c)+' '+c.name;
 $('#ticket-price').innerHTML=`<span>買價 <b class="down">${c.best_bid_cents?price2(c.best_bid_cents):'—'}</b></span><span>賣價 <b class="up">${c.best_ask_cents?price2(c.best_ask_cents):'—'}</b></span><small>今日漲跌停 ${price2(c.limit_down_cents)}–${price2(c.limit_up_cents)}</small>`;
 $('#ticket-type-help').textContent=(type==='limit'?'只在你指定的價格或更好時成交，':'照目前最好的價格成交，')+{ROD:'沒成交的掛到今天收盤。',IOC:'沒成交的直接取消。',FOK:'不能一次全部成交就整筆取消。'}[tif];
 $('#ticket-balances').innerHTML=pairs([opening(side)?['可用資金',money(freeCash())]:[side==='sell'?'現股可賣':'空單可買回',owns(c,side)+' 股']]);
 const held=type==='market'&&t.rest&&tif==='ROD'&&opening(side);
 $('#ticket-estimate').innerHTML=!price&&type==='market'&&tif!=='ROD'?`<span>目前沒有${buying(side)?'賣單':'買單'}可成交</span><strong>—</strong><small>可以改用限價單，或用市價 ROD 掛著等成交。</small>`
  :`<span>${held?'要圈存（沒成交的部分用漲停價算）':totalName[side]}</span><strong>${money(held?t.hold:t.total)}</strong><small>手續費約 ${money(t.fee)}。${outcome(o,t)}</small>`}
function ticketChanged(){$('#ticket-error').textContent='';renderTicket()}
/** 限價只屬於一檔股票，換股票就清掉。 */
function selectStock(symbol){if(symbol!==selected){$('#ticket-limit').value=$('#ticket-error').textContent=''}selected=symbol;indexView=false}
$('#ticket-form').addEventListener('input',ticketChanged);
$('#ticket-type').addEventListener('change',()=>{$('#ticket-tif').value=$('#ticket-type').value==='limit'?'ROD':'IOC';ticketChanged()});
$('#ticket-stock').onchange=e=>{selectStock(e.target.value);render()};
$('#stock-filter').oninput=()=>{if(state)renderCompanies()};
$('#ticket-form').onsubmit=e=>{
 e.preventDefault();if(!readyToTrade())return;
 const c=current(),o=ticketOrder(),error=problem(c,o),{side,type,tif,q,price}=o;
 $('#ticket-error').textContent=error;if(error)return;
 const t=costOf(c,o);
 openTrade('確認委託',`<h3>${sideName[side]} ${symTag(c)} ${esc(c.name)}</h3><dl>${pairs([['股數',q+' 股'],['委託種類',`${type==='limit'?'限價 '+money(price):'市價'} · ${tifName[tif]}`],[totalName[side],money(t.total)],...(t.hold!==t.total&&opening(side)?[['圈存金額',money(t.hold)]]:[])])}</dl><p>${outcome(o,t)}</p>`,'確認送出',{payload:orderPayload(c,o)})};

/** 持股旁的「賣出／買回」：直接在小視窗下單，不必離開頁面。 */
function quickOrder(c,side){
 const max=owns(c,side),sell=side==='sell',held=(sell?holding:shorting)(c),avg=held&&Math.round((sell?held.cost_basis_cents:held.proceeds_cents)/held.quantity)||null,best=bestPrice(c,side),box=$('#trade-review');
 const read=()=>{const type=box.querySelector('[name=quick-type]:checked').value;return {side,type,tif:$('#quick-tif').value,q:Number($('#quick-quantity').value),price:type==='limit'?centsOf($('#quick-limit').value):best}};
 const update=()=>{
  const o=read(),ok=goodQuantity(o.q),t=costOf(c,{...o,q:ok?o.q:0}),n=o.type==='limit'?o.q:t.w.filled,gain=avg?(sell?1:-1)*(t.amount-avg*n)-t.fee:null;
  $('#quick-limit').hidden=o.type!=='limit';
  box.querySelectorAll('[data-quick-fraction]').forEach(b=>b.setAttribute('aria-pressed',part(b)===o.q));
  box.querySelector('.quick-note').textContent=ok?outcome(o,t):'';
  box.querySelector('.quick-estimate').innerHTML=!ok||!o.price?'':`${sell?'預估入帳':'預估支付'} <strong>${money(t.total)}</strong>（手續費約 ${money(t.fee)}）${gain===null?'':` · 預估已實現損益 <strong class="${tone(gain,'flat')}">${gain>=0?'+':''}${money(gain)}</strong>`}`};
 const part=b=>Math.max(1,Math.floor(max*b.dataset.quickFraction));
 openTrade(`${sideName[side]} ${symTag(c)} ${c.name}`,`<div class="quick-order"><dl class="quick-facts">${pairs([[sell?'可賣':'可買回',max+' 股'],[sell?'平均成本':'平均放空價',avg?price2(avg):'—'],[sell?'最佳買價':'最佳賣價',best?price2(best):'—'],['漲跌停',price2(c.limit_down_cents)+'–'+price2(c.limit_up_cents)]])}</dl>
  <fieldset class="quick-qty"><legend>股數</legend><div class="quick-presets">${[[1,'全部'],[.5,'一半'],[.25,'1/4']].map(([f,l])=>`<button type="button" data-quick-fraction="${f}">${l}</button>`).join('')}</div><input id="quick-quantity" type="number" inputmode="numeric" min="1" max="${max}" value="${max}" aria-label="股數"></fieldset>
  <fieldset class="quick-type"><legend>委託種類</legend><label><input type="radio" name="quick-type" value="market" checked> 市價</label><label><input type="radio" name="quick-type" value="limit"> 限價</label><input id="quick-limit" type="text" inputmode="decimal" value="${best?price2(best):''}" aria-label="限價（元）" hidden><label class="quick-tif">有效期別 <select id="quick-tif">${Object.entries(tifName).map(([k,v])=>`<option value="${k}"${k==='IOC'?' selected':''}>${v}</option>`).join('')}</select></label></fieldset>
  <p class="quick-estimate" aria-live="polite"></p><p class="quick-note"></p></div>`,`確認${sideName[side]}`,{prepare(){const o=read(),error=problem(c,o);if(!error)trade.payload=orderPayload(c,o);return error}},'取消');
 box.onclick=e=>{const b=e.target.closest('[data-quick-fraction]');if(b){$('#quick-quantity').value=part(b);update()}};
 box.oninput=e=>{if(e.target?.name==='quick-type')$('#quick-tif').value=e.target.value==='limit'?'ROD':'IOC';update()};update();$('#quick-quantity').select()}

/* ---- 畫面 ---- */
const quoteHead=(name,sub,cents,bps,ref,extra='')=>`<div class="detail-head"><div><h2>${esc(name)}</h2><small>${esc(sub)}</small>${extra}</div><div class="quote"><strong class="detail-price">${price2(cents)}</strong><span class="today">${change((bps||0)/100)}</span><small>較參考價 ${price2(ref)}</small></div></div>`;
let lastPrices={};
function renderCompanies(){
 const word=$('#stock-filter').value.trim().toLowerCase(),ix=state.market_index,row=(key,on,name,sub,cents,bps)=>`<button class="company-row ${key?'':'index-row'}" data-key="${key||'index'}" ${key&&`data-symbol="${key}"`} aria-pressed="${on}"><span><strong>${esc(name)}</strong><small>${esc(sub)}</small></span><span class="quote"><b>${price2(cents)}</b>${change((bps||0)/100)}</span></button>`;
 const list=state.companies.filter(c=>(c.name+c.symbol+(c.ticker||'')+c.sector).toLowerCase().includes(word));
 morph($('#companies'),(ix&&!word?row('',indexView,'大盤',ix.name,ix.value_cents,ix.day_change_bps):'')+list.map(c=>row(c.symbol,!indexView&&c.symbol===selected,c.name,symTag(c),c.price_cents,c.day_change_bps)).join('')||'<p class="empty">找不到這檔股票。</p>');
 for(const c of list){
  const v=c.price_cents-(lastPrices[c.symbol]??c.price_cents),side=tone(v);lastPrices[c.symbol]=c.price_cents;
  if(v&&!calm.matches)$(`.company-row[data-symbol="${c.symbol}"] b`)?.animate([{background:`var(--${side}-soft)`,color:`var(--${side})`},{}],1000)}}
function renderBook(c){
 const {bids=[],asks=[]}=c.book||{},most=Math.max(1,...[...bids,...asks].map(l=>l.quantity));
 const rows=(list,side,none)=>list.map(l=>`<tr class="${side}" data-key="${side+l.price_cents}"><td><button type="button" class="book-price" data-book-price="${l.price_cents}" aria-label="以 ${price2(l.price_cents)} 元帶入限價">${price2(l.price_cents)}</button></td><td class="book-qty"><span class="depth" data-css="width:${Math.round(l.quantity*100/most)}%"></span><span>${count(l.quantity)}</span></td></tr>`).join('')||`<tr class="${side}"><td colspan="2" class="empty">${none}</td></tr>`;
 morph($('#order-book'),`<table class="book"><thead><tr><th scope="col">價格</th><th scope="col">股數</th></tr></thead><tbody>${rows([...asks].reverse(),'ask','目前沒有賣單')}<tr class="book-mid" data-key="mid"><td colspan="2">最後成交 ${price2(c.price_cents)}</td></tr>${rows(bids,'bid','目前沒有買單')}</tbody></table>`)}
function renderIndex(s,ix){
 const n=f=>s.companies.filter(c=>f(c.day_change_bps||0)).length,weight=c=>c.index_weight_bps||0;
 morph($('#company-detail'),quoteHead('大盤指數',ix.name+' '+ix.symbol,ix.value_cents,ix.day_change_bps,ix.reference_cents,`<small class="breadth">今日 <span class="up">漲 ${n(v=>v>0)}</span> <span class="flat">平 ${n(v=>!v)}</span> <span class="down">跌 ${n(v=>v<0)}</span></small>`));
 morph($('#index-parts-body'),table(['股票','權重','今日'],[...s.companies].sort((a,b)=>weight(b)-weight(a)).map(c=>[esc(c.name),(weight(c)/100).toFixed(1)+'%',change((c.day_change_bps||0)/100)]))+'<p class="muted book-hint">十家公司按市值（股數 × 股價）加權，開市時是 1000 點。</p>')}
function renderStock(s,c){
 const rival=s.companies.find(x=>x.symbol===c.rival_symbol);
 morph($('#company-detail'),quoteHead(c.name,symTag(c)+' · '+c.sector,c.price_cents,c.day_change_bps,c.reference_cents));
 morph($('#company-info-body'),`<dl class="profile">${pairs([['今日漲跌停',price2(c.limit_down_cents)+' – '+price2(c.limit_up_cents)],['市值',inYi(c.market_cap_cents)],['發行股數',(c.shares_outstanding/1e8).toFixed(1)+' 億股'],['占大盤權重',((c.index_weight_bps||0)/100).toFixed(1)+'%'],['波動程度',esc(c.volatility_label||'中')]])}</dl>${rival?`<p class="rival-note">競爭對手：${esc(rival.name)}（${esc(rival.symbol)}）。兩家搶同一批客戶，${esc(rival.name)}出好消息時${esc(c.name)}會小跌，出壞消息時會小漲，幅度約一半。</p>`:''}`);
 renderBook(c)}
const newsName=v=>`<span class="sentiment ${tone(v)}">${v>0?'利多':v<0?'利空':'中性'}</span>`;
const newsHTML=(events,symbol)=>events.length?`<ul class="news-lines">${events.map(e=>{const {v,rival}=newsFor(e,symbol);return `<li data-key="${esc(e.id)}">${newsName(v)}<span>${rival?'<b>對手消息</b> ':''}${esc(e.title)}</span><time>${newsLive(e)?'影響中 ':''}${time(e.active_at,{hour:'2-digit',minute:'2-digit'})}</time></li>`}).join('')}</ul>`:'<p class="empty">最近沒有這家公司的消息。</p>';
const eventsHTML=events=>events.map(e=>{
 const rivals=(e.effects||[]).filter(x=>x.kind==='competitor'),state=e.cancelled_at?'已終止':Date.parse(e.active_at)>marketMs()?'待生效':newsLive(e)?'影響中，有效至':'已到期';
 return `<article class="event" data-key="${esc(e.id)}"><small>${newsName(newsFor(e).v)}${e.source==='admin_agent'?`管理員 Agent · ${esc(e.actor_name)} · `:''}${esc(e.target_name)} · ${date(e.active_at)}</small><p>${esc(e.title)}</p>${rivals.length?`<p class="event-effects">競爭影響：${rivals.map(x=>esc(x.symbol)+' '+change(x.impact_bps/100)).join(' · ')}</p>`:''}<small>${state}：${date(e.expires_at)}</small></article>`}).join('')||'<p class="empty">目前沒有消息，有新消息會自動出現。</p>';

function holdingsHTML(p){
 if(!p)return '<p class="empty">登入後查看持股。</p>';
 const row=(x,side,kind,value,bad=false)=>[stock(x),kind,x.quantity,money(value),money(x.unrealized_cents),`<button data-position-side="${side}" data-position-symbol="${esc(x.symbol)}" ${bad?'data-blocked disabled':''}>${sideName[side]}</button>`];
 return table(['股票','部位','股數','市值 / 負債','未實現損益','操作'],[...p.positions.map(x=>row(x,'sell','現股',x.market_value_cents)),
  ...p.short_positions.map(x=>row(x,'cover',`空單${note(`維持率 ${Number(x.maintenance_pct||0).toFixed(1)}%`)}${x.risk_error?'<small class="error instruction-reason">空單有問題，找管理員處理</small>':''}`,x.liability_cents,x.risk_error))],'目前沒有現股或空單。')}
const statusText=i=>i.filled_quantity>0&&i.status!=='filled'?i.status==='pending'?'部分成交':'部分成交，餘量取消':{pending:'委託中',filled:'已成交',cancelled:'已撤銷'}[i.status];
function renderInstructions(){
 const all=state.instructions||[],filter=$('#instruction-filter').value,waiting=all.filter(i=>i.status==='pending').length;
 $('#ticket-pending').hidden=!waiting;$('#ticket-pending').textContent=`未成交 ${waiting} 筆`;
 morph($('#instructions-content'),table(['時間','股票','方向','種類 / 價格','成交 / 股數','狀態','操作'],all.filter(i=>filter==='all'||(i.status==='pending')===(filter==='pending')).map(i=>[date(i.created_at),stock(i),sideName[i.side],
  (i.order_type==='limit'?'限價 '+money(i.limit_price_cents):'市價')+note(esc(i.time_in_force)),`${i.filled_quantity??(i.status==='filled'?i.quantity:0)} / ${i.quantity}${note(i.price_cents&&'均價 '+money(i.price_cents))}`,statusText(i)+note(i.reason&&reasonText(i.reason)),i.status==='pending'?`<button data-cancel-order="${i.id}">撤單</button>`:'—']),state.user?'這裡目前沒有委託。還沒成交的委託可以在這裡撤單。':'登入後查看委託。'));
 updateConnection()}
const party=(name,bot)=>bot?`<span class="bot-name" title="機器人">${esc(name)}</span>`:`<b>${esc(name)}</b>`;
function renderAdvanced(s){
 const c=current(),p=s.portfolio,ix=indexView&&s.market_index,cash=[['可用資金',money(p?.available_cash_cents)],['委託圈存',money(p?.reserved_cash_cents)],['總資產',money(p?.equity_cents)]];
 renderCompanies();
 $('#book-section').hidden=$('#company-info').hidden=!!ix;$('#index-parts').hidden=!ix;
 ix?renderIndex(s,ix):renderStock(s,c);
 morph($('#related-events'),newsHTML(s.events.filter(e=>ix?e.scope==='market':(e.affected_symbols||[]).includes(c.symbol)).slice(0,5),ix?null:c.symbol));
 morph($('#trade-tape'),table(['時間','股票','價格','股數','買方 → 賣方'],(s.trades||[]).slice(0,15).map(f=>[time(f.at),symTag(f.symbol),`<span class="${f.taker_side==='buy'?'up':'down'}">${price2(f.price_cents)}</span>`,count(f.quantity),`<span class="parties">${party(f.buyer,f.buyer_is_bot)} → ${party(f.seller,f.seller_is_bot)}</span>`]),'還沒有成交。'));
 morph($('#ranking'),table(['排名','參賽者','總資產','額外發放','報酬率'],s.leaderboard.map(r=>[r.rank,esc(r.name),money(r.equity_cents),money(r.grants_cents),change(r.return_pct)]),'還沒有人參加。',i=>s.leaderboard[i].is_me?'me':''));
 $('#market-summary').hidden=!p;
 if(p)morph($('#market-summary'),pairs([...cash,['報酬率',pct(p.return_pct)],['排名',p.rank||'—']],['small','strong']));
 morph($('#portfolio-content'),!p?'<h2>取個名字就能進場</h2><p>不用設密碼、挑個頭像就能開始下單並查看自己的資產和成交。</p><p><button type="button" class="primary" data-start="login">免密碼開始玩</button> <a href="?auth=login&amp;mode=password">密碼登入</a></p>'
  :`<div class="profile-bar">${face(s.user.name,s.user.avatar)}<b>${esc(s.user.name)}</b><button type="button" class="avatar-edit" data-open-avatar>換頭像</button></div><h2>資產總覽</h2><div class="summary">${pairs([...cash,['空單鎖定款',money(p.short_collateral_cents)],['空單負債',money(p.short_liability_cents)]],['small','strong'])}</div><h3>持股</h3>${holdingsHTML(p)}<h3>投入本金與額外發放</h3><p class="muted">初始本金 ${money(p.initial_cash_cents)} · 累計額外發放 ${money(p.grants_cents)} · 投入本金合計 ${money(p.invested_cents)}。報酬率用投入本金計算。</p>${table(['日期','額外發放','原因'],(s.funding_history||[]).map(g=>[date(g.created_at),money(g.amount_cents),esc(g.reason)]),'沒有額外發過錢。')}`);
 renderInstructions();
 morph($('#executions-content'),(s.user?'<p class="csv-link"><a href="game-api.php?resource=trades_csv" download>下載全部成交明細（CSV）</a></p>':'')+table(['時間','股票','方向','股數','成交價','金額','手續費'],s.orders.map(o=>[date(o.created_at),stock(o),sideName[o.side]+(o.source?.endsWith('_cover')?'（強制平倉）':''),o.quantity,money(o.price_cents),money(o.amount_cents),money(o.fee_cents)]),'還沒有成交。'));
 morph($('#holdings-content'),holdingsHTML(p));
 renderTicket()}
async function loadBots(){
 try{morph($('#bot-list'),table(['機器人','策略','現金','持股市值','總資產'],(await server({resource:'bots'})).bots.map(b=>[esc(b.name),esc(b.description),money(b.cash_cents),money(b.holdings_value_cents),money(b.equity_cents)])))}
 catch(e){$('#bot-list').textContent=e.message}}

/* ---- 點擊 ---- */
function selectTab(tab){$$('[data-tab]').forEach(b=>{const on=b===tab;b.setAttribute('aria-selected',on);b.tabIndex=on?0:-1;$('#'+b.getAttribute('aria-controls')).closest('[role=tabpanel]').hidden=!on})}
$('.activity-tabs').onkeydown=e=>{const tabs=$$('[data-tab]'),i=tabs.indexOf(document.activeElement),to={ArrowLeft:i-1,ArrowRight:i+1,Home:0,End:-1}[e.key];if(to===undefined)return;e.preventDefault();const next=tabs.at(to%tabs.length);selectTab(next);next.focus()};
$('#instruction-filter').onchange=renderInstructions;
$('#ticket-pending').onclick=()=>{$('#instruction-filter').value='pending';renderInstructions();selectTab($('#tab-instructions'));$('.activity').scrollIntoView()};
on('[data-book-price]',b=>{$('#ticket-type').value='limit';$('#ticket-tif').value='ROD';$('#ticket-limit').value=price2(b.dataset.bookPrice);ticketChanged();if(innerWidth<=900)setMobile('trade');$('#ticket-limit').focus({preventScroll:true})});
on('[data-ticket-side]',b=>{$('#ticket-side').value=b.dataset.ticketSide;ticketChanged()});
on('[data-ticket-preset]',b=>{
 const c=current(),o=ticketOrder(),max=opening(o.side)?maxShares(c,o,freeCash()):owns(c,o.side);if(!o.price&&o.tif!=='ROD')return;
 $('#ticket-quantity').value=Math.max(1,Math.min(1e6,Math.floor(max*b.dataset.ticketPreset)));ticketChanged()});
on('.company-row',b=>{if(b.dataset.symbol)selectStock(b.dataset.symbol);else indexView=true;render()});
on('[data-tab]',selectTab);
