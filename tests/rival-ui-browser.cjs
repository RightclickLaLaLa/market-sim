const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('assert');const path=require('path');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}});await page.addInitScript(()=>localStorage.setItem('tide-mode','advanced'));const errors=[];page.on('pageerror',e=>errors.push(e.message));await page.goto(process.env.MARKET_URL||'https://rightclickhohoho.dpdns.org');
 await page.waitForFunction(()=>document.querySelectorAll('#companies [data-symbol]').length===10);
 await page.locator('[data-symbol=RCAI]').click();
 await page.locator('#company-info summary').click();await page.waitForTimeout(1300);const detail=await page.locator('#company-info').innerText();assert(detail.includes('競爭對手：')&&detail.includes('YZAI'),'RCAI detail names YZAI competitor');
 assert.equal(await page.locator('#company-count').innerText(),'10 檔');await page.screenshot({path:path.resolve('docs/ten-company-rivals.png'),fullPage:true});
 await page.setViewportSize({width:375,height:812});await page.locator('#companies [data-symbol=YZAI]').click();assert((await page.locator('#company-info').innerText()).includes('RCAI'),'company info stays open while polling');
 // The market index is the first item of the stock row on a phone and opens its own view.
 await page.locator('.index-row').click();assert((await page.locator('#company-detail').innerText()).includes('大盤指數'));assert.equal(await page.locator('#index-parts tbody tr').count(),10);assert(await page.locator('#book-section').isHidden(),'the index has no order book');await page.locator('#companies [data-symbol=YZAI]').click();assert(await page.locator('#book-section').isVisible());assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);
 console.log('PASS:10 companies,RCAI→YZAI and YZAI→RCAI visible,375px overflow,noJSerrors');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
