import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
const baseline=process.env.DFH_BUSINESS_REFRESH_BASELINE==='true'
async function setup(context,{storage=false,market='MACAU'}={}){
 await context.addInitScript(({storage})=>{Math.random=()=>0.5;if(storage)Object.defineProperty(window,'BroadcastChannel',{value:undefined,configurable:true});localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:true,autoRegion:true}))},{storage})
 const publisher=await context.newPage()
 await publisher.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}});expect((await publisher.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}})).ok()).toBe(true)
 await publisher.goto('/sales');await expect(publisher.locator('.intake-empty,.order-list [data-order-id]').first()).toBeVisible()
 const reader=await context.newPage();await reader.clock.install({time:new Date('2026-11-28T04:30:00Z')});await reader.clock.pauseAt(new Date('2026-11-28T04:30:01Z'))
 const reads=[];reader.on('request',request=>{if(new URL(request.url()).pathname==='/api/bets/workbench-read/orders')reads.push(request.url())})
 const response=reader.waitForResponse(r=>new URL(r.url()).pathname==='/api/bets/tema'&&r.request().method()==='GET')
 await reader.goto('/sales');await response
 if(market==='HONGKONG'){
  const switched=reader.waitForResponse(response=>{const url=new URL(response.url());return url.pathname==='/api/bets/tema'&&url.searchParams.get('lotteryCode')==='HONGKONG'})
  await reader.locator('.lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();await switched
  await expect.poll(()=>reader.evaluate(async()=>{const{market}=await import('/src/state/market.js');return market.lotteryCode==='HONGKONG'&&market.issue?.lotteryCode==='HONGKONG'&&!market.loading})).toBe(true)
  await expect(reader.locator('.intake-empty')).toBeVisible()
 }
 await reader.waitForTimeout(150)
 await reader.bringToFront();await reader.clock.runFor(2000);await expect.poll(()=>reads.length).toBeGreaterThan(0);await reader.waitForTimeout(150)
 async function record(number=37){return publisher.evaluate(async number=>{const{api}=await import('/src/api.js');const issue=(await api.get('/api/current-issue?lotteryCode=MACAU')).current;return api.post('/api/bets/tema',{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:issue,items:[{number,amount:'7.50'}]})},number)}
 return{reader,publisher,reads,record}
}
test('a successful real order write in another tab advances its reader before the next periodic poll',async({context})=>{
 const f=await setup(context),before=f.reads.length
 const receipt=await f.record();await f.reader.waitForTimeout(150);await f.reader.clock.runFor(500)
 if(!baseline)await expect.poll(()=>f.reads.length).toBe(before+1)
 const evidence={kind:'Two actual same-origin browser tabs, real Vue API POST and isolated webman receipt, reader clock paused before next periodic poll',readCountBefore:before,readCountAfter:f.reads.length,advance:f.reads.length-before,stake:receipt.order.totalAmount,orderId:receipt.order.id}
 await fs.writeFile(`../docs/verification/business-refresh-${baseline?'before':'after'}-20261128.json`,JSON.stringify(evidence,null,2)+'\n')
 expect(evidence.advance).toBe(baseline?0:1)
 if(!baseline)await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toContainText('7.50')
})
test('native storage events deliver the same real write when BroadcastChannel is unavailable',async({context})=>{
 test.skip(baseline,'Storage fallback after implementation')
 const f=await setup(context,{storage:true}),before=f.reads.length,receipt=await f.record(38)
 await f.reader.waitForTimeout(150);await f.reader.clock.runFor(500);await expect.poll(()=>f.reads.length).toBe(before+1)
 await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toContainText('7.50')
 const value=await f.publisher.evaluate(()=>localStorage.getItem('dafuhao:wechat-business-changed'));expect(value).toMatch(/^\d+:0\.5$/)
})
test('repeated cross-tab messages coalesce and reads remain scoped to the receiving market',async({context})=>{
 test.skip(baseline,'Broadcast scheduling and market isolation')
 const f=await setup(context,{market:'HONGKONG'}),before=f.reads.length,receipt=await f.record(39)
 await f.publisher.evaluate(async()=>{const{publishBusinessRefresh}=await import('/src/domain/businessRefresh.js');for(let i=0;i<20;i++)publishBusinessRefresh()})
 await f.reader.waitForTimeout(150);await f.reader.clock.runFor(500);await expect.poll(()=>f.reads.length).toBe(before+1)
 expect(new URL(f.reads.at(-1)).searchParams.get('lotteryCode')).toBe('HONGKONG');await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toHaveCount(0)
 await f.reader.locator('.lottery-tabs').getByRole('button',{name:'澳门',exact:true}).click();await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toContainText('7.50')
})
test('a remote write respects the receiving draft and is read after the draft is cleared',async({context})=>{
 test.skip(baseline,'Draft guard across real tabs')
 const f=await setup(context);await f.reader.getByLabel('原文录入',{exact:true}).fill('未提交草稿')
 const receipt=await f.record(40);await f.reader.waitForTimeout(150);await f.reader.clock.runFor(500);await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toHaveCount(0)
 await expect(f.reader.getByLabel('原文录入',{exact:true})).toHaveValue('未提交草稿')
 await f.reader.getByRole('button',{name:'清空',exact:true}).click();await f.reader.locator('.params b').click();await f.reader.clock.runFor(2000)
 await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toContainText('7.50')
})
test('preview and failed writes do not broadcast, and a disposed workbench stops responding',async({context})=>{
 test.skip(baseline,'Success-only publishing and disposal')
 const f=await setup(context),before=f.reads.length
 await f.publisher.evaluate(async()=>{const{api}=await import('/src/api.js');await api.post('/api/bets/quick/preview',{rawText:'特码01各10',lotteryCode:'MACAU',salespersonId:'manager'}).catch(()=>{});await api.post('/api/bets/tema',{requestId:crypto.randomUUID(),salespersonId:'missing',items:[]}).catch(()=>{})})
 await f.reader.waitForTimeout(150);await f.reader.clock.runFor(500);expect(f.reads.length).toBe(before)
 await f.reader.goto('/tutorials');const disposed=f.reads.length;await f.record(41);await f.reader.waitForTimeout(150);await f.reader.clock.runFor(1000);expect(f.reads.length).toBe(disposed)
})
test('disabled automatic reading does not reload the order table on a remote hint',async({context})=>{
 test.skip(baseline,'Auto-off hint leaves full order list unchanged')
 const f=await setup(context);await f.reader.getByRole('switch',{name:'自动刷新单据'}).uncheck()
 const receipt=await f.record(42);await f.reader.waitForTimeout(150);await f.reader.clock.runFor(3000)
 await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toHaveCount(0)
 await f.reader.getByRole('switch',{name:'自动刷新单据'}).check();await expect(f.reader.locator(`[data-order-id="${receipt.order.id}"]`)).toContainText('7.50')
})
test('the manual entry button records and broadcasts its saved receipt to the other real tab',async({context})=>{
 test.skip(baseline,'Visible form integration')
 const f=await setup(context),before=f.reads.length
 await f.publisher.getByLabel('号码 43 金额',{exact:true}).fill('12.34')
 const pending=f.publisher.waitForResponse(response=>new URL(response.url()).pathname==='/api/bets/tema'&&response.request().method()==='POST')
 await f.publisher.getByRole('button',{name:'下注',exact:true}).click();const response=await pending;expect(response.status()).toBe(201);const receipt=(await response.json()).data.order
 await f.reader.bringToFront();await f.reader.waitForTimeout(150);await f.reader.clock.runFor(500);await expect.poll(()=>f.reads.length).toBe(before+1)
 await expect(f.reader.locator(`[data-order-id="${receipt.id}"]`)).toContainText('12.34')
 const saved=(await(await f.reader.request.get(`/api/bets/tema/${receipt.id}/items`)).json()).data;expect(saved).toHaveLength(1);expect(saved[0].amount).toBe('12.34')
})
