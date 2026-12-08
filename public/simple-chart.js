/* The price line of simple mode (2026-12-08). It loads its data like the advanced chart (history-chart.js) but draws one
   line itself, so that one company's line can bend into the next one's, the last point can slide, and a finger can
   read any moment: the big price above the chart then shows that moment. */
(() => {
 'use strict';
 if(document.body?.dataset.mode!=='simple'||!window.MarketHistoryChart)return;
 const SHAPE=200,TAIPEI=28800,money=v=>v.toFixed(2),css=(e,n)=>getComputedStyle(e).getPropertyValue(n).trim();
 const rgb=h=>{const n=parseInt(h.slice(1),16);return [n>>16,n>>8&255,n&255]},mix=(a,b,k)=>a.map((v,i)=>Math.round(v+(b[i]-v)*k)),ink=(c,a=1)=>`rgba(${c.join(',')},${a})`;
 const ranges={'15m':'15 分','1h':'1 小時','1d':'今天','1w':'1 週','all':'全部'},spoken={'15m':'過去 15 分鐘','1h':'過去 1 小時','1d':'今天','1w':'過去 1 週','all':'開市以來'};
 const seen=new Map(); // symbol|range -> candles, so a company opened before is drawn at once
 class SimpleChart extends window.MarketHistoryChart {
  build(){
   const el=this.el;el.classList.add('sc');this.drawn='line';
   el.innerHTML=`<div class="sc-stage"><canvas class="sc-canvas" role="img"></canvas><span class="sc-tag sc-high" hidden></span><span class="sc-tag sc-low" hidden></span><i class="sc-dot" hidden></i><i class="sc-hair" hidden></i></div><p class="sc-note" hidden></p>
    <div class="sc-ranges" role="group" aria-label="時間範圍"><i class="sc-pill"></i>${Object.entries(ranges).map(([k,v])=>`<button type="button" data-range="${k}">${v}</button>`).join('')}</div><div class="mh-status" role="status"></div>`;
   const q=s=>el.querySelector(s);this.canvas=q('canvas');this.status=q('.mh-status');this.note=q('.sc-note');this.tags={high:q('.sc-high'),low:q('.sc-low')};this.dot=q('.sc-dot');this.hair=q('.sc-hair');this.pill=q('.sc-pill');
   this.pref.preset='1d';
   el.addEventListener('click',e=>{const b=e.target.closest('button');if(!b)return;if(b.dataset.range&&b.dataset.range!==this.pref.preset){this.pref.preset=b.dataset.range;this.save();this.restore();this.fetchHistory()}if(b.dataset.action==='retry')this.fetchHistory()});
   const stage=q('.sc-stage'),at=e=>{const r=this.canvas.getBoundingClientRect();this.read((e.clientX-r.left)/this.width())};
   stage.addEventListener('pointerdown',e=>{if(e.pointerType!=='mouse'){buzz(8);at(e)}});stage.addEventListener('pointermove',at);
   for(const t of ['pointerup','pointercancel','pointerleave'])stage.addEventListener(t,e=>{if(t!=='pointerup'||e.pointerType!=='mouse')this.read(null)});
   new ResizeObserver(()=>{this.size();this.draw();this.slidePill(false)}).observe(stage);
   matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change',()=>this.render(false));
   this.size();this.sync();
  }
  size(){const r=this.canvas.parentElement.getBoundingClientRect(),d=Math.min(3,devicePixelRatio||1);this.w=r.width;this.h=r.height;this.canvas.width=Math.round(r.width*d);this.canvas.height=Math.round(r.height*d);this.ctx=this.canvas.getContext('2d');this.ctx.setTransform(d,0,0,d,0,0)}
  width(){return Math.max(1,this.w-56)} // room for Y-axis price ticks and pulsing dot
  type(){return 'line'} rebuildSeries(){} applyTheme(){} drawPriceLines(){} setOrders(){} showLegend(){}
  sync(){this.el.dataset.historySymbol=this.symbol;this.el.querySelectorAll('[data-range]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.range===this.pref.preset)));this.slidePill(true)}
  slidePill(smooth){const b=this.el.querySelector('[aria-pressed=true]');if(!b||!b.offsetWidth)return;if(!smooth)this.pill.style.transition='none';this.pill.style.width=b.offsetWidth+'px';this.pill.style.transform=`translateX(${b.offsetLeft}px)`;if(!smooth)requestAnimationFrame(()=>this.pill.style.transition='')}
  /** 今天 starts at midnight in Taipei (at least an hour of candles), so its change is the same as on the tiles. */
  now(){return (typeof marketMs==='function'&&receivedAt?marketMs():Date.now())/1000+TAIPEI}
  count(){return this.pref.preset==='1d'?Math.max(12,Math.ceil(this.now()%86400/this.seconds())):super.count()}
  /** The candles of the range. While the market was off there are none, so counting alone could reach back into yesterday. */
  shown(){const bars=this.bars.slice(-this.count());if(this.pref.preset!=='1d')return bars;const today=bars.filter(b=>b.time>=this.now()-this.now()%86400);return today.length>2?today:bars.slice(-12)}
  key(){return this.symbol+'|'+this.pref.preset}
  restore(){const kept=seen.get(this.key());this.bars=kept||[];this.interval=kept?this.seconds():null;if(kept)this.render(false)}
  setSymbol(symbol,name){if(symbol===this.symbol)return;this.symbol=symbol;this.name=name||symbol;this.pref.preset='1d';this.read(null);this.quote=null;this.cost=null;this.trades=[];this.events=[];this.restore();this.fetchHistory()}
  updateQuote(company,batch,cost=null){const changed=this.quote?.price_cents!==company.price_cents;super.updateQuote(company,batch,cost);if(changed)this.render(false)}
  render(){
   const bars=this.shown();if(this.bars.length)seen.set(this.key(),this.bars);if(bars.length<2||this.interval!==this.seconds()){this.draw();return}
   const own=this.quote?.symbol===this.symbol?this.quote:null,last=own?.price_cents?own.price_cents/100:bars.at(-1).close,v=bars.map(b=>b.close);v[v.length-1]=last;
   let hi=0,lo=0;bars.forEach((b,i)=>{if(b.high>bars[hi].high)hi=i;if(b.low<bars[lo].low)lo=i});
   // The line touches the real high and low of the range, not only the closing prices around them.
   if(hi<v.length-1)v[hi]=bars[hi].high;if(lo<v.length-1)v[lo]=bars[lo].low;
   const day=this.pref.preset==='1d'&&own?.reference_cents,base=day?own.reference_cents/100:bars[0].open,high=Math.max(...v,bars[hi].high),low=Math.min(...v,bars[lo].low);
   // At least 0.8% from top to bottom, so that one tick does not look like a crash.
   const mid=(high+low)/2,half=Math.max((high-low)/2,mid*.004),y=x=>.5-(x-mid)/half*.5;
   this.view={bars,v,y,topVal:mid+half,botVal:mid-half,base,last,change:(last-base)/base*100,hi:{i:hi,v:bars[hi].high},lo:{i:lo,v:bars[lo].low}};
   const shape=Array.from({length:SHAPE},(_,k)=>{const p=k/(SHAPE-1)*(v.length-1),i=Math.floor(p),f=p-i;return y(v[i])*(1-f)+y(v[Math.min(i+1,v.length-1)])*f}),color=rgb(css(this.el,last>=base?'--up':'--down'));
   this.canvas.setAttribute('aria-label',`${this.name}，${spoken[this.pref.preset]}${this.view.change>=0?'漲':'跌'} ${Math.abs(this.view.change).toFixed(2)}%，最高 ${money(high)}，最低 ${money(low)}`);
   this.animateTo(shape,color);if(this.reading)this.read(this.reading.i/(v.length-1));else this.onread?.(null);
  }
  /** The line on screen bends into the new one; the first line is drawn from left to right. */
  animateTo(shape,color){
   cancelAnimationFrame(this.frame);const from=this.shape,fromColor=this.color||color,baseFrom=this.baseY??null,baseTo=this.view.y(this.view.base),same=from&&this.drawnKey===this.key();
   this.drawnKey=this.key();this.steady=same;if(calm.matches||document.hidden){Object.assign(this,{shape,color,baseY:baseTo,reveal:1,settled:true});this.draw();return}
   const start=performance.now(),time=from?same?350:520:800;this.settled=false;
   const step=t=>{const k=Math.min(1,Math.max(0,(t-start)/time)),e=1-(1-k)**3;
    this.shape=from?shape.map((s,i)=>from[i]+(s-from[i])*e):shape;this.color=mix(fromColor,color,e);this.baseY=baseFrom===null?baseTo:baseFrom+(baseTo-baseFrom)*e;this.reveal=from?1:e;this.settled=k===1;this.draw();if(k<1)this.frame=requestAnimationFrame(step)};
   this.frame=requestAnimationFrame(step);
  }
  top(y){return 24+y*(this.h-46)}
  axisTime(sec){const d=new Date(sec*1000),pad=n=>String(n).padStart(2,'0');return this.pref.preset==='1w'||this.pref.preset==='all'?`${d.getUTCMonth()+1}/${d.getUTCDate()}`:`${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}`}
  axisPrice(v){return v>=1000?v.toFixed(1):v.toFixed(2)}
  draw(){
   const {ctx,w,h,view}=this;if(!ctx)return;ctx.clearRect(0,0,w,h);if(!this.shape||!view)return;
   const W=this.width(),B=h-22,pts=this.settled?view.v.map((v,i)=>[i/(view.v.length-1)*W,this.top(view.y(v))]):this.shape.map((y,i)=>[i/(SHAPE-1)*W,this.top(y)]),stale=this.drawnKey!==this.key();
   const muted=css(this.el,'--muted'),grid=css(this.el,'--line'),font='500 11px '+getComputedStyle(this.el).fontFamily;
   // Y-axis gridlines & right-side price ticks
   ctx.save();ctx.font=font;ctx.fillStyle=muted;ctx.strokeStyle=grid;ctx.lineWidth=1;ctx.textAlign='right';ctx.textBaseline='middle';
   for(let k=0;k<4;k++){const f=k/3,py=Math.round(this.top(f))+.5,val=view.topVal-f*(view.topVal-view.botVal);ctx.beginPath();ctx.moveTo(0,py);ctx.lineTo(W,py);ctx.stroke();ctx.fillText(this.axisPrice(val),w-2,py)}
   // X-axis time ticks along the bottom
   const ticks=W<300?3:4,n=view.bars.length-1;ctx.textBaseline='bottom';
   for(let k=0;k<=ticks;k++){const idx=Math.round(k/ticks*n),tx=idx/Math.max(1,n)*W;ctx.textAlign=k===0?'left':k===ticks?'right':'center';ctx.fillText(this.axisTime(view.bars[idx].time),k===0?2:tx,h-3)}
   ctx.restore();
   ctx.globalAlpha=stale?.35:1;ctx.save();ctx.beginPath();ctx.rect(0,0,W*this.reveal+(this.reveal===1?6:0),B);ctx.clip();
   const by=this.top(this.baseY);ctx.strokeStyle=css(this.el,'--line-strong');ctx.lineWidth=1;ctx.setLineDash([1,5]);ctx.lineCap='round';ctx.beginPath();ctx.moveTo(0,by);ctx.lineTo(W,by);ctx.stroke();ctx.setLineDash([]);
   const line=()=>{ctx.beginPath();pts.forEach(([x,y],i)=>i?ctx.lineTo(x,y):ctx.moveTo(x,y))},split=this.reading?this.reading.x:W;
   line();ctx.lineTo(W,B);ctx.lineTo(0,B);ctx.closePath();const g=ctx.createLinearGradient(0,24,0,B);g.addColorStop(0,ink(this.color,.16));g.addColorStop(1,ink(this.color,0));ctx.fillStyle=g;ctx.fill();
   ctx.lineWidth=2.5;ctx.lineJoin='round';ctx.strokeStyle=ink(this.color,this.reading?.28:1);line();ctx.stroke();
   if(this.reading){ctx.save();ctx.beginPath();ctx.rect(0,0,split,B);ctx.clip();ctx.strokeStyle=ink(this.color);line();ctx.stroke();ctx.restore()}
   if((this.settled||this.steady)&&!stale&&!this.reading)for(const m of this.marks()){const y=m.buy?m.y+21:m.y-21;ctx.beginPath();ctx.moveTo(m.x,m.y);ctx.lineTo(m.x,y);ctx.lineWidth=1;ctx.strokeStyle=ctx.fillStyle=css(this.el,m.buy?'--up':'--down');ctx.stroke();ctx.beginPath();ctx.arc(m.x,y,9.5,0,7);ctx.fill();ctx.fillStyle='#fff';ctx.font='500 12px '+getComputedStyle(this.el).fontFamily;ctx.textAlign='center';ctx.textBaseline='middle';ctx.fillText(m.buy?'買':'賣',m.x,y+.5)}
   ctx.restore();ctx.globalAlpha=1;this.place(stale,pts);
  }
  /** The player's own trades, as dots on the line. */
  marks(){const {bars,v,y}=this.view,out=new Map();for(const t of this.trades){const s=Date.parse(t.created_at)/1000+TAIPEI;if(s<bars[0].time)continue;let i=bars.length-1;while(i>0&&bars[i].time>s)i--;out.set(i+t.side,{x:i/(v.length-1)*this.width(),y:this.top(y(v[i])),buy:['buy','cover'].includes(t.side)})}return [...out.values()]}
  place(stale,pts){
   const {view,tags}=this,W=this.width(),n=view.v.length-1,hide=stale||!(this.settled||this.steady)||!!this.reading,all=this.pref.preset==='all',tag=(el,text,x,y,below)=>{el.hidden=hide;if(hide)return;el.textContent=text;const half=el.offsetWidth/2;el.style.transform=`translate(${Math.round(Math.max(4,Math.min(W-half*2-4,x-half)))}px,${Math.round(below?Math.min(this.h-38,y+5):Math.max(2,y-20))}px)`};
   tag(tags.high,`${all?'歷史最高':'最高'} ${money(view.hi.v)}`,view.hi.i/n*W,this.top(view.y(view.hi.v)),false);tag(tags.low,`${all?'歷史最低':'最低'} ${money(view.lo.v)}`,view.lo.i/n*W,this.top(view.y(view.lo.v)),true);
   const end=pts.at(-1);this.dot.hidden=stale||this.reveal<1||!!this.reading;if(!this.dot.hidden){this.dot.style.transform=`translate(${end[0]}px,${end[1]}px)`;this.dot.style.color=ink(this.color)}
   this.hair.hidden=!this.reading;if(this.reading){this.hair.style.transform=`translateX(${this.reading.x}px)`;this.hair.style.setProperty('--y',this.reading.y+'px');this.hair.style.color=ink(this.color)}
  }
  /** Reads one moment under the finger (0 left .. 1 right); null lets go. */
  read(part){
   if(part===null||!this.view||this.drawnKey!==this.key()){if(this.reading){this.reading=null;this.note.hidden=true;this.draw();this.onread?.(null)}return}
   const {bars,v,y,base}=this.view,i=Math.round(Math.max(0,Math.min(1,part))*(v.length-1)),b=bars[i],news=this.events.filter(e=>{const t=Date.parse(e.at)/1000+TAIPEI;return t>=b.time&&t<b.time+this.interval})[0];
   this.reading={i,x:i/(v.length-1)*this.width(),y:this.top(y(v[i]))};this.draw();
   this.note.hidden=!news;if(news)this.note.textContent=news.title;
   this.onread?.({price:v[i],change:(v[i]-base)/base*100,difference:v[i]-base,when:new Intl.DateTimeFormat('zh-TW',{timeZone:'UTC',month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit',hour12:false}).format(new Date(b.time*1000))});
  }
  /** Change over the range on screen, for the line under the big price. */
  summary(){return this.view&&this.drawnKey===this.key()?{change:this.view.change,difference:this.view.last-this.view.base,when:spoken[this.pref.preset]}:null}
 }
 window.MarketHistoryChart=SimpleChart;
})();
