const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('node:assert/strict');
const tickOf=p=>p<1000?1:p<5000?5:p<10000?10:p<50000?50:p<100000?100:500;
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}}),errors=[],gets=[],posts=[];await page.addInitScript(()=>localStorage.setItem('tide-mode','advanced'));
 page.on('pageerror',error=>errors.push(error.message));
 const base=process.env.MARKET_URL||'http://127.0.0.1:8080';
 const fixture=await (await page.request.get(base+'/game-api.php')).json();
 const first=fixture.companies[0];first.change_bps=0;first.day_change_bps=0;first.best_bid_cents=first.price_cents-10;first.best_ask_cents=first.price_cents+10;delete first.depth;first.book={bids:[{price_cents:first.price_cents-10,quantity:2},{price_cents:first.price_cents-20,quantity:50}],asks:[{price_cents:first.price_cents+10,quantity:2},{price_cents:first.price_cents+20,quantity:50}]};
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
 await page.locator('#chart .mh-canvas canvas').first().waitFor();await page.locator('#chart [data-range="1h"]').click();await page.waitForTimeout(100);assert.equal(posts.length,0,'chart controls must never send trading actions');
 assert.equal(await page.locator('[data-ticket-side]').count(),4,'four visible direction controls');
 assert((await page.locator('#company-detail').innerText()).includes('較參考價'));
 assert((await page.locator('#companies').innerText()).includes('平盤'));
 await page.locator('[data-ticket-side=short]').click();assert.equal(await page.locator('#ticket-side').inputValue(),'short');
 await page.locator(`#companies [data-symbol=${fixture.companies[1].symbol}]`).click();assert((await page.locator('#ticket-symbol').innerText()).includes(fixture.companies[1].symbol));
 await page.locator(`#companies [data-symbol=${first.symbol}]`).click();
 // The whole ticket fits a laptop screen: the submit button is not cut off.
 await page.setViewportSize({width:1440,height:900});assert(await page.locator('#ticket-submit').evaluate(e=>{const r=e.getBoundingClientRect(),t=document.querySelector('#order-ticket').getBoundingClientRect();return r.bottom<=t.bottom&&r.bottom<=innerHeight}),'submit button visible at 1440x900');await page.setViewportSize({width:1440,height:1000});
 await page.locator('[data-tab=holdings]').click();await page.locator('#holdings-content [data-position-side=sell]').focus();await page.waitForTimeout(1250);assert(await page.locator('#holdings-content [data-position-side=sell]').evaluate(e=>document.activeElement===e),'position shortcut focus survives polling');await page.locator('#holdings-content [data-position-side=sell]').click();
 assert(await page.locator('#trade-dialog').evaluate(d=>d.open),'holdings sell opens the quick sheet in place');assert.equal(await page.locator('#quick-quantity').inputValue(),'3','sell uses unreserved shares');
 await page.locator('[data-quick-fraction="0.5"]').click();assert.equal(await page.locator('#quick-quantity').inputValue(),'1','half rounds down');assert((await page.locator('.quick-estimate').innerText()).includes('預估入帳'));
 await page.locator('[name=quick-type][value=limit]').check();await page.locator('#quick-limit').fill('1.234');let quickPosts=posts.length;await page.locator('#trade-submit').click();assert.equal(posts.length,quickPosts,'invalid limit is not sent');assert((await page.locator('#trade-error').innerText()).includes('限價'));
 // A price between two ticks is refused before sending, with the valid neighbours; one tick above limit-down is sent.
 const tick=tickOf(first.limit_down_cents),limitPrice=first.limit_down_cents+tick;
 if(tick>1){await page.locator('#quick-limit').fill(((first.limit_down_cents+1)/100).toFixed(2));quickPosts=posts.length;await page.locator('#trade-submit').click();assert.equal(posts.length,quickPosts,'off-tick limit is not sent');assert((await page.locator('#trade-error').innerText()).includes('升降單位'),'tick size explained');}
 await page.locator('#quick-limit').fill((limitPrice/100).toFixed(2));await page.locator('#trade-submit').click();await page.waitForFunction(()=>!document.querySelector('#trade-dialog').open);
 assert.deepEqual((({action,symbol,side,quantity,order_type,limit_price_cents})=>({action,symbol,side,quantity,order_type,limit_price_cents}))(posts.at(-1)),{action:'order',symbol:first.symbol,side:'sell',quantity:1,order_type:'limit',limit_price_cents:limitPrice});assert.match(posts.at(-1).idempotency_key,/^[0-9a-f-]{36}$/);
 await page.locator('[data-tab=holdings]').click();await page.locator('#holdings-content [data-position-side=cover]').click();
 assert.equal(await page.locator('#quick-quantity').inputValue(),'2','cover uses unreserved shorts');assert.equal(await page.locator('#trade-submit').innerText(),'確認買回');await page.locator('#trade-back').click();await page.waitForFunction(()=>document.querySelector('#trade-back').textContent==='返回修改');
 assert.equal(await page.locator('#chart .mh-orders [data-cancel-order="91"]').count(),1,'pending limit order chip under the chart');await page.locator('[data-tab=instructions]').click();assert.equal(await page.locator('#instructions-content [data-cancel-order]').count(),1);
 await page.locator('#instruction-filter').selectOption('completed');assert.equal(await page.locator('#instructions-content [data-cancel-order]').count(),0);
 await page.locator('#instruction-filter').selectOption('pending');assert.equal(await page.locator('#instructions-content [data-cancel-order]').count(),1);
 await page.setViewportSize({width:375,height:812});await page.locator('button[data-mobile=trade]').click();
 assert(await page.locator('#ticket-stock').isVisible());
 const geometry=await page.locator('#ticket-submit').evaluate(e=>{const r=e.getBoundingClientRect();return {top:r.top,bottom:r.bottom,height:innerHeight};});
 assert(geometry.top>=0&&geometry.bottom<=geometry.height-55,'confirm rail visible above mobile navigation');
 assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
 // A limit ticket is taller than the screen: the submit button and its error must still show above the tab bar without scrolling.
 const inView=selector=>page.evaluate(q=>{scrollTo(0,0);const e=document.querySelector(q),r=e.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return r.height>0&&r.bottom<=innerHeight-55&&(hit===e||e.contains(hit))},selector);
 await page.locator('#ticket-type').selectOption('limit');assert(await inView('#ticket-submit'),'limit ticket keeps the submit button above mobile navigation');
 await page.locator('#ticket-limit').fill('0.5');await page.locator('#ticket-submit').click();assert((await page.locator('#ticket-error').innerText()).includes('限價'));assert(await inView('#ticket-error'),'ticket error is not covered');assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
 // Errors and limit prices do not outlive what they were about.
 await page.locator('[data-ticket-side=sell]').click();assert.equal(await page.locator('#ticket-error').textContent(),'','changing direction clears the old error');
 await page.locator('#ticket-limit').fill('46.00');await page.waitForTimeout(1250);assert.equal(await page.locator('#ticket-limit').inputValue(),'46.00','polling keeps the limit price');
 await page.locator('#ticket-stock').selectOption(fixture.companies[1].symbol);assert.equal(await page.locator('#ticket-limit').inputValue(),'','changing stock clears the limit price');await page.locator('#ticket-stock').selectOption(first.symbol);
 // Open orders are on the phone's trade page: the heading jumps to them, and 撤單 is whole, tappable and survives polling.
 assert.equal(await page.locator('#ticket-pending').innerText(),'未成交 1 筆');await page.locator('#instruction-filter').selectOption('completed');await page.locator('[data-tab=holdings]').click();await page.locator('#ticket-pending').click();
 const cancel=page.locator('#instructions-content [data-cancel-order="91"]');await cancel.evaluate(e=>{window.cancelBefore=e});await page.waitForTimeout(1250);
 const box=await cancel.evaluate(e=>{const r=e.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return {same:e===window.cancelBefore,left:r.left,right:r.right,height:r.height,width:innerWidth,hit:hit===e,overflow:document.documentElement.scrollWidth-innerWidth}});
 assert(box.same,'polling does not replace an unchanged order list');assert(box.hit&&box.left>=0&&box.right<=box.width&&box.height>=44&&box.overflow<=0,'cancel button is whole and tappable on a phone: '+JSON.stringify(box));
 await cancel.click();assert((await page.locator('#trade-review').innerText()).includes('#91'));await page.locator('[data-close=trade-dialog]').click();
 await page.locator('[data-ticket-side=cover]').click();await page.locator('#ticket-type').selectOption('market');await page.locator('#ticket-quantity').fill('2');const ticketPosts=posts.length;await page.locator('#ticket-submit').click();assert(await page.locator('#trade-dialog').isVisible());assert.equal(posts.length,ticketPosts,'the ticket still requires confirmation');assert((await page.locator('#trade-review').innerText()).includes('IOC 立即成交否則取消'),'a market order defaults to IOC and the review says so');
 await page.locator('#trade-submit').click();await page.waitForFunction(()=>!document.querySelector('#trade-dialog').open);
 assert.equal(posts.at(-1).side,'cover');assert.equal(posts.at(-1).quantity,2);assert.equal(posts.at(-1).time_in_force,'IOC','ticket sends its time in force');
 // Book-aware max: a market IOC buy walks the visible asks (2 + 50 shares here); ROD also reserves what is left at limit-up.
 await page.locator('[data-ticket-side=buy]').click();await page.locator('#ticket-tif').selectOption('IOC');await page.locator('[data-ticket-preset="1"]').click();assert.equal(await page.locator('#ticket-quantity').inputValue(),'52','market IOC max is what the visible book can fill');
 await page.locator('#ticket-tif').selectOption('ROD');await page.locator('[data-ticket-preset="1"]').click();assert.equal(Number(await page.locator('#ticket-quantity').inputValue()),52+Math.floor((10000000-first.book.asks.reduce((sum,l)=>sum+l.quantity*(l.price_cents*1.000399+1),0))/(first.limit_up_cents*1.000399+1)),'market ROD max: the visible book, then the remainder reserved at limit-up');
 assert(gets.some(url=>url.searchParams.get('view')==='lite'),'UI polls lightweight snapshot');assert.deepEqual(errors,[]);
 console.log('PASS new direction controls, neutral/change basis, stock sync, reserved-aware position shortcuts, instruction filters, mobile confirmation rail and lightweight polling; all writes mocked');
}finally{await browser.close();}})().catch(error=>{console.error(error);process.exit(1)});
