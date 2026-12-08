'use strict';
/* 市場分析頁：用白話和直覺表格呈現大家最常買什麼、誰在買賣、哪些股票一起漲跌。 */
const WHO={player:'真人玩家',agent:'AI 助理',bot:'電腦機器人'};
const wan=c=>{const y=(c||0)/100,[unit,name]=Math.abs(y)>=1e8?[1e8,' 億']:Math.abs(y)>=1e4?[1e4,' 萬']:[1,''];return (y/unit).toLocaleString('zh-TW',{maximumFractionDigits:unit===1e8?2:unit===1?0:1})+name};
const fix=(v,d=2)=>v==null?'—':Number(v).toFixed(d), muted=text=>`<p class="muted">${text}</p>`, tint=(v,text)=>`<span class="${tone(v,'flat')}">${v>0?'+':''}${text}</span>`;
const stockLabel=sym=>{const c=state?.companies?.find(x=>x.symbol===sym);return c?`${esc(c.name)} <small>${symTag(c)}</small>`:esc(sym)};
const stockShort=sym=>{const c=state?.companies?.find(x=>x.symbol===sym);return c?esc(c.ticker||c.symbol):esc(sym)};
const sqlBox=d=>`<details class="sql-box"><summary>查看查詢細節（${d.query_ms} ms）</summary><pre><code>${esc(d.sql)}</code></pre>${d.params?.length?muted('參數：'+esc(d.params.join('、'))):''}</details>`;
let olap=null, expanded=new Set(), olapInitialized=false, analyticsAt=0;

function olapRows(d){
 const keys=d.report==='date'?['month_key','week_start','date_key']:['sector','symbol'],out=[],nodes=d.rows.map(r=>{const level=keys.filter((_,i)=>!r['g'+(i+1)]).length,path=keys.slice(0,level).map(k=>r[k]);return {...r,level,leaf:level===keys.length,path:path.join('|'),parent:path.slice(0,-1).join('|')}});
 const walk=n=>{out.push(n);if(!n.leaf)nodes.filter(x=>x.level===n.level+1&&x.parent===n.path).sort((a,b)=>d.report==='date'?a.path.localeCompare(b.path):b.turnover_cents-a.turnover_cents).forEach(walk)};
 const total=nodes.find(n=>!n.level);if(total)walk(total);return out}
function renderOlap(){
 const d=olap,[total,...rows]=olapRows(d);
 if(!olapInitialized&&d.report==='company'){rows.filter(n=>!n.leaf).forEach(n=>expanded.add(n.path));olapInitialized=true}
 const open=path=>!path||expanded.has(path)&&open(path.split('|').slice(0,-1).join('|'));
 const label=n=>n.leaf?(d.report==='date'?esc(n.date_key):`${esc(n.name)} <small>${symTag(n.symbol)}</small>`):esc(n.path.split('|').at(-1)+(n.level===2?' 起的一週':'')),name=n=>n.leaf?label(n):`<button type="button" class="drill" data-path="${esc(n.path)}" aria-expanded="${expanded.has(n.path)}">${expanded.has(n.path)?'▾':'▸'} ${label(n)}</button> <small>小計</small>`;
 const shown=total?[...rows.filter(n=>open(n.parent)),total]:[],share=n=>(n.turnover_cents*100/(total.turnover_cents||1)).toFixed(1);
 $('#olap-table').innerHTML=(total?muted(`統計期間：${esc(d.from)} ～ ${esc(d.to)}${d.trader?`（只看 ${WHO[d.trader]} 買進）`:''}。點分類小計可展開或收合。`):'')
  +table([d.report==='date'?'日期':'股票','成交金額（元）','成交股數','成交筆數','占比'],shown.map(n=>[n===total?'全部合計':name(n),wan(n.turnover_cents),count(n.quantity),count(n.fills),n===total?'100%':`<progress max="100" value="${share(n)}"></progress>${share(n)}%`]),'這段期間還沒有成交。',i=>shown[i]===total?'grand':`lv${shown[i].level} ${shown[i].leaf?'':'subtotal'}`)+sqlBox(d)}
function renderCube(d){
 const sectors=[...new Set(d.rows.filter(r=>!r.g1).map(r=>r.sector))].sort(),lines=sectors.length?[...sectors,null]:[];
 const cell=(sector,type)=>{const r=d.rows.find(r=>(sector===null?r.g1:!r.g1&&r.sector===sector)&&(type===null?r.g2:!r.g2&&r.trader_type===type));return r&&tint(r.buy_cents-r.sell_cents,wan(r.buy_cents-r.sell_cents))+`<small>買 ${wan(r.buy_cents)}／賣 ${wan(r.sell_cents)}</small>`};
 return table(['產業',...Object.values(WHO),'合計'],lines.map(s=>[s===null?'合計':esc(s),...[...Object.keys(WHO),null].map(t=>cell(s,t))]),'還沒有成交。',i=>lines[i]===null?'grand':'')
  +muted('紅字代表淨買超（買比較多），綠字代表淨賣超（賣比較多）。')}

/* ---- 市場觀察小卡 ---- */
const svg=(w,h,body,label)=>`<svg class="mining-chart" viewBox="0 0 ${w} ${h}" role="img" aria-label="${label}">${body}</svg>`, svgText=(x,y,text,kind='lbl',anchor='middle')=>`<text x="${x}" y="${y}" text-anchor="${anchor}" class="${kind}">${text}</text>`;
const svgLine=(x1,y1,x2,y2,kind)=>`<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" class="${kind}"/>`, none=text=>`<p class="empty">${text}</p>`;
const MINING={
 regression(d){
  if(!d.n)return none('近 3 天還沒有足夠的新聞與報價資料。');
  const W=560,H=300,P=40,size=i=>d.points.map(p=>Math.abs(p[i])).sort((a,b)=>a-b),ys=size(1),xm=Math.max(10,size(0).at(-1)),ym=Math.max(10,ys[Math.ceil(ys.length*.98)-1]),f=d.fits[5];
  const X=x=>(P+(x+xm)/(2*xm)*(W-2*P)).toFixed(1),Y=y=>(H-P-(Math.max(-ym,Math.min(ym,y))+ym)/(2*ym)*(H-2*P)).toFixed(1);
  return svg(W,H,svgLine(P,Y(0),W-P,Y(0),'axis')+svgLine(X(0),P/2,X(0),H-P,'axis')+svgText(W-P,H-8,'新聞好壞強度 →','lbl','end')+svgText(P,14,'5 分鐘後實際漲跌','lbl','start')
   +d.points.map(([x,y])=>`<circle cx="${X(x)}" cy="${Y(y)}" r="2.4" class="dot"/>`).join('')+(f.slope===null?'':svgLine(X(-xm),Y(f.intercept-f.slope*xm),X(xm),Y(f.intercept+f.slope*xm),'fit')),'新聞強度與 5 分鐘後漲跌散布圖')
   +table(['新聞發布後','反應力道','基準偏移','吻合度 R²'],[1,5,30].map(m=>[m+' 分鐘',fix(d.fits[m].slope,2),fix(d.fits[m].intercept,1),fix(d.fits[m].r2,2)]))
   +muted(`統計近 3 天共 ${count(d.n)} 筆新聞與股價變化：剛發新聞時反應最明顯，之後會慢慢被正常買賣蓋過。`)},
 anomalies(d){
  if(!d.rows.length)return none('近 24 小時走勢都很平穩，沒有突然暴衝或急殺。');
  const flow=t=>Object.entries(t).sort((a,b)=>b[1]-a[1]).map(([k,v])=>`${WHO[k]||k} ${count(v)} 股`).join('、')||'—';
  return table(['時間','股票','1 分鐘漲跌','當下消息','主要是誰在買賣'],d.rows.map(r=>[date(r.at),stockLabel(r.symbol),tint(r.ret_bps,fix(r.ret_bps/100,2)+'%'),r.news?esc(r.news.title):'<strong>無消息（大單或情緒波動）</strong>',flow(r.takers)]))
   +muted('挑出 1 分鐘內漲跌幅遠超平常的時刻，幫你回看當時是消息還是大單造成的。')},
 company_clusters(d){
  const s=d.symbols,C=34,L=62,T=30;if(s.length<2)return none('資料累積中，稍後就會顯示。');
  const color=v=>`rgba(${v>=0?'209,48,61':'13,130,80'},${Math.min(1,Math.abs(v)).toFixed(2)})`,cell=(a,b,i,j)=>{const v=d.correlation[a][b],x=L+j*C,y=T+i*C;return `<rect x="${x}" y="${y}" width="${C-2}" height="${C-2}" fill="${color(v)}" class="cell"><title>${stockShort(a)}–${stockShort(b)}：${v}</title></rect>`+svgText(x+C/2-1,y+C/2+3,(Math.round(v*10)/10||0).toFixed(1),'val')};
  return svg(L+s.length*C+4,T+s.length*C+4,s.map((a,i)=>svgText(L-6,T+i*C+C/2+4,stockShort(a),'lbl','end')+svgText(L+i*C+C/2,T-8,stockShort(a))+s.map((b,j)=>cell(a,b,i,j)).join('')).join(''),'各股票走勢連動熱圖')
   +`<ol class="cluster-list">${d.clusters.map((c,i)=>`<li><strong>同路第 ${i+1} 組</strong>：${c.map(x=>stockLabel(x)).join('、')}</li>`).join('')}</ol>`
   +muted('越紅代表這兩支股票越常一起漲、一起跌；越綠代表越常走反方向。')},
 trader_clusters(d){
  if(!d.k)return none(`需要至少 ${d.minimum} 位近 24 小時有下單的玩家（目前 ${d.rows.length} 位）。大家一起玩幾分鐘就會出現結果。`);
  const names=Object.values(d.features),cells=x=>Object.keys(d.features).map(k=>k.includes('share')?fix(x[k]*100,0)+'%':['orders','avg_qty'].includes(k)?count(Math.round(x[k]*10)/10):fix(x[k],1));
  return table(['風格群組',...names],d.centroids.map(c=>[`第 ${c.cluster+1} 類（${c.size} 位：${Object.entries(c.types).map(([t,n])=>`${WHO[t]} ${n}`).join('、')}）`,...cells(c)]))
   +`<details class="sql-box"><summary>看每位玩家分到哪一類（${d.rows.length} 位）</summary>${table(['分類','名稱','身分',...names],[...d.rows].sort((a,b)=>a.cluster-b.cluster).map(r=>['第 '+(r.cluster+1)+' 類',esc(r.name),`<span class="tag tag-${r.trader_type}">${WHO[r.trader_type]}</span>`,...cells(r)]))}</details>`},
 basket_rules(d){
  if(d.baskets<d.minimum)return none(`需要至少 ${d.minimum} 位買過股票的玩家（目前 ${d.baskets} 位）。`);
  return table(['常見組合','一起買比率','順便買機率','關聯度','人數'],d.rules.map(r=>[`買 ${stockLabel(r.if)} → 也買 ${stockLabel(r.then)}`,fix(r.support*100,0)+'%',fix(r.confidence*100,0)+'%',fix(r.lift,1)+'×',r.count+' 人']),`${d.baskets} 位玩家中，還沒有明顯的熱門配對組合。`)
   +muted('關聯度大於 1× 代表這兩檔特別常被同一個人一起買進。')}};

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
for(const id of ['report','range','trader'])$('#olap-'+id).onchange=()=>{if(id==='report'){expanded.clear();olapInitialized=false}loadAnalytics(true)};
