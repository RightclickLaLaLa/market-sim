'use strict';
/* A round on the player's phone (2026-12-08): the bar under the top bar with the time left and the own place, the
   beginning, and the result on a podium. And the line of the player's total in 我的. */
const wallMs=()=>marketMs()-(state?.clock?.ahead_seconds||0)*1000;
const myRound=r=>r?.standings.find(x=>x.is_me);
let roundSeen=null,roundSecond=null;
const keptRound=()=>{try{return Number(sessionStorage.getItem('tide-round'))||null}catch{return null}},keepRound=id=>{try{sessionStorage.setItem('tide-round',id)}catch{}};

function renderRound(){
 const r=state?.round,now=roundNow(r,wallMs()),bar=$('#round-bar');bar.hidden=!now||now.phase==='over';document.body.toggleAttribute('data-racing',!bar.hidden);
 if(!r){roundSeen=null;return}
 if(!bar.hidden){const me=myRound(r);bar.dataset.last=String(now.phase==='running'&&now.left<=10);bar.style.setProperty('--left',now.part);
  morph(bar,`<span class="round-name">第 ${r.number} 局</span><strong data-plain="1" data-roll="${now.phase==='counting'?'算成績…':clockText(now.left)}"></strong><span class="round-me">${me?`第 ${me.place} 名 ${signed(me.return_pct)}`:state.user?'還沒出手':''}</span>`)}
 if(now.phase==='running'){
  if(roundSeen!==r.id&&keptRound()!==r.id){notify(`第 ${r.number} 局開始！${Math.round(now.left/60)||1} 分鐘內賺最多的人贏`,{tone:'won'});buzz([20,60,20])}
  roundSeen=r.id;keepRound(r.id);if(now.left<=5&&now.left!==roundSecond)buzz(12);roundSecond=now.left}
 // The result opens for everyone who was here during the round, once, and never over a trade.
 if(now.phase==='over'&&keptRound()===r.id&&!document.querySelector('dialog[open]')&&!document.hidden){keepRound(0);showPodium(r)}
}
setInterval(()=>{if(typeof state!=='undefined'&&state&&!document.hidden)renderRound()},250);

function showPodium(r){
 const me=myRound(r);if(!r.standings.length){notify(`第 ${r.number} 局結束，這一局沒有人買賣。`);return}
 $('#podium-title').textContent=`第 ${r.number} 局結束`;
 $('#podium-body').innerHTML=podiumHTML(r.standings)+`<p class="podium-me">${me?me.place===1?'<b>你是冠軍！</b>':`你第 <b>${me.place}</b> 名`:'這一局你還沒出手'}${me?`<span>${me.profit_cents<0?'賠':'賺'} ${dollars(Math.abs(me.profit_cents))}，${r.standings.length} 個人參加</span>`:'<span>下一局買一家公司試試</span>'}</p>`;
 showDialog('#podium-dialog');$('#podium-title').focus({preventScroll:true});buzz(me?.place===1?[30,60,30,60,80]:[20,50,20]);
}

/** Administrators start a round from the phone; the big screen follows. */
function roundControls(){
 const r=state.round,now=roundNow(r,wallMs()),on=now?.phase==='running';
 return `<b>${on?`第 ${r.number} 局：${clockText(now.left)}`:'比一局'}<small>${on?'時間到自動公布名次':'大家從 0% 開始，賺最多的贏'}</small></b>${on?'<button type="button" data-round="0">提早結束</button>':[3,5].map(m=>`<button type="button" class="primary" data-round="${m}">${m} 分鐘</button>`).join('')}`}
async function setRound(minutes){if(busy)return;busy=true;renderAdminNews();$('#admin-news-error').textContent='';
 try{await api({action:'admin_set_round',minutes:minutes||null});await refreshAfterWrite()}catch(e){$('#admin-news-error').textContent=e.message}finally{busy=false;updateConnection();renderAdminNews()}}

/* The line of the player's total */
const lines={};let lineRange='today',lineAsked=0,lineRead=null;
async function loadLine(force=false){
 if(!state?.portfolio||document.body.dataset.page!=='portfolio'||!force&&Date.now()-lineAsked<15000)return;lineAsked=Date.now();const range=lineRange;
 try{const r=await fetch('game-api.php?'+new URLSearchParams({resource:'equity',range}),{cache:'no-store',signal:AbortSignal.timeout(8000)}),d=await r.json();if(!r.ok||!Array.isArray(d.points))return;lines[range]=d.points;render()}catch{}}
/** Where each point is in a box of 1 by 1. The newest point is the total on screen, so the line ends at the number above it. */
function linePoints(p){
 const kept=lines[lineRange];if(!kept?.length)return null;
 const list=kept.filter(x=>x[0]*1000<marketMs()-2000);if(state.leaderboard.find(r=>r.is_me)?.joined_today&&list.length)list.unshift([list[0][0]-15,p.invested_cents]);list.push([marketMs()/1000,p.equity_cents]);if(list.length<3)return null;
 const from=list[0][0],span=Math.max(1,list.at(-1)[0]-from),v=list.map(x=>x[1]),high=Math.max(...v),low=Math.min(...v),mid=(high+low)/2,half=Math.max((high-low)/2,mid*.0015);
 return list.map(([t,e])=>({t,e,x:(t-from)/span,y:.5-(e-mid)/half*.46}))}
function lineHTML(p){
 const pts=linePoints(p),today=state.leaderboard.find(r=>r.is_me)?.joined_today;loadLine();if(!pts)return '<div class="my-line empty-line"></div>';
 const at=lineRead===null?null:nearest(pts,lineRead),up=pts.at(-1).e>=pts[0].e,d=pts.map(q=>`${(q.x*600).toFixed(1)} ${(q.y*150).toFixed(1)}`).join('L'),end=at||pts.at(-1);
 return `<div class="my-line ${up?'up':'down'}" data-css="--x:${(end.x*100).toFixed(2)}%;--y:${(end.y*100).toFixed(2)}%"><svg viewBox="0 0 600 150" preserveAspectRatio="none" role="img" aria-label="我的總資產走勢"><path class="base" d="M0 ${(pts[0].y*150).toFixed(1)}H600"/><path class="area" d="M${d}V150H0Z"/><path class="line" pathLength="1" d="M${d}"/></svg><i class="${at?'reading':''}"></i></div>${today?'':segments('line',lineRange,[['today','今天'],['all','全部']])}`}
const nearest=(pts,x)=>pts.reduce((a,b)=>Math.abs(b.x-x)<Math.abs(a.x-x)?b:a);
/** The total at the moment under the finger, for the number above the line. */
function lineMoment(p){if(lineRead===null)return null;const pts=linePoints(p);return pts&&nearest(pts,lineRead)}
{const at=e=>{const box=e.target.closest?.('.my-line');if(!box||!state?.portfolio)return;const r=box.getBoundingClientRect();lineRead=Math.max(0,Math.min(1,(e.clientX-r.left)/r.width));renderAccount()},off=()=>{if(lineRead!==null){lineRead=null;renderAccount()}};
 $('#portfolio-content').addEventListener('pointerdown',at);$('#portfolio-content').addEventListener('pointermove',at);for(const t of ['pointerleave','pointerup','pointercancel'])$('#portfolio-content').addEventListener(t,off)}
function renderAccount(){if(simpleMode)morph($('#portfolio-content'),simpleAccount(state.portfolio,state))}

document.addEventListener('click',e=>{
 const round=e.target.closest('[data-round]');if(round){setRound(Number(round.dataset.round));return}
 const line=e.target.closest('[data-line]');if(line){lineRange=line.dataset.line;loadLine(true);render();return}
 if(e.target.closest('#podium-all')){$('#podium-dialog').close();rankingScope='round';visit('#leaderboard')}
});
