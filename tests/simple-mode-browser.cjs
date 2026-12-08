const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('node:assert/strict');
// Simple mode (the default) on a phone, with mocked orders: the map, a company page, buy by amount, sell half, the result on
// the tide, milestones, news buttons for administrators, hard features hidden, every button reachable, the browser's back
// button, and the switch to advanced mode and back.
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await (await browser.newContext({viewport:{width:375,height:667},hasTouch:true,isMobile:true})).newPage(),errors=[],posts=[];page.on('pageerror',e=>errors.push(e.message));
 const base=process.env.MARKET_URL||'http://127.0.0.1:8080',fixture=await (await page.request.get(base+'/game-api.php')).json();
 const first=fixture.companies[0];Object.assign(first,{price_cents:10000,best_bid_cents:9990,best_ask_cents:10000,book:{bids:[{price_cents:9990,quantity:500}],asks:[{price_cents:10000,quantity:20},{price_cents:10050,quantity:2000}]},depth:null,owned_quantity:10,available_quantity:10});
 const me={id:987654,name:'簡單模式測試',role:'player',quick:true};fixture.leaderboard=[{rank:1,name:'老玩家',is_me:false,joined_today:false,equity_cents:12000000,grants_cents:0,return_pct:20},{rank:2,name:'簡單模式測試',is_me:true,joined_today:true,equity_cents:10010000,grants_cents:0,return_pct:.1},{rank:3,name:'同學',is_me:false,joined_today:true,equity_cents:9900000,grants_cents:0,return_pct:-1}];let guest=true;
 const portfolio={positions:[{symbol:first.symbol,name:first.name,quantity:10,cost_basis_cents:90000,market_value_cents:100000,unrealized_cents:10000}],short_positions:[],cash_cents:9910000,available_cash_cents:9910000,reserved_cash_cents:0,equity_cents:10010000,return_pct:.1,initial_cash_cents:10000000,invested_cents:10000000,grants_cents:0,rank:2};
 await page.route('**/game-api.php*',async route=>{const r=route.request();
  if(r.method()==='GET'){if(new URL(r.url()).searchParams.get('resource'))return route.continue();const now=new Date();Object.assign(fixture,{server_time:now.toISOString(),worker_online:true,user:guest?null:me,membership:guest?null:{id:1},portfolio:guest?null:portfolio,round:null,orders:[],instructions:[],funding_history:[],clock:{rate:1}});Object.assign(fixture.competition,{status:'active',last_tick_at:now.toISOString(),next_tick_at:new Date(+now+5000).toISOString()});return route.fulfill({json:fixture})}
  const body=r.postDataJSON();posts.push(body);if(body.action==='quick_start'){guest=false;return route.fulfill({json:{ok:true,user:me}})}if(body.action==='admin_set_lively'){fixture.competition.lively_until=body.on?new Date(Date.now()+1200000).toISOString():null;return route.fulfill({json:{ok:true}})}return route.fulfill({json:body.action==='admin_publish_news'?{ok:true,intervention:{event_id:'x',event:{title:'測試消息'}}}:{ok:true,order:{instruction_id:20,status:'filled',price_cents:10045,fee_cents:400,quantity:body.quantity,filled_quantity:body.quantity}}})});
 // Nothing may cover a button that can be tapped: the point in its middle must belong to it.
 const reachable=s=>page.locator(s).evaluate(e=>{const r=e.getBoundingClientRect(),t=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return r.height>=44&&(t===e||e.contains(t))});
 const fits=async n=>assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'no sideways scrolling: '+n);
 const done=async()=>{await page.locator('.tide-result').waitFor();await page.waitForTimeout(1500);const text=await page.locator('.tide-result').innerText();assert(await reachable('[data-close-trade]'));await page.locator('[data-close-trade]').tap();await page.waitForFunction(()=>!document.querySelector('#trade-dialog').open);await page.waitForTimeout(450);return text},settle=()=>page.waitForTimeout(700);
 // A poll that left before a sign-in changed the session id must not answer with a new, empty session.
 const poll=await fetch(base+'/game-api.php?view=lite',{headers:{cookie:'PHPSESSID=deaddeaddeaddeaddeaddead12'}});await poll.text();assert.equal(poll.headers.get('set-cookie'),null,'polling never sets a session cookie');
 await page.goto(base);await page.locator('.tile').first().waitFor();
 assert.equal(await page.locator('body').getAttribute('data-mode'),'simple','simple is the default');assert.equal(await page.locator('.tile').count(),10,'every company on the map');
 for(const s of ['#order-ticket','#book-section','.activity','.company-panel','button[data-mobile=trade]','.topbar nav','#admin-news','#company-money'])assert(await page.locator(s).isHidden(),s+' is hidden');
 assert(await page.evaluate(()=>{const m=document.querySelector('.map').getBoundingClientRect();return [...document.querySelectorAll('.tile')].every(t=>{const r=t.getBoundingClientRect(),s=t.firstElementChild;return r.width>=60&&r.height>=48&&r.right<=m.right+1&&r.bottom<=m.bottom+1&&s.scrollWidth<=s.clientWidth&&s.scrollHeight<=s.clientHeight})}),'tiles are large enough and their text fits');
 assert(await reachable('#simple-trade [data-start]'),'guest: start button');await fits('guest');
 const least=await page.evaluate(()=>{const caps=[13520,2455,303,5574,1658,1447,15880,1881,26915,14630];return Object.values(mapLayout(caps.map((v,i)=>({symbol:'S'+i,market_cap_cents:v*1e8})),358,400)).reduce((m,b)=>[Math.min(m[0],b[2]*3.58),Math.min(m[1],b[3]*4)],[999,999]);});assert(least[0]>=66&&least[1]>=60,'a company 90 times smaller still has room for its name: '+least);
 // A tile opens its company; start with a name only, and the first purchase opens by itself.
 await page.locator(`.tile[data-tile=${first.symbol}]`).tap();await settle();assert.equal(new URL(page.url()).hash,'#stock-'+first.symbol);assert((await page.locator('.s-head').innerText()).includes(first.name));await page.locator('#company-money .facts').waitFor();await fits('company');
 for(const t of ['在做什麼','誰在買賣','賺不賺錢','本益比','股利'])assert((await page.locator('.detail').innerText()).includes(t),t);
 await page.locator('[data-people=flow]').tap();assert.equal(await page.locator('.flow li').count(),6,'six kinds of traders');
 await page.locator('#simple-trade [data-start]').tap();await settle();assert.equal(await page.locator('#start-form input').count(),1,'one field');await page.locator('#start-name').fill('小明');assert(await reachable('#start-submit'));await page.locator('#start-submit').tap();
 await page.locator('#trade-dialog .simple-order').waitFor();assert.deepEqual(posts.pop(),{action:'quick_start',name:'小明'});await settle();await page.locator('[data-close="trade-dialog"]').tap();await settle();assert.equal(await page.locator('[data-action=logout]:visible').count(),0,'no sign-out that would lose the account');const card=await page.locator('#simple-trade').innerText();
 assert(card.includes('我有 10 股')&&card.includes('買價 90.00')&&card.includes('賺 $100（11.1%）'),card);
 for(const side of ['buy','sell'])assert(await reachable(`[data-simple-side=${side}]`),side+' button reachable');
 await page.evaluate(()=>scrollTo(0,1e6));await page.waitForTimeout(300);assert(await page.evaluate(()=>document.querySelector('#company-money').getBoundingClientRect().bottom<=document.querySelector('#simple-trade').getBoundingClientRect().top),'the trade bar does not cover the end of the page');assert(await page.locator('#mini').isVisible());
 // Buy: $10,000 at 100.00 (20 shares) and 100.50 gives 99 shares including fees. The slider ends at everything.
 await page.locator('[data-simple-side=buy]').tap();await settle();assert.deepEqual(await page.locator('[data-choice]').allInnerTexts(),['$1,000','$10,000','$50,000','全部']);
 await page.locator('.simple-slide').evaluate(e=>{e.value=e.max;e.dispatchEvent(new Event('input',{bubbles:true}))});assert.equal(await page.locator('[data-choice="3"]').getAttribute('aria-pressed'),'true');await page.locator('[data-choice="1"]').tap();
 assert((await page.locator('.simple-result').innerText()).includes('99 股'));assert(await reachable('#trade-submit'));await page.locator('#trade-submit').tap();
 const bought=await done();assert(bought.includes('買到了')&&bought.includes('99 股'),bought);const {idempotency_key,...buy}=posts.pop();assert(idempotency_key);assert.deepEqual(buy,{action:'order',symbol:first.symbol,side:'buy',quantity:99,order_type:'market',time_in_force:'IOC'});
 // Going back while the sheet is open closes only the sheet.
 await page.locator('[data-simple-side=buy]').tap();await settle();await page.goBack();await settle();assert(!await page.locator('#trade-dialog').evaluate(d=>d.open));assert(await page.locator('.s-head').isVisible());
 // Back to the map with the browser's own button, then sell half from the account page: 5 shares bought at 90 sold at 100.45.
 await page.goBack();await settle();assert(await page.locator('.map').isVisible());assert.equal(await page.locator('[data-simple-side]:visible').count(),0,'nothing to buy at home');
 await page.locator('button[data-mobile=account]').tap();await settle();const mine=await page.locator('#portfolio-content').innerText();assert(mine.includes('$100,100')&&mine.includes('成就'),mine);await fits('account');
 await page.locator('#portfolio-content [data-position-side=sell]').tap();await settle();await page.locator('[data-choice="0"]').tap();assert((await page.locator('.simple-result').innerText()).includes('賺'));await page.locator('#trade-submit').tap();
 const sold=await done();assert(sold.includes('賺到了')&&sold.includes('+$48'),sold);const sell=posts.pop();assert.equal(sell.side,'sell');assert.equal(sell.quantity,5);
 await page.locator('button[data-mobile=ranking]').tap();await settle();assert.equal(await page.locator('button[data-mobile=ranking]').getAttribute('aria-current'),'page');await fits('ranking');
 assert.equal(await page.locator('#ranking li').count(),3,'all ranked players shown directly');assert((await page.locator('#ranking li.me').innerText()).startsWith('2'));
 // Administrators get the news buttons, which then wait for the cooldown.
 me.role='admin';await page.locator('button[data-mobile=market]').tap();await settle();await page.locator(`.tile[data-tile=${first.symbol}]`).tap();await settle();await page.locator('#admin-news').waitFor();await page.locator(`[data-news=negative][data-news-target=${first.symbol}]`).tap();await page.waitForFunction(()=>document.querySelector('#admin-news-wait').textContent.includes('秒後'));
 const news=posts.pop();assert.equal(news.action,'admin_publish_news');assert.equal(news.sentiment,'negative');assert(await page.locator('[data-news]').first().isDisabled());await fits('admin');
 await page.locator('[data-lively="1"]').tap();await page.locator('[data-lively="0"]').waitFor();assert.deepEqual(posts.pop(),{action:'admin_set_lively',on:true});
 // Advanced and back.
 await page.locator('#back').tap();await settle();await page.locator('button[data-mobile=account]').tap();await settle();await page.locator('.mode-toggle [data-mode-switch=advanced]').tap();await page.waitForFunction(()=>document.body.dataset.mode==='advanced');await page.locator('button[data-mobile=trade]').tap();assert(await page.locator('#ticket-form').isVisible());assert(await page.locator('#simple-trade').isHidden());await fits('advanced');
 await page.locator('.mode-toggle [data-mode-switch=simple]').tap();await page.waitForFunction(()=>document.body.dataset.mode==='simple');
 assert.deepEqual(errors,[]);console.log('PASS: simple mode on a phone');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
