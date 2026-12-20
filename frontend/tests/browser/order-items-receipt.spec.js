import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
async function data(response){expect(response.status(),await response.text()).toBe(200);return(await response.json()).data}
async function business(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}));await page.goto('/sales');await expect(page.locator('.issue-view b').first()).toHaveText('2026801')
}
async function settle(page){
 await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));const policy=await data(await page.request.get('/api/admin/lottery/settlement-policy?lotteryCode=MACAU'))
 if(!policy.configured)await data(await page.request.put('/api/admin/lottery/settlement-policy?lotteryCode=MACAU',{data:{expectedRevision:policy.revision,modelVersion:policy.modelVersion,oddsMode:'GROSS'}}))
 const job=await data(await page.request.post('/api/admin/lottery/issues/2026801/settle-task?lotteryCode=MACAU',{data:{}}));await expect.poll(async()=>data(await page.request.get(`/api/admin/lottery/operations/${job.id}?lotteryCode=MACAU`)).then(row=>row.status)).toBe('COMPLETED')
}
const modal=page=>page.getByRole('dialog',{name:'投注子项',exact:true})
async function open(page,person,id){await page.getByRole('button',{name:`进入${person}的快捷解析`,exact:true}).click();await page.locator(`[data-order-id="${id}"]`).getByRole('button',{name:'查看投注子项',exact:true}).click();await expect(modal(page).locator('tbody tr[data-item-id]')).toHaveCount(1)}
test('saved settlement highlights the actual winning item and displays the settled odds',async({page})=>{
 await business(page);await settle(page);await page.reload();await open(page,'结算业务员','settlement-win')
 const items=await data(await page.request.get('/api/bets/tema/settlement-win/items'));expect(items[0].resultStatus).toBe('WON');expect(items[0].winAmount).toBe('470.00')
 const row=modal(page).locator('tbody tr[data-item-id]').first();await expect(row).toHaveClass(/bet-item-won/);await expect(row).toHaveAttribute('title','已中奖');await expect(row.locator('td').nth(2)).toHaveText(String(Number(items[0].settlementOdds??items[0].odds)));await expect(row.locator('td').nth(3)).toHaveText('10')
 await modal(page).screenshot({path:path.resolve('../docs/verification/local-order-items-settled-20261128.png')});await modal(page).getByRole('button',{name:'关闭',exact:true}).click();await open(page,'结算业务员','settlement-lose');await expect(modal(page).locator('.bet-item-won')).toHaveCount(0)
})
test('zero-payout local WON remains highlighted and undo returns to pending historical snapshot',async({page})=>{
 await business(page);await settle(page);await page.reload();await open(page,'零派奖验证','settlement-zero-payout')
 const items=await data(await page.request.get('/api/bets/tema/settlement-zero-payout/items'));expect(items[0]).toMatchObject({resultStatus:'WON',winAmount:'0.00',settlementAmount:'-0.01'})
 await expect(modal(page).locator('.bet-item-won')).toHaveCount(1);await expect(modal(page).locator('tbody tr').first()).toHaveAttribute('title','已中奖');await modal(page).getByRole('button',{name:'关闭',exact:true}).click()
 const undo=await data(await page.request.post('/api/admin/lottery/issues/2026801/undo-task?lotteryCode=MACAU',{data:{}}));await expect.poll(async()=>data(await page.request.get(`/api/admin/lottery/operations/${undo.id}?lotteryCode=MACAU`)).then(row=>row.status)).toBe('COMPLETED')
 await page.reload();await open(page,'零派奖验证','settlement-zero-payout');await expect(modal(page).locator('.bet-item-won')).toHaveCount(0)
 const pending=await data(await page.request.get('/api/bets/tema/settlement-zero-payout/items'));expect(pending[0].orderStatus).toBe('PENDING');expect(pending[0].winAmount).toBeNull()
 await fs.writeFile(path.resolve('../docs/verification/order-items-settlement-readback-20261128.json'),JSON.stringify({kind:'Actual isolated local reference settlement and undo,not sourcefinancial evidence',winningPayout:'470.00',zeroPayoutWON:'0.00',zeroPlayerNet:'-0.01',zeroHighlightedFromSavedResult:true,undoRemovesHighlight:true},null,2)+'\n')
})
