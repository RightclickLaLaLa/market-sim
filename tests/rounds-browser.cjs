const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('node:assert/strict');
// Rounds on both the big screen (screen.php) and a phone (index.php), plus the equity line and per-holding today P/L.
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const base=process.env.MARKET_URL||'http://127.0.0.1:8080',errors=[];
 const probe=await browser.newPage(),fixture=await (await probe.request.get(base+'/game-api.php')).json();await probe.close();
 const first=fixture.companies[0];
 const me={id:987655,name:'測試玩家',role:'admin',quick:true};
 const portfolio={positions:[{symbol:first.symbol,name:first.name,quantity:10,cost_basis_cents:90000,market_value_cents:105000,unrealized_cents:15000,day_pnl_cents:5000,day_basis_cents:100000}],short_positions:[],cash_cents:9910000,available_cash_cents:9910000,reserved_cash_cents:0,equity_cents:10015000,return_pct:.15,initial_cash_cents:10000000,invested_cents:10000000,grants_cents:0,rank:1};
 const standings=[
  {place:1,name:'冠軍小明',profit_cents:30000,return_pct:.3,is_me:false},
  {place:2,name:'測試玩家',profit_cents:15000,return_pct:.15,is_me:true},
  {place:3,name:'季軍小華',profit_cents:12395,return_pct:.124,is_me:false},
  {place:4,name:'第四阿凱',profit_cents:11681,return_pct:.117,is_me:false},
 ];
 let round=null,posts=[],failInsight=false,failAvatar=false;
 const attach=async page=>{
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/game-api.php*',async route=>{
   const r=route.request(),u=new URL(r.url()),res=u.searchParams.get('resource');
   if(r.method()==='POST'){const body=r.postDataJSON();posts.push(body);if(body.action==='set_avatar'&&failAvatar)return route.fulfill({status:500,json:{error:'伺服器忙碌'}});return route.fulfill({json:{ok:true,avatar:body.preset?'p:'+body.preset:null}})}
   if(res==='players')return route.fulfill({json:{players:['冠軍小明','測試玩家','季軍小華','第四阿凱']}});
   if(res==='equity'){const t=Math.floor(Date.now()/1000);return route.fulfill({json:{range:u.searchParams.get('range')||'today',points:[[t-120,10000000],[t-60,10008000],[t-15,10012000]]}})}
   if(res==='insight'){if(failInsight)return route.fulfill({status:500,json:{error:'down'}});if(u.searchParams.get('symbol')==='TIDE')return route.fulfill({json:{symbol:'TIDE',activity:[{id:1,name:'冠軍小明',side:'buy',company:first.name,amount_cents:500000}]}});return route.continue()}
   if(res)return route.continue();
   const now=new Date();
   return route.fulfill({json:{...fixture,server_time:now.toISOString(),worker_online:true,clock:{rate:1,ahead_seconds:0},user:me,membership:{id:1,cash_cents:portfolio.cash_cents},portfolio,round,orders:[],instructions:[],funding_history:[],leaderboard:[{rank:1,name:'測試玩家',is_me:true,joined_today:false,equity_cents:10015000,grants_cents:0,return_pct:.15},{rank:2,name:'冠軍小明',is_me:false,joined_today:true,equity_cents:10030000,grants_cents:0,return_pct:.3}]}});
  });
 };

 // 1. Big screen: lobby -> race -> over
 const screen=await browser.newPage({viewport:{width:1280,height:720}});await attach(screen);
 await screen.goto(base+'/screen.php');await screen.locator('#qr svg').waitFor();
 await screen.waitForFunction(()=>document.querySelectorAll('#players li').length===4);
 assert.equal(await screen.locator('body').getAttribute('data-scene'),'lobby');
 const now=Date.now();
 round={id:11,number:1,starts_at:new Date(now-30000).toISOString(),ends_at:new Date(now+150000).toISOString(),finished:false,standings};
 await screen.waitForFunction(()=>document.body.dataset.scene==='race');
 await screen.locator('#clock .digit').first().waitFor();
 const clockSize=await screen.locator('#clock .digit').first().evaluate(e=>parseFloat(getComputedStyle(e).fontSize));
 assert(clockSize>=70,'big screen clock digits must stay large, got '+clockSize);
 assert.equal(await screen.locator('#standings li').count(),4,'race standings on screen');
 round={...round,ends_at:new Date(now-1000).toISOString(),finished:true};
 await screen.waitForFunction(()=>document.body.dataset.scene==='over');
 await screen.locator('#result .podium li').first().waitFor();
 assert.equal(await screen.locator('#result .podium li').count(),3,'three on podium');
 assert.equal(await screen.locator('#result .holders li').count(),1,'fourth place beside podium');
 await screen.close();

 // 2. Phone: admin round controls, round bar, equity line, per-holding today P/L, podium modal without overlap
 round=null;
 const phone=await (await browser.newContext({viewport:{width:375,height:667},hasTouch:true,isMobile:true})).newPage();await attach(phone);
 await phone.goto(base);await phone.locator('#admin-round [data-round="manual"]').waitFor();
 await phone.locator('#admin-round [data-round="manual"]').tap();
 assert.deepEqual(posts.pop(),{action:'admin_set_round',minutes:0});
 const smallOk=await phone.locator('#admin-round small').evaluate(e=>getComputedStyle(e).display==='block');
 assert(smallOk,'admin-round description is on its own line');

 round={id:12,number:1,starts_at:new Date(Date.now()-20000).toISOString(),ends_at:new Date(Date.now()+9000).toISOString(),finished:false,standings};
 await phone.waitForFunction(()=>!document.querySelector('#round-bar').hidden);
 assert.equal(await phone.locator('#round-bar').getAttribute('data-last'),'true','last 10 seconds bar state');

 await phone.locator('button[data-mobile=account]').tap();await phone.locator('.my-line svg path.line').waitFor();
 const acctText=await phone.locator('#portfolio-content').innerText();
 assert(acctText.includes('今天')&&acctText.includes('賺 $50')&&acctText.includes('累計')&&acctText.includes('賺 $150'),acctText);

 round={...round,ends_at:new Date(Date.now()-1000).toISOString(),finished:true};
 await phone.waitForFunction(()=>document.querySelector('#podium-dialog')?.open);
 const gap=await phone.evaluate(()=>{const h=document.querySelector('#podium-title').getBoundingClientRect(),f=document.querySelector('#podium-dialog .step1 .face').getBoundingClientRect();return f.top-h.bottom});
 assert(gap>=0,'podium title must not overlap #1 avatar, gap='+gap);
 await phone.locator('#podium-all').tap();await phone.waitForFunction(()=>!document.querySelector('#podium-dialog').open&&location.hash==='#leaderboard');
 assert.equal(await phone.locator('#ranking li').count(),4,'round standings shown after podium');

 // 3. Resilience: optimistic avatar rollback on error & graceful insight degradation with retry
 await phone.locator('button[data-mobile=account]').tap();
 await phone.locator('[data-open-avatar]').tap();await phone.locator('[data-avatar-preset="firefly"]').waitFor();
 failAvatar=true;await phone.locator('[data-avatar-preset="firefly"]').tap();
 await phone.waitForFunction(()=>document.querySelector('#avatar-error').textContent.includes('伺服器忙碌'));
 assert.equal(await phone.locator('#avatar-body img.face').count(),0,'optimistic avatar rolled back cleanly on error');
 failAvatar=false;await phone.locator('[data-close="avatar-dialog"]').tap();

 failInsight=true;await phone.locator('button[data-mobile=market]').tap();
 await phone.locator(`.tile[data-tile=${first.symbol}]`).tap();
 await phone.locator('[data-retry-insight]').waitFor();
 assert(await phone.locator('[data-simple-side=buy]').isVisible(),'trading remains usable when insight fails');
 failInsight=false;await phone.locator('[data-retry-insight]').tap();
 await phone.locator('#company-money .facts').waitFor();

 assert.deepEqual(errors,[]);console.log('PASS: rounds, big screen, equity line, today P/L and resilience');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
