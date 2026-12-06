// Randomized check (node tests/ticket-max.cjs): the order ticket's "max" for market buys and shorts (ROD and IOC) is never
// more than the server accepts (TradingEngine::feasibility: other players' orders only, a fee per resting order, a ROD
// remainder at limit-up), and never far below it. Runs the functions from public/game.js itself.
const fs=require('fs');const src=fs.readFileSync(require('path').join(__dirname,'../public/game.js'),'utf8');
const grab=name=>{const i=src.indexOf('function '+name+'(');if(i<0)throw name;let d=0,j=src.indexOf('{',i);for(let k=j;k<src.length;k++){if(src[k]==='{')d++;else if(src[k]==='}'&&--d===0)return src.slice(i,k+1)}};
const feeSrc=src.match(/const fee=amount=>[^,]*,/)[0].slice(0,-1);
let state={instructions:[]};const limitCents=()=>null;
eval(feeSrc.replace('const fee','var fee')+';'+['bookLevels','bookWalk','maxAffordable','rodReserve'].map(grab).join('\n')+';globalThis.F={bookWalk,maxAffordable,rodReserve,fee}');
const maxA=(...a)=>F.maxAffordable(...a);const fe=a=>Math.ceil(a*399/1e6);
let rnd=1;const R=n=>{rnd=(rnd*1103515245+12345)%2147483648;return rnd%n};
// Server rule: other players' orders only, one fee per resting order, remainder at limit-up.
function serverNeed(orders,q,hi,rod=true,desc=false){let left=q,t=0;for(const o of orders.filter(o=>!o.own).sort((a,b)=>desc?b.p-a.p:a.p-b.p)){if(!left)break;const k=Math.min(left,o.q);t+=k*o.p+fe(k*o.p);left-=k}return rod?t+left*hi+fe(left*hi):t}
const out={};for(const [side,tif] of [['buy','ROD'],['short','ROD'],['buy','IOC'],['short','IOC']]){let fails=0,own=0,gaps=[];
for(let t=0;t<20000;t++){
  const P=1000+R(15000),T=P<5000?5:P<10000?10:50,hi=P+Math.floor(P/10/T)*T;
  const orders=[];const levels=1+R(5);
  for(let l=0;l<levels;l++){const p=P+l*T;const k=1+R(3);for(let j=0;j<k;j++)orders.push({p,q:1+R(400),own:R(6)===0})}
  const asks=[...new Set(orders.map(o=>o.p))].sort((a,b)=>a-b).map(p=>({price_cents:p,quantity:orders.filter(o=>o.p===p).reduce((a,o)=>a+o.q,0)}));
  const c={symbol:'X',limit_up_cents:hi,book:{asks,bids:[...asks].reverse()}};
  state={instructions:orders.filter(o=>o.own).map(o=>({symbol:'X',status:'pending',order_type:'limit',side:side==='buy'?'sell':'buy',limit_price_cents:o.p,quantity:o.q,filled_quantity:0}))};
  const cash=R(20000000)+1;const q=maxA(c,side,'market',tif,cash);
  if(q>0&&serverNeed(orders,q,hi,tif==='ROD',side==='short')>cash){fails++;if(orders.some(o=>o.own))own++;}
  const depth=orders.filter(o=>!o.own).reduce((a,o)=>a+o.q,0);let best=0;while((tif==='ROD'||best<depth)&&serverNeed(orders,best+1,hi,tif==='ROD',side==='short')<=cash)best++;gaps.push(best-q);
}
gaps.sort((a,b)=>a-b);
out[side+' '+tif]={rejectedByServer:fails,ofWhichHadOwnAsks:own,sharesBelowTrueMax:{median:gaps[gaps.length>>1],p99:gaps[Math.floor(gaps.length*.99)],max:gaps[gaps.length-1],min:gaps[0]}};}
const bad=Object.entries(out).filter(([,v])=>v.rejectedByServer||v.sharesBelowTrueMax.min<0||v.sharesBelowTrueMax.max>20);
if(bad.length){console.error('FAIL '+JSON.stringify(bad));process.exit(1)}
console.log('PASS: ticket max never exceeds what the server accepts ('+Object.keys(out).map(k=>k+' worst '+out[k].sharesBelowTrueMax.max+' below').join(', ')+')');
