import {test,expect} from '@playwright/test'
import path from 'node:path'
async function login(page){
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page).toHaveURL('/sales');await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
async function record(page,amount='10'){
 const issue=(await(await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.current
 const response=await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:issue,items:[{number:7,amount:'10'},{number:8,amount}]}});expect(response.status()).toBe(201);return(await response.json()).data.order
}
async function open(page,order,reload=true){
 if(reload)await page.reload();await page.locator(`[data-order-id="${order.id}"]`).getByRole('button',{name:'查看投注子项'}).click()
 const host=page.getByRole('dialog',{name:'投注子项',exact:true}),button=host.getByRole('button',{name:'结算试算',exact:true});await expect(button).toBeEnabled();await button.click()
 const dialog=page.getByRole('dialog',{name:'结算试算',exact:true});await expect(dialog.getByLabel('赔率口径')).toBeVisible();return {dialog,host,button}
}
async function fill(dialog,special='7'){
 await dialog.getByLabel('赔率口径').selectOption('GROSS');await dialog.getByLabel('开奖号码来源').selectOption('MANUAL')
 for(const [i,value] of ['1','2','3','4','5','10',special].entries())await dialog.getByLabel('试算'+(i===6?'特码':'正码'+(i+1)),{exact:true}).fill(value)
}
async function amount(dialog,label,value){await expect(dialog.locator('.settlement-totals>div').filter({has:dialog.page().getByText(label,{exact:true})}).locator('b')).toHaveText(value)}

test('recorded wager flows through exact gross/net settlement preview and leaves the order intact on mobile',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message))
 expect((await page.request.get('/api/bets/tema/missing/settlement-context')).status()).toBe(401)
 expect((await page.request.post('/api/bets/tema/missing/settlement-preview',{data:{}})).status()).toBe(401)
 await login(page);const order=await record(page),before=(await(await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data
 const {dialog,host,button}=await open(page,order);await fill(dialog);await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('heading',{name:'2 注 · 1 注命中'})).toBeVisible();await amount(dialog,'本金','20.00');await amount(dialog,'派奖','470.00');await amount(dialog,'返水','0.80');await amount(dialog,'玩家净额','450.80')
 await expect(dialog.locator('tbody tr')).toHaveCount(2);await expect(dialog.locator('tbody tr').first()).toContainText('命中 · A')
 await dialog.getByLabel('赔率口径').selectOption('NET');await expect(dialog.locator('.settlement-result')).toHaveCount(0);await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await amount(dialog,'派奖','480.00');await amount(dialog,'玩家净额','460.80')
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await dialog.locator('.settlement-result').scrollIntoViewIfNeeded();await page.screenshot({path:path.resolve('../docs/verification/local-settlement-preview-mobile-20261127.png'),fullPage:false})
 await dialog.getByRole('button',{name:'返回明细',exact:true}).press('Escape');await expect(dialog).toHaveCount(0);await expect(button).toBeFocused();await expect(host).toBeVisible()
 expect((await(await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data).toEqual(before)
 const list=(await(await page.request.get(`/api/bets/tema?lotteryCode=MACAU&issueNumber=${order.issueNumber}`)).json()).data;expect(list.items.find(x=>x.id===order.id).status).toBe('RECORDED');expect(errors).toEqual([])
})

test('invalid draw sends no request; changing input discards an in-flight result and malformed money never renders',async({page})=>{
 await login(page);const order=await record(page,'20'),{dialog}=await open(page,order);await fill(dialog,'1');let calls=0,release
 page.on('request',r=>{if(r.url().endsWith('/settlement-preview'))calls++})
 await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('alert')).toContainText('不能重复');expect(calls).toBe(0)
 await dialog.getByLabel('试算特码',{exact:true}).fill('7');const gate=new Promise(resolve=>release=resolve);let held=false
 await page.route('**/settlement-preview',async route=>{
  if(!held){held=true;const response=await route.fetch();await gate;await route.fulfill({response}).catch(()=>{})}else await route.continue()
 })
 await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect.poll(()=>held).toBe(true);await dialog.getByLabel('试算特码',{exact:true}).fill('8');await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await amount(dialog,'派奖','940.00');release();await page.unroute('**/settlement-preview');await amount(dialog,'派奖','940.00')
 await dialog.getByLabel('试算特码',{exact:true}).fill('7');await page.route('**/settlement-preview',async route=>{const response=await route.fetch(),body=await response.json();body.data.money.payout='0.01';await route.fulfill({response,json:body})},{times:1});await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('alert')).toContainText('回执无效');await expect(dialog.locator('.settlement-result')).toHaveCount(0);await expect(dialog.getByLabel('试算特码',{exact:true})).toHaveValue('7')
 await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await amount(dialog,'派奖','470.00')
 await page.route('**/settlement-preview',route=>route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({code:'TEMPORARY',message:'试算暂时不可用',data:null})}),{times:1});await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('alert')).toContainText('暂时不可用');await expect(dialog.getByLabel('试算特码',{exact:true})).toHaveValue('7');await expect(dialog.locator('.settlement-result')).toHaveCount(0)
 await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await amount(dialog,'派奖','470.00')
})

test('concurrent order changes require a fresh context and cannot reuse earlier terms',async({page})=>{
 await login(page);const order=await record(page,'20'),{dialog}=await open(page,order);await fill(dialog,'8')
 const items=(await(await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data
 const removed=await page.request.delete(`/api/bets/tema/${order.id}/items/${items[0].id}?requestId=${crypto.randomUUID()}&expectedRevision=${items[0].orderRevision}`);expect(removed.status()).toBe(200)
 await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('alert')).toContainText('原单已变化');await expect(dialog.locator('.settlement-result')).toHaveCount(0)
 await dialog.getByRole('button',{name:'重新读取原单',exact:true}).click();await expect(dialog.locator('.settlement-context')).toContainText('本金 20.00');await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('heading',{name:'1 注 · 1 注命中'})).toBeVisible();await amount(dialog,'派奖','940.00')
 const context=(await(await page.request.get(`/api/bets/tema/${order.id}/settlement-context`)).json()).data
 const forged=await page.request.post(`/api/bets/tema/${order.id}/settlement-preview`,{data:{expectedRevision:context.orderRevision,modelVersion:context.modelVersion,oddsMode:'GROSS',drawMode:'MANUAL',numbers:[1,2,3,4,5,10,8],oddsA:999}});expect(forged.status()).toBe(422)
 expect((await page.request.put(`/api/bets/tema/${order.id}/settlement-preview`,{data:{}})).status()).toBe(405)
 expect((await page.request.get(`/api/bets/tema/${order.id}/settlement-context?owner=other`)).status()).toBe(422)
})

test('Hong Kong order stays in its own market while using the same reference settlement flow',async({page})=>{
 await login(page)
 const issue=(await(await page.request.get('/api/current-issue?lotteryCode=HONGKONG')).json()).data.current
 const response=await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'HONGKONG',issueNumber:issue,items:[{number:7,amount:'10'}]}});expect(response.status()).toBe(201);const order=(await response.json()).data.order
 await page.locator('.lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();const {dialog}=await open(page,order,false);await expect(dialog.locator('.settlement-context')).toContainText('香港');await fill(dialog);await dialog.getByRole('button',{name:'开始试算',exact:true}).click();await expect(dialog.getByRole('heading',{name:'1 注 · 1 注命中'})).toBeVisible();await amount(dialog,'派奖','470.00')
 const context=(await(await page.request.get(`/api/bets/tema/${order.id}/settlement-context`)).json()).data;expect(context.lotteryCode).toBe('HONGKONG');expect(context.issueNumber).toBe(issue)
})
