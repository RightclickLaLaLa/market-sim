'use strict';
/* 網站（index.php）和大螢幕（screen.php）共用的小工具：取資料、格式、頭像、股票地圖、頒獎台。 */
const $=s=>document.querySelector(s), $$=s=>[...document.querySelectorAll(s)];
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>'&#'+c.charCodeAt()+';'); // 顯示使用者寫的字之前一定要經過這裡
const count=v=>Number(v||0).toLocaleString('zh-TW');
const tone=(v,zero='')=>v>0?'up':v<0?'down':zero; // 漲紅跌綠
const signed=v=>`<b class="${tone(v,'flat')}">${v>0?'+':''}${v.toFixed(2)}%</b>`;
/** 點到 selector 的元素就執行 fn；之後才畫出來的元素也算。 */
const on=(selector,fn)=>document.addEventListener('click',e=>{const b=e.target.closest(selector);if(b&&!b.disabled)fn(b,e)});

/* ---- 格式 ---- */
const money=c=>'NT$ '+((c||0)/100).toLocaleString('zh-TW',{minimumFractionDigits:2,maximumFractionDigits:2}), price2=c=>((c??0)/100).toFixed(2);
const pct=v=>(v>=0?'+':'')+Number(v||0).toFixed(2)+'%', change=v=>`<span class="${tone(v,'flat')}">${v?(v>0?'▲ ':'▼ ')+pct(v):'平盤 0.00%'}</span>`;
const date=t=>t?new Date(t).toLocaleString('zh-TW',{hour12:false,timeZone:'Asia/Taipei'}):'—', time=(t,o={})=>new Date(t).toLocaleTimeString('zh-TW',{hour12:false,timeZone:'Asia/Taipei',...o});
const sideName={buy:'買進',sell:'賣出',short:'放空',cover:'買回'}, tifName={ROD:'ROD 當日有效',IOC:'IOC 立即成交否則取消',FOK:'FOK 全部成交否則取消'};
const buying=side=>side==='buy'||side==='cover', opening=side=>side==='buy'||side==='short'; // 買的方向；會用到現金的方向
/** 表格：heads 是欄名，rows 是每列的格子（已處理好的 HTML）；沒有資料就顯示 empty；kind(i) 是第 i 列的 class。 */
const table=(heads,rows,empty='沒有資料。',kind=()=>'')=>rows.length?`<div class="table-wrap"><table><thead><tr>${heads.map(h=>`<th scope="col">${h}</th>`).join('')}</tr></thead><tbody>${rows.map((r,i)=>`<tr class="${kind(i)}">${r.map(x=>`<td>${x??'—'}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`:`<p class="empty">${empty}</p>`;
const pairs=(list,tag=['dt','dd'])=>list.map(([a,b])=>`<div><${tag[0]}>${a}</${tag[0]}><${tag[1]}>${b}</${tag[1]}></div>`).join('');

/** 向伺服器要資料。錯誤帶 uncertain 表示「不知道有沒有送到」，下單時要用同一個編號重試。 */
async function server(query,options={},url='game-api.php'){
 let r,d;
 try{r=await fetch(url+(query?'?'+new URLSearchParams(query):''),{cache:'no-store',signal:AbortSignal.timeout(12000),...options});d=await r.json()}
 catch(e){throw Object.assign(new Error('連線中斷了，檢查網路後再試一次。'),{uncertain:true,aborted:e.name==='AbortError'})}
 if(!r.ok||d.error)throw Object.assign(new Error(d.error||'現在沒辦法完成，等一下再試。'),{uncertain:r.status>=500,status:r.status});
 return d}
const csrf=()=>({'X-CSRF-Token':$('meta[name="csrf-token"]').content});
const post=payload=>server('',{method:'POST',headers:{'Content-Type':'application/json',...csrf()},body:JSON.stringify(payload)});

/** 頭像：預設圖片、自己上傳的圖片，或名字的第一個字。 */
const AVATARS=[['classic','帥哥','classic.jpg'],['didi','弟弟','didi.jpg'],['gege','哥哥','gege.jpg'],['gushen','股神','gushen.jpg'],['laoren','老人','laoren.jpg'],['firefly','流螢','firefly.jpg'],['aha2','啊哈★','aha2.jpg'],['claude','Claude','claude.svg'],['needmoney','我需要錢','needmoney.jpg'],['pray','拜託漲','pray.jpg']];
/** 顯示用英文代號（若未設 ticker 就用 symbol）。 */
const symTag=x=>{const s=typeof x==='string'?x:x?.symbol||'';return esc((typeof x==='object'&&x?.ticker)||state?.companies?.find(c=>c.symbol===s)?.ticker||s)};
function face(name,avatar){
 const [kind,id]=(avatar||'').split(':'),file=kind==='p'&&AVATARS.find(a=>a[0]===id)?.[2],url=file?'avatars/presets/'+file:kind==='u'?'avatar.php?id='+id:'';
 if(url)return `<img class="face" src="${esc(url)}" alt="" loading="lazy">`;
 const color=[...name].reduce((h,ch)=>(h*31+ch.codePointAt())%6,0);
 return `<i class="face f${color}" aria-hidden="true">${esc([...name][0]||'?')}</i>`}

/** 股票地圖的排法（treemap）：公司越大，格子越大。只在公司或畫面大小改變時重排，格子才不會一直跳。 */
let mapBoxes=null,mapFor='';
function mapLayout(companies,w,h){
 const key=companies.map(c=>c.symbol).join()+w+'x'+h;if(mapFor===key)return mapBoxes;mapFor=key;
 const size=companies.map(c=>Math.max(1,c.market_cap_cents||1)**.58),sum=list=>list.reduce((a,b)=>a+b,0),least=(w<500?.52:.35)*sum(size)/size.length; // 保留大小層次，同時讓手機版小盤股仍清楚可讀
 const big=size.map(v=>Math.max(v,least)),items=companies.map((c,i)=>({s:c.symbol,a:big[i]/sum(big)*w*h})).sort((a,b)=>b.a-a.a),out={};
 let x=0,y=0,cw=w,ch=h,row=[];
 const area=r=>sum(r.map(i=>i.a)),worst=(r,side)=>{const t=(area(r)/side)**2;return Math.max(...r.map(i=>Math.max(t/i.a,i.a/t)))}; // 最不像正方形的那一格
 const place=()=>{
  const wide=cw>=ch,t=area(row)/(wide?ch:cw);let p=0;
  for(const i of row){const l=i.a/t;out[i.s]=(wide?[x,y+p,t,l]:[x+p,y,l,t]).map((v,k)=>v/(k%2?h:w)*100);p+=l}
  if(wide){x+=t;cw-=t}else{y+=t;ch-=t}row=[]};
 for(const i of items){const side=Math.min(cw,ch);if(row.length&&worst([...row,i],side)>worst(row,side))place();row.push(i)}
 place();return mapBoxes=out}
/** 15 分鐘走勢小折線（SVG）。 */
function sparkHTML(points){
 if(!points||points.length<2)return '';
 const lo=Math.min(...points),hi=Math.max(...points),span=hi-lo||1,n=points.length-1;
 const pts=points.map((p,i)=>`${(i*100/n).toFixed(1)},${(28-(p-lo)/span*24).toFixed(1)}`).join(' ');
 return `<svg class="tile-spark" viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true"><polygon points="0,32 ${pts} 100,32"/><polyline points="${pts}"/></svg>`}
/** 地圖的格子。以近 15 分鐘漲跌上色並畫出 15 分鐘走勢線；held/shorted 分別是玩家做多／放空的股票。 */
function tilesHTML(companies,w,h,held=new Set(),shorted=new Set()){
 const at=mapLayout(companies,w,h);
 return companies.map(c=>{
  const v=c.change_15m_bps??c.day_change_bps??0,[x,y,tw,th]=at[c.symbol],small=tw/100*w<84||th/100*h<70?'small':'',low=th/100*h<100?'low':'',heat=v?Math.round(40+Math.min(1,Math.abs(v)/300)*60):0;
  const badge=held.has(c.symbol)?'<i>持有</i>':shorted.has(c.symbol)?'<i class="short-badge">放空</i>':'';
  return `<button type="button" class="tile ${v>0?'rose':v<0?'fell':''} ${small} ${low}" data-key="${esc(c.symbol)}" data-tile="${esc(c.symbol)}" data-css="left:${x.toFixed(2)}%;top:${y.toFixed(2)}%;width:${tw.toFixed(2)}%;height:${th.toFixed(2)}%;--heat:${heat}%"><span>${sparkHTML(c.spark_15m)}<b>${esc(c.name)}</b><em>${v>0?'+':''}${(v/100).toFixed(2)}%<small>15分</small></em>${badge}</span></button>`}).join('')}

/** 一局的狀態：running 進行中、counting 算成績、over 結束。ms 是伺服器現在的時間。 */
function roundNow(r,ms){
 if(!r)return null;
 const start=Date.parse(r.starts_at),end=Date.parse(r.ends_at),left=Math.max(0,Math.ceil((end-ms)/1000)),manual=!!r.manual;
 return {left,manual,elapsed:Math.max(0,Math.floor((ms-start)/1000)),phase:r.finished?'over':left?'running':'counting',part:manual?1:left*1000/Math.max(1,end-start)}}
const roundClock=now=>{const s=now.manual?now.elapsed:now.left;return now.phase==='counting'?'算成績…':Math.floor(s/60)+':'+String(s%60).padStart(2,'0')};
const lastSeconds=now=>now.phase==='running'&&!now.manual&&now.left<=10;
/** 頒獎台：前三名，第三名先升起，冠軍最後。 */
const podiumHTML=standings=>`<ol class="podium">${[1,0,2].filter(i=>standings[i]).map(i=>{const x=standings[i];
 return `<li class="step${i+1}" data-key="p${i}"><div class="who">${face(x.name,x.avatar)}<b>${x.is_me?'你':esc(x.name)}</b>${signed(x.return_pct)}</div><div class="water"><span>${x.place}</span></div></li>`}).join('')}</ol>`;
