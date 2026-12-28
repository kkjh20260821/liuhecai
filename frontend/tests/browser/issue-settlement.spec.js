import {test,expect} from '@playwright/test'
const { adminEntryPaths } = require('./adminEntryPaths')
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminEntryPaths()
import path from 'node:path'
import fs from 'node:fs'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const entry=ADMIN_ENTRY,base='/api/admin/lottery'
async function data(response,status=200){expect(response.status(),await response.text()).toBe(status);return(await response.json()).data}
async function admin(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(entry);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(page.locator('.dfh-lottery-manual .admin-lottery')).toHaveAttribute('aria-busy','false')}
async function business(page){await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))}
async function open(page,issue,action='SETTLE'){const row=page.locator(`[data-issue="${issue}"]`);await row.getByRole('button',{name:action==='UNDO'?'撤销结算':'结算',exact:true}).click();const modal=page.getByRole('dialog',{name:new RegExp('^'+(action==='UNDO'?'撤销整期结算':'整期结算'))});await expect(modal.getByLabel('整期赔率口径')).toBeVisible();return modal}

test('actual recorded wager settles atomically through admin webpage and undo restores original order',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message))
 expect((await page.request.get(base+'/operations?lotteryCode=MACAU')).status()).toBe(401)
 await business(page);const order=(await data(await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:'2026802',items:[{number:7,amount:'10'},{number:8,amount:'10'}]}}),201)).order
 await admin(page);await data(await page.request.put(base+'/issues/2026802?lotteryCode=MACAU',{data:{expectedRevision:0,requestId:crypto.randomUUID(),openAt:'2026-11-27T10:00:00+08:00',drawAt:'2026-11-27T20:00:00+08:00',numbers:[1,2,3,4,5,10,7]}}));await page.getByRole('button',{name:'↻ 刷新开奖数据',exact:true}).click()
 const modal=await open(page,'2026802');await expect(modal.getByRole('button',{name:'确认整期结算',exact:true})).toBeDisabled();await modal.getByLabel('整期赔率口径').selectOption('GROSS');await modal.getByRole('button',{name:'保存结算策略',exact:true}).click();await expect(modal.getByText('已保存：含本金 · 版本 1',{exact:true})).toBeVisible();await modal.getByRole('button',{name:'确认整期结算',exact:true}).click()
 await expect(modal.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});await modal.getByText('查看账号结算汇总',{exact:true}).click();await expect(modal.locator('tbody')).toContainText('470.00');await expect(modal.locator('tbody')).toContainText('450.80')
 const orders=await data(await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber=2026802'));const saved=orders.items.find(x=>x.id===order.id);expect(saved.status).toBe('SETTLED');expect(saved.settlement).toBe('450.80');expect(saved.win).toBe('470.00')
 const removed=await page.request.delete(`/api/bets/tema/${order.id}?requestId=${crypto.randomUUID()}&expectedRevision=${saved.revision}`);expect(removed.status()).toBe(409)
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await modal.locator('.issue-operation').scrollIntoViewIfNeeded();await page.screenshot({path:path.resolve('../docs/verification/local-issue-settlement-mobile-20261128.png'),fullPage:false})
 await modal.getByRole('button',{name:'知道了',exact:true}).click();await page.setViewportSize({width:1440,height:1000});const undo=await open(page,'2026802','UNDO');await undo.getByRole('button',{name:'确认撤销结算',exact:true}).click();await expect(undo.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000})
 const restored=await data(await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber=2026802'));expect(restored.items.find(x=>x.id===order.id).status).toBe('RECORDED');expect(restored.items.find(x=>x.id===order.id).win).toBeNull()
 await undo.getByRole('button',{name:'知道了',exact:true}).click();await page.locator('[data-issue="2026802"]').getByRole('button',{name:'结算',exact:true}).click();const again=page.getByRole('dialog',{name:/^整期结算/});await expect(again.getByRole('heading',{name:'上次结算已撤销',exact:true})).toBeVisible();await again.getByRole('button',{name:'确认重新结算',exact:true}).click();await expect(again.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000})
 const generations=(await data(await page.request.get(base+'/operations?lotteryCode=MACAU'))).filter(t=>t.issueNumber==='2026802'&&t.action==='SETTLE');expect(generations.map(t=>t.generation).sort()).toEqual([1,2]);expect(generations.find(t=>t.generation===1).status).toBe('UNDONE');expect(generations.find(t=>t.generation===2).status).toBe('COMPLETED')
 await again.getByRole('button',{name:'知道了',exact:true}).click();await page.locator('[data-issue="2026802"]').getByRole('button',{name:'撤销结算',exact:true}).click();const secondUndo=page.getByRole('dialog',{name:/^撤销整期结算/});await secondUndo.getByRole('button',{name:'确认撤销结算',exact:true}).click();await expect(secondUndo.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});const twiceRestored=await data(await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber=2026802'));expect(twiceRestored.items.find(x=>x.id===order.id).status).toBe('RECORDED');expect(twiceRestored.items.find(x=>x.id===order.id).win).toBeNull();expect(errors).toEqual([])
})

test('lost submit response recovers the same multi-account operation without repeating awards',async({page})=>{
 await admin(page);const policy=await data(await page.request.get(base+'/settlement-policy?lotteryCode=MACAU'));if(!policy.configured)await data(await page.request.put(base+'/settlement-policy?lotteryCode=MACAU',{data:{expectedRevision:policy.revision,modelVersion:policy.modelVersion,oddsMode:'GROSS'}}));const modal=await open(page,'2026801');let posts=0
 await page.route('**/issues/2026801/settle-task?*',async route=>{posts++;const response=await route.fetch();expect(response.status()).toBe(200);await route.abort('failed')},{times:1})
 await modal.getByRole('button',{name:'确认整期结算',exact:true}).click();await expect(modal.getByRole('alert')).toBeVisible();await expect(modal.getByRole('button',{name:'确认整期结算',exact:true})).toHaveCount(0);await modal.getByRole('button',{name:'重新读取进度',exact:true}).click();await expect(modal.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});expect(posts).toBe(1);await modal.getByText('查看账号结算汇总',{exact:true}).click();await expect(modal.locator('tbody tr')).toHaveCount(2)
 const list=await data(await page.request.get(base+'/operations?lotteryCode=MACAU'));const task=list.find(t=>t.issueNumber==='2026801'&&t.action==='SETTLE');expect(task.total).toBe(3);expect(task.accountTotals['demo-account'].playerNetCents).toBe('45080');expect(task.accountTotals['settlement-child'].playerNetCents).toBe('46040')
 const retry=await data(await page.request.post(base+'/issues/2026801/settle-task?lotteryCode=MACAU',{data:{}}));expect(retry.id).toBe(task.id);expect(retry.status).toBe('COMPLETED')
 const detail=await data(await page.request.get(base+'/operations/'+task.id+'?lotteryCode=MACAU'));expect(detail).not.toHaveProperty('orders');expect(detail).not.toHaveProperty('results')
})

test('explicit policy and stored result guards reject unready, stale and forged settlement inputs',async({page})=>{
 await admin(page)
 expect((await page.request.post(base+'/issues/2026801/settle-task?lotteryCode=HONGKONG',{data:{}})).status()).toBe(409)
 const policy=await data(await page.request.get(base+'/settlement-policy?lotteryCode=MACAU'))
 expect((await page.request.put(base+'/settlement-policy?lotteryCode=MACAU',{data:{expectedRevision:policy.revision-1,modelVersion:policy.modelVersion,oddsMode:'GROSS'}})).status()).toBe(409)
 expect((await page.request.post(base+'/issues/2026801/settle-task?lotteryCode=MACAU',{data:{numbers:[1,2,3,4,5,6,7],payout:1}})).status()).toBe(422)
 expect((await page.request.get(base+'/operations?lotteryCode=MACAU&owner=other')).status()).toBe(422)
 expect((await page.request.get(base+'/operations/missing?lotteryCode=MACAU')).status()).toBe(404)
 const issue=(await data(await page.request.get(base+'/issues?lotteryCode=MACAU'))).items.find(i=>i.issueNumber==='2026801')
 expect((await page.request.put(base+'/issues/2026801?lotteryCode=MACAU',{data:{expectedRevision:issue.revision,requestId:crypto.randomUUID(),openAt:issue.openAt,drawAt:issue.drawAt,numbers:[1,2,3,4,5,10,8]}})).status()).toBe(409)
})

test('Hong Kong alias uses its own saved policy and market-specific actual wager',async({page})=>{
 await business(page);const order=(await data(await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'HONGKONG',issueNumber:'2026802',items:[{number:7,amount:'1'}]}}),201)).order
 await admin(page);await data(await page.request.put(base+'/issues/2026802?lotteryCode=HONG_KONG',{data:{expectedRevision:0,requestId:crypto.randomUUID(),openAt:'2026-11-27T10:00:00+08:00',drawAt:'2026-11-27T20:00:00+08:00',numbers:[1,2,3,4,5,10,7]}}))
 await page.locator('.dfh-lottery-manual .lottery-workbar').getByRole('button',{name:'香港',exact:true}).click();await expect(page.getByRole('heading',{name:'香港期次目录'})).toBeVisible()
 const modal=await open(page,'2026802');await modal.getByLabel('整期赔率口径').selectOption('GROSS');await modal.getByRole('button',{name:'保存结算策略',exact:true}).click();await expect(modal.getByText('已保存：含本金 · 版本 1',{exact:true})).toBeVisible();await modal.getByRole('button',{name:'确认整期结算',exact:true}).click();await expect(modal.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});await modal.getByText('查看账号结算汇总',{exact:true}).click();await expect(modal.locator('tbody')).toContainText('47.00')
 const rows=await data(await page.request.get('/api/bets/tema?lotteryCode=HONGKONG&issueNumber=2026802'));expect(rows.items.find(x=>x.id===order.id).status).toBe('SETTLED');expect(rows.items.find(x=>x.id===order.id).win).toBe('47.00')
})

test('progress layout matches retained source desktop and mobile geometry and never infers completion from counts',async({page})=>{
 const source=JSON.parse(fs.readFileSync(path.resolve('../docs/evidence/settlement-progress-layout-replay-20261128.json'),'utf8')),observations=[]
 let fixture={id:'layout-only',lotteryCode:'MACAU',issueNumber:'2026802',action:'SETTLE',status:'RUNNING',completed:45,total:100,reviewCount:0,error:null,generation:99,revision:1,policy:{oddsMode:'GROSS'},accountTotals:{}}
 await page.route('**/api/admin/lottery/operations?lotteryCode=MACAU',route=>route.fulfill({json:{code:'0',data:[fixture]}}));await page.route('**/api/admin/lottery/operations/layout-only?lotteryCode=MACAU',route=>route.fulfill({json:{code:'0',data:fixture}}))
 await admin(page)
 for(const [width,height] of [[1440,1000],[390,844]])for(const state of ['active','complete']){
  await page.setViewportSize({width,height});fixture={...fixture,status:state==='complete'?'COMPLETED':'RUNNING',completed:state==='complete'?100:45}
  const trigger=page.locator('[data-issue="2026802"]').getByRole('button',{name:'结算',exact:true});await trigger.click();const modal=page.getByRole('dialog',{name:/^整期结算/});await expect(modal.locator('.issue-operation')).toHaveAttribute('data-status',fixture.status)
  const geometry=await modal.evaluate(dialog=>{const panel=dialog.querySelector('.operation-panel'),p=panel.getBoundingClientRect(),out={};for(const cls of ['operation-panel','operation-heading','operation-icon','operation-target','operation-progress','operation-note']){const e=dialog.querySelector('.'+cls),r=e.getBoundingClientRect(),s=getComputedStyle(e);out[cls]={x:r.x-p.x,y:r.y-p.y,width:r.width,height:r.height,padding:s.padding,borderRadius:s.borderRadius,fontSize:s.fontSize}}return out})
  const expected=source.views.find(v=>v.width===width&&v.state===state).geometry;observations.push({width,height,state,geometry,source:expected})
  await page.screenshot({path:path.resolve(`../docs/verification/local-settlement-progress-${state}-${width}-20261128.png`)})
  for(const [cls,box] of Object.entries(expected))for(const field of ['x','y','width','height'])expect(Math.abs(geometry[cls][field]-box[field]),`${width} ${state} ${cls}.${field}`).toBeLessThanOrEqual(1)
  await expect(modal.getByRole('progressbar')).toHaveAttribute('value',state==='complete'?'100':'45');await page.keyboard.press('Escape');await expect(modal).toHaveCount(0);await expect(trigger).toBeFocused()
 }
 fixture={...fixture,status:'RUNNING',completed:100,total:100};await page.locator('[data-issue="2026802"]').getByRole('button',{name:'结算',exact:true}).click();const modal=page.getByRole('dialog',{name:/^整期结算/});await expect(modal.getByRole('progressbar')).toHaveAttribute('value','99');await expect(modal.getByRole('heading',{name:'正在结算',exact:true})).toBeVisible();await page.keyboard.press('Escape')
 fixture={...fixture,completed:0,total:0};await page.locator('[data-issue="2026802"]').getByRole('button',{name:'结算',exact:true}).click();await expect(modal.getByRole('progressbar')).not.toHaveAttribute('value');await expect(modal.getByText('正在确认服务器进度',{exact:true})).toBeVisible()
 fs.writeFileSync(path.resolve('../docs/verification/settlement-progress-geometry-20261128.json'),JSON.stringify({scope:'Local synthetic GET task props versus retained source component, no settlement POST',observations},null,2)+'\n')
})
