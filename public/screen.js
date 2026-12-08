'use strict';
/* The big screen (screen.php). Three scenes: lobby (scan to join, and the players float in), race (countdown, map, ranking)
   and over (the podium). The map and the code stay on screen and glide to their place in the next scene. */
let data=null,got=0,server=0,players=[],avatars={},feed=[],scene='lobby',failed=false,flash=null,known=null,shownTrade=0;
const wall=()=>server+(Date.now()-got),yuan=c=>'$'+Math.round(c/100).toLocaleString('zh-TW');
const ask=async q=>{const r=await fetch('game-api.php?'+q,{credentials:'omit',cache:'no-store',signal:AbortSignal.timeout(8000)});if(!r.ok)throw new Error(r.status);return r.json()};

/** One path for all dark modules, so the code stays sharp at any size. */
(()=>{const url=new URL('./',location.href).href,q=qrcode(0,'M');q.addData(url);q.make();const n=q.getModuleCount();let d='';for(let y=0;y<n;y++)for(let x=0;x<n;x++)if(q.isDark(y,x))d+=`M${x} ${y}h1v1h-1z`;
 $('#qr').innerHTML=`<svg viewBox="-2 -2 ${n+4} ${n+4}" shape-rendering="crispEdges"><path d="${d}"/></svg>`;$('#address').textContent=url.replace(/^https?:\/\/|\/$/g,'')})();

function draw(){
 if(!data)return;const r=data.round,now=roundNow(r,wall()),next=!now?'lobby':now.phase==='over'?'over':'race';
 if(next!==scene){scene=next;move(()=>{document.body.dataset.scene=next;paintAll(r,now)},{way:'scene'})}else paintAll(r,now)}
function paintAll(r,now){
 const ix=data.market_index,v=(ix?.day_change_bps||0)/100;
 morph($('#head'),scene==='lobby'?`<h1 data-key="lobby">給你 10 萬元，<br>你會買哪一家？</h1><p data-key="how">拿出手機掃描就能玩</p>`
  :scene==='race'?`<h1 data-key="race">第 ${r.number} 局</h1><strong data-key="clock" id="clock" data-plain="1" class="${now.phase==='running'&&!now.manual&&now.left<=10?'last':''}" data-roll="${now.phase==='counting'?'算成績…':clockText(now.manual?now.elapsed:now.left)}"></strong><span data-key="index">大盤 ${signed(v)}</span>`
  :`<h1 data-key="over">第 ${r.number} 局結束</h1>`);
 const box=$('#map').getBoundingClientRect();if(box.width)morph($('#map'),tilesHTML(data.companies,Math.round(box.width/unit()),Math.round(box.height/unit())));
 if(scene==='race')glide($('#race'),()=>morph($('#standings'),r.standings.length?r.standings.slice(0,9).map(row).join(''):'<li class="wait">買一家公司，名字就會出現在這裡</li>'));
 // The podium is drawn once, so that it rises once.
 if(scene==='over'&&$('#result').dataset.round!==String(r.id)){$('#result').dataset.round=r.id;$('#result').innerHTML=r.standings.length?podiumHTML(r.standings)+(r.standings.length>3?`<ol class="holders" start="4">${r.standings.slice(3,10).map(row).join('')}</ol>`:''):'<p>這一局沒有人買賣</p>'}
 if(scene==='lobby'){morph($('#count'),players.length?`已經有 <b data-plain="1" data-roll="${players.length}"></b> 人在玩`:'等第一個人加入');const list=players.slice(-44).reverse();morph($('#players'),list.map(n=>`<li data-key="${esc(n)}">${face(n,avatars[n])}${esc(n)}</li>`).join(''));document.body.style.setProperty('--tide',Math.min(1,players.length/30))}
 ticker()}
/** Pixels per layout pixel: the page scales with the projector, and the map's rules about small tiles with it. */
const unit=()=>parseFloat(getComputedStyle(document.documentElement).fontSize)/16;
const row=x=>`<li data-key="${esc(x.name)}"><b class="place p${x.place}">${x.place}</b>${face(x.name,x.avatar)}<span>${esc(x.name)}</span>${signed(x.return_pct)}</li>`;

/** One line at the bottom: news for ten seconds, otherwise what someone just did. */
function ticker(){
 const el=$('#ticker'),events=data.events||[],fresh=known?events.filter(e=>!known.has(e.id)&&e.sentiment!=='neutral'):[];known=new Set(events.map(e=>e.id));
 if(fresh.length)flash={e:fresh[0],until:Date.now()+10000};if(flash&&Date.now()>flash.until)flash=null;
 el.dataset.tone=failed?'':flash?flash.e.sentiment:'';
 if(failed){morph(el,'<span data-key="off">連線中斷，正在重試</span>');return}
 if(flash){morph(el,`<span data-key="${esc(flash.e.id)}">${flash.e.sentiment==='positive'?'▲':'▼'} ${esc(flash.e.title)}</span>`);return}
 // Trades one after another, each for at least two seconds.
 if(Date.now()-shownTrade<2000)return;const last=Number(el.dataset.trade||0),waiting=feed.filter(a=>a.id>last),a=waiting.at(-1)||(el.textContent&&el.dataset.trade?null:feed[0]);if(!a){if(!feed.length)morph(el,'');return}
 shownTrade=Date.now();el.dataset.trade=a.id;const buy=['buy','cover'].includes(a.side);morph(el,`<span data-key="t${a.id}">${face(a.name,a.avatar)} ${esc(a.name)} <b class="${buy?'up':'down'}">${{buy:'買了',sell:'賣了',short:'放空',cover:'買回'}[a.side]}</b> ${esc(a.company)} ${yuan(a.amount_cents)}</span>`)}

async function poll(){try{const d=await ask('view=lite');data=d;got=Date.now();server=Date.parse(d.server_time)-(d.clock?.ahead_seconds||0)*1000;failed=false}catch{failed=true}draw()}
async function people(){try{if(scene==='lobby'){const r=await ask('resource=players');players=r.players||[];avatars=r.avatars||{}}}catch{}}
async function trades(){try{feed=(await ask('resource=insight&symbol=TIDE')).activity||[]}catch{}}
Promise.all([people(),trades()]).then(poll);setInterval(poll,1000);setInterval(people,2000);setInterval(trades,3000);
// The seconds turn between polls too.
setInterval(()=>{if(scene==='race')draw()},200);addEventListener('resize',()=>draw());
$('#full').onclick=()=>document.fullscreenElement?document.exitFullscreen():document.documentElement.requestFullscreen();
let idle;addEventListener('pointermove',()=>{document.body.dataset.hand='';clearTimeout(idle);idle=setTimeout(()=>delete document.body.dataset.hand,2500)});
