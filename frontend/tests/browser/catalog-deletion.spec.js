import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/lottery',query='?lotteryCode=MACAU',panel=page=>page.locator('.dfh-lottery-manual'),modal=page=>page.locator('.issue-deletion-dialog')
async function data(response,status=200){expect(response.status(),await response.text()).toBe(status);return(await response.json()).data}
async function admin(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(ADMIN_ENTRY);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false')}
async function business(page){await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))}
async function remove(page,issue){const task=await data(await page.request.post(base+'/deletions'+query+'&issueNumber='+issue,{data:{},headers:{'Idempotency-Key':crypto.randomUUID()}}));await expect.poll(async()=>(await data(await page.request.get(base+'/deletions'+query))).find(row=>row.id===task.id)?.status).toBe('COMPLETED');return task}

test('real current deletion removes period and draw from admin/business reads; other market quick recording still works',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));await admin(page)
 const listing=await data(await page.request.get(base+'/issues'+query)),row=listing.items.find(r=>r.issueNumber==='2026801')
 await data(await page.request.put(base+'/issues/2026801/current'+query,{data:{expectedRevision:row.revision,requestId:crypto.randomUUID()}}))
 await panel(page).getByRole('button',{name:/刷新开奖数据/}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false')
 const before=await data(await page.request.get(base+'/current'+query));expect(before.issueNumber).toBe('2026801')
 const foreign=await data(await page.request.get(base+'/issues?lotteryCode=HONG_KONG'))
 await panel(page).locator('[data-issue="2026801"]').getByRole('button',{name:'删除',exact:true}).click();await expect(modal(page)).toContainText('本期期号和开奖号码也会删除');await modal(page).getByRole('button',{name:'确认删除本期 →',exact:true}).click()
 await expect(modal(page).locator('.deletion-progress')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});await modal(page).getByRole('button',{name:'确定',exact:true}).click();await expect(panel(page).locator('[data-issue="2026801"]')).toHaveCount(0);await expect(panel(page)).toContainText('当前期未配置')
 await business(page)
 const [current,history]=await Promise.all([data(await page.request.get('/api/current-issue?lotteryCode=MACAU')),data(await page.request.get('/api/issues?lotteryCode=MACAU'))]);expect(current).toMatchObject({current:null,status:'UNCONFIGURED',numbers:[],special:null});expect(history.items.some(r=>r.issueNumber==='2026801')).toBe(false)
 const businessTab=await page.context().newPage();await businessTab.goto('/sales');await expect(businessTab.locator('.issue-view b').first()).toHaveText('—');await expect(businessTab.locator('.issue-view')).toContainText('当前期未配置');await expect(businessTab.locator('.issue-view .number-ball')).toHaveCount(0);await businessTab.close()
 const rejected=await page.request.post('/api/bets/manual',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:'2026801',playCode:'特码',items:[{number:1,amount:'3.00'}]}});expect(rejected.status()).toBe(409)
 expect(await data(await page.request.get(base+'/issues?lotteryCode=HONG_KONG'))).toEqual(foreign)
 const hk=await data(await page.request.get('/api/current-issue?lotteryCode=HONGKONG'));expect(hk.current).toBe('2026802')
 const task=await data(await page.request.post('/api/bets/quick/tasks',{data:{taskId:crypto.randomUUID(),sourceBatchId:crypto.randomUUID(),rawText:'特码01各1',salespersonId:'manager',sourceLotteryCode:'HONGKONG',fallbackLotteryCode:'HONGKONG',sourceIssueNumber:hk.current,autoRegionDetect:true}}),202)
 await expect.poll(async()=>(await data(await page.request.get('/api/bets/quick/tasks/'+task.taskId))).status).toBe('SUCCESS')
 const hkOrders=await data(await page.request.get('/api/bets?lotteryCode=HONGKONG'));expect(hkOrders.items.some(order=>order.requestId===task.taskId||order.rawText==='特码01各1')).toBe(true)
 const saved=await data(await page.request.get(base+'/current'+query));expect(saved.issueNumber).toBeNull();await page.reload();await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page)).toContainText('当前期未配置')
 await panel(page).locator('[data-issue="2026802"]').getByRole('button',{name:'设为本期',exact:true}).click();await page.getByRole('dialog',{name:'确认设为本期'}).getByRole('button',{name:'确认设为本期',exact:true}).click();await expect.poll(async()=>(await data(await page.request.get(base+'/current'+query))).issueNumber).toBe('2026802')
 const receipt=await data(await page.request.post('/api/bets/manual',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:'2026802',playCode:'特码',items:[{number:1,amount:'3.00'}]}}),201);expect(receipt.order.totalAmount).toBe('3.00')
 await fs.writeFile('../docs/verification/issue-catalog-deletion-browser-readback-20261128.json',JSON.stringify({kind:'Actual isolated webpage deletion/HTTP reads and both-market admission',deletedIssue:'2026801',currentAfterDeletion:current.current,oldDrawNotPublished:true,foreignMarketTask:'SUCCESS',explicitRestoredIssue:'2026802',actualRestoredStake:receipt.order.totalAmount,pageErrors:errors},null,2)+'\n');expect(errors).toEqual([])
})

test('removing the final activity row supports empty history and explicit future opening without reusing a deleted period',async({page})=>{
 await admin(page);await business(page);await remove(page,'2026802')
 await panel(page).getByRole('button',{name:/刷新开奖数据/}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false');await expect(panel(page).locator('tbody tr[data-issue]')).toHaveCount(0);await expect(panel(page)).toContainText('当前期未配置')
 const empty=await data(await page.request.get('/api/issues?lotteryCode=MACAU'));expect(empty).toMatchObject({items:[],total:0,current:null});expect((await data(await page.request.get('/api/issue-settings/MACAU'))).currentOpenTime).toBeNull()
 const prepare=await data(await page.request.get(base+'/next-opening'+query));expect(prepare.currentIssueNumber).toBeNull()
 const stale=await page.request.post(base+'/next-opening'+query,{data:{issueNumber:'2026801',drawAt:'2026-12-01T21:30:00+08:00',expectedCurrentIssue:null,expectedRevision:prepare.revision}});expect(stale.status()).toBe(409);expect((await stale.json()).code).toBe('ISSUE_DATA_DELETED')
 await panel(page).getByRole('button',{name:'开启下一期',exact:true}).click();const dialog=page.getByRole('dialog',{name:'开启下一期'});await dialog.getByLabel('期号',{exact:true}).fill('2026888');await dialog.getByLabel('开奖时间',{exact:true}).fill('2026-11-30T21:30:00');await dialog.getByRole('button',{name:'确认开期',exact:true}).click();await expect(dialog).toHaveCount(0)
 const list=await data(await page.request.get(base+'/issues'+query));expect(list.items.map(row=>row.issueNumber)).toEqual(['2026888']);expect((await data(await page.request.get(base+'/current'+query))).scheduledIssueNumber).toBe('2026888')
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await page.screenshot({path:'../docs/verification/issue-catalog-deletion-restored-mobile-20261128.png'})
})
