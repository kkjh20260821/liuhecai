import { test, expect } from '@playwright/test'
import path from 'node:path'

test.beforeEach(async ({page})=>{
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:true,autoRegion:true})))
})
async function login(page, route='/bet-details') {
 await page.goto(route);await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page).toHaveURL(route);await expect(page.locator('.order-list')).toBeVisible();await expect(page.locator('.shared-sales-sidebar')).toBeVisible()
}
const money={amount:'1234.50',rebate:'12.34',win:null,settlement:null}
const summary={amount:'9999.00',rebate:'12.34',win:null,settlement:null}
function report(date){return {date,summary,rows:[{salespersonId:'a',salesperson:'甲',...money},{salespersonId:'b',salesperson:'乙',amount:'90',rebate:0,win:0,settlement:'-90'},{salespersonId:'c',salesperson:'丙',amount:null,rebate:null,win:null,settlement:null}]}}
test('statistics shell and report preserve API totals, sort nullable money and recover from refresh failure',async({page})=>{
 let fail=false,dates=[]
 await page.route('**/api/bets/tema/salesperson-report?*',async route=>{const date=new URL(route.request().url()).searchParams.get('date');dates.push(date);await route.fulfill({status:fail?503:200,json:fail?{code:503,message:'统计服务暂不可用'}:{code:0,data:report(date)}})})
 await login(page);await page.getByRole('button',{name:'业务员统计'}).click();const modal=page.getByRole('dialog',{name:'业务员业绩统计'});await expect(modal.locator('tbody [data-salesperson-id]')).toHaveCount(3);await expect(modal.locator('tfoot')).toContainText('9,999.00');await expect(modal.locator('tbody').first()).toContainText('1,234.50');await expect(modal.locator('[data-salesperson-id="c"]')).toContainText('—')
 await modal.getByRole('button',{name:/投注金额/}).click();await expect(modal.locator('tbody [data-salesperson-id]').first()).toHaveAttribute('data-salesperson-id','a');await modal.getByRole('button',{name:/投注金额/}).click();await expect(modal.locator('tbody [data-salesperson-id]').first()).toHaveAttribute('data-salesperson-id','b');await expect(modal.locator('tbody [data-salesperson-id]').last()).toHaveAttribute('data-salesperson-id','c')
 fail=true;await modal.getByRole('button',{name:'刷新数据'}).click();await expect(modal.getByRole('alert')).toContainText('暂不可用');await expect(modal.locator('tfoot')).toContainText('9,999.00');fail=false;await modal.getByRole('button',{name:'刷新数据'}).click();await expect(modal.locator('tbody [data-salesperson-id]')).toHaveCount(3);expect(new Set(dates).size).toBe(1)
 await page.screenshot({path:path.resolve('../docs/verification/local-order-performance-desktop.png')});await page.keyboard.press('Escape');await expect(modal).toBeHidden();await expect(page.getByRole('button',{name:'业务员统计'})).toBeFocused();await page.screenshot({path:path.resolve('../docs/verification/local-statistics-desktop.png')})
})
test('report fixes its Shanghai date, closes on account change and ignores a late response',async({page})=>{
 await page.clock.setFixedTime(new Date('2026-11-25T15:59:58Z'));let release,dates=[]
 await page.route('**/api/bets/tema/salesperson-report?*',async route=>{const date=new URL(route.request().url()).searchParams.get('date');dates.push(date);if(dates.length===2)await new Promise(resolve=>release=resolve);try{await route.fulfill({json:{code:0,data:report(date)}})}catch{}})
 await login(page);await page.getByRole('button',{name:'业务员统计'}).click();const modal=page.getByRole('dialog',{name:'业务员业绩统计'});await expect(modal.locator('tbody [data-salesperson-id]')).toHaveCount(3);await page.clock.setFixedTime(new Date('2026-11-26T01:00:00Z'));await modal.getByRole('button',{name:'刷新数据'}).click();await expect.poll(()=>dates.length).toBe(2);expect(dates).toEqual(['2026-11-25','2026-11-25']);await page.evaluate(async()=>{const {identity}=await import('/src/state/account.js');identity.account={...identity.account,id:'other-owner'}});await expect(modal).toBeHidden();release();await expect(page.locator('.sales-performance-dialog')).toHaveCount(0)
})
test('report read timeout is recoverable and mobile table scroll stays inside the dialog',async({page})=>{
 let hold=true;await page.route('**/api/bets/tema/salesperson-report?*',async route=>{if(hold)return;const date=new URL(route.request().url()).searchParams.get('date');await route.fulfill({json:{code:0,data:report(date)}})})
 await login(page);await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'业务员统计'}).click();const modal=page.getByRole('dialog',{name:'业务员业绩统计'});await expect(modal.getByRole('alert')).toContainText('读取超时',{timeout:20000});hold=false;await modal.getByRole('button',{name:'刷新数据'}).click();await expect(modal.locator('tbody [data-salesperson-id]')).toHaveCount(3);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);expect(await modal.locator('.sales-performance-table-wrap').evaluate(el=>el.scrollWidth>el.clientWidth)).toBe(true);await page.screenshot({path:path.resolve('../docs/verification/local-order-performance-mobile.png')});await page.keyboard.press('Escape');await page.screenshot({path:path.resolve('../docs/verification/local-statistics-mobile.png')})
})
const fixtures=[
 {id:'fixture-pending',status:'RECORDED',displayStatus:'PENDING',amount:'1234.50',rebate:'12.30',win:null,rawText:'pending order'},
 {id:'fixture-error',status:'ERROR',amount:null,rebate:null,win:null,rawText:'bad order',errorMessage:'测试解析错误'},
 {id:'fixture-won',status:'SETTLED',amount:'500',rebate:'0',win:'800',rawText:'won order'},
 {id:'fixture-lost',status:'SETTLED',amount:'500',rebate:'0',win:'0',rawText:'lost order'}
].map(x=>({...x,lotteryCode:'MACAU',issueNumber:'2026328',salespersonId:'manager',salespersonName:'管理员',salesperson:'管理员',totalAmount:x.amount,createdAt:'2026-11-25T00:12:34Z'}))
async function fixtureList(page){await page.route('**/api/bets/tema?*',route=>route.fulfill({json:{code:0,data:{items:fixtures,total:54,visibleTotal:54,summary,page:1,hasMore:false,viewRevision:'fixture-only'}}}))}
test('workbench applies each page dispute metadata and keeps confirmed rows through a failed quiet refresh',async({page})=>{
 let malformed=false,refreshReads=0,visited=[]
 await page.route('**/api/bets/tema?*',async route=>{
  const requested=Number(new URL(route.request().url()).searchParams.get('page'));visited.push(requested)
  if(malformed)refreshReads++
  const items=requested===1?[fixtures[1],fixtures[0]]:[{...fixtures[1],id:'fixture-disputed-zero',rawText:'zero recognized order'}]
  await route.fulfill({json:{code:0,data:{items,total:3,visibleTotal:3,summary,page:requested,hasMore:requested===1,viewRevision:'dispute-read-fixture',
   disputedRowIds:requested===1?['fixture-error']:['fixture-disputed-zero'],
   disputedRecognizedAmounts:malformed?[]:requested===1?{'fixture-error':'30.00'}:{'fixture-disputed-zero':0},
   disputedRecognizedRebates:requested===1?{'fixture-error':'0.30'}:{'fixture-disputed-zero':null}}}})
 })
 await login(page,'/sales');const list=page.locator('.order-list'),first=list.locator('[data-order-id="fixture-error"]')
 await expect(first).toHaveClass(/parse-disputed-row/);await expect(first).not.toHaveClass(/parse-error-row/)
 await expect(first.getByRole('img',{name:'争议单'})).toBeVisible();await expect(first.locator('.order-index')).toHaveText('3')
 await page.mouse.move(0,0);await expect(first.locator('td').first()).toHaveCSS('background-color','rgb(255, 242, 198)')
 await expect(first.locator('.parse-error-message')).toHaveCount(0);await expect(first.locator('.order-money').nth(0)).toHaveText('30');await expect(first.locator('.order-money').nth(1)).toHaveText('0.3')
 await expect(list.locator('.stat-strip')).toContainText('9999.00')
 await list.getByRole('button',{name:'加载更多',exact:true}).click();const zero=list.locator('[data-order-id="fixture-disputed-zero"]')
 await expect(zero).toHaveClass(/parse-disputed-row/);await expect(zero.locator('.order-money').first()).toHaveText('0');await expect(zero.locator('.order-money').nth(1)).toHaveText('—')
 await expect(first.locator('.order-money').first()).toHaveText('30');expect(visited).toContain(2)
 malformed=true;await page.locator('.intake-auto-refresh input').focus();await expect.poll(()=>refreshReads,{timeout:15000}).toBeGreaterThan(0)
 await expect(list.getByRole('alert')).toContainText('争议单显示数据不完整');await expect(list.locator('tbody tr')).toHaveCount(3);await expect(first.locator('.order-money').first()).toHaveText('30')
 malformed=false;await expect(list.getByRole('alert')).toHaveCount(0,{timeout:15000});await expect(list.locator('tbody tr')).toHaveCount(3)
 await page.setViewportSize({width:390,height:844});await first.scrollIntoViewIfNeeded();expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
 await page.screenshot({path:path.resolve('../docs/verification/local-workbench-disputed-mobile-20261128.png')})
})

test('statistics retains ledger amounts when the response also includes workbench dispute metadata',async({page})=>{
 await page.route('**/api/bets/tema?*',route=>route.fulfill({json:{code:0,data:{items:[fixtures[0]],total:1,visibleTotal:1,summary,page:1,hasMore:false,viewRevision:'ledger-fixture',
  disputedRowIds:['fixture-pending'],disputedRecognizedAmounts:{'fixture-pending':'30.00'},disputedRecognizedRebates:{'fixture-pending':'0.30'}}}}))
 await login(page);const row=page.locator('[data-order-id="fixture-pending"]');await expect(row).not.toHaveClass(/parse-disputed-row/);await expect(row.locator('.order-money').first()).toHaveText('1,234.5');await expect(row.getByRole('img',{name:'争议单'})).toHaveCount(0)
})

test('sales rows use source column order and pending/error/won formats, with independent actions',async({page})=>{
 await fixtureList(page);await login(page,'/sales');const list=page.locator('.order-list');await expect(list.locator('thead th')).toHaveText(['','序号','期号','业务员','时间','原文','解析','金额','退水','中奖','操作']);await expect(list.locator('tr[data-order-id="fixture-pending"]')).toContainText('1234.5');await expect(list.locator('tr[data-order-id="fixture-pending"]')).toContainText('待结算');await expect(list.locator('tr[data-order-id="fixture-pending"] .order-index')).toHaveText('54');await expect(list.locator('tr[data-order-id="fixture-error"] .order-index')).toHaveText('错误');await expect(list.locator('tr[data-order-id="fixture-error"]')).toContainText('测试解析错误');await expect(list.getByRole('button',{name:'查看解析过程',exact:true})).toHaveCount(4);await expect(list.getByRole('button',{name:'修改原文',exact:true})).toHaveCount(4);await list.locator('[data-order-id="fixture-won"]').getByRole('button',{name:'修改原文',exact:true}).click();const modal=page.getByRole('dialog',{name:'新解析器重解析'});await expect(modal.getByLabel('订单原文')).toHaveValue('won order');await expect(modal.getByRole('button',{name:'开始解析'})).toHaveCount(0);await page.keyboard.press('Escape')
})
test('statistics rows omit process/status/settlement and show only positive settled wins',async({page})=>{
 await fixtureList(page);await login(page);const list=page.locator('.order-list');await expect(list.locator('thead th')).toHaveText(['','#','期号','业务员','处理时间','原文','金额','退水','中奖','操作']);await expect(list.locator('[data-order-id="fixture-pending"]')).toContainText('1,234.5');await expect(list.locator('[data-order-id="fixture-pending"] td').nth(8)).toHaveText('—');await expect(list.locator('[data-order-id="fixture-lost"] td').nth(8)).toHaveText('—');await expect(list.locator('[data-order-id="fixture-won"] td').nth(8)).toHaveText('800');await expect(list.locator('[data-order-id="fixture-error"] .order-index')).toHaveText('53');await expect(list.locator('[data-order-id="fixture-pending"] .order-time')).toHaveText('08:12:34');await expect(list.getByRole('button',{name:'查看解析过程',exact:true})).toHaveCount(0);await expect(list.getByRole('button',{name:'修改原文',exact:true})).toHaveCount(0);await expect(list.getByRole('button',{name:'在此订单下方插入',exact:true})).toHaveCount(0)
})
test('54 actual orders retain sequence and selection across pagination and five-second refresh',async({page})=>{
 await login(page);const issue=(await(await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.current
 const people=(await(await page.request.get('/api/salespersons')).json()).data;const person=people.find(p=>p.id!=='manager');expect(person).toBeTruthy()
 for(let i=0;i<54;i++){const r=await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:person.id,lotteryCode:'MACAU',issueNumber:issue,items:[{number:1,amount:'1.25'}]}});expect(r.status()).toBe(201)}
 await page.getByLabel('业务员范围',{exact:true}).selectOption(person.id);await page.getByRole('button',{name:'应用筛选'}).click();const list=page.locator('.order-list');await expect(list.locator('tbody tr')).toHaveCount(50);await expect(list.locator('tbody .order-index').first()).toHaveText('54');await list.getByRole('button',{name:'加载更多（50 条）'}).click();await expect(list.locator('tbody tr')).toHaveCount(54);await expect(list.locator('tbody .order-index').last()).toHaveText('1');await list.locator('tbody input[type=checkbox]').first().check();await page.getByRole('button',{name:'业务员统计'}).focus();await page.waitForTimeout(5500);await expect(list.locator('tbody tr')).toHaveCount(54);await expect(list.locator('tbody input[type=checkbox]').first()).toBeChecked()
 await page.getByRole('button',{name:'业务员统计'}).click();const modal=page.getByRole('dialog',{name:'业务员业绩统计'});await expect(modal.locator('[data-salesperson-id="'+person.id+'"]')).toContainText('67.50');await expect(modal.locator('[data-salesperson-id="'+person.id+'"]')).toContainText('—');await page.keyboard.press('Escape')
 await page.getByLabel('搜索原文',{exact:true}).fill('this string does not exist');await page.getByRole('button',{name:'查找',exact:true}).click();await expect(list.locator('tbody tr')).toHaveCount(0);await expect(list.locator('.statistics-empty')).toContainText('当前没有匹配的单据')
})
test('statistics pauses polling while selected, retains rows on failure and resumes after deselection',async({page})=>{
 let reads=0,fail=false
 await page.route('**/api/bets/tema?*',route=>{reads++;return route.fulfill({status:fail?503:200,json:fail?{message:'列表服务暂不可用'}:{code:0,data:{items:fixtures,total:4,summary,page:1,hasMore:false,viewRevision:'stable'}}})})
 await login(page);const list=page.locator('.order-list');await expect(list.locator('tbody tr')).toHaveCount(4);await list.locator('tbody input[type=checkbox]').first().check();const before=reads;await page.getByRole('button',{name:'业务员统计'}).focus();await page.waitForTimeout(5200);expect(reads).toBe(before);await list.locator('tbody input[type=checkbox]').first().uncheck();fail=true;await page.getByRole('button',{name:'业务员统计'}).focus();await expect(list.getByRole('alert')).toContainText('列表服务暂不可用',{timeout:7000});await expect(list.locator('tbody tr')).toHaveCount(4);fail=false;await expect(list.getByRole('alert')).toHaveCount(0,{timeout:7000});await expect(list.locator('tbody tr')).toHaveCount(4)
})
test('specific no-rebate person hides only rebate column and source view-limit metadata is explicit',async({page})=>{
 await page.route('**/api/salespersons',async route=>{const response=await route.fetch(),body=await response.json();body.data=body.data.map(p=>({...p,rebateEnabled:p.id==='1'?false:p.rebateEnabled}));await route.fulfill({response,json:body})})
 await page.route('**/api/bets/tema?*',route=>route.fulfill({json:{code:0,data:{items:fixtures,total:54,visibleTotal:4,viewLimited:true,viewLimit:4,summary,page:1,hasMore:false,viewRevision:'fixture-limit'}}}))
 await login(page);await page.getByLabel('业务员范围',{exact:true}).selectOption('1');await page.getByRole('button',{name:'应用筛选',exact:true}).click();const list=page.locator('.order-list');await expect(list.locator('thead th')).toHaveText(['','#','期号','业务员','处理时间','原文','金额','中奖','操作']);await expect(list.locator('.stat-strip>div')).toHaveCount(3);await expect(list.locator('.order-view-limit')).toContainText('汇总包含全部记录');await expect(list.getByRole('button',{name:'已达可查看范围'})).toBeDisabled();await page.getByLabel('业务员范围',{exact:true}).selectOption('');await page.getByRole('button',{name:'应用筛选',exact:true}).click();await expect(list.locator('thead th')).toHaveCount(10)
})

test('wide statistics toolbar keeps the source search group and aligned filters', async ({page})=>{
 await login(page)
 await page.setViewportSize({width:1580,height:900})
 const geometry=await page.evaluate(()=>{
  const box=selector=>{const r=document.querySelector(selector).getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height,right:r.right,bottom:r.bottom}}
  return {headingAction:box('.statistics-heading-actions .button'),cards:box('.statistics-orders .stat-strip>div:first-child'),filter:box('.statistics-orders .order-search'),keyword:box('.statistics-orders .order-search-keyword'),scopeLabel:box('.statistics-orders .order-search>label'),scope:box('.statistics-orders .order-search select'),apply:box('.statistics-orders .apply-scope'),delete:box('.statistics-orders .order-delete-button')}
 })
 expect(geometry.headingAction.height).toBeLessThanOrEqual(38)
 expect(geometry.keyword.width).toBeGreaterThan(550)
 expect(geometry.scopeLabel.x-geometry.keyword.right).toBeGreaterThanOrEqual(4)
 expect(geometry.scopeLabel.x-geometry.keyword.right).toBeLessThanOrEqual(20)
 expect(geometry.scope.width).toBeGreaterThanOrEqual(244)
 expect(geometry.apply.width).toBeGreaterThanOrEqual(102)
 expect(geometry.delete.width).toBeGreaterThanOrEqual(94)
 expect(geometry.filter.y-geometry.cards.y).toBeGreaterThan(90)
 expect(geometry.filter.y-geometry.cards.y).toBeLessThan(120)
 await page.screenshot({path:path.resolve('../docs/verification/local-statistics-toolbar-2026-11-26.png')})
 await page.setViewportSize({width:390,height:844})
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
 await expect(page.getByLabel('搜索原文',{exact:true})).toBeVisible()
 await expect(page.getByRole('button',{name:'查找',exact:true})).toBeVisible()
})

test('empty statistics desktop layout matches the captured source-page bounds', async ({ page }) => {
 await page.setViewportSize({ width: 1579, height: 901 })
 await page.route('**/api/bets/tema?*', route => route.fulfill({ json: { code: 0, data: {
  items: [], total: 0, visibleTotal: 0, summary: { amount: '0.00', rebate: '0.00', win: '0.00', settlement: '0.00' },
  page: 1, hasMore: false, viewRevision: 'source-empty-layout-fixture'
 } } }))
 await login(page)
 const empty = page.locator('.statistics-empty')
 await expect(empty).toBeVisible()
 await expect(empty).toContainText('当前没有匹配的单据')
 const geometry = await page.evaluate(() => {
  const selectors = ['.order-list', '.stat-strip', '.statistics-empty']
  return Object.fromEntries(selectors.map(selector => {
   const rect = document.querySelector(selector).getBoundingClientRect()
   return [selector, { x: rect.x, y: rect.y, width: rect.width, height: rect.height }]
  }))
 })
 const source = {
  '.order-list': { x: 270, y: 121, width: 1289, height: 505 },
  '.stat-strip': { x: 271, y: 192, width: 1287, height: 121 },
  '.statistics-empty': { x: 271, y: 375, width: 1287, height: 250 }
 }
 for (const selector of Object.keys(source)) {
  for (const [dimension, expected] of Object.entries(source[selector])) {
   expect(Math.abs(geometry[selector][dimension] - expected), `${selector} ${dimension}`).toBeLessThanOrEqual(1)
  }
 }
 await page.screenshot({ path: path.resolve('../docs/verification/local-statistics-empty-source-viewport-2026-11-26.png') })
})
