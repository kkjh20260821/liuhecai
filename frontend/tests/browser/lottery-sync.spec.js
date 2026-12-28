import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/lottery',panel=page=>page.locator('.dfh-lottery-manual'),dialog=page=>page.getByRole('dialog',{name:'开奖数据源',exact:true})
async function data(r,status=200){expect(r.status(),await r.text()).toBe(status);return (await r.json()).data}
async function login(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(ADMIN_ENTRY);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false')}
async function source(page,name,suffix,priority){return data(await page.request.post(base+'/sources?lotteryCode=MACAU',{data:{name,endpoint:'http://127.0.0.1:8794'+suffix,priority,format:'STANDARD_JSON',enabled:true,revision:0,requestId:crypto.randomUUID()}}))}
async function mode(page,value){const s=await data(await page.request.get(base+'/settings/MACAU'));return data(await page.request.put(base+'/settings/MACAU',{data:{autoMode:value,openTime:s.openTime,drawTime:s.drawTime,expectedRevision:s.revision,requestId:crypto.randomUUID()}}))}

test('independent worker reads actual HTTP fallback and applies directory seen by ordinary account',async({page})=>{
 await login(page);await source(page,'Broken primary','/bad',1);await source(page,'Accepted backup','/sync-macau',2)
 await expect.poll(async()=> (await data(await page.request.get(base+'/settings/MACAU'))).syncStatus.workerAlive).toBe(true)
 await panel(page).getByRole('button',{name:'刷新开奖数据'}).click();await expect(panel(page).getByRole('switch',{name:'切换开奖运行方式'})).toBeEnabled()
 await panel(page).getByRole('switch',{name:'切换开奖运行方式'}).click();await expect(panel(page).getByRole('heading',{name:'当前为自动模式'})).toBeVisible()
 await expect.poll(async()=> (await data(await page.request.get(base+'/sources?lotteryCode=MACAU'))).active.sourceName,{timeout:15000}).toBe('Accepted backup')
 const sources=await data(await page.request.get(base+'/sources?lotteryCode=MACAU'));expect(sources.logs.some(l=>l.purpose==='SYNC'&&l.status==='INCOMPLETE'&&l.sourceName==='Broken primary')).toBe(true);expect(sources.logs.some(l=>l.purpose==='SYNC'&&l.status==='SYNCED')).toBe(true)
 const current=await data(await page.request.get(base+'/current?lotteryCode=MACAU'));expect(current.winningNumbers.map(b=>b.number)).toEqual(['01','02','03','04','05','06','07']);expect(current.scheduledIssueNumber).toMatch(/802$/)
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
 const business=await data(await page.request.get('/api/issues?lotteryCode=MACAU'));expect(business.items.find(r=>r.issueNumber===current.drawnIssueNumber).winningNumbers).toEqual(current.winningNumbers);expect(business.items.find(r=>r.issueNumber===current.drawnIssueNumber).status).toBe('CLOSED')
 await panel(page).getByRole('button',{name:'刷新开奖数据'}).click();await expect(panel(page).locator('.source-entry')).toContainText('Accepted backup')
 await page.screenshot({path:path.resolve('../docs/verification/local-lottery-sync-desktop.png'),fullPage:true})
 await page.setViewportSize({width:390,height:844});expect(await panel(page).evaluate(el=>el.getBoundingClientRect().right<=innerWidth+1)).toBe(true);await page.screenshot({path:path.resolve('../docs/verification/local-lottery-sync-mobile.png'),fullPage:true})
 await mode(page,false)
})

test('manual UI and API forbid test transport and switching back on reflects actual saved mode',async({page})=>{
 await login(page);await mode(page,false);await source(page,'Manual gating source','/sync-macau',5)
 await panel(page).getByRole('button',{name:'刷新开奖数据'}).click();await page.getByRole('button',{name:'管理开奖数据源',exact:true}).click();await expect(dialog(page)).toBeVisible()
 const row=dialog(page).locator('.source-row').filter({hasText:'Manual gating source'});await expect(row.getByRole('button',{name:'测试读取',exact:true})).toBeDisabled()
 const saved=(await data(await page.request.get(base+'/sources?lotteryCode=MACAU'))).sources.find(s=>s.name==='Manual gating source');await data(await page.request.post(base+'/sources/'+saved.id+'/test?lotteryCode=MACAU',{data:{}}),409)
 await dialog(page).getByRole('button',{name:'关闭数据源管理'}).click();await panel(page).getByRole('switch',{name:'切换开奖运行方式'}).click();await expect(panel(page).getByRole('switch')).toHaveAttribute('aria-checked','true')
 await panel(page).getByRole('switch').click();await expect(panel(page).getByRole('switch')).toHaveAttribute('aria-checked','false');expect((await data(await page.request.get(base+'/settings/MACAU'))).autoMode).toBe(false)
})

test('failed mode save keeps last persisted state and revoked session clears automatic state',async({page})=>{
 await login(page);await mode(page,false);await source(page,'Failure source','/sync-macau',10);await panel(page).getByRole('button',{name:'刷新开奖数据'}).click()
 await page.route('**/api/admin/lottery/settings/MACAU',async route=>{if(route.request().method()==='PUT')return route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({code:'UNAVAILABLE',message:'采集进程暂不可用',data:null})});return route.continue()})
 await panel(page).getByRole('switch').click();await expect(panel(page).getByRole('alert')).toContainText('采集进程暂不可用');await expect(panel(page).getByRole('switch')).toHaveAttribute('aria-checked','false');expect((await data(await page.request.get(base+'/settings/MACAU'))).autoMode).toBe(false)
 await page.unroute('**/api/admin/lottery/settings/MACAU');await page.request.post('/api/admin/auth/logout',{data:{}});await panel(page).getByRole('button',{name:'刷新开奖数据'}).click();await expect(page).toHaveURL(/login\?expired=1/)
})
