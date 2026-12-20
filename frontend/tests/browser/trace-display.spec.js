import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import {sourceDialog,metrics} from './support/trace-source.mjs'
const baseline=process.env.DFH_TRACE_DISPLAY_BASELINE==='true'
async function login(page){
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.issue-view b').first()).toHaveText(/^\d{7}$/)
}
async function record(page,raw){
 const payload={taskId:crypto.randomUUID(),rawText:raw,sourceLotteryCode:'MACAU',sourceIssueNumber:(await(await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.current}
 const preview=(await(await page.request.post('/api/bets/quick/preview',{data:payload})).json()).data
 expect((await page.request.post('/api/bets/quick/tasks',{data:{...payload,previewCheck:preview.previewCheck}})).status()).toBe(202)
 let done;await expect.poll(async()=>{done=(await(await page.request.get('/api/bets/quick/tasks/'+payload.taskId)).json()).data;return done.status}).toBe('SUCCESS')
 await page.reload();const response=page.waitForResponse(r=>r.url().endsWith('/api/bets/quick/trace'))
 await page.locator(`[data-order-id="${done.orderId}"]`).getByRole('button',{name:'查看解析过程',exact:true}).click()
 const fixture=(await(await response).json()).data
 return {row:{id:done.orderId,rawText:raw,issueNumber:payload.sourceIssueNumber,lotteryCode:'MACAU',totalAmount:done.totalAmount,salespersonName:'管理员/补货'},fixture,dialog:page.getByRole('dialog',{name:'解析过程',exact:true})}
}
test('retained compiled source and local trace share selector content, formulas and responsive geometry',async({page,context})=>{
 await login(page);const {row,fixture,dialog}=await record(page,'特码01 02各10'),source=await context.newPage()
 await source.goto('/sales');await sourceDialog(source,row,fixture)
 const reports=[]
 for(const viewport of [{width:1440,height:1000},{width:980,height:900},{width:390,height:844}]){
  await page.setViewportSize(viewport);await source.setViewportSize(viewport)
  const local=await metrics(dialog),original=await metrics(source.getByRole('dialog',{name:'保留源模板重放'}))
  const differences=[];for(const key of Object.keys(local))for(const property of Object.keys(local[key])){const delta=Math.abs(local[key][property]-original[key][property]);if(delta>.5)differences.push({key,property,local:local[key][property],source:original[key][property],delta})}
  reports.push({viewport,local,source:original,differences,maximumDifference:Math.max(0,...differences.map(d=>d.delta))})
  await dialog.screenshot({path:path.resolve(`../docs/verification/trace-display-${viewport.width}-${baseline?'before':'after'}-20261128.png`)})
 }
 await fs.writeFile(path.resolve(`../docs/verification/trace-display-geometry-${baseline?'before':'after'}-20261128.json`),JSON.stringify({scope:'Retained compiled component with imports adapted to local Vue and read-only DTO; same actual isolated trace with internal rule identity projected to market-vGeneration display label; no source network',sourceNetworkRequests:0,reports},null,2)+'\n')
 if(!baseline)for(const report of reports)expect(report.differences).toEqual([])
 if(baseline)expect(reports.some(r=>r.differences.length)).toBe(true)
 await source.close()
})

test('actual duplicate stake and width/financial normalization explain the saved original without changing it',async({page})=>{
 test.skip(baseline,'Post-change display contract')
 const errors=[];page.on('pageerror',e=>errors.push(e.message))
 await login(page);const raw='特码０１ ０１各壹拾 合计２０',{row,dialog}=await record(page,raw)
 await expect(dialog.locator('.embedded-clause-summary>p')).toHaveText('投注内容01、01')
 await expect(dialog.locator('.embedded-clause-summary strong')).toHaveText('2 个号码 × ¥10 = ¥20')
 await expect(dialog.locator('.warning-list')).toContainText('重复号码（保留）')
 await expect(dialog.locator('.total-comparison')).toContainText('¥20.00')
 await expect(dialog.locator('.normalization-evidence')).toContainText('大写金额数字兼容')
 await expect(dialog.locator('.normalization-evidence')).toContainText('全角/半角兼容')
 await expect(dialog.locator('.normalization-evidence')).toContainText('原文位置 [')
 await expect(dialog.locator('.gate-card')).toContainText('¥ 20')
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
 await dialog.screenshot({path:path.resolve('../docs/verification/trace-display-normalization-mobile-20261128.png')})
 const items=(await(await page.request.get(`/api/bets/tema/${row.id}/items`)).json()).data
 expect(items.map(i=>[i.label,i.amount])).toEqual([['01','10.00'],['01','10.00']])
 await dialog.getByRole('button',{name:'完成查看'}).click();await expect(page.locator(`[data-order-id="${row.id}"]`)).toContainText(raw)
 expect(errors).toEqual([])
})

test('partial recognition stays blocked and a returned interpretation only reloads the read-only editor',async({page})=>{
 test.skip(baseline,'Returned interpretation presentation and event contract')
 await login(page);const {row,dialog}=await record(page,'特码01 02各10');const writes=[]
 page.on('request',r=>{if(['PUT','DELETE'].includes(r.method())||r.method()==='POST'&&!r.url().endsWith('/trace')&&!r.url().includes('/diagnostics/'))writes.push(r.url())})
 await dialog.getByLabel('解析原文').fill('特码红波01各10');await dialog.getByRole('button',{name:'开始解析',exact:true}).click()
 await expect(dialog.locator('.gate-card.blocked')).toContainText('正式入单会阻断')
 await expect(dialog.locator('.gate-card')).toContainText('待复核金额')
 await expect(dialog.locator('.review-block')).toContainText('本组不计入金额')
 await expect(dialog.locator('.embedded-clause-summary strong')).toHaveText('本段共包 ¥1')
 await page.route('**/api/bets/quick/trace',async route=>{
  const response=await route.fetch(),body=await response.json()
  body.data.parseResult.interpretationSearchComplete=false
  body.data.parseResult.interpretations=[{interpretedText:'特码03各10',corrections:[{sourceSpan:{text:'<img src=x onerror=alert(1)>'},replacement:'03',reason:'隔离展示DTO'}],clauses:[{play:'TE_MA',betCount:1,totalAmount:10}],betCount:1,totalAmount:10}]
  await route.fulfill({json:body})
 },{times:1})
 await dialog.getByRole('button',{name:'重新解析',exact:true}).click()
 await expect(dialog.getByRole('heading',{name:'可核对的完整解释'})).toBeVisible()
 await expect(dialog.locator('.annotation-review')).toContainText('<img src=x onerror=alert(1)>')
 await expect(dialog.locator('.annotation-review img')).toHaveCount(0)
 const retrace=page.waitForResponse(r=>r.url().endsWith('/api/bets/quick/trace'))
 await dialog.getByRole('button',{name:'载入此解释重新试算'}).click();expect((await retrace).status()).toBe(200)
 await expect(dialog.getByLabel('解析原文')).toHaveValue('特码03各10')
 await expect(dialog.locator('.gate-card.passed')).toContainText('¥ 10')
 expect(writes).toEqual([])
 const items=(await(await page.request.get(`/api/bets/tema/${row.id}/items`)).json()).data
 expect(items.map(i=>[i.label,i.amount])).toEqual([['01','10.00'],['02','10.00']])
})
