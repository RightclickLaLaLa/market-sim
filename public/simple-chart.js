'use strict';
/* 簡單模式的折線圖。資料和進階圖表一樣載入（history-chart.js），但線自己畫在 canvas 上，
   所以換公司時線會彎成另一條、最新的點會滑動，手指放在哪裡，上面的大數字就顯示那一刻的價格。 */
const SHAPE=200; // 動畫時一條線固定用 200 個點，兩條線才能一點對一點地變形
const rgb=h=>{const n=parseInt(h.slice(1),16);return [n>>16,n>>8&255,n&255]}, ink=(c,a=1)=>`rgba(${c.map(Math.round).join()},${a})`, blend=(a,b,k)=>a+(b-a)*k;
const SPOKEN={'15m':'過去 15 分鐘','1h':'過去 1 小時','1d':'今天','1w':'過去 1 週',all:'開市以來'};
const seenBars=new Map(); // 看過的公司先畫上次的資料，不用等

class SimpleChart extends MarketHistoryChart{
 static RANGES={'15m':[30,30,'15 分'],'1h':[60,60,'1 小時'],'1d':[300,96,'今天'],'1w':[3600,168,'1 週'],all:[3600,1100,'全部']};
 build(){
  const {el}=this;el.classList.add('sc');this.drawn='line';this.pref.preset='1d';
  el.innerHTML=`<div class="sc-stage"><canvas class="sc-canvas" role="img"></canvas><span class="sc-tag sc-high" hidden></span><span class="sc-tag sc-low" hidden></span><i class="sc-dot" hidden></i><i class="sc-hair" hidden></i></div><p class="sc-note" hidden></p>
   <div class="sc-ranges" role="group" aria-label="時間範圍"><i class="sc-pill"></i>${Object.entries(this.ranges).map(([k,v])=>`<button type="button" data-range="${k}">${v[2]}</button>`).join('')}</div><div class="mh-status" role="status"></div>`;
  for(const [k,s] of Object.entries({canvas:'canvas',status:'.mh-status',note:'.sc-note',high:'.sc-high',low:'.sc-low',dot:'.sc-dot',hair:'.sc-hair',pill:'.sc-pill'}))this[k]=this.find(s);
  el.addEventListener('click',e=>{const b=e.target.closest('button');if(!b)return;if(b.dataset.range){if(b.dataset.range===this.pref.preset)return;this.pref.preset=b.dataset.range;this.restore()}this.fetchHistory()});
  const stage=this.find('.sc-stage'),at=e=>this.read((e.clientX-this.canvas.getBoundingClientRect().left)/this.width());
  stage.addEventListener('pointerdown',e=>{if(e.pointerType!=='mouse'){buzz(8);at(e)}});stage.addEventListener('pointermove',at);
  for(const t of ['pointerup','pointercancel','pointerleave'])stage.addEventListener(t,e=>{if(t!=='pointerup'||e.pointerType!=='mouse')this.read(null)});
  new ResizeObserver(()=>{this.size();this.draw();this.slidePill(false)}).observe(stage);
  matchMedia('(prefers-color-scheme: dark)').addEventListener('change',()=>this.render());
  this.size();this.sync()}
 rebuildSeries(){} drawPriceLines(){} setOrders(){} type(){return 'line'}
 size(){const r=this.canvas.parentElement.getBoundingClientRect(),d=Math.min(3,devicePixelRatio||1);Object.assign(this,{w:r.width,h:r.height,ctx:this.canvas.getContext('2d')});this.canvas.width=Math.round(r.width*d);this.canvas.height=Math.round(r.height*d);this.ctx.setTransform(d,0,0,d,0,0)}
 width(){return Math.max(1,this.w-56)} // 右邊留給價格刻度
 top(y){return 24+y*(this.h-46)}
 sync(){this.el.dataset.historySymbol=this.symbol;this.el.querySelectorAll('[data-range]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.range===this.pref.preset));this.slidePill(true)}
 slidePill(smooth){const b=this.find('[aria-pressed=true]'),s=this.pill.style;if(!b?.offsetWidth)return;if(!smooth)s.transition='none';s.width=b.offsetWidth+'px';s.transform=`translateX(${b.offsetLeft}px)`;if(!smooth)requestAnimationFrame(()=>s.transition='')}

 /** 「今天」從台北時間半夜開始，漲跌才會和首頁的格子一樣；剛過半夜時至少畫一小時。 */
 today(){const now=this.now()/1000+TAIPEI;return now-now%86400}
 count(){return this.pref.preset==='1d'?Math.max(12,Math.ceil((this.now()/1000+TAIPEI-this.today())/this.seconds())):super.count()}
 shown(){const bars=this.bars.slice(-this.count()),today=bars.filter(b=>b.time>=this.today());return this.pref.preset!=='1d'?bars:today.length>2?today:bars.slice(-12)}
 key(){return this.symbol+'|'+this.pref.preset}
 restore(){const kept=seenBars.get(this.key());this.bars=kept||[];this.interval=kept?this.seconds():null;if(kept)this.render()}
 setSymbol(symbol,name){if(symbol===this.symbol)return;this.read(null);Object.assign(this,{symbol,name,quote:null,cost:null,trades:[],events:[]});this.pref.preset='1d';this.restore();this.fetchHistory()}
 updateQuote(quote,batch,cost){const moved=this.quote?.price_cents!==quote.price_cents;super.updateQuote(quote,batch,cost);if(moved)this.render()}
 /** 算出這個範圍要畫的線：每個點的價格、最高最低、漲跌。 */
 render(){
  const bars=this.shown();if(this.bars.length)seenBars.set(this.key(),this.bars);if(bars.length<2||this.interval!==this.seconds())return this.draw();
  const q=this.quote?.symbol===this.symbol?this.quote:null,v=bars.map(b=>b.close),n=v.length-1,last=q?.price_cents?q.price_cents/100:v[n];let hi=0,lo=0;
  bars.forEach((b,i)=>{if(b.high>bars[hi].high)hi=i;if(b.low<bars[lo].low)lo=i});
  if(hi<n)v[hi]=bars[hi].high;if(lo<n)v[lo]=bars[lo].low;v[n]=last; // 線要碰到真正的最高和最低價
  const base=this.pref.preset==='1d'&&q?.reference_cents?q.reference_cents/100:bars[0].open,high=Math.max(...v,bars[hi].high),low=Math.min(...v,bars[lo].low);
  const mid=(high+low)/2,half=Math.max((high-low)/2,mid*.004),y=x=>.5-(x-mid)/half*.5; // 上下至少 0.8%，跳一檔才不會像大跌
  this.view={bars,v,y,mid,half,base,last,change:(last/base-1)*100,high:[hi,bars[hi].high],low:[lo,bars[lo].low]};
  this.canvas.setAttribute('aria-label',`${this.name}，${SPOKEN[this.pref.preset]}${last>=base?'漲':'跌'} ${Math.abs(this.view.change).toFixed(2)}%，最高 ${high.toFixed(2)}，最低 ${low.toFixed(2)}`);
  this.animateTo(Array.from({length:SHAPE},(_,k)=>{const p=k/(SHAPE-1)*n,i=Math.floor(p);return blend(y(v[i]),y(v[Math.min(i+1,n)]),p-i)}),rgb(css(this.el,last>=base?'--up':'--down')),y(base));
  if(this.reading)this.read(this.reading.i/n);else this.onread?.(null)}
 /** 舊的線變形成新的線；第一次從左畫到右。 */
 animateTo(shape,tint,baseY){
  cancelAnimationFrame(this.frame);const from=this.shape&&{shape:this.shape,tint:this.tint,baseY:this.baseY},start=performance.now();
  this.steady=from&&this.drawnKey===this.key();this.drawnKey=this.key();const ms=calm.matches||document.hidden?0:from?this.steady?350:520:800;
  const step=t=>{
   const k=ms?Math.min(1,Math.max(0,(t-start)/ms)):1,e=1-(1-k)**3,to=(a,b)=>from?blend(a,b,e):b;
   Object.assign(this,{shape:shape.map((s,i)=>to(from?.shape[i],s)),tint:tint.map((c,i)=>to(from?.tint[i],c)),baseY:to(from?.baseY,baseY),reveal:from?1:e,settled:k===1});this.draw();if(k<1)this.frame=requestAnimationFrame(step)};
  ms?this.frame=requestAnimationFrame(step):step(start)}
 draw(){
  const {ctx,w,h,view,tint,reading}=this;if(!ctx)return;ctx.clearRect(0,0,w,h);if(!this.shape||!view)return;
  const W=this.width(),bottom=h-22,n=view.v.length-1,stale=this.drawnKey!==this.key(),family=getComputedStyle(this.el).fontFamily,pts=this.settled?view.v.map((v,i)=>[i/n*W,this.top(view.y(v))]):this.shape.map((y,i)=>[i/(SHAPE-1)*W,this.top(y)]);
  const path=list=>{ctx.beginPath();list.forEach(([x,y],i)=>i?ctx.lineTo(x,y):ctx.moveTo(x,y))},clip=x=>{ctx.beginPath();ctx.rect(0,0,x,bottom);ctx.clip()},text=(s,x,y,align,base)=>{ctx.textAlign=align;ctx.textBaseline=base;ctx.fillText(s,x,y)};
  // 右邊的價格、下面的時間
  ctx.save();ctx.font='500 11px '+family;ctx.fillStyle=css(this.el,'--muted');ctx.strokeStyle=css(this.el,'--line');ctx.lineWidth=1;
  for(let k=0;k<4;k++){const y=Math.round(this.top(k/3))+.5,price=view.mid+view.half*(1-k/1.5);path([[0,y],[W,y]]);ctx.stroke();text(price.toFixed(price>=1000?1:2),w-2,y,'right','middle')}
  const ticks=W<300?3:4,long=['1w','all'].includes(this.pref.preset);
  for(let k=0;k<=ticks;k++){const i=Math.round(k/ticks*n);text(chartTime(view.bars[i].time,long?{month:'numeric',day:'numeric'}:{hour:'2-digit',minute:'2-digit'}),k?i/n*W:2,h-3,k===0?'left':k===ticks?'right':'center','bottom')}
  ctx.restore();
  // 起點的虛線、線下的漸層、線本身
  ctx.save();ctx.globalAlpha=stale?.35:1;clip(W*this.reveal+(this.reveal===1?6:0));
  ctx.lineCap=ctx.lineJoin='round';ctx.lineWidth=1;ctx.strokeStyle=css(this.el,'--line-strong');ctx.setLineDash([1,5]);path([[0,this.top(this.baseY)],[W,this.top(this.baseY)]]);ctx.stroke();ctx.setLineDash([]);
  const fade=ctx.createLinearGradient(0,24,0,bottom);fade.addColorStop(0,ink(tint,.16));fade.addColorStop(1,ink(tint,0));path([...pts,[W,bottom],[0,bottom]]);ctx.fillStyle=fade;ctx.fill();
  ctx.lineWidth=2.5;ctx.strokeStyle=ink(tint,reading?.28:1);path(pts);ctx.stroke();
  if(reading){clip(reading.x);ctx.strokeStyle=ink(tint);path(pts);ctx.stroke()}
  const ready=(this.settled||this.steady)&&!stale&&!reading;
  if(ready)for(const m of this.marks()){const y=m.y+(m.buy?21:-21);ctx.lineWidth=1;ctx.strokeStyle=ctx.fillStyle=css(this.el,m.buy?'--up':'--down');path([[m.x,m.y],[m.x,y]]);ctx.stroke();ctx.beginPath();ctx.arc(m.x,y,9.5,0,7);ctx.fill();ctx.fillStyle='#fff';ctx.font='500 12px '+family;text(m.buy?'買':'賣',m.x,y+.5,'center','middle')}
  ctx.restore();
  // 最高、最低的文字，最新的點，手指的直線
  for(const k of ['high','low']){
   const el=this[k],[i,price]=view[k],y=this.top(view.y(price));el.hidden=!ready;if(!ready)continue;
   el.textContent=`${this.pref.preset==='all'?'歷史':''}${k==='high'?'最高':'最低'} ${price.toFixed(2)}`;const wide=el.offsetWidth;
   el.style.transform=`translate(${Math.round(Math.max(4,Math.min(W-wide-4,i/n*W-wide/2)))}px,${Math.round(k==='low'?Math.min(h-38,y+5):Math.max(2,y-20))}px)`}
  const {dot,hair}=this;dot.hidden=stale||this.reveal<1||!!reading;hair.hidden=!reading;dot.style.color=hair.style.color=ink(tint);dot.style.transform=`translate(${pts.at(-1).join('px,')}px)`;
  if(reading){hair.style.transform=`translateX(${reading.x}px)`;hair.style.setProperty('--y',reading.y+'px')}}
 /** 自己買賣過的地方。 */
 marks(){const {bars,v,y}=this.view,out=new Map();for(const t of this.trades){const at=toChart(t.created_at),i=bars.findLastIndex(b=>b.time<=at);if(i>=0)out.set(i+t.side,{x:i/(v.length-1)*this.width(),y:this.top(y(v[i])),buy:buying(t.side)})}return [...out.values()]}
 /** 手指下的那一刻（0 最左、1 最右）；null 是放開。 */
 read(part){
  if(part===null||!this.view||this.drawnKey!==this.key()){if(this.reading){this.reading=null;this.note.hidden=true;this.draw();this.onread?.(null)}return}
  const {bars,v,y,base}=this.view,i=Math.round(Math.max(0,Math.min(1,part))*(v.length-1)),b=bars[i],news=this.events.find(e=>toChart(e.at)>=b.time&&toChart(e.at)<b.time+this.interval);
  this.reading={i,x:i/(v.length-1)*this.width(),y:this.top(y(v[i]))};this.draw();this.note.hidden=!news;this.note.textContent=news?.title||'';
  this.onread?.({price:v[i],change:(v[i]/base-1)*100,difference:v[i]-base,when:chartTime(b.time,{month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit'})})}
 /** 這個範圍的漲跌，顯示在大數字下面。 */
 summary(){const v=this.view;return v&&this.drawnKey===this.key()?{change:v.change,difference:v.last-v.base,when:SPOKEN[this.pref.preset]}:null}
}
