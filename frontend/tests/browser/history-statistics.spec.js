import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
async function data(response){expect(response.status()).toBe(200);return(await response.json()).data}
async function setup(page){
 await page.goto('/bet-details')
 await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.getByLabel('统计期号')).toBeEnabled()
 const periods=await data(await page.request.get('/api/bets/tema/periods?lotteryCode=MACAU'))
 return periods.items.find(p=>p.betCount===3).issueNumber
}
test('past settled totals, order detail and CSV/PNG exports stay in the selected issue after rollover',async({page})=>{
 const issue=await setup(page);const panel=page.locator('.statistics-orders')
 await expect(panel.locator('tbody tr')).toHaveCount(0)
 expect((await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber='+issue)).status()).toBe(409)
 await page.getByLabel('统计期号').selectOption(issue)
 await expect(panel.locator('tbody tr')).toHaveCount(3)
 const summary=await data(await page.request.get(`/api/bets/tema?lotteryCode=MACAU&issueNumber=${issue}&periodScope=HISTORY`))
 expect(summary.summary).toMatchObject({amount:'30.00',rebate:'1.20',win:'470.00',settlement:'441.20'})
 expect(summary.items.some(o=>o.id==='foreign-history-order')).toBe(false)
 await expect(panel.locator('.stat-strip')).toContainText('441.20')
 await expect(panel.locator('thead')).toContainText('结算状态');await expect(panel.locator('thead')).toContainText('结算金额')
 await expect(panel.getByRole('button',{name:'删除整条订单'})).toHaveCount(0)
 await panel.getByRole('button',{name:'查看投注子项'}).first().click()
 const modal=page.getByRole('dialog',{name:'投注子项'});await expect(modal.locator('tbody tr')).toHaveCount(1)
 await expect(modal.getByRole('button',{name:'结算试算'})).toHaveCount(0)
 await modal.getByRole('button',{name:'关闭订单操作'}).click()
 const csvEvent=page.waitForEvent('download');await page.getByRole('button',{name:'导出表格',exact:true}).click();const csv=await csvEvent
 const text=await fs.readFile(await csv.path(),'utf8');expect(text).toContain(issue);expect(text).toContain('441.20');expect(text).not.toContain('foreign-history-order')
 await expect(panel.getByRole('status')).toContainText('已生成')
 const pngEvent=page.waitForEvent('download');await page.getByRole('button',{name:'导出图片',exact:true}).click();expect((await pngEvent).suggestedFilename()).toMatch(/\.png$/)
 await expect(panel.getByRole('status')).toContainText('已生成')
 expect((await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'))).current).toBe('2026999')
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
 await page.screenshot({path:'../docs/verification/history-statistics-mobile.png',fullPage:true})
 await page.getByLabel('统计期号').selectOption('');await expect(panel.locator('tbody tr')).toHaveCount(0)
})
test('late reads and market changes never mix past-issue statistics with the active market',async({page})=>{
 const issue=await setup(page)
 let release;const pending=new Promise(resolve=>{release=resolve});let started
 const arrived=new Promise(resolve=>{started=resolve})
 await page.route('**/api/bets/tema?**',async route=>{
  if(new URL(route.request().url()).searchParams.get('periodScope')!=='HISTORY')return route.continue()
  const response=await route.fetch();started();await pending;await route.fulfill({response}).catch(()=>{})
 })
 await page.getByLabel('统计期号').selectOption(issue);await arrived
 await page.locator('.issue-strip .lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();release()
 await expect(page.getByLabel('统计期号')).toHaveValue('')
 await expect(page.locator('.statistics-orders .table-heading')).toContainText('香港')
 await expect(page.locator('.statistics-orders tbody tr')).toHaveCount(0)
 const invalid=await page.request.get('/api/bets/tema?lotteryCode=HONGKONG&issueNumber=1999999&periodScope=HISTORY');expect(invalid.status()).toBe(404)
})
