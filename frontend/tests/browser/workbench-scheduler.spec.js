import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
const baseline=process.env.DFH_SCHEDULER_BASELINE==='true'
async function login(page){
 await page.clock.install({time:new Date('2026-11-28T04:00:00Z')});await page.clock.pauseAt(new Date('2026-11-28T04:00:01Z'))
 await page.addInitScript(()=>{Math.random=()=>0.5;localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:true,autoRegion:true}))})
 let signature='one',failed=false;const full=[],stamps=[]
 await page.route('**/api/bets/tema?*',async route=>{full.push({at:await page.evaluate(()=>Date.now()),page:Number(new URL(route.request().url()).searchParams.get('page'))});if(failed){await route.fulfill({status:503,json:{message:'隔离完整读取失败'}});return}await route.continue()})
 await page.route('**/api/bets/workbench-read/orders?*',async route=>{const response=await route.fetch(),body=await response.json();body.data.revision=signature;stamps.push(await page.evaluate(()=>Date.now()));await route.fulfill({response,json:body})})
 await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}});expect((await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}})).ok()).toBe(true)
 const firstResponse=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/bets/tema'&&response.request().method()==='GET')
 await page.goto('/sales');expect((await firstResponse).ok()).toBe(true);await expect(page.locator('.intake-empty,.order-list [data-order-id]').first()).toBeVisible();await page.waitForTimeout(100)
 return{full,stamps,change:()=>signature='changed',fail:value=>failed=value}
}
async function cycle(page,fixture,ms=2000){const before=fixture.stamps.length;await page.clock.runFor(ms);await expect.poll(()=>fixture.stamps.length).toBeGreaterThan(before);await page.waitForTimeout(100)}
test('unchanged signatures keep polling while suppressing redundant full order reads',async({page})=>{
 const f=await login(page);await cycle(page,f);const first=f.full.length
 await cycle(page,f);await cycle(page,f);const repeated=f.full.length-first
 const report={kind:'Actual local read APIs with controlled revision stamp and browser clock;no source or business writes',firstFullReads:first,repeatedFullReads:repeated,signatureReads:f.stamps.length}
 await fs.writeFile(`../docs/verification/workbench-scheduler-${baseline?'before':'after'}-20261128.json`,JSON.stringify(report,null,2)+'\n')
 if(baseline)expect(repeated).toBe(2);else expect(repeated).toBe(0)
})
test('a changed signature rereads promptly; failed full reads do not consume the success checkpoint',async({page})=>{
 test.skip(baseline,'Signature checkpoint behavior')
 const f=await login(page);await cycle(page,f);const before=f.full.length;f.change();f.fail(true)
 await cycle(page,f);expect(f.full.length).toBe(before+1);await expect(page.locator('.order-error')).toContainText('隔离完整读取失败')
 await cycle(page,f);expect(f.full.length).toBe(before+2);f.fail(false);await cycle(page,f);expect(f.full.length).toBe(before+3)
 await cycle(page,f);expect(f.full.length).toBe(before+3)
})
test('continuous business hints and visibility resume advance one poll without extending its deadline',async({page})=>{
 test.skip(baseline,'Current source scheduler hint')
 const f=await login(page);await cycle(page,f);const before=f.stamps.length
 await page.clock.runFor(100)
 await page.evaluate(()=>{for(let i=0;i<20;i++)window.dispatchEvent(new Event('dafuhao:wechat-business-changed'));document.dispatchEvent(new Event('visibilitychange'))})
 await page.clock.runFor(499);expect(f.stamps.length).toBe(before)
 await page.clock.runFor(1);await expect.poll(()=>f.stamps.length).toBe(before+1)
 await page.clock.runFor(1000);expect(f.stamps.length).toBe(before+1)
 await page.getByRole('switch',{name:'自动刷新单据'}).uncheck();const full=f.full.length
 await page.evaluate(()=>window.dispatchEvent(new Event('dafuhao:wechat-business-changed')));await page.clock.runFor(4000);await page.waitForTimeout(150);expect(f.full.length).toBe(full)
})
test('unchanged data gets a full thirty-second recheck and an explicit refresh bypasses the checkpoint',async({page})=>{
 test.skip(baseline,'Successful-read deadline')
 const f=await login(page);await cycle(page,f);const initial=f.full.length
 for(let i=0;i<14;i++)await cycle(page,f)
 expect(f.full.length).toBe(initial)
 await cycle(page,f);expect(f.full.length).toBe(initial+1)
 await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect.poll(()=>f.full.length).toBe(initial+2)
})
test('a draft blocks a changed signature until cleared instead of marking it applied',async({page})=>{
 test.skip(baseline,'Draft guard with signature cache')
 const f=await login(page);await cycle(page,f);const initial=f.full.length
 await page.getByLabel('原文录入',{exact:true}).fill('未提交草稿');f.change();await cycle(page,f);expect(f.full.length).toBe(initial)
 await page.getByRole('button',{name:'清空',exact:true}).click();await page.locator('.params b').click();await cycle(page,f);await expect.poll(()=>f.full.length).toBeGreaterThan(initial)
})
