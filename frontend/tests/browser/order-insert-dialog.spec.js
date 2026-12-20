import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import {sourceInsertHtml,insertMetrics} from './support/insert-source.mjs'
const baseline=process.env.DFH_INSERT_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
async function anchor(page){
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data
 const response=await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:null,lotteryCode:'MACAU',issueNumber:issue.current,playCode:'TE_MA',items:[{number:21,amount:'10'}]}});expect(response.status()).toBe(201)
 const row=(await response.json()).data.order;await page.reload();await expect(page.locator(`[data-order-id="${row.id}"]`)).toBeVisible();return row
}
const dialog=page=>page.getByRole('dialog',{name:'在此订单下方插入',exact:true})
async function open(page,row){await page.locator(`[data-order-id="${row.id}"]`).getByRole('button',{name:'在此订单下方插入',exact:true}).click();await expect(dialog(page)).toBeVisible()}
test('insertion dialog baseline and editor focus',async({page})=>{
 await login(page);const row=await anchor(page);await open(page,row)
 const bounds=await dialog(page).boundingBox(),observed={kind:'Isolated local Vue/webman,not source runtime',width:bounds.width,focused:await page.evaluate(()=>document.activeElement?.getAttribute('aria-label')),cancel:await dialog(page).getByRole('button',{name:'取消',exact:true}).count()}
 await page.screenshot({path:path.resolve(`../docs/verification/local-order-insert-${baseline?'before':'after'}-20261128.png`)})
 await fs.writeFile(path.resolve(`../docs/verification/order-insert-${baseline?'before':'after'}-20261128.json`),JSON.stringify(observed,null,2)+'\n')
 if(baseline){expect(observed.focused).toBe('关闭订单操作');expect(observed.cancel).toBe(1)}
 else{expect(observed.width).toBe(720);await expect(dialog(page).getByLabel('插入订单原文',{exact:true})).toBeFocused();expect(observed.cancel).toBe(0)}
})

test('a changed market invalidates a pending insertion dialog and leaves the committed receipt readable',async({page})=>{
 await login(page);const row=await anchor(page);await open(page,row)
 let received=false,payload,result,release;const held=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/quick/*/insert-after',async route=>{payload=route.request().postDataJSON();const response=await route.fetch();expect(response.status()).toBe(201);result=(await response.json()).data;received=true;await held;await route.fulfill({response}).catch(()=>{})})
 await dialog(page).getByLabel('插入订单原文',{exact:true}).fill('特码22各3')
 await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await expect(dialog(page).getByRole('button',{name:/关闭/})).toBeDisabled();await page.keyboard.press('Escape');await expect(dialog(page)).toBeVisible()
 await page.evaluate(async()=>{const {selectLottery}=await import('/src/state/market.js');await selectLottery('HONGKONG')})
 const observed={kind:'Actual isolated local insertion committed before held response;market then changed',dialogCount:await dialog(page).count(),originalMarket:row.lotteryCode}
 await fs.writeFile(path.resolve(`../docs/verification/order-insert-context-${baseline?'before':'after'}-20261128.json`),JSON.stringify(observed,null,2)+'\n')
 if(baseline)expect(observed.dialogCount).toBe(1);else await expect(dialog(page)).toHaveCount(0)
 release();if(baseline)await expect(dialog(page)).toHaveCount(0)
 const list=(await (await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber='+row.issueNumber)).json()).data
 expect(list.items.filter(item=>result.orderIds.includes(item.id))).toHaveLength(1)
 const inserted=(await (await page.request.get('/api/bets/manual/submissions/'+payload.requestId+'_0')).json()).data;expect(inserted.status).toBe('RECORDED');expect(inserted.order.totalAmount).toBe('3.00')
})

test('source-shaped insertion preserves whitespace, all groups and original request after editing and restoring text',async({page})=>{
 test.skip(baseline);await login(page);const row=await anchor(page);await open(page,row)
 const raw='  特码22各2.50\n平码23各3.25  ',requests=[];let result
 await page.route('**/api/bets/quick/*/insert-after',async route=>{
  requests.push(route.request().postDataJSON())
  if(requests.length===1){const response=await route.fetch();expect(response.status()).toBe(201);result=(await response.json()).data;return route.abort('failed')}
  return route.continue()
 })
 await dialog(page).getByLabel('插入订单原文',{exact:true}).fill(raw);await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click()
 await expect(dialog(page).getByRole('alert')).toContainText('结果尚未确认');await expect(dialog(page).getByLabel('插入订单原文',{exact:true})).toHaveValue(raw)
 await dialog(page).getByLabel('插入订单原文',{exact:true}).fill(raw+'修改');await dialog(page).getByLabel('插入订单原文',{exact:true}).fill(raw)
 await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
 expect(requests).toHaveLength(2);expect(requests[1]).toEqual(requests[0]);expect(requests[0].rawText).toBe(raw)
 const list=(await (await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber='+row.issueNumber)).json()).data
 const ids=list.items.map(item=>item.id),position=ids.indexOf(row.id);expect(ids.slice(position+1,position+3)).toEqual(result.orderIds)
 for(const [index,total]of ['2.50','3.25'].entries()){
  const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+requests[0].requestId+'_'+index)).json()).data
  expect(receipt.status).toBe('RECORDED');expect(receipt.order.totalAmount).toBe(total);expect(receipt.order.rawText).toBe(raw)
  const items=(await (await page.request.get(`/api/bets/tema/${result.orderIds[index]}/items`)).json()).data;expect(items).toHaveLength(1);expect(items[0].amount).toBe(total)
 }
 await fs.writeFile(path.resolve('../docs/verification/order-insert-real-records-20261128.json'),JSON.stringify({kind:'Real isolated local insertion,not sourcefinancial evidence',groups:2,total:'5.75',requests:2,sameRequest:true,rawWhitespacePreserved:true,rowsDirectlyAfterAnchor:true,readBackItems:2},null,2)+'\n')
})

test('invalid text keeps the editor and a genuinely changed submitted text gets a new request',async({page})=>{
 test.skip(baseline);await login(page);const row=await anchor(page);await open(page,row);const editor=dialog(page).getByLabel('插入订单原文',{exact:true}),attempts=[]
 page.on('request',r=>{if(r.method()==='POST'&&r.url().endsWith('/insert-after'))attempts.push(r.postDataJSON())})
 await editor.fill('   ');await expect(dialog(page).getByRole('button',{name:'插入并入账',exact:true})).toBeDisabled()
 await editor.fill('特码50各10');await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect(dialog(page).getByRole('alert')).toBeVisible();await expect(editor).toHaveValue('特码50各10')
 await editor.fill('特码24各4.25');await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
 expect(attempts).toHaveLength(2);expect(attempts[1].requestId).not.toBe(attempts[0].requestId)
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+attempts[1].requestId+'_0')).json()).data;expect(receipt.order.totalAmount).toBe('4.25')
})

test('twenty-second unknown response reuses the original request and reads one persisted insertion',async({page})=>{
 test.skip(baseline);await login(page);const row=await anchor(page);await open(page,row);await page.clock.install()
 let received=false,release,payload,posts=0;const held=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/quick/*/insert-after',async route=>{
  posts++;payload=route.request().postDataJSON()
  if(posts===1){const response=await route.fetch();expect(response.status()).toBe(201);received=true;await held;return route.fulfill({response}).catch(()=>{})}
  return route.continue()
 })
 await dialog(page).getByLabel('插入订单原文',{exact:true}).fill('特码25各6.25');await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect.poll(()=>received).toBe(true)
 const first=structuredClone(payload);await page.clock.fastForward(20001);await expect(dialog(page).getByRole('alert')).toContainText('结果尚未确认');release()
 await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect(dialog(page)).toHaveCount(0);expect(payload).toEqual(first);expect(posts).toBe(2)
 const list=(await (await page.request.get('/api/bets/tema?lotteryCode=MACAU&issueNumber='+row.issueNumber)).json()).data
 expect(list.items.filter(item=>item.requestId===first.requestId+'_0')).toHaveLength(1)
})

test('keyboard, long source text, short mobile viewport and focus restoration remain usable',async({page})=>{
 test.skip(baseline);await login(page);const row=await anchor(page);await open(page,row)
 const editor=dialog(page).getByLabel('插入订单原文',{exact:true});await editor.fill('特码26各2');await page.keyboard.press('Tab');await expect(dialog(page).getByRole('button',{name:'插入并入账',exact:true})).toBeFocused()
 await page.keyboard.press('Tab');await expect(dialog(page).getByRole('button',{name:'关闭',exact:true})).toBeFocused();await page.keyboard.press('Shift+Tab');await expect(dialog(page).getByRole('button',{name:'插入并入账',exact:true})).toBeFocused()
 await page.keyboard.press('Escape');await expect(dialog(page)).toHaveCount(0);await expect(page.locator(`[data-order-id="${row.id}"]`).getByRole('button',{name:'在此订单下方插入',exact:true})).toBeFocused()
 await open(page,row);await page.setViewportSize({width:390,height:400});await dialog(page).locator('blockquote').evaluate(el=>el.textContent='原文\n'.repeat(100))
 await editor.fill('😀'.repeat(1000));expect((await editor.inputValue()).length).toBe(2000)
 const bounds=await dialog(page).boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390);expect(bounds.y).toBeGreaterThanOrEqual(0);expect(bounds.y+bounds.height).toBeLessThanOrEqual(400)
 await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).scrollIntoViewIfNeeded();await expect(dialog(page).getByRole('button',{name:'插入并入账',exact:true})).toBeVisible()
 await page.screenshot({path:path.resolve('../docs/verification/local-order-insert-mobile-short-20261128.png')});await dialog(page).getByRole('button',{name:'关闭',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
})

for(const change of ['account','person','issue','unmount'])test(`late insertion response is ignored after ${change} changes`,async({page})=>{
 test.skip(baseline);await login(page);const row=await anchor(page);await open(page,row)
 let received=false,release,payload;const held=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/quick/*/insert-after',async route=>{payload=route.request().postDataJSON();const response=await route.fetch();expect(response.status()).toBe(201);received=true;await held;await route.fulfill({response}).catch(()=>{})})
 await dialog(page).getByLabel('插入订单原文',{exact:true}).fill('特码27各1.25');await dialog(page).getByRole('button',{name:'插入并入账',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await page.evaluate(async change=>{
  if(change==='account'){const {identity,setAccount}=await import('/src/state/account.js');setAccount({...identity.account,id:'insert-next-ui-account'})}
  if(change==='person')window.dispatchEvent(new StorageEvent('storage',{key:'dfh:salesperson:v1:demo-account',newValue:'1'}))
  if(change==='issue'){const {market}=await import('/src/state/market.js');market.issue.current='2099001'}
  if(change==='unmount'){const router=(await import('/src/router.js')).default;await router.push('/issues')}
 },change)
 await expect(dialog(page)).toHaveCount(0);release();await expect(page.locator('.insert-order-mask')).toHaveCount(0)
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+payload.requestId+'_0')).json()).data;expect(receipt.status).toBe('RECORDED');expect(receipt.order.totalAmount).toBe('1.25')
})

test('insertion geometry matches retained template and original scoped CSS at desktop and mobile widths',async({page})=>{
 test.skip(baseline);const observations=[]
 for(const width of [1440,800,390]){
  await page.setViewportSize({width,height:900});await page.goto('/login')
  await page.evaluate(async()=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Component=(await import('/src/components/OrderInsertDialog.vue')).default,host=document.createElement('div');document.body.append(host)
   window.insertReplayApp=Vue.createApp({render:()=>Vue.h(Component,{row:{id:'order_replay',salespersonName:'示例业务员',lotteryCode:'MACAU',issueNumber:'2026327'},initialText:'特码21各10\n平码22各20'})});window.insertReplayApp.mount(host)
  })
  // The reference error is a controlled display state; no source service or local write executes here.
  await page.locator('.insert-order-dialog textarea').fill('特码23各2.50')
  await page.evaluate(()=>{const alert=document.createElement('p');alert.setAttribute('role','alert');alert.textContent='插入失败，请重试';document.querySelector('.insert-order-dialog').insertBefore(alert,document.querySelector('.insert-order-dialog footer'));document.activeElement.blur()})
  const local=await page.locator('.insert-order-mask').evaluate(insertMetrics),html=await sourceInsertHtml()
  await page.route('**/__insert_source__/reference.html',route=>route.fulfill({contentType:'text/html',body:html}))
  await page.evaluate(()=>{const frame=document.createElement('iframe');frame.id='insert-source-frame';frame.src='/__insert_source__/reference.html';frame.style.cssText='position:fixed;inset:0;width:100%;height:100%;border:0;z-index:100000';document.body.append(frame)})
  const sourceRoot=page.frameLocator('#insert-source-frame').locator('.insert-order-mask');await expect(sourceRoot.locator('textarea')).toBeVisible();const source=await sourceRoot.evaluate(insertMetrics),deltas=[]
  for(const[key,values]of Object.entries(source))for(const[field,value]of Object.entries(values)){const current=local[key]?.[field];if(typeof value==='number'?Math.abs(current-value)>.1:current!==value)deltas.push({element:key,field,source:value,local:current})}
  observations.push({width,measurements:Object.keys(source).length*9,deltas})
 }
 await fs.writeFile(path.resolve('../docs/verification/order-insert-geometry-20261128.json'),JSON.stringify({kind:'Independent retained template HTML and full original CSS replay,not live source',numericTolerancePixels:.1,observations},null,2)+'\n')
 expect(observations.flatMap(row=>row.deltas)).toEqual([])
})
