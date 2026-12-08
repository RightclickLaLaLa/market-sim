const assert=require('node:assert/strict');
const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}}),errors=[],posts=[];await page.addInitScript(()=>localStorage.setItem('tide-mode','advanced'));page.on('pageerror',e=>errors.push(e.message));
 const base=process.env.MARKET_URL||'http://127.0.0.1:8080';const state=await(await page.request.get(base+'/game-api.php?view=lite')).json();let role='admin';
 const eventId='11111111-1111-4111-8111-111111111111',now=new Date().toISOString(),expires=new Date(Date.now()+120000).toISOString();
 const event={id:eventId,source:'admin_agent',actor_name:'測試管理員',title:'測試管理員事件',scope:'company',target_id:'RCAI',target_name:'右鍵AI',sentiment:'positive',effects:[],affected_symbols:['RCAI'],active_at:now,expires_at:expires};
 const row={event_id:eventId,status:'active',actor_name:'測試管理員',key_label:'事件 Agent',title:'<img src=x onerror=alert(1)>',scope:'company',target_id:'RCAI',sentiment:'positive',strength:'medium',impact_bps:40,reason:'隔離操作驗證原因',active_at:now,expires_at:expires,created_at:now,cancelled_at:null,event};
 await page.route('**/game-api.php*',async route=>{const request=route.request(),resource=new URL(request.url()).searchParams.get('resource');
  if(request.method()==='POST'){const data=request.postDataJSON();posts.push(data);assert.equal(data.action,'admin_cancel_market_event');assert.equal(data.event_id,eventId);row.status='cancelled';row.cancelled_at=new Date().toISOString();return route.fulfill({json:{ok:true,intervention:row}});}
  if(resource==='api_keys')return route.fulfill({json:{keys:[{id:4,label:'事件 Agent',scope:'market_events',created_at:now,last_used_at:now,revoked_at:null}]}});
  if(resource==='api_activity')return route.fulfill({json:{activity:[]}});
  if(resource==='admin_market_events')return route.fulfill({json:{interventions:[row]}});
  if(resource==='history')return route.fulfill({json:{symbol:'RCAI',available:{from:null,to:null},requested:{from:now,to:now},points:[],gaps:[],interval_seconds:5}});
  state.user={id:987650,name:'市場管理驗收',role};state.membership={id:1};state.portfolio={positions:[],short_positions:[],cash_cents:10000000,available_cash_cents:10000000,equity_cents:10000000,reserved_cash_cents:0,rank:1};state.server_time=new Date().toISOString();state.worker_online=true;state.competition.last_tick_at=state.server_time;state.events=[event];return route.fulfill({json:state});
 });
 await page.goto(base+'/#api-keys');await page.waitForFunction(()=>document.querySelector('#account').textContent.includes('市場管理驗收'));
 assert.equal(await page.locator('#key-scope option[value=market_events]').count(),1,'admin market-events option exists');assert.equal(await page.locator('#key-scope option[value=market_events]').isDisabled(),false);
 await page.locator('#key-scope').selectOption('market_events');assert((await page.locator('#key-scope-help').innerText()).includes('不能交易'));assert((await page.locator('#key-list').innerText()).includes('市場事件'));
 await page.locator('#market-events-nav').click();await page.waitForSelector('[data-end-market-event]');assert((await page.locator('#market-event-list').innerText()).includes('隔離操作驗證原因'));assert.equal(await page.locator('#market-event-list img').count(),0);
 await page.locator('[data-end-market-event]').click();await page.locator('#end-event-reason').fill('測試已完成，停止後續影響');await page.locator('#end-event-submit').click();assert.equal(posts.length,0,'review stage cannot mutate');await page.locator('#end-event-submit').click();await page.waitForFunction(()=>!document.querySelector('#market-event-dialog').open);assert.equal(posts.length,1);assert.equal(posts[0].event_id,eventId);
 await page.goto(base+'/#events');await page.waitForFunction(()=>document.querySelector('#all-events').textContent.includes('管理員 Agent'));assert((await page.locator('#all-events').innerText()).includes('測試管理員'));
 role='player';await page.goto(base+'/#api-keys');await page.waitForFunction(()=>document.querySelector('#key-scope option[value=market_events]')?.disabled);assert(await page.locator('#market-events-nav').isHidden());
 await page.goto(base+'/#market-events');await page.waitForFunction(()=>document.querySelector('#market-events-denied')?.hidden===false);assert(await page.locator('#market-events-private').isHidden());
 role='admin';await page.setViewportSize({width:375,height:812});await page.goto(base+'/#market-events');await page.waitForFunction(()=>document.querySelector('#market-events-private')?.hidden===false);assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);
 console.log('PASS admin-only event key/control, precise scope labels, escaped event audit, two-stage termination, public source, player denial and mobile; all writes mocked');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1)});
