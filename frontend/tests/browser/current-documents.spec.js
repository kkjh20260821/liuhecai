import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/order-statistics/current-documents',entry=ADMIN_ENTRY
async function data(response,status=200){expect(response.status(),await response.text()).toBe(status);return(await response.json()).data}
async function login(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(entry)}
async function ready(page){await expect(page.locator('.document-summary')).toBeVisible({timeout:15000});await expect(page.locator('.document-progress')).toHaveCount(0);await expect(page.locator('.document-card').first()).toBeVisible()}
test('current original quality starts a real background run and exposes dedup, reason and source filters',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));expect((await page.request.get(base+'/latest?lotteryCode=ALL')).status()).toBe(401);await login(page);await page.getByRole('button',{name:'订单统计',exact:true}).click();await expect(page.getByRole('heading',{name:'当期解析质量',exact:true})).toBeVisible();await ready(page)
 const summary=page.locator('.document-summary');await expect(summary.getByRole('button',{name:'正常单 2',exact:true})).toBeVisible();await expect(summary.getByRole('button',{name:'黄色待复核 1',exact:true})).toBeVisible();await expect(summary.getByRole('button',{name:'去重后原文 5',exact:true})).toBeVisible();await expect(summary.getByRole('button',{name:'重复已剔除 2',exact:true})).toBeVisible();await expect(page.locator('.document-note')).toContainText('去重前来源单 7 份')
 await summary.getByRole('button',{name:'重复已剔除 2',exact:true}).click();await expect(page.locator('.document-card')).toHaveCount(1);await page.getByRole('button',{name:'3 份来源',exact:true}).click();const sources=page.getByRole('region',{name:'原文来源明细'});await expect(sources).toContainText('settlement-child@example.test');await expect(sources).toContainText('doc-normal / doc-split');await sources.getByRole('button',{name:'收起来源'}).click()
 await summary.getByRole('button',{name:'黄色待复核 1',exact:true}).click();await expect(page.locator('.document-card')).toHaveCount(1);await expect(page.locator('.document-card pre')).toHaveText('特码07各10 合计20');await page.getByLabel('原因',{exact:true}).selectOption('DECLARED_TOTAL_MISMATCH');await page.locator('.document-detail-filters').getByRole('button',{name:'筛选',exact:true}).click();await expect(page.locator('.document-card')).toHaveCount(1)
 const latest=await data(await page.request.get(base+'/latest?lotteryCode=ALL'));expect(latest.status).toBe('COMPLETED');expect(latest.result.uniqueDocuments).toBe(5);expect(latest).not.toHaveProperty('contexts');expect(latest).not.toHaveProperty('documents');expect(latest).not.toHaveProperty('requestKeys')
 const order=await data(await page.request.get('/api/admin/order-statistics/trace/doc-review?ownerUserId=demo-account&salespersonId=manager'));expect(order.order.amount).toBe('10.00');expect(order.order.rawText).toBe('特码07各10 合计20');expect(order.order.status).toBe('RECORDED')
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await page.screenshot({path:path.resolve('../docs/verification/local-current-documents-mobile-20261128.png')});expect(errors).toEqual([])
})
test('lost update response reads same completed job and next explicit run reuses verified parser cache',async({page})=>{
 await login(page);await page.getByRole('button',{name:'订单统计',exact:true}).click();await ready(page);let submits=0
 await page.route('**/current-documents/runs?lotteryCode=ALL',async route=>{submits++;const response=await route.fetch();expect(response.status()).toBe(200);await route.abort('failed')},{times:1})
 await page.getByRole('button',{name:'↻ 更新统计',exact:true}).click();await expect(page.locator('.current-documents').getByRole('alert')).toBeVisible();await expect(page.getByRole('button',{name:'↻ 更新统计',exact:true})).toBeDisabled();await page.getByRole('button',{name:'重新读取任务',exact:true}).click();await ready(page);expect(submits).toBe(1);const latest=await data(await page.request.get(base+'/latest?lotteryCode=ALL'));expect(latest.progress.cacheHits).toBeGreaterThan(0);expect(latest.progress.parsedContexts).toBe(0)
 await page.getByLabel('统计范围',{exact:true}).selectOption('HONGKONG');await ready(page);const hk=await data(await page.request.get(base+'/latest?lotteryCode=HONG_KONG'));expect(hk.result.sourceDocuments).toBe(1);expect(hk.result.uniqueDocuments).toBe(1);expect(hk.result.quality.normal).toBe(1);await expect(page.locator('.document-controls b')).toContainText('香港 2026802期')
})
test('history remains reachable and permission/parameter tampering cannot disclose private originals',async({page})=>{
 await login(page);await page.getByRole('button',{name:'订单统计',exact:true}).click();await ready(page);await page.getByRole('button',{name:'历史录入统计与来源查询 →',exact:true}).click();await expect(page.getByRole('heading',{name:'最近三期',exact:true})).toBeVisible();await page.getByRole('button',{name:'返回当期解析质量 →',exact:true}).click();await ready(page)
 const latest=await data(await page.request.get(base+'/latest?lotteryCode=ALL'));expect((await page.request.post(base+'/runs?lotteryCode=ALL',{data:{rawText:'forged'}})).status()).toBe(422);expect((await page.request.get(base+'/runs/'+latest.id+'/documents?filter=ALL&page=0')).status()).toBe(422)
 const context=await page.context().browser().newContext({baseURL:'http://127.0.0.1:5174'});try{await context.addCookies([{name:'dfh_admin',value:'child-scope',domain:'127.0.0.1',path:'/'}]);expect((await context.request.get(base+'/runs/'+latest.id)).status()).toBe(404);const job=await data(await context.request.post(base+'/runs?lotteryCode=MACAU',{data:{}}));await expect.poll(async()=>data(await context.request.get(base+'/runs/'+job.id)).then(j=>j.status)).toBe('COMPLETED');const child=await data(await context.request.get(base+'/runs/'+job.id));expect(child.result.sourceDocuments).toBe(1);expect(child.result.periods.every(p=>p.ownerId==='settlement-child')).toBe(true)}finally{await context.close()}
})

test('late original details from the prior market cannot replace the current market',async({page})=>{
 await login(page);await page.getByRole('button',{name:'订单统计',exact:true}).click();await ready(page)
 let release,started;const gate=new Promise(resolve=>{release=resolve}),seen=new Promise(resolve=>{started=resolve})
 await page.route('**/current-documents/runs/*/documents?*',async route=>{const response=await route.fetch();started();await gate;await route.fulfill({response})},{times:1})
 await page.locator('.document-summary').getByRole('button',{name:'黄色待复核 1',exact:true}).click();await seen
 await page.getByLabel('统计范围',{exact:true}).selectOption('HONGKONG');release();await ready(page)
 await expect(page.locator('.document-card')).toHaveCount(1);await expect(page.locator('.document-card pre')).toHaveText('特码08各10');await expect(page.locator('.document-controls b')).toContainText('香港 2026802期')
})
