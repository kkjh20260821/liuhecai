import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
const baseline=process.env.DFH_READ_FAILURE_BASELINE==='true'
async function data(response){expect(response.ok(),await response.text()).toBe(true);return(await response.json()).data}
async function login(page){
 await page.clock.install({time:new Date('2026-11-28T04:00:00Z')});await page.clock.pauseAt(new Date('2026-11-28T04:00:01Z'))
 await page.addInitScript(()=>{Math.random=()=>.5;localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:true,autoRegion:true}))})
 let state='ok',revision='one',held,release;const stamps=[],full=[]
 await page.route('**/api/bets/tema?*',route=>{full.push(route.request().url());return route.continue()})
 await page.route('**/api/bets/workbench-read/orders?*',async route=>{
  stamps.push(state)
  if(state==='network')return route.abort('failed')
  if(state==='hold'){held=true;await new Promise(resolve=>release=resolve);return route.fulfill({status:403,json:{code:'FORBIDDEN',message:'旧范围禁止访问'}}).catch(()=>{})}
  if(state==='503')return route.fulfill({status:503,json:{code:'TEMPORARY_UNAVAILABLE',message:'隔离签名读取失败'}})
  if(state==='403')return route.fulfill({status:403,json:{code:'FORBIDDEN',message:'该业务员已禁止查看'}})
  if(state==='401')return route.fulfill({status:401,json:{code:'AUTH_REQUIRED',message:'当前会话已失效'}})
  if(state==='person')return route.fulfill({status:404,json:{code:'SALESPERSON_NOT_FOUND',message:'业务员不存在'}})
  const response=await route.fetch(),body=await response.json();body.data.revision=revision;await route.fulfill({response,json:body})
 })
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
 await page.goto('/sales');await expect(page.locator('.issue-view b').first()).toHaveText('2026801');await page.getByRole('button',{name:'进入结算业务员的快捷解析',exact:true}).click();await expect(page.locator('.order-list tbody tr')).toHaveCount(2);await page.waitForTimeout(100)
 const fixture={full,stamps,state:value=>state=value,change:()=>revision='two',held:()=>held,release:()=>release?.()}
 await cycle(page,fixture);return fixture
}
async function cycle(page,f,ms=2000){const count=f.stamps.length;await page.clock.runFor(ms);await expect.poll(()=>f.stamps.length).toBeGreaterThan(count);await page.waitForTimeout(100)}

test('failed signature reads preserve confirmed rows and suppress full-table fallthrough after checkpoint expires',async({page})=>{
 const f=await login(page),original=await page.locator('.order-list tbody').textContent(),before=f.full.length;f.state('503');await cycle(page,f,32000)
 const extra=f.full.length-before
 if(baseline)expect(extra).toBeGreaterThan(0);else expect(extra).toBe(0)
 expect(await page.locator('.order-list tbody').textContent()).toBe(original)
 await fs.writeFile(`../docs/verification/workbench-read-failure-${baseline?'before':'after'}-20261128.json`,JSON.stringify({kind:'Real local read data;controlled signature503 and browser clock',extraFullReads:extra,originalRowsRetained:true},null,2)+'\n')
 if(baseline)return
 f.state('network');await cycle(page,f,6000);expect(f.full.length).toBe(before)
 f.state('ok');f.change();await cycle(page,f);expect(f.full.length).toBe(before+1);await cycle(page,f);expect(f.full.length).toBe(before+1)
})

test('access denial removes old orders, selection, dialog and export surface without issuing full reads',async({page})=>{
 const f=await login(page),before=f.full.length;await page.locator('[data-order-id="settlement-win"] input[type=checkbox]').check();await page.locator('[data-order-id="settlement-win"]').getByRole('button',{name:'查看投注子项',exact:true}).click();await expect(page.locator('.order-items-presentation')).toBeVisible();f.state('403');await cycle(page,f)
 const count=await page.locator('.order-list tbody tr').count()
 if(baseline)expect(count).toBe(2);else{expect(count).toBe(0);await expect(page.locator('.order-items-presentation')).toHaveCount(0);await expect(page.locator('.order-error')).toContainText('该业务员已禁止查看');await expect(page.getByRole('button',{name:'删除全部',exact:true})).toBeDisabled();await expect(page.getByRole('button',{name:'导出表格',exact:true})).toBeDisabled();expect(f.full.length).toBe(before)}
 await fs.writeFile(`../docs/verification/workbench-read-denial-${baseline?'before':'after'}-20261128.json`,JSON.stringify({kind:'Controlled403 against actual local populated order page',remainingRows:count,extraFullReads:f.full.length-before},null,2)+'\n')
 if(baseline)return
 f.state('ok');await cycle(page,f);await expect(page.locator('.order-list tbody tr')).toHaveCount(2);await expect(page.locator('.order-error')).toHaveCount(0);expect(await page.locator('.order-list tbody input[type=checkbox]:checked').count()).toBe(0)
})

test('signature timeout cannot fall through or consume checkpoint; later success recovers',async({page})=>{
 test.skip(baseline);const f=await login(page),before=f.full.length;f.state('hold');await cycle(page,f);await expect.poll(f.held).toBe(true);await page.clock.runFor(32000);await page.waitForTimeout(100);expect(f.full.length).toBe(before);f.state('ok');f.release();await page.waitForTimeout(100);f.change();await cycle(page,f);await expect.poll(()=>f.full.length).toBe(before+1)
})

test('late denial from an older read cannot remove a newer explicitly refreshed table',async({page})=>{
 test.skip(baseline);const f=await login(page);f.state('hold');await cycle(page,f);await expect.poll(f.held).toBe(true);await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(page.locator('.order-list tbody tr')).toHaveCount(2);const before=f.full.length;f.state('ok');f.release();await page.waitForTimeout(150);await expect(page.locator('.order-list tbody tr')).toHaveCount(2);await expect(page.locator('.order-error')).toHaveCount(0);expect(f.full.length).toBe(before)
})

test('expired session and removed local salesperson revoke displayed read context and can recover',async({page})=>{
 test.skip(baseline);const f=await login(page)
 for(const [state,message] of [['401','当前会话已失效'],['person','业务员不存在']]){
  const before=f.full.length;f.state(state);await cycle(page,f);await expect(page.locator('.order-list tbody tr')).toHaveCount(0);await expect(page.locator('.order-error')).toContainText(message);expect(f.full.length).toBe(before)
  f.state('ok');await cycle(page,f);await expect(page.locator('.order-list tbody tr')).toHaveCount(2)
 }
})
