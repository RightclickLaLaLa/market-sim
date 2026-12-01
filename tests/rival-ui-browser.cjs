const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('assert');const path=require('path');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await page.goto(process.env.MARKET_URL||'https://rightclickhohoho.dpdns.org');
 await page.waitForFunction(()=>document.querySelectorAll('#companies [data-symbol]').length===10);
 await page.locator('[data-symbol=NOVA]').click();
 const detail=await page.locator('#company-detail').innerText();assert(detail.includes('競爭對手：')&&detail.includes('CHIP'),'NOVA detail names CHIP competitor');
 assert.equal(await page.locator('#company-count').innerText(),'10 家虛擬公司');await page.screenshot({path:path.resolve('docs/ten-company-rivals.png'),fullPage:true});
 await page.setViewportSize({width:375,height:812});await page.locator('#company-select').selectOption('CHIP');assert((await page.locator('#company-detail').innerText()).includes('NOVA'));assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);
 console.log('PASS:10 companies,NOVA→CHIPandCHIP→NOVA visible,375px overflow,noJSerrors');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
