'use strict';
/* 玩家手機上的「比一局」：頂端的倒數與名次、結束時的頒獎台。還有「我的」裡的總資產走勢線。 */
const myRound=r=>r?.standings.find(x=>x.is_me);
let roundSecond=null;
const keptRound=()=>{try{return Number(sessionStorage.getItem('tide-round'))}catch{return 0}}, keepRound=id=>{try{sessionStorage.setItem('tide-round',id)}catch{}}; // 這台裝置參加過的局

function renderRound(){
 const r=state.round,now=roundNow(r,wallMs()),bar=$('#round-bar'),me=myRound(r);
 bar.hidden=!now||now.phase==='over';document.body.toggleAttribute('data-racing',!bar.hidden);
 if(!r)return;
 if(!bar.hidden){
  bar.dataset.last=lastSeconds(now);bar.style.setProperty('--left',now.part);
  morph(bar,`<span class="round-name">第 ${r.number} 局</span><strong data-plain="1" data-roll="${roundClock(now)}"></strong><span class="round-me">${me?`第 ${me.place} 名 ${signed(me.return_pct)}`:state.user?'還沒出手':''}</span>`)}
 if(now.phase==='running'){
  if(keptRound()!==r.id){keepRound(r.id);buzz([20,60,20]);notify(`第 ${r.number} 局開始！${now.manual?'':`${Math.round(now.left/60)||1} 分鐘內`}賺最多的人贏`,{tone:'won'})}
  if(!now.manual&&now.left<=5&&now.left!==roundSecond)buzz(12);roundSecond=now.left}
 if(now.phase==='over'&&keptRound()===r.id&&!document.hidden&&!$('dialog[open]')){keepRound(0);showPodium(r,me)}} // 只給在場的人看一次，而且不會蓋住下單
setInterval(()=>{if(state&&!document.hidden)renderRound()},250);
function showPodium(r,me){
 const n=r.standings.length;if(!n){notify(`第 ${r.number} 局結束，這一局沒有人買賣。`);return}
 $('#podium-title').textContent=`第 ${r.number} 局結束`;
 $('#podium-body').innerHTML=podiumHTML(r.standings)+`<p class="podium-me">${me?`${me.place===1?'<b>你是冠軍！</b>':`你第 <b>${me.place}</b> 名`}<span>${me.profit_cents<0?'賠':'賺'} ${dollars(Math.abs(me.profit_cents))}，${n} 個人參加</span>`:'這一局你還沒出手<span>下一局買一家公司試試</span>'}</p><p class="fine">結算會參考最後 2 分鐘的均價，最後一刻拉抬股價不算數。</p>`;
 $('#podium-dialog').showModal();$('#podium-title').focus({preventScroll:true});buzz(me?.place===1?[30,60,30,60,80]:[20,50,20])}
on('#podium-all',()=>{$('#podium-dialog').close();rankingScope='round';visit('#leaderboard')});

/* ---- 總資產走勢線 ---- */
const lines={};let lineRange='today',lineAsked=0,lineRead=null; // lineRead：手指指到的位置，0 最左、1 最右
async function loadLine(force=false){
 if(!force&&Date.now()-lineAsked<15000||document.body.dataset.page!=='portfolio')return;lineAsked=Date.now();const range=lineRange;
 try{lines[range]=(await server({resource:'equity',range})).points;render()}catch{}}
const joinedToday=()=>state.leaderboard.find(r=>r.is_me)?.joined_today;
/** 每個點在 1×1 方框裡的位置。最後一點就是上面顯示的總資產。 */
function linePoints(p){
 const list=(lines[lineRange]||[]).filter(x=>x[0]*1000<marketMs()-2000);if(!list.length)return null;
 if(joinedToday())list.unshift([list[0][0]-15,p.invested_cents]);
 list.push([marketMs()/1000,p.equity_cents]);if(list.length<3)return null;
 const from=list[0][0],span=Math.max(1,list.at(-1)[0]-from),v=list.map(x=>x[1]),high=Math.max(...v),low=Math.min(...v),mid=(high+low)/2,half=Math.max((high-low)/2,mid*.0015)/.92;
 return Object.assign(list.map(([t,e])=>({t,e,x:(t-from)/span,y:.5-(e-mid)/half*.5})),{scale:[mid+half,mid,mid-half]})}
/** 手指指到的那一點。 */
function lineMoment(p){const pts=lineRead===null?null:linePoints(p);return pts&&pts.reduce((a,b)=>Math.abs(b.x-lineRead)<Math.abs(a.x-lineRead)?b:a)}
function lineHTML(p){
 const pts=linePoints(p);loadLine();if(!pts)return '<div class="my-line empty-line"></div>';
 const at=lineMoment(p),first=pts[0],last=pts.at(-1),end=at||last,d=pts.map(q=>`${(q.x*600).toFixed(1)} ${(q.y*150).toFixed(1)}`).join('L'),spans=list=>list.map(x=>`<span>${x}</span>`).join('');
 const when=q=>lineRange==='all'?shortTime(q.t).split(' ')[0]:time(q.t*1000,{hour:'2-digit',minute:'2-digit'});
 return `<div class="my-line-wrap"><div class="my-line-row"><div class="my-line ${last.e>=first.e?'up':'down'}" data-css="--x:${(end.x*100).toFixed(2)}%;--y:${(end.y*100).toFixed(2)}%"><svg viewBox="0 0 600 150" preserveAspectRatio="none" role="img" aria-label="我的總資產走勢"><path class="base" d="M0 ${(first.y*150).toFixed(1)}H600"/><path class="area" d="M${d}V150H0Z"/><path class="line" d="M${d}"/></svg><i class="${at?'reading':''}"></i></div><div class="my-line-y" aria-hidden="true">${spans(pts.scale.map(dollars))}</div></div><div class="my-line-x" aria-hidden="true">${spans([first,pts[Math.floor(pts.length/2)],last].map(when))}</div></div>${joinedToday()?'':segments('line',lineRange,[['today','今天'],['all','全部']])}`}
for(const type of ['pointerdown','pointermove','pointerleave','pointerup','pointercancel'])$('#portfolio-content').addEventListener(type,e=>{
 const box=/down|move/.test(type)&&e.target.closest('.my-line'),r=box&&box.getBoundingClientRect(),next=box?Math.max(0,Math.min(1,(e.clientX-r.left)/r.width)):null;
 if(next!==lineRead&&state?.portfolio&&simpleMode){lineRead=next;renderAccount()}});
on('[data-line]',b=>{lineRange=b.dataset.line;loadLine(true);render()});
