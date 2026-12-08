/* Price history chart on TradingView Lightweight Charts (Apache-2.0, vendor/lightweight-charts, attribution logo kept).
   Patterns from the library's tutorials: legend, range switcher, realtime refresh, infinite history (load older data
   when scrolled to the left edge), price lines, series markers, volume in its own pane, moving averages, watermark.
   Prices are simulation quote OHLC; volume is shares traded on the public tape. Times are shown in Taipei time. */
(() => {
 'use strict';
 const LWC=window.LightweightCharts;
 // One candle size per range (2026-12-08), so every range shows 30-170 readable candles. Before, the server picked the
 // finest interval that fit 1200 bars: one hour was 720 five-second bars, most of them flat.
 const PRESETS={'15m':[30,30,'15 分'],'1h':[60,60,'1 小時'],'4h':[300,48,'4 小時'],'1d':[900,96,'1 日'],'1w':[3600,168,'1 週'],'1mo':[86400,30,'1 月']}; // [candle seconds, candles, label]
 const MA_WARMUP=20, MAX_BARS=1190; // extra candles before the window so MA20 starts at its left edge; server limit 1200
 // Simple mode (simple.js): always a line, red when it rose over the range and green when it fell, no settings.
 const SIMPLE=document.body?.dataset.mode==='simple';
 if(SIMPLE)Object.assign(PRESETS,{'1d':[300,96,'今天'],all:[3600,1100,'全部']});
 const KEY=SIMPLE?'market-history-simple-v2':'market-history-preferences-v3';
 const TAIPEI=28800; // Lightweight Charts works in UTC; shifting by +8 h makes its axis read in Taipei time.
 const toChart=iso=>Math.floor(Date.parse(iso)/1000)+TAIPEI;
 const fmt=(t,withYear=false)=>new Intl.DateTimeFormat('zh-TW',{timeZone:'UTC',...(withYear?{year:'numeric'}:{}),month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hour12:false}).format(new Date(t*1000));
 const money=c=>(c/100).toFixed(2);
 const esc=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const css=(el,name,fallback)=>getComputedStyle(el).getPropertyValue(name).trim()||fallback;
 const sma=(bars,n)=>{const out=[];let sum=0;for(let i=0;i<bars.length;i++){sum+=bars[i].close;if(i>=n)sum-=bars[i-n].close;if(i>=n-1)out.push({time:bars[i].time,value:Math.round(sum/n*1e4)/1e4});}return out;};

 class MarketHistoryChart {
  constructor(container,{symbol,name}={}) {
   this.el=container;this.symbol=symbol;this.name=name||symbol;this.version=0;this.live=true;this.bars=[];this.events=[];this.lines={};this.loadingOlder=false;
   this.pref={preset:'1d',type:'auto',ma:false,volume:!SIMPLE,trades:true};this.trades=[];this.orders=[];
   try{const p=JSON.parse(localStorage.getItem(KEY)||'{}');if(PRESETS[p.preset])this.pref.preset=p.preset;if(['auto','line','area','candles'].includes(p.type))this.pref.type=p.type;if(typeof p.ma==='boolean')this.pref.ma=p.ma;for(const k of ['volume','trades'])if(typeof p[k]==='boolean')this.pref[k]=p[k];}catch{}
   this.build();this.fetchHistory();
  }
  build(){
   this.el.classList.add('mh-chart');
   this.el.innerHTML=`<div class="mh-toolbar"><div class="mh-presets" role="group" aria-label="時間範圍">${Object.entries(PRESETS).map(([k,v])=>`<button type="button" data-range="${k}">${v[2]}</button>`).join('')}</div>
    <button type="button" class="mh-live" data-action="live" hidden>回到即時</button>
    <details class="mh-settings"><summary>設定</summary><div class="mh-tools">
    <label>圖形<select data-type aria-label="圖形"><option value="auto">自動</option><option value="candles">K 線</option><option value="line">折線</option><option value="area">面積</option></select></label>
    <label class="mh-check"><input type="checkbox" data-ma> 均線 MA5／MA20</label><label class="mh-check"><input type="checkbox" data-volume> 成交量</label><label class="mh-check"><input type="checkbox" data-trades> 我的買賣</label>
    <p class="mh-help">左右拖曳看更早的資料，雙指或 Ctrl＋滾輪縮放。</p></div></details></div>
    <div class="mh-legend" aria-live="off"></div>
    <div class="mh-stage"><div class="mh-canvas" role="img" aria-label="歷史報價圖：拖曳平移，Ctrl 加滾輪或雙指縮放"></div><div class="mh-note" hidden></div></div>
    <div class="mh-orders" aria-label="這檔股票的未成交限價委託" hidden></div><div class="mh-status" role="status" aria-live="polite"></div>`;
   this.canvas=this.el.querySelector('.mh-canvas');this.legend=this.el.querySelector('.mh-legend');this.note=this.el.querySelector('.mh-note');this.status=this.el.querySelector('.mh-status');
   const q=s=>this.el.querySelector(s);q('[data-type]').value=this.pref.type;q('[data-ma]').checked=this.pref.ma;q('[data-volume]').checked=this.pref.volume;q('[data-trades]').checked=this.pref.trades;
   this.el.addEventListener('click',e=>{const b=e.target.closest('button');if(!b)return;if(b.dataset.range){this.pref.preset=b.dataset.range;this.live=true;this.save();this.fetchHistory();}if(b.dataset.action==='live'){this.live=true;this.fetchHistory();}if(b.dataset.action==='retry')this.fetchHistory();});
   document.addEventListener('click',e=>{const m=q('.mh-settings');if(m.open&&!m.contains(e.target))m.open=false;});
   q('[data-type]').addEventListener('change',e=>{this.pref.type=e.target.value;this.save();this.rebuildSeries();});
   q('[data-ma]').addEventListener('change',e=>{this.pref.ma=e.target.checked;this.save();this.render(false);});
   for(const k of ['volume','trades'])q(`[data-${k}]`).addEventListener('change',e=>{this.pref[k]=e.target.checked;this.save();this.render(false);});
   if(!LWC){this.status.textContent='圖表元件未能載入，請重新整理頁面。';return;}
   this.chart=LWC.createChart(this.canvas,{autoSize:true,localization:{locale:'zh-TW',timeFormatter:t=>fmt(t,true)},
    timeScale:{timeVisible:true,secondsVisible:false,rightOffset:4,borderVisible:false},rightPriceScale:{borderVisible:false,scaleMargins:{top:.12,bottom:.08}},crosshair:{mode:LWC.CrosshairMode.Normal},grid:{vertLines:{visible:false}},
    // A plain wheel or a vertical swipe keeps scrolling the page; Ctrl+wheel (below), pinch and dragging the time axis zoom.
    handleScroll:{mouseWheel:false,pressedMouseMove:true,horzTouchDrag:true,vertTouchDrag:false},handleScale:{mouseWheel:false,pinch:true,axisPressedMouseMove:{time:true,price:true}}});
   this.canvas.addEventListener('wheel',e=>{if(!e.ctrlKey&&!e.metaKey)return;e.preventDefault();this.userMoved=true;this.zoom(e.deltaY>0?1.25:.8);},{passive:false});
   this.watermark=LWC.createTextWatermark(this.chart.panes()[0],{horzAlign:'center',vertAlign:'center',lines:[{text:this.symbol,fontSize:48,color:'rgba(128,128,128,.12)'}]});
   this.rebuildSeries();this.applyTheme();
   this.chart.subscribeCrosshairMove(p=>{this.hover=p;this.showLegend(p);});
   for(const t of ['pointerdown','wheel','touchstart'])this.canvas.addEventListener(t,()=>{this.userMoved=true;},{passive:true});
   this.chart.timeScale().subscribeVisibleLogicalRangeChange(r=>{if(!r)return;this.showLegend(this.hover);if(!this.userMoved||performance.now()<this.settleUntil)return;if(r.from<5)this.loadOlder();const last=this.bars.length-1;if(this.bars.length&&r.to<last-2&&this.live){this.live=false;this.sync();}});
   new MutationObserver(()=>this.applyTheme()).observe(document.documentElement,{attributes:true,attributeFilter:['data-theme','class']});
   matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change',()=>this.applyTheme());
   this.sync();
  }
  zoom(f){const ts=this.chart.timeScale(),r=ts.getVisibleLogicalRange();if(!r)return;const w=Math.max(10,(r.to-r.from)*f);ts.setVisibleLogicalRange({from:r.to-w,to:r.to});}
  save(){try{localStorage.setItem(KEY,JSON.stringify(this.pref));}catch{}}
  sync(){this.el.dataset.historySymbol=this.symbol;this.el.querySelectorAll('[data-range]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.range===this.pref.preset)));this.el.querySelector('[data-action="live"]').hidden=this.live;}
  colors(){const e=this.el;return {ink:css(e,'--ink','#122033'),muted:css(e,'--muted','#5f6f82'),line:css(e,'--line','#e1e6ed'),surface:css(e,'--surface','#fff'),up:css(e,'--up','#d1303d'),down:css(e,'--down','#0d8250'),brand:css(e,'--brand','#1d4f86'),accent:css(e,'--accent','#c98a1b')};}
  applyTheme(){
   if(!this.chart)return;const c=this.colors();
   this.chart.applyOptions({layout:{background:{type:'solid',color:c.surface},textColor:c.muted,fontFamily:css(this.el,'--font','system-ui'),attributionLogo:true},grid:{horzLines:{color:c.line}},crosshair:{vertLine:{color:c.muted,labelBackgroundColor:c.brand},horzLine:{color:c.muted,labelBackgroundColor:c.brand}}});
   this.rebuildSeries();
  }
  /** Taiwan convention: rising red, falling green. */
  rebuildSeries(){
   if(!this.chart)return;const c=this.colors();
   // At least 0.8% of the price from top to bottom, so a single tick up or down does not look like a crash.
   const scale={priceFormat:{type:'price',precision:2,minMove:.01},autoscaleInfoProvider:original=>{const info=original(),r=info?.priceRange;if(!r)return info;const mid=(r.minValue+r.maxValue)/2,half=Math.max((r.maxValue-r.minValue)/2,mid*.004);return {...info,priceRange:{minValue:mid-half,maxValue:mid+half}};}};
   for(const s of [this.main,this.vol,this.ma5,this.ma20])if(s)this.chart.removeSeries(s);this.lines={};this.markers=null;this.tinted=null;
   this.drawn=this.type();if(this.drawn==='candles')this.main=this.chart.addSeries(LWC.CandlestickSeries,{upColor:c.up,downColor:c.down,borderUpColor:c.up,borderDownColor:c.down,wickUpColor:c.up,wickDownColor:c.down,priceLineVisible:true,...scale});
   else if(this.drawn==='area')this.main=this.chart.addSeries(LWC.AreaSeries,{lineColor:c.brand,topColor:c.brand+'55',bottomColor:c.brand+'05',lineWidth:2,...scale});
   else this.main=this.chart.addSeries(LWC.LineSeries,{color:c.brand,lineWidth:2,...scale});
   this.ma5=this.chart.addSeries(LWC.LineSeries,{color:c.accent,lineWidth:1,priceLineVisible:false,lastValueVisible:false,crosshairMarkerVisible:false});
   this.ma20=this.chart.addSeries(LWC.LineSeries,{color:c.muted,lineWidth:1,priceLineVisible:false,lastValueVisible:false,crosshairMarkerVisible:false});
   this.vol=this.chart.addSeries(LWC.HistogramSeries,{priceFormat:{type:'volume'},priceLineVisible:false,lastValueVisible:false},1);
   this.markers=LWC.createSeriesMarkers(this.main,[]);
   this.render(false);
  }
  setSymbol(symbol,name){if(symbol===this.symbol)return;this.symbol=symbol;this.record=null;this.name=name||symbol;this.bars=[];this.events=[];this.hover=null;this.live=true;this.watermark?.applyOptions({lines:[{text:symbol,fontSize:48,color:'rgba(128,128,128,.12)'}]});this.fetchHistory();}
  /** Called on every snapshot; refreshes reference/limit lines and, while following live, reloads the window. */
  updateQuote(company,batchTime,costCents=null){
   this.quote=company;this.cost=costCents;this.drawPriceLines();
   if(!batchTime||batchTime===this.lastBatch)return;this.lastBatch=batchTime;if(this.live&&!this.controller)this.fetchHistory(true);
  }
  /** All-time high and low of this stock (MarketInsight), as price lines. */
  setRecord(record){if(JSON.stringify(record)===JSON.stringify(this.record??null))return;this.record=record;this.drawPriceLines();}
  /** The player's executions in this stock (the snapshot's latest 100), drawn as 買/賣/空/回 markers. */
  setTrades(list){const next=(list||[]).filter(t=>t.symbol===this.symbol);if(JSON.stringify(next)===JSON.stringify(this.trades))return;this.trades=next;this.render(false);}
  /** The player's pending limit orders in this stock: a dashed price line each, and a cancel chip under the chart. */
  setOrders(list){const next=(list||[]).filter(o=>o.symbol===this.symbol&&o.order_type==='limit'&&o.status==='pending');if(JSON.stringify(next)===JSON.stringify(this.orders))return;this.orders=next;this.drawPriceLines();this.renderOrders();}
  renderOrders(){const box=this.el.querySelector('.mh-orders'),names={buy:'買進',sell:'賣出',short:'放空',cover:'買回'};box.hidden=!this.orders.length;
   box.innerHTML=this.orders.map(o=>`<span class="mh-order ${['buy','cover'].includes(o.side)?'up':'down'}">限價${names[o.side]||esc(o.side)} ${Number(o.quantity)-Number(o.filled_quantity||0)} 股 @ ${money(o.limit_price_cents)}<button type="button" data-cancel-order="${Number(o.id)}" aria-label="撤銷委託 #${Number(o.id)}">撤單</button></span>`).join('');}
  /** The window the range button asks for, plus the MA warm-up, starting on a whole candle (Taipei time). */
  bounds(candles){const end=typeof marketMs==='function'&&receivedAt?marketMs():Date.now(),sec=this.seconds();return {from:(Math.floor((end/1000+TAIPEI)/sec)*sec-TAIPEI-candles*sec)*1000,to:end};}
  /** 自動: up to 4 hours a line (few ticks per candle, so candles are mostly flat dashes), from a day on candles. */
  type(){return SIMPLE?'area':this.pref.type==='auto'?(this.seconds()<900?'area':'candles'):this.pref.type;}
  seconds(){return PRESETS[this.pref.preset][0];}
  count(){return PRESETS[this.pref.preset][1];}
  params(range,interval){const p=new URLSearchParams({resource:'history',symbol:this.symbol,interval});p.set('from',new Date(range.from).toISOString());p.set('to',new Date(range.to).toISOString());return p;}
  async request(params,signal){const r=await fetch(`game-api.php?${params}`,{signal,credentials:'omit'});const d=await r.json();if(!r.ok){throw new Error(d.message||(typeof d.error==='string'?d.error:d.error?.message)||'歷史報價載入失敗');}return d;}
  async fetchHistory(quiet=false){
   this.controller?.abort();const controller=new AbortController();this.controller=controller;const version=++this.version,symbol=this.symbol;this.sync();
   if(!quiet){this.status.textContent='載入歷史報價…';this.userMoved=false;}this.el.setAttribute('aria-busy','true');
   const timer=setTimeout(()=>controller.abort(),12000);
   try{const sec=this.seconds(),want=this.count()+MA_WARMUP,get=range=>this.request(this.params(range,String(sec)),controller.signal);
    // While following live only the newest candles change, so a refresh asks for those and keeps the rest.
    const window=this.bounds(want),tail=quiet&&this.interval===sec&&this.bars.length?(this.bars.at(-1).time-TAIPEI)*1000:null,append=tail!==null&&tail>=window.from;
    const d=await get(append?{from:tail,to:window.to}:window);
    let bars=this.toBars(d.points),events=d.events||[];
    // The market was offline for part of the window: fill the range with the candles before it.
    if(!append&&bars.length<want){const o=await this.older(window.from,want-bars.length,sec,d.available,controller.signal);bars=[...o.bars,...bars];events=[...events,...o.events];}
    if(version!==this.version||symbol!==this.symbol)return;
    this.interval=sec;this.available=d.available;
    if(append){const from=bars[0]?.time??Infinity;this.bars=[...this.bars.filter(b=>b.time<from),...bars];this.events=[...events,...this.events.filter(e=>Date.parse(e.at)<tail)];}
    else{this.bars=bars.slice(-want);this.events=events;}
    this.status.textContent=this.bars.length?'':'目前沒有報價。';if(this.drawn!==this.type())this.rebuildSeries();this.render(!quiet);
   }catch(e){if(version!==this.version||e.name==='AbortError'&&quiet)return;this.status.replaceChildren(document.createTextNode(e.name==='AbortError'?'歷史報價載入逾時。':`無法載入歷史報價：${e.message} `));const b=document.createElement('button');b.type='button';b.dataset.action='retry';b.textContent='重試';this.status.append(b);
   }finally{clearTimeout(timer);if(version===this.version){this.controller=null;this.el.removeAttribute('aria-busy');}}
  }
  /** At least `need` candles that end before `to` (ms), in pages, skipping stretches when the market was offline. */
  async older(to,need,sec,available,signal){
   const start=Date.parse(available?.from),out={bars:[],events:[]};
   for(let page=0;page<6&&out.bars.length<need&&to>start;page++){const from=to-MAX_BARS*sec*1000,d=await this.request(this.params({from,to:to-1000},String(sec)),signal);out.bars=[...this.toBars(d.points),...out.bars];out.events=[...out.events,...(d.events||[])];to=from;}
   return out;
  }
  /** Infinite history: when the left edge comes into view, put older candles of the same size in front. */
  async loadOlder(){
   if(this.loadingOlder||!this.bars.length||!this.interval)return;
   this.loadingOlder=true;const version=this.version;
   try{const {bars:older,events}=await this.older((this.bars[0].time-TAIPEI)*1000,1,this.interval,this.available,AbortSignal.timeout(12000));if(version!==this.version||!older.length)return;
    const ts=this.chart.timeScale(),range=ts.getVisibleLogicalRange();this.bars=[...older,...this.bars];this.events=[...this.events,...events];this.live=false;this.sync();
    this.render(false);if(range)ts.setVisibleLogicalRange({from:range.from+older.length,to:range.to+older.length});
   }catch{}finally{this.loadingOlder=false;}
  }
  toBars(points){return (points||[]).filter(p=>Number.isFinite(Date.parse(p.at))).map(p=>({time:toChart(p.at),open:p.open_cents/100,high:p.high_cents/100,low:p.low_cents/100,close:p.close_cents/100,volume:p.volume||0,count:p.count,incomplete:p.incomplete}));}
  render(fit){
   if(!this.chart||!this.main)return;const c=this.colors(),bars=this.bars;
   this.main.setData(this.drawn==='candles'?bars.map(({time,open,high,low,close})=>({time,open,high,low,close})):bars.map(b=>({time:b.time,value:b.close})));
   this.ma5.setData(this.pref.ma?sma(bars,5):[]);this.ma20.setData(this.pref.ma?sma(bars,20):[]);
   const showVol=this.pref.volume&&bars.some(b=>b.volume>0);this.vol.setData(showVol?bars.map(b=>({time:b.time,value:b.volume,color:(b.close>=b.open?c.up:c.down)+'88'})):[]);
   const panes=this.chart.panes();if(panes[1])panes[1].setHeight(showVol?Math.round(this.canvas.clientHeight*.22):0);
   this.markers?.setMarkers(this.pref.trades?this.tradeMarkers(c).sort((a,b)=>a.time-b.time):[]);this.drawPriceLines();
   this.settleUntil=performance.now()+400; // range changes caused by setData/fit are not the user scrolling
   if(fit&&bars.length){const n=bars.length,shown=Math.max(15,Math.min(n,this.count()));this.chart.timeScale().setVisibleLogicalRange({from:n-shown-.5,to:n-.5+shown*.03});}
   this.showLegend(this.hover);
  }
  label(s){return s>=86400?`${s/86400} 天`:s>=3600?`${s/3600} 小時`:s>=60?`${s/60} 分鐘`:`${s} 秒`;}
  bucket(t){const times=this.bars.map(b=>b.time);if(!times.length||t<times[0]||t>times.at(-1)+this.interval)return null;let lo=0,hi=times.length-1;while(lo<hi){const m=(lo+hi+1)>>1;if(times[m]<=t)lo=m;else hi=m-1;}return times[lo];}
  /** Own executions per bar and direction: buys below the bar, sells above, like broker apps. */
  tradeMarkers(c){
   const groups=new Map(),label={buy:'買',sell:'賣',short:'空',cover:'回'};
   for(const t of this.trades){const time=this.bucket(toChart(t.created_at));if(time===null)continue;const k=time+'|'+t.side,g=groups.get(k)||{time,side:t.side,qty:0};g.qty+=Number(t.quantity)||0;groups.set(k,g);}
   return [...groups.values()].map(g=>({time:g.time,position:['buy','cover'].includes(g.side)?'belowBar':'aboveBar',shape:'circle',color:['buy','cover'].includes(g.side)?c.up:c.down,text:label[g.side]||g.side}));
  }
  /** Today's reference price and limits (on ranges up to a day), and the player's average cost when they hold the stock. */
  drawPriceLines(){
   if(!this.main)return;for(const l of Object.values(this.lines))this.main.removePriceLine(l);this.lines={};const q=this.quote,c=this.colors();
   if(!q||q.symbol!==this.symbol)return;const add=(k,cents,color,title,style,width=1)=>{if(cents)this.lines[k]=this.main.createPriceLine({price:cents/100,color,lineWidth:width,lineStyle:style,axisLabelVisible:!!title,title});};
   if(!SIMPLE&&this.seconds()<3600){add('ref',q.reference_cents,c.muted,'',LWC.LineStyle.Dashed);add('up',q.limit_up_cents,c.up,'漲停',LWC.LineStyle.Dotted);add('down',q.limit_down_cents,c.down,'跌停',LWC.LineStyle.Dotted);}
   if(!SIMPLE&&this.record){add('high',this.record.high_cents,c.muted,'歷史最高',LWC.LineStyle.SparseDotted);add('low',this.record.low_cents,c.muted,'歷史最低',LWC.LineStyle.SparseDotted);}
   if(this.cost)add('cost',this.cost,c.accent,SIMPLE?'我的買價':'成本',LWC.LineStyle.Solid);
   const names={buy:'買',sell:'賣',short:'空',cover:'回'};
   for(const o of this.orders)add('o'+o.id,o.limit_price_cents,['buy','cover'].includes(o.side)?c.up:c.down,`${names[o.side]||''} ${Number(o.quantity)-Number(o.filled_quantity||0)}`,LWC.LineStyle.LargeDashed,2);
  }
  tint(ch){const c=this.colors(),color=ch>=0?c.up:c.down;if(this.tinted===color+this.drawn)return;this.tinted=color+this.drawn;this.main.applyOptions({lineColor:color,topColor:color+'44',bottomColor:color+'05'});}
  /** Above the chart: the hovered candle's OHLC, else how far the price moved over the candles on screen. */
  showLegend(param){
   const bars=this.bars;this.note.hidden=true;if(!bars.length){this.legend.textContent='';return;}
   const sign=v=>v>0?'up':v<0?'down':'flat',pct=v=>`${v>0?'▲ +':v<0?'▼ ':''}${v.toFixed(2)}%`,i=param?.time===undefined?-1:bars.findIndex(b=>b.time===param.time);
   if(i<0){
    const r=this.chart?.timeScale().getVisibleLogicalRange(),n=bars.length,a=Math.max(0,Math.min(n-1,Math.ceil(r?.from??0))),z=Math.max(a,Math.min(n-1,Math.floor(r?.to??n-1))),seen=bars.slice(a,z+1),open=seen[0].open,ch=open?(seen.at(-1).close-open)/open*100:0;
    const span=seen.at(-1).time-seen[0].time+this.interval,whole=this.interval*this.count(),near=z===n-1&&Math.abs(span-whole)<=whole*.1&&this.bounds(0).from/1000+TAIPEI-seen.at(-1).time<=whole*.1;if(SIMPLE)this.tint(ch);
    this.legend.innerHTML=`<span>${near?'近 '+PRESETS[this.pref.preset][2]:`${fmt(seen[0].time)} 起`} <b class="${sign(ch)}">${pct(ch)}</b></span>${SIMPLE?'':`<span>最高 <b>${Math.max(...seen.map(b=>b.high)).toFixed(2)}</b></span><span>最低 <b>${Math.min(...seen.map(b=>b.low)).toFixed(2)}</b></span><span class="mh-when">每 ${this.label(this.interval)}一筆</span>`}`;return;
   }
   const b=bars[i],prev=bars[i-1]?.close??b.open,ch=prev?(b.close-prev)/prev*100:0,inBar=t=>{const x=toChart(t);return x>=b.time&&x<b.time+this.interval;};
   this.legend.innerHTML=SIMPLE?`<span class="mh-when">${this.interval>=86400?fmt(b.time).split(' ')[0]:fmt(b.time)}</span><span>股價 <b>${b.close.toFixed(2)}</b></span>`:`<span class="mh-when">${this.interval>=86400?fmt(b.time).split(' ')[0]:fmt(b.time)}</span><span>開 <b>${b.open.toFixed(2)}</b></span><span>高 <b>${b.high.toFixed(2)}</b></span><span>低 <b>${b.low.toFixed(2)}</b></span><span>收 <b class="${sign(ch)}">${b.close.toFixed(2)} ${pct(ch)}</b></span>${b.volume?`<span>量 <b>${b.volume.toLocaleString('zh-TW')}</b></span>`:''}`;
   const mine=this.trades.filter(t=>inBar(t.created_at)),news=this.events.filter(e=>inBar(e.at)).slice(0,2);
   this.note.hidden=!mine.length&&!news.length;
   this.note.innerHTML=`${mine.length?`<div class="mh-mine">你的成交：${mine.slice(0,3).map(t=>`${({buy:'買',sell:'賣',short:'空',cover:'回'})[t.side]||''} ${Number(t.quantity)} 股 @ ${money(t.price_cents)}`).join('、')}${mine.length>3?` 等 ${mine.length} 筆`:''}</div>`:''}${news.map(e=>`<div class="mh-news">消息：${esc(e.title)}</div>`).join('')}`;
  }
 }
 window.MarketHistoryChart=MarketHistoryChart;
})();
