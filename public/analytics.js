'use strict';
/* 市場分析頁。上半部是資料倉儲的 OLAP 報表（ROLLUP、CUBE），下半部是資料探勘；計算都在伺服器，這裡只負責畫。 */
const WHO={player:'玩家',agent:'Agent',bot:'機器人'};
const wan=c=>{const y=(c||0)/100,[unit,name]=Math.abs(y)>=1e8?[1e8,' 億']:Math.abs(y)>=1e4?[1e4,' 萬']:[1,''];return (y/unit).toLocaleString('zh-TW',{maximumFractionDigits:unit===1e8?2:unit===1?0:1})+name};
const fix=(v,d=2)=>v==null?'—':Number(v).toFixed(d), muted=text=>`<p class="muted">${text}</p>`, tint=(v,text)=>`<span class="${tone(v,'flat')}">${v>0?'+':''}${text}</span>`;
const sqlBox=d=>`<details class="sql-box"><summary>顯示 SQL（${d.generated_at?'計算':'查詢'} ${d.query_ms} ms）</summary><pre><code>${esc(d.sql)}</code></pre>${d.params?.length?muted('參數：'+esc(d.params.join('、'))):''}</details>`;
let olap=null, expanded=new Set(), analyticsAt=0; // expanded：已展開的小計列

/** ROLLUP 的結果變成一層一層的列。g1、g2、g3 是 GROUPING()：1 代表這一欄已經被合計掉，所以 0 的個數就是第幾層。 */
function olapRows(d){
 const keys=d.report==='date'?['month_key','week_start','date_key']:['sector','symbol'],out=[],nodes=d.rows.map(r=>{const level=keys.filter((_,i)=>!r['g'+(i+1)]).length,path=keys.slice(0,level).map(k=>r[k]);return {...r,level,leaf:level===keys.length,path:path.join('|'),parent:path.slice(0,-1).join('|')}});
 const walk=n=>{out.push(n);if(!n.leaf)nodes.filter(x=>x.level===n.level+1&&x.parent===n.path).sort((a,b)=>d.report==='date'?a.path.localeCompare(b.path):b.turnover_cents-a.turnover_cents).forEach(walk)};
 const total=nodes.find(n=>!n.level);if(total)walk(total);return out}
function renderOlap(){
 const d=olap,[total,...rows]=olapRows(d),open=path=>!path||expanded.has(path)&&open(path.split('|').slice(0,-1).join('|'));
 const label=n=>esc(n.leaf?d.report==='date'?n.date_key:n.symbol+' '+n.name:n.path.split('|').at(-1)+(n.level===2?' 起的一週':'')),name=n=>n.leaf?label(n):`<button type="button" class="drill" data-path="${esc(n.path)}" aria-expanded="${expanded.has(n.path)}">${expanded.has(n.path)?'▾':'▸'} ${label(n)}</button> <small>小計</small>`;
 const shown=total?[...rows.filter(n=>open(n.parent)),total]:[],share=n=>(n.turnover_cents*100/(total.turnover_cents||1)).toFixed(1);
 $('#olap-table').innerHTML=(total?muted(`${esc(d.from)} ～ ${esc(d.to)}${d.trader?`（買方：${WHO[d.trader]}）`:''}。點小計那一列可以往下展開（drill-down），再點一次收起來（roll-up）。`):'')
  +table([d.report==='date'?'月 → 週 → 日':'產業 → 公司','成交值（元）','成交股數','成交筆數','占比'],shown.map(n=>[n===total?'全部合計':name(n),wan(n.turnover_cents),count(n.quantity),count(n.fills),n===total?'100%':`<progress max="100" value="${share(n)}"></progress>${share(n)}%`]),'這段期間沒有成交。',i=>shown[i]===total?'grand':`lv${shown[i].level} ${shown[i].leaf?'':'subtotal'}`)+sqlBox(d)}
function renderCube(d){
 const sectors=[...new Set(d.rows.filter(r=>!r.g1).map(r=>r.sector))].sort(),lines=sectors.length?[...sectors,null]:[]; // null 是合計
 const cell=(sector,type)=>{const r=d.rows.find(r=>(sector===null?r.g1:!r.g1&&r.sector===sector)&&(type===null?r.g2:!r.g2&&r.trader_type===type));return r&&tint(r.buy_cents-r.sell_cents,wan(r.buy_cents-r.sell_cents))+`<small>買 ${wan(r.buy_cents)}／賣 ${wan(r.sell_cents)}</small>`};
 return table(['產業 ＼ 交易者',...Object.values(WHO),'合計'],lines.map(s=>[s===null?'合計':esc(s),...[...Object.keys(WHO),null].map(t=>cell(s,t))]),'還沒有成交。',i=>lines[i]===null?'grand':'')
  +muted('格子裡的大字是淨買超（買進值 − 賣出值）。每筆成交都同時算一次買和一次賣，所以「合計」欄的淨額一定是 0，重點是看哪一類交易者在買、哪一類在賣。')}

/* ---- 資料探勘：每個函式把一份結果變成 HTML ---- */
const svg=(w,h,body,label)=>`<svg class="mining-chart" viewBox="0 0 ${w} ${h}" role="img" aria-label="${label}">${body}</svg>`, svgText=(x,y,text,kind='lbl',anchor='middle')=>`<text x="${x}" y="${y}" text-anchor="${anchor}" class="${kind}">${text}</text>`;
const svgLine=(x1,y1,x2,y2,kind)=>`<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" class="${kind}"/>`, none=text=>`<p class="empty">${text}</p>`;
const MINING={
 regression(d){
  if(!d.n)return none('近 3 天沒有足夠的新聞與報價。');
  const W=560,H=300,P=40,size=i=>d.points.map(p=>Math.abs(p[i])).sort((a,b)=>a-b),ys=size(1),xm=Math.max(10,size(0).at(-1)),ym=Math.max(10,ys[Math.ceil(ys.length*.98)-1]),f=d.fits[5]; // 最極端的 2% 貼在邊上，其他點才看得清楚
  const X=x=>(P+(x+xm)/(2*xm)*(W-2*P)).toFixed(1),Y=y=>(H-P-(Math.max(-ym,Math.min(ym,y))+ym)/(2*ym)*(H-2*P)).toFixed(1);
  return svg(W,H,svgLine(P,Y(0),W-P,Y(0),'axis')+svgLine(X(0),P/2,X(0),H-P,'axis')+svgText(W-P,H-8,'新聞影響力 impact_bps →','lbl','end')+svgText(P,14,'5 分鐘後實際漲跌（bps）','lbl','start')
   +d.points.map(([x,y])=>`<circle cx="${X(x)}" cy="${Y(y)}" r="2.4" class="dot"/>`).join('')+(f.slope===null?'':svgLine(X(-xm),Y(f.intercept-f.slope*xm),X(xm),Y(f.intercept+f.slope*xm),'fit')),'新聞影響力與 5 分鐘後漲跌的散布圖與迴歸線')
   +table(['新聞後','斜率 b','截距 a','R²'],[1,5,30].map(m=>[m+' 分鐘',fix(d.fits[m].slope,3),fix(d.fits[m].intercept,1),fix(d.fits[m].r2,3)]))
   +muted(`最小平方法 y = a + b·x，n = ${count(d.n)} 筆（近 3 天每則新聞 × 受影響的股票）。時間越久，斜率越小、R² 越低：新聞一開始的過度反應會慢慢退掉，只留下一部分，其他被雜訊和後來的新聞蓋過。`)},
 anomalies(d){
  if(!d.rows.length)return none('近 24 小時沒有 |z| ≥ 4 的波動。');
  const flow=t=>Object.entries(t).sort((a,b)=>b[1]-a[1]).map(([k,v])=>`${WHO[k]||k} ${count(v)} 股`).join('、')||'—';
  return table(['時間','股票','1 分鐘漲跌','z 分數','當時的新聞','主動成交'],d.rows.map(r=>[date(r.at),esc(r.symbol),tint(r.ret_bps,fix(r.ret_bps,1)+' bps'),fix(r.z,1),r.news?`${esc(r.news.title)} <small>(${r.news.impact_bps>0?'+':''}${r.news.impact_bps} bps)</small>`:'<strong>無消息</strong>',flow(r.takers)]))
   +muted('z = (報酬 − 這檔股票的平均) ÷ 標準差，|z| ≥ 4 就算異常。有新聞對得上的是消息造成的；沒有新聞、主動成交又集中在某一類交易者，可能是大單或恐慌賣壓。')},
 company_clusters(d){
  const s=d.symbols,C=34,L=56,T=30;if(s.length<2)return none('資料還不夠。');
  const color=v=>`rgba(${v>=0?'209,48,61':'13,130,80'},${Math.min(1,Math.abs(v)).toFixed(2)})`,cell=(a,b,i,j)=>{const v=d.correlation[a][b],x=L+j*C,y=T+i*C;return `<rect x="${x}" y="${y}" width="${C-2}" height="${C-2}" fill="${color(v)}" class="cell"><title>${a}–${b}：${v}</title></rect>`+svgText(x+C/2-1,y+C/2+3,(Math.round(v*10)/10||0).toFixed(1),'val')};
  return svg(L+s.length*C+4,T+s.length*C+4,s.map((a,i)=>svgText(L-6,T+i*C+C/2+4,a,'lbl','end')+svgText(L+i*C+C/2,T-8,a)+s.map((b,j)=>cell(a,b,i,j)).join('')).join(''),'公司小時報酬相關係數熱圖')
   +`<ol class="cluster-list">${d.clusters.map((c,i)=>`<li><strong>群 ${i+1}</strong>：${c.map(x=>`${esc(x)} <small>${esc(d.sectors[x])}</small>`).join('、')}</li>`).join('')}</ol>`
   +muted(`近 3 天 ${d.hours} 個小時的報酬相關係數（紅色是正相關、綠色是負相關），用平均連結法（average linkage）由下往上合併成 ${d.clusters.length} 群，與真實產業比對的純度 ${fix(d.purity*100,0)}%。全市場的新聞會讓所有股票一起動，競爭對手的新聞會造成負相關，所以分群不會剛好等於產業。`)},
 trader_clusters(d){
  if(!d.k)return none(`需要至少 ${d.minimum} 位近 24 小時有下單的交易者（目前 ${d.rows.length} 位）。示範時大家一起交易，結果就會出來。`);
  const names=Object.values(d.features),cells=x=>Object.keys(d.features).map(k=>k.includes('share')?fix(x[k]*100,0)+'%':['orders','avg_qty'].includes(k)?count(Math.round(x[k]*10)/10):fix(x[k],1));
  return table(['群中心',...names],d.centroids.map(c=>[`群 ${c.cluster+1}（${c.size} 位：${Object.entries(c.types).map(([t,n])=>`${WHO[t]} ${n}`).join('、')}）`,...cells(c)]))
   +`<details class="sql-box"><summary>每位交易者（${d.rows.length} 位）</summary>${table(['群','名稱','類型',...names],[...d.rows].sort((a,b)=>a.cluster-b.cluster).map(r=>['群 '+(r.cluster+1),esc(r.name),`<span class="tag tag-${r.trader_type}">${WHO[r.trader_type]}</span>`,...cells(r)]))}</details>`
   +muted(`特徵先標準化（下單次數和股數取對數），k = ${d.k}，最遠點初始化，${d.iterations} 次迭代收斂。名稱就是排行榜上公開的名字。`)},
 basket_rules(d){
  if(d.baskets<d.minimum)return none(`需要至少 ${d.minimum} 位買過股票的玩家或 Agent（目前 ${d.baskets} 位）。`);
  return table(['規則','支持度','信賴度','增益 lift','人數'],d.rules.map(r=>[`買 ${esc(r.if)} → 也買 ${esc(r.then)}`,fix(r.support*100,0)+'%',fix(r.confidence*100,0)+'%',fix(r.lift),r.count]),`${d.baskets} 位玩家中，沒有任兩檔股票同時被至少 ${d.min_support} 位買過。`)
   +muted(`每位玩家／Agent 買過的股票是一個「購物籃」（共 ${d.baskets} 個），最小支持度 ${d.min_support} 人。lift &gt; 1 代表兩檔一起被買的機率，比各自獨立時高。`)}};

/** 讀一份報表，畫進 box；失敗就在那一格顯示原因，不影響其他格。 */
async function report(box,query,show){try{const d=await server(query);show(d)}catch(e){$(box).innerHTML=`<p class="error">${esc(e.message)}</p>`}}
async function loadAnalytics(force=false){
 if(!force&&Date.now()-analyticsAt<30000)return;analyticsAt=Date.now();
 const range=$('#olap-range').value,trader=$('#olap-trader').value,to=olap?.available?.to,days={'7d':6,'1d':0}[range],period=to&&range!=='all'?{from:new Date(Date.parse(to)-days*864e5).toISOString().slice(0,10),to}:{};
 for(const [name,html] of Object.entries(MINING))report('#mining-'+name,{resource:'mining',report:name},d=>$('#mining-'+name).innerHTML=html(d)+sqlBox(d));
 await report('#olap-table',{resource:'analytics',report:$('#olap-report').value,...period,...trader&&{trader}},d=>{olap=d;renderOlap()});
 report('#cube-table',{resource:'analytics',report:'cube',...period},d=>$('#cube-table').innerHTML=renderCube(d)+sqlBox(d))}
on('.drill',b=>{const p=b.dataset.path;if(!expanded.delete(p))expanded.add(p);renderOlap();$(`.drill[data-path="${CSS.escape(p)}"]`)?.focus()});
on('#olap-expand',()=>{if(olap){expanded=new Set(olapRows(olap).map(n=>n.path));renderOlap()}});
on('#olap-collapse',()=>{if(olap){expanded.clear();renderOlap()}});
on('#analytics-refresh',()=>loadAnalytics(true));
for(const id of ['report','range','trader'])$('#olap-'+id).onchange=()=>{if(id==='report')expanded.clear();loadAnalytics(true)};
