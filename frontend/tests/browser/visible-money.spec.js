import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
const baseline=process.env.DFH_VISIBLE_MONEY_BASELINE==='true'
async function data(response){expect(response.ok(),await response.text()).toBe(true);return(await response.json()).data}
async function login(page,person='finance-person'){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
 await page.goto('/sales');await expect(page.locator('.issue-view b').first()).toHaveText('2026801')
 await page.getByRole('button',{name:`进入${person==='zero-person'?'零派奖验证':'结算业务员'}的快捷解析`,exact:true}).click()
 await expect(page.locator('.order-list tbody tr')).toHaveCount(person==='zero-person'?1:2)
 await expect(page.getByRole('switch',{name:'自动刷新单据'})).not.toBeChecked()
}
async function operation(page,action){
 await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))
 const policy=await data(await page.request.get('/api/admin/lottery/settlement-policy?lotteryCode=MACAU'))
 if(!policy.configured)await data(await page.request.put('/api/admin/lottery/settlement-policy?lotteryCode=MACAU',{data:{expectedRevision:policy.revision,modelVersion:policy.modelVersion,oddsMode:'GROSS'}}))
 const task=await data(await page.request.post(`/api/admin/lottery/issues/2026801/${action}-task?lotteryCode=MACAU`,{data:{}}))
 await expect.poll(async()=>(await data(await page.request.get(`/api/admin/lottery/operations/${task.id}?lotteryCode=MACAU`))).status).toBe('COMPLETED')
}
async function hint(page){await page.evaluate(()=>window.dispatchEvent(new Event('dafuhao:wechat-business-changed')))}
const row=(page,id)=>page.locator(`[data-order-id="${id}"]`)
test('auto-off real settle and undo update visible money while preserving original text and selected rows',async({page})=>{
 await login(page);const target=row(page,'settlement-win'),original=await target.locator('.source-cell').textContent()
 await target.getByRole('checkbox').check();await operation(page,'settle');await hint(page)
 if(baseline){await page.waitForTimeout(600);await expect(target).toContainText('待结算')}
 else{await expect(target.locator('td.order-money').last()).toHaveText('470');await expect(page.locator('.stat-strip')).toContainText('450.80')}
 const observed={kind:'Actual local reference SETTLE via worker,auto-off page and real read API;no source financial proof',winningCell:await target.locator('td.order-money').last().textContent(),selected:await target.getByRole('checkbox').isChecked(),originalUnchanged:await target.locator('.source-cell').textContent()===original,summary:await page.locator('.stat-strip').textContent()}
 await fs.writeFile(`../docs/verification/visible-money-${baseline?'before':'after'}-20261128.json`,JSON.stringify(observed,null,2)+'\n')
 if(baseline)return
 expect(observed.selected).toBe(true);expect(observed.originalUnchanged).toBe(true)
 const exportAttempt=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/account/order-exports'&&response.request().method()==='POST')
 await page.getByRole('button',{name:'导出表格',exact:true}).click();expect((await exportAttempt).status()).toBe(409)
 await expect(page.locator('.order-error')).toContainText(/变化|刷新/)
 await operation(page,'undo');await hint(page);await expect(target.locator('td.order-money').last()).toHaveText('待结算');await expect(page.locator('.stat-strip')).toContainText('—');await expect(target.getByRole('checkbox')).toBeChecked()
})
test('zero payout WON is a known zero and undo restores unknown values',async({page})=>{
 test.skip(baseline,'Current financial patch')
 await login(page,'zero-person');await operation(page,'settle');await hint(page)
 await expect(row(page,'settlement-zero-payout').locator('td.order-money').last()).toHaveText('0');await expect(page.locator('.stat-strip')).toContainText('-0.01')
 await operation(page,'undo');await hint(page);await expect(row(page,'settlement-zero-payout')).toContainText('待结算')
})
