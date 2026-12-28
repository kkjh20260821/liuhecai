import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const entry=ADMIN_ENTRY,base='/api/admin/lottery',panel=page=>page.locator('.dfh-lottery-manual'),editDialog=page=>page.getByRole('dialog',{name:/修改开奖结果|开启下一期|确认设为本期/})
async function values(response,status=200){expect(response.status(),await response.text()).toBe(status);return (await response.json()).data}
async function login(page){await values(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(entry);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false');await expect(panel(page).getByRole('heading',{name:'澳门期次目录'})).toBeVisible()}
async function pause(page){await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')))}
const wall=value=>new Date(value.getTime()+8*3600000).toISOString().slice(0,19)
async function editCurrent(page){
 const current=await values(await page.request.get(base+'/current?lotteryCode=MACAU')),all=await values(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100')),wanted=Math.floor(all.items.findIndex(r=>r.issueNumber===current.issueNumber)/20)+1
 let actual=Number((await panel(page).locator('.lottery-pages b').innerText()).split('/')[0].trim())
 while(actual!==wanted){await panel(page).getByRole('button',{name:actual<wanted?'下一页':'上一页',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false');actual=Number((await panel(page).locator('.lottery-pages b').innerText()).split('/')[0].trim())}
 await panel(page).locator(`[data-issue="${current.issueNumber}"]`).getByRole('button',{name:/^(录入开奖|修改开奖)$/}).click();await expect(editDialog(page)).toBeVisible();return current
}

test('manual results and clearing are authoritative across admin and business GET without settlement',async({page})=>{
 await login(page);const before=await values(await page.request.get('/api/admin/issues'));const current=await editCurrent(page)
 await editDialog(page).getByLabel('正码1',{exact:true}).fill('01');await editDialog(page).getByRole('button',{name:'保存修改',exact:true}).click();await expect(editDialog(page).getByRole('alert')).toContainText('全部填写或全部留空');await expect(editDialog(page).getByLabel('正码2',{exact:true})).toBeEnabled()
 for(let i=1;i<=7;i++)await editDialog(page).getByLabel(i===7?'特码':'正码'+i,{exact:true}).fill(String(i).padStart(2,'0'))
 await editDialog(page).getByRole('button',{name:'保存修改',exact:true}).click();await expect(editDialog(page)).toHaveCount(0);await expect(panel(page).locator(`[data-issue="${current.issueNumber}"] .result-ball`)).toHaveCount(7)
 const saved=await values(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'));const row=saved.items.find(r=>r.issueNumber===current.issueNumber);expect(row.winningNumbers.map(b=>b.number)).toEqual(['01','02','03','04','05','06','07']);expect(row.status).toBe('CLOSED')
 await values(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await values(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
 const business=await values(await page.request.get('/api/issues?lotteryCode=MACAU'));expect(business.items.find(r=>r.issueNumber===current.issueNumber).winningNumbers).toEqual(row.winningNumbers)
 const people=await values(await page.request.get('/api/salespersons'));const denied=await page.request.post('/api/bets/manual',{data:{requestId:crypto.randomUUID(),salespersonId:String(people[0].id),lotteryCode:'MACAU',issueNumber:current.issueNumber,playCode:'特码',items:[{number:8,amount:'1.00'}]}});expect(denied.status()).toBe(409);expect((await denied.json()).code).toBe('ISSUE_CLOSED')
 await editCurrent(page);for(let i=1;i<=7;i++)await editDialog(page).getByLabel(i===7?'特码':'正码'+i,{exact:true}).fill('')
 await editDialog(page).getByRole('button',{name:'保存修改',exact:true}).click();await expect(editDialog(page)).toHaveCount(0);await expect(panel(page).locator(`[data-issue="${current.issueNumber}"] .result-ball`)).toHaveCount(0)
 expect((await values(await page.request.get('/api/admin/issues'))).markets.find(m=>m.code==='HONGKONG')).toEqual(before.markets.find(m=>m.code==='HONGKONG'))
 await page.screenshot({path:path.resolve('../docs/verification/local-lottery-manual-desktop.png'),fullPage:true})
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
 expect(await panel(page).evaluate(root=>[...root.querySelectorAll('.overview-card,.automation-card,.issue-list-card')].every(el=>{const b=el.getBoundingClientRect();return b.left>=-1&&b.right<=innerWidth+1}))).toBe(true)
 await page.screenshot({path:path.resolve('../docs/verification/local-lottery-manual-mobile.png'),fullPage:false})
})

test('opening requires explicit issue/time, persists a future schedule and retries a lost receipt',async({page})=>{
 await login(page);const old=await values(await page.request.get(base+'/current?lotteryCode=MACAU'))
 await panel(page).getByRole('button',{name:'开启下一期',exact:true}).click();await expect(editDialog(page).getByLabel('期号',{exact:true})).toHaveValue('')
 const tomorrow=new Date(Date.now()+86400000),year=tomorrow.getUTCFullYear(),issue=String(year)+'888';await editDialog(page).getByLabel('期号',{exact:true}).fill(issue);await editDialog(page).getByLabel('开奖时间',{exact:true}).fill(wall(tomorrow))
 let committed=false;await page.route('**/api/admin/lottery/next-opening?lotteryCode=MACAU',async route=>{if(route.request().method()!=='POST')return route.continue();await route.fetch();committed=true;await route.abort('failed')})
 await editDialog(page).getByRole('button',{name:'确认开期',exact:true}).click();await expect.poll(()=>committed).toBe(true);await expect(editDialog(page).getByRole('alert')).toContainText('保存未确认');await expect(editDialog(page).getByLabel('期号',{exact:true})).toBeDisabled()
 await page.unroute('**/api/admin/lottery/next-opening?lotteryCode=MACAU');await editDialog(page).getByRole('button',{name:'重试保存',exact:true}).click();await expect(editDialog(page)).toHaveCount(0)
 const list=await values(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'));expect(list.items.filter(r=>r.issueNumber===issue)).toHaveLength(1);expect(list.items.find(r=>r.issueNumber===issue).status).toBe('CLOSED')
 expect((await values(await page.request.get(base+'/current?lotteryCode=MACAU'))).issueNumber).toBe(old.issueNumber)
})

test('manual current confirmation and server pagination operate on selected market',async({page})=>{
 await login(page);await panel(page).getByRole('button',{name:'下一页',exact:true}).click();await expect(panel(page).locator('.lottery-pages b')).toContainText('2 /');await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false');expect(await panel(page).locator('tbody tr[data-issue]').count()).toBeGreaterThan(0)
 const selected=await panel(page).locator('tbody tr[data-issue]').first().getAttribute('data-issue');await panel(page).locator('tbody tr[data-issue]').first().getByRole('button',{name:'设为本期',exact:true}).click();await expect(editDialog(page)).toContainText(selected);await editDialog(page).getByRole('button',{name:'确认设为本期',exact:true}).click();await expect(editDialog(page)).toHaveCount(0)
 expect((await values(await page.request.get(base+'/current?lotteryCode=MACAU'))).issueNumber).toBe(selected)
 await panel(page).getByRole('button',{name:'香港',exact:true}).click();await expect(panel(page).getByRole('heading',{name:'香港期次目录'})).toBeVisible();await expect(panel(page).locator('.lottery-pages b')).toContainText('1 / 1')
 const settled=panel(page).locator('tbody tr').filter({hasText:'已结算'});await expect(settled.getByRole('button',{name:/^(录入开奖|修改开奖)$/})).toBeDisabled()
})

test('stale result edits retain the draft and require explicit version review',async({page})=>{
 await login(page);const current=await editCurrent(page);const list=await values(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'));const row=list.items.find(r=>r.issueNumber===current.issueNumber)
 await editDialog(page).getByLabel('正码1',{exact:true}).fill('09')
 await values(await page.request.put(base+'/issues/'+row.issueNumber+'?lotteryCode=MACAU',{data:{openAt:row.openAt,drawAt:row.drawAt,numbers:[],expectedRevision:row.revision,requestId:crypto.randomUUID()}}))
 for(let i=2;i<=7;i++)await editDialog(page).getByLabel(i===7?'特码':'正码'+i,{exact:true}).fill(String(i))
 await editDialog(page).getByRole('button',{name:'保存修改',exact:true}).click();await expect(editDialog(page).getByRole('alert')).toContainText('期次或配置已变化');await expect(editDialog(page).getByLabel('正码1',{exact:true})).toHaveValue('09')
 await editDialog(page).getByRole('button',{name:'重新读取核对',exact:true}).click();await expect(editDialog(page).getByLabel('正码1',{exact:true})).toHaveValue('')
})

test('revoked session removes manual page and pending edit data',async({page})=>{
 await login(page);await editCurrent(page);await page.request.post('/api/admin/auth/logout',{data:{}})
 // The live session stream may remove the editor before its next save click.
 await Promise.race([page.waitForURL(/login\?expired=1/),editDialog(page).getByRole('button',{name:'保存修改',exact:true}).click()])
 await expect(page).toHaveURL(/login\?expired=1/);await expect(panel(page)).toHaveCount(0)
})

test('real timed close rejects a formerly valid order and changes the workbench signature without timer writes',async({page})=>{
 await login(page);const current=await values(await page.request.get(base+'/current?lotteryCode=MACAU')),list=await values(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100')),row=list.items.find(r=>r.issueNumber===current.issueNumber)
 const start=Date.now();await values(await page.request.put(base+'/issues/'+row.issueNumber+'?lotteryCode=MACAU',{data:{openAt:new Date(start-3600000).toISOString(),drawAt:new Date(start+12000).toISOString(),numbers:[],expectedRevision:row.revision,requestId:crypto.randomUUID()}}))
 await values(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await values(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
 const people=await values(await page.request.get('/api/salespersons')),input={requestId:crypto.randomUUID(),salespersonId:String(people[0].id),lotteryCode:'MACAU',issueNumber:row.issueNumber,playCode:'特码',items:[{number:8,amount:'1.00'}]}
 const before=await values(await page.request.get('/api/bets/workbench-read/orders?lotteryCode=MACAU&issueNumber='+row.issueNumber))
 const receipt=await values(await page.request.post('/api/bets/manual',{data:input}),201);expect(receipt.order.totalAmount).toBe('1.00')
 const afterOrder=await values(await page.request.get('/api/bets/workbench-read/orders?lotteryCode=MACAU&issueNumber='+row.issueNumber));expect(afterOrder.revision).not.toBe(before.revision)
 await expect.poll(async()=>((await values(await page.request.get('/api/current-issue?lotteryCode=MACAU'))).status),{timeout:20000,intervals:[500]}).toBe('CLOSED')
 const afterClose=await values(await page.request.get('/api/bets/workbench-read/orders?lotteryCode=MACAU&issueNumber='+row.issueNumber));expect(afterClose.access.revision).not.toBe(afterOrder.access.revision)
 const response=await page.request.post('/api/bets/manual',{data:{...input,requestId:crypto.randomUUID()}});expect(response.status()).toBe(409);expect((await response.json()).code).toBe('ISSUE_CLOSED')
 const orders=await values(await page.request.get('/api/bets?lotteryCode=MACAU'));expect(orders.items.filter(r=>r.requestId===input.requestId)).toHaveLength(1)
})

test('refresh preserves unsaved settings with their original revision until explicit review',async({page})=>{
 await login(page);const settings=await values(await page.request.get(base+'/settings/MACAU'));await panel(page).getByLabel('平台基准开盘',{exact:true}).fill('16:25:00')
 await values(await page.request.put(base+'/settings/MACAU',{data:{autoMode:false,openTime:'15:15:00',drawTime:settings.drawTime,expectedRevision:settings.revision,requestId:crypto.randomUUID()}}))
 await panel(page).getByRole('button',{name:'↻ 刷新开奖数据',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false');await expect(panel(page).getByLabel('平台基准开盘',{exact:true})).toHaveValue('16:25:00')
 await panel(page).getByRole('button',{name:'保存手动设置',exact:true}).click();await expect(panel(page).getByRole('alert')).toContainText('期次或配置已变化');await panel(page).getByRole('button',{name:'恢复服务器设置',exact:true}).click();await expect(panel(page).getByLabel('平台基准开盘',{exact:true})).toHaveValue('15:15:00')
})
