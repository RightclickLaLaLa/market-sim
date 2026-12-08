'use strict';
/* 公司頁圖表下面的三塊：在做什麼、誰在買賣、賺不賺錢。兩種模式都有。 */
const insights={},insightAsked={},insightFailed={};let insightTab='holders',moneyTab='revenue';
async function loadInsight(symbol,force=false){
 if(!symbol||!force&&Date.now()-(insightAsked[symbol]||0)<(insightFailed[symbol]?15000:4500))return;
 insightAsked[symbol]=Date.now();if(force)insightFailed[symbol]=false;
 try{insights[symbol]=await server({resource:'insight',symbol});insightFailed[symbol]=false}catch{insightFailed[symbol]=true}
 renderInsight()}

/** 大數字：公司用「億」，玩家用「萬」。 */
const inYi=c=>{const v=(c||0)/1e10,a=Math.abs(v);return a>=10000?(v/10000).toFixed(1)+' 兆':a>=100?Math.round(v)+' 億':a>=1?v.toFixed(1)+' 億':count(Math.round(v*10000))+' 萬'};
const inWan=c=>{const v=Math.round((c||0)/100);return v>=10000?(v/10000).toFixed(v>=1e6?0:1)+' 萬':count(v)};
function ago(iso){const s=Math.max(0,(marketMs()-Date.parse(iso))/1000);return s<60?'剛剛':s<3600?Math.floor(s/60)+' 分鐘前':s<86400?Math.floor(s/3600)+' 小時前':Math.floor(s/86400)+' 天前'}
const TRADERS={player:['玩家','你和其他真人玩家',false],noise:['散戶','隨機小額買賣，讓價格持續跳動',true],momentum:['追漲派','漲就追、跌就砍',true],value:['撿便宜派','偏離基本面 5% 以上就反向操作',true],panic:['膽小派','遇大利空或急跌就先拋售',true],market_maker:['造市商','隨時掛買賣單，提供盤口流動性',true]};
const isMe=name=>state.user?.name===name, youOr=name=>isMe(name)?'你':esc(name);
/** 一排選項，底色會滑到選中的那一個。 */
const segments=(attr,now,list)=>`<div class="seg" role="group" data-css="--n:${list.length};--at:${list.findIndex(([k])=>k===now)}">${list.map(([k,label])=>`<button type="button" data-${attr}="${k}" aria-pressed="${k===now}">${label}</button>`).join('')}</div>`;

const DID={buy:'買了',sell:'賣了',short:'放空',cover:'買回'};
const activityHTML=(rows,withCompany)=>rows.length?`<ul class="feed">${rows.map(a=>`<li data-key="a${a.id}">${face(a.name,a.avatar)}<span><b>${youOr(a.name)}</b> <em class="${buying(a.side)?'up':'down'}">${DID[a.side]}</em> ${withCompany?`<button type="button" class="link" data-tile="${a.symbol}">${esc(a.company)}</button>`:shares(a.quantity)}</span><span class="feed-sum">$${inWan(a.amount_cents)}<small>${ago(a.at)}</small></span></li>`).join('')}</ul>`:'<p class="empty">還沒有人買賣，你可以當第一個。</p>';
function holdersHTML(h){
 const own=holding(current()),made=v=>Math.abs(v)<.05?'不賺不賠':`${v>0?'賺':'賠'} ${Math.abs(v).toFixed(1)}%`;
 const top=h.top.map(x=>isMe(x.name)&&own?{...x,quantity:own.quantity,value_cents:own.market_value_cents,return_pct:own.unrealized_cents/Math.max(1,own.cost_basis_cents)*100}:x); // 自己那一列用最新的數字
 const botNote=h.bots?.quantity?`<p class="fine">以上僅列真人玩家（不含機器人）。5 隻市場機器人目前共持有 ${shares(h.bots.quantity)}（約 $${inWan(h.bots.value_cents)}），是主要盤口與成交來源。</p>`:'';
 return (top.length?`<ol class="holders">${top.map(x=>`<li data-key="h${esc(x.name)}" class="${isMe(x.name)?'me':''}"><b class="place p${x.place}">${x.place}</b>${face(x.name,x.avatar)}<span><b>${youOr(x.name)}</b><small>${shares(x.quantity)}</small></span><span class="feed-sum">$${inWan(x.value_cents)}<small class="${Math.abs(x.return_pct)<.05?'':tone(x.return_pct)}">${made(x.return_pct)}</small></span></li>`).join('')}</ol>${h.total>top.length?`<p class="fine">共 ${h.total} 位玩家持有</p>`:''}`:'<p class="empty">還沒有真人玩家持有。現在買，你就是玩家第一大股東。</p>')+botNote}
function flowHTML(flow){
 const most=Math.max(1,...flow.flatMap(f=>[f.bought_cents,f.sold_cents])),bar=(cls,v)=>`<i class="${cls}" data-css="--w:${(Math.sqrt(v/most)*100).toFixed(1)}%"></i>`;
 return `<ul class="flow">${Object.entries(TRADERS).map(([kind,[name,how,isBot]])=>{
  const {bought_cents:b=0,sold_cents:s=0}=flow.find(f=>f.kind===kind)||{},net=b-s;
  return `<li data-key="${kind}"><span><b>${name}${isBot?' <em class="tag-bot">電腦</em>':''}</b><small>${how}</small></span><span class="feed-sum ${tone(net)}">${!b&&!s?'沒動作':net?`${net>0?'多買':'多賣'} $${inWan(Math.abs(net))}`:'買賣一樣多'}</span>${b||s?`<span class="flow-bars" aria-hidden="true">${bar('flow-sold',s)}${bar('flow-bought',b)}</span>`:''}</li>`}).join('')}</ul><p class="fine">最近 1 小時（標示「電腦」者為市場機器人）。<span class="down">左邊是賣出</span>，<span class="up">右邊是買進</span>。</p>`}
const peopleHTML=d=>`<h3>誰在買賣</h3>${segments('people',insightTab,[['holders','大股東'],['flow','買賣力道'],['activity','最近交易']])}<div class="seg-body" data-key="${insightTab}">${{holders:()=>holdersHTML(d.holders),flow:()=>flowHTML(d.flow),activity:()=>activityHTML(d.activity,false)}[insightTab]()}</div>`;
function aboutHTML(c,a){
 const rival=state.companies.find(x=>x.symbol===c.rival_symbol);
 return `<h3>在做什麼</h3><p class="tagline">${esc(a.tagline)}</p><div class="mix" aria-hidden="true">${a.products.map((p,i)=>`<i class="m${i}" data-css="--w:${p.revenue_pct}%"></i>`).join('')}</div><ul class="mix-key">${a.products.map((p,i)=>`<li><i class="m${i}"></i>${esc(p.name)} <b>${p.revenue_pct}%</b></li>`).join('')}</ul><p class="fine">${a.founded_year} 年成立，總部在${esc(a.city)}，${count(a.employees)} 位員工。${rival?`對手是 <button type="button" class="link" data-tile="${rival.symbol}">${esc(rival.name)}</button>`:''}</p>`}
function moneyHTML(c,{company:a,day={}}){
 const now=a.quarters[0];if(!now)return '';
 const q=[...a.quarters].reverse(),key=moneyTab==='revenue'?'revenue_cents':'net_income_cents',most=Math.max(...q.map(x=>Math.abs(x[key]))),profit=now.net_income_4q_cents,pe=profit<0?null:c.price_cents/a.eps_4q_cents,dividend=a.dividends[0]?.per_share_cents,today=(pick,v)=>v?price2(pick(v,c.price_cents)):'—';
 const facts=[['市值',inYi(c.market_cap_cents)],['拉漲停約需',c.limit_capital_cents?'$'+inWan(c.limit_capital_cents):'—'],['本益比',pe?pe.toFixed(1)+' 倍':'虧損中'],['一股一年賺',price2(a.eps_4q_cents)+' 元'],['一股發股利',dividend?price2(dividend)+' 元':'沒有發'],['今天最高',today(Math.max,day.high_cents)],['今天最低',today(Math.min,day.low_cents)],['昨天收盤',price2(c.reference_cents)],['今天成交',day.volume===undefined?'—':shares(day.volume)]];
 const lines=Object.entries({revenue:'營收',gross_profit:'毛利',operating_income:'營業利益',net_income:'淨利',assets:'資產',liabilities:'負債',equity:'淨值',cash:'現金',operating_cash_flow:'營業現金流'}).filter(([f])=>now[f+'_cents']!==null);
 return `<h3>賺不賺錢</h3><p class="tagline">一年賣 ${inYi(now.revenue_4q_cents)}，${profit<0?'賠':'賺'} ${inYi(Math.abs(profit))}。${now.revenue_yoy_pct===null?'':`最近一季的生意比去年${now.revenue_yoy_pct>=0?'多':'少'} ${Math.abs(now.revenue_yoy_pct).toFixed(0)}%。`}</p>${segments('money',moneyTab,[['revenue','營收'],['profit','獲利']])}
 <div class="quarters">${q.map(x=>`<div class="${x[key]<0?'loss':''} ${x===now?'now':''}"><b>${inYi(x[key])}</b><i data-css="--h:${Math.max(.03,Math.abs(x[key])/most).toFixed(3)}"></i><small>${x.label.slice(2)}</small></div>`).join('')}</div>
 <dl class="facts">${pairs(facts)}</dl>${pe?`<p class="fine">本益比 ${pe.toFixed(1)} 倍：照現在賺錢的速度，${Math.round(pe)} 年能賺回股價。數字越小，股票越便宜。</p>`:''}<details class="statements"><summary>財務報表</summary>${table(['',...a.quarters.map(x=>x.label)],lines.map(([f,name])=>[`<b>${name}</b>`,...a.quarters.map(x=>inYi(x[f+'_cents']))]))}</details>`}
/* ---- 公司清單：市值排行，和 ETF 的成分股 ---- */
const byCap=()=>state.companies.filter(c=>!c.is_etf).sort((a,b)=>b.market_cap_cents-a.market_cap_cents);
const companyRows=(sub,right)=>`<ol class="holders">${byCap().map((c,i)=>`<li data-key="${c.symbol}"><b class="place p${i+1}">${i+1}</b><span><button type="button" class="link" data-tile="${c.symbol}">${esc(c.name)}</button><small>${sub(c)}</small></span><span class="feed-sum">${right(c)}</span></li>`).join('')}</ol>`;
const capRankingHTML=()=>companyRows(c=>`股價 ${price2(c.price_cents)}　今天 ${change(c.day_change_bps/100)}`,c=>inYi(c.market_cap_cents))+'<p class="fine">市值＝股價 × 發行股數，也就是把整家公司買下來要多少錢。</p>';
const partsHTML=()=>`<h3>裡面有哪些公司</h3><p class="tagline">買一股 ETF，等於一次買下面九家公司。公司越大，佔的比例越高。</p>${companyRows(c=>`今天 ${change(c.day_change_bps/100)}`,c=>(c.index_weight_bps/100).toFixed(1)+'%')}`;
const navHTML=c=>{const off=(c.price_cents/c.nav_cents-1)*100;return `<h3>淨值</h3><dl class="facts">${pairs([['淨值',price2(c.nav_cents)],['現在股價',price2(c.price_cents)],['股價比淨值',Math.abs(off)<.05?'一樣':(off>0?'貴 ':'便宜 ')+Math.abs(off).toFixed(2)+'%']])}</dl><p class="fine">淨值是九家公司按比例算出來的價值。九家公司漲，ETF 就漲，股價會貼著淨值走。</p>`};
function renderInsight(){
 if(!state)return;
 const symbol=shownSymbol(),d=insights[symbol],c=current(),a=d?.company;
 const show=(id,html)=>{$(id).hidden=!html;if(html)morph($(id),html)};
 show('#home-feed',indexView&&simpleMode&&d&&`<h3>大家剛剛買了什麼</h3>${activityHTML(d.activity.slice(0,6),true)}`);
 show('#company-about',indexView?'':c?.is_etf?partsHTML():a?aboutHTML(c,a):insightFailed[symbol]?`<p class="empty">公司資料載入失敗。<button type="button" class="link" data-retry-insight>再試一次</button></p>`:'<div class="skeleton" aria-busy="true" aria-label="載入公司資料中"><i></i><i></i></div>');
 show('#company-people',a&&!indexView&&peopleHTML(d));
 show('#company-money',a&&!indexView&&(c.is_etf?navHTML(c):moneyHTML(c,d)));
 if(a)historyChart.setRecord(d.record)}
on('[data-retry-insight]',()=>loadInsight(shownSymbol(),true));
on('[data-people]',b=>{insightTab=b.dataset.people;renderInsight()});
on('[data-money]',b=>{moneyTab=b.dataset.money;renderInsight()});
