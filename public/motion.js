'use strict';
/* Motion for the whole site (2026-12-08). Three things make it feel continuous:
   - morph(): redraws change the elements on screen instead of replacing them, so a colour or a bar can slide to its new
     value, a tap is never lost, and only new rows appear;
   - roll(): a number turns digit by digit, up when it rose and down when it fell;
   - move(): one page becomes the next through a view transition, and a tile opens into its company.
   The site's CSP allows no style attributes, so templates carry styles in data-css and they are applied here.
   Everything is instant for people who ask their system for less motion. */
const calm=matchMedia('(prefers-reduced-motion: reduce)');
const buzz=pattern=>{try{navigator.vibrate?.(pattern)}catch{}};

/** Shows `text` in el; digits that changed turn over. Numbers keep their right-hand side aligned, as a counter does. */
function roll(el,text,animate=true){
 const before=el.rolled;el.rolled=text;el.dataset.roll=text;
 if(before===text)return;
 const value=s=>Number(String(s).replace(/[^\d.-]/g,'')),up=value(text)>=value(before??text),old=before===undefined?[]:[...before],now=[...text],shift=old.length-now.length;
 const turn=animate&&before!==undefined&&!calm.matches&&!document.hidden&&el.offsetParent!==null;
 el.replaceChildren(...now.map((ch,i)=>{const s=document.createElement('span');s.className=/\d/.test(ch)?'digit':'mark';s.textContent=ch;
  const was=old[i+shift];if(!turn||was===ch)return s;
  const ghost=document.createElement('i');ghost.textContent=was??'';ghost.setAttribute('aria-hidden','true');s.append(ghost);
  const timing={duration:420,easing:'cubic-bezier(.2,.8,.2,1)',delay:Math.min(120,(now.length-1-i)*18),fill:'backwards'},far=up?'70%':'-70%',near=up?'-70%':'70%';
  s.animate([{transform:`translateY(${far})`,opacity:0},{transform:'none',opacity:1}],timing);
  // The ghost sits inside the digit, so it has to travel twice as far to leave the other way.
  ghost.animate([{transform:`translateY(${near})`,opacity:1},{transform:`translateY(calc(${near} * 2))`,opacity:0}],{...timing,fill:'both'}).finished.catch(()=>{}).then(()=>ghost.remove());
  return s}));
 if(turn&&el.dataset.plain===undefined)el.animate([{color:`var(--${up?'up':'down'})`},{color:`var(--${up?'up':'down'})`,offset:.4},{}],{duration:900});
}

const parser=document.createElement('template');
function paint(node){if(node.nodeType!==1)return;for(const e of [node,...node.querySelectorAll('[data-css],[data-roll]')]){if(e.dataset.css!==undefined)e.style.cssText=e.dataset.css;if(e.dataset.roll!==undefined)roll(e,e.dataset.roll,false)}}
/** Makes el's content equal to html while keeping the elements that are already there. Rows with data-key are matched by key. */
function morph(el,html){if(el.morphed===html)return;const first=el.morphed===undefined;el.morphed=html;parser.innerHTML=html;syncChildren(el,parser.content,first)}
function syncChildren(a,b,first){
 const keyed=new Map();for(const n of a.children)if(n.dataset.key)keyed.set(n.dataset.key,n);
 let at=a.firstChild;
 for(const next of [...b.childNodes]){
  const key=next.nodeType===1?next.dataset.key:undefined,match=key?keyed.get(key):at&&at.nodeName===next.nodeName&&!at.dataset?.key?at:null;
  if(match){if(match===at)at=at.nextSibling;else a.insertBefore(match,at);syncNode(match,next)}
  else{a.insertBefore(next,at);paint(next);if(key&&!first&&keyed.size)next.classList.add('arrived')}
 }
 while(at){const gone=at;at=at.nextSibling;gone.remove()}
}
function syncNode(a,b){
 if(a.nodeType!==1){if(a.data!==b.data)a.data=b.data;return}
 for(const {name,value} of [...b.attributes])if(name!=='data-roll'&&a.getAttribute(name)!==value){a.setAttribute(name,value);if(name==='data-css')a.style.cssText=value}
 for(const {name} of [...a.attributes])if(!b.hasAttribute(name)&&!['style','open','data-roll'].includes(name))a.removeAttribute(name);
 if(b.dataset.roll!==undefined){roll(a,b.dataset.roll,b.dataset.still===undefined);return}
 syncChildren(a,b,false);
}

/** Runs `update` and lets rows that changed places (data-key) glide from the old one to the new one. */
function glide(box,update){
 if(calm.matches||document.hidden||!box.offsetParent){update();return}
 const rows=()=>[...box.querySelectorAll('li[data-key]')],was=new Map(rows().map(e=>[e.dataset.key,e.offsetTop]));update();
 for(const e of rows()){const from=was.get(e.dataset.key),by=from-e.offsetTop;if(from===undefined||!by)continue;e.animate([{transform:`translateY(${by}px)`,zIndex:by>0?1:0},{transform:'none',zIndex:by>0?1:0}],{duration:520,easing:'cubic-bezier(.2,.8,.2,1)'})}
}

/** Runs `update` as a view transition. `from` (an element) grows into `to` (found after the update); `way` names the rest. */
let moving=null;
function move(update,{from=null,to=null,way='fade'}={}){
 if(!document.startViewTransition||calm.matches||document.hidden){update();return Promise.resolve()}
 moving?.skipTransition();const root=document.documentElement;root.dataset.way=way;let target=null;
 const tint=e=>{const face=e?.matches('.tile')&&e.firstElementChild;if(face)root.style.setProperty('--opened',getComputedStyle(face).backgroundColor)};root.style.setProperty('--opened-page',getComputedStyle(document.body).backgroundColor);root.style.setProperty('--screen',scrollY+innerHeight+'px');tint(from);
 if(from)from.style.viewTransitionName='opened';
 const t=document.startViewTransition(()=>{if(from)from.style.viewTransitionName='';update();target=typeof to==='function'?to():to;tint(target);if(target)target.style.viewTransitionName='opened'});moving=t;t.ready.catch(()=>{});t.updateCallbackDone.catch(()=>{});
 return t.finished.catch(()=>{}).then(()=>{if(target)target.style.viewTransitionName='';if(moving===t){moving=null;delete root.dataset.way}});
}

/** The tide: after a trade is confirmed, water in the colour of the trade rises in the sheet and carries the result. */
const tide={
 box(){return document.querySelector('#tide')},
 rise(side){const b=this.box();b.replaceChildren();b.dataset.side=side;b.dataset.level='low'},
 full(html){const b=this.box(),r=document.createElement('div');r.className='tide-result';r.innerHTML=html;b.replaceChildren(r);paint(r);b.dataset.level='full';buzz([14,50,26]);r.querySelector('button')?.focus({preventScroll:true})},
 fall(){delete this.box().dataset.level},
 /** Empty at once, for a sheet that opens again. */
 reset(){const b=this.box();b.replaceChildren();b.style.transition='none';delete b.dataset.level;b.offsetHeight;b.style.transition=''},
};
/** Counts el from 0 to `to` (a number of dollars) as the result appears. */
function countTo(el,to,format){if(calm.matches||!el){if(el)el.textContent=format(to);return}const start=performance.now(),step=t=>{const k=Math.min(1,(t-start)/900),v=to*(1-(1-k)**4);el.textContent=format(k<1?v:to);if(k<1&&el.isConnected)requestAnimationFrame(step)};requestAnimationFrame(step)}

/** Bottom sheets follow the finger and close when pulled down or when the page behind is tapped. */
document.querySelectorAll('dialog.sheet').forEach(d=>{
 let start=null,shift=0;const can=()=>!d.matches('[data-busy]');
 d.addEventListener('pointerdown',e=>{if(!can()||!matchMedia('(max-width:900px)').matches||e.target.closest('button,input,a')||!e.target.closest('.dialog-heading'))return;start=e.clientY;shift=0;d.setPointerCapture(e.pointerId)});
 d.addEventListener('pointermove',e=>{if(start===null)return;shift=Math.max(0,e.clientY-start);d.style.translate=`0 ${shift}px`;d.style.transition='none'});
 const end=()=>{if(start===null)return;start=null;d.style.transition='';d.style.translate='';if(shift>90)d.close()};
 d.addEventListener('pointerup',end);d.addEventListener('pointercancel',end);
 d.addEventListener('click',e=>{if(e.target!==d||!can())return;const r=d.getBoundingClientRect();if(e.clientY<r.top||e.clientY>r.bottom||e.clientX<r.left||e.clientX>r.right)d.close()});
});
