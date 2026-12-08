(() => {
 'use strict';
 // 市場分析: OLAP reports over the star schema (and, later, data mining). Public, read-only, aggregates only.
 const byId=id=>document.getElementById(id),root=byId('analytics');if(!root)return;
 const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const num=v=>Number(v||0).toLocaleString('zh-TW');
 const wan=c=>{const y=(c||0)/100;return Math.abs(y)>=1e8?(y/1e8).toLocaleString('zh-TW',{maximumFractionDigits:2})+' 億':Math.abs(y)>=1e4?(y/1e4).toLocaleString('zh-TW',{maximumFractionDigits:1})+' 萬':y.toLocaleString('zh-TW',{maximumFractionDigits:0})};
 const signed=c=>`<span class="${c>0?'up':c<0?'down':'flat'}">${c>0?'+':''}${wan(c)}</span>`;
 const traders={player:'玩家',agent:'Agent',bot:'機器人'};
 let loadedAt=0,olap=null,cube=null,expanded=new Set();
 async function get(params){
  const r=await fetch('game-api.php?'+new URLSearchParams({resource:'analytics',...params}),{cache:'no-store',signal:AbortSignal.timeout(12000)}),d=await r.json();
  if(!r.ok)throw new Error(d.error||'無法讀取分析資料');return d;
 }
 function sqlBox(d){
  return `<details class="sql-box"><summary>顯示 SQL（${d.generated_at?'計算':'查詢'} ${d.query_ms} ms）</summary><pre><code>${esc(d.sql)}</code></pre>${d.params?.length?`<p class="muted">參數：${esc(d.params.join('、'))}</p>`:''}</details>`;
 }
 function filters(){
  const f={report:byId('olap-report').value},range=byId('olap-range').value,trader=byId('olap-trader').value;
  if(range!=='all'&&olap?.available?.to){const end=new Date(olap.available.to+'T00:00:00Z'),start=new Date(end);start.setUTCDate(start.getUTCDate()-(range==='7d'?6:0));f.from=start.toISOString().slice(0,10);f.to=olap.available.to;}
  if(trader)f.trader=trader;return f;
 }
 // Builds the drill-down tree from ROLLUP rows: GROUPING() flags mark subtotal (1 on the inner levels) and total rows.
 function tree(d){
  const depth=d.report==='date'?3:2,keys=d.report==='date'?['month_key','week_start','date_key']:['sector','symbol'];
  const label=(row,level)=>d.report==='date'?(level===0?row.month_key:level===1?`${row.week_start} 起的一週`:row.date_key):(level===0?row.sector:`${row.symbol} ${row.name??''}`);
  const nodes=[];let total=null;
  for(const row of d.rows){
   const level=[1,2,3].map(i=>row['g'+i]??1).findIndex(g=>g===1);const lv=level===-1?depth:level;
   if(lv===0){total=row;continue;}
   nodes.push({row,level:lv-1,leaf:lv===depth,path:keys.slice(0,lv).map(k=>row[k]).join('|'),parent:keys.slice(0,lv-1).map(k=>row[k]).join('|'),label:label(row,lv-1)});
  }
  // MySQL emits a group's subtotal after its members; show the subtotal first (drill down from it).
  const ordered=[],byParent=new Map();for(const n of nodes){if(!byParent.has(n.parent))byParent.set(n.parent,[]);byParent.get(n.parent).push(n);}
  const walk=parent=>{const kids=(byParent.get(parent)||[]).sort((a,b)=>d.report==='date'?String(a.path).localeCompare(String(b.path)):b.row.turnover_cents-a.row.turnover_cents);for(const k of kids){ordered.push(k);if(!k.leaf)walk(k.path);}};
  walk('');return {ordered,total};
 }
 function renderOlap(){
  const box=byId('olap-table');if(!olap){box.innerHTML='<p class="empty">載入中…</p>';return;}
  const {ordered,total}=tree(olap);
  if(!total){box.innerHTML='<p class="empty">這段期間沒有成交。</p>'+sqlBox(olap);return;}
  const visible=n=>{let p=n.parent;while(p){if(!expanded.has(p))return false;p=p.split('|').slice(0,-1).join('|');}return true;};
  const share=c=>total.turnover_cents?c*100/total.turnover_cents:0;
  const rows=ordered.filter(visible).map(n=>{const open=expanded.has(n.path),s=share(n.row.turnover_cents);
   const name=n.leaf?esc(n.label):`<button type="button" class="drill" data-path="${esc(n.path)}" aria-expanded="${open}">${open?'▾':'▸'} ${esc(n.label)}</button> <small>小計</small>`;
   return `<tr class="lv${n.level}${n.leaf?'':' subtotal'}"><td class="indent${n.level}">${name}</td><td>${wan(n.row.turnover_cents)}</td><td>${num(n.row.quantity)}</td><td>${num(n.row.fills)}</td><td><span class="share"><i data-w="${s.toFixed(1)}"></i></span>${s.toFixed(1)}%</td></tr>`;}).join('');
  const who=olap.trader?`（買方：${traders[olap.trader]}）`:'';
  box.innerHTML=`<p class="muted">${esc(olap.from)} ～ ${esc(olap.to)}${who}。點小計那一列可以往下展開（drill-down），再點一次收起來（roll-up）。</p><div class="table-wrap"><table class="olap"><thead><tr><th scope="col">${olap.report==='date'?'月 → 週 → 日':'產業 → 公司'}</th><th scope="col">成交值（元）</th><th scope="col">成交股數</th><th scope="col">成交筆數</th><th scope="col">占比</th></tr></thead><tbody>${rows}<tr class="grand"><td>全部合計</td><td>${wan(total.turnover_cents)}</td><td>${num(total.quantity)}</td><td>${num(total.fills)}</td><td>100%</td></tr></tbody></table></div>${sqlBox(olap)}`;
  // Inline style attributes are blocked by the CSP; set bar widths through the CSSOM instead.
  box.querySelectorAll('.share i').forEach(i=>{i.style.width=i.dataset.w+'%';});
 }
 function renderCube(){
  const box=byId('cube-table');if(!cube){box.innerHTML='<p class="empty">載入中…</p>';return;}
  const types=Object.keys(traders),sectors=[...new Set(cube.rows.filter(r=>!r.g1).map(r=>r.sector))].sort();
  const cell=(s,t)=>cube.rows.find(r=>(s===null?r.g1===1:r.g1===0&&r.sector===s)&&(t===null?r.g2===1:r.g2===0&&r.trader_type===t));
  const show=r=>r?`${signed(r.buy_cents-r.sell_cents)}<small>買 ${wan(r.buy_cents)}／賣 ${wan(r.sell_cents)}</small>`:'<span class="flat">—</span>';
  if(!sectors.length){box.innerHTML='<p class="empty">還沒有成交。</p>'+sqlBox(cube);return;}
  box.innerHTML=`<div class="table-wrap"><table class="cube"><thead><tr><th scope="col">產業 ＼ 交易者</th>${types.map(t=>`<th scope="col">${traders[t]}</th>`).join('')}<th scope="col">合計</th></tr></thead><tbody>${sectors.map(s=>`<tr><th scope="row">${esc(s)}</th>${types.map(t=>`<td>${show(cell(s,t))}</td>`).join('')}<td class="total">${show(cell(s,null))}</td></tr>`).join('')}<tr class="grand"><th scope="row">合計</th>${types.map(t=>`<td>${show(cell(null,t))}</td>`).join('')}<td class="total">${show(cell(null,null))}</td></tr></tbody></table></div><p class="muted">格子裡的大字是淨買超（買進值 − 賣出值）。每筆成交都同時算一次買和一次賣，所以「合計」欄的淨額一定是 0，重點是看哪一類交易者在買、哪一類在賣。</p>${sqlBox(cube)}`;
 }
 async function loadOlap(){try{olap=await get(filters());renderOlap();}catch(e){byId('olap-table').innerHTML=`<p class="error">${esc(e.message)}</p>`;}}
 async function loadCube(){try{const f=filters();delete f.trader;cube=await get({...f,report:'cube'});renderCube();}catch(e){byId('cube-table').innerHTML=`<p class="error">${esc(e.message)}</p>`;}}
 // ---- Data mining ----
 const at=t=>new Date(t).toLocaleString('zh-TW',{timeZone:'Asia/Taipei',hour12:false,month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit'});
 const fix=(v,d=2)=>v===null||v===undefined?'—':Number(v).toFixed(d);
 const svg=(w,h,body,label)=>`<svg class="mining-chart" viewBox="0 0 ${w} ${h}" role="img" aria-label="${esc(label)}">${body}</svg>`;
 const typeTag=t=>`<span class="tag tag-${esc(t)}">${traders[t]||esc(t)}</span>`;
 const mining={
  regression(d){
   const f=d.fits,W=560,H=300,P=40,xs=d.points.map(p=>p[0]),ys=d.points.map(p=>p[1]);
   if(!d.n)return '<p class="empty">近 3 天沒有足夠的新聞與報價。</p>';
   const xm=Math.max(10,...xs.map(Math.abs)),ym=Math.max(10,...ys.map(Math.abs).sort((a,b)=>a-b).slice(0,Math.ceil(ys.length*.98)));
   const X=x=>P+(x+xm)/(2*xm)*(W-2*P),Y=y=>H-P-(Math.max(-ym,Math.min(ym,y))+ym)/(2*ym)*(H-2*P);
   const dots=d.points.map(([x,y])=>`<circle cx="${X(x).toFixed(1)}" cy="${Y(y).toFixed(1)}" r="2.4" class="dot"/>`).join('');
   const line=f['5'].slope===null?'':`<line x1="${X(-xm)}" y1="${Y(f['5'].intercept-f['5'].slope*xm)}" x2="${X(xm)}" y2="${Y(f['5'].intercept+f['5'].slope*xm)}" class="fit"/>`;
   const axes=`<line x1="${P}" y1="${Y(0)}" x2="${W-P}" y2="${Y(0)}" class="axis"/><line x1="${X(0)}" y1="${P/2}" x2="${X(0)}" y2="${H-P}" class="axis"/><text x="${W-P}" y="${H-8}" text-anchor="end" class="lbl">新聞影響力 impact_bps →</text><text x="${P}" y="14" class="lbl">5 分鐘後實際漲跌（bps）</text>`;
   const rows=['1','5','30'].map(h=>`<tr><td>${h} 分鐘</td><td>${fix(f[h].slope,3)}</td><td>${fix(f[h].intercept,1)}</td><td>${fix(f[h].r2,3)}</td></tr>`).join('');
   return svg(W,H,axes+dots+line,'新聞影響力與 5 分鐘後漲跌的散布圖與迴歸線')+`<div class="table-wrap"><table class="mining-table"><thead><tr><th scope="col">新聞後</th><th scope="col">斜率 b</th><th scope="col">截距 a</th><th scope="col">R²</th></tr></thead><tbody>${rows}</tbody></table></div><p class="muted">最小平方法 y = a + b·x，n = ${num(d.n)} 筆（近 3 天每則新聞 × 受影響的股票）。時間越久，斜率越小、R² 越低：新聞一開始的過度反應會慢慢退掉，只留下一部分，其他被雜訊和後來的新聞蓋過。</p>`;
  },
  anomalies(d){
   if(!d.rows.length)return '<p class="empty">近 24 小時沒有 |z| ≥ 4 的波動。</p>';
   const flow=t=>Object.entries(t).sort((a,b)=>b[1]-a[1]).map(([k,v])=>`${traders[k]||k} ${num(v)} 股`).join('、')||'—';
   return `<div class="table-wrap"><table class="mining-table"><thead><tr><th scope="col">時間</th><th scope="col">股票</th><th scope="col">1 分鐘漲跌</th><th scope="col">z 分數</th><th scope="col">當時的新聞</th><th scope="col">主動成交</th></tr></thead><tbody>${d.rows.map(r=>`<tr><td>${at(r.at)}</td><td>${esc(r.symbol)}</td><td>${signedBps(r.ret_bps)}</td><td>${fix(r.z,1)}</td><td class="wrap">${r.news?esc(r.news.title)+` <small>(${r.news.impact_bps>0?'+':''}${r.news.impact_bps} bps)</small>`:'<strong>無消息</strong>'}</td><td class="wrap">${flow(r.takers)}</td></tr>`).join('')}</tbody></table></div><p class="muted">z = (報酬 − 這檔股票的平均) ÷ 標準差，|z| ≥ 4 就算異常。有新聞對得上的是消息造成的；沒有新聞、主動成交又集中在某一類交易者，可能是大單或恐慌賣壓。</p>`;
  },
  company_clusters(d){
   const s=d.symbols,n=s.length;if(n<2)return '<p class="empty">資料還不夠。</p>';
   const C=34,L=56,T=30,color=v=>v>=0?`rgba(209,48,61,${Math.min(1,v).toFixed(2)})`:`rgba(13,130,80,${Math.min(1,-v).toFixed(2)})`;
   let cells='';s.forEach((a,i)=>{cells+=`<text x="${L-6}" y="${T+i*C+C/2+4}" text-anchor="end" class="lbl">${esc(a)}</text><text x="${L+i*C+C/2}" y="${T-8}" text-anchor="middle" class="lbl">${esc(a)}</text>`;s.forEach((b,j)=>{const v=d.correlation[a][b];cells+=`<rect x="${L+j*C}" y="${T+i*C}" width="${C-2}" height="${C-2}" fill="${color(v)}" class="cell"><title>${esc(a)}–${esc(b)}：${v}</title></rect><text x="${L+j*C+C/2-1}" y="${T+i*C+C/2+3}" text-anchor="middle" class="val">${(Math.round(v*10)/10||0).toFixed(1)}</text>`;});});
   const groups=d.clusters.map((c,i)=>`<li><strong>群 ${i+1}</strong>：${c.map(x=>`${esc(x)} <small>${esc(d.sectors[x])}</small>`).join('、')}</li>`).join('');
   return svg(L+n*C+4,T+n*C+4,cells,'公司小時報酬相關係數熱圖')+`<ol class="cluster-list">${groups}</ol><p class="muted">近 3 天 ${d.hours} 個小時的報酬相關係數（紅色是正相關、綠色是負相關），用平均連結法（average linkage）由下往上合併成 ${d.clusters.length} 群，與真實產業比對的純度 ${fix(d.purity*100,0)}%。全市場的新聞會讓所有股票一起動，競爭對手的新聞會造成負相關，所以分群不會剛好等於產業。</p>`;
  },
  trader_clusters(d){
   if(!d.k)return `<p class="empty">需要至少 ${d.minimum} 位近 24 小時有下單的交易者（目前 ${d.rows.length} 位）。示範時大家一起交易，結果就會出來。</p>`;
   const fs=Object.entries(d.features),pct=k=>/share/.test(k);
   const show=(k,v)=>pct(k)?fix(v*100,0)+'%':k==='orders'||k==='avg_qty'?num(Math.round(v*10)/10):fix(v,1);
   const prof=d.centroids.map(c=>`<tr><th scope="row">群 ${c.cluster+1}（${c.size} 位：${Object.entries(c.types).map(([t,n])=>`${traders[t]} ${n}`).join('、')}）</th>${fs.map(([k])=>`<td>${show(k,c[k])}</td>`).join('')}</tr>`).join('');
   const members=d.rows.slice().sort((a,b)=>a.cluster-b.cluster).map(r=>`<tr><td>群 ${r.cluster+1}</td><td>${esc(r.name)}</td><td>${typeTag(r.trader_type)}</td>${fs.map(([k])=>`<td>${show(k,r[k])}</td>`).join('')}</tr>`).join('');
   return `<div class="table-wrap"><table class="mining-table"><thead><tr><th scope="col">群中心</th>${fs.map(([,l])=>`<th scope="col">${l}</th>`).join('')}</tr></thead><tbody>${prof}</tbody></table></div><details class="sql-box"><summary>每位交易者（${d.rows.length} 位）</summary><div class="table-wrap"><table class="mining-table"><thead><tr><th scope="col">群</th><th scope="col">名稱</th><th scope="col">類型</th>${fs.map(([,l])=>`<th scope="col">${l}</th>`).join('')}</tr></thead><tbody>${members}</tbody></table></div></details><p class="muted">特徵先標準化（下單次數和股數取對數），k = ${d.k}，最遠點初始化，${d.iterations} 次迭代收斂。名稱就是排行榜上公開的名字。</p>`;
  },
  basket_rules(d){
   if(d.baskets<d.minimum)return `<p class="empty">需要至少 ${d.minimum} 位買過股票的玩家或 Agent（目前 ${d.baskets} 位）。</p>`;
   if(!d.rules.length)return `<p class="empty">${d.baskets} 位玩家中，沒有任兩檔股票同時被至少 ${d.min_support} 位買過。</p>`;
   return `<div class="table-wrap"><table class="mining-table"><thead><tr><th scope="col">規則</th><th scope="col">支持度</th><th scope="col">信賴度</th><th scope="col">增益 lift</th><th scope="col">人數</th></tr></thead><tbody>${d.rules.map(r=>`<tr><td>買 ${esc(r.if)} → 也買 ${esc(r.then)}</td><td>${fix(r.support*100,0)}%</td><td>${fix(r.confidence*100,0)}%</td><td>${fix(r.lift,2)}</td><td>${r.count}</td></tr>`).join('')}</tbody></table></div><p class="muted">每位玩家／Agent 買過的股票是一個「購物籃」（共 ${d.baskets} 個），最小支持度 ${d.min_support} 人。lift &gt; 1 代表兩檔一起被買的機率，比各自獨立時高。</p>`;
  },
 };
 const signedBps=v=>`<span class="${v>0?'up':v<0?'down':'flat'}">${v>0?'+':''}${fix(v,1)} bps</span>`;
 async function loadMining(){
  await Promise.all(Object.keys(mining).map(async name=>{const box=byId('mining-'+name);if(!box)return;
   try{const r=await fetch('game-api.php?resource=mining&report='+name,{cache:'no-store',signal:AbortSignal.timeout(15000)}),d=await r.json();if(!r.ok)throw new Error(d.error||'無法讀取');box.innerHTML=mining[name](d)+sqlBox({...d,params:[]});}
   catch(e){box.innerHTML=`<p class="error">${esc(e.message)}</p>`;}}));
 }
 function load(force){if(location.hash!=='#analytics')return;if(!force&&Date.now()-loadedAt<30000)return;loadedAt=Date.now();loadOlap().then(loadCube);loadMining();}
 byId('olap-table').addEventListener('click',e=>{const b=e.target.closest('.drill');if(!b)return;const p=b.dataset.path;expanded.has(p)?expanded.delete(p):expanded.add(p);renderOlap();root.querySelector(`.drill[data-path="${CSS.escape(p)}"]`)?.focus();});
 byId('olap-report').addEventListener('change',()=>{expanded=new Set();load(true);});
 for(const id of ['olap-range','olap-trader'])byId(id).addEventListener('change',()=>load(true));
 byId('olap-expand').addEventListener('click',()=>{if(!olap)return;expanded=new Set(tree(olap).ordered.filter(n=>!n.leaf).map(n=>n.path));renderOlap();});
 byId('olap-collapse').addEventListener('click',()=>{expanded=new Set();renderOlap();});
 byId('analytics-refresh').addEventListener('click',()=>load(true));
 addEventListener('hashchange',()=>load(false));load(false);
})();
