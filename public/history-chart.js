'use strict';
/* 進階模式的 K 線圖，用 TradingView 的 Lightweight Charts 畫（vendor/ 裡，免費，要保留商標）。
   也負責載入歷史股價；簡單模式的折線圖（simple-chart.js）繼承這個類別，只換掉畫法。 */
const TAIPEI=28800; // 圖表套件用 UTC，所以先加 8 小時，軸上就是台北時間
const toChart=iso=>Math.floor(Date.parse(iso)/1000)+TAIPEI;
const chartTime=(t,o={month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit'})=>new Intl.DateTimeFormat('zh-TW',{timeZone:'UTC',hour12:false,...o}).format(t*1000);
const css=(el,name)=>getComputedStyle(el).getPropertyValue(name).trim();
const sideMark={buy:'買',sell:'賣',short:'空',cover:'回'};

class MarketHistoryChart{
 static KEY='market-history-preferences-v3';
 static RANGES={'15m':[30,30,'15 分'],'1h':[60,60,'1 小時'],'4h':[300,48,'4 小時'],'1d':[900,96,'1 日'],'1w':[3600,168,'1 週'],'1mo':[86400,30,'1 月']}; // [一根幾秒, 幾根, 名稱]
 static PREFS={preset:'1d',type:'auto',ma:false,volume:true,trades:true};
 constructor(el,{symbol,name}){
  Object.assign(this,{el,symbol,name,version:0,live:true,bars:[],events:[],lines:{},trades:[],orders:[],pref:{...this.constructor.PREFS}});
  try{for(const [k,v] of Object.entries(JSON.parse(localStorage.getItem(this.constructor.KEY)||'{}')))if(typeof v===typeof this.pref[k])this.pref[k]=v}catch{}
  if(!this.ranges[this.pref.preset])this.pref.preset='1d';
  this.build();this.fetchHistory()}
 get ranges(){return this.constructor.RANGES}
 seconds(){return this.ranges[this.pref.preset][0]}
 count(){return this.ranges[this.pref.preset][1]}
 save(){try{localStorage.setItem(this.constructor.KEY,JSON.stringify(this.pref))}catch{}}
 find(s){return this.el.querySelector(s)}

 /* ---- 載入資料 ---- */
 now(){return typeof state!=='undefined'&&state?marketMs():Date.now()}
 request(from,to,signal){return server({resource:'history',symbol:this.symbol,interval:this.seconds(),from:new Date(from).toISOString(),to:new Date(to).toISOString()},{signal,credentials:'omit'})}
 toBars(points){return points.map(p=>({time:toChart(p.at),open:p.open_cents/100,high:p.high_cents/100,low:p.low_cents/100,close:p.close_cents/100,volume:p.volume||0}))}
 /** quiet：有新報價時只補最後幾根，不重新載入整張圖。 */
 async fetchHistory(quiet=false){
  this.controller?.abort();const controller=this.controller=new AbortController(),version=++this.version,timer=setTimeout(()=>controller.abort(),12000);
  this.sync();this.el.setAttribute('aria-busy','true');if(!quiet){this.status.textContent='載入歷史報價…';this.userMoved=false}
  try{
   const sec=this.seconds(),want=this.count()+20,end=this.now(),start=(Math.floor((end/1000+TAIPEI)/sec)*sec-TAIPEI-want*sec)*1000; // 多抓 20 根，均線才會從最左邊開始
   const last=quiet&&this.interval===sec&&this.bars.length?(this.bars.at(-1).time-TAIPEI)*1000:0,append=last>=start,d=await this.request(append?last:start,end,controller.signal);
   let bars=this.toBars(d.points),events=d.events||[];
   if(!append&&bars.length<want){const old=await this.older(start,want-bars.length,d.available,controller.signal);bars=[...old.bars,...bars];events=[...events,...old.events]} // 中間市場停過，就往前多抓
   if(version!==this.version)return; // 已經換了股票或範圍
   if(append){const from=bars[0]?.time??Infinity;bars=[...this.bars.filter(b=>b.time<from),...bars];events=[...events,...this.events.filter(e=>Date.parse(e.at)<last)]}else bars=bars.slice(-want);
   Object.assign(this,{bars,events,interval:sec,available:d.available});
   this.status.textContent=bars.length?'':'目前沒有報價。';if(this.drawn!==this.type())this.rebuildSeries();this.render(!quiet)
  }catch(e){if(version===this.version&&!(e.aborted&&quiet))this.status.innerHTML=`無法載入歷史報價：${esc(e.message)} <button type="button" data-action="retry">重試</button>`}
  finally{clearTimeout(timer);if(version===this.version){this.controller=null;this.el.removeAttribute('aria-busy')}}}
 /** 在 to 之前至少 need 根，一頁一頁往前抓。 */
 async older(to,need,available,signal){
  const start=Date.parse(available?.from),size=1190*this.seconds()*1000,out={bars:[],events:[]};
  for(let page=0;page<6&&out.bars.length<need&&to>start;page++){const d=await this.request(to-size,to-1000,signal);out.bars.unshift(...this.toBars(d.points));out.events.push(...d.events||[]);to-=size}
  return out}
 /** 拖到最左邊，就接上更早的資料。 */
 async loadOlder(){
  if(this.loadingOlder||!this.bars.length)return;this.loadingOlder=true;const version=this.version;
  try{
   const {bars,events}=await this.older((this.bars[0].time-TAIPEI)*1000,1,this.available,AbortSignal.timeout(12000));if(version!==this.version||!bars.length)return;
   const scale=this.chart.timeScale(),r=scale.getVisibleLogicalRange();this.bars=[...bars,...this.bars];this.events.push(...events);this.live=false;this.sync();this.render(false);
   scale.setVisibleLogicalRange({from:r.from+bars.length,to:r.to+bars.length})
  }catch{}finally{this.loadingOlder=false}}

 /* ---- 網站每秒告訴圖表最新狀態 ---- */
 setSymbol(symbol,name){
  if(symbol===this.symbol)return;Object.assign(this,{symbol,name,record:null,bars:[],events:[],hover:null,live:true});
  this.watermark.applyOptions({lines:this.mark()});this.fetchHistory()}
 updateQuote(quote,batch,cost=null){Object.assign(this,{quote,cost});this.drawPriceLines();if(batch&&batch!==this.batch){this.batch=batch;if(this.live&&!this.controller)this.fetchHistory(true)}}
 change(key,value,draw){if(JSON.stringify(value)!==JSON.stringify(this[key]??null)){this[key]=value;draw()}}
 setRecord(record){this.change('record',record??null,()=>this.drawPriceLines())}
 setTrades(list){this.change('trades',list.filter(t=>t.symbol===this.symbol),()=>this.render(false))}
 setOrders(list){this.change('orders',list.filter(o=>o.symbol===this.symbol&&o.order_type==='limit'&&o.status==='pending'),()=>{
  this.drawPriceLines();const box=this.find('.mh-orders');box.hidden=!this.orders.length;
  box.innerHTML=this.orders.map(o=>`<span class="mh-order ${buying(o.side)?'up':'down'}">限價${sideName[o.side]} ${o.quantity-(o.filled_quantity||0)} 股 @ ${price2(o.limit_price_cents)}<button type="button" data-cancel-order="${o.id}" aria-label="撤銷委託 #${o.id}">撤單</button></span>`).join('')})}

 /* ---- 畫圖 ---- */
 mark(){return [{text:typeof state==='undefined'?this.symbol:state?.companies.find(c=>c.symbol===this.symbol)?.ticker||this.symbol,fontSize:48,color:'rgba(128,128,128,.12)'}]}
 build(){
  const {el,pref}=this,L=LightweightCharts;el.classList.add('mh-chart');
  el.innerHTML=`<div class="mh-toolbar"><div class="mh-presets" role="group" aria-label="時間範圍">${Object.entries(this.ranges).map(([k,v])=>`<button type="button" data-range="${k}">${v[2]}</button>`).join('')}</div><button type="button" class="mh-live" data-action="live" hidden>回到即時</button>
   <details class="mh-settings"><summary>設定</summary><div class="mh-tools"><label>圖形<select data-pref="type" aria-label="圖形"><option value="auto">自動</option><option value="candles">K 線</option><option value="line">折線</option><option value="area">面積</option></select></label>${[['ma','均線 MA5／MA20'],['volume','成交量'],['trades','我的買賣']].map(([k,v])=>`<label class="mh-check"><input type="checkbox" data-pref="${k}"> ${v}</label>`).join('')}<p class="mh-help">左右拖曳看更早的資料，雙指或 Ctrl＋滾輪縮放。</p></div></details></div>
   <div class="mh-legend"></div><div class="mh-stage"><div class="mh-canvas" role="img" aria-label="歷史報價圖：拖曳平移，Ctrl 加滾輪或雙指縮放"></div><div class="mh-note" hidden></div></div><div class="mh-orders" aria-label="這檔股票的未成交限價委託" hidden></div><div class="mh-status" role="status"></div>`;
  this.canvas=this.find('.mh-canvas');this.legend=this.find('.mh-legend');this.note=this.find('.mh-note');this.status=this.find('.mh-status');
  for(const x of el.querySelectorAll('[data-pref]')){const k=x.dataset.pref,box=x.type==='checkbox';box?x.checked=pref[k]:x.value=pref[k];x.onchange=()=>{pref[k]=box?x.checked:x.value;this.save();this.rebuildSeries()}}
  el.addEventListener('click',e=>{const b=e.target.closest('[data-range],[data-action]');if(!b)return;if(b.dataset.range){pref.preset=b.dataset.range;this.save()}this.live=true;this.fetchHistory()});
  document.addEventListener('click',e=>{const m=this.find('.mh-settings');if(!m.contains(e.target))m.open=false});
  const chart=this.chart=L.createChart(this.canvas,{autoSize:true,localization:{locale:'zh-TW',timeFormatter:t=>chartTime(t)},timeScale:{timeVisible:true,secondsVisible:false,rightOffset:4,borderVisible:false},rightPriceScale:{borderVisible:false,scaleMargins:{top:.12,bottom:.08}},crosshair:{mode:L.CrosshairMode.Normal},grid:{vertLines:{visible:false}},
   handleScroll:{mouseWheel:false,vertTouchDrag:false},handleScale:{mouseWheel:false}}); // 一般滾輪和上下滑是捲動網頁，Ctrl＋滾輪才縮放
  this.watermark=L.createTextWatermark(chart.panes()[0],{horzAlign:'center',vertAlign:'center',lines:this.mark()});
  const scale=chart.timeScale();
  this.canvas.addEventListener('wheel',e=>{if(!e.ctrlKey&&!e.metaKey)return;e.preventDefault();const r=scale.getVisibleLogicalRange();if(r)scale.setVisibleLogicalRange({from:r.to-Math.max(10,(r.to-r.from)*(e.deltaY>0?1.25:.8)),to:r.to})},{passive:false});
  for(const t of ['pointerdown','wheel','touchstart'])this.canvas.addEventListener(t,()=>this.userMoved=true,{passive:true});
  chart.subscribeCrosshairMove(p=>{this.hover=p;this.showLegend()});
  scale.subscribeVisibleLogicalRangeChange(r=>{if(!r)return;this.showLegend();if(!this.userMoved||performance.now()<this.settleUntil)return;if(r.from<5)this.loadOlder();if(this.live&&r.to<this.bars.length-3){this.live=false;this.sync()}});
  matchMedia('(prefers-color-scheme: dark)').addEventListener('change',()=>this.rebuildSeries());
  this.rebuildSeries();this.sync()}
 sync(){this.el.dataset.historySymbol=this.symbol;this.el.querySelectorAll('[data-range]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.range===this.pref.preset));this.find('[data-action=live]').hidden=this.live}
 color(name){return css(this.el,'--'+name)||'#888'}
 /** 自動：4 小時以內畫面積圖（一根裡沒幾筆，K 線會扁掉），一天以上畫 K 線。 */
 type(){return this.pref.type==='auto'?this.seconds()<900?'area':'candles':this.pref.type}
 rebuildSeries(){
  const {chart}=this,L=LightweightCharts,[up,down,brand,accent,muted,line,surface]=['up','down','brand','accent','muted','line','surface'].map(x=>this.color(x)),cross={color:muted,labelBackgroundColor:brand},thin={lineWidth:1,priceLineVisible:false,lastValueVisible:false,crosshairMarkerVisible:false};
  chart.applyOptions({layout:{background:{type:'solid',color:surface},textColor:muted,fontFamily:css(this.el,'--font')||'system-ui'},grid:{horzLines:{color:line}},crosshair:{vertLine:cross,horzLine:cross}});
  for(const s of [this.main,this.vol,this.ma5,this.ma20])if(s)chart.removeSeries(s);
  // 上下至少留 0.8% 的空間，跳一檔才不會看起來像大跌。
  const scale={autoscaleInfoProvider:original=>{const info=original(),r=info?.priceRange;if(!r)return info;const mid=(r.minValue+r.maxValue)/2,half=Math.max((r.maxValue-r.minValue)/2,mid*.004);return {...info,priceRange:{minValue:mid-half,maxValue:mid+half}}}};
  this.lines={};this.drawn=this.type();
  this.main=chart.addSeries(...{candles:[L.CandlestickSeries,{upColor:up,downColor:down,borderUpColor:up,borderDownColor:down,wickUpColor:up,wickDownColor:down,...scale}],area:[L.AreaSeries,{lineColor:brand,topColor:brand+'55',bottomColor:brand+'05',lineWidth:2,...scale}],line:[L.LineSeries,{color:brand,lineWidth:2,...scale}]}[this.drawn]);
  this.ma5=chart.addSeries(L.LineSeries,{color:accent,...thin});this.ma20=chart.addSeries(L.LineSeries,{color:muted,...thin});
  this.vol=chart.addSeries(L.HistogramSeries,{priceFormat:{type:'volume'},priceLineVisible:false,lastValueVisible:false},1);
  this.markers=L.createSeriesMarkers(this.main,[]);this.render(false)}
 render(fit){
  const {bars,pref}=this,n=bars.length,average=size=>pref.ma?bars.slice(size-1).map((b,i)=>({time:b.time,value:bars.slice(i,i+size).reduce((a,x)=>a+x.close,0)/size})):[],volume=pref.volume&&bars.some(b=>b.volume>0);
  this.main.setData(this.drawn==='candles'?bars:bars.map(b=>({time:b.time,value:b.close})));
  this.ma5.setData(average(5));this.ma20.setData(average(20));
  this.vol.setData(volume?bars.map(b=>({time:b.time,value:b.volume,color:this.color(b.close>=b.open?'up':'down')+'88'})):[]);
  this.chart.panes()[1]?.setHeight(volume?Math.round(this.canvas.clientHeight*.22):0);
  this.markers.setMarkers(pref.trades?this.tradeMarkers():[]);this.drawPriceLines();
  this.settleUntil=performance.now()+400; // 這段時間的範圍變動是程式造成的，不是使用者在拖
  if(fit&&n){const shown=Math.max(15,Math.min(n,this.count()));this.chart.timeScale().setVisibleLogicalRange({from:n-shown-.5,to:n-.5+shown*.03})}
  this.showLegend()}
 /** 自己的成交：買在 K 棒下面，賣在上面。 */
 tradeMarkers(){
  const seen=new Map();
  for(const t of this.trades){const at=toChart(t.created_at),bar=this.bars.findLast(b=>b.time<=at);if(bar&&at<=this.bars.at(-1).time+this.interval)seen.set(bar.time+t.side,{time:bar.time,position:buying(t.side)?'belowBar':'aboveBar',shape:'circle',color:this.color(buying(t.side)?'up':'down'),text:sideMark[t.side]})}
  return [...seen.values()].sort((a,b)=>a.time-b.time)}
 /** 橫線：參考價、漲跌停、歷史高低、自己的成本和掛單。 */
 drawPriceLines(){
  const {quote:q,record:r,main}=this,S=LightweightCharts.LineStyle;
  Object.values(this.lines).forEach(l=>main.removePriceLine(l));this.lines={};if(q?.symbol!==this.symbol)return;
  const add=(key,cents,color,title,lineStyle,lineWidth=1)=>{if(cents)this.lines[key]=main.createPriceLine({price:cents/100,color:this.color(color),lineWidth,lineStyle,axisLabelVisible:!!title,title})};
  if(this.seconds()<3600){add('ref',q.reference_cents,'muted','',S.Dashed);add('up',q.limit_up_cents,'up','漲停',S.Dotted);add('down',q.limit_down_cents,'down','跌停',S.Dotted)}
  if(r){add('high',r.high_cents,'muted','歷史最高',S.SparseDotted);add('low',r.low_cents,'muted','歷史最低',S.SparseDotted)}
  add('cost',this.cost,'accent','成本',S.Solid);
  for(const o of this.orders)add('o'+o.id,o.limit_price_cents,buying(o.side)?'up':'down',`${sideMark[o.side]} ${o.quantity-(o.filled_quantity||0)}`,S.LargeDashed,2)}
 /** 圖上方的文字：游標指到的那一根，或畫面範圍內的漲跌。 */
 showLegend(){
  const {bars,interval}=this,n=bars.length,pct=v=>`<b class="${tone(v,'flat')}">${v>0?'▲ +':v<0?'▼ ':''}${v.toFixed(2)}%</b>`,cell=(name,v)=>`<span>${name} <b>${v}</b></span>`,i=this.hover?.time===undefined?-1:bars.findIndex(b=>b.time===this.hover.time);
  this.note.hidden=true;if(!n){this.legend.textContent='';return}
  if(i<0){
   const r=this.chart.timeScale().getVisibleLogicalRange(),from=Math.max(0,Math.min(n-1,Math.ceil(r?.from??0))),seen=bars.slice(from,Math.max(from,Math.floor(r?.to??n))+1),first=seen[0],last=seen.at(-1),whole=interval*this.count();
   const usual=last===bars.at(-1)&&Math.abs(last.time-first.time+interval-whole)<=whole*.1&&this.now()/1000+TAIPEI-last.time<=interval+whole*.1,every=interval>=86400?interval/86400+' 天':interval>=3600?interval/3600+' 小時':interval>=60?interval/60+' 分鐘':interval+' 秒';
   this.legend.innerHTML=`<span>${usual?'近 '+this.ranges[this.pref.preset][2]:chartTime(first.time)+' 起'} ${pct((last.close/first.open-1)*100)}</span>${cell('最高',Math.max(...seen.map(b=>b.high)).toFixed(2))}${cell('最低',Math.min(...seen.map(b=>b.low)).toFixed(2))}<span>每 ${every}一筆</span>`;return}
  const b=bars[i],inBar=iso=>toChart(iso)>=b.time&&toChart(iso)<b.time+interval,mine=this.trades.filter(t=>inBar(t.created_at)),news=this.events.filter(e=>inBar(e.at)).slice(0,2);
  this.legend.innerHTML=`<span>${interval>=86400?chartTime(b.time).split(' ')[0]:chartTime(b.time)}</span>${cell('開',b.open.toFixed(2))}${cell('高',b.high.toFixed(2))}${cell('低',b.low.toFixed(2))}${cell('收',b.close.toFixed(2))}<span>${pct((b.close/(bars[i-1]?.close??b.open)-1)*100)}</span>${b.volume?cell('量',count(b.volume)):''}`;
  this.note.hidden=!mine.length&&!news.length;
  this.note.innerHTML=(mine.length?`<div class="mh-mine">你的成交：${mine.slice(0,3).map(t=>`${sideMark[t.side]} ${t.quantity} 股 @ ${price2(t.price_cents)}`).join('、')}${mine.length>3?` 等 ${mine.length} 筆`:''}</div>`:'')+news.map(e=>`<div class="mh-news">消息：${esc(e.title)}</div>`).join('')}
}
