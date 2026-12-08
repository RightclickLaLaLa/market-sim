'use strict';
/* 簡單模式（預設），給沒買過股票的人用：首頁是總資產、十家公司的地圖和大家剛剛的買賣；點一格進到那家公司。
   限價、五檔、K 線、市場分析都在進階模式，切換鈕在「我的」最下面。 */
const simpleMode=(()=>{try{return localStorage.getItem('tide-mode')!=='advanced'}catch{return true}})();
document.body.dataset.mode=simpleMode?'simple':'advanced';
const dollars=c=>'$'+count(Math.round((c||0)/100)), shares=q=>count(q)+' 股';
/** 賺／賠多少；知道成本就加上百分比。 */
function gain(cents,cost){
 const v=Math.round(cents/100),p=cost>0?Math.abs(cents/cost*100):0;
 return v?`<b class="${tone(v)}">${v>0?'賺':'賠'} ${dollars(Math.abs(cents))}${p<.05?'':`（${p.toFixed(1)}%）`}</b>`:'<b class="flat">不賺不賠</b>'}
const held=list=>(list||[]).filter(x=>x.quantity>0), longs=()=>held(state?.portfolio?.positions), shorts=()=>held(state?.portfolio?.short_positions);
const holding=c=>longs().find(x=>x.symbol===c?.symbol), shorting=c=>shorts().find(x=>x.symbol===c?.symbol);

function renderSimple(s){
 const p=s.portfolio,c=current();
 renderSimpleHead(s);
 if($('#related-events'))morph($('#related-events'),simpleNews(s.events.filter(e=>indexView||(e.affected_symbols||[]).includes(c.symbol)).slice(0,3),indexView?null:c.symbol));
 $('#home-top').hidden=!indexView;
 if(indexView)morph($('#home-top'),`${p?heroHTML(p):'<div class="hero"><h2>近 15 分鐘行情</h2></div>'}<p class="fine map-help">點公司就能買賣。紅漲綠跌是近 15 分鐘，格子大＝公司大。</p><div class="map" role="group" aria-label="十家公司近 15 分鐘的走勢與漲跌">${tilesHTML(s.companies,innerWidth>900?720:358,400,new Set(longs().map(x=>x.symbol)),new Set(shorts().map(x=>x.symbol)))}</div>`);
 renderSimpleTrade(c,p);renderAccount();renderRanking(s);
 announceNews(s.events);cheer()}

/* ---- 首頁與公司頁的上半部 ---- */
const shortTime=(t,zone='Asia/Taipei')=>new Intl.DateTimeFormat('zh-TW',{timeZone:zone,month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit',hour12:false}).format(t*1000);
/** 總資產、賺多少、第幾名。at 是手指在走勢線上指到的時間點。 */
function heroHTML(p,at=null){
 const total=at?at.e:p.equity_cents,racing=roundNow(state.round,wallMs())?.phase==='running';
 return `<div class="hero"><small>${at?shortTime(at.t):'我的總資產'}</small><strong ${at?'data-still="1"':''} data-roll="${dollars(total)}"></strong><p>${gain(total-p.invested_cents,p.invested_cents)}${racing?'':`<a href="#leaderboard">${rankText(p)}</a>`}</p></div>`}
/** 第幾名，還差多少可以超過前一名。 */
function rankText(p){
 if(!state.orders.length)return '看排行榜';
 const {rows,me}=rankingRows(state,null);if(!me)return '—';
 const ahead=rows.filter(r=>r.rank<me.rank).at(-1),behind=rows.find(r=>r.rank>me.rank),gap=x=>'$'+count(Math.ceil(Math.abs(x.return_pct-me.return_pct)*p.invested_cents/1e4)+1);
 return `第 ${me.rank} 名`+(ahead?`，再賺 ${gap(ahead)} 超過 ${esc(ahead.name)}`:behind?`，領先 ${esc(behind.name)} ${gap(behind)}`:'')}
let reading=null; // 手指在股價線上指到的時間點
function renderSimpleHead(s){
 const ix=indexView&&s.market_index,c=current(),q=ix||c,now=ix?ix.value_cents:c.price_cents,r=reading||historyChart.summary()||{change:(q.day_change_bps||0)/100,difference:(now-q.reference_cents)/100,when:'今天'},v=r.difference;
 morph($('#company-detail'),`<div class="s-head" data-key="${q.symbol}"><h2>${ix?'大盤 <small>全市場加權指數</small>':`${esc(c.name)} <small>${symTag(c)}</small>`}</h2><strong class="s-price" ${reading?'data-still="1"':''} data-roll="${reading?reading.price.toFixed(2):price2(now)}"></strong><p class="s-change"><b class="${tone(v,'flat')}">${v>0?'▲':v<0?'▼':''} ${Math.abs(v).toFixed(2)}（${Math.abs(r.change).toFixed(2)}%）</b> ${r.when}</p></div>`);
 if(!ix)morph($('#mini'),`<b>${esc(c.name)}</b><span class="${tone(c.day_change_bps)}">${price2(c.price_cents)}</span>`)} // 往下捲時頂端顯示股價
const simpleNews=(events,symbol)=>events.length?`<ul class="s-news">${events.map(e=>{
 const {v,rival}=newsFor(e,symbol),about=!symbol&&e.scope==='company'&&e.affected_symbols?.[0],title=esc(e.title);
 return `<li data-key="${esc(e.id)}"><i class="${tone(v)}" aria-label="${v>0?'好消息':v<0?'壞消息':'消息'}">${v>0?'▲':v<0?'▼':'－'}</i><span>${about?`<button type="button" class="link" data-tile="${esc(about)}">${title}</button>`:title}<small>${rival?`對手的${v<0?'好消息':'壞消息'}，對${esc(current().name)}是${v<0?'壞事':'好事'}。`:''}${ago(e.active_at)}${newsLive(e)?'，剛發布':''}</small></span></li>`}).join('')}</ul>`:'<p class="empty">最近沒有消息。</p>';

/* ---- 買賣：電腦在右邊，手機固定在最下面 ---- */
function renderSimpleTrade(c,p){
 const box=$('#simple-trade'),h=holding(c),sh=shorting(c),start=(attr,label)=>`<div class="simple-buttons one"><button type="button" class="simple-buy" ${attr}>${label}</button></div>`,lev=x=>x.leverage>1?` · ${x.leverage}×`:'';
 const own=(x,title,price,cost)=>x?`<p class="simple-state"><b>${title} ${shares(x.quantity)}<small>${price}${lev(x)}</small></b>${gain(x.unrealized_cents,cost)}</p>`:'',sides=h?['buy','sell',sh&&'cover'].filter(Boolean):sh?['short','cover']:['buy','short'];
 box.hidden=!!p&&indexView;
 morph(box,!state.user?start('data-start="buy"','開始玩'):!p?start('data-action="join"','加入競賽')
  :own(h,'我有',h&&'買價 '+price2(h.cost_basis_cents/h.quantity),h?.margin_cents||h?.cost_basis_cents)+own(sh,'放空',sh&&'空價 '+price2(sh.proceeds_cents/sh.quantity),sh?.collateral_cents)
  +`<div class="simple-buttons ${['','','','three','four'][sides.length]}">${sides.map(x=>`<button type="button" class="simple-${x}" data-key="${x}" data-simple-side="${x}">${sideName[x]}${{short:'<small>賭它跌</small>',cover:'<small>結束放空</small>'}[x]||''}</button>`).join('')}</div>`);
 $$('[data-simple-side]').forEach(b=>b.disabled=busy||!canTrade())}
/** 下單面板：買進和放空選「多少錢」，賣出和買回選「幾股」。 */
function simpleOrder(symbol,side){
 if(!readyToTrade())return;
 const company=()=>state.companies.find(c=>c.symbol===symbol),start=company(),open=opening(side),cover=side==='cover',cash=freeCash(),best=bestPrice(start,side),max=open?Math.floor(cash*.995/100):owns(start,side);
 if(max<1||open&&best&&max*100<best){notify(open?'現金不夠下單，先賣掉或買回一些部位吧。':cover?'目前沒有可以買回的空單。':'這檔股票目前沒有可以賣的股數。');return}
 const choices=open?[...[1000,10000,50000].filter(v=>v<max).map(v=>[v,'$'+count(v)]),[max,'全部']]:[...(max>1?[[Math.floor(max/2),'一半']]:[]),[max,'全部']];
 const step=open?max>20000?1000:100:1,ends=Math.ceil(max/step),own=(cover?shorting:holding)(start),each=own?(cover?own.proceeds_cents:own.cost_basis_cents)/own.quantity:0;
 let amount=choices[open?Math.min(choices.length-1,1):choices.length-1][0];
 const plan=()=>{const c=company(),q=open?Math.min(1e6,maxShares(c,{side},amount*100,1)):amount;return {c,q,w:bookWalk(c,side,q)}};
 const prepare=()=>{const {q,w}=plan();if(!w.filled)return open?'這個金額現在無法成交，換一個金額試試。':'現在沒有對手掛單，等幾秒再試。';trade.payload=orderPayload(start,{side,q,type:'market',tif:'IOC'});return ''};
 tide.reset();$('#trade-dialog').dataset.side=buying(side)?'buy':'sell';
 openTrade(`${sideName[side]} ${start.name}`,`<div class="simple-order"><p class="simple-amount"><strong></strong><span>${open?'可以用 '+dollars(cash):`手上有 ${shares(max)}${cover?'空單':''}`}</span></p><input class="simple-slide" type="range" min="1" max="${ends}" aria-label="${open?'要花多少錢':'要操作幾股'}" ${ends<2?'hidden':''}><div class="simple-choices">${choices.map(([,label],i)=>`<button type="button" data-choice="${i}">${label}</button>`).join('')}</div><p class="simple-result" aria-live="polite"></p></div>`,`確定${sideName[side]}`,{prepare,each},'取消');
 const box=$('#trade-review'),slide=box.querySelector('.simple-slide'),press=(b,yes)=>b.setAttribute('aria-pressed',yes);
 const update=(animate=true)=>{
  const {c,q,w}=plan(),cost=Math.round(each*w.filled),stuck=buying(side)?c.price_cents>=c.limit_up_cents&&'漲停鎖住了，現在沒人要賣。':c.price_cents<=c.limit_down_cents&&'跌停鎖住了，現在沒人要買。';
  roll(box.querySelector('strong'),open?'$'+count(amount):shares(amount),animate);
  slide.value=Math.ceil(amount/step);slide.style.setProperty('--done',(slide.value-1)/Math.max(1,ends-1)*100+'%');
  box.querySelectorAll('[data-choice]').forEach(b=>press(b,choices[b.dataset.choice][0]===amount));
  $('#trade-submit').disabled=!w.filled;
  const moved=Math.abs(w.avg/c.price_cents-1)>.003,tip=side==='buy'?(moved?'買得越多，價格會被推得越高。':'')+'有價差和手續費，剛買完會先小賠一點。':moved?'空得越多，價格會被壓得越低':'看跌獲利：股價跌越多賺越多';
  morph(box.querySelector('.simple-result'),!q&&best?`一股要 ${dollars(best)}，錢不夠買 1 股。`:!w.filled?stuck||'現在沒有對手掛單，等幾秒再試。'
   :open?`大約${side==='buy'?'買到':'放空'} <b>${shares(q)}</b>，${side==='buy'?'一股':'均價'} ${price2(w.avg)} 元${tip?`<small>${tip}</small>`:''}`
   :cover?`買回 <b>${shares(w.filled)}</b>，${gain(cost-w.amount-w.fee,Math.round(own.collateral_cents*w.filled/own.quantity))}`:`拿回大約 <b>${dollars(w.amount-w.fee)}</b>，${gain(w.amount-w.fee-cost,cost)}`)};
 const set=(v,animate)=>{amount=v;$('#trade-error').textContent='';update(animate)};
 box.oninput=()=>{const n=Number(slide.value);set(n===ends?max:n*step,false)};
 box.onclick=e=>{const b=e.target.closest('button');if(!b)return;buzz(8);set(choices[b.dataset.choice][0])};
 trade.live=update;update(false);$('#trade-submit').focus({preventScroll:true})}
/** 成交後，在升起的海水上顯示結果。沒有成交就回傳 false。 */
function celebrate({symbol,side,quantity,leverage:lev=1},r){
 const n=r.status==='filled'?quantity:r.filled_quantity||0;if(!n)return false;
 const name=esc(state.companies.find(x=>x.symbol===symbol).name),open=opening(side),cover=side==='cover',fees=r.fee_cents||0,sum=n*r.price_cents+(buying(side)?fees:-fees),made=open?0:Math.round((cover?-1:1)*(sum-trade.each*n)/100);
 const margin='保證金 '+dollars(Math.ceil(n*r.price_cents/lev)+fees),title=made>0?'賺到了':{buy:'買到了',short:'放空了',cover:'買回了',sell:'賣掉了'}[side];
 tide.full(`<svg class="tick" viewBox="0 0 52 52" aria-hidden="true"><path d="M14 27l8.5 8.5L39 18"/></svg><p>${title}</p><strong>${shares(n)}</strong><span>${name}${lev>1?`（${lev}×）`:''} ${made?shares(n):''}，${open?side==='buy'&&lev===1?'花了 '+dollars(sum):margin:(cover?'平倉 ':'拿回 ')+dollars(sum)}</span><span class="tide-place"></span>${newBadges().map(b=>`<div class="won"><i aria-hidden="true">${b.icon}</i><span><b>${b.name}</b>${b.how}</span></div>`).join('')}<button type="button" data-close="trade-dialog" data-close-trade>好</button>`);
 $('#tide').dataset.side=made>0||side==='buy'||cover&&!made?'buy':'sell';
 if(made)countTo($('#tide strong'),made,v=>(made<0?'賠 $':'+$')+count(Math.abs(Math.round(v))));
 loadInsight(symbol,true).then(()=>{const place=insights[symbol]?.holders?.top.find(x=>isMe(x.name))?.place,line=$('.tide-place');if(side==='buy'&&place&&line)line.textContent=`你是玩家第 ${place} 大股東`});
 return true}

/* ---- 成就：從帳戶算出來，記在這台裝置 ---- */
const BADGES=[
 ['first','股','成為股東','第一次買股票',s=>s.orders.some(o=>o.side==='buy')],
 ['win','賺','落袋為安','賣股票賺到錢',s=>everWon(s.orders)],
 ['three','3','分散投資','同時持有 3 家公司',()=>longs().length>=3],
 ['ten','10','全部收集','同時持有 10 家公司',s=>longs().length>=s.companies.length],
 ['brave','勇','大膽出手','一家公司買到約 5 萬',()=>longs().some(x=>x.cost_basis_cents>=49e5)],
 ['one','1%','開始上漲','總資產賺 1%',s=>s.portfolio.return_pct>=1],
 ['five','5%','乘風破浪','總資產賺 5%',s=>s.portfolio.return_pct>=5],
 ['top','冠','第一名','贏一局，或排行榜第一',s=>{const {rows,me}=rankingRows(s,null);return s.round?.finished&&s.round.standings.length>2&&myRound(s.round)?.place===1||me?.rank===1&&me.return_pct>0&&rows.length>3}],
].map(([id,icon,name,how,ok])=>({id,icon,name,how,ok}));
/** 有沒有任何一次賣得比平均買價高（訂單由新到舊）。 */
function everWon(orders){
 const own={};
 return [...orders].reverse().some(o=>{
  const h=own[o.symbol]??={q:0,c:0},each=h.c/h.q;
  if(o.side==='buy'){h.q+=o.quantity;h.c+=o.amount_cents}else if(o.side==='sell'&&h.q){h.q=Math.max(0,h.q-o.quantity);h.c=each*h.q;return o.price_cents>each*1.0005}})}
const badgeKey=()=>'tide-badges-'+state.user.id, ownBadges=()=>{try{return JSON.parse(localStorage.getItem(badgeKey())||'[]')}catch{return []}};
function newBadges(){
 const had=ownBadges(),now=state.portfolio?BADGES.filter(b=>!had.includes(b.id)&&b.ok(state)):[];
 try{if(now.length)localStorage.setItem(badgeKey(),JSON.stringify([...had,...now.map(b=>b.id)]));return now}catch{return []}}
/** 沒在買賣的時候，拿到成就或名次進步就說一聲。 */
let bestRank=null;
const quiet=()=>$('#notice').hidden&&!$('dialog[open]')&&!document.hidden;
function cheer(){
 if(!state.portfolio||!quiet())return;
 const [won]=newBadges(),{me}=rankingRows(state,null);
 if(won){notify(`解鎖成就「${won.name}」：${won.how}`,{tone:'won',to:'#portfolio'});buzz([10,40,10]);return}
 if(!me||bestRank&&me.rank>=bestRank)return;
 if(bestRank&&me.rank<=10&&me.return_pct>0)notify(`你衝到第 ${me.rank} 名了`,{tone:'won',to:'#leaderboard'});bestRank=me.rank}

/* ---- 我的、排行榜 ---- */
/** 把同一筆下單分多次成交的列合併成一筆顯示。 */
function groupOrders(orders){
 const map=new Map(),out=[];
 for(const o of orders||[]){
  const k=o.instruction_id?`i${o.instruction_id}`:`o${o.id}`,g=map.get(k);
  if(g){g.quantity+=o.quantity;g.amount_cents+=o.amount_cents;g.price_cents=Math.round(g.amount_cents/g.quantity)}
  else{const row={...o,key:k};map.set(k,row);out.push(row)}
 }
 return out}
function renderAccount(){
 const s=state,p=s.portfolio;if(!p){morph($('#portfolio-content'),'<p class="empty">還沒開始玩。<br><button type="button" class="simple-buy start-inline" data-start>開始玩</button></p>');return}
 const rows=longs().sort((a,b)=>b.market_value_cents-a.market_value_cents),short=shorts().sort((a,b)=>b.liability_cents-a.liability_cents),waiting=(s.instructions||[]).filter(i=>i.status==='pending').length,own=ownBadges(),recent=groupOrders(s.orders).slice(0,15);
 const bar=(cls,key,v)=>`<i class="${cls}" data-key="${key}" data-css="--w:${(Math.max(0,v)/Math.max(1,p.equity_cents)*100).toFixed(1)}%"></i>`;
 const row=(x,key,dot,tag,sub,value,result,side)=>`<li data-key="${key}"><button type="button" class="simple-open" data-tile="${x.symbol}"><i class="dot ${dot}"></i><span><b>${esc(x.name)}${tag}</b><small>${shares(x.quantity)}${sub}</small></span><span class="feed-sum">${dollars(value)}<small>${result}</small></span></button><button type="button" class="simple-${side}" data-position-side="${side}" data-position-symbol="${x.symbol}">${sideName[side]}</button></li>`;
 morph($('#portfolio-content'),`<div class="profile-bar">${face(s.user.name,s.user.avatar)}<b>${esc(s.user.name)}</b><button type="button" class="avatar-edit" data-open-avatar>換頭像</button></div>${heroHTML(p,lineMoment(p))}${lineHTML(p)}
 <div class="mix" aria-hidden="true">${rows.map((x,i)=>bar('m'+i%5,x.symbol,x.market_value_cents-(x.loan_cents||0))).join('')}${short.map(x=>bar('mshort','s-'+x.symbol,x.locked_cents-x.liability_cents)).join('')}${bar('mcash','cash',p.cash_cents)}</div>
 ${waiting?`<p class="balance-note">你在進階模式還有 ${waiting} 筆未成交的委託。<button type="button" class="text-button" data-mode-switch>切換到進階模式處理</button></p>`:''}
 <ul class="simple-holdings">${rows.map((x,i)=>{const total=x.unrealized_cents,day=x.day_pnl_cents??total,loan=x.loan_cents>0;
  return row(x,x.symbol,'m'+i%5,loan?`<em class="tag-lev">${x.leverage}×</em>`:'',Math.abs(day-total)<100?'':` · 累計 ${gain(total)}`,x.market_value_cents,'今天 '+gain(day,loan&&x.margin_cents||(x.day_basis_cents??x.cost_basis_cents)),'sell')}).join('')}${short.map(x=>row(x,'s-'+x.symbol,'mshort',`<em class="tag-short">放空${x.leverage>1?` ${x.leverage}×`:''}</em>`,` · 保證金 ${dollars(x.collateral_cents)}`,x.liability_cents,gain(x.unrealized_cents,x.collateral_cents),'cover')).join('')}<li data-key="cash"><div class="simple-open"><i class="dot mcash"></i><span><b>現金</b></span><span class="feed-sum">${dollars(p.cash_cents)}</span></div></li></ul>${rows.length||short.length?'':'<p class="empty"><a class="button primary" href="#market">去挑一家公司</a></p>'}
 <details class="simple-history"><summary>最近買賣紀錄${recent.length?`（${recent.length} 筆）`:''}</summary>${recent.length?`<ul class="simple-trades">${recent.map(o=>`<li data-key="${o.key}"><span><b class="${buying(o.side)?'up':'down'}">${sideName[o.side]}</b> ${esc(o.company_name||o.symbol)}<small>${shares(o.quantity)} @ ${price2(o.price_cents)} · ${ago(o.created_at)}</small></span><span class="feed-sum">${dollars(o.amount_cents)}</span></li>`).join('')}</ul>`:'<p class="empty">還沒有買賣紀錄。</p>'}</details>
 <h3>成就 <small>${own.length}／${BADGES.length}</small></h3><ul class="badges">${BADGES.map(b=>`<li class="${own.includes(b.id)?'got':''}"><i aria-hidden="true">${b.icon}</i><b>${b.name}</b><small>${b.how}</small></li>`).join('')}</ul>${s.user.quick?'':'<p class="sign-out"><button type="button" class="text-button" data-action="logout">登出</button></p>'}`)}
/** 排行榜只顯示全部玩家（有開小型比賽局時可切換當局與全部）。沒買過任何股票（剛好 0%）的人不列入。 */
let rankingScope=null;
function rankingRows(s){
 const all=s.leaderboard.filter(r=>r.return_pct!==0||r.is_me);
 let rank=0;const rows=all.map((r,i)=>({...r,rank:rank=i&&r.return_pct===all[i-1].return_pct?rank:i+1}));
 return {scope:'all',rows,all:all.length,me:rows.find(r=>r.is_me)}}
/** 排行榜上方的分頁（兩種模式共用）；回傳目前選到哪一頁。 */
function rankingTabs(s){
 const g=s.round,scope=rankingScope==='cap'?'cap':g&&(rankingScope??'round')==='round'?'round':'all';
 morph($('#ranking-tabs'),segments('ranking',scope,[...(g?[['round',`第 ${g.number} 局`]]:[]),['all',g?`全部 ${rankingRows(s).all} 人`:'玩家'],['cap','公司市值']]));
 if(scope==='cap')morph($('#ranking'),capRankingHTML());
 return scope}
function renderRanking(s){
 const scope=rankingTabs(s);if(scope==='cap')return;
 const g=s.round,inRound=scope==='round',r=rankingRows(s);
 const rows=inRound?g.standings.map(x=>({...x,rank:x.place,note:(x.profit_cents<0?'賠 ':'賺 ')+dollars(Math.abs(x.profit_cents))})):r.rows.map(x=>({...x,note:dollars(x.equity_cents)}));
 glide($('#ranking'),()=>morph($('#ranking'),rows.length?`<ol class="holders ranking-list">${rows.slice(0,100).map(x=>`<li data-key="${esc(x.name)}" class="${x.is_me?'me':''}"><b class="place p${x.rank}">${x.rank}</b>${face(x.name,x.avatar)}<span><b>${x.is_me?'你':esc(x.name)}</b><small>${x.note}</small></span>${signed(x.return_pct)}</li>`).join('')}</ol>`:`<p class="empty">${inRound?'還沒有人出手，買一家公司就會出現在這裡。':'目前還沒有人交易，買一家公司就會出現在這裡。'}</p>`))}

/* ---- 開始玩：只要名字（也可以不填），選頭像後直接開始。換頭像也在這裡 ---- */
let startThen=null,startAvatar={},avatarFor='profile'; // startAvatar：{preset} 或 {blob,url}
const avatarOption=(attr,pressed,src,label)=>`<button type="button" class="avatar-opt" ${attr} aria-pressed="${pressed}">${src?`<img src="${esc(src)}" alt="">`:'<span class="avatar-plus" aria-hidden="true">+</span>'}<span>${label}</span></button>`;
const presetOptions=(attr,now)=>AVATARS.map(([id,label,file])=>avatarOption(`${attr}="${id}"`,now===id,'avatars/presets/'+file,label)).join('');
function setStartAvatar(next){
 if(startAvatar.url)URL.revokeObjectURL(startAvatar.url);startAvatar=next;
 $('#start-avatars').innerHTML=avatarOption('data-avatar-upload="start"',!!next.url,next.url,next.url?'已選照片':'上傳')+presetOptions('data-start-preset',next.preset)}
on('[data-start]',b=>{startThen=b.dataset.start;setStartAvatar({});$('#start-error').textContent='';$('#start-dialog').showModal()});
on('[data-start-preset]',({dataset:{startPreset:preset}})=>setStartAvatar(startAvatar.preset===preset?{}:{preset}));
$('#start-form').onsubmit=async e=>{
 e.preventDefault();let name=null;
 await act('#start-error',async()=>{
  const {preset,blob}=startAvatar,d=await api({action:'quick_start',name:$('#start-name').value,...(preset&&{preset})});
  if(blob)await uploadAvatar(blob).catch(()=>{});
  await refreshAfterWrite();$('#start-dialog').close();name=d.user.name},'#start-submit');
 if(name===null)return;
 if(startThen==='buy'&&!indexView&&simpleMode)simpleOrder(selected,'buy');else notify(`${name}，進場成功！點一家公司就能買賣。`,{tone:'won'})};

/** 把照片裁成 256×256 的正方形再上傳，手機照片才不會太大。 */
async function cropAvatar(file){
 const img=await createImageBitmap(file).catch(()=>{throw new Error('讀不到這張圖片，換一張試試。')}),side=Math.min(img.width,img.height),canvas=document.createElement('canvas');
 canvas.width=canvas.height=256;const g=canvas.getContext('2d');g.fillStyle='#fff';g.fillRect(0,0,256,256);
 g.drawImage(img,(img.width-side)/2,(img.height-side)/2,side,side,0,0,256,256);
 return new Promise(done=>canvas.toBlob(done,'image/jpeg',.86))}
function uploadAvatar(blob){const body=new FormData();body.append('avatar',blob,'avatar.jpg');return server('',{method:'POST',headers:csrf(),body},'avatar.php')}
function renderAvatars(){
 const {name,avatar}=state.user;
 morph($('#avatar-body'),`<div class="avatar-head">${face(name,avatar)}<b>${esc(name)}</b></div><button type="button" class="primary avatar-upload-btn" data-avatar-upload="profile">上傳自己的圖片</button><div class="avatar-grid">${presetOptions('data-avatar-preset',avatar?.replace('p:',''))}</div>${avatar?'<button type="button" class="text-button avatar-reset" data-avatar-preset="">改用名字首字</button>':''}`)}
const changeAvatar=work=>act('#avatar-error',async()=>{const before=state.user.avatar;try{await work();await refreshAfterWrite();notify('頭像已更新')}catch(e){state.user.avatar=before;throw e}finally{renderAvatars()}});
on('[data-open-avatar]',()=>{$('#avatar-error').textContent='';renderAvatars();$('#avatar-dialog').showModal()});
on('[data-avatar-preset]',({dataset:{avatarPreset:preset}})=>changeAvatar(()=>{state.user.avatar=preset?'p:'+preset:null;renderAvatars();return api({action:'set_avatar',preset:preset||null})})); // 先換給你看，失敗再換回來
on('[data-avatar-upload]',b=>{avatarFor=b.dataset.avatarUpload;$('#avatar-file').click()});
$('#avatar-file').onchange=async e=>{
 const file=e.target.files[0];e.target.value='';if(!file)return;
 if(avatarFor==='profile'){changeAvatar(async()=>uploadAvatar(await cropAvatar(file)));return}
 try{const blob=await cropAvatar(file);setStartAvatar({blob,url:URL.createObjectURL(blob)})}catch(x){$('#start-error').textContent=x.message}};

/** 新消息跳通知，但只有跟你有關的：你的股票、正在看的公司，或全市場。 */
let seenNews=null;
function announceNews(events){
 const fresh=seenNews?events.filter(e=>!seenNews.has(e.id)&&e.sentiment!=='neutral'):[];seenNews=new Set([...(seenNews||[]),...events.map(e=>e.id)]);
 if(!fresh.length||!quiet())return;
 const about=e=>e.scope==='company'?e.target_id:null,mine=e=>longs().some(x=>x.symbol===about(e))||shorts().some(x=>x.symbol===about(e)),e=fresh.find(mine)||fresh.find(x=>!indexView&&about(x)===selected)||fresh.find(x=>x.scope==='market');
 if(e)notify((mine(e)?'你的股票，':'')+e.title,{tone:e.sentiment==='positive'?'up':'down',to:about(e)?'#stock-'+about(e):'#market'})}

/* ---- 點擊 ---- */
on('[data-ranking]',b=>{rankingScope=b.dataset.ranking;render()});
const modeNow=simpleMode?'simple':'advanced';
$$('.mode-toggle button').forEach(b=>b.setAttribute('aria-pressed',b.dataset.modeSwitch===modeNow));
on('[data-mode-switch]',b=>{const want=b.dataset.modeSwitch||'advanced';if(want===modeNow)return;try{localStorage.setItem('tide-mode',want);location.reload()}catch{notify('瀏覽器不讓網站存設定，沒辦法切換模式。')}});
on('[data-simple-side]',b=>simpleOrder(selected,b.dataset.simpleSide));
on('#mini',()=>scrollTo({top:0,behavior:'smooth'}));
on('#back',()=>history.state?.inside?history.back():visit('#market'));
on('[data-tile]',b=>{if(simpleMode){buzz(8);visit('#stock-'+b.dataset.tile,b.matches('.tile')?b:null)}else if(document.body.dataset.view!=='market'){location.hash='#stock-'+b.dataset.tile}else{selectStock(b.dataset.tile);render();scrollTo({top:0,behavior:'smooth'})}});
