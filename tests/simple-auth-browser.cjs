const {chromium}=require('C:/Users/Administrator/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const assert=require('assert');const crypto=require('crypto');const path=require('path');
(async()=>{const browser=await chromium.launch({channel:'chrome',headless:true});try{
 const page=await browser.newPage({viewport:{width:375,height:812}});const errors=[];page.on('pageerror',e=>errors.push(e.message));const base='http://127.0.0.1:8098';
 await page.goto(base);await page.waitForFunction(()=>document.querySelector('#company-select').options.length>0);assert(await page.locator('#buy').isDisabled());
 const count=await page.locator('#company-select option').count();assert.equal(await page.locator('#company-count').innerText(),count+' 家虛擬公司');
 await page.goto(base+'/?auth=register');assert.equal(await page.locator('#wall-form input').count(),2);assert.equal(await page.locator('#wall-form input[name=username]').count(),0);
 await page.screenshot({path:path.resolve('docs/simple-auth-mobile.png'),fullPage:true});
 const name='雙欄驗收'+crypto.randomBytes(4).toString('hex');const password=crypto.randomBytes(12).toString('hex');
 await page.locator('#name').fill(name);await page.locator('#password').fill(password);await page.locator('#wall-submit').click();await page.waitForURL(base+'/');
 let state=await page.request.get(base+'/game-api.php').then(r=>r.json());assert.equal(state.user.username,name);assert.equal(state.user.name,name);assert.equal(state.user.role,'player');assert.equal(state.portfolio.cash_cents,10000000);
 const csrf=await page.locator('meta[name=csrf-token]').getAttribute('content');
 const duplicate=await page.request.post(base+'/game-api.php',{headers:{'X-CSRF-Token':csrf},data:{action:'register',name,username:'different_'+crypto.randomBytes(5).toString('hex'),password}});assert.equal(duplicate.status(),409,'Separate legacy username cannot bypass name uniqueness');
 await page.locator('[data-action=logout]').click();await page.waitForFunction(()=>document.querySelectorAll('#account a').length===2);
 await page.goto(base+'/?auth=register');await page.locator('#name').fill(name);await page.locator('#password').fill(password);await page.locator('#wall-submit').click();await page.locator('#wall-error').filter({hasText:'不可重複'}).waitFor();
 await page.locator('#login-tab').click();assert.equal(await page.locator('#wall-form input').count(),2);await page.locator('#wall-submit').click();await page.waitForURL(base+'/');await page.waitForFunction(()=>!!document.querySelector('#account [data-action=logout]'));
 state=await page.request.get(base+'/game-api.php').then(r=>r.json());assert.equal(state.portfolio.cash_cents,10000000);assert.equal(state.user.name,name);
 assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);console.log('PASS: Chrome375px twofields Chinese register/login, duplicate error,100k once,playerrole, anonymous readonly,dynamiccount,noJSerrors');
}finally{await browser.close()}})().catch(e=>{console.error(e);process.exit(1)});
