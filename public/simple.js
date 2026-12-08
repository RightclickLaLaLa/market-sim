'use strict';
/* Simple mode (2026-12-08), the default: for people who never traded. Home (#market) is the player's total, a map of the
   ten companies and what people just did; a tile opens its company (#stock-RCAI) with a price line, news, 買進 and 賣出.
   Limit orders, short selling, the order book, candles and the analysis pages are in advanced mode; the switch is at the end
   of 我的. Loaded before game.js, whose helpers it uses. Under the price line: company.js. Motion: motion.js. */
const simpleMode=(()=>{try{return localStorage.getItem('tide-mode')!=='advanced'}catch{return true}})();
document.body.dataset.mode=simpleMode?'simple':'advanced';
const dollars=c=>'$'+Math.round((c||0)/100).toLocaleString('zh-TW');
/** 賺 / 賠 with the amount and, when the cost is known, the percentage. */
function gain(cents,cost){const v=Math.round(cents/100),p=cost>0?cents/cost*100:null,text=p===null||Math.abs(p)<.05?'':`（${Math.abs(p).toFixed(1)}%）`;return v===0?'<b class="flat">不賺不賠</b>':`<b class="${v>0?'up':'down'}">${v>0?'賺':'賠'} ${dollars(Math.abs(cents))}${text}</b>`}
const holding=c=>(state?.portfolio?.positions||[]).find(x=>x.symbol===c?.symbol&&x.quantity>0);
const freeCash=()=>state?.portfolio?.available_cash_cents??state?.portfolio?.cash_cents??0;

/** The map: area follows company size at the first load, so tiles never jump; colour follows today's change. */
let mapBoxes=null,mapFor='';
function mapLayout(companies,w,h){
 const key=companies.map(c=>c.symbol).join()+w;if(mapFor===key)return mapBoxes;mapFor=key;
 const items=companies.map(c=>({s:c.symbol,v:Math.max(1,c.market_cap_cents||1)**.55})),floor=.65*items.reduce((a,i)=>a+i.v,0)/items.length;items.forEach(i=>i.v=Math.max(i.v,floor)); // room for a name on the smallest
 items.sort((a,b)=>b.v-a.v);const total=items.reduce((a,i)=>a+i.v,0);items.forEach(i=>i.a=i.v/total*w*h);
 // Squarified treemap: fill the short side while that keeps the tiles close to squares.
 const out={};let x=0,y=0,cw=w,ch=h,row=[];
 const sum=r=>r.reduce((a,i)=>a+i.a,0),worst=(r,side)=>{const t=sum(r)/side;return Math.max(...r.map(i=>Math.max(t*t/i.a,i.a/(t*t))))};
 const place=()=>{const wide=cw>=ch,t=sum(row)/(wide?ch:cw);let p=0;for(const i of row){const l=i.a/t;out[i.s]=(wide?[x,y+p,t,l]:[x+p,y,l,t]).map((v,k)=>v/(k%2?h:w)*100);p+=l}if(wide){x+=t;cw-=t}else{y+=t;ch-=t}row=[]};
 for(const i of items){const side=Math.min(cw,ch);if(row.length&&worst([...row,i],side)>worst(row,side))place();row.push(i)}place();return mapBoxes=out}
const wideScreen=matchMedia('(min-width:901px)');
function heroHTML(p){return `<div class="hero"><small>我的總資產</small><strong data-roll="${dollars(p.equity_cents)}"></strong><p>${gain(p.equity_cents-p.invested_cents,p.invested_cents)}<a href="#leaderboard">${rankText()}${chase(p)}</a></p></div>`}
/** What it takes to pass the next player. */
function chase(p){const {rows}=rankingRows(state,null),at=rows.findIndex(r=>r.is_me),me=rows[at];if(!me)return '';const ahead=rows.filter(r=>r.rank<me.rank).at(-1),behind=rows.find(r=>r.rank>me.rank),gap=x=>'$'+(Math.ceil(Math.abs(x.return_pct-me.return_pct)*p.invested_cents/1e4)+1).toLocaleString('zh-TW');return ahead?`，再賺 ${gap(ahead)} 超過 ${esc(ahead.name)}`:behind?`，領先 ${esc(behind.name)} ${gap(behind)}`:''}
function renderHome(s){
 const top=$('#home-top'),p=s.portfolio;top.hidden=!simpleMode||!indexView;if(top.hidden)return;
 const box=wideScreen.matches?[720,400]:[358,400],at=mapLayout(s.companies,...box),held=new Set((p?.positions||[]).filter(x=>x.quantity>0).map(x=>x.symbol));
 morph(top,`${p?heroHTML(p):'<div class="hero"><h2>給你 10 萬元，<br>你會買哪一家？</h2></div>'}
 <div class="map" role="group" aria-label="十家公司今天的漲跌">${s.companies.map(c=>{const v=c.day_change_bps||0,[l,t,w,h]=at[c.symbol],small=w/100*box[0]<84||h/100*box[1]<70,low=h/100*box[1]<100;return `<button type="button" class="tile ${v>0?'rose':v<0?'fell':''} ${small?'small':''} ${low?'low':''}" data-key="${esc(c.symbol)}" data-tile="${esc(c.symbol)}" data-css="left:${l.toFixed(2)}%;top:${t.toFixed(2)}%;width:${w.toFixed(2)}%;height:${h.toFixed(2)}%;--heat:${v?Math.round(40+Math.min(1,Math.abs(v)/300)*60):0}%"><span><b>${esc(c.name)}</b><em>${v>0?'+':''}${(v/100).toFixed(2)}%</em>${held.has(c.symbol)?'<i>持有</i>':''}</span></button>`}).join('')}</div>`);
}
/** Name, price and how far it moved over the range of the chart, or at the moment under the finger. */
let reading=null;
function renderSimpleHead(s){
 const ix=indexView&&s.market_index,c=current(),q=ix||c,now=ix?ix.value_cents:c.price_cents,r=reading||historyChart?.summary?.()||{change:(q.day_change_bps||0)/100,difference:(now-q.reference_cents)/100,when:'今天'},v=r.difference;
 morph($('#company-detail'),`<div class="s-head" data-key="${ix?'index':esc(c.symbol)}"><h2>${ix?'大盤 <small>十家公司合在一起</small>':`${esc(c.name)} <small>${esc(c.symbol)}</small>`}</h2><strong class="s-price" ${reading?'data-still="1"':''} data-roll="${reading?reading.price.toFixed(2):price2(now)}"></strong><p class="s-change"><b class="${v>0?'up':v<0?'down':'flat'}">${v>0?'▲':v<0?'▼':''} ${Math.abs(v).toFixed(2)}（${Math.abs(r.change).toFixed(2)}%）</b> ${r.when}</p></div>`);
 // The top bar takes over the name and price once they scroll away.
 if(!ix)morph($('#mini'),`<b>${esc(c.name)}</b><span class="${(c.day_change_bps||0)>0?'up':(c.day_change_bps||0)<0?'down':''}">${price2(c.price_cents)}</span>`);
}
addEventListener('scroll',()=>document.body.toggleAttribute('data-scrolled',scrollY>96),{passive:true});
/** Good and bad news, one line each, from this stock's side: a rival's good news is bad news here. */
function simpleNews(events,symbol){return events.length?`<ul class="s-news">${events.map(e=>{const fx=(e.effects||[]).find(x=>x.symbol===symbol),rival=fx?.kind==='competitor',v=rival?fx.impact_bps:({positive:1,negative:-1})[e.sentiment]||0,about=!symbol&&e.scope==='company'?(e.affected_symbols||[])[0]:null,live=!e.cancelled_at&&Date.parse(e.expires_at)>marketMs();return `<li data-key="${esc(e.id)}"><i class="${v>0?'up':v<0?'down':''}" aria-label="${v>0?'好消息':v<0?'壞消息':'消息'}">${v>0?'▲':v<0?'▼':'－'}</i><span>${about?`<button type="button" class="link" data-tile="${esc(about)}">${esc(e.title)}</button>`:esc(e.title)}<small>${rival?`對手的${v<0?'好消息':'壞消息'}，對${esc(current().name)}是${v<0?'壞事':'好事'}。`:''}${ago(e.active_at)}${live?'，影響中':''}</small></span></li>`}).join('')}</ul>`:'<p class="empty">最近沒有消息。</p>'}

/** Buying and selling: a side panel on a computer, a bar at the bottom edge on a phone. */
function renderSimpleTrade(){
 const c=current(),p=state.portfolio,h=holding(c),box=$('#simple-trade');if(!c)return;box.hidden=!!p&&indexView;
 morph(box,!state.user?'<div class="simple-buttons one"><button type="button" class="simple-buy" data-start="buy">開始玩</button></div>'
  :!p?'<div class="simple-buttons one"><button type="button" class="simple-buy" data-action="join">加入競賽</button></div>'
  :`${h?`<p class="simple-state"><b>我有 ${h.quantity.toLocaleString('zh-TW')} 股<small>買價 ${price2(h.cost_basis_cents/h.quantity)}</small></b>${gain(h.unrealized_cents,h.cost_basis_cents)}</p>`:''}<div class="simple-buttons ${h?'':'one'}"><button type="button" class="simple-buy" data-key="buy" data-simple-side="buy">買進</button>${h?'<button type="button" class="simple-sell" data-key="sell" data-simple-side="sell">賣出</button>':''}</div>`);
 box.querySelectorAll('[data-simple-side]').forEach(b=>b.disabled=busy||!canTrade());
}
/** Shares that `budget` cents buy now, level by level through the visible book; a little is kept back for a price move. */
const sharesFor=(c,budget)=>Math.min(1000000,maxAffordable(c,'buy','market','IOC',Math.floor(budget)));

/** Buy by amount of money, sell by shares: tap a button or drag. A market order through the same dialog, idempotency key
    and retry as the ticket. */
function simpleOrder(symbol,side){
 if(!canTrade()||busy)return;if(pendingOrder()){resumePending();return}
 const company=()=>state.companies.find(c=>c.symbol===symbol),buy=side==='buy',start=company(),cash=freeCash(),max=buy?Math.floor(cash*.995/100):start.available_quantity??start.owned_quantity??0;
 if(max<1||buy&&max*100<start.best_ask_cents){notify(buy?'現金不夠買 1 股，先賣掉一些股票吧。':'這檔股票目前沒有可以賣的股數。');return}
 const choices=buy?[...[1000,10000,50000].filter(v=>v<max).map(v=>[v,'$'+v.toLocaleString('zh-TW')]),[max,'全部']]:max>1?[[Math.max(1,Math.floor(max/2)),'一半'],[max,'全部']]:[[max,'全部']];
 // The slider moves in round steps and ends exactly at everything.
 const step=buy?max>20000?1000:100:1,ends=Math.ceil(max/step),held=holding(start),perShare=held?held.cost_basis_cents/held.quantity:0;let amount=choices[buy?Math.min(choices.length-1,1):choices.length-1][0];
 $('#trade-title').textContent=(buy?'買進 ':'賣出 ')+start.name;
 $('#trade-review').innerHTML=`<div class="simple-order"><p class="simple-amount"><strong></strong><span>${buy?'可以用 '+dollars(cash):`手上有 ${max.toLocaleString('zh-TW')} 股`}</span></p><input class="simple-slide" type="range" min="1" max="${ends}" step="1" aria-label="${buy?'要花多少錢':'要賣幾股'}" ${ends<2?'hidden':''}><div class="simple-choices">${choices.map(([,label],i)=>`<button type="button" data-choice="${i}">${label}</button>`).join('')}</div><p class="simple-result" aria-live="polite"></p></div>`;
 const box=$('#trade-review'),slide=box.querySelector('.simple-slide'),big=box.querySelector('.simple-amount strong'),plan=()=>{const c=company(),q=buy?sharesFor(c,amount*100):amount;return {c,q,w:bookWalk(c,side,q)}},
  update=(animate=true)=>{if(!big.isConnected)return;const {c,q,w}=plan(),cost=Math.round(perShare*w.filled);roll(big,buy?'$'+amount.toLocaleString('zh-TW'):amount.toLocaleString('zh-TW')+' 股',animate);slide.value=Math.ceil(amount/step);slide.style.setProperty('--done',(slide.value-1)/Math.max(1,ends-1)*100+'%');
   box.querySelectorAll('[data-choice]').forEach(b=>b.setAttribute('aria-pressed',String(choices[b.dataset.choice][0]===amount)));
   if(!busy)$('#trade-submit').disabled=!q||!w.filled;morph(box.querySelector('.simple-result'),!q?(c.best_ask_cents?`一股要 ${dollars(c.best_ask_cents)}，錢不夠買 1 股。`:'現在沒有人在賣，等幾秒再試。'):!w.filled?'現在沒有人在買，等幾秒再試。':buy?`大約買到 <b>${q.toLocaleString('zh-TW')} 股</b>，一股 ${price2(w.avg)} 元${w.avg>c.price_cents*1.003?'<small>買得越多，價格會被推得越高</small>':''}`:`拿回大約 <b>${dollars(w.amount-w.fee)}</b>，${gain(w.amount-w.fee-cost,cost)}`)},
  set=(v,animate)=>{amount=v;$('#trade-error').textContent='';update(animate)};
 box.onchange=null;box.oninput=e=>{if(e.target===slide&&!busy){const n=Number(slide.value);set(n===ends?max:n*step,false)}};box.onclick=e=>{const b=e.target.closest('[data-choice]');if(b&&!busy){buzz(8);set(choices[b.dataset.choice][0])}};
 trade={payload:null,live:update,before:{perShare},quick:()=>{const {q,w}=plan();if(!q||!w.filled)return buy?'這個金額現在買不到，換一個金額試試。':'現在沒有人在買，等幾秒再試。';
  trade.payload={action:'order',symbol,side,quantity:q,order_type:'market',time_in_force:'IOC',idempotency_key:crypto.randomUUID()};trade.live=null;box.querySelectorAll('button,input').forEach(b=>b.disabled=true);return ''}};
 $('#trade-error').textContent='';$('#trade-back').disabled=false;$('#trade-back').textContent='取消';$('#trade-submit').textContent=buy?'確定買進':'確定賣出';tide.reset();$('#trade-dialog').dataset.side=side;showDialog('#trade-dialog');update(false);$('#trade-submit').focus({preventScroll:true});
}
/** What happened, on the risen tide: the shares bought, or the money made. False when nothing was traded. */
function celebrate(payload,r){
 const n=r.status==='filled'?payload.quantity:r.filled_quantity||0;if(!n||!['buy','sell'].includes(payload.side))return false;
 const name=esc(state.companies.find(x=>x.symbol===payload.symbol)?.name||payload.symbol),buy=payload.side==='buy',per=trade?.before?.perShare,shares=n.toLocaleString('zh-TW')+' 股',
  sum=n*r.price_cents+(buy?1:-1)*(r.fee_cents||0),made=!buy&&per?Math.round((sum-per*n)/100):0;
 tide.full(`<svg class="tick" viewBox="0 0 52 52" aria-hidden="true"><path d="M14 27l8.5 8.5L39 18"/></svg><p>${buy?'買到了':made>0?'賺到了':'賣掉了'}</p><strong>${made?'':shares}</strong><span>${buy?`${name}，花了 ${dollars(sum)}`:`${name} ${made?shares:''}，拿回 ${dollars(sum)}`}</span><span class="tide-place"></span>${newBadges().map(b=>`<div class="won"><i aria-hidden="true">${b.icon}</i><span><b>${b.name}</b>${b.how}</span></div>`).join('')}<button type="button" data-close-trade>好</button>`);
 // Red is what made money here, also when selling.
 if(made>0)$('#tide').dataset.side='buy';if(made)countTo($('#tide strong'),made,v=>(made<0?'賠 $':'+$')+Math.abs(Math.round(v)).toLocaleString('zh-TW'));
 // The place among the holders is known a moment later.
 loadInsight(payload.symbol,true).then(()=>{const place=insights[payload.symbol]?.holders?.top.find(x=>isMe(x.name))?.place,line=$('#tide .tide-place');if(buy&&place&&line)line.textContent=`你是第 ${place} 大股東`});return true;
}
/** Nothing was traded: why, in one sentence. */
const noTrade=r=>'沒有成交：'+(r.reason?reasonText(r.reason):'價格剛好變動')+'。錢和股票都沒有動，可以再試一次。';

/** Milestones, worked out from the account and remembered on this device. */
const owned=p=>p.positions.filter(x=>x.quantity>0);
const BADGES=[
 {id:'first',icon:'股',name:'成為股東',how:'第一次買股票',ok:s=>s.orders.some(o=>o.side==='buy')},
 {id:'win',icon:'賺',name:'落袋為安',how:'賣股票賺到錢',ok:s=>firstWin(s.orders)},
 {id:'three',icon:'3',name:'分散投資',how:'同時持有 3 家公司',ok:(s,p)=>owned(p).length>=3},
 {id:'ten',icon:'10',name:'全部收集',how:'同時持有 10 家公司',ok:(s,p)=>owned(p).length>=s.companies.length},
 {id:'brave',icon:'勇',name:'大膽出手',how:'一家公司買超過 5 萬',ok:(s,p)=>owned(p).some(x=>x.cost_basis_cents>=5000000)},
 {id:'one',icon:'1%',name:'開始上漲',how:'總資產賺 1%',ok:(s,p)=>p.return_pct>=1},
 {id:'five',icon:'5%',name:'乘風破浪',how:'總資產賺 5%',ok:(s,p)=>p.return_pct>=5},
 {id:'top',icon:'冠',name:'第一名',how:'排行榜贏過 3 個人以上',ok:s=>{const {rows}=rankingRows(s,null),me=rows.find(r=>r.is_me);return !!me&&me.rank===1&&me.return_pct>0&&rows.length>3}},
];
/** Whether any sale in the history (newest first) was above the average price paid. */
function firstWin(orders){const held={};return [...orders].reverse().some(o=>{const h=held[o.symbol]??={q:0,c:0};if(o.side==='buy'){h.q+=o.quantity;h.c+=o.amount_cents;return false}if(o.side!=='sell'||!h.q)return false;const each=h.c/h.q;h.q=Math.max(0,h.q-o.quantity);h.c=each*h.q;return o.price_cents>each*1.0005})}
const badgeKey=()=>'tide-badges-'+state.user.id,ownBadges=()=>{try{return JSON.parse(localStorage.getItem(badgeKey())||'[]')}catch{return []}};
function newBadges(){if(!state.portfolio)return [];const had=ownBadges(),now=BADGES.filter(b=>!had.includes(b.id)&&b.ok(state,state.portfolio));if(now.length)try{localStorage.setItem(badgeKey(),JSON.stringify([...had,...now.map(b=>b.id)]))}catch{return []}return now}
/** Between trades: a milestone, or the best place in the ranking so far, is worth a word. */
let bestRank=null;
function cheer(){
 if(!state.portfolio||!$('#notice').hidden||document.querySelector('dialog[open]')||document.hidden)return;
 const fresh=newBadges();if(fresh.length){notify(`解鎖成就「${fresh[0].name}」：${fresh[0].how}`,{tone:'won',to:'#portfolio'});buzz([10,40,10]);return}
 const {rows}=rankingRows(state,null),me=rows.find(r=>r.is_me),rank=me?.rank??null;
 if(!rank||bestRank&&rank>=bestRank)return;if(bestRank&&rank<=10&&me.return_pct>0)notify(`你衝到第 ${rank} 名了`,{tone:'won',to:'#leaderboard'});bestRank=rank;
}
function simpleAccount(p,s){
 const rows=owned(p).sort((a,b)=>b.market_value_cents-a.market_value_cents),waiting=(s.instructions||[]).filter(i=>i.status==='pending').length,shorts=(p.short_positions||[]).filter(x=>x.quantity>0).length,own=ownBadges(),part=v=>(v/Math.max(1,p.equity_cents)*100).toFixed(1);
 return `${heroHTML(p)}<div class="mix" aria-hidden="true">${rows.map((x,i)=>`<i class="m${i%5}" data-key="${esc(x.symbol)}" data-css="--w:${part(x.market_value_cents)}%"></i>`).join('')}<i class="mcash" data-key="cash" data-css="--w:${part(p.cash_cents)}%"></i></div>
 ${waiting||shorts?`<p class="balance-note">你在進階模式還有${[waiting?` ${waiting} 筆未成交的委託`:'',shorts?` ${shorts} 檔空單`:''].filter(Boolean).join('和')}。<button type="button" class="text-button" data-mode-switch>切換到進階模式處理</button></p>`:''}
 <ul class="simple-holdings">${rows.map((x,i)=>`<li data-key="${esc(x.symbol)}"><button type="button" class="simple-open" data-tile="${esc(x.symbol)}"><i class="dot m${i%5}"></i><span><b>${esc(x.name||x.company_name)}</b><small>${x.quantity.toLocaleString('zh-TW')} 股</small></span><span class="feed-sum">${dollars(x.market_value_cents)}<small>${gain(x.unrealized_cents,x.cost_basis_cents)}</small></span></button><button type="button" class="simple-sell" data-position-side="sell" data-position-symbol="${esc(x.symbol)}">賣出</button></li>`).join('')}<li data-key="cash"><div class="simple-open"><i class="dot mcash"></i><span><b>現金</b></span><span class="feed-sum">${dollars(p.cash_cents)}</span></div></li></ul>${rows.length?'':'<p class="empty"><a class="button primary" href="#market">去挑一家公司</a></p>'}
 <h3>成就 <small>${own.length}／${BADGES.length}</small></h3><ul class="badges">${BADGES.map(b=>`<li class="${own.includes(b.id)?'got':''}"><i aria-hidden="true">${b.icon}</i><b>${b.name}</b><small>${b.how}</small></li>`).join('')}</ul>${s.user.quick?'':'<p class="sign-out"><button type="button" class="text-button" data-action="logout">登出</button></p>'}`;
}
/** Ranking of the people who joined today, so a newcomer competes with the room and not with accounts of weeks ago.
    Accounts that never bought anything (exactly 0%) are left out, or they would all stand above everyone who lost a little. */
let rankingScope=null;
function rankingRows(s,scope=rankingScope){
 const all=s.leaderboard.filter(r=>r.return_pct!==0||r.is_me),today=all.filter(r=>r.joined_today),me=all.find(r=>r.is_me);scope??=today.length>1&&(!me||me.joined_today)?'today':'all';
 const list=scope==='all'?all:today;let rank=0;return {scope,today:today.length,all:all.length,rows:list.map((r,i)=>({...r,rank:rank=i&&r.return_pct===list[i-1].return_pct?rank:i+1}))}}
function simpleRanking(s){const r=rankingRows(s);morph($('#ranking-tabs'),segments('ranking',r.scope,[['today',`今天加入 ${r.today} 人`],['all',`全部 ${r.all} 人`]]));
 morph($('#ranking'),r.rows.length?`<ol class="holders ranking-list">${r.rows.slice(0,100).map(x=>`<li data-key="${esc(x.name)}" class="${x.is_me?'me':''}"><b class="place p${x.rank}">${x.rank}</b>${face(x.name)}<span><b>${x.is_me?'你':esc(x.name)}</b><small>${dollars(x.equity_cents)}</small></span><b class="${x.return_pct>0?'up':x.return_pct<0?'down':'flat'}">${x.return_pct>0?'+':''}${x.return_pct.toFixed(2)}%</b></li>`).join('')}</ol>`:'<p class="empty">今天還沒有人加入。</p>')}
function rankText(){const {rows}=rankingRows(state,null),me=rows.find(r=>r.is_me);return me?`第 ${me.rank} 名`:'—'}

/** Start without registering: a name, or none, and one tap. Then the first purchase opens by itself. */
let startThen=null;
function openStart(then){startThen=then;$('#start-error').textContent='';showDialog('#start-dialog')}
async function quickStart(e){e.preventDefault();if(busy)return;busy=true;$('#start-submit').disabled=true;$('#start-error').textContent='';
 try{const d=await api({action:'quick_start',name:$('#start-name').value});await refreshAfterWrite();$('#start-dialog').close();busy=false;if(startThen==='buy'&&!indexView)simpleOrder(selected,'buy');else notify(`${d.user.name}，給你 10 萬元。點一家公司開始買。`,{tone:'won'})}
 catch(x){$('#start-error').textContent=x.message}finally{busy=false;$('#start-submit').disabled=false;updateConnection()}}

/** Toast for news that starts while the page is open, so the next price move has a visible cause. */
let seenNews=null;
function announceNews(events){const fresh=seenNews?events.filter(e=>!seenNews.has(e.id)&&e.sentiment!=='neutral'):[];seenNews=new Set([...(seenNews||[]),...events.map(e=>e.id)]);
 if(!fresh.length||document.querySelector('dialog[open]')||!$('#notice').hidden)return;
 // Only news about what is on screen or in the player's account interrupts; the rest is in the list.
 const mine=new Set(owned(state.portfolio||{positions:[]}).map(x=>x.symbol)),about=e=>e.scope==='company'?e.target_id:null,e=fresh.find(x=>mine.has(about(x)))||fresh.find(x=>!indexView&&about(x)===selected)||fresh.find(x=>x.scope==='market');if(!e)return;
 notify((mine.has(about(e))?'你的股票，':'')+e.title,{tone:e.sentiment==='positive'?'up':'down',to:about(e)?'#stock-'+about(e):'#events'})}

/** Administrators: one tap publishes strong good or bad news for the company on screen or the whole market (demo). */
let newsReadyAt=0;
function renderAdminNews(){
 const box=$('#admin-news');box.hidden=state.user?.role!=='admin';if(box.hidden)return;const c=current(),pair=(target,name)=>`<div class="admin-news-row"><b>${esc(name)}</b><button type="button" class="up" data-news="positive" data-news-target="${target}">好消息</button><button type="button" class="down" data-news="negative" data-news-target="${target}">壞消息</button></div>`;
 morph($('#admin-news-buttons'),(indexView||!c?'':pair(esc(c.symbol),c.name))+pair('all','全市場'));
 const left=state.competition.lively_until?Math.ceil((Date.parse(state.competition.lively_until)-marketMs())/60000):0,on=left>0;
 morph($('#admin-lively'),`<b>展示模式${on?`：還有 ${left} 分鐘`:''}<small>${on?'消息變多、漲跌變大，時間到自動恢復':'讓 15 分鐘內看得到明顯漲跌，大盤平均漲約 4%'}</small></b><button type="button" class="${on?'':'primary'}" data-lively="${on?0:1}">${on?'結束':'開始 20 分鐘'}</button>`);$('#admin-lively button').disabled=busy||!state.worker_online;
 const wait=Math.ceil((newsReadyAt-Date.now())/1000);$('#admin-news-buttons').querySelectorAll('button').forEach(b=>b.disabled=busy||wait>0||!state.worker_online);$('#admin-news-wait').textContent=wait>0?`${wait} 秒後可以再發布`:on?'每則約漲或跌 3–5%':'每則約漲或跌 2–3%';
}
async function publishNews(button){if(busy)return;busy=true;renderAdminNews();$('#admin-news-error').textContent='';
 try{const d=await api({action:'admin_publish_news',target:button.dataset.newsTarget,sentiment:button.dataset.news,idempotency_key:crypto.randomUUID()});newsReadyAt=Date.now()+31000;seenNews?.add(d.intervention.event_id);await refreshAfterWrite();notify('已發布：'+d.intervention.event.title)}
 catch(e){$('#admin-news-error').textContent=e.message}finally{busy=false;updateConnection();renderAdminNews()}}

async function setLively(on){if(busy)return;busy=true;renderAdminNews();$('#admin-news-error').textContent='';
 try{await api({action:'admin_set_lively',on});await refreshAfterWrite();notify(on?'展示模式開始，20 分鐘後自動結束。':'展示模式已結束。')}catch(e){$('#admin-news-error').textContent=e.message}finally{busy=false;updateConnection();renderAdminNews()}}
/** Administration page: who signed in, with what, and who is on the site now. */
async function loadLogins(){try{const r=await fetch('game-api.php?resource=logins',{cache:'no-store'}),d=await r.json();if(!r.ok)throw new Error(d.error||'無法讀取登入紀錄');
 $('#login-summary').textContent=`現在在線上 ${d.online} 人　今天登入 ${d.today} 人`;
 $('#login-log').innerHTML=d.logins.length?table(['時間','玩家','方式','裝置','最後在線'],d.logins.map(l=>`<tr><td>${esc(date(l.at))}</td><td>${esc(l.name)}</td><td>${({quick:'直接開始',register:'註冊',login:'密碼登入'})[l.kind]}</td><td>${esc(l.device)}</td><td>${l.last_seen_at?esc(date(l.last_seen_at)):'—'}</td></tr>`).join('')):'<p class="muted">還沒有登入紀錄。</p>'}catch(e){$('#login-summary').textContent=e.message}}

document.addEventListener('submit',e=>{if(e.target.id==='start-form')quickStart(e)});
document.addEventListener('click',e=>{
 const start=e.target.closest('[data-start]');if(start){openStart(start.dataset.start);return}
 const scope=e.target.closest('[data-ranking]');if(scope){rankingScope=scope.dataset.ranking;render();return}
 const lively=e.target.closest('[data-lively]');if(lively){setLively(lively.dataset.lively==='1');return}
 if(e.target.closest('[data-mode-switch]')){try{localStorage.setItem('tide-mode',simpleMode?'advanced':'simple')}catch{notify('瀏覽器不允許儲存設定，無法切換模式。');return}location.reload();return}
 const side=e.target.closest('[data-simple-side]');if(side){simpleOrder(selected,side.dataset.simpleSide);return}
 const news=e.target.closest('[data-news]');if(news){publishNews(news);return}
 if(e.target.closest('[data-close-trade]')){$('#trade-dialog').close();return}
 if(e.target.closest('#mini')){scrollTo({top:0,behavior:'smooth'});return}
 if(e.target.closest('#back')){if(history.state?.inside)history.back();else visit('#market');return}
 const tile=e.target.closest('[data-tile]');if(!tile)return;
 if(simpleMode){buzz(8);visit('#stock-'+tile.dataset.tile,tile.matches('.tile')?tile:null)}else{selectStock(tile.dataset.tile);indexView=false;render();scrollTo({top:0,behavior:'smooth'})}
});
