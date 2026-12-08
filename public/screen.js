'use strict';
/* 大螢幕（screen.php），有三個場景：lobby 掃 QR code 加入、race 倒數和排名、over 頒獎台。
   地圖和 QR code 一直在畫面上，換場景時滑到新的位置。 */
let data=null, got=0, players=[], avatars={}, feed=[], scene='lobby', failed=false, flash=null, known=null, shownTrade=0;
const ask=q=>server(q,{credentials:'omit'});
const unit=()=>parseFloat(getComputedStyle(document.documentElement).fontSize)/16; // 投影機越大，字和格子跟著放大
const row=x=>`<li data-key="${esc(x.name)}"><b class="place p${x.place}">${x.place}</b>${face(x.name,x.avatar)}<span>${esc(x.name)}</span>${signed(x.return_pct)}</li>`;

{ // QR code：把黑格子畫成一條 SVG 路徑，放多大都清楚
 const url=new URL('./',location.href).href,q=qrcode(0,'M');q.addData(url);q.make();const n=q.getModuleCount();let d='';
 for(let y=0;y<n;y++)for(let x=0;x<n;x++)if(q.isDark(y,x))d+=`M${x} ${y}h1v1h-1z`;
 $('#qr').innerHTML=`<svg viewBox="-2 -2 ${n+4} ${n+4}" shape-rendering="crispEdges"><path d="${d}"/></svg>`;$('#address').textContent=url.replace(/^https?:\/\/|\/$/g,'')}

function draw(){
 if(!data)return;
 const r=data.round,now=roundNow(r,Date.parse(data.server_time)-(data.clock?.ahead_seconds||0)*1000+Date.now()-got),next=!now?'lobby':now.phase==='over'?'over':'race';
 if(next===scene)return drawScene(r,now);
 scene=next;move(()=>{document.body.dataset.scene=next;drawScene(r,now)},{way:'scene'})}
function drawScene(r,now){
 morph($('#head'),{lobby:()=>`<h1 data-key="lobby">給你 10 萬元，<br>你會買哪一家？</h1><p data-key="how">拿出手機掃描就能玩</p>`,
  race:()=>`<h1 data-key="race">第 ${r.number} 局</h1><strong data-key="clock" id="clock" data-plain="1" class="${lastSeconds(now)?'last':''}" data-roll="${roundClock(now)}"></strong><span data-key="index">大盤 ${signed((data.market_index?.day_change_bps||0)/100)}</span>`,
  over:()=>`<h1 data-key="over">第 ${r.number} 局結束</h1>`}[scene]());
 const box=$('#map').getBoundingClientRect(),result=$('#result');if(box.width)morph($('#map'),tilesHTML(data.companies,Math.round(box.width/unit()),Math.round(box.height/unit())));
 if(scene==='race')glide($('#race'),()=>morph($('#standings'),r.standings.slice(0,9).map(row).join('')||'<li class="wait">買一家公司，名字就會出現在這裡</li>'));
 if(scene==='over'&&result.dataset.round!=r.id){ // 頒獎台只畫一次，才只升起一次
  result.dataset.round=r.id;result.innerHTML=r.standings.length?podiumHTML(r.standings)+(r.standings.length>3?`<ol class="holders" start="4">${r.standings.slice(3,10).map(row).join('')}</ol>`:''):'<p>這一局沒有人買賣</p>'}
 if(scene==='lobby'){
  morph($('#count'),players.length?`已經有 <b data-plain="1" data-roll="${players.length}"></b> 人在玩`:'等第一個人加入');
  morph($('#players'),players.slice(-44).reverse().map(n=>`<li data-key="${esc(n)}">${face(n,avatars[n])}${esc(n)}</li>`).join(''));document.body.style.setProperty('--tide',Math.min(1,players.length/30))}
 ticker()}

/** 最下面一行：有新消息就顯示 10 秒，平常輪流顯示誰買賣了什麼，每筆至少 2 秒。 */
function ticker(){
 const el=$('#ticker'),events=data.events||[],fresh=known&&events.find(e=>!known.has(e.id)&&e.sentiment!=='neutral');known=new Set(events.map(e=>e.id));
 if(fresh)flash={e:fresh,until:Date.now()+10000};if(flash&&Date.now()>flash.until)flash=null;
 el.dataset.tone=!failed&&flash?flash.e.sentiment:'';
 if(failed)return morph(el,'<span data-key="off">連線中斷，正在重試</span>');
 if(flash)return morph(el,`<span data-key="${esc(flash.e.id)}">${flash.e.sentiment==='positive'?'▲':'▼'} ${esc(flash.e.title)}</span>`);
 if(Date.now()-shownTrade<2000)return;
 const a=feed.filter(x=>x.id>Number(el.dataset.trade||0)).at(-1)||feed[0];if(!a)return morph(el,'');
 shownTrade=Date.now();el.dataset.trade=a.id;morph(el,`<span data-key="t${a.id}">${face(a.name,a.avatar)} ${esc(a.name)} <b class="${buying(a.side)?'up':'down'}">${{buy:'買了',sell:'賣了',short:'放空',cover:'買回'}[a.side]}</b> ${esc(a.company)} $${count(Math.round(a.amount_cents/100))}</span>`)}

async function poll(){try{data=await ask({view:'lite'});got=Date.now();failed=false}catch{failed=true}draw()}
async function people(){if(scene==='lobby')try{({players=[],avatars={}}=await ask({resource:'players'}))}catch{}}
async function trades(){try{feed=(await ask({resource:'insight',symbol:'TIDE'})).activity||[]}catch{}}
Promise.all([people(),trades()]).then(poll);setInterval(poll,1000);setInterval(people,2000);setInterval(trades,3000);
setInterval(()=>{if(scene==='race')draw()},200);addEventListener('resize',draw); // 倒數的秒數不等伺服器
$('#full').onclick=()=>document.fullscreenElement?document.exitFullscreen():document.documentElement.requestFullscreen();
let idle;addEventListener('pointermove',()=>{document.body.dataset.hand='';clearTimeout(idle);idle=setTimeout(()=>delete document.body.dataset.hand,2500)}); // 滑鼠不動就藏起來
