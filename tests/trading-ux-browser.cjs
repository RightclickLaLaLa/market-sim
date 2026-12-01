const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('node:assert/strict');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}}),errors=[],gets=[],posts=[];
 page.on('pageerror',error=>errors.push(error.message));
 const base=process.env.MARKET_URL||'http://127.0.0.1:8080';
 const fixture=await (await page.request.get(base+'/game-api.php')).json();
 const first=fixture.companies[0];first.change_bps=0;
 fixture.user={id:987653,name:'介面隔離測試',role:'player'};fixture.membership={id:1};
 fixture.portfolio={positions:[{symbol:first.symbol,name:first.name,quantity:5,market_value_cents:50000,unrealized_cents:0}],short_positions:[{symbol:first.symbol,name:first.name,quantity:4,locked_cents:80000,liability_cents:40000,unrealized_cents:0,maintenance_pct:200}],cash_cents:10000000,available_cash_cents:10000000,reserved_cash_cents:0,equity_cents:10090000,return_pct:0,initial_cash_cents:10000000,invested_cents:10000000,grants_cents:0,rank:1};
 fixture.companies.forEach(c=>{c.available_quantity=3;c.cover_quantity=2;c.owned_quantity=5;});fixture.orders=[];fixture.funding_history=[];
 fixture.instructions=[{id:91,symbol:first.symbol,company_name:first.name,side:'buy',quantity:1,order_type:'limit',limit_price_cents:100,status:'pending',created_at:new Date().toISOString()},
 {id:92,symbol:first.symbol,company_name:first.name,side:'buy',quantity:1,order_type:'market',status:'filled',created_at:new Date().toISOString()}];
 await page.route('**/game-api.php*',async route=>{
  const request=route.request(),url=new URL(request.url());
  if(request.method()==='GET'){
   gets.push(url);
   if(url.searchParams.get('resource')==='history'){
    const end=new Date(),start=new Date(+end-900000);return route.fulfill({json:{symbol:url.searchParams.get('symbol'),available:{from:start.toISOString(),to:end.toISOString()},requested:{from:start.toISOString(),to:end.toISOString()},interval_seconds:5,points:[{at:start.toISOString(),open_cents:10000,high_cents:10000,low_cents:10000,close_cents:10000,count:1,first_at:start.toISOString(),last_at:start.toISOString(),gap_before:false,incomplete:false},{at:end.toISOString(),open_cents:10200,high_cents:10200,low_cents:10200,close_cents:10200,count:1,first_at:end.toISOString(),last_at:end.toISOString(),gap_before:true,incomplete:false}],gaps:[],has_partial_bar:false,server_time:end.toISOString()}});
   }
   const now=new Date();fixture.server_time=now.toISOString();fixture.worker_online=true;fixture.competition.status='active';fixture.competition.last_tick_at=now.toISOString();fixture.competition.next_tick_at=new Date(+now+5000).toISOString();return route.fulfill({json:fixture});
  }
  posts.push(request.postDataJSON());return route.fulfill({json:{ok:true,order:{id:20,instruction_id:20,status:'filled',price_cents:10000,amount_cents:20000}}});
 });
 await page.goto(base);await page.waitForFunction(()=>document.querySelectorAll('#companies [data-symbol]').length===10);
 await page.locator('#chart .mh-svg').waitFor();await page.locator('#chart [data-action=back]').click();await page.waitForTimeout(100);assert.equal(posts.length,0,'chart controls must never send trading actions');
 assert.equal(await page.locator('[data-ticket-side]').count(),4,'four visible direction controls');
 assert((await page.locator('#company-detail').innerText()).includes('較上次報價'));
 assert((await page.locator('#companies').innerText()).includes('平盤'));
 await page.locator('[data-ticket-side=short]').click();assert.equal(await page.locator('#ticket-side').inputValue(),'short');
 await page.locator('#ticket-stock').selectOption(fixture.companies[1].symbol);assert((await page.locator('#ticket-symbol').innerText()).includes(fixture.companies[1].symbol));
 await page.locator('#ticket-stock').selectOption(first.symbol);
 await page.locator('[data-tab=holdings]').click();await page.locator('#holdings-content [data-position-side=sell]').focus();await page.waitForTimeout(1250);assert(await page.locator('#holdings-content [data-position-side=sell]').evaluate(e=>document.activeElement===e),'position shortcut focus survives polling');await page.locator('#holdings-content [data-position-side=sell]').click();
 assert.equal(await page.locator('#ticket-side').inputValue(),'sell');assert.equal(await page.locator('#ticket-quantity').inputValue(),'3','sell uses unreserved shares');
 await page.locator('[data-tab=holdings]').click();await page.locator('#holdings-content [data-position-side=cover]').click();
 assert.equal(await page.locator('#ticket-side').inputValue(),'cover');assert.equal(await page.locator('#ticket-quantity').inputValue(),'2','cover uses unreserved shorts');
 await page.locator('[data-tab=instructions]').click();assert.equal(await page.locator('[data-cancel-order]').count(),1);
 await page.locator('#instruction-filter').selectOption('completed');assert.equal(await page.locator('[data-cancel-order]').count(),0);
 await page.locator('#instruction-filter').selectOption('pending');assert.equal(await page.locator('[data-cancel-order]').count(),1);
 await page.setViewportSize({width:375,height:812});await page.locator('button[data-mobile=trade]').click();
 assert(await page.locator('#ticket-stock').isVisible());
 const geometry=await page.locator('#ticket-submit').evaluate(e=>{const r=e.getBoundingClientRect();return {top:r.top,bottom:r.bottom,height:innerHeight};});
 assert(geometry.top>=0&&geometry.bottom<=geometry.height-55,'confirm rail visible above mobile navigation');
 assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
 await page.locator('#ticket-submit').click();assert(await page.locator('#trade-dialog').isVisible());assert.equal(posts.length,0,'position shortcut still requires confirmation');
 await page.locator('#trade-submit').click();await page.waitForFunction(()=>!document.querySelector('#trade-dialog').open);
 assert.equal(posts[0].side,'cover');assert.equal(posts[0].quantity,2);
 assert(gets.some(url=>url.searchParams.get('view')==='lite'),'UI polls lightweight snapshot');assert.deepEqual(errors,[]);
 console.log('PASS new direction controls, neutral/change basis, stock sync, reserved-aware position shortcuts, instruction filters, mobile confirmation rail and lightweight polling; all writes mocked');
}finally{await browser.close();}})().catch(error=>{console.error(error);process.exit(1)});
