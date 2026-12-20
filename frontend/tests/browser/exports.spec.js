import { test, expect } from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'

async function login(page, route='/bet-details') {
  await page.addInitScript(() => {
    if (navigator.clipboard) Object.defineProperty(navigator.clipboard,'write',{value:async()=>{throw new Error('fixture: clipboard unavailable')}})
  })
  await page.goto(route)
  await page.getByLabel('access',{exact:true}).fill('local-demo-gate')
  await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('账号',{exact:true}).fill('demo@example.test')
  await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345')
  await page.getByRole('button',{name:'登录',exact:true}).click()
  await expect(page).toHaveURL(route)
  await expect(page.locator('.order-list tbody tr[data-order-id]')).toHaveCount(50)
}
async function pngFile(download, name) {
  const target=path.resolve('../docs/verification',name)
  await download.saveAs(target)
  const bytes=await fs.readFile(target)
  expect(bytes.subarray(0,8).toString('hex')).toBe('89504e470d0a1a0a')
  expect(bytes.length).toBeGreaterThan(1000)
  return {width:bytes.readUInt32BE(16),height:bytes.readUInt32BE(20),target}
}

test('statistics exports every page into 250-row PNGs and reads persisted quota',async({page})=>{
  expect((await page.request.get('/api/bets/tema/image-export')).status()).toBe(401)
  expect((await page.request.post('/api/account/order-exports',{data:{exportType:'TABLE',orderIds:['export_order_1']}})).status()).toBe(401)
  await login(page)
  const pages=[],downloads=[]
  page.on('request',request=>{const url=new URL(request.url());if(url.pathname==='/api/bets/tema'&&url.searchParams.get('pageSize')==='200')pages.push(Number(url.searchParams.get('page')))})
  page.on('download',download=>downloads.push(download))
  await page.getByRole('button',{name:'导出图片',exact:true}).click()
  await expect(page.getByRole('status')).toContainText('已生成 2 个文件')
  await expect.poll(()=>downloads.length).toBe(2)
  expect(pages).toEqual([1,2])
  expect(downloads.map(item=>item.suggestedFilename())).toEqual(['统计明细-1.png','统计明细-2.png'])
  expect(await pngFile(downloads[0],'local-export-statistics-page-1.png')).toMatchObject({width:1500,height:8684})
  expect(await pngFile(downloads[1],'local-export-statistics-page-2.png')).toMatchObject({width:1500,height:218})
  const membership=(await(await page.request.get('/api/account/membership')).json()).data
  expect(membership.exportUsed).toBe(251);expect(membership.exportRemaining).toBe(1637)
  const csvEvent=page.waitForEvent('download')
  await page.getByRole('button',{name:'导出表格',exact:true}).click()
  const csv=await csvEvent;await csv.saveAs(path.resolve('../docs/verification/local-export-statistics.csv'))
  const text=await fs.readFile(await csv.path(),'utf8')
  expect(text).toContain('"记录数","251"');expect(text).toContain('导出样本 251');expect(text).toContain('长原文专用')
  expect((await(await page.request.get('/api/account/membership')).json()).data.exportUsed).toBe(251)
  await page.goto('/subscription')
  await expect(page.locator('.subscription-stat').first()).toContainText('251')
  await page.getByText('分彩种额度',{exact:true}).click()
  await expect(page.locator('.subscription-extra-quota')).toContainText('累计 251 条 / 额度 1,888 条')
  await page.setViewportSize({width:390,height:844})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await page.screenshot({path:path.resolve('../docs/verification/local-export-quota-mobile.png'),fullPage:true})
})

test('sales images preserve full long source, distinguish simple/detail, and download when clipboard fails',async({page})=>{
  const errors=[];page.on('pageerror',error=>errors.push(error.message))
  await login(page,'/sales')
  await page.getByLabel('搜索原文').fill('长原文专用 苹果')
  await page.getByRole('button',{name:'查找',exact:true}).click()
  await expect(page.locator('.order-list tbody tr[data-order-id]')).toHaveCount(1)
  const requests=[];page.on('request',request=>{if(request.url().includes('/api/bets/tema/image-export?'))requests.push(new URL(request.url()))})
  const simpleEvent=page.waitForEvent('download')
  await page.getByRole('button',{name:'导出简约图',exact:true}).click()
  const simple=await pngFile(await simpleEvent,'local-export-sales-simple.png')
  await expect(page.locator('.order-list').getByRole('status')).toContainText('共 1 条记录')
  const detailEvent=page.waitForEvent('download')
  await page.getByRole('button',{name:'导出详情图',exact:true}).click()
  const detail=await pngFile(await detailEvent,'local-export-sales-detail.png')
  expect(simple.width).toBe(1760);expect(detail.width).toBe(2320)
  expect(simple.height).toBeGreaterThan(1000);expect(detail.height).toBeGreaterThan(1000)
  expect(requests.map(url=>url.searchParams.get('variant'))).toEqual(['simple','detail'])
  expect(requests.every(url=>url.searchParams.get('keyword')==='')).toBe(true)
  expect(errors).toEqual([])
})

test('workbench CSV and both images read recognized error money without adding it to valid totals',async({page})=>{
  await page.addInitScript(()=>{
    window.exportCanvasText=[];const original=CanvasRenderingContext2D.prototype.fillText
    CanvasRenderingContext2D.prototype.fillText=function(text,...args){window.exportCanvasText.push(String(text));return original.call(this,text,...args)}
  })
  const disputed='export_order_251'
  await page.route('**/api/bets/tema?*',async route=>{
    const response=await route.fetch(),body=await response.json()
    for(const key of ['items','rows'])for(const row of body.data[key]||[])if(row.id===disputed)Object.assign(row,{status:'ERROR',displayStatus:'ERROR',errorMessage:'争议文本待确认'})
    Object.assign(body.data,{disputedRowIds:[disputed],disputedRecognizedAmounts:{[disputed]:'30.00'},disputedRecognizedRebates:{[disputed]:'0.30'}})
    await route.fulfill({response,json:body})
  })
  await page.route('**/api/bets/tema/image-export?*',async route=>{
    const response=await route.fetch(),body=await response.json()
    for(const row of body.data.rows)if(row.id===disputed)Object.assign(row,{status:'ERROR',errorMessage:'争议文本待确认'})
    Object.assign(body.data,{disputedRowIds:[disputed],disputedRecognizedAmounts:{[disputed]:'30.00'},disputedRecognizedRebates:{[disputed]:'0.30'}})
    await route.fulfill({response,json:body})
  })
  await login(page,'/sales');const row=page.locator(`[data-order-id="${disputed}"]`)
  await expect(row.locator('.order-money').first()).toHaveText('30')
  const csvEvent=page.waitForEvent('download');await page.getByRole('button',{name:'导出表格',exact:true}).click();const csv=await csvEvent,text=await fs.readFile(await csv.path(),'utf8')
  expect(text).toMatch(/导出样本 251","30.00","0.30"/);expect(text).toContain('"金额","2510.00"')
  await csv.saveAs(path.resolve('../docs/verification/local-disputed-export-20261128.csv'))
  await page.getByLabel('搜索原文').fill('导出样本 251');await page.getByRole('button',{name:'查找',exact:true}).click();await expect(page.locator('.order-list tbody tr')).toHaveCount(1)
  for(const [button,variant] of [['导出简约图','simple'],['导出详情图','detail']]){
    await page.evaluate(()=>window.exportCanvasText=[])
    const event=page.waitForEvent('download');await page.getByRole('button',{name:button,exact:true}).click();await pngFile(await event,`local-disputed-export-${variant}-20261128.png`)
    const words=await page.evaluate(()=>window.exportCanvasText)
    expect(words).toContain('30');expect(words).toContain('0.30');expect(words).toContain('全部汇总（共 1 条）');expect(words).toContain('总金额 0.00 · 返水合计 0.00');expect(words).toContain('解析错误')
    await expect(page.locator('.order-list').getByRole('status')).toContainText('共 1 条记录')
  }
  const original=(await(await page.request.get('/api/bets/tema?lotteryCode=MACAU&keyword=导出样本%20251')).json()).data.items[0]
  expect(original).toMatchObject({id:disputed,status:'RECORDED',totalAmount:'10.00'})
})

test('recognized active item mismatch rejects image before quota registration',async({page})=>{
  await page.route('**/api/bets/tema/image-export?*',async route=>{
    const response=await route.fetch(),body=await response.json();Object.assign(body.data,{disputedRowIds:['export_order_251'],disputedRecognizedAmounts:{export_order_251:'30.00'},disputedRecognizedRebates:{}});await route.fulfill({response,json:body})
  })
  await login(page,'/sales');let registrations=0,downloads=0
  page.on('request',request=>{if(new URL(request.url()).pathname==='/api/account/order-exports')registrations++});page.on('download',()=>downloads++)
  await page.getByRole('button',{name:'导出详情图',exact:true}).click();await expect(page.getByRole('alert')).toContainText('子项金额不一致');expect(registrations).toBe(0);expect(downloads).toBe(0)
})

test('manual source summary is shared by table CSV images and client keywords while persisted text stays intact',async({page})=>{
  await page.addInitScript(()=>{
    window.manualCanvasText=[];const original=CanvasRenderingContext2D.prototype.fillText
    CanvasRenderingContext2D.prototype.fillText=function(text,...args){window.manualCanvasText.push(String(text));return original.call(this,text,...args)}
  })
  await login(page,'/sales');await page.getByLabel('搜索原文').fill('10元');await page.getByRole('button',{name:'查找',exact:true}).click()
  const row=page.locator('[data-order-id="export_order_3"]'),display='手动投注： #1 特码 07，10元'
  await expect(page.locator('.order-list tbody tr')).toHaveCount(1);await expect(row.locator('.source-link')).toHaveText(display)
  const csvEvent=page.waitForEvent('download');await page.getByRole('button',{name:'导出表格',exact:true}).click();const csv=await csvEvent,text=await fs.readFile(await csv.path(),'utf8')
  expect(text).toContain(display);expect(text).not.toContain('#1. special');await csv.saveAs(path.resolve('../docs/verification/local-manual-display-export-20261128.csv'))
  for(const [button,variant] of [['导出简约图','simple'],['导出详情图','detail']]){
    await page.evaluate(()=>window.manualCanvasText=[])
    const event=page.waitForEvent('download');await page.getByRole('button',{name:button,exact:true}).click();await pngFile(await event,`local-manual-display-export-${variant}-20261128.png`)
    const words=await page.evaluate(()=>window.manualCanvasText);expect(words).toContain(display);expect(words.some(word=>word.includes('#1. special'))).toBe(false);expect(words).toContain('总金额 10.00 · 返水合计 0.40')
  }
  const client=await page.evaluate(async()=>{
    const {prepareSalesReport}=await import('/src/domain/orderImages.js'),response=await fetch('/api/bets/tema/image-export?lotteryCode=MACAU&variant=detail'),body=await response.json()
    const report=prepareSalesReport(body.data,{keyword:'手动投注 特码 07'})
    return {ids:report.rows.map(row=>row.id),display:report.rows[0].displayRaw,raw:report.rows[0].rawText,amount:report.amount}
  })
  expect(client).toEqual({ids:['export_order_3'],display,raw:'#1. special 7 10元',amount:10})
  const saved=(await(await page.request.get('/api/bets/tema?lotteryCode=MACAU&keyword=10元')).json()).data.items[0]
  expect(saved).toMatchObject({id:'export_order_3',rawText:'#1. special 7 10元',totalAmount:'10.00',status:'RECORDED'})
})

test('registration response loss and canvas failure reuse receipt without duplicate counting',async({page})=>{
  await login(page)
  const requests=[]
  await page.route('**/api/account/order-exports',async route=>{
    requests.push(route.request().postDataJSON())
    if(requests.length===1){const response=await route.fetch();expect(response.status()).toBe(200);return route.abort('failed')}
    return route.continue()
  })
  let downloads=0;page.on('download',()=>downloads++)
  await page.getByRole('button',{name:'导出图片',exact:true}).click()
  await expect(page.getByRole('alert')).toContainText('登记结果尚未确认')
  expect(downloads).toBe(0)
  await page.evaluate(()=>{window.savedCanvasToBlob=HTMLCanvasElement.prototype.toBlob;HTMLCanvasElement.prototype.toBlob=function(callback){callback(null)}})
  await page.getByRole('button',{name:'导出图片',exact:true}).click()
  await expect(page.getByRole('alert')).toContainText('图片生成失败')
  expect(downloads).toBe(0)
  expect(requests[1]).toEqual(requests[0])
  await page.evaluate(()=>{HTMLCanvasElement.prototype.toBlob=window.savedCanvasToBlob})
  await page.getByRole('button',{name:'导出图片',exact:true}).click()
  await expect(page.getByRole('status')).toContainText('已生成 2 个文件')
  expect(requests[2]).toEqual(requests[0])
  expect((await(await page.request.get('/api/account/membership')).json()).data.exportUsed).toBe(251)
})

test('cancelled export does not download and a content change before registration rejects stale snapshot',async({page})=>{
  await login(page)
  let release, intercepted
  const held=new Promise(resolve=>{release=resolve})
  await page.route('**/api/bets/tema?**',async route=>{
    if(new URL(route.request().url()).searchParams.get('pageSize')!=='200')return route.continue()
    const response=await route.fetch();intercepted=true;await held
    try{await route.fulfill({response})}catch{}
  })
  let downloads=0;page.on('download',()=>downloads++)
  await page.getByRole('button',{name:'导出图片',exact:true}).click()
  await expect.poll(()=>intercepted).toBe(true)
  await page.getByRole('button',{name:'取消导出',exact:true}).click();release()
  await page.unroute('**/api/bets/tema?**')
  expect(downloads).toBe(0)
  await page.route('**/api/account/order-exports',async route=>{
    const orderId='export_order_251'
    expect((await page.request.delete(`/api/bets/tema/${orderId}?requestId=export-stale-delete`)).status()).toBe(200)
    await route.continue()
  })
  await page.getByRole('button',{name:'导出图片',exact:true}).click()
  await expect(page.getByRole('alert')).toContainText('可查看范围已变化')
  expect(downloads).toBe(0)
})
