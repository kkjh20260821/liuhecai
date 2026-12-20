import {test,expect} from '@playwright/test'
async function data(response,status=200){expect(response.status()).toBe(status);return(await response.json()).data}
async function login(page){
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
test('bets before and after the real cutoff use separate periods without waiting for collection or personal opening',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));await login(page)
 const original=await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'));expect(original).toMatchObject({current:'2026801',status:'OPEN',continuousIntake:true})
 await page.getByLabel('号码 1 金额',{exact:true}).fill('1.23')
 const firstEvent=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/bets/tema'&&r.request().method()==='POST')
 await page.getByRole('button',{name:'下注',exact:true}).click();const firstResponse=await firstEvent,firstPayload=firstResponse.request().postDataJSON(),first=await data(firstResponse,201);expect(first.order.issueNumber).toBe('2026801')
 await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))
 const root='/api/admin/lottery';const rows=await data(await page.request.get(root+'/issues?lotteryCode=MACAU&pageSize=100'))
 const row=rows.items.find(r=>r.issueNumber==='2026801'),cutoff=Date.now()+4500
 await data(await page.request.put(root+'/issues/2026801?lotteryCode=MACAU',{data:{requestId:crypto.randomUUID(),expectedRevision:row.revision,openAt:new Date(cutoff-3600000).toISOString(),drawAt:new Date(cutoff).toISOString(),numbers:[]}}))
 await expect.poll(async()=>(await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'))).current,{timeout:12000}).toBe('2026802')
 await expect(page.locator('.issue-strip .issue-view')).toContainText('2026802',{timeout:10000})
 const next=await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'));expect(next.status).toBe('OPEN')
 for(const [play,input] of [['特码','号码 2 金额'],['平码','号码 3 金额'],['平特尾','0 金额'],['平特肖','鼠 金额']]){
  await page.getByRole('button',{name:play,exact:true}).click();await page.getByLabel(input,{exact:true}).fill('2.34')
  const event=page.waitForResponse(r=>['/api/bets/tema','/api/bets/manual'].includes(new URL(r.url()).pathname)&&r.request().method()==='POST')
  await page.getByRole('button',{name:'下注',exact:true}).click();const saved=await data(await event,201);expect(saved.order).toMatchObject({issueNumber:'2026802',totalAmount:'2.34'})
 }
 await page.getByRole('button',{name:'连码',exact:true}).click()
 for(const n of ['01','02','03'])await page.locator('.combination-entry .combo-selection').getByRole('button',{name:n,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('3.45');await page.getByRole('button',{name:'下注',exact:true}).click()
 const combo=page.getByRole('dialog',{name:'确认组合下注',exact:true}),comboEvent=page.waitForResponse(r=>r.url().endsWith('/api/bets/manual/combination')&&r.request().method()==='POST')
 await combo.getByRole('button',{name:'确认下注 3.45 元',exact:true}).click();expect((await data(await comboEvent,201)).order.issueNumber).toBe('2026802')
 await page.getByLabel('原文录入',{exact:true}).fill('特码01 02各1.23')
 const quickEvent=page.waitForResponse(r=>r.url().endsWith('/api/bets/quick/tasks')&&r.request().method()==='POST')
 await page.getByRole('button',{name:'快捷统计',exact:true}).click();const queued=await data(await quickEvent,202)
 let task;await expect.poll(async()=>{task=await data(await page.request.get('/api/bets/quick/tasks/'+queued.taskId));return task.status},{timeout:15000}).toBe('SUCCESS')
 const old=await data(await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber=2026801&periodScope=HISTORY'))
 expect(old.total).toBe(1);expect(old.items[0].id).toBe(first.order.id);expect(old.items[0].totalAmount).toBe('1.23')
 const latest=await data(await page.request.get('/api/bets/tema?lotteryCode=MACAU'));expect(latest.total).toBe(6);expect(latest.items.every(o=>o.issueNumber==='2026802')).toBe(true)
 const stale=await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),lotteryCode:'MACAU',issueNumber:'2026801',items:[{number:9,amount:'9.99'}]}});expect(stale.status()).toBe(409)
 const replay=await data(await page.request.post('/api/bets/tema',{data:firstPayload}),200)
 expect(replay.order.id).toBe(first.order.id)
 await page.goto('/issues');await expect(page.locator('.issues-success')).toContainText('全天可录单');await expect(page.getByLabel('我的每日开盘时间')).toHaveCount(0)
 expect(errors).toEqual([])
})
