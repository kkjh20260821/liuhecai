import {test, expect} from '@playwright/test'

const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
async function read(page, path) {
  return page.evaluate(async path => {const response = await fetch(path, {credentials: 'include'}); return {status: response.status, body: await response.json()}}, path)
}
async function login(page) {
  await page.addInitScript(() => localStorage.setItem('dfh:sales-preferences:v1:demo-account', JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
  await page.goto('/sales')
  expect(await page.evaluate(() => ({secure: isSecureContext, randomUUID: typeof crypto.randomUUID, getRandomValues: typeof crypto.getRandomValues}))).toEqual({secure:false,randomUUID:'undefined',getRandomValues:'function'})
  await page.getByLabel('access', {exact:true}).fill('local-demo-gate')
  await page.getByRole('button', {name:'下一步',exact:true}).click()
  await page.getByLabel('账号', {exact:true}).fill('demo@example.test')
  await page.getByLabel('密码', {exact:true}).fill('ChangeMe_12345')
  await page.getByRole('button', {name:'登录',exact:true}).click()
  await expect(page.locator('.params strong').first()).not.toHaveText('—')
}

test('ordinary HTTP submits four amount plays and confirmed combinations into the real isolated backend', async ({page}) => {
  const errors=[]; page.on('pageerror', e => errors.push(e.message))
  await login(page)
  for (const [play,input,endpoint] of [['特码','号码 1 金额','/api/bets/tema'],['平码','号码 2 金额','/api/bets/manual'],['平特尾','0 金额','/api/bets/manual'],['平特肖','鼠 金额','/api/bets/manual']]) {
    await page.getByRole('button',{name:play,exact:true}).click()
    await page.getByLabel(input,{exact:true}).fill('1.23')
    const response = page.waitForResponse(r => new URL(r.url()).pathname === endpoint && r.request().method() === 'POST')
    await page.getByRole('button',{name:'下注',exact:true}).click()
    const saved = await response
    expect(saved.status()).toBe(201)
    const order = (await saved.json()).data.order
    expect(order.requestId).toMatch(uuid)
    expect(order.totalAmount).toBe('1.23')
    const receipt = await read(page, '/api/bets/manual/submissions/'+order.requestId)
    expect(receipt.body.data).toMatchObject({status:'RECORDED',order:{id:order.id,totalAmount:'1.23'}})
    await expect(page.getByLabel(input,{exact:true})).toHaveValue('')
  }
  await page.getByRole('button',{name:'连码',exact:true}).click()
  for (const value of ['01','02','03']) await page.locator('.combination-entry .combo-selection').getByRole('button',{name:value,exact:true}).click()
  await page.getByLabel('单注金额',{exact:true}).fill('2.46')
  await page.getByRole('button',{name:'下注',exact:true}).click()
  const modal = page.getByRole('dialog',{name:'确认组合下注',exact:true})
  await expect(modal).toBeVisible()
  const response = page.waitForResponse(r => r.url().endsWith('/api/bets/manual/combination') && r.request().method()==='POST')
  await modal.getByRole('button',{name:'确认下注 2.46 元',exact:true}).click()
  expect((await response).status()).toBe(201)
  expect(errors).toEqual([])
})

test('ordinary HTTP retry reuses the same operation ID and records exactly one order', async ({page}) => {
  await login(page)
  const before=(await read(page,'/api/bets/tema?lotteryCode=MACAU&allSalespeople=true')).body.data.total
  const ids=[]
  await page.route('**/api/bets/tema', route => {
    if (route.request().method()!=='POST') return route.continue()
    ids.push(route.request().postDataJSON().requestId)
    if (ids.length===1) return route.fulfill({status:503,json:{code:'TEMPORARILY_UNAVAILABLE',message:'temporary fixture failure',data:null}})
    return route.continue()
  })
  await page.getByLabel('号码 3 金额',{exact:true}).fill('3.45')
  await page.getByRole('button',{name:'下注',exact:true}).click()
  const retry=page.getByRole('button',{name:'重试本次下注',exact:true})
  await expect(retry).toBeVisible()
  const response=page.waitForResponse(r => new URL(r.url()).pathname==='/api/bets/tema' && r.request().method()==='POST' && r.status()===201)
  await retry.click()
  await response
  expect(ids).toHaveLength(2)
  expect(ids[0]).toMatch(uuid)
  expect(ids[1]).toBe(ids[0])
  const after=(await read(page,'/api/bets/tema?lotteryCode=MACAU&allSalespeople=true')).body.data
  expect(after.total).toBe(before+1)
  expect(after.items.find(order=>order.requestId===ids[0]).totalAmount).toBe('3.45')
})

test('ordinary HTTP quick entry generates batch/task IDs and persists its exact amount', async ({page}) => {
  const errors=[]; page.on('pageerror', e=>errors.push(e.message))
  await login(page)
  await page.getByLabel('原文录入',{exact:true}).fill('特码01 02各1.23')
  const response=page.waitForResponse(r=>r.url().endsWith('/api/bets/quick/tasks') && r.request().method()==='POST')
  await page.getByRole('button',{name:'快捷统计',exact:true}).click()
  const queued=await response
  expect(queued.status()).toBe(202)
  const input=queued.request().postDataJSON()
  expect(input.taskId).toMatch(uuid)
  expect(input.sourceBatchId).toMatch(uuid)
  let task
  await expect.poll(async()=>{task=(await read(page,'/api/bets/quick/tasks/'+input.taskId)).body.data; return task.status},{timeout:15000}).toBe('SUCCESS')
  expect(task.totalAmount).toBe(2.46)
  const items=(await read(page,'/api/bets/tema/'+task.orderId+'/items')).body.data
  expect(items.map(item=>item.amount)).toEqual(['1.23','1.23'])
  expect(errors).toEqual([])
})
