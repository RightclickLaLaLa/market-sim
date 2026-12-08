const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('node:assert/strict');
// Simple mode (the default) on a phone, with mocked orders: buy by amount, sell half, news buttons for administrators,
// hard features hidden, every button reachable, and the switch to advanced mode and back.
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await (await browser.newContext({viewport:{width:375,height:667},hasTouch:true,isMobile:true})).newPage(),errors=[],posts=[];page.on('pageerror',e=>errors.push(e.message));
 const base=process.env.MARKET_URL||'http://127.0.0.1:8080',fixture=await (await page.request.get(base+'/game-api.php')).json();
 const first=fixture.companies[0];Object.assign(first,{price_cents:10000,best_bid_cents:9990,best_ask_cents:10000,book:{bids:[{price_cents:9990,quantity:500}],asks:[{price_cents:10000,quantity:20},{price_cents:10050,quantity:2000}]},owned_quantity:10,available_quantity:10});
 const me={id:987654,name:'簡單模式測試',role:'player',quick:true};fixture.leaderboard=[{rank:1,name:'老玩家',is_me:false,joined_today:false,equity_cents:12000000,grants_cents:0,return_pct:20},{rank:2,name:'簡單模式測試',is_me:true,joined_today:true,equity_cents:10010000,grants_cents:0,return_pct:.1},{rank:3,name:'同學',is_me:false,joined_today:true,equity_cents:9900000,grants_cents:0,return_pct:-1}];let guest=true;
 const portfolio={positions:[{symbol:first.symbol,name:first.name,quantity:10,cost_basis_cents:90000,market_value_cents:100000,unrealized_cents:10000}],short_positions:[],cash_cents:9910000,available_cash_cents:9910000,reserved_cash_cents:0,equity_cents:10010000,return_pct:.1,initial_cash_cents:10000000,invested_cents:10000000,grants_cents:0,rank:2};
 await page.route('**/game-api.php*',async route=>{const r=route.request();
  if(r.method()==='GET'){if(new URL(r.url()).searchParams.get('resource'))return route.continue();const now=new Date();Object.assign(fixture,{server_time:now.toISOString(),worker_online:true,user:guest?null:me,membership:guest?null:{id:1},portfolio:guest?null:portfolio,orders:[],instructions:[],funding_history:[],clock:{rate:1}});Object.assign(fixture.competition,{status:'active',last_tick_at:now.toISOString(),next_tick_at:new Date(+now+5000).toISOString()});return route.fulfill({json:fixture})}
  const body=r.postDataJSON();posts.push(body);if(body.action==='quick_start'){guest=false;return route.fulfill({json:{ok:true,user:me}})}if(body.action==='admin_set_lively'){fixture.competition.lively_until=body.on?new Date(Date.now()+1200000).toISOString():null;return route.fulfill({json:{ok:true}})}return route.fulfill({json:body.action==='admin_publish_news'?{ok:true,intervention:{event_id:'x',event:{title:'測試消息'}}}:{ok:true,order:{instruction_id:20,status:'filled',price_cents:10045,fee_cents:400,quantity:body.quantity,filled_quantity:body.quantity}}})});
 // Nothing may cover a button that can be tapped: the point in its middle must belong to it.
 const reachable=s=>page.locator(s).evaluate(e=>{const r=e.getBoundingClientRect(),t=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return r.height>=44&&(t===e||e.contains(t))});
 const fits=async n=>assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'no sideways scrolling: '+n);
 await page.goto(base);await page.locator('#companies [data-symbol]').first().waitFor();
 assert.equal(await page.locator('body').getAttribute('data-mode'),'simple','simple is the default');
 for(const s of ['#order-ticket','#book-section','.activity','.mh-settings','button[data-mobile=trade]','.topbar nav','#admin-news'])assert(await page.locator(s).isHidden(),s+' is hidden');
 assert(await reachable('#simple-trade [data-start]'),'guest: start button');await fits('guest');
 // Start with a name only; the first purchase opens by itself.
 await page.locator('#simple-trade [data-start]').tap();assert.equal(await page.locator('#start-form input').count(),1,'one field');await page.locator('#start-name').fill('小明');assert(await reachable('#start-submit'));await page.locator('#start-submit').tap();
 await page.locator('#trade-dialog .simple-order').waitFor();assert.deepEqual(posts.pop(),{action:'quick_start',name:'小明'});await page.locator('#trade-back').tap();assert.equal(await page.locator('#account [data-action=logout]').count(),0,'no sign-out that would lose the account');await page.locator('#simple-trade [data-simple-side=buy]').waitFor();const card=await page.locator('#simple-trade').innerText();
 assert(card.includes('你有 10 股')&&card.includes('賺 NT$ 100（+11.1%）'),card);
 for(const side of ['buy','sell'])assert(await reachable(`[data-simple-side=${side}]`),side+' button reachable');
 await page.evaluate(()=>scrollTo(0,1e6));assert(await reachable('footer [data-mode-switch]').catch(()=>false)||await page.locator('footer').evaluate(e=>e.getBoundingClientRect().bottom<=document.querySelector('#simple-trade').getBoundingClientRect().top),'the trade bar does not cover the end of the page');
 // Buy: NT$ 10,000 at 100.00 (20 shares) and 100.50 gives 99 shares including fees.
 await page.locator('[data-simple-side=buy]').tap();assert.deepEqual(await page.locator('[data-choice]').allInnerTexts(),['NT$ 1,000','NT$ 10,000','NT$ 50,000','全部現金']);
 assert((await page.locator('.simple-result').innerText()).includes('99 股'));await page.waitForTimeout(1300);assert(await reachable('#trade-submit'));await page.locator('#trade-submit').tap();await page.waitForFunction(()=>!document.querySelector('#trade-dialog').open);
 const {idempotency_key,...buy}=posts.pop();assert(idempotency_key);assert.deepEqual(buy,{action:'order',symbol:first.symbol,side:'buy',quantity:99,order_type:'market',time_in_force:'IOC'});assert((await page.locator('#notice').innerText()).startsWith('買到了！'));
 // Sell half from the account page.
 await page.locator('button[data-mobile=account]').tap();assert((await page.locator('#portfolio-content').innerText()).includes('NT$ 100,100'));await fits('account');
 await page.locator('#portfolio-content [data-position-side=sell]').tap();await page.locator('[data-choice="0"]').tap();assert((await page.locator('.simple-result').innerText()).includes('賺'));await page.locator('#trade-submit').tap();await page.waitForFunction(()=>!document.querySelector('#trade-dialog').open);
 const sell=posts.pop();assert.equal(sell.side,'sell');assert.equal(sell.quantity,5);
 await page.locator('button[data-mobile=ranking]').tap();assert(await page.locator('#ranking').isVisible());assert.equal(await page.locator('button[data-mobile=ranking]').getAttribute('aria-current'),'page');await fits('ranking');
 assert.equal(await page.locator('#ranking tbody tr').count(),2,'people who joined today');assert((await page.locator('#ranking tr.me').innerText()).startsWith('1'));await page.locator('[data-ranking=all]').tap();assert.equal(await page.locator('#ranking tbody tr').count(),3);
 // The index cannot be bought.
 await page.locator('button[data-mobile=market]').tap();await page.locator('.index-row').tap();assert((await page.locator('#simple-trade').innerText()).includes('大盤不能買賣'));assert.equal(await page.locator('[data-simple-side]').count(),0);
 // Administrators get the news buttons, which then wait for the cooldown.
 me.role='admin';await page.locator(`.company-row[data-symbol=${first.symbol}]`).tap();await page.locator('#admin-news').waitFor();await page.locator(`[data-news=negative][data-news-target=${first.symbol}]`).tap();await page.waitForFunction(()=>document.querySelector('#admin-news-wait').textContent.includes('秒後'));
 const news=posts.pop();assert.equal(news.action,'admin_publish_news');assert.equal(news.sentiment,'negative');assert(await page.locator('[data-news]').first().isDisabled());await fits('admin');
 await page.locator('[data-lively="1"]').tap();await page.locator('[data-lively="0"]').waitFor();assert.deepEqual(posts.pop(),{action:'admin_set_lively',on:true});
 // Advanced and back.
 await page.locator('.mode-switch').tap();await page.waitForFunction(()=>document.body.dataset.mode==='advanced');await page.locator('button[data-mobile=trade]').tap();assert(await page.locator('#ticket-form').isVisible());assert(await page.locator('#simple-trade').isHidden());await fits('advanced');
 await page.locator('.mode-switch').tap();await page.waitForFunction(()=>document.body.dataset.mode==='simple');assert(await page.locator('#simple-trade').isVisible());
 assert.deepEqual(errors,[]);console.log('PASS: simple mode on a phone');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
