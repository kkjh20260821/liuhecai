import {test,expect} from '@playwright/test'
const { adminEntryPaths } = require('./adminEntryPaths')
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminEntryPaths()
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/lottery',entry=ADMIN_ENTRY
async function data(response,status=200){expect(response.status(),await response.text()).toBe(status);return(await response.json()).data}
test('review correction, lost response, reasoned removal, explicit retry and undo preserve the final order truth',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message))
 expect((await page.request.get(base+'/issues/2026801/reviews?lotteryCode=MACAU')).status()).toBe(401)
 await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))
 const policy=await data(await page.request.get(base+'/settlement-policy?lotteryCode=MACAU'));await data(await page.request.put(base+'/settlement-policy?lotteryCode=MACAU',{data:{expectedRevision:policy.revision,modelVersion:policy.modelVersion,oddsMode:'GROSS'}}))
 await page.goto(entry);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(page.locator('.dfh-lottery-manual .admin-lottery')).toHaveAttribute('aria-busy','false')
 const row=page.locator('[data-issue="2026801"]');await row.getByRole('button',{name:'结算',exact:true}).click();const modal=page.getByRole('dialog',{name:/^整期结算/})
 await modal.getByRole('button',{name:'确认整期结算',exact:true}).click();await expect(modal.locator('.issue-operation')).toHaveAttribute('data-status','REVIEW_WAIT',{timeout:15000})
 await modal.getByRole('button',{name:'调整结算策略',exact:true}).click();await expect(modal.getByLabel('整期赔率口径')).toHaveValue('GROSS');await modal.getByRole('button',{name:'收起策略设置',exact:true}).click();await expect(modal.getByLabel('整期赔率口径')).toHaveCount(0)
 await modal.getByRole('button',{name:'查看并处理待复核单 →',exact:true}).click();const panel=modal.getByRole('region',{name:'结算待复核单'});await expect(panel.getByRole('heading',{name:'待复核单 · 2 单',exact:true})).toBeVisible();const operation=(await data(await page.request.get(base+'/operations?lotteryCode=MACAU')))[0]
 expect((await page.request.get(base+'/issues/2026801/reviews?lotteryCode=MACAU&page=0')).status()).toBe(422)
 await panel.locator('[data-review-order="settlement-lose"]').getByRole('button',{name:'修改原文并复核'}).click();await panel.getByLabel('待复核原文',{exact:true}).fill('特码08各10\n二全中01 02各5');await panel.getByRole('button',{name:'重新解析并核对'}).click();await expect(panel.getByText('解析结果：2 注，共 15.00 元',{exact:true})).toBeVisible()
 await expect(panel.getByRole('button',{name:'确认保存复核',exact:true})).toBeDisabled();await expect(panel.locator('.review-config')).toContainText('二全中');await page.setViewportSize({width:390,height:844});await panel.locator('.review-editor').scrollIntoViewIfNeeded();expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await page.screenshot({path:path.resolve('../docs/verification/local-settlement-review-editor-mobile-20261128.png')});await page.setViewportSize({width:1440,height:1000});await panel.getByLabel('我已核对注数、金额及当前配置，确认替换此单').check()
 let puts=0;await page.route('**/reviews/*?lotteryCode=MACAU',async route=>{if(route.request().method()!=='PUT')return route.continue();puts++;const result=await route.fetch();expect(result.status()).toBe(200);await route.abort('failed')},{times:1})
 await panel.getByRole('button',{name:'确认保存复核',exact:true}).click();await expect(panel.getByRole('button',{name:'重试同一复核请求'})).toBeVisible();await expect(modal.getByRole('button',{name:'继续结算',exact:true})).toBeDisabled()
 await panel.getByRole('button',{name:'重试同一复核请求'}).click();await expect(panel.getByRole('heading',{name:'待复核单 · 1 单',exact:true})).toBeVisible();expect(puts).toBe(1)
 const list=await data(await page.request.get(base+'/issues/2026801/reviews?lotteryCode=MACAU'));expect(list.rows[0].orderId).toBe('settlement-child-win');const blocked=list.rows[0]
 expect((await page.request.delete(base+'/issues/2026801/reviews/'+blocked.id+'?lotteryCode=MACAU',{data:{operationId:operation.id,reviewCheck:blocked.reviewCheck,requestId:crypto.randomUUID(),originalRawText:blocked.rawText,amount:blocked.amount,reason:''}})).status()).toBe(422)
 await panel.getByLabel('选择复核单 settlement-child-win',{exact:true}).check();await panel.getByRole('button',{name:'删除所选无效单（1）',exact:true}).click();await panel.getByLabel('复核删除原因',{exact:true}).fill('重复无效单，保留审计');await panel.getByRole('button',{name:'确认删除所选复核单',exact:true}).click();await expect(panel.getByRole('heading',{name:'待复核单 · 0 单',exact:true})).toBeVisible()
 const before=await data(await page.request.get(base+'/operations/'+operation.id+'?lotteryCode=MACAU'));expect(before.status).toBe('REVIEW_WAIT');expect(before.reviewCount).toBe(0)
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await panel.scrollIntoViewIfNeeded();await page.screenshot({path:path.resolve('../docs/verification/local-settlement-review-mobile-20261128.png')})
 await modal.getByRole('button',{name:'继续结算',exact:true}).click();await expect(modal.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});await expect(modal.locator('.operation-panel')).not.toHaveClass(/is-review/)
 const done=await data(await page.request.get(base+'/operations/'+operation.id+'?lotteryCode=MACAU'));expect(done.total).toBe(3);expect(done.id).toBe(operation.id);expect(done).not.toHaveProperty('reviewAudit');expect(done).not.toHaveProperty('reviewReceipts')
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
 const search=()=>page.request.post('/api/admin/order-statistics/trace/search',{data:{ownerUserId:'demo-account',salespersonId:'manager',rawText:'特码08'}});const orders=await data(await search());expect(orders).toHaveLength(2);expect(orders.every(o=>o.status==='SETTLED')).toBe(true);expect(orders.map(o=>o.amount).sort()).toEqual(['10.00','5.00'])
 await modal.getByRole('button',{name:'知道了',exact:true}).click();await row.getByRole('button',{name:'撤销结算',exact:true}).click();const undo=page.getByRole('dialog',{name:/^撤销整期结算/});await undo.getByRole('button',{name:'确认撤销结算',exact:true}).click();await expect(undo.locator('.issue-operation')).toHaveAttribute('data-status','COMPLETED',{timeout:15000})
 const restored=await data(await search());expect(restored).toHaveLength(2);expect(restored.every(o=>o.status==='RECORDED')).toBe(true);expect(restored.find(o=>o.orderId==='settlement-lose').rawText).toBe('特码08各10\n二全中01 02各5');expect(errors).toEqual([])
})
