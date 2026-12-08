'use strict';
/* Simple mode (2026-12-08), the default: for people who never traded. One price line, good and bad news, and two buttons,
   買進 (how much money) and 賣出 (half or all). Limit orders, short selling, the order book, candles and the analysis pages
   are in advanced mode; the button in the top bar switches and reloads. Loaded before game.js, whose helpers it uses. */
const simpleMode=(()=>{try{return localStorage.getItem('tide-mode')!=='advanced'}catch{return true}})();
document.body.dataset.mode=simpleMode?'simple':'advanced';
const dollars=c=>'NT$ '+Math.round((c||0)/100).toLocaleString('zh-TW');
/** 賺 / 賠 with the amount and, when the cost is known, the percentage. */
function gain(cents,cost){const v=Math.round(cents/100),p=cost>0?cents/cost*100:null,text=p===null||Math.abs(p)<.05?'':`（${p>=0?'+':''}${p.toFixed(1)}%）`;return v===0?'<b class="flat">不賺不賠</b>':`<b class="${v>0?'up':'down'}">${v>0?'賺':'賠'} ${dollars(Math.abs(cents))}${text}</b>`}
const holding=c=>(state?.portfolio?.positions||[]).find(x=>x.symbol===c?.symbol&&x.quantity>0);
const freeCash=()=>state?.portfolio?.available_cash_cents??state?.portfolio?.cash_cents??0;
/** Polling renders every second; replacing unchanged HTML would swallow a tap. */
function setHTML(el,html){if(el.simpleHTML!==html)el.innerHTML=el.simpleHTML=html}

/** The trade card: a side panel on a computer, a bar above the bottom navigation on a phone. */
function renderSimpleTrade(){
 const c=current(),p=state.portfolio,h=holding(c),box=$('#simple-trade');if(!c)return;
 const buttons=`<div class="simple-buttons"><button type="button" class="simple-buy" data-simple-side="buy">買進</button><button type="button" class="simple-sell" data-simple-side="sell" ${h?'':'data-none="1"'}>賣出</button></div>`;
 setHTML(box,!state.user?`<p class="simple-state"><b>想玩看看？</b><span>註冊就有 10 萬元虛擬本金，不是真的錢。</span></p><div class="simple-buttons"><a class="simple-buy" href="?auth=register">免費註冊</a><a class="simple-login" href="?auth=login">登入</a></div>`
  :!p?'<p class="simple-state"><b>還沒加入競賽</b><span>按上方的「加入競賽」就能開始。</span></p>'
  :indexView?'<p class="simple-state"><b>大盤不能買賣</b><span>它是十家公司合起來的平均表現。想買股票，點上面任何一家公司。</span></p>'
  :`<p class="simple-state">${h?`<b>你有 ${h.quantity.toLocaleString('zh-TW')} 股${esc(c.name)}</b><span>現在值 ${dollars(h.market_value_cents)}　${gain(h.unrealized_cents,h.cost_basis_cents)}</span>`:`<b>你還沒有${esc(c.name)}</b><span>可用現金 ${dollars(freeCash())}</span>`}</p>${buttons}`);
 box.querySelectorAll('[data-simple-side]').forEach(b=>b.disabled=busy||!canTrade()||!!b.dataset.none);
}
/** Shares that `budget` cents buy now, level by level through the visible book; a little is kept back for a price move. */
const sharesFor=(c,budget)=>Math.min(1000000,maxAffordable(c,'buy','market','IOC',Math.floor(budget)));

/** Buy by amount of money, sell half or all. A market order through the same dialog, idempotency key and retry as the ticket. */
function simpleOrder(symbol,side){
 if(!canTrade()||busy)return;if(pendingOrder()){resumePending();return}
 const company=()=>state.companies.find(c=>c.symbol===symbol),buy=side==='buy',cash=freeCash(),start=company(),max=start.available_quantity??start.owned_quantity??0;
 if(!buy&&max<1){notify('這檔股票目前沒有可以賣的股數。');return}
 const choices=buy?[...[100000,1000000,5000000].filter(v=>v<cash*.995).map(v=>[v,dollars(v)]),[cash*.995,'全部現金']]:max>1?[[Math.floor(max/2),'賣一半'],[max,'全部賣掉']]:[[max,'全部賣掉']];
 let pick=buy?Math.min(choices.length-1,1):choices.length-1;
 $('#trade-title').textContent=(buy?'買進':'賣出')+start.name;
 $('#trade-review').innerHTML=`<div class="simple-order"><p class="simple-ask">${buy?'要花多少錢？':`你有 ${max.toLocaleString('zh-TW')} 股，要賣多少？`}</p><div class="simple-choices">${choices.map(([,label],i)=>`<button type="button" data-choice="${i}">${label}</button>`).join('')}</div><p class="simple-result" aria-live="polite"></p></div>`;
 const box=$('#trade-review'),plan=()=>{const c=company(),q=buy?sharesFor(c,choices[pick][0]):choices[pick][0];return {c,q,w:bookWalk(c,side,q)}},
  update=()=>{if(!box.querySelector('.simple-order'))return;const {c,q,w}=plan(),h=holding(c);box.querySelectorAll('[data-choice]').forEach(b=>b.setAttribute('aria-pressed',String(Number(b.dataset.choice)===pick)));
   const html=!q?(c.best_ask_cents?`<span>一股要 ${dollars(c.best_ask_cents)}，這個金額不夠買 1 股。</span>`:'<span>現在沒有人在賣，等幾秒再試。</span>'):!w.filled?'<span>現在沒有人在買，等幾秒再試。</span>'
    :buy?`<span>大約買到</span><strong>${q.toLocaleString('zh-TW')} 股</strong><span>每股約 ${price2(w.avg)} 元，共 ${dollars(w.amount+w.fee)}</span>`
    :`<span>大約拿回</span><strong>${dollars(w.amount-w.fee)}</strong><span>${h?gain(w.amount-w.fee-Math.round(h.cost_basis_cents/h.quantity*w.filled),Math.round(h.cost_basis_cents/h.quantity*w.filled)):''}</span>`;
   setHTML(box.querySelector('.simple-result'),html)};
 box.oninput=box.onchange=null;box.onclick=e=>{const b=e.target.closest('[data-choice]');if(b&&!busy){pick=Number(b.dataset.choice);$('#trade-error').textContent='';update()}};
 trade={payload:null,live:update,quick:()=>{const {c,q,w}=plan();if(!q||!w.filled)return buy?'這個金額現在買不到，換一個金額試試。':'現在沒有人在買，等幾秒再試。';
  trade.payload={action:'order',symbol,side,quantity:q,order_type:'market',time_in_force:'IOC',idempotency_key:crypto.randomUUID()};trade.live=null;box.querySelectorAll('button').forEach(b=>b.disabled=true);return ''}};
 $('#trade-error').textContent='';$('#trade-back').disabled=false;$('#trade-back').textContent='取消';$('#trade-submit').textContent=buy?'確定買進':'確定賣出';$('#trade-dialog').dataset.side=side;update();showDialog('#trade-dialog');$('#trade-submit').focus();
}
/** What happened, in one sentence. */
function simpleResult(payload,r){
 const name=state.companies.find(c=>c.symbol===payload.symbol)?.name||payload.symbol,n=r.status==='filled'?payload.quantity:r.filled_quantity||0,buy=payload.side==='buy';
 if(!n)return '沒有成交：'+(r.reason?reasonText(r.reason):'價格剛好變動')+'。錢和股票都沒有動，可以再試一次。';
 return `${buy?'買到了':'賣掉了'}！${name} ${n.toLocaleString('zh-TW')} 股，${buy?'花了':'拿回'}約 ${dollars(n*r.price_cents+(buy?1:-1)*(r.fee_cents||0))}。${buy?'漲了就賺，隨時可以賣。':''}`;
}
function simpleSummary(p){const g=p.equity_cents-p.invested_cents;return [['總資產',dollars(p.equity_cents)],[g<0?'目前賠':'目前賺',`<span class="${g>0?'up':g<0?'down':'flat'}">${dollars(Math.abs(g))}</span>`],['名次',p.rank?`第 ${p.rank} 名`:'—']]}
function simpleAccount(p,s){
 const rows=(p.positions||[]).filter(x=>x.quantity>0),waiting=(s.instructions||[]).filter(i=>i.status==='pending').length,shorts=(p.short_positions||[]).filter(x=>x.quantity>0).length;
 return `<div class="simple-total"><small>總資產</small><strong>${dollars(p.equity_cents)}</strong><span>${gain(p.equity_cents-p.invested_cents,p.invested_cents)}</span><p>現金 ${dollars(p.cash_cents)}　名次 ${p.rank?`第 ${p.rank} 名`:'—'}</p></div>
 ${waiting||shorts?`<p class="balance-note">你在進階模式還有${[waiting?` ${waiting} 筆未成交的委託`:'',shorts?` ${shorts} 檔空單`:''].filter(Boolean).join('和')}。<button type="button" class="text-button" data-mode-switch>切換到進階模式處理</button></p>`:''}
 <h3>我的股票</h3>${rows.length?`<ul class="simple-holdings">${rows.map(x=>`<li><button type="button" class="simple-open" data-open-symbol="${esc(x.symbol)}"><b>${esc(x.name||x.company_name)}</b><small>${x.quantity.toLocaleString('zh-TW')} 股，現在值 ${dollars(x.market_value_cents)}</small>${gain(x.unrealized_cents,x.cost_basis_cents)}</button><button type="button" class="simple-sell" data-position-side="sell" data-position-symbol="${esc(x.symbol)}">賣出</button></li>`).join('')}</ul>`:'<p class="empty">你還沒有股票。<br><a class="button primary" href="#market">去挑一家公司</a></p>'}`;
}
/** Toast for news that starts while the page is open, so the next price move has a visible cause. */
let seenNews=null;
function announceNews(events){const fresh=seenNews?events.filter(e=>!seenNews.has(e.id)&&e.sentiment!=='neutral'):[];seenNews=new Set([...(seenNews||[]),...events.map(e=>e.id)]);
 if(fresh.length&&!document.querySelector('dialog[open]')&&$('#notice').hidden)notify((fresh[0].sentiment==='positive'?'好消息：':'壞消息：')+fresh[0].title)}

/** Administrators: one tap publishes strong good or bad news for the company on screen or the whole market (demo). */
let newsReadyAt=0;
function renderAdminNews(){
 const box=$('#admin-news');box.hidden=state.user?.role!=='admin';if(box.hidden)return;const c=current(),pair=(target,name)=>`<div class="admin-news-row"><b>${esc(name)}</b><button type="button" class="up" data-news="positive" data-news-target="${target}">好消息</button><button type="button" class="down" data-news="negative" data-news-target="${target}">壞消息</button></div>`;
 setHTML($('#admin-news-buttons'),(indexView||!c?'':pair(esc(c.symbol),c.name))+pair('all','全市場'));
 const wait=Math.ceil((newsReadyAt-Date.now())/1000);$('#admin-news-buttons').querySelectorAll('button').forEach(b=>b.disabled=busy||wait>0||!state.worker_online);$('#admin-news-wait').textContent=wait>0?`${wait} 秒後可以再發布`:'約 1 分鐘內漲或跌 2–3%，對手公司反向一半';
}
async function publishNews(button){if(busy)return;busy=true;renderAdminNews();$('#admin-news-error').textContent='';
 try{const d=await api({action:'admin_publish_news',target:button.dataset.newsTarget,sentiment:button.dataset.news,idempotency_key:crypto.randomUUID()});newsReadyAt=Date.now()+31000;seenNews?.add(d.intervention.event_id);await refreshAfterWrite();notify('已發布：'+d.intervention.event.title)}
 catch(e){$('#admin-news-error').textContent=e.message}finally{busy=false;updateConnection();renderAdminNews()}}

document.addEventListener('click',e=>{
 if(e.target.closest('[data-mode-switch]')){try{localStorage.setItem('tide-mode',simpleMode?'advanced':'simple')}catch{notify('瀏覽器不允許儲存設定，無法切換模式。');return}location.reload();return}
 const side=e.target.closest('[data-simple-side]');if(side){simpleOrder(selected,side.dataset.simpleSide);return}
 const news=e.target.closest('[data-news]');if(news){publishNews(news);return}
 const open=e.target.closest('[data-open-symbol]');if(open){selectStock(open.dataset.openSymbol);indexView=false;render();location.hash='market';scrollTo(0,0)}
});
