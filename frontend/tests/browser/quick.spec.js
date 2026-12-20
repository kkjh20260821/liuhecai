import { test, expect } from '@playwright/test'
import path from 'node:path'

async function login(page) {
  await page.goto('/sales')
  await page.getByLabel('access', { exact: true }).fill(process.env.DEMO_ACCESS_CODE || 'local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill(process.env.DEMO_LOGIN || 'demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill(process.env.DEMO_PASSWORD || 'ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/sales')
  await expect(page.locator('.params strong').first()).not.toHaveText('—')
  await expect(page.locator('.issue-view b').first()).toHaveText(/^\d{7}$/, { timeout: 15000 })
}
async function waitTask(page, id) {
  let result
  await expect.poll(async () => {
    result = (await (await page.request.get(`/api/bets/quick/tasks/${id}`)).json()).data
    return result.status
  }, { timeout: 10000 }).toBe('SUCCESS')
  return result
}
async function submit(page, raw) {
  await page.getByLabel('原文录入', { exact: true }).fill(raw)
  await expect(page.getByRole('button', { name: '快捷统计', exact: true })).toBeEnabled()
  const response = page.waitForResponse(r => r.url().endsWith('/api/bets/quick/tasks') && r.request().method() === 'POST')
  await page.getByRole('button', { name: '快捷统计', exact: true }).click()
  const result = await response
  expect(result.status()).toBe(202)
  return (await result.json()).data
}

test('pending implicit pools cannot record through quick tasks and explicit correction preserves one receipt', async ({ page }) => {
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const before = (await (await page.request.get('/api/bets/tema')).json()).data.total
  let pendingPayload
  page.on('request', request => {
    if (request.url().endsWith('/api/bets/quick/tasks') && request.method() === 'POST') {
      const payload = request.postDataJSON()
      if (payload.rawText === '三中三01 02 03 04各10') pendingPayload = payload
    }
  })
  const pending = await submit(page, '三中三01 02 03 04各10')
  await expect.poll(async () => (await (await page.request.get(`/api/bets/quick/tasks/${pending.taskId}`)).json()).data.errorCode).toBe('QUICK_COMPOUND_REVIEW_REQUIRED')
  const row = page.locator(`[data-task-id="${pending.taskId}"]`)
  await expect(row).toContainText('未声明复式')
  expect((await (await page.request.get('/api/bets/tema')).json()).data.total).toBe(before)
  await page.setViewportSize({ width: 390, height: 844 })
  await row.scrollIntoViewIfNeeded()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  await page.screenshot({ path: path.resolve('../docs/verification/local-review-gate-task-mobile-20261128.png') })
  const retry = await page.request.post('/api/bets/quick/tasks', { data: pendingPayload })
  expect(retry.ok()).toBe(true)
  expect((await retry.json()).data).toMatchObject({ taskId: pending.taskId, status: 'FAILED', orderIds: [] })
  await page.setViewportSize({ width: 1440, height: 1000 })
  const done = await waitTask(page, (await submit(page, '三中三复式01 02 03 04各10')).taskId)
  expect(done).toMatchObject({ betCount: 4, totalAmount: 40 })
  const items = (await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data
  expect(items.map(item => [item.label, item.amount])).toEqual([
    ['01,02,03', '10.00'], ['01,02,04', '10.00'], ['01,03,04', '10.00'], ['02,03,04', '10.00']
  ])
  expect((await (await page.request.get('/api/bets/tema')).json()).data.total).toBe(before + 1)
  await page.reload()
  await page.locator(`[data-order-id="${done.orderId}"]`).getByRole('button', { name: '查看解析过程', exact: true }).click()
  await expect(page.getByRole('dialog', { name: '解析过程', exact: true }).locator('.gate-card')).toContainText('¥ 40')
  expect(errors).toEqual([])
})

test('conditional combination aliases stay pending until explicit correction and preserve numeric package settlement', async ({ page }) => {
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const before = (await (await page.request.get('/api/bets/tema')).json()).data.total
  const pending = await submit(page, '二全中鼠牛各10')
  await expect.poll(async () => (await (await page.request.get(`/api/bets/quick/tasks/${pending.taskId}`)).json()).data.errorCode).toBe('QUICK_CONDITIONAL_REVIEW_REQUIRED')
  expect((await (await page.request.get('/api/bets/tema')).json()).data.total).toBe(before)
  const done = await waitTask(page, (await submit(page, '二肖连鼠牛各10')).taskId)
  expect(done).toMatchObject({ betCount: 1, totalAmount: 10 })
  await page.reload()
  const row = page.locator(`[data-order-id="${done.orderId}"]`)
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const process = page.getByRole('dialog', { name: '解析过程', exact: true })
  await expect(process.locator('.gate-card')).toContainText('¥ 10')
  await process.getByLabel('解析原文', { exact: true }).fill('二全中鼠牛各10')
  await process.getByRole('button', { name: '开始解析', exact: true }).click()
  await expect(process.locator('.gate-card')).toContainText('存在歧义')
  await expect(process.locator('.gate-card')).toContainText('核对未通过')
  await expect(process.locator('.result-card>header')).toContainText('二肖连')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  await process.locator('.gate-card').scrollIntoViewIfNeeded()
  await page.screenshot({ path: path.resolve('../docs/verification/local-conditional-combination-review-mobile-20261128.png') })
  await process.getByRole('button', { name: '完成查看', exact: true }).click()
  await page.setViewportSize({ width: 1440, height: 1000 })
  await row.getByRole('button', { name: '修改原文', exact: true }).click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析', exact: true })
  await editor.getByLabel('订单原文', { exact: true }).fill('二全中鼠牛各10')
  let puts = 0
  page.on('request', request => { if (request.url().includes('/save-modification') && request.method() === 'PUT') puts++ })
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(editor.getByRole('alert')).toContainText('待核')
  expect(puts).toBe(0)
  await editor.getByLabel('订单原文', { exact: true }).fill('二中二复式鼠牛包10')
  const response = page.waitForResponse(r => r.url().includes('/save-modification') && r.request().method() === 'PUT')
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  const saved = (await (await response).json()).data
  expect(saved).toMatchObject({ betCount: 28, totalAmount: 10 })
  await expect(editor).toHaveCount(0)
  const items = (await (await page.request.get(`/api/bets/tema/${saved.orderIds[0]}/items`)).json()).data
  expect(items.map(item => item.amount)).toEqual([...Array(20).fill('0.36'), ...Array(8).fill('0.35')])
  expect(items[0].selection).toEqual([7, 19])
  expect(items.every(item => item.playCode === 'ER_ZHONG_ER')).toBe(true)
  await page.reload()
  await page.locator(`[data-order-id="${saved.orderIds[0]}"]`).getByRole('button', { name: '查看投注子项' }).click()
  await page.getByRole('dialog', { name: '投注子项', exact: true }).getByRole('button', { name: '结算试算', exact: true }).click()
  const settlement = page.getByRole('dialog', { name: '结算试算', exact: true })
  await settlement.getByLabel('赔率口径').selectOption('GROSS')
  await settlement.getByLabel('开奖号码来源').selectOption('MANUAL')
  for (const [index, value] of ['1', '2', '3', '4', '5', '6', '7'].entries()) await settlement.getByLabel('试算' + (index === 6 ? '特码' : '正码' + (index + 1)), { exact: true }).fill(value)
  await settlement.getByRole('button', { name: '开始试算', exact: true }).click()
  await expect(settlement.getByRole('heading', { name: '28 注 · 0 注命中', exact: true })).toBeVisible()
  await expect(settlement.locator('.settlement-totals>div').filter({ has: page.getByText('本金', { exact: true }) }).locator('b')).toHaveText('10.00')
  expect(errors).toEqual([])
})

test('pingma zodiac aliases and expanded tails retain different stakes, odds and winning conditions', async ({ page }) => {
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const done = await waitTask(page, (await submit(page, '平码鼠各10')).taskId)
  expect(done).toMatchObject({ betCount: 1, totalAmount: 10 })
  let items = (await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data
  expect(items.map(item => [item.playCode, item.label, item.amount, item.odds])).toEqual([['PING_TE_XIAO', '鼠', '10.00', 2]])
  await page.reload()
  const row = page.locator(`[data-order-id="${done.orderId}"]`)
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const process = page.getByRole('dialog', { name: '解析过程', exact: true })
  await expect(process.locator('.result-card>header')).toContainText('平码生肖')
  await expect(process.locator('.gate-card')).toContainText('¥ 10')
  await process.getByRole('button', { name: '关闭解析过程', exact: true }).click()
  async function preview(id, expectedHits, expectedStake, expectedPayout, special = '7') {
    await page.locator(`[data-order-id="${id}"]`).getByRole('button', { name: '查看投注子项' }).click()
    const host = page.getByRole('dialog', { name: '投注子项', exact: true })
    await host.getByRole('button', { name: '结算试算', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: '结算试算', exact: true })
    await dialog.getByLabel('赔率口径').selectOption('GROSS')
    await dialog.getByLabel('开奖号码来源').selectOption('MANUAL')
    for (const [index, value] of ['1', '2', '3', '4', '5', '8', special].entries()) await dialog.getByLabel('试算' + (index === 6 ? '特码' : '正码' + (index + 1)), { exact: true }).fill(value)
    await dialog.getByRole('button', { name: '开始试算', exact: true }).click()
    await expect(dialog.getByRole('heading', { name: expectedHits, exact: true })).toBeVisible()
    for (const [label, expected] of [['本金', expectedStake], ['派奖', expectedPayout]]) await expect(dialog.locator('.settlement-totals>div').filter({ has: page.getByText(label, { exact: true }) }).locator('b')).toHaveText(expected)
    await dialog.getByRole('button', { name: '返回明细', exact: true }).press('Escape')
    await host.getByRole('button', { name: '关闭', exact: true }).click()
  }
  await preview(done.orderId, '1 注 · 1 注命中', '10.00', '20.00')
  await row.getByRole('button', { name: '修改原文', exact: true }).click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析', exact: true })
  await editor.getByLabel('订单原文', { exact: true }).fill('平码0尾各10')
  const response = page.waitForResponse(r => r.url().includes('/save-modification') && r.request().method() === 'PUT')
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  const receipt = (await (await response).json()).data
  expect(receipt).toMatchObject({ betCount: 4, totalAmount: 40 })
  await expect(editor).toHaveCount(0)
  items = (await (await page.request.get(`/api/bets/tema/${receipt.orderIds[0]}/items`)).json()).data
  expect(items.map(item => [item.playCode, item.label, item.amount, item.odds])).toEqual(['10', '20', '30', '40'].map(label => ['PING_MA', label, '10.00', 7]))
  await page.reload()
  await preview(receipt.orderIds[0], '4 注 · 0 注命中', '40.00', '0.00', '10')
  await page.locator(`[data-order-id="${receipt.orderIds[0]}"]`).getByRole('button', { name: '查看解析过程', exact: true }).click()
  const updated = page.getByRole('dialog', { name: '解析过程', exact: true })
  await expect(updated.locator('.embedded-clause-summary')).toContainText('4 个号码 × ¥10 = ¥40')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  await updated.locator('.embedded-clause-summary').scrollIntoViewIfNeeded()
  await page.screenshot({ path: path.resolve('../docs/verification/local-pingma-tail-mobile-20261128.png') })
  expect(errors).toEqual([])
})

test('unmarked property totals flow through recording, partial review, correction and exact settlement preview', async ({ page }) => {
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const done = await waitTask(page, (await submit(page, '特码红波10蓝波20')).taskId)
  expect(done).toMatchObject({ betCount: 33, totalAmount: 30 })
  let items = (await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data
  expect(items.map(item => item.amount)).toEqual([...Array(14).fill('0.59'), ...Array(3).fill('0.58'), ...Array(16).fill('1.25')])
  await page.reload()
  const row = page.locator(`[data-order-id="${done.orderId}"]`)
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const process = page.getByRole('dialog', { name: '解析过程', exact: true })
  await expect(process.locator('.result-card')).toHaveCount(2)
  await expect(process.locator('.gate-card')).toContainText('¥ 30')
  await process.getByLabel('解析原文', { exact: true }).fill('特码红波01各10')
  await process.getByRole('button', { name: '开始解析', exact: true }).click()
  await expect(process.locator('.review-block')).toContainText('各10')
  await expect(process.locator('.gate-card')).toContainText('¥ 1')
  await expect(process.locator('.gate-card')).toContainText('待复核金额')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  await process.locator('.review-block').scrollIntoViewIfNeeded()
  await page.screenshot({ path: path.resolve('../docs/verification/local-bare-price-review-mobile-20261128.png') })
  await process.getByRole('button', { name: '完成查看', exact: true }).click()
  await page.setViewportSize({ width: 1440, height: 1000 })
  await row.getByRole('button', { name: '修改原文', exact: true }).click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析', exact: true })
  await editor.getByLabel('订单原文', { exact: true }).fill('特码01 02 10')
  const response = page.waitForResponse(r => r.url().includes('/save-modification') && r.request().method() === 'PUT')
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  const saved = (await (await response).json()).data
  expect(saved).toMatchObject({ betCount: 2, totalAmount: 10 })
  await expect(editor).toHaveCount(0)
  items = (await (await page.request.get(`/api/bets/tema/${saved.orderIds[0]}/items`)).json()).data
  expect(items.map(item => [item.label, item.amount])).toEqual([['01', '5.00'], ['02', '5.00']])
  await page.reload()
  await page.locator(`[data-order-id="${saved.orderIds[0]}"]`).getByRole('button', { name: '查看投注子项' }).click()
  await page.getByRole('dialog', { name: '投注子项', exact: true }).getByRole('button', { name: '结算试算', exact: true }).click()
  const settlement = page.getByRole('dialog', { name: '结算试算', exact: true })
  await settlement.getByLabel('赔率口径').selectOption('GROSS')
  await settlement.getByLabel('开奖号码来源').selectOption('MANUAL')
  for (const [index, value] of ['2', '3', '4', '5', '6', '7', '1'].entries()) await settlement.getByLabel('试算' + (index === 6 ? '特码' : '正码' + (index + 1)), { exact: true }).fill(value)
  await settlement.getByRole('button', { name: '开始试算', exact: true }).click()
  await expect(settlement.getByRole('heading', { name: '2 注 · 1 注命中' })).toBeVisible()
  await expect(settlement.locator('.settlement-totals>div').filter({ has: page.getByText('本金', { exact: true }) }).locator('b')).toHaveText('10.00')
  await expect(settlement.locator('.settlement-totals>div').filter({ has: page.getByText('派奖', { exact: true }) }).locator('b')).toHaveText('235.00')
  expect(errors).toEqual([])
})

test('source property pools preserve per-set cents and support an original-source intersection edit',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));await login(page);const task=await submit(page,'特码红波蓝波各10'),done=await waitTask(page,task.taskId);expect(done).toMatchObject({betCount:33,totalAmount:20});let items=(await(await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data;expect(items.slice(0,17).map(i=>i.amount)).toEqual([...Array(14).fill('0.59'),...Array(3).fill('0.58')]);await page.reload();const row=page.locator(`[data-order-id="${done.orderId}"]`);await row.getByRole('button',{name:'查看解析过程',exact:true}).click();const process=page.getByRole('dialog',{name:'解析过程'});await expect(process.locator('.embedded-clause-summary')).toContainText('每个属性组 · 按解析结果核对金额');await expect(process.locator('.gate-card')).toContainText('¥ 20');await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await process.locator('.embedded-clause-summary').scrollIntoViewIfNeeded();await page.screenshot({path:path.resolve('../docs/verification/local-property-pools-mobile-20261128.png')});await process.getByRole('button',{name:'完成查看'}).click();await page.setViewportSize({width:1440,height:1000});await row.getByRole('button',{name:'修改原文'}).click();const editor=page.getByRole('dialog',{name:'新解析器重解析'});await editor.getByLabel('订单原文',{exact:true}).fill('特码红波大单各10');const response=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT');await editor.getByRole('button',{name:'保存修改',exact:true}).click();const saved=(await(await response).json()).data;expect(saved).toMatchObject({betCount:3,totalAmount:30});await expect(editor).toHaveCount(0);items=(await(await page.request.get(`/api/bets/tema/${saved.orderIds[0]}/items`)).json()).data;expect(items.map(i=>[i.label,i.amount])).toEqual([['29','10.00'],['35','10.00'],['45','10.00']]);expect(errors).toEqual([])
})

test('property global packages and explicit per-number prices differ and invalid property writes stay blocked',async({page})=>{
 await login(page);for(const [raw,count,total] of [['特码红波蓝波包10',33,10],['特码红波蓝波各数10',33,330],['特码1尾2尾各10',10,20]]){const task=await submit(page,raw),done=await waitTask(page,task.taskId);expect(done).toMatchObject({betCount:count,totalAmount:total})}
 const before=(await(await page.request.get('/api/bets/tema')).json()).data.total
 for(const raw of ['特码红波蓝波各0.01','平码红波蓝波各10','二全中红波各10']){const preview=await page.request.post('/api/bets/quick/preview',{data:{rawText:raw}});expect(preview.ok()).toBe(false)}
 expect((await(await page.request.get('/api/bets/tema')).json()).data.total).toBe(before)
})

test('source-observed entry notes preserve independent prices, reject duplicate internal selectors and allow exact webpage correction',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));await login(page)
 const raw='特码01各10不要01各20',task=await submit(page,raw),done=await waitTask(page,task.taskId);expect(done.totalAmount).toBe(30)
 await page.reload();const row=page.locator(`[data-order-id="${done.orderId}"]`);await expect(row.locator('.order-money').first()).toHaveText('30')
 let items=(await(await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data;expect(items.map(i=>[i.label,i.amount])).toEqual([['01','10.00'],['01','20.00']])
 await row.getByRole('button',{name:'查看解析过程',exact:true}).click();const process=page.getByRole('dialog',{name:'解析过程'});await expect(process.locator('.result-card')).toHaveCount(2);await expect(process.locator('.gate-card')).toContainText('¥ 30')
 await process.getByLabel('解析原文').fill('特码01 02不要02各10');await process.getByRole('button',{name:'开始解析',exact:true}).click();await expect(process.locator('.gate-card.blocked')).toContainText('已识别金额¥ 30');await expect(process).toContainText('操作附言两侧没有独立完整')
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await process.screenshot({path:path.resolve('../docs/verification/local-entry-note-rejection-mobile-20261128.png')});await process.getByRole('button',{name:'完成查看'}).click();await page.setViewportSize({width:1440,height:1000})
 await row.getByRole('button',{name:'修改原文'}).click();const editor=page.getByRole('dialog',{name:'新解析器重解析'});let writes=0;page.on('request',r=>{if(r.url().includes('/save-modification')&&r.method()==='PUT')writes++})
 await editor.getByLabel('订单原文',{exact:true}).fill('特码01各10不要02');await editor.getByRole('button',{name:'保存修改',exact:true}).click();await expect(editor.getByRole('alert')).toContainText('未识别或待核');expect(writes).toBe(0)
 await editor.getByLabel('订单原文',{exact:true}).fill('特码01不要02各10');const response=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT');await editor.getByRole('button',{name:'保存修改',exact:true}).click();const saved=(await(await response).json()).data;expect(saved.totalAmount).toBe(20);await expect(editor).toHaveCount(0)
 items=(await(await page.request.get(`/api/bets/tema/${saved.orderIds[0]}/items`)).json()).data;expect(items.map(i=>[i.label,i.amount])).toEqual([['01','10.00'],['02','10.00']]);expect(writes).toBe(1);expect(errors).toEqual([])
})

test('Chinese amount package persists exact cents, original text and financial-numeral trace after webpage recording',async({page})=>{
 await login(page);const raw='特码03 01 02包十点零一 合计十点零一',task=await submit(page,raw),done=await waitTask(page,task.taskId);expect(done.totalAmount).toBe(10.01)
 const items=(await(await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data;expect(items.map(i=>[i.label,i.amount])).toEqual([['03','3.34'],['01','3.34'],['02','3.33']]);await page.reload();const row=page.locator(`[data-order-id="${done.orderId}"]`);await expect(row.locator('.order-money').first()).toHaveText('10.01')
 await row.getByRole('button',{name:'修改原文'}).click();const editor=page.getByRole('dialog',{name:'新解析器重解析'});const replacement='二全中01 02各壹佰贰拾叁';await editor.getByLabel('订单原文',{exact:true}).fill(replacement);const savedResponse=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT');await editor.getByRole('button',{name:'保存修改',exact:true}).click();const saved=(await(await savedResponse).json()).data;await expect(editor).toHaveCount(0);await page.reload();const updated=page.locator(`[data-order-id="${saved.orderIds[0]}"]`);await expect(updated.locator('.order-money').first()).toHaveText('123');await expect(updated).toContainText('壹佰贰拾叁')
 const issue=(await(await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.issueNumber;const trace=(await(await page.request.post('/api/bets/quick/trace',{data:{rawText:replacement,issueNumber:issue,defaultLotteryCode:'MACAU',annotations:[],salespersonId:null}})).json()).data;expect(trace.executableTotal).toBe(123);expect(trace.parseResult.normalizationEdits.map(e=>e.type)).toEqual(Array(5).fill('FINANCIAL_NUMERAL'));expect(trace.parseResult.normalizationEdits[0].sourceSpan).toMatchObject({start:9,end:10})
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await updated.scrollIntoViewIfNeeded();await page.screenshot({path:path.resolve('../docs/verification/local-chinese-amount-mobile-20261128.png')})
})

test('Chinese overprecision and declaration mismatch do not record an order and decimals stay exact',async({page})=>{
 await login(page);const before=(await(await page.request.get('/api/bets/tema?lotteryCode=MACAU')).json()).data.total
 const bad=await submit(page,'特码01各零点零零一');await expect.poll(async()=>((await(await page.request.get(`/api/bets/quick/tasks/${bad.taskId}`)).json()).data.status)).toBe('FAILED');expect((await(await page.request.get('/api/bets/tema?lotteryCode=MACAU')).json()).data.total).toBe(before)
 const mismatch=await submit(page,'特码01各十 合计二十');await expect.poll(async()=>((await(await page.request.get(`/api/bets/quick/tasks/${mismatch.taskId}`)).json()).data.status)).toBe('FAILED');expect((await(await page.request.get('/api/bets/tema?lotteryCode=MACAU')).json()).data.total).toBe(before)
 const exact=await submit(page,'特码01各十二点五 02各零点零一'),done=await waitTask(page,exact.taskId);expect(done.totalAmount).toBe(12.51);const items=(await(await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data;expect(items.map(i=>i.amount)).toEqual(['12.50','0.01'])
})

test('number sequence ranges preserve source evidence, exact package cents and compact drag replacement through the webpage',async({page})=>{
 await login(page);const raw='特码01至03 02包十点零一 合计十点零一',task=await submit(page,raw),done=await waitTask(page,task.taskId);expect(done.totalAmount).toBe(10.01);const items=(await(await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data;expect(items.map(i=>[i.label,i.amount])).toEqual([['01','2.51'],['02','2.50'],['03','2.50'],['02','2.50']])
 await page.reload();const row=page.locator(`[data-order-id="${done.orderId}"]`);await expect(row.locator('.order-money').first()).toHaveText('10.01');await row.getByRole('button',{name:'查看解析过程',exact:true}).click();const process=page.getByRole('dialog',{name:'解析过程'});await expect(process.getByLabel('解析原文',{exact:true})).toHaveValue(raw);await expect(process.locator('.gate-card')).toContainText('¥ 10.01');await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await page.screenshot({path:path.resolve('../docs/verification/local-number-sequence-mobile-20261128.png')});await process.getByRole('button',{name:'完成查看'}).click();await page.setViewportSize({width:1440,height:1000})
 await row.getByRole('button',{name:'修改原文'}).click();const editor=page.getByRole('dialog',{name:'新解析器重解析'}),replacement='三中三01拖020304各十';await editor.getByLabel('订单原文',{exact:true}).fill(replacement);const response=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT');await editor.getByRole('button',{name:'保存修改',exact:true}).click();const saved=(await(await response).json()).data;await expect(editor).toHaveCount(0);await page.reload();const replaced=(await(await page.request.get(`/api/bets/tema/${saved.orderIds[0]}/items`)).json()).data;expect(replaced.map(i=>[i.label,i.amount])).toEqual([['01,02,03','10.00'],['01,02,04','10.00'],['01,03,04','10.00']]);await expect(page.locator(`[data-order-id="${saved.orderIds[0]}"]`)).toContainText('三中三01拖020304各十')
})

test('number sequence invalid ranges never record while punctuation and compact tails retain distinct semantics',async({page})=>{
 await login(page);const before=(await(await page.request.get('/api/bets/tema?lotteryCode=MACAU')).json()).data.total
 for(const raw of ['特码05至01各10','特码5001各10']){const task=await submit(page,raw);await expect.poll(async()=>((await(await page.request.get(`/api/bets/quick/tasks/${task.taskId}`)).json()).data.status)).toBe('FAILED')}
 expect((await(await page.request.get('/api/bets/tema?lotteryCode=MACAU')).json()).data.total).toBe(before)
 const two=await waitTask(page,(await submit(page,'特码01-05各10')).taskId);expect(two.betCount).toBe(2);expect(two.totalAmount).toBe(20);const pairs=(await(await page.request.get(`/api/bets/tema/${two.orderId}/items`)).json()).data;expect(pairs.map(i=>i.label)).toEqual(['01','05'])
 const tails=await waitTask(page,(await submit(page,'平特尾012尾各10')).taskId);expect(tails.betCount).toBe(3);expect(tails.totalAmount).toBe(30);const saved=(await(await page.request.get(`/api/bets/tema/${tails.orderId}/items`)).json()).data;expect(saved.map(i=>i.label)).toEqual(['0尾','1尾','2尾'])
 const issue=(await(await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.issueNumber,trace=(await(await page.request.post('/api/bets/quick/trace',{data:{rawText:'特码010203各10',issueNumber:issue,defaultLotteryCode:'MACAU',annotations:[],salespersonId:null}})).json()).data;expect(trace.saveable).toBe(true);expect(trace.executableBetCount).toBe(3);expect(trace.parseResult.warnings[0]).toMatchObject({type:'EXECUTABLE_REVIEW',sourceSpan:{start:2,end:8}})
})

test('quick statistics commits mixed plays, reads orders, and preserves failure information on mobile', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  expect((await page.request.get('/api/bets/quick/tasks')).status()).toBe(401)
  expect((await page.request.post('/api/bets/quick/preview', { data: { rawText: '特码 01 各10' } })).status()).toBe(401)
  await login(page)
  const raw = '特码 01 各0.1\n平码 02 各0.2'
  const task = await submit(page, raw)
  await expect(page.getByLabel('原文录入', { exact: true })).toHaveValue('')
  const done = await waitTask(page, task.taskId)
  expect(done.orderIds).toHaveLength(2)
  expect(done.totalAmount).toBe(0.3)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw })).toHaveCount(2)
  await page.reload()
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw })).toHaveCount(2)
  const failed = await submit(page, '特码 50 各10')
  await expect(page.locator(`[data-task-id="${failed.taskId}"]`)).toContainText('处理失败', { timeout: 10000 })
  await expect(page.locator(`[data-task-id="${failed.taskId}"]`)).toContainText('选择组不满足玩法约束')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.locator('.quick-entry').scrollIntoViewIfNeeded()
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }))
  await page.screenshot({ path: path.resolve('../docs/verification/local-quick-tasks-mobile.png'), fullPage: true })
  await page.locator(`[data-task-id="${failed.taskId}"]`).getByRole('button', { name: '移除提示' }).click()
  expect((await (await page.request.get(`/api/bets/quick/tasks/${failed.taskId}`)).json()).data.status).toBe('FAILED')
  expect(errors).toEqual([])
})

test('live-release workbench snapshots are stable and scoped to local membership and image inbox', async ({ page }) => {
  expect((await page.request.get('/api/bets/workbench-read/orders?lotteryCode=MACAU&issueNumber=2026327')).status()).toBe(401)
  expect((await page.request.get('/api/bets/workbench-read/images')).status()).toBe(401)
  await login(page)
  const current = (await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data
  const query = new URLSearchParams({ lotteryCode: 'MACAU', issueNumber: current.current })
  const beforeResponse = await page.request.get(`/api/bets/workbench-read/orders?${query}`)
  expect(beforeResponse.status()).toBe(200)
  const before = (await beforeResponse.json()).data
  expect(before.revision).toMatch(/^[a-f0-9]{64}$/)
  expect(before.access).toMatchObject({ scope: 'LOCAL_ACCOUNT', lotteryCode: 'MACAU', issueNumber: current.current })
  expect(before.access.viewLimit).toBeNull()
  expect(before.access.displayScope.macauIssue).toMatch(/^\d{7}$/)
  expect(before.access.displayScope.hongKongIssue).toMatch(/^\d{7}$/)
  expect(before.access).not.toHaveProperty('membershipPeriod')
  expect(before.rule.revision).toMatch(/^[a-f0-9]{64}$/)
  expect(before.scope).toMatchObject({ source: 'local app_state', readOnly: true })
  const afterResponse = await page.request.get(`/api/bets/workbench-read/orders?${query}`)
  expect(afterResponse.status()).toBe(200)
  const after = (await afterResponse.json()).data
  expect(after.revision).toBe(before.revision)
  expect(after.access).toEqual(before.access)
  expect(after.rule).toEqual(before.rule)

  expect((await page.request.get(`/api/bets/workbench-read/orders?${query}&extra=x`)).status()).toBe(422)
  expect((await page.request.get(`/api/bets/workbench-read/orders?lotteryCode=MACAU&issueNumber=2026326`)).status()).toBe(409)
  const images = await page.request.get('/api/bets/workbench-read/images')
  expect(images.status()).toBe(200)
  expect((await images.json()).data).toMatch(/^[a-f0-9]{64}$/)
  const imageCase = await page.request.get('/api/bets/quick/image-cases')
  expect(imageCase.status()).toBe(200)
  expect(Array.isArray((await imageCase.json()).data)).toBe(true)
  const imageRecognize = await page.request.post('/api/bets/quick/image-cases/example/recognize')
  expect(imageRecognize.status()).toBe(503)
  expect((await imageRecognize.json()).code).toBe('OCR_UNAVAILABLE')
  expect((await page.request.post('/api/bets/workbench-read/orders', { data: {} })).status()).toBe(405)
})

test('pasted image is saved for manual transcription while OCR stays explicitly unavailable', async ({ page }) => {
  await login(page)
  const png = Array.from(Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j2ioAAAAASUVORK5CYII=', 'base64'))
  await page.getByLabel('原文录入', { exact: true }).evaluate((element, bytes) => {
    const file = new File([new Uint8Array(bytes)], 'manual.png', { type: 'image/png' })
    const item = { kind: 'file', type: 'image/png', getAsFile: () => file }
    const event = new Event('paste', { bubbles: true, cancelable: true })
    Object.defineProperty(event, 'clipboardData', { value: { items: [item] } })
    element.dispatchEvent(event)
  }, png)
  const dialog = page.getByRole('dialog', { name: '图片识别' })
  await expect(dialog).toBeVisible()
  await expect(dialog).toContainText('未配置 OCR')
  await expect(dialog.locator('img')).toHaveAttribute('src', /\/api\/bets\/quick\/image-cases\/img_[^/]+\/image/)
  const cases = await page.request.get('/api/bets/quick/image-cases')
  expect(cases.status()).toBe(200)
  const savedCases = (await cases.json()).data
  expect(savedCases).toHaveLength(1)
  expect(savedCases[0]).toMatchObject({ status: 'RECEIVED', contentType: 'image/png' })
  const imageBytes = await page.request.get(savedCases[0].imageUrl)
  expect(imageBytes.status()).toBe(200)
  expect(imageBytes.headers()['content-type']).toBe('image/png')
  await dialog.getByRole('button', { name: '关闭', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  const raw = '特码 08 各1'
  const task = await submit(page, raw)
  await expect(page.locator(`[data-task-id="${task.taskId}"]`)).toContainText(/等待处理|正在解析|解析完成|已入单/)
  const completed = await waitTask(page, task.taskId)
  expect(completed.status).toBe('SUCCESS')
  expect(completed.totalAmount).toBe(1)
  expect((await page.request.get('/api/bets/quick/image-cases')).status()).toBe(200)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw })).toHaveCount(1)
})

test('lost queue response retries the same task without duplicate orders', async ({ page }) => {
  await login(page)
  let loseResponse = true
  const requests = []
  await page.route('**/api/bets/quick/tasks', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    requests.push(route.request().postDataJSON())
    if (loseResponse) { loseResponse = false; const result = await route.fetch(); expect(result.status()).toBe(202); return route.abort('failed') }
    return route.continue()
  })
  const raw = '三中三 复式01 02 03 04 各10'
  await page.getByLabel('原文录入', { exact: true }).fill(raw)
  await page.getByRole('button', { name: '快捷统计', exact: true }).click()
  await expect(page.locator('.quick-entry [role="alert"]')).toContainText('接收结果尚未确认')
  await expect(page.getByLabel('原文录入', { exact: true })).toHaveValue(raw)
  const original = await waitTask(page, requests[0].taskId)
  await page.getByRole('button', { name: '快捷统计', exact: true }).click()
  await expect(page.getByLabel('原文录入', { exact: true })).toHaveValue('')
  expect(requests).toHaveLength(2)
  expect(requests[1]).toEqual(requests[0])
  const retried = await waitTask(page, requests[0].taskId)
  expect(retried.orderIds).toEqual(original.orderIds)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw })).toHaveCount(1)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw }).locator('.order-money').first()).toHaveText('40')
})

test('mixed Macau-preview input splits markets without an extra Hong Kong confirmation', async ({ page }) => {
  await login(page)
  const raw = '澳门 特码 03 各10\n香港 特码 04 各20'
  await page.getByLabel('原文录入', { exact: true }).fill(raw)
  const response = page.waitForResponse(r => r.url().endsWith('/api/bets/quick/tasks') && r.request().method() === 'POST')
  await page.getByRole('button', { name: '快捷统计', exact: true }).click()
  const task = (await (await response).json()).data
  await expect(page.getByRole('alertdialog', { name: '香港今日休市' })).toHaveCount(0)
  const done = await waitTask(page, task.taskId)
  expect(done.orderIds).toHaveLength(2)
  const macau = (await (await page.request.get('/api/bets?lotteryCode=MACAU')).json()).data.items
  const hongkong = (await (await page.request.get('/api/bets?lotteryCode=HONGKONG')).json()).data.items
  expect(macau.filter(row => done.orderIds.includes(row.id))).toHaveLength(1)
  expect(hongkong.filter(row => done.orderIds.includes(row.id))).toHaveLength(1)
})

test('shared region and play titles follow preview market routing into authoritative orders and trace', async ({ page }) => {
  const errors=[];page.on('pageerror',error=>errors.push(error.message))
  await login(page)
  const raw='澳门\n特码 31各10\n香港\n三中三\n32 33 34各20'
  const previewResponse=await page.request.post('/api/bets/quick/preview',{data:{rawText:raw,fallbackLotteryCode:'MACAU',autoRegionDetect:true}})
  expect(previewResponse.status()).toBe(200)
  const preview=(await previewResponse.json()).data
  expect(preview).toMatchObject({playCode:'MIXED',betCount:2,totalAmount:30})
  expect(preview.lotteryCode).toBe('MACAU')
  expect(Object.keys(preview.bookingIssues).sort()).toEqual(['HONG_KONG','MACAU'])
  await page.getByLabel('原文录入',{exact:true}).fill(raw)
  const accepted=page.waitForResponse(r=>r.url().endsWith('/api/bets/quick/tasks')&&r.request().method()==='POST')
  await page.getByRole('button',{name:'快捷统计',exact:true}).click()
  await expect(page.getByRole('alertdialog',{name:'香港今日休市'})).toHaveCount(0)
  expect((await accepted).status()).toBe(202)
  const task=(await (await accepted).json()).data,done=await waitTask(page,task.taskId)
  expect(done).toMatchObject({betCount:2,totalAmount:30});expect(done.orderIds).toHaveLength(2)
  for(const [market,code,amount,issue] of [['MACAU','TE_MA','10.00',preview.bookingIssues.MACAU],['HONGKONG','SAN_ZHONG_SAN','20.00',preview.bookingIssues.HONG_KONG]]){
    const records=(await (await page.request.get('/api/bets?lotteryCode='+market)).json()).data.items
    const order=records.find(r=>done.orderIds.includes(r.id))
    expect(order).toMatchObject({playCode:code,issueNumber:issue,rawText:raw})
    const items=(await (await page.request.get('/api/bets/tema/'+order.id+'/items')).json()).data
    expect(items.map(item=>item.amount)).toEqual([amount])
  }
  await page.reload()
  const row=page.locator('[data-order-id="'+done.orderId+'"]')
  await row.getByRole('button',{name:'查看解析过程',exact:true}).click()
  const process=page.getByRole('dialog',{name:'解析过程',exact:true})
  await expect(process.locator('.result-card')).toHaveCount(2)
  await expect(process.locator('.review-block')).toHaveCount(0)
  await expect(process.locator('.gate-card')).toContainText('¥ 30')
  await page.setViewportSize({width:390,height:844})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await page.screenshot({path:path.resolve('../docs/verification/local-shared-title-trace-mobile-20261127.png'),fullPage:false})
  await process.getByRole('button',{name:'完成查看'}).click()
  expect(errors).toEqual([])
})

test('process modal is read-only, preserves notes and works on mobile', async ({ page }) => {
  expect((await page.request.post('/api/bets/quick/trace', { data: { rawText: '特码 01 各10' } })).status()).toBe(401)
  await login(page)
  const raw = '特码 08 08 各10', task = await submit(page, raw)
  const done = await waitTask(page, task.taskId)
  const row = page.locator('.order-list tbody tr').filter({ hasText: raw })
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: '解析过程', exact: true })
  await expect(dialog.locator('.gate-card')).toContainText('¥ 20')
  await expect(dialog).toContainText('号码08重复，已按原文保留')
  await expect(dialog.getByRole('button', { name: '保存入库' })).toHaveCount(0)
  await dialog.getByLabel('解析原文').fill('😀\n特码 08 各10\n辛苦了')
  await expect(dialog.locator('.gate-card')).toHaveCount(0)
  await dialog.getByRole('button', { name: '开始解析', exact: true }).click()
  await expect(dialog.locator('.review-block')).toHaveCount(2)
  await dialog.getByRole('checkbox', { name: '“😀”仅作为本单附言', exact: true }).check()
  await dialog.getByRole('checkbox', { name: '“辛苦了”仅作为本单附言', exact: true }).check()
  await dialog.getByRole('button', { name: '预览确认后的完整账单' }).click()
  await expect(dialog.locator('.review-block')).toHaveCount(0)
  await expect(dialog.locator('.gate-card')).toContainText('¥ 10')
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(dialog.getByRole('button', { name: '完成查看' })).toBeVisible()
  const bounds = await dialog.boundingBox()
  expect(bounds.x).toBe(0); expect(bounds.y).toBe(0); expect(bounds.width).toBe(390); expect(bounds.height).toBe(844)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await page.screenshot({ path: path.resolve('../docs/verification/local-quick-trace-mobile.png'), fullPage: false })
  await dialog.getByRole('button', { name: '完成查看' }).click()
  const items = (await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data
  expect(items).toHaveLength(2)
  expect(items.map(item => item.amount)).toEqual(['10.00', '10.00'])
  await expect(row).toContainText(raw)
})

test('simplified modification validates internally and retries a lost response without duplicate replacement', async ({ page }) => {
  await login(page)
  const raw = '特码 17 各10\n平码 18 各20', changed = '特码 17 各30\n平码 18 各40'
  const task = await submit(page, raw); await waitTask(page, task.taskId)
  const requests = [], traces = []
  page.on('request', request => {
    if (request.url().endsWith('/api/bets/quick/trace')) traces.push(request.postDataJSON())
  })
  await page.route('**/api/bets/tema/*/save-modification', async route => {
    requests.push(route.request().postDataJSON())
    if (requests.length === 1) { const response = await route.fetch(); expect(response.status()).toBe(200); return route.abort('failed') }
    return route.continue()
  })
  await page.locator('.order-list tbody tr').filter({ hasText: raw }).first().getByRole('button', { name: '修改原文' }).click()
  const dialog = page.getByRole('dialog', { name: '新解析器重解析' })
  await expect(dialog.getByLabel('订单原文', { exact: true })).toHaveValue(raw)
  await expect(dialog.getByLabel('订单原文', { exact: true })).toHaveAttribute('rows', '6')
  await expect(dialog.getByRole('button', { name: /开始解析|保存入库/ })).toHaveCount(0)
  expect(traces).toHaveLength(0)
  await dialog.getByLabel('订单原文', { exact: true }).fill('特码 17 各30\n平码 50 各40')
  await dialog.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('未识别或待核')
  expect(traces).toHaveLength(1); expect(requests).toHaveLength(0)
  await expect(dialog.getByRole('button', { name: '保存修改', exact: true })).toBeEnabled()
  await dialog.getByLabel('订单原文', { exact: true }).fill(changed)
  await dialog.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('保存结果尚未确认')
  await expect(dialog.getByLabel('订单原文', { exact: true })).toHaveValue(changed)
  expect(traces).toHaveLength(2)
  await dialog.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect(requests).toHaveLength(2); expect(requests[1]).toEqual(requests[0])
  expect(requests[0].originalRawText).toBe(raw)
  expect(requests[0].fallbackLotteryCode).toBe('MACAU')
  expect(traces).toHaveLength(2)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: changed })).toHaveCount(2)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw })).toHaveCount(0)
  await page.reload()
  await expect(page.locator('.order-list tbody tr').filter({ hasText: changed })).toHaveCount(2)
  await page.locator('.order-list tbody tr').filter({ hasText: changed }).first().getByRole('button', { name: '查看解析过程', exact: true }).click()
  await expect(page.getByRole('dialog', { name: '解析过程' }).locator('.gate-card')).toContainText('¥ 70')
  await page.screenshot({ path: path.resolve('../docs/verification/local-quick-trace-desktop.png'), fullPage: false })
})

test('a concurrent write between internal validation and save cannot overwrite the newer order', async ({ page }) => {
  await login(page)
  const raw = '特码 28 各10', task = await submit(page, raw), done = await waitTask(page, task.taskId)
  await page.locator('.order-list tbody tr').filter({ hasText: raw }).getByRole('button', { name: '修改原文' }).click()
  const dialog = page.getByRole('dialog', { name: '新解析器重解析' })
  await dialog.getByLabel('订单原文', { exact: true }).fill('特码 28 各99')
  let writes = 0
  await page.route('**/api/bets/tema/*/save-modification', async route => {
    writes++
    const trace = (await (await page.request.post('/api/bets/quick/trace', { data: { orderId: done.orderId, rawText: '特码 28 各20' } })).json()).data
    expect((await page.request.put(`/api/bets/tema/${done.orderId}/save-modification`, { data: { rawText: '特码 28 各20', traceCheck: trace.traceCheck } })).status()).toBe(200)
    return route.continue()
  })
  await dialog.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('原单已变化')
  await expect(dialog.getByLabel('订单原文', { exact: true })).toHaveValue('特码 28 各99')
  await expect(dialog.getByRole('button', { name: '保存修改', exact: true })).toBeEnabled()
  expect(writes).toBe(1)
  expect((await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data[0].amount).toBe('20.00')
  await dialog.getByRole('button', { name: '关闭', exact: true }).click()
  await page.reload()
  await expect(page.locator(`[data-order-id="${done.orderId}"]`).locator('.order-money').first()).toHaveText('20')
})

test('source deletion requires explicit restoration before the simplified editor writes', async ({ page }) => {
  await login(page)
  const raw = '特码 36 各10\n平码 37 各20', task = await submit(page, raw), done = await waitTask(page, task.taskId)
  expect(done.orderIds).toHaveLength(2)
  const [keptId, deletedId] = done.orderIds
  expect((await page.request.post('/api/bets/tema/batch-delete', { data: { orderIds: [deletedId], requestId: crypto.randomUUID() } })).status()).toBe(200)
  await page.reload()
  await page.locator(`[data-order-id="${keptId}"]`).getByRole('button', { name: '修改原文' }).click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析' }), writes = []
  page.on('request', request => { if (request.url().includes('/save-modification')) writes.push(request.postDataJSON()) })
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  const acknowledgement = editor.getByRole('checkbox', { name: '我已核对，允许按原文重新生成已删除的条目', exact: true })
  await expect(acknowledgement).toBeVisible(); await expect(acknowledgement).not.toBeChecked()
  await expect(editor.getByRole('alert')).toContainText('该来源有删除记录')
  expect(writes).toHaveLength(0)
  expect((await (await page.request.get(`/api/bets/tema/${deletedId}/items`)).json()).data).toEqual([])
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(editor.getByRole('alert')).toContainText('该来源有删除记录')
  expect(writes).toHaveLength(0)
  await acknowledgement.check()
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect(editor).toHaveCount(0)
  expect(writes).toHaveLength(1); expect(writes[0].acknowledgeSourceDeletions).toBe(true)
  await expect(page.locator('.order-list tbody tr').filter({ hasText: raw })).toHaveCount(2)
  expect((await (await page.request.get(`/api/bets/tema/${deletedId}/items`)).json()).data).toHaveLength(1)
})

test('mobile modification keeps focus and drafts through validation timeout without accepting a late response', async ({ page }) => {
  await login(page)
  const raw = '特码 42 各10', task = await submit(page, raw), done = await waitTask(page, task.taskId)
  await page.setViewportSize({ width: 390, height: 844 })
  const opener = page.locator(`[data-order-id="${done.orderId}"]`).getByRole('button', { name: '修改原文' })
  await opener.click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析' })
  await expect(editor.getByRole('button', { name: '关闭', exact: true })).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await expect(editor.getByRole('button', { name: '保存修改', exact: true })).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(editor.getByRole('button', { name: '关闭', exact: true })).toBeFocused()
  const bounds = await editor.boundingBox()
  expect(bounds.x).toBeGreaterThanOrEqual(0); expect(bounds.x + bounds.width).toBeLessThanOrEqual(390)
  await editor.getByLabel('订单原文', { exact: true }).fill('特码 42 各11')
  let release, traceReady = false, delivered = false
  const writes = []
  page.on('request', request => { if (request.url().includes('/save-modification')) writes.push(request.postDataJSON()) })
  await page.route('**/api/bets/quick/trace', async route => {
    const response = await route.fetch()
    expect(response.status()).toBe(200)
    traceReady = true
    await new Promise(resolve => { release = resolve })
    try { await route.fulfill({ response }) } catch (_) { /* The timed-out browser request may already be gone. */ }
    delivered = true
  })
  await page.clock.install()
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  await expect.poll(() => traceReady).toBe(true)
  await expect(editor.getByLabel('订单原文', { exact: true })).toBeDisabled()
  await expect(editor.getByRole('button', { name: '关闭', exact: true })).toBeDisabled()
  await expect(editor).toBeFocused()
  await page.keyboard.press('Tab'); await expect(editor).toBeFocused()
  await page.keyboard.press('Escape'); await expect(editor).toBeVisible()
  await page.locator('.order-text-mask').click({ position: { x: 1, y: 1 } }); await expect(editor).toBeVisible()
  await page.clock.fastForward(15001)
  await expect(editor.getByRole('alert')).toContainText('原文核对超时')
  await expect(editor.getByLabel('订单原文', { exact: true })).toHaveValue('特码 42 各11')
  await expect(editor.getByRole('button', { name: '保存修改', exact: true })).toBeEnabled()
  release(); await expect.poll(() => delivered).toBe(true)
  expect(writes).toHaveLength(0)
  expect((await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data[0].amount).toBe('10.00')
  await page.screenshot({ path: path.resolve('../docs/verification/local-order-text-mobile.png'), fullPage: false })
  await page.keyboard.press('Escape'); await expect(editor).toHaveCount(0); await expect(opener).toBeFocused()
})

test('zodiac package preserves remainder amounts from preview through stored items and trace', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const raw = '六肖 鼠牛虎兔龙马 各10.01'
  const preview = await page.request.post('/api/bets/quick/preview', { data: { rawText: raw } })
  expect(preview.status()).toBe(200)
  expect((await preview.json()).data.selectionAmounts).toEqual([
    2.51, 2.5, 2.5, 2.5, 2.51, 2.5, 2.5, 2.5, 2.51, 2.5, 2.5, 2.5,
    2.51, 2.5, 2.5, 2.5, 2.51, 2.5, 2.5, 2.5, 2.01, 2, 2, 2, 2
  ])
  const task = await submit(page, raw), done = await waitTask(page, task.taskId)
  expect(done.betCount).toBe(25); expect(done.totalAmount).toBe(60.06)
  await page.reload()
  const row = page.locator(`[data-order-id="${done.orderId}"]`)
  await expect(row).toContainText('60.06')
  const items = (await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data
  expect(items).toHaveLength(25)
  expect(items[0].amount).toBe('2.51'); expect(items[20].amount).toBe('2.01')
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: '解析过程' })
  await expect(dialog.locator('.result-card')).toContainText('6 个生肖 × ¥10.01 = ¥60.06')
  await expect(dialog.locator('.gate-card')).toContainText('¥ 60.06')
  await dialog.getByText('展开号码', { exact: false }).click()
  await expect(dialog.locator('.number-ball')).toHaveCount(25)
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await page.screenshot({ path: path.resolve('../docs/verification/local-zodiac-package-mobile.png'), fullPage: false })
  await dialog.getByRole('button', { name: '完成查看' }).click()
  const failed = await submit(page, '六肖 鼠牛虎兔龙马 各0.01')
  await expect(page.locator(`[data-task-id="${failed.taskId}"]`)).toContainText('分摊后每个号码须至少0.01元', { timeout: 10000 })
  await expect(row).toContainText('60.06')
  expect(errors).toEqual([])
})

test('fullwidth digits and number unit words preserve source text through queue, trace and modification', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const raw = '特码 ０１ ０２ 每个号码１０.２５'
  const preview = await page.request.post('/api/bets/quick/preview', { data: { rawText: raw } })
  expect(preview.status()).toBe(200)
  const parsed = (await preview.json()).data
  expect(parsed.normalizedText).toBe(raw)
  expect(parsed.numbers).toEqual([1, 2])
  expect(parsed.selectionAmounts).toEqual([10.25, 10.25])
  const task = await submit(page, raw), done = await waitTask(page, task.taskId)
  expect(done.totalAmount).toBe(20.5)
  await page.reload()
  const row = page.locator(`[data-order-id="${done.orderId}"]`)
  await expect(row).toContainText(raw)
  await expect(row.locator('.order-money').first()).toHaveText('20.5')
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: '解析过程' })
  await expect(dialog.getByLabel('解析原文')).toHaveValue(raw)
  await expect(dialog.locator('.gate-card')).toContainText('¥ 20.5')
  await dialog.getByText('展开号码', { exact: false }).click()
  await expect(dialog.locator('.number-ball')).toHaveText(['01', '02'])
  const trace = (await (await page.request.post('/api/bets/quick/trace', { data: { orderId: done.orderId, rawText: raw } })).json()).data
  expect(trace.normalizedText).toBe('特码 01 02 每个号码10.25')
  expect(trace.parseResult.normalizationEdits).toHaveLength(8)
  expect(trace.canonicalCommands).toEqual(['特码 01 02 每注 10.25元'])
  expect(trace.parseResult.clauses[0].selectors.map(value => raw.slice(value.source.start, value.source.end))).toEqual(['０１', '０２'])
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await page.screenshot({ path: path.resolve('../docs/verification/local-quick-normalization-mobile.png'), fullPage: false })
  await dialog.getByRole('button', { name: '完成查看' }).click()
  await row.getByRole('button', { name: '修改原文' }).click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析' })
  const replacement = '特码 ０２ 每个数１５.５０'
  await editor.getByLabel('订单原文', { exact: true }).fill(replacement)
  const validation = page.waitForResponse(response => response.url().endsWith('/api/bets/quick/trace'))
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  expect((await (await validation).json()).data.executableTotal).toBe(15.5)
  await expect(editor).toHaveCount(0)
  await expect(row).toContainText(replacement)
  const items = (await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data
  expect(items).toHaveLength(1)
  expect(items[0].amount).toBe('15.50')
  expect(errors).toEqual([])
})

test('declared compound pools preserve duplicate evidence, block late markers, and allow verified replacement', async ({ page }) => {
  const errors=[];page.on('pageerror',error=>errors.push(error.message))
  await login(page)
  const raw='三中三 复式01 01 02 03 04各10'
  const done=await waitTask(page,(await submit(page,raw)).taskId)
  expect(done).toMatchObject({betCount:4,totalAmount:40})
  const expected=['01,02,03','01,02,04','01,03,04','02,03,04']
  let items=(await (await page.request.get('/api/bets/tema/'+done.orderId+'/items')).json()).data
  expect(items.map(i=>i.label)).toEqual(expected);expect(items.map(i=>i.amount)).toEqual(Array(4).fill('10.00'))
  await page.reload()
  const row=page.locator('[data-order-id="'+done.orderId+'"]')
  await row.getByRole('button',{name:'查看解析过程',exact:true}).click()
  const dialog=page.getByRole('dialog',{name:'解析过程',exact:true})
  await expect(dialog.locator('.result-card mark')).toHaveText('解析确认')
  await expect(dialog.locator('.global-warnings')).toContainText('组合计算与入单仅保留第一次')
  const traced=(await (await page.request.post('/api/bets/quick/trace',{data:{orderId:done.orderId,rawText:raw}})).json()).data
  expect(traced.saveable).toBe(true)
  expect(traced.parseResult.clauses[0].selectors.map(s=>raw.slice(s.source.start,s.source.end))).toEqual(['01','01','02','03','04'])
  const late='三中三 01 02 03 04各10 复式05 06 07 08各20'
  await dialog.getByLabel('解析原文').fill(late)
  await dialog.getByRole('button',{name:'开始解析',exact:true}).click()
  await expect(dialog.locator('.result-card')).toHaveCount(2)
  await expect(dialog.locator('.result-card').nth(1).locator('mark')).toHaveText('无法识别')
  await expect(dialog.locator('.gate-card.blocked')).toContainText('正式入单会阻断')
  await expect(dialog.locator('.gate-card.blocked')).toContainText('¥ 0')
  await page.setViewportSize({width:390,height:844})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await page.screenshot({path:path.resolve('../docs/verification/local-compound-blocked-mobile-20261127.png'),fullPage:false})
  await dialog.getByRole('button',{name:'完成查看'}).click()
  await page.setViewportSize({width:1440,height:1000})
  await row.getByRole('button',{name:'修改原文'}).click()
  const editor=page.getByRole('dialog',{name:'新解析器重解析'})
  await editor.getByLabel('订单原文',{exact:true}).fill(late)
  let writes=0
  page.on('request',r=>{if(r.url().includes('/save-modification')&&r.method()==='PUT')writes++})
  await editor.getByRole('button',{name:'保存修改',exact:true}).click()
  await expect(editor.getByRole('alert')).toContainText('未识别或待核')
  expect(writes).toBe(0)
  items=(await (await page.request.get('/api/bets/tema/'+done.orderId+'/items')).json()).data
  expect(items.map(i=>i.label)).toEqual(expected)
  const replacement='三中三 复试05 06 07 08各20'
  await editor.getByLabel('订单原文',{exact:true}).fill(replacement)
  const savedResponse=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT')
  await editor.getByRole('button',{name:'保存修改',exact:true}).click()
  const saved=(await (await savedResponse).json()).data
  await expect(editor).toHaveCount(0);expect(writes).toBe(1)
  expect(saved).toMatchObject({betCount:4,totalAmount:80})
  items=(await (await page.request.get('/api/bets/tema/'+saved.orderIds[0]+'/items')).json()).data
  expect(items.map(i=>i.label)).toEqual(['05,06,07','05,06,08','05,07,08','06,07,08'])
  expect(items.map(i=>i.amount)).toEqual(Array(4).fill('20.00'))
  expect(errors).toEqual([])
})

test('declared totals show exact checks, reject mismatched writes, and preserve replacement amounts', async ({ page }) => {
  const errors=[];page.on('pageerror',e=>errors.push(e.message))
  await login(page)
  const raw='特码21各0.1 22各0.2 合计0.30'
  const done=await waitTask(page,(await submit(page,raw)).taskId)
  expect(done).toMatchObject({betCount:2,totalAmount:0.3})
  let items=(await (await page.request.get('/api/bets/tema/'+done.orderId+'/items')).json()).data
  expect(items.map(i=>i.amount)).toEqual(['0.10','0.20'])
  await page.reload();const row=page.locator('[data-order-id="'+done.orderId+'"]')
  await row.getByRole('button',{name:'查看解析过程',exact:true}).click()
  const process=page.getByRole('dialog',{name:'解析过程',exact:true})
  await expect(process.locator('.total-comparison')).toContainText('正文合计 ¥0.30声明合计 ¥0.30')
  await expect(process.locator('.total-comparison')).toContainText('一致')
  await process.getByLabel('解析原文').fill('特码21各0.1 22各0.2 合计0.31')
  await process.getByRole('button',{name:'开始解析',exact:true}).click()
  await expect(process.locator('.total-comparison.mismatch')).toContainText('金额不一致')
  await expect(process.locator('.gate-card.blocked')).toContainText('正式入单会阻断')
  await expect(process.locator('.gate-card.blocked')).toContainText('¥ 0.3')
  await page.setViewportSize({width:390,height:844})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await process.locator('.total-comparison.mismatch').scrollIntoViewIfNeeded()
  await page.screenshot({path:path.resolve('../docs/verification/local-declared-total-mobile-20261127.png'),fullPage:false})
  await process.getByRole('button',{name:'完成查看'}).click();await page.setViewportSize({width:1440,height:1000})
  await row.getByRole('button',{name:'修改原文'}).click()
  const editor=page.getByRole('dialog',{name:'新解析器重解析'});let writes=0
  page.on('request',r=>{if(r.url().includes('/save-modification')&&r.method()==='PUT')writes++})
  await editor.getByLabel('订单原文',{exact:true}).fill('特码21各10 22各20 合计31')
  await editor.getByRole('button',{name:'保存修改',exact:true}).click()
  await expect(editor.getByRole('alert')).toContainText('未识别或待核');expect(writes).toBe(0)
  items=(await (await page.request.get('/api/bets/tema/'+done.orderId+'/items')).json()).data
  expect(items.map(i=>i.amount)).toEqual(['0.10','0.20'])
  await editor.getByLabel('订单原文',{exact:true}).fill('特码21各10 22各20 合计30')
  const savedResponse=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT')
  await editor.getByRole('button',{name:'保存修改',exact:true}).click()
  const saved=(await (await savedResponse).json()).data
  expect(saved).toMatchObject({betCount:2,totalAmount:30});expect(writes).toBe(1);await expect(editor).toHaveCount(0)
  items=(await (await page.request.get('/api/bets/tema/'+saved.orderIds[0]+'/items')).json()).data
  expect(items.map(i=>i.amount)).toEqual(['10.00','20.00'])
  const failed=await submit(page,'特码23各10 合计99')
  await expect.poll(async()=>((await (await page.request.get('/api/bets/quick/tasks/'+failed.taskId)).json()).data).status).toBe('FAILED')
  const failure=(await (await page.request.get('/api/bets/quick/tasks/'+failed.taskId)).json()).data
  expect(failure.errorCode).toBe('QUICK_TOTAL_REVIEW_REQUIRED')
  expect(failure.orderIds).toEqual([])
  expect(errors).toEqual([])
})

test('package totals preserve remainder amounts through recording, trace and source replacement', async ({ page }) => {
  const errors=[];page.on('pageerror',e=>errors.push(e.message))
  await login(page)
  const raw='特码23 21 22包10.01 合计10.01'
  const done=await waitTask(page,(await submit(page,raw)).taskId)
  expect(done).toMatchObject({betCount:3,totalAmount:10.01})
  let items=(await (await page.request.get('/api/bets/tema/'+done.orderId+'/items')).json()).data
  expect(items.map(i=>[i.label,i.amount])).toEqual([['23','3.34'],['21','3.34'],['22','3.33']])
  await page.reload();const row=page.locator('[data-order-id="'+done.orderId+'"]')
  await row.getByRole('button',{name:'查看解析过程',exact:true}).click()
  const process=page.getByRole('dialog',{name:'解析过程',exact:true})
  await expect(process.locator('.embedded-clause-summary')).toContainText('选择池包额')
  await expect(process.locator('.embedded-clause-summary')).toContainText('本段共包 ¥10.01')
  await expect(process.locator('.total-comparison')).toContainText('正文合计 ¥10.01声明合计 ¥10.01')
  await page.setViewportSize({width:390,height:844})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await process.locator('.embedded-clause-summary').scrollIntoViewIfNeeded()
  await page.screenshot({path:path.resolve('../docs/verification/local-package-total-mobile-20261127.png'),fullPage:false})
  await process.getByLabel('解析原文').fill('三中三01 02 03 04包10.01')
  await process.getByRole('button',{name:'开始解析',exact:true}).click()
  await expect(process.locator('.result-card mark')).toHaveText('无法识别')
  await expect(process.locator('.gate-card.blocked')).toContainText('¥ 0')
  await process.getByRole('button',{name:'完成查看'}).click();await page.setViewportSize({width:1440,height:1000})
  await row.getByRole('button',{name:'修改原文'}).click()
  const editor=page.getByRole('dialog',{name:'新解析器重解析'});let writes=0
  page.on('request',r=>{if(r.url().includes('/save-modification')&&r.method()==='PUT')writes++})
  await editor.getByLabel('订单原文',{exact:true}).fill('特码23 21 22包额10')
  await editor.getByRole('button',{name:'保存修改',exact:true}).click()
  await expect(editor.getByRole('alert')).toContainText('未识别或待核');expect(writes).toBe(0)
  items=(await (await page.request.get('/api/bets/tema/'+done.orderId+'/items')).json()).data
  expect(items.map(i=>i.amount)).toEqual(['3.34','3.34','3.33'])
  await editor.getByLabel('订单原文',{exact:true}).fill('三中三复式01 02 03 04包10.01')
  const savedResponse=page.waitForResponse(r=>r.url().includes('/save-modification')&&r.request().method()==='PUT')
  await editor.getByRole('button',{name:'保存修改',exact:true}).click()
  const saved=(await (await savedResponse).json()).data
  expect(saved).toMatchObject({betCount:4,totalAmount:10.01});expect(writes).toBe(1);await expect(editor).toHaveCount(0)
  items=(await (await page.request.get('/api/bets/tema/'+saved.orderIds[0]+'/items')).json()).data
  expect(items.map(i=>i.label)).toEqual(['01,02,03','01,02,04','01,03,04','02,03,04'])
  expect(items.map(i=>i.amount)).toEqual(['2.51','2.50','2.50','2.50'])
  expect(errors).toEqual([])
})

test('amount groups retain their prices and implicit pools require review before source replacement', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const raw = '特码 01 每注10 02 每注20'
  const task = await submit(page, raw), done = await waitTask(page, task.taskId)
  expect(done.totalAmount).toBe(30)
  await page.reload()
  const row = page.locator(`[data-order-id="${done.orderId}"]`)
  await row.getByRole('button', { name: '查看解析过程', exact: true }).click()
  const process = page.getByRole('dialog', { name: '解析过程' })
  await expect(process.locator('.result-card')).toHaveCount(2)
  await expect(process.locator('.result-card').nth(0)).toContainText('1 个号码 × ¥10 = ¥10')
  await expect(process.locator('.result-card').nth(1)).toContainText('1 个号码 × ¥20 = ¥20')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await page.screenshot({ path: path.resolve('../docs/verification/local-quick-scopes-mobile.png'), fullPage: false })
  await process.getByRole('button', { name: '完成查看' }).click()
  await row.getByRole('button', { name: '修改原文' }).click()
  const editor = page.getByRole('dialog', { name: '新解析器重解析' })
  const writes = []
  page.on('request', request => { if (request.url().includes('/save-modification')) writes.push(request.postDataJSON()) })
  await editor.getByLabel('订单原文', { exact: true }).fill('三中三 01 02 03 04 每组10')
  const unresolved = page.waitForResponse(response => response.url().endsWith('/api/bets/quick/trace'))
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  const validation = (await (await unresolved).json()).data
  expect(validation.saveable).toBe(false)
  expect(validation.parseResult.clauses.map(clause => clause.status)).toEqual(['AMBIGUOUS'])
  expect(validation.executableTotal).toBe(40)
  expect(validation.parseResult.warnings.some(warning => warning.message.includes('未声明复式'))).toBe(true)
  await expect(editor.getByRole('alert')).toContainText('未识别或待核')
  expect(writes).toHaveLength(0)
  expect((await (await page.request.get(`/api/bets/tema/${done.orderId}/items`)).json()).data.map(item => item.amount)).toEqual(['10.00', '20.00'])
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.screenshot({ path: path.resolve('../docs/verification/local-quick-scopes-review.png'), fullPage: false })
  const replacement = '三中三 01 02 03 每组10 04 05 06 每组20'
  await editor.getByLabel('订单原文', { exact: true }).fill(replacement)
  const confirmed = page.waitForResponse(response => response.url().endsWith('/api/bets/quick/trace'))
  const savedResponse = page.waitForResponse(response => response.url().includes('/save-modification') && response.request().method() === 'PUT')
  await editor.getByRole('button', { name: '保存修改', exact: true }).click()
  const confirmation = (await (await confirmed).json()).data
  expect(confirmation.parseResult.clauses.map(clause => clause.status)).toEqual(['CONFIRMED', 'CONFIRMED'])
  const saved = (await (await savedResponse).json()).data
  await expect(editor).toHaveCount(0)
  const restoredOrders = page.waitForResponse(response => response.url().includes('/api/bets/workbench-read/orders?') && response.status() === 200)
  await page.reload()
  await restoredOrders
  await expect(page.locator(`[data-order-id="${saved.orderIds[0]}"]`).locator('.order-money').first()).toHaveText('30')
  const items = (await (await page.request.get(`/api/bets/tema/${saved.orderIds[0]}/items`)).json()).data
  expect(items.map(item => [item.label, item.amount])).toEqual([['01,02,03', '10.00'], ['04,05,06', '20.00']])
  expect(errors).toEqual([])
})
