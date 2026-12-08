'use strict';
/* Simple mode (2026-12-08), the default: for people who never traded. Home (#market) is the player's total, a map of the
   ten companies and what people just did; a tile opens its company (#stock-RCAI) with a price line, news, 買進 and 賣出.
   Limit orders, short selling, the order book, candles and the analysis pages are in advanced mode; the switch is at the end
   of 我的. Loaded before game.js, whose helpers it uses. Under the price line: company.js. Motion: motion.js. */
const simpleMode=(()=>{try{return localStorage.getItem('tide-mode')!=='advanced'}catch{return true}})();
document.body.dataset.mode=simpleMode?'simple':'advanced';
document.querySelectorAll('.mode-toggle [data-mode-switch]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.modeSwitch===document.body.dataset.mode)));
const dollars=c=>'$'+Math.round((c||0)/100).toLocaleString('zh-TW');
/** 賺 / 賠 with the amount and, when the cost is known, the percentage. */
function gain(cents,cost){const v=Math.round(cents/100),p=cost>0?cents/cost*100:null,text=p===null||Math.abs(p)<.05?'':`（${Math.abs(p).toFixed(1)}%）`;return v===0?'<b class="flat">不賺不賠</b>':`<b class="${v>0?'up':'down'}">${v>0?'賺':'賠'} ${dollars(Math.abs(cents))}${text}</b>`}
const holding=c=>(state?.portfolio?.positions||[]).find(x=>x.symbol===c?.symbol&&x.quantity>0);
const shorting=c=>(state?.portfolio?.short_positions||[]).find(x=>x.symbol===c?.symbol&&x.quantity>0);
const freeCash=()=>state?.portfolio?.available_cash_cents??state?.portfolio?.cash_cents??0;

const wideScreen=matchMedia('(min-width:901px)');
function heroHTML(p,at=null){const total=at?at.e:p.equity_cents,racing=roundNow(state.round,wallMs())?.phase==='running';return `<div class="hero"><small>${at?new Intl.DateTimeFormat('zh-TW',{timeZone:'Asia/Taipei',month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit',hour12:false}).format(at.t*1000):'我的總資產'}</small><strong ${at?'data-still="1"':''} data-roll="${dollars(total)}"></strong><p>${gain(total-p.invested_cents,p.invested_cents)}${racing?'':`<a href="#leaderboard">${rankText()}${chase(p)}</a>`}</p></div>`}
/** What it takes to pass the next player. */
function chase(p){const {rows}=rankingRows(state,null),at=rows.findIndex(r=>r.is_me),me=rows[at];if(!me)return '';const ahead=rows.filter(r=>r.rank<me.rank).at(-1),behind=rows.find(r=>r.rank>me.rank),gap=x=>'$'+(Math.ceil(Math.abs(x.return_pct-me.return_pct)*p.invested_cents/1e4)+1).toLocaleString('zh-TW');return ahead?`，再賺 ${gap(ahead)} 超過 ${esc(ahead.name)}`:behind?`，領先 ${esc(behind.name)} ${gap(behind)}`:''}
function renderHome(s){
 const top=$('#home-top'),p=s.portfolio;top.hidden=!simpleMode||!indexView;if(top.hidden)return;
 const box=wideScreen.matches?[720,400]:[358,400],held=new Set((p?.positions||[]).filter(x=>x.quantity>0).map(x=>x.symbol));
 morph(top,`${p?heroHTML(p):'<div class="hero"><h2>給你 10 萬元，<br>你會買哪一家？</h2></div>'}<div class="map" role="group" aria-label="十家公司今天的漲跌">${tilesHTML(s.companies,...box,held)}</div>`);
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

/** Buying, selling, shorting and covering: a side panel on a computer, a bar at the bottom edge on a phone. */
function renderSimpleTrade(){
 const c=current(),p=state.portfolio,h=holding(c),sh=shorting(c),box=$('#simple-trade');if(!c)return;box.hidden=!!p&&indexView;
 const btns=[
  '<button type="button" class="simple-buy" data-key="buy" data-simple-side="buy">買進</button>',
  h?'<button type="button" class="simple-sell" data-key="sell" data-simple-side="sell">賣出</button>':'',
  '<button type="button" class="simple-short" data-key="short" data-simple-side="short">放空</button>',
  sh?'<button type="button" class="simple-cover" data-key="cover" data-simple-side="cover">買回</button>':'',
 ].filter(Boolean);
 const grid=btns.length===4?'four':btns.length===3?'three':'';
 const hLev=h?.loan_cents>0?` · ${h.leverage}×`:'',shLev=sh?.leverage>1?` · ${sh.leverage}×`:'';
 morph(box,!state.user?'<div class="simple-buttons one"><button type="button" class="simple-buy" data-start="buy">開始玩</button></div>'
  :!p?'<div class="simple-buttons one"><button type="button" class="simple-buy" data-action="join">加入競賽</button></div>'
  :`${h?`<p class="simple-state"><b>我有 ${h.quantity.toLocaleString('zh-TW')} 股<small>買價 ${price2(h.cost_basis_cents/h.quantity)}${hLev}</small></b>${gain(h.unrealized_cents,h.margin_cents||h.cost_basis_cents)}</p>`:''}${sh?`<p class="simple-state"><b>放空 ${sh.quantity.toLocaleString('zh-TW')} 股<small>空價 ${price2(sh.proceeds_cents/sh.quantity)}${shLev}</small></b>${gain(sh.unrealized_cents,sh.collateral_cents)}</p>`:''}<div class="simple-buttons ${grid}">${btns.join('')}</div>`);
 box.querySelectorAll('[data-simple-side]').forEach(b=>b.disabled=busy||!canTrade());
}
/** Shares that `budget` cents of margin buy or short now at `leverage`x, level by level through the visible book. */
const sharesFor=(c,side,budget,leverage=1)=>Math.min(1000000,maxAffordable(c,side,'market','IOC',Math.floor(budget),leverage));

/** Buy or short by margin amount (with 1x/2x/3x/5x leverage), sell or cover by shares. */
function simpleOrder(symbol,side){
 if(!canTrade()||busy)return;if(pendingOrder()){resumePending();return}
 const company=()=>state.companies.find(c=>c.symbol===symbol),openSide=side==='buy'||side==='short',buy=side==='buy',isShort=side==='short',isCover=side==='cover',start=company(),cash=freeCash();
 const max=openSide?Math.floor(cash*.995/100):isCover?(start.cover_quantity??0):(start.available_quantity??start.owned_quantity??0);
 const bestRef=buy?start.best_ask_cents:start.best_bid_cents;
 if(max<1||(openSide&&bestRef&&max*100*5<bestRef)){notify(openSide?'現金不夠下單，先賣掉或買回一些部位吧。':isCover?'目前沒有可以買回的空單。':'這檔股票目前沒有可以賣的股數。');return}
 const choices=openSide?[...[1000,10000,50000].filter(v=>v<max).map(v=>[v,'$'+v.toLocaleString('zh-TW')]),[max,'全部']]:max>1?[[Math.max(1,Math.floor(max/2)),'一半'],[max,'全部']]:[[max,'全部']];
 const step=openSide?max>20000?1000:100:1,ends=Math.ceil(max/step),held=isCover?shorting(start):holding(start),perShare=held?(isCover?held.proceeds_cents:held.cost_basis_cents)/held.quantity:0;
 let amount=choices[openSide?Math.min(choices.length-1,1):choices.length-1][0],lev=1;
 const verb={buy:'買進',sell:'賣出',short:'放空',cover:'買回'}[side];
 $('#trade-title').textContent=`${verb} ${start.name}`;
 $('#trade-review').innerHTML=`<div class="simple-order"><p class="simple-amount"><strong></strong><span>${openSide?'可以用 '+dollars(cash):`手上有 ${max.toLocaleString('zh-TW')} 股${isCover?'空單':''}`}</span></p>${openSide?`<div class="lev-row" role="group" aria-label="槓桿倍數"><span>槓桿</span>${[1,2,3,5].map(x=>`<button type="button" data-lev="${x}" aria-pressed="${x===1}">${x}×</button>`).join('')}</div>`:''}<input class="simple-slide" type="range" min="1" max="${ends}" step="1" aria-label="${openSide?'要押多少保證金':'要操作幾股'}" ${ends<2?'hidden':''}><div class="simple-choices">${choices.map(([,label],i)=>`<button type="button" data-choice="${i}">${label}</button>`).join('')}</div><p class="simple-result" aria-live="polite"></p></div>`;
 const box=$('#trade-review'),slide=box.querySelector('.simple-slide'),big=box.querySelector('.simple-amount strong'),plan=()=>{const c=company(),q=openSide?sharesFor(c,side,amount*100,lev):amount;return {c,q,w:bookWalk(c,side,q)}},
  update=(animate=true)=>{if(!big.isConnected)return;const {c,q,w}=plan(),cost=Math.round(perShare*w.filled);roll(big,openSide?'$'+amount.toLocaleString('zh-TW'):amount.toLocaleString('zh-TW')+' 股',animate);slide.value=Math.ceil(amount/step);slide.style.setProperty('--done',(slide.value-1)/Math.max(1,ends-1)*100+'%');
   box.querySelectorAll('[data-choice]').forEach(b=>b.setAttribute('aria-pressed',String(choices[b.dataset.choice][0]===amount)));
   box.querySelectorAll('[data-lev]').forEach(b=>b.setAttribute('aria-pressed',String(Number(b.dataset.lev)===lev)));
   if(!busy)$('#trade-submit').disabled=!q||!w.filled;
   const levNote=lev>1?`<small>${lev}× 槓桿操作約 ${dollars(w.amount)} · 虧損約 ${Math.round(75/lev)}% 將自動平倉保護</small>`:'';
   const pushNote=buy&&w.avg>c.price_cents*1.003?'<small>買得越多，價格會被推得越高</small>':isShort&&w.avg<c.price_cents*0.997?'<small>空得越多，價格會被壓得越低</small>':'';
   const noBook=buy&&!c.best_ask_cents&&c.price_cents>=c.limit_up_cents?'已漲停鎖死，目前沒有人願意賣出。':!buy&&!c.best_bid_cents&&c.price_cents<=c.limit_down_cents?'已跌停鎖死，目前沒有人願意承接。':'現在沒有對手掛單，等幾秒再試。';
   morph(box.querySelector('.simple-result'),!q?(bestRef?`一股要 ${dollars(bestRef)}，錢不夠買 1 股。`:noBook):!w.filled?noBook
    :buy?`大約買到 <b>${q.toLocaleString('zh-TW')} 股</b>，一股 ${price2(w.avg)} 元${levNote||pushNote}`
    :isShort?`大約放空 <b>${q.toLocaleString('zh-TW')} 股</b>，均價 ${price2(w.avg)} 元${levNote||pushNote||'<small>看跌獲利：股價跌越多賺越多</small>'}`
    :isCover?`買回 <b>${w.filled.toLocaleString('zh-TW')} 股</b>，${gain(cost-w.amount-w.fee,held?Math.round(held.collateral_cents*w.filled/held.quantity):cost)}`
    :`拿回大約 <b>${dollars(w.amount-w.fee)}</b>，${gain(w.amount-w.fee-cost,cost)}`)},
  set=(v,animate)=>{amount=v;$('#trade-error').textContent='';update(animate)};
 box.onchange=null;box.oninput=e=>{if(e.target===slide&&!busy){const n=Number(slide.value);set(n===ends?max:n*step,false)}};
 box.onclick=e=>{const b=e.target.closest('[data-choice]');if(b&&!busy){buzz(8);set(choices[b.dataset.choice][0]);return}const l=e.target.closest('[data-lev]');if(l&&!busy){buzz(8);lev=Number(l.dataset.lev);update(false)}};
 trade={payload:null,live:update,before:{perShare,isCover},quick:()=>{const {q,w}=plan();if(!q||!w.filled)return openSide?'這個金額現在無法成交，換一個金額試試。':'現在沒有對手掛單，等幾秒再試。';
  const payload={action:'order',symbol,side,quantity:q,order_type:'market',time_in_force:'IOC',idempotency_key:crypto.randomUUID()};if(openSide&&lev>1)payload.leverage=lev;
  trade.payload=payload;trade.live=null;box.querySelectorAll('button,input').forEach(b=>b.disabled=true);return ''}};
 $('#trade-error').textContent='';$('#trade-back').disabled=false;$('#trade-back').textContent='取消';$('#trade-submit').textContent=`確定${verb}`;tide.reset();$('#trade-dialog').dataset.side=buy||isCover?'buy':'sell';showDialog('#trade-dialog');update(false);$('#trade-submit').focus({preventScroll:true});
}
/** What happened, on the risen tide: the shares traded, or the money made. False when nothing was traded. */
function celebrate(payload,r){
 const n=r.status==='filled'?payload.quantity:r.filled_quantity||0;if(!n||!['buy','sell','short','cover'].includes(payload.side))return false;
 const name=esc(state.companies.find(x=>x.symbol===payload.symbol)?.name||payload.symbol),side=payload.side,buy=side==='buy',isShort=side==='short',isCover=side==='cover',per=trade?.before?.perShare,shares=n.toLocaleString('zh-TW')+' 股',
  lev=payload.leverage||1,sum=n*r.price_cents+(buy||isCover?1:-1)*(r.fee_cents||0),
  made=side==='sell'&&per?Math.round((sum-per*n)/100):isCover&&per?Math.round((per*n-sum)/100):0;
 const headline=buy?'買到了':isShort?'放空了':made>0?'賺到了':isCover?'買回了':'賣掉了';
 const marginSpent=Math.ceil(n*r.price_cents/lev)+(r.fee_cents||0);
 const sub=buy?`${name}${lev>1?`（${lev}×）`:''}，${lev>1?'保證金 '+dollars(marginSpent):'花了 '+dollars(sum)}`
  :isShort?`${name}${lev>1?`（${lev}×）`:''}，保證金 ${dollars(marginSpent)}`
  :`${name} ${made?shares:''}，${isCover?'平倉':'拿回'} ${dollars(sum)}`;
 tide.full(`<svg class="tick" viewBox="0 0 52 52" aria-hidden="true"><path d="M14 27l8.5 8.5L39 18"/></svg><p>${headline}</p><strong>${made?'':shares}</strong><span>${sub}</span><span class="tide-place"></span>${newBadges().map(b=>`<div class="won"><i aria-hidden="true">${b.icon}</i><span><b>${b.name}</b>${b.how}</span></div>`).join('')}<button type="button" data-close-trade>好</button>`);
 if(made>0)$('#tide').dataset.side='buy';else if(isShort||made<0)$('#tide').dataset.side='sell';
 if(made)countTo($('#tide strong'),made,v=>(made<0?'賠 $':'+$')+Math.abs(Math.round(v)).toLocaleString('zh-TW'));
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
 {id:'top',icon:'冠',name:'第一名',how:'贏一局，或排行榜第一',ok:s=>{if(s.round?.finished&&s.round.standings.length>2&&myRound(s.round)?.place===1)return true;const {rows}=rankingRows(s,null),me=rows.find(r=>r.is_me);return !!me&&me.rank===1&&me.return_pct>0&&rows.length>3}},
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
 const rows=owned(p).sort((a,b)=>b.market_value_cents-a.market_value_cents),shortRows=(p.short_positions||[]).filter(x=>x.quantity>0).sort((a,b)=>b.liability_cents-a.liability_cents),waiting=(s.instructions||[]).filter(i=>i.status==='pending').length,own=ownBadges(),part=v=>(Math.max(0,v)/Math.max(1,p.equity_cents)*100).toFixed(1);
 return `<div class="profile-bar">${face(s.user.name,s.user.avatar)}<b>${esc(s.user.name)}</b><button type="button" class="avatar-edit" data-open-avatar>換頭像</button></div>${heroHTML(p,lineMoment(p))}${lineHTML(p)}<div class="mix" aria-hidden="true">${rows.map((x,i)=>`<i class="m${i%5}" data-key="${esc(x.symbol)}" data-css="--w:${part(x.market_value_cents-(x.loan_cents||0))}%"></i>`).join('')}${shortRows.map(x=>`<i class="mshort" data-key="s-${esc(x.symbol)}" data-css="--w:${part(x.locked_cents-x.liability_cents)}%"></i>`).join('')}<i class="mcash" data-key="cash" data-css="--w:${part(p.cash_cents)}%"></i></div>
 ${waiting?`<p class="balance-note">你在進階模式還有 ${waiting} 筆未成交的委託。<button type="button" class="text-button" data-mode-switch>切換到進階模式處理</button></p>`:''}
 <ul class="simple-holdings">${rows.map((x,i)=>{const day=x.day_pnl_cents??x.unrealized_cents,dayBasis=x.loan_cents>0?(x.margin_cents||x.cost_basis_cents):(x.day_basis_cents??x.cost_basis_cents),same=Math.abs(day-x.unrealized_cents)<100;return `<li data-key="${esc(x.symbol)}"><button type="button" class="simple-open" data-tile="${esc(x.symbol)}"><i class="dot m${i%5}"></i><span><b>${esc(x.name||x.company_name)}${x.loan_cents>0?`<em class="tag-lev">${x.leverage}×</em>`:''}</b><small>${x.quantity.toLocaleString('zh-TW')} 股${same?'':` · 累計 ${gain(x.unrealized_cents)}`}</small></span><span class="feed-sum">${dollars(x.market_value_cents)}<small>今天 ${gain(day,dayBasis)}</small></span></button><button type="button" class="simple-sell" data-position-side="sell" data-position-symbol="${esc(x.symbol)}">賣出</button></li>`}).join('')}${shortRows.map(x=>`<li data-key="s-${esc(x.symbol)}"><button type="button" class="simple-open" data-tile="${esc(x.symbol)}"><i class="dot mshort"></i><span><b>${esc(x.name)}<em class="tag-short">放空${x.leverage>1?` ${x.leverage}×`:''}</em></b><small>${x.quantity.toLocaleString('zh-TW')} 股 · 保證金 ${dollars(x.collateral_cents)}</small></span><span class="feed-sum">${dollars(x.liability_cents)}<small>${gain(x.unrealized_cents,x.collateral_cents)}</small></span></button><button type="button" class="simple-cover" data-position-side="cover" data-position-symbol="${esc(x.symbol)}">買回</button></li>`).join('')}<li data-key="cash"><div class="simple-open"><i class="dot mcash"></i><span><b>現金</b></span><span class="feed-sum">${dollars(p.cash_cents)}</span></div></li></ul>${rows.length||shortRows.length?'':'<p class="empty"><a class="button primary" href="#market">去挑一家公司</a></p>'}
 <h3>成就 <small>${own.length}／${BADGES.length}</small></h3><ul class="badges">${BADGES.map(b=>`<li class="${own.includes(b.id)?'got':''}"><i aria-hidden="true">${b.icon}</i><b>${b.name}</b><small>${b.how}</small></li>`).join('')}</ul>${s.user.quick?'':'<p class="sign-out"><button type="button" class="text-button" data-action="logout">登出</button></p>'}`;
}
/** Ranking of the people who joined today, so a newcomer competes with the room and not with accounts of weeks ago.
    Accounts that never bought anything (exactly 0%) are left out, or they would all stand above everyone who lost a little. */
let rankingScope=null;
function rankingRows(s,scope=rankingScope){
 const all=s.leaderboard.filter(r=>r.return_pct!==0||r.is_me),today=all.filter(r=>r.joined_today),me=all.find(r=>r.is_me);scope??=today.length>1&&(!me||me.joined_today)?'today':'all';
 const list=scope==='all'?all:today;let rank=0;return {scope,today:today.length,all:all.length,rows:list.map((r,i)=>({...r,rank:rank=i&&r.return_pct===list[i-1].return_pct?rank:i+1}))}}
/** While a round runs, and until its result goes, it comes first. */
function simpleRanking(s){const g=s.round,inRound=!!g&&(rankingScope??'round')==='round',r=rankingRows(s,rankingScope==='round'?null:rankingScope);morph($('#ranking-tabs'),segments('ranking',inRound?'round':r.scope,[...(g?[['round',`第 ${g.number} 局`]]:[]),['today',`今天加入 ${r.today} 人`],['all',`全部 ${r.all} 人`]]));
 const rows=inRound?g.standings.map(x=>({...x,rank:x.place,note:(x.profit_cents<0?'賠 ':'賺 ')+dollars(Math.abs(x.profit_cents))})):r.rows.map(x=>({...x,note:dollars(x.equity_cents)}));
 glide($('#ranking'),()=>morph($('#ranking'),rows.length?`<ol class="holders ranking-list">${rows.slice(0,100).map(x=>`<li data-key="${esc(x.name)}" class="${x.is_me?'me':''}"><b class="place p${x.rank}">${x.rank}</b>${face(x.name,x.avatar)}<span><b>${x.is_me?'你':esc(x.name)}</b><small>${x.note}</small></span>${signed(x.return_pct)}</li>`).join('')}</ol>`:`<p class="empty">${inRound?'還沒有人出手，買一家公司就會出現在這裡。':'今天還沒有人加入。'}</p>`))}
function rankText(){const {rows}=rankingRows(state,null),me=rows.find(r=>r.is_me);return me?`第 ${me.rank} 名`:'—'}

/** Start without registering: a name, or none, optional avatar, and one tap. Then the first purchase opens by itself. */
let startThen=null,startPreset=null,startBlob=null,startBlobUrl=null,avatarTarget='profile';
function clearStartAvatar(){if(startBlobUrl)URL.revokeObjectURL(startBlobUrl);startPreset=null;startBlob=null;startBlobUrl=null}
function renderStartAvatars(){
 const box=$('#start-avatars');if(!box)return;
 box.innerHTML=`<button type="button" class="avatar-opt" data-avatar-upload="start" aria-pressed="${startBlobUrl?'true':'false'}">${startBlobUrl?`<img src="${esc(startBlobUrl)}" alt="">`:'<span class="avatar-plus" aria-hidden="true">+</span>'}<span>${startBlobUrl?'已選照片':'上傳'}</span></button>`
  +AVATAR_PRESETS.map(([id,label,file])=>`<button type="button" class="avatar-opt" data-start-preset="${id}" aria-pressed="${startPreset===id?'true':'false'}"><img src="avatars/presets/${file}" alt="" loading="lazy"><span>${esc(label)}</span></button>`).join('');
}
function openStart(then){startThen=then;clearStartAvatar();renderStartAvatars();$('#start-error').textContent='';showDialog('#start-dialog')}
async function quickStart(e){e.preventDefault();if(busy)return;busy=true;$('#start-submit').disabled=true;$('#start-error').textContent='';
 try{const payload={action:'quick_start',name:$('#start-name').value};if(startPreset)payload.preset=startPreset;
  const d=await api(payload);if(startBlob){try{await uploadAvatarBlob(startBlob)}catch{}}
  clearStartAvatar();await refreshAfterWrite();$('#start-dialog').close();busy=false;
  if(startThen==='buy'&&!indexView)simpleOrder(selected,'buy');else notify(`${d.user.name}，給你 10 萬元。點一家公司開始買。`,{tone:'won'})}
 catch(x){$('#start-error').textContent=x.message}finally{busy=false;$('#start-submit').disabled=false;updateConnection()}}

/** Avatars: client-side 256px square crop + upload to avatar.php, or one-tap built-in presets. */
async function cropAvatar(file){
 if(!file||!file.type.startsWith('image/'))throw new Error('請選擇圖片檔案（JPG、PNG 或 WebP）。');
 const img=await new Promise((res,rej)=>{const u=URL.createObjectURL(file),i=new Image();i.onload=()=>{URL.revokeObjectURL(u);res(i)};i.onerror=()=>{URL.revokeObjectURL(u);rej(new Error('無法讀取這張圖片，請換一張試試。'))};i.src=u});
 const side=Math.min(img.naturalWidth,img.naturalHeight),sx=(img.naturalWidth-side)/2,sy=(img.naturalHeight-side)/2;
 const c=document.createElement('canvas');c.width=256;c.height=256;const g=c.getContext('2d');
 g.fillStyle='#ffffff';g.fillRect(0,0,256,256);g.drawImage(img,sx,sy,side,side,0,0,256,256);
 return new Promise((res,rej)=>c.toBlob(b=>b?res(b):rej(new Error('圖片壓縮失敗，請換一張試試。')),'image/jpeg',0.86));
}
async function uploadAvatarBlob(blob){
 const fd=new FormData();fd.append('avatar',blob,'avatar.jpg');
 let r;try{r=await fetch('avatar.php',{method:'POST',headers:{'X-CSRF-Token':$('meta[name="csrf-token"]').content},body:fd,cache:'no-store',signal:AbortSignal.timeout(15000)})}catch{throw new Error('上傳中斷，請檢查網路後重試。')}
 let d;try{d=await r.json()}catch{throw new Error('伺服器回應異常，請重試。')}
 if(!r.ok||d.error)throw new Error(d.error||'頭像上傳失敗。');
 return d.avatar;
}
function renderAvatarDialog(){
 if(!state?.user)return;const cur=state.user.avatar||'',active=cur.startsWith('p:')?cur.slice(2):null;
 $('#avatar-body').innerHTML=`<div class="avatar-head">${face(state.user.name,state.user.avatar)}<b>${esc(state.user.name)}</b></div>
  <button type="button" class="primary avatar-upload-btn" data-avatar-upload="profile">上傳自己的圖片</button>
  <div class="avatar-grid">${AVATAR_PRESETS.map(([id,label,file])=>`<button type="button" class="avatar-opt" data-avatar-preset="${id}" aria-pressed="${active===id?'true':'false'}"><img src="avatars/presets/${file}" alt="" loading="lazy"><span>${esc(label)}</span></button>`).join('')}</div>
  ${cur?'<button type="button" class="text-button avatar-reset" data-avatar-preset="">改用名字首字</button>':''}`;
 $('#avatar-body').querySelectorAll('button').forEach(b=>b.disabled=busy);
}
function openAvatarDialog(){if(!state?.user)return;$('#avatar-error').textContent='';renderAvatarDialog();showDialog('#avatar-dialog')}
async function pickAvatarPreset(preset){
 if(busy||!state?.user)return;busy=true;$('#avatar-error').textContent='';
 // Optimistic UI: update avatar immediately with clean rollback if the server rejects or drops.
 const prev=state.user.avatar;state.user.avatar=preset?'p:'+preset:null;render();renderAvatarDialog();
 try{await api({action:'set_avatar',preset:preset||null});await refreshAfterWrite();renderAvatarDialog();notify('頭像已更新')}
 catch(e){state.user.avatar=prev;render();$('#avatar-error').textContent=e.message}finally{busy=false;renderAvatarDialog();updateConnection()}
}
$('#avatar-file')?.addEventListener('change',async e=>{
 const file=e.target.files?.[0];e.target.value='';if(!file)return;
 const errEl=avatarTarget==='start'?$('#start-error'):$('#avatar-error');if(errEl)errEl.textContent='';
 try{
  const blob=await cropAvatar(file);
  if(avatarTarget==='start'){if(startBlobUrl)URL.revokeObjectURL(startBlobUrl);startPreset=null;startBlob=blob;startBlobUrl=URL.createObjectURL(blob);renderStartAvatars();return}
  if(busy||!state?.user)return;busy=true;renderAvatarDialog();
  await uploadAvatarBlob(blob);await refreshAfterWrite();renderAvatarDialog();notify('頭像已上傳');
 }catch(x){if(errEl)errEl.textContent=x.message}finally{if(avatarTarget==='profile'){busy=false;renderAvatarDialog();updateConnection()}}
});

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
 morph($('#admin-round'),roundControls());$('#admin-round').querySelectorAll('button').forEach(x=>x.disabled=busy||!state.worker_online);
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
async function loadLogins(){try{const r=await fetch('game-api.php?resource=logins',{cache:'no-store',signal:AbortSignal.timeout(10000)}),d=await r.json();if(!r.ok)throw new Error(d.error||'無法讀取登入紀錄');
 $('#login-summary').textContent=`現在在線上 ${d.online} 人　今天登入 ${d.today} 人`;
 $('#login-log').innerHTML=d.logins.length?table(['時間','玩家','方式','裝置','最後在線'],d.logins.map(l=>`<tr><td>${esc(date(l.at))}</td><td>${esc(l.name)}</td><td>${({quick:'直接開始',register:'註冊',login:'密碼登入'})[l.kind]}</td><td>${esc(l.device)}</td><td>${l.last_seen_at?esc(date(l.last_seen_at)):'—'}</td></tr>`).join('')):'<p class="muted">還沒有登入紀錄。</p>'}catch(e){$('#login-summary').textContent=e.message}}

document.addEventListener('submit',e=>{if(e.target.id==='start-form')quickStart(e)});
document.addEventListener('click',e=>{
 const start=e.target.closest('[data-start]');if(start){openStart(start.dataset.start);return}
 if(e.target.closest('[data-open-avatar]')){openAvatarDialog();return}
 const up=e.target.closest('[data-avatar-upload]');if(up){avatarTarget=up.dataset.avatarUpload;$('#avatar-file')?.click();return}
 const sp=e.target.closest('[data-start-preset]');if(sp){if(startBlobUrl){URL.revokeObjectURL(startBlobUrl);startBlobUrl=null;startBlob=null}startPreset=startPreset===sp.dataset.startPreset?null:sp.dataset.startPreset;renderStartAvatars();return}
 const ap=e.target.closest('[data-avatar-preset]');if(ap){pickAvatarPreset(ap.dataset.avatarPreset);return}
 const scope=e.target.closest('[data-ranking]');if(scope){rankingScope=scope.dataset.ranking;render();return}
 const lively=e.target.closest('[data-lively]');if(lively){setLively(lively.dataset.lively==='1');return}
 const ms=e.target.closest('[data-mode-switch]');if(ms){const want=ms.dataset.modeSwitch||(simpleMode?'advanced':'simple');if(want===(simpleMode?'simple':'advanced'))return;try{localStorage.setItem('tide-mode',want)}catch{notify('瀏覽器不允許儲存設定，無法切換模式。');return}location.reload();return}
 const side=e.target.closest('[data-simple-side]');if(side){simpleOrder(selected,side.dataset.simpleSide);return}
 const news=e.target.closest('[data-news]');if(news){publishNews(news);return}
 if(e.target.closest('[data-close-trade]')){$('#trade-dialog').close();return}
 if(e.target.closest('#mini')){scrollTo({top:0,behavior:'smooth'});return}
 if(e.target.closest('#back')){if(history.state?.inside)history.back();else visit('#market');return}
 const tile=e.target.closest('[data-tile]');if(!tile)return;
 if(simpleMode){buzz(8);visit('#stock-'+tile.dataset.tile,tile.matches('.tile')?tile:null)}else{selectStock(tile.dataset.tile);indexView=false;render();scrollTo({top:0,behavior:'smooth'})}
});
