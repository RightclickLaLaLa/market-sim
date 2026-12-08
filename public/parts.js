'use strict';
/* Parts that both the site (index.php) and the big screen (screen.php) draw: the map of companies, players, and the result
   of a round. Loaded first. */
const $=s=>document.querySelector(s), esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const AVATAR_PRESETS=[['classic','經典','classic.jpg'],['firefly','流螢','firefly.jpg'],['aha','啊哈','aha.jpg'],['aha2','啊哈★','aha2.jpg'],['claude','Claude','claude.svg'],['bull','紅盤','bull.svg'],['rocket','起飛','rocket.svg'],['whale','大戶','whale.svg']];
const AVATAR_FILE=Object.fromEntries(AVATAR_PRESETS.map(([id,,f])=>[id,f]));
const avatarUrl=v=>!v?null:v.startsWith('p:')&&AVATAR_FILE[v.slice(2)]?'avatars/presets/'+AVATAR_FILE[v.slice(2)]:/^u:[0-9a-f]{16}$/.test(v)?'avatar.php?id='+v.slice(2):null;
const face=(name,avatar)=>{const url=avatarUrl(avatar);if(url)return `<img class="face face-img" src="${esc(url)}" alt="" loading="lazy" decoding="async">`;let h=0;for(const ch of name)h=(h*31+ch.codePointAt(0))%6;return `<i class="face f${h}" aria-hidden="true">${esc([...name][0]||'?')}</i>`};
const signed=(v,digits=2)=>`<b class="${v>0?'up':v<0?'down':'flat'}">${v>0?'+':''}${v.toFixed(digits)}%</b>`;

/** The map: area follows company size at the first load, so tiles never jump; colour follows today's change. */
let mapBoxes=null,mapFor='';
function mapLayout(companies,w,h){
 const key=companies.map(c=>c.symbol).join()+w+'x'+h;if(mapFor===key)return mapBoxes;mapFor=key;
 const items=companies.map(c=>({s:c.symbol,v:Math.max(1,c.market_cap_cents||1)**.55})),floor=.65*items.reduce((a,i)=>a+i.v,0)/items.length;items.forEach(i=>i.v=Math.max(i.v,floor)); // room for a name on the smallest
 items.sort((a,b)=>b.v-a.v);const total=items.reduce((a,i)=>a+i.v,0);items.forEach(i=>i.a=i.v/total*w*h);
 // Squarified treemap: fill the short side while that keeps the tiles close to squares.
 const out={};let x=0,y=0,cw=w,ch=h,row=[];
 const sum=r=>r.reduce((a,i)=>a+i.a,0),worst=(r,side)=>{const t=sum(r)/side;return Math.max(...r.map(i=>Math.max(t*t/i.a,i.a/(t*t))))};
 const place=()=>{const wide=cw>=ch,t=sum(row)/(wide?ch:cw);let p=0;for(const i of row){const l=i.a/t;out[i.s]=(wide?[x,y+p,t,l]:[x+p,y,l,t]).map((v,k)=>v/(k%2?h:w)*100);p+=l}if(wide){x+=t;cw-=t}else{y+=t;ch-=t}row=[]};
 for(const i of items){const side=Math.min(cw,ch);if(row.length&&worst([...row,i],side)>worst(row,side))place();row.push(i)}place();return mapBoxes=out}
/** The tiles in a box of w by h; `held` marks the companies the player owns. A change of 3% has the full colour. */
function tilesHTML(companies,w,h,held=new Set()){
 const at=mapLayout(companies,w,h);
 return companies.map(c=>{const v=c.day_change_bps||0,[l,t,tw,th]=at[c.symbol],small=tw/100*w<84||th/100*h<70,low=th/100*h<100;return `<button type="button" class="tile ${v>0?'rose':v<0?'fell':''} ${small?'small':''} ${low?'low':''}" data-key="${esc(c.symbol)}" data-tile="${esc(c.symbol)}" data-css="left:${l.toFixed(2)}%;top:${t.toFixed(2)}%;width:${tw.toFixed(2)}%;height:${th.toFixed(2)}%;--heat:${v?Math.round(40+Math.min(1,Math.abs(v)/300)*60):0}%"><span><b>${esc(c.name)}</b><em>${v>0?'+':''}${(v/100).toFixed(2)}%</em>${held.has(c.symbol)?'<i>持有</i>':''}</span></button>`}).join('')}

/** Seconds left of a round at the server's wall clock `ms`, and what is going on: running, counting (the ranks are being written) or over. */
function roundNow(r,ms){if(!r)return null;const start=Date.parse(r.starts_at),end=Date.parse(r.ends_at),left=Math.max(0,Math.ceil((end-ms)/1000)),elapsed=Math.max(0,Math.floor((ms-start)/1000));return {left,elapsed,manual:!!r.manual,phase:r.finished?'over':left?'running':'counting',part:r.manual?1:left*1000/Math.max(1,end-start)}}
const clockText=s=>Math.floor(s/60)+':'+String(s%60).padStart(2,'0');
/** The first three on water: the third rises first and the winner last. */
function podiumHTML(standings){
 const top=standings.slice(0,3);
 return `<ol class="podium">${[1,0,2].map(i=>top[i]&&`<li class="step${i+1}" data-key="p${i}"><div class="who">${face(top[i].name,top[i].avatar)}<b>${top[i].is_me?'你':esc(top[i].name)}</b>${signed(top[i].return_pct)}</div><div class="water"><span>${top[i].place}</span></div></li>`).filter(Boolean).join('')}</ol>`}
