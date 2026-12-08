'use strict';
/* 全站動畫。模板不能直接寫 style（網站的安全規則不允許），所以寫在 data-css，由這裡套用。
   morph()：只改變有變的地方，不整塊換掉，點到一半的按鈕不會消失。  roll()：數字一位一位翻。
   glide()：名次變動時滑過去。  move()：換頁動畫。  tide：成交後海水升起。 */
const calm=matchMedia('(prefers-reduced-motion: reduce)'),EASE='cubic-bezier(.2,.8,.2,1)';
const buzz=pattern=>{try{navigator.vibrate?.(pattern)}catch{}};

function roll(el,text,animate=true){
 const before=el.rolled;if(before===text)return;
 el.rolled=el.dataset.roll=text;
 const value=s=>Number(s.replace(/[^\d.-]/g,'')),old=[...before??''],now=[...text],shift=old.length-now.length;
 const turn=animate&&before!==undefined&&!calm.matches&&!document.hidden&&el.offsetParent!==null,up=!turn||value(text)>=value(before);
 el.replaceChildren(...now.map((ch,i)=>{
  const s=document.createElement('span');s.className=/\d/.test(ch)?'digit':'mark';s.textContent=ch;
  const was=old[i+shift];if(!turn||was===ch)return s;
  const ghost=document.createElement('i');ghost.textContent=was??'';ghost.setAttribute('aria-hidden','true');s.append(ghost); // 舊的數字往另一邊離開
  const timing={duration:420,easing:EASE,delay:Math.min(120,(now.length-1-i)*18),fill:'backwards'},far=up?70:-70;
  s.animate([{transform:`translateY(${far}%)`,opacity:0},{transform:'none',opacity:1}],timing);
  ghost.animate([{transform:`translateY(${-far}%)`,opacity:1},{transform:`translateY(${-far*2}%)`,opacity:0}],{...timing,fill:'both'}).finished.catch(()=>{}).then(()=>ghost.remove());
  return s}));
 if(turn&&el.dataset.plain===undefined){const color=`var(--${up?'up':'down'})`;el.animate([{color},{color,offset:.4},{}],{duration:900})}
}

const parser=document.createElement('template');
function paint(node){
 if(node.nodeType!==1)return;
 for(const e of [node,...node.querySelectorAll('[data-css],[data-roll]')]){if(e.dataset.css!==undefined)e.style.cssText=e.dataset.css;if(e.dataset.roll!==undefined)roll(e,e.dataset.roll,false)}}
/** 讓 el 的內容變成 html，但留下原本的元素；有 data-key 的列用 key 對應。 */
function morph(el,html){if(el.morphed===html)return;const first=el.morphed===undefined;el.morphed=html;parser.innerHTML=html;syncChildren(el,parser.content,first)}
function syncChildren(a,b,first){
 const keyed=new Map([...a.children].filter(n=>n.dataset.key).map(n=>[n.dataset.key,n]));let at=a.firstChild;
 for(const next of [...b.childNodes]){
  const key=next.dataset?.key,match=key?keyed.get(key):at&&at.nodeName===next.nodeName&&!at.dataset?.key?at:null;
  if(match){if(match===at)at=at.nextSibling;else a.insertBefore(match,at);syncNode(match,next)}
  else{a.insertBefore(next,at);paint(next);if(key&&!first&&keyed.size)next.classList.add('arrived')}}
 while(at){const gone=at;at=at.nextSibling;gone.remove()}}
function syncNode(a,b){
 if(a.nodeType!==1){if(a.data!==b.data)a.data=b.data;return}
 for(const {name,value} of [...b.attributes])if(name!=='data-roll'&&a.getAttribute(name)!==value){a.setAttribute(name,value);if(name==='data-css')a.style.cssText=value}
 for(const {name} of [...a.attributes])if(!b.hasAttribute(name)&&!['style','open','data-roll'].includes(name))a.removeAttribute(name);
 if(b.dataset.roll!==undefined)roll(a,b.dataset.roll,b.dataset.still===undefined);else syncChildren(a,b,false)}

function glide(box,update){
 if(calm.matches||document.hidden||!box.offsetParent){update();return}
 const rows=()=>[...box.querySelectorAll('li[data-key]')],was=new Map(rows().map(e=>[e.dataset.key,e.offsetTop]));update();
 for(const e of rows()){const by=was.get(e.dataset.key)-e.offsetTop,zIndex=by>0?1:0;if(by)e.animate([{transform:`translateY(${by}px)`,zIndex},{transform:'none',zIndex}],{duration:520,easing:EASE})}}

/** 換頁：from 元素長大變成 to（換頁後才找得到）。way 是動畫名稱，樣子寫在 simple.css。 */
let moving=null;
function move(update,{from=null,to=null,way='fade'}={}){
 if(!document.startViewTransition||calm.matches||document.hidden){update();return}
 moving?.skipTransition();
 const root=document.documentElement,set=(k,v)=>root.style.setProperty(k,v),name=(e,v)=>{if(e)e.style.viewTransitionName=v},tint=e=>{if(e?.matches('.tile'))set('--opened',getComputedStyle(e.firstElementChild).backgroundColor)};
 root.dataset.way=way;set('--opened-page',getComputedStyle(document.body).backgroundColor);set('--screen',scrollY+innerHeight+'px');tint(from);name(from,'opened');
 let target=null;
 const t=moving=document.startViewTransition(()=>{name(from,'');update();target=typeof to==='function'?to():to;tint(target);name(target,'opened')});
 const guard=setTimeout(()=>{if(moving===t)t.skipTransition()},420);
 t.ready.catch(()=>{});t.updateCallbackDone.catch(()=>{});
 t.finished.catch(()=>{}).then(()=>{clearTimeout(guard);name(target,'');if(moving===t){moving=null;delete root.dataset.way}})}

const tide={
 get box(){return $('#tide')},
 rise(side){this.box.replaceChildren();Object.assign(this.box.dataset,{side,level:'low'})},
 full(html){this.box.innerHTML=`<div class="tide-result">${html}</div>`;this.box.dataset.level='full';buzz([14,50,26]);this.box.querySelector('button').focus({preventScroll:true})},
 fall(){delete this.box.dataset.level},
 reset(){const b=this.box;b.replaceChildren();b.style.transition='none';this.fall();b.offsetHeight;b.style.transition=''}};
/** 從 0 數到 to。 */
function countTo(el,to,format){
 if(calm.matches){el.textContent=format(to);return}
 const start=performance.now(),step=t=>{const k=Math.min(1,(t-start)/900);el.textContent=format(to*(1-(1-k)**4));if(k<1&&el.isConnected)requestAnimationFrame(step)};requestAnimationFrame(step)}

/** 手機上的面板可以往下拉關閉，點外面也會關。 */
$$('dialog.sheet').forEach(d=>{
 let start=null,shift=0;const free=()=>!d.matches('[data-busy]');
 d.addEventListener('pointerdown',e=>{if(!free()||innerWidth>900||e.target.closest('button,input,a')||!e.target.closest('.dialog-heading'))return;start=e.clientY;shift=0;d.setPointerCapture(e.pointerId)});
 d.addEventListener('pointermove',e=>{if(start===null)return;shift=Math.max(0,e.clientY-start);d.style.translate=`0 ${shift}px`;d.style.transition='none'});
 for(const t of ['pointerup','pointercancel'])d.addEventListener(t,()=>{if(start===null)return;start=null;d.style.transition=d.style.translate='';if(shift>90)d.close()});
 d.addEventListener('click',e=>{const r=d.getBoundingClientRect();if(e.target===d&&free()&&(e.clientY<r.top||e.clientY>r.bottom||e.clientX<r.left||e.clientX>r.right))d.close()})});
