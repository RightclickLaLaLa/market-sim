// Browser test for public/history-chart.js on TradingView Lightweight Charts, against a mocked history API.
// node tests/history-chart-browser.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = path.resolve(__dirname, '..');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
(async () => {
 const browser = await chromium.launch({executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 try {
 const page = await browser.newPage({viewport:{width:1100,height:850}}), errors=[];
 page.on('pageerror',e=>errors.push(e.message));
 const requests=[]; let delay=0, empty=false, offline=false, closedFrom=Infinity;
 await page.route('http://history.test/**', async route => {
  const u = new URL(route.request().url());
  if (u.pathname !== '/game-api.php') return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><div id="chart" style="width:100%"></div><div style="height:2000px"></div>'});
  requests.push(u); const symbol=u.searchParams.get('symbol'); if(delay) await new Promise(r=>setTimeout(r,delay));
  if(offline) return route.abort('failed');
  const end=Date.parse(u.searchParams.get('to')||'2026-12-04T03:00:00Z'), start=Date.parse(u.searchParams.get('from')||'2026-11-17T00:00:00Z');
  const step=Number(u.searchParams.get('interval')), n=empty?0:Math.max(0,Math.floor((Math.min(end,closedFrom)-start)/1000/step)+1);
  const points=[...Array(n)].map((_,i)=>{const at=new Date(Math.floor(start/1000/step)*step*1000+i*step*1000).toISOString(),o=10000+Math.round(300*Math.sin(i/7));return {at,open_cents:o,high_cents:o+60,low_cents:o-50,close_cents:o+(i%3-1)*20,count:5,first_at:at,last_at:at,gap_before:false,incomplete:i===n-1,volume:100+i};});
  const events=n>3?[{at:points[Math.floor(n/2)].at,title:'測試利多消息',sentiment:'positive',strength:'high',impact_bps:120},{at:points[3].at,title:'測試利空消息',sentiment:'negative',strength:'medium',impact_bps:-80}]:[];
  return route.fulfill({contentType:'application/json',body:JSON.stringify({symbol,available:{from:'2026-11-17T00:00:00Z',to:new Date(end).toISOString()},requested:{from:new Date(start).toISOString(),to:new Date(end).toISOString()},points,events,interval_seconds:step,gaps:[],has_partial_bar:false})});
 });
 const boot = async () => {
  await page.goto('http://history.test/');
  await page.addStyleTag({content:read('public/history-chart.css')});
  await page.addScriptTag({content:read('public/vendor/lightweight-charts/lightweight-charts.standalone.production.js')});
  await page.addScriptTag({content:read('public/parts.js')});
  await page.addScriptTag({content:read('public/history-chart.js')});
  await page.evaluate(()=>window.chart=new MarketHistoryChart(document.querySelector('#chart'),{symbol:'RCAI',name:'右鍵AI'}));
  await page.waitForFunction(()=>document.querySelector('.mh-legend')?.textContent.includes('一筆'));
 };
 await boot();
 assert.equal(await page.evaluate(()=>typeof MarketHistoryChart),'function');
 assert.equal(requests[0].searchParams.get('interval'),'900','a day is drawn in 15-minute candles');
 const shown=()=>page.evaluate(()=>{const r=chart.chart.timeScale().getVisibleLogicalRange();return Math.min(chart.bars.length-1,Math.floor(r.to))-Math.ceil(r.from)+1;});
 for(let i=0;i<40&&Math.abs(await shown()-96)>1;i++)await page.waitForTimeout(50); assert.ok(Math.abs(await shown()-96)<=1,'default range shows one day: '+await shown());
 assert.ok(await page.locator('.mh-canvas canvas').count()>0,'Lightweight Charts canvas rendered');
 assert.ok(await page.locator('#tv-attr-logo').count()===1,'TradingView attribution logo kept (Apache-2.0 notice)');
 const legend=await page.locator('.mh-legend').innerText(); assert.ok(legend.includes('近 1 日')&&legend.includes('最高')&&legend.includes('%'),'summary of the range on screen');
 await page.locator('.mh-canvas').hover({position:{x:400,y:150}}); await page.waitForTimeout(100); const hovered=await page.locator('.mh-legend').innerText(); assert.ok(['開','高','低','收','量'].every(x=>hovered.includes(x)),'hovering shows that candle'); await page.mouse.move(5,5);
 assert.equal(await page.evaluate(()=>chart.events.length),2,'events loaded for the hover note');
 // price lines from the quote, and the cost line only when a cost is given
 await page.evaluate(()=>chart.updateQuote({symbol:'RCAI',reference_cents:10000,limit_up_cents:11000,limit_down_cents:9000},null,10250));
 assert.deepEqual(await page.evaluate(()=>Object.keys(chart.lines).sort()),['cost','down','ref','up']);
 await page.evaluate(()=>chart.updateQuote({symbol:'RCAI',reference_cents:10000,limit_up_cents:11000,limit_down_cents:9000},null,null));
 assert.ok(!(await page.evaluate(()=>'cost' in chart.lines)),'no cost line without a holding');
 // chart type, MA and volume toggles persist
 await page.locator('.mh-settings summary').click(); await page.getByLabel('圖形').selectOption('line'); await page.getByLabel('均線 MA5／MA20').check();
 const pref=await page.evaluate(()=>JSON.parse(localStorage.getItem('market-history-preferences-v3'))); assert.equal(pref.type,'line'); assert.equal(pref.ma,true);
 await page.getByLabel('圖形').selectOption('auto'); await page.locator('.mh-canvas').click({position:{x:60,y:60}}); assert.ok(await page.getByLabel('圖形').isHidden(),'clicking elsewhere closes the settings');
 // live polling: a new batch refetches once, the same batch does not
 let n=requests.length; const count=await page.evaluate(()=>chart.bars.length); await page.evaluate(()=>chart.updateQuote({symbol:'RCAI'},'2026-12-04T03:00:05Z')); await page.waitForTimeout(150);
 assert.equal(requests.length,n+1,'new batch refetches while live'); assert.ok(Date.parse(requests.at(-1).searchParams.get('to'))-Date.parse(requests.at(-1).searchParams.get('from'))<=901000,'a refresh only asks for the newest candle'); const kept=await page.evaluate(()=>chart.bars.length)-count; assert.ok(kept>=0&&kept<=1,'and keeps the rest');
 await page.evaluate(()=>chart.updateQuote({symbol:'RCAI'},'2026-12-04T03:00:05Z')); await page.waitForTimeout(80); assert.equal(requests.length,n+1,'same batch does not refetch');
 // infinite history: scrolling to the left edge loads the span before the first bar
 n=requests.length; const first=await page.evaluate(()=>chart.bars[0].time);
 await page.evaluate(()=>{chart.userMoved=true;chart.settleUntil=0;chart.chart.timeScale().setVisibleLogicalRange({from:-3,to:40});}); await page.waitForTimeout(300);
 assert.ok(requests.length>n,'older page requested'); assert.ok(Date.parse(requests.at(-1).searchParams.get('to'))<(first-28800)*1000,'older page ends before the first bar');
 assert.ok(await page.evaluate(f=>chart.bars[0].time<f,first),'older bars prepended');
 assert.ok(await page.locator('[data-action=live]').isVisible(),'scrolled back shows 回到即時');
 n=requests.length; await page.evaluate(()=>chart.updateQuote({symbol:'RCAI'},'2026-12-04T03:00:10Z')); await page.waitForTimeout(80); assert.equal(requests.length,n,'paused history does not refetch');
 await page.getByRole('button',{name:'回到即時',exact:true}).click(); await page.waitForTimeout(150); assert.ok(await page.locator('[data-action=live]').isHidden());
 // plain wheel keeps page scrolling; ctrl+wheel zooms the chart
 assert.equal(await page.locator('.mh-canvas').evaluate(el=>{const e=new WheelEvent('wheel',{deltaY:100,bubbles:true,cancelable:true});el.dispatchEvent(e);return e.defaultPrevented;}),false,'plain wheel scrolls the page');
 assert.equal(await page.locator('.mh-canvas').evaluate(el=>{const e=new WheelEvent('wheel',{deltaY:-100,ctrlKey:true,bubbles:true,cancelable:true});el.dispatchEvent(e);return e.defaultPrevented;}),true,'ctrl+wheel zooms');
 // symbol race: the last symbol wins
 delay=200; await page.evaluate(()=>chart.setSymbol('OLD')); await page.waitForTimeout(20); delay=0; await page.evaluate(()=>chart.setSymbol('NEW')); await page.waitForTimeout(300);
 assert.equal(await page.locator('.mh-chart').getAttribute('data-history-symbol'),'NEW'); assert.ok(await page.evaluate(()=>chart.bars.length>0));
 // every range has its own candle size and shows a readable number of candles; short ranges are a line, long ones candles
 for(const [name,sec,bars,type] of [['15 分',30,30,'area'],['1 小時',60,60,'area'],['4 小時',300,48,'area'],['1 日',900,96,'candles'],['1 週',3600,168,'candles']]){
  await page.getByRole('button',{name,exact:true}).click(); await page.waitForTimeout(200);
  assert.equal(requests.at(-1).searchParams.get('interval'),String(sec)); assert.ok(Math.abs(await shown()-bars)<=1,`${name} shows ${bars} candles, got ${await shown()}`); assert.equal(await page.evaluate(()=>chart.drawn),type); assert.ok((await page.locator('.mh-legend').innerText()).includes('近 '+name),name+' summary');
 }
 // the market was offline for the last 30 hours (longer than one request reaches): the range is filled with the candles before it
 closedFrom=Date.now()-30*3600000; await page.getByRole('button',{name:'1 小時',exact:true}).click(); await page.waitForTimeout(300);
 assert.ok(Math.abs(await shown()-60)<=1,'offline market still fills the range'); assert.ok(!(await page.locator('.mh-legend').innerText()).includes('近 1 小時'),'and the summary says since when'); closedFrom=Infinity;
 offline=true; await page.getByRole('button',{name:'15 分',exact:true}).click(); await page.waitForTimeout(100); assert.ok((await page.locator('.mh-status').innerText()).includes('無法載入')); offline=false;
 await page.getByRole('button',{name:'重試',exact:true}).click(); await page.waitForTimeout(100); assert.equal(await page.locator('.mh-status').innerText(),'');
 empty=true; await page.getByRole('button',{name:'1 小時',exact:true}).click(); await page.waitForTimeout(100); assert.ok((await page.locator('.mh-status').innerText()).includes('沒有報價')); empty=false;
 // mobile
 await page.setViewportSize({width:375,height:850}); await page.getByRole('button',{name:'1 日',exact:true}).click(); await page.waitForTimeout(200);
 assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=375),'375px must not overflow');
 await page.screenshot({path:path.join(require('node:os').tmpdir(),'market-history-chart-mobile.png')});
 assert.deepEqual(errors,[]);
 console.log('PASS history chart: Lightweight Charts render, attribution, legend, events, price/cost lines, preferences, live refetch, infinite history, wheel, symbol race, errors, 375px');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exit(1)});
