'use strict';
/* The company page under the chart (2026-12-08), in both modes: what the company does, who holds and trades it, and how it
   earns. Data: game-api.php?resource=insight, the same for every visitor, asked again when quotes change. */
const insights={},insightAsked={},insightState={};let insightTab='holders',moneyTab='revenue';
async function loadInsight(symbol,force=false){
 if(!symbol||!force&&Date.now()-(insightAsked[symbol]||0)<(insightState[symbol]==='error'?15000:4500))return;insightAsked[symbol]=Date.now();
 if(!insights[symbol]&&(force||insightState[symbol]!=='error')){insightState[symbol]='loading';renderInsight()}
 try{const r=await fetch('game-api.php?'+new URLSearchParams({resource:'insight',symbol}),{credentials:'omit',cache:'no-store',signal:AbortSignal.timeout(8000)});if(!r.ok)throw new Error(r.status);const d=await r.json();if(d.symbol!==symbol)return;insights[symbol]=d;insightState[symbol]='ok';renderInsight()}
 catch{if(!insights[symbol]){insightState[symbol]='error';renderInsight()}}}

/** 1234500000000 cents -> 123 億; amounts of players in 萬. */
const inYi=c=>{const v=(c||0)/1e10,a=Math.abs(v);return a>=10000?(v/10000).toFixed(1)+' 兆':a>=100?Math.round(v)+' 億':a>=1?v.toFixed(1)+' 億':Math.round(v*10000).toLocaleString('zh-TW')+' 萬'};
const inWan=c=>{const v=Math.round((c||0)/100);return v>=10000?(v/10000).toFixed(v>=1e6?0:1)+' 萬':v.toLocaleString('zh-TW')};
function ago(iso){const s=Math.max(0,(marketMs()-Date.parse(iso))/1000);return s<60?'剛剛':s<3600?Math.floor(s/60)+' 分鐘前':s<86400?Math.floor(s/3600)+' 小時前':Math.floor(s/86400)+' 天前'}
/** The traders of this market and how each one decides (src/MarketBots.php). */
const TRADERS={player:['玩家','你和其他人'],noise:['散戶','想到就買賣，每次一點點'],momentum:['追漲派','漲就追，跌就跑'],value:['撿便宜派','太便宜才買，太貴就賣'],panic:['膽小派','一有壞消息就先賣'],market_maker:['造市商','隨時收、隨時賣，大家才買得到']};
const isMe=name=>!!state.user&&state.user.name===name;
/** A row of choices with a pill that slides to the chosen one. `attr` names the data attribute of its buttons. */
const segments=(attr,now,list)=>`<div class="seg" role="group" data-css="--n:${list.length};--at:${list.findIndex(([k])=>k===now)}">${list.map(([k,label])=>`<button type="button" data-${attr}="${k}" aria-pressed="${k===now}">${label}</button>`).join('')}</div>`;

function activityHTML(rows,withCompany){return rows.length?`<ul class="feed">${rows.map(a=>{const buy=['buy','cover'].includes(a.side);return `<li data-key="a${a.id}">${face(a.name,a.avatar)}<span><b>${isMe(a.name)?'你':esc(a.name)}</b> <em class="${buy?'up':'down'}">${{buy:'買了',sell:'賣了',short:'放空',cover:'買回'}[a.side]}</em> ${withCompany?`<button type="button" class="link" data-tile="${esc(a.symbol)}">${esc(a.company)}</button>`:a.quantity.toLocaleString('zh-TW')+' 股'}</span><span class="feed-sum">$${inWan(a.amount_cents)}<small>${ago(a.at)}</small></span></li>`}).join('')}</ul>`:'<p class="empty">還沒有人買賣，你可以當第一個。</p>'}
/** The player's own row is as fresh as the bar below it; the others are a few seconds old. */
function holdersHTML(h){const own=holding(current()),made=v=>Math.abs(v)<.05?'不賺不賠':`${v>0?'賺':'賠'} ${Math.abs(v).toFixed(1)}%`,top=h.top.map(x=>isMe(x.name)&&own?{...x,quantity:own.quantity,value_cents:own.market_value_cents,return_pct:own.unrealized_cents/Math.max(1,own.cost_basis_cents)*100}:x);return top.length?`<ol class="holders">${top.map(x=>`<li data-key="h${esc(x.name)}" class="${isMe(x.name)?'me':''}"><b class="place p${x.place}">${x.place}</b>${face(x.name,x.avatar)}<span><b>${isMe(x.name)?'你':esc(x.name)}</b><small>${x.quantity.toLocaleString('zh-TW')} 股</small></span><span class="feed-sum">$${inWan(x.value_cents)}<small class="${x.return_pct>=.05?'up':x.return_pct<=-.05?'down':''}">${made(x.return_pct)}</small></span></li>`).join('')}</ol>${h.total>h.top.length?`<p class="fine">共 ${h.total} 位玩家持有</p>`:''}`:'<p class="empty">還沒有玩家持有。現在買，你就是第一大股東。</p>'}
function flowHTML(flow){const most=Math.max(1,...flow.flatMap(f=>[f.bought_cents,f.sold_cents])),width=v=>(Math.sqrt(v/most)*100).toFixed(1);
 return `<ul class="flow">${Object.keys(TRADERS).map(k=>flow.find(f=>f.kind===k)||{kind:k,bought_cents:0,sold_cents:0}).map(f=>{const net=f.bought_cents-f.sold_cents,[name,how]=TRADERS[f.kind];return `<li data-key="${f.kind}"><span><b>${name}</b><small>${how}</small></span><span class="feed-sum ${net>0?'up':net<0?'down':''}">${!f.bought_cents&&!f.sold_cents?'沒動作':net?`${net>0?'多買':'多賣'} $${inWan(Math.abs(net))}`:'買賣一樣多'}</span>${f.bought_cents||f.sold_cents?`<span class="flow-bars" aria-hidden="true"><i class="flow-sold" data-css="--w:${width(f.sold_cents)}%"></i><i class="flow-bought" data-css="--w:${width(f.bought_cents)}%"></i></span>`:''}</li>`}).join('')}</ul><p class="fine">最近 1 小時。<span class="down">左邊是賣出</span>，<span class="up">右邊是買進</span>。</p>`}
function peopleHTML(d){return `<h3>誰在買賣</h3>${segments('people',insightTab,[['holders','大股東'],['flow','買賣力道'],['activity','最近交易']])}<div class="seg-body" data-key="${insightTab}">${insightTab==='holders'?holdersHTML(d.holders):insightTab==='flow'?flowHTML(d.flow):activityHTML(d.activity,false)}</div>`}
function aboutHTML(c,d){const a=d.company;if(!a)return '';const rival=state.companies.find(x=>x.symbol===c.rival_symbol);
 return `<h3>在做什麼</h3><p class="tagline">${esc(a.tagline)}</p><div class="mix" aria-hidden="true">${a.products.map((p,i)=>`<i class="m${i}" data-css="--w:${p.revenue_pct}%"></i>`).join('')}</div><ul class="mix-key">${a.products.map((p,i)=>`<li><i class="m${i}"></i>${esc(p.name)} <b>${p.revenue_pct}%</b></li>`).join('')}</ul><p class="fine">${a.founded_year} 年成立，總部在${esc(a.city)}，${a.employees.toLocaleString('zh-TW')} 位員工。${rival?`對手是 <button type="button" class="link" data-tile="${esc(rival.symbol)}">${esc(rival.name)}</button>`:''}</p>`}
function moneyHTML(c,d){const a=d.company;if(!a?.quarters.length)return '';
 const q=[...a.quarters].reverse(),k=moneyTab==='revenue'?'revenue_cents':'net_income_cents',now=a.quarters[0],most=Math.max(...q.map(x=>Math.abs(x[k]))),loss=now.net_income_4q_cents<0,pe=loss?null:c.price_cents/a.eps_4q_cents,div=a.dividends[0]?.per_share_cents||0,day=d.day||{},extreme=(f,v)=>v?price2(f(v,c.price_cents)):'—';
 const facts=[['市值',inYi(c.market_cap_cents)],['拉漲停約需',c.limit_capital_cents?'$'+inWan(c.limit_capital_cents):'—'],['本益比',pe?pe.toFixed(1)+' 倍':'虧損中'],['一股一年賺',(a.eps_4q_cents/100).toFixed(2)+' 元'],['一股發股利',div?(div/100).toFixed(2)+' 元':'沒有發'],['今天最高',extreme(Math.max,day.high_cents)],['今天最低',extreme(Math.min,day.low_cents)],['昨天收盤',price2(c.reference_cents)],['今天成交',day.volume===undefined?'—':day.volume.toLocaleString('zh-TW')+' 股']];
 const lines=[['營收','revenue_cents'],['毛利','gross_profit_cents'],['營業利益','operating_income_cents'],['淨利','net_income_cents'],['資產','assets_cents'],['負債','liabilities_cents'],['淨值','equity_cents'],['現金','cash_cents'],['營業現金流','operating_cash_flow_cents']].filter(([,f])=>now[f]!==null);
 return `<h3>賺不賺錢</h3><p class="tagline">一年賣 ${inYi(now.revenue_4q_cents)}，${loss?'賠':'賺'} ${inYi(Math.abs(now.net_income_4q_cents))}。${now.revenue_yoy_pct===null?'':`最近一季的生意比去年${now.revenue_yoy_pct>=0?'多':'少'} ${Math.abs(now.revenue_yoy_pct).toFixed(0)}%。`}</p>${segments('money',moneyTab,[['revenue','營收'],['profit','獲利']])}
 <div class="quarters">${q.map((x,i)=>`<div class="${x[k]<0?'loss':''} ${i===q.length-1?'now':''}"><b>${inYi(x[k])}</b><i data-css="--h:${Math.max(.03,Math.abs(x[k])/most).toFixed(3)}"></i><small>${x.label.slice(2)}</small></div>`).join('')}</div>
 <dl class="facts">${facts.map(([n,v])=>`<div><dt>${n}</dt><dd>${v}</dd></div>`).join('')}</dl>${pe?`<p class="fine">本益比 ${pe.toFixed(1)} 倍：照現在賺錢的速度，${Math.round(pe)} 年能賺回股價。數字越小，股票越便宜。</p>`:''}<details class="statements"><summary>財務報表</summary><div class="table-wrap"><table><thead><tr><th scope="col"></th>${a.quarters.map(x=>`<th scope="col">${x.label}</th>`).join('')}</tr></thead><tbody>${lines.map(([n,f])=>`<tr><th scope="row">${n}</th>${a.quarters.map(x=>`<td>${inYi(x[f])}</td>`).join('')}</tr>`).join('')}</tbody></table></div></details>`}
function renderInsight(){
 if(!state)return;const symbol=indexView?state.market_index?.symbol:selected,d=insights[symbol],st=insightState[symbol],c=current();
 if(indexView){for(const id of ['#company-about','#company-people','#company-money'])$(id).hidden=true;$('#home-feed').hidden=!simpleMode||!d;if(d&&simpleMode)morph($('#home-feed'),`<h3>大家剛剛買了什麼</h3>${activityHTML(d.activity.slice(0,6),true)}`);return}
 $('#home-feed').hidden=true;
 if(!d){$('#company-people').hidden=true;$('#company-money').hidden=true;$('#company-about').hidden=!st;
  if(st==='loading')morph($('#company-about'),'<div class="skeleton" aria-busy="true" aria-label="載入公司資料中"><i></i><i></i></div>');
  else if(st==='error')morph($('#company-about'),`<p class="empty">暫時無法載入公司資料。<button type="button" class="link" data-retry-insight="${esc(symbol)}">點此重試</button></p>`);
  return}
 for(const id of ['#company-about','#company-people','#company-money'])$(id).hidden=false;
 if(!c)return;
 morph($('#company-about'),aboutHTML(c,d));morph($('#company-people'),peopleHTML(d));morph($('#company-money'),moneyHTML(c,d));historyChart?.setRecord?.(d.record);
}
document.addEventListener('click',e=>{const retry=e.target.closest('[data-retry-insight]');if(retry){loadInsight(retry.dataset.retryInsight,true);return}const people=e.target.closest('[data-people]'),shown=e.target.closest('[data-money]');if(people)insightTab=people.dataset.people;else if(shown)moneyTab=shown.dataset.money;else return;renderInsight()});
