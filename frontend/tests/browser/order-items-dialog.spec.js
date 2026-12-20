import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import {itemsReplay,sourceItemsHtml,itemsMetrics} from './support/items-source.mjs'
const baseline=process.env.DFH_ITEMS_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
async function record(page){
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.current,payload={requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:issue,playCode:'TE_MA',items:[{number:7,amount:'10'},{number:8,amount:'20'}]}
 const response=await page.request.post('/api/bets/tema',{data:payload});expect(response.status()).toBe(201);const row=(await response.json()).data.order;await page.reload();return row
}
const modal=page=>page.getByRole('dialog',{name:'投注子项',exact:true})
async function open(page,row){await page.locator(`[data-order-id="${row.id}"]`).getByRole('button',{name:'查看投注子项',exact:true}).click();await expect(modal(page).locator('tbody tr')).toHaveCount(2)}
test('business item dialog baseline and original/table presentation',async({page})=>{
 await login(page);const row=await record(page);await open(page,row)
 const observed={kind:'Isolated local Vue/webman,not source runtime',width:(await modal(page).boundingBox()).width,originalBlocks:await modal(page).locator('.bet-detail-original').count(),headers:await modal(page).locator('th').allTextContents(),balls:await modal(page).locator('.detail-ball').count()}
 await page.screenshot({path:path.resolve(`../docs/verification/local-order-items-${baseline?'before':'after'}-20261128.png`)})
 await fs.writeFile(path.resolve(`../docs/verification/order-items-${baseline?'before':'after'}-20261128.json`),JSON.stringify(observed,null,2)+'\n')
 if(baseline){expect(observed.originalBlocks).toBe(0);expect(observed.balls).toBe(0)}else{expect(observed.width).toBe(820);expect(observed.originalBlocks).toBe(1);expect(observed.balls).toBe(2);expect(observed.headers).toEqual(['玩法','内容','倍数','金额','返水','操作'])}
})

test('real item deletion keeps its identity and updates exact totals;failed refetch retains the previous view',async({page})=>{
 test.skip(baseline);await login(page);const row=await record(page);await open(page,row)
 const initial=(await (await page.request.get(`/api/bets/tema/${row.id}/items`)).json()).data,requests=[];let saved=false,failRead=true
 await page.route(`**/api/bets/tema/${row.id}/items`,route=>saved&&failRead?route.fulfill({status:503,json:{code:'TEST_ITEMS_READ_FAILED',message:'controlled refetch failure'}}):route.continue())
 await page.route(`**/api/bets/tema/${row.id}/items/*?*`,async route=>{requests.push(route.request().url());const response=await route.fetch();expect(response.status()).toBe(200);saved=true;return route.fulfill({response})})
 await modal(page).getByRole('button',{name:'删除子订单',exact:true}).first().click();const confirm=page.getByRole('alertdialog',{name:'确认删除',exact:true})
 await expect(confirm.getByRole('button',{name:'取消',exact:true})).toBeFocused();await confirm.getByRole('button',{name:'确定',exact:true}).click()
 await expect(modal(page).getByRole('alert')).toContainText('删除已提交');await expect(modal(page).locator('tbody tr[data-item-id]')).toHaveCount(2)
 await expect(confirm.getByRole('button',{name:'重新读取明细',exact:true})).toBeVisible();expect(requests).toHaveLength(1)
 failRead=false;await confirm.getByRole('button',{name:'重新读取明细',exact:true}).click();await expect(confirm).toHaveCount(0);await expect(modal(page).locator('tbody tr[data-item-id]')).toHaveCount(1)
 expect(requests).toHaveLength(1);const remaining=(await (await page.request.get(`/api/bets/tema/${row.id}/items`)).json()).data;expect(remaining[0].id).toBe(initial[1].id)
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+row.requestId)).json()).data;expect(receipt.order.totalAmount).toBe('20.00')
 await modal(page).getByRole('button',{name:'删除子订单',exact:true}).click();await page.getByRole('alertdialog',{name:'确认删除',exact:true}).getByRole('button',{name:'确定',exact:true}).click();await expect(modal(page)).toHaveCount(0)
 const removed=(await (await page.request.get('/api/bets/manual/submissions/'+row.requestId)).json()).data;expect(removed.status).toBe('REMOVED')
 await fs.writeFile(path.resolve('../docs/verification/order-items-delete-readback-20261128.json'),JSON.stringify({kind:'Actual isolated deletion and response/refetch failure control,not sourcefinancial evidence',original:'30.00',afterFirst:'20.00',remainingStableItem:true,firstDeletePosts:1,lastItemRemovesOrder:true},null,2)+'\n')
})

test('network and malformed reads retain previous data without creating a parse-error row',async({page})=>{
 test.skip(baseline);await login(page);const row=await record(page);await open(page,row);const originals=await modal(page).locator('tbody tr').allTextContents()
 let mode='error';await page.route(`**/api/bets/tema/${row.id}/items`,route=>mode==='error'?route.fulfill({status:503,json:{code:'TEST_UNAVAILABLE',message:'controlled read failure'}}):mode==='invalid'?route.fulfill({json:{code:0,data:[{id:'same',orderRevision:0},{id:'same',orderRevision:0}]}}):route.continue())
 for(const kind of ['error','invalid']){
  mode=kind;await modal(page).getByRole('button',{name:'刷新明细',exact:true}).click();await expect(modal(page).getByRole('alert')).toContainText('明细读取失败')
  expect(await modal(page).locator('tbody tr').allTextContents()).toEqual(originals);await expect(modal(page).locator('.parse-error-detail-table')).toHaveCount(0)
  for(const button of await modal(page).getByRole('button',{name:'删除子订单',exact:true}).all())await expect(button).toBeDisabled()
 }
 mode='ok';await modal(page).getByRole('button',{name:'刷新明细',exact:true}).click();await expect(modal(page).getByRole('alert')).toHaveCount(0);await expect(modal(page).getByRole('button',{name:'删除子订单',exact:true}).first()).toBeEnabled()
})

test('parser-error presentation and whole-order delete use separate confirmed actions',async({page})=>{
 test.skip(baseline);await login(page);const row=await record(page)
 // This controlled list DTO covers the source ERROR display;the underlying deletion is a real local order.
 await page.route('**/api/bets/tema?*',async route=>{const response=await route.fetch(),body=await response.json();for(const item of body.data.items)if(item.id===row.id)Object.assign(item,{status:'ERROR',errorMessage:'受控原文解析错误',disputed:false});return route.fulfill({json:body})})
 await page.route(`**/api/bets/tema/${row.id}/items`,route=>route.fulfill({json:{code:0,data:[]}}));await page.reload();await page.locator(`[data-order-id="${row.id}"]`).getByRole('button',{name:'查看投注子项',exact:true}).click()
 await expect(modal(page).locator('.parse-error-content')).toHaveText('ERROR: 受控原文解析错误');await expect(modal(page).locator('.parse-error-play')).toHaveText('解析错误');await expect(modal(page).getByRole('alert')).toHaveCount(0)
 await modal(page).getByRole('button',{name:'删除错误订单',exact:true}).click();const confirm=page.getByRole('dialog',{name:'确认',exact:true});await expect(confirm).toBeVisible();await confirm.getByRole('button',{name:'确定',exact:true}).click();await expect(confirm).toHaveCount(0)
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+row.requestId)).json()).data;expect(receipt.status).toBe('REMOVED')
})

test('a timed-out read keeps the modal available for a verified retry',async({page})=>{
 test.skip(baseline);await login(page);const row=await record(page);await open(page,row);await page.clock.install()
 let received=false,release,hold=true;const held=new Promise(resolve=>release=resolve)
 await page.route(`**/api/bets/tema/${row.id}/items`,async route=>{if(!hold)return route.continue();const response=await route.fetch();received=true;await held;return route.fulfill({response}).catch(()=>{})})
 await modal(page).getByRole('button',{name:'刷新明细',exact:true}).click();await expect.poll(()=>received).toBe(true);await page.clock.fastForward(15001);await expect(modal(page).getByRole('alert')).toContainText('读取超时');await expect(modal(page).locator('tbody tr')).toHaveCount(2)
 hold=false;release();await modal(page).getByRole('button',{name:'刷新明细',exact:true}).click();await expect(modal(page).getByRole('alert')).toHaveCount(0)
})

for(const change of ['account','person','market','issue','unmount'])test(`old item reads cannot persist after ${change} changes`,async({page})=>{
 test.skip(baseline);await login(page);const row=await record(page);let received=false,release;const held=new Promise(resolve=>release=resolve)
 await page.route(`**/api/bets/tema/${row.id}/items`,async route=>{const response=await route.fetch();received=true;await held;return route.fulfill({response}).catch(()=>{})})
 await page.locator(`[data-order-id="${row.id}"]`).getByRole('button',{name:'查看投注子项',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await page.evaluate(async change=>{
  if(change==='account'){const {identity,setAccount}=await import('/src/state/account.js');setAccount({...identity.account,id:'items-next-ui-account'})}
  if(change==='person')window.dispatchEvent(new StorageEvent('storage',{key:'dfh:salesperson:v1:demo-account',newValue:'1'}))
  if(change==='market'){const {selectLottery}=await import('/src/state/market.js');await selectLottery('HONGKONG')}
  if(change==='issue'){const {market}=await import('/src/state/market.js');market.issue.current='2099001'}
  if(change==='unmount'){const router=(await import('/src/router.js')).default;await router.push('/issues')}
 },change)
 await expect(modal(page)).toHaveCount(0);release();await expect(page.locator('.order-items-presentation.tema-order-modal-mask')).toHaveCount(0)
})

test('short mobile view, nested delete focus and reference preview layers stay accessible',async({page})=>{
 test.skip(baseline);await login(page);const row=await record(page);await open(page,row);await page.setViewportSize({width:390,height:500})
 await modal(page).getByRole('button',{name:'删除子订单',exact:true}).first().click();const confirm=page.getByRole('alertdialog',{name:'确认删除',exact:true});await expect(confirm.getByRole('button',{name:'取消',exact:true})).toBeFocused()
 await page.keyboard.press('Shift+Tab');await expect(confirm.getByRole('button',{name:'确定',exact:true})).toBeFocused();await page.keyboard.press('Escape');await expect(confirm).toHaveCount(0);await expect(modal(page).getByRole('button',{name:'删除子订单',exact:true}).first()).toBeFocused()
 await modal(page).getByRole('button',{name:'结算试算',exact:true}).click();const reference=page.getByRole('dialog',{name:'结算试算',exact:true});await expect(reference).toBeVisible()
 const layers=await page.evaluate(()=>({items:Number(getComputedStyle(document.querySelector('.tema-order-modal-mask')).zIndex),preview:Number(getComputedStyle(document.querySelector('.settlement-mask')).zIndex)}));expect(layers.preview).toBeGreaterThan(layers.items)
 await reference.getByRole('button',{name:'关闭结算试算',exact:true}).click();await expect(reference).toHaveCount(0);await expect(modal(page)).toBeVisible()
 const bounds=await modal(page).boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390);expect(bounds.y+bounds.height).toBeLessThanOrEqual(500)
 await page.screenshot({path:path.resolve('../docs/verification/local-order-items-mobile-20261128.png')});await modal(page).getByRole('button',{name:'关闭',exact:true}).click();await expect(modal(page)).toHaveCount(0)
})

test('business detail matches retained template and original CSS replay in nine views',async({page})=>{
 test.skip(baseline);const observations=[]
 for(const width of [1440,900,390])for(const kind of ['number','category','error']){
  await page.setViewportSize({width,height:900});await page.goto('/login')
  await page.route('**/api/bets/tema/items-replay/items',route=>route.fulfill({json:{code:0,data:itemsReplay[kind]}}))
  await page.evaluate(async kind=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Component=(await import('/src/components/OrderItemsDialog.vue')).default,host=document.createElement('div');document.body.append(host)
   Vue.createApp({render:()=>Vue.h(Component,{row:{id:'items-replay',revision:0,status:kind==='error'?'ERROR':'RECORDED',errorMessage:kind==='error'?'受控原文解析错误':null},initialText:'特码07各10\n保留原始内容'})}).mount(host)
  },kind)
  await expect(modal(page).locator('tbody tr')).toHaveCount(kind==='error'?1:2)
  // Suppress the explicitly local refresh/preview additions for the source-only layout comparison.
  await modal(page).evaluate(root=>{const actions=root.querySelector('.items-local-actions');for(const button of [...actions.children].slice(0,2))button.remove();actions.style.display='contents';document.activeElement.blur()})
  const local=await page.locator('.order-items-presentation.tema-order-modal-mask').evaluate(itemsMetrics),html=await sourceItemsHtml(kind)
  await page.route('**/__items_source__/reference.html',route=>route.fulfill({contentType:'text/html',body:html}))
  await page.evaluate(()=>{const frame=document.createElement('iframe');frame.id='items-source-frame';frame.src='/__items_source__/reference.html';frame.style.cssText='position:fixed;inset:0;width:100%;height:100%;border:0;z-index:100000';document.body.append(frame)})
  const reference=page.frameLocator('#items-source-frame').locator('.tema-order-modal-mask');await expect(reference.locator('table')).toBeVisible();const source=await reference.evaluate(itemsMetrics),deltas=[]
  for(const[key,values]of Object.entries(source))for(const[field,value]of Object.entries(values)){const current=local[key]?.[field];if(typeof value==='number'?Math.abs(current-value)>.1:current!==value)deltas.push({element:key,field,source:value,local:current})}
  observations.push({width,kind,measurements:Object.keys(source).length*8,deltas})
 }
 await fs.writeFile(path.resolve('../docs/verification/order-items-geometry-20261128.json'),JSON.stringify({kind:'Independent retained template/full original CSS replay,local refresh/preview controls suppressed;not live source',numericTolerancePixels:.1,observations},null,2)+'\n')
 expect(observations.flatMap(row=>row.deltas)).toEqual([])
})
