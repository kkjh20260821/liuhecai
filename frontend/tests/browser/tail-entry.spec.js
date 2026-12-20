import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import {sourceTailHtml,tailMetrics} from './support/tail-source.mjs'

const baseline=process.env.DFH_TAIL_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.params strong').first()).not.toHaveText('—');await page.getByRole('button',{name:'尾数连',exact:true}).click()
}

test('tail entry structure baseline and desktop overview',async({page})=>{
 await login(page)
 const observation={kind:'Isolated local Vue/webman; not source runtime',panels:await page.locator('[data-tail-panel]').count(),genericPicker:await page.locator('.number-picker').count(),cards:await page.locator('.combo-selection.category-mode>button').count()}
 await fs.writeFile(path.resolve(`../docs/verification/tail-entry-${baseline?'before':'after'}-20261128.json`),JSON.stringify(observation,null,2)+'\n')
 await page.screenshot({path:path.resolve(`../docs/verification/local-tail-entry-${baseline?'before':'after'}-20261128.png`)})
 if(baseline){expect(observation.panels).toBe(0);expect(observation.genericPicker).toBe(1)}
 else{expect(observation.panels).toBe(4);expect(observation.genericPicker).toBe(0);expect(observation.cards).toBe(10)}
})

test('two through five tail normal and drag submissions persist complete groups and A/B snapshots',async({page})=>{
 test.skip(baseline)
 await login(page)
 const profile=(await (await page.request.get('/api/salespersons/manager-replenishment/current')).json()).data
 for(const row of profile.playConfigs)if(row.playCode.startsWith('WEI_LIAN_')){row.odds=row.variantCode==='B'?12:25;row.rebateRate=row.variantCode==='B'?2:1}
 expect((await page.request.put('/api/salespersons/manager-replenishment/current',{data:{wechatName:profile.wechatName,wechatId:profile.wechatId,playConfigs:profile.playConfigs}})).ok()).toBeTruthy()
 await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')))
 await expect(page.locator('.combo-status')).toContainText('赔率A：25');await expect(page.locator('.combo-status')).toContainText('返水B：2%')
 const records=[]
 for(const [index,play] of ['二尾连','三尾连','四尾连','五尾连'].entries())for(const mode of ['normal','drag']){
  const size=index+2,panel=page.locator('.tail-entry')
  await panel.getByRole('button',{name:play,exact:true}).click();await panel.getByRole('button',{name:mode==='normal'?'普通模式':'拖头模式',exact:true}).click()
  if(mode==='normal')for(let n=0;n<=size;n++)await panel.locator('.combo-selection').getByRole('button',{name:`${n}尾`,exact:true}).click()
  else{
   await panel.locator('[data-tail-group="heads"]').getByRole('button',{name:'1尾',exact:true}).click()
   for(const n of [0,...Array.from({length:size-1},(_,i)=>i+2)])await panel.locator('[data-tail-group="tails"]').getByRole('button',{name:`${n}尾`,exact:true}).click()
  }
  const count=mode==='normal'?size+1:size,total=(count*2.5).toFixed(2)
  await page.getByLabel('单注金额',{exact:true}).fill('2.50');await expect(panel.locator('.combo-footer')).toContainText(total)
  let posts=0;const listener=r=>{if(r.method()==='POST'&&r.url().endsWith('/api/bets/manual/combination'))posts++};page.on('request',listener)
  await panel.getByRole('button',{name:'下注',exact:true}).click()
  const dialog=page.getByRole('dialog',{name:'确认组合下注',exact:true});await expect(dialog.locator('.combination-preview-list > div')).toHaveCount(count)
  expect(posts).toBe(0);await expect(dialog.locator('.combination-preview-list')).toContainText('A · 25');await expect(dialog.locator('.combination-preview-list')).toContainText('B · 12')
  const pending=page.waitForResponse(r=>r.url().endsWith('/api/bets/manual/combination')&&r.request().method()==='POST')
  await dialog.getByRole('button',{name:`确认下注 ${total} 元`,exact:true}).click();const response=await pending;expect(response.status()).toBe(201)
  const order=(await response.json()).data.order;expect(order.items).toHaveLength(count);expect(order.totalAmount).toBe(total);expect(posts).toBe(1)
  const items=(await (await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data
  expect(items).toHaveLength(count)
  for(const item of items){expect(item.selection).toHaveLength(size);expect(Number(item.odds)).toBe(item.selection.includes(0)?12:25);expect(Number(item.rebateRate)).toBe(item.selection.includes(0)?2:1);expect(item.amount).toBe('2.50')}
  const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+order.requestId)).json()).data
  expect(receipt.status).toBe('RECORDED');expect(receipt.order.items).toHaveLength(count)
  await expect(dialog).toHaveCount(0);await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('');await expect(panel.locator('[aria-pressed="true"]')).toHaveCount(2)
  records.push({play,mode,count,total,readBack:items.length,A:items.filter(x=>!x.selection.includes(0)).length,B:items.filter(x=>x.selection.includes(0)).length});page.off('request',listener)
 }
 await fs.writeFile(path.resolve('../docs/verification/tail-entry-records-20261128.json'),JSON.stringify({kind:'Actual isolated local API writes/readbacks, not source financial evidence',records},null,2)+'\n')
})

test('tail transfer, head limit, clearing and invalid amounts preserve the existing guard',async({page})=>{
 test.skip(baseline);await login(page);const panel=page.locator('.tail-entry'),summary=panel.locator('.combo-footer')
 await panel.getByRole('button',{name:'三尾连',exact:true}).click();await panel.getByRole('button',{name:'拖头模式',exact:true}).click()
 const head=n=>panel.locator('[data-tail-group="heads"]').getByRole('button',{name:`${n}尾`,exact:true}),tail=n=>panel.locator('[data-tail-group="tails"]').getByRole('button',{name:`${n}尾`,exact:true})
 await tail(0).click();await expect(head(0)).toHaveClass(/assigned-elsewhere/);await head(0).click();await expect(head(0)).toHaveAttribute('aria-pressed','true');await expect(tail(0)).toHaveAttribute('aria-pressed','false')
 await head(1).click();await head(2).click();await expect(head(2)).toHaveAttribute('aria-pressed','false');await expect(page.getByRole('status').filter({hasText:'胆码最多'})).toBeVisible()
 await tail(0).click();await expect(head(0)).toHaveAttribute('aria-pressed','false');await tail(2).click();await tail(3).click();await page.getByLabel('单注金额',{exact:true}).fill('5')
 await expect(summary).toContainText('15.00');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeEnabled()
 await page.getByLabel('单注金额',{exact:true}).fill('-1');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeDisabled()
 await page.getByLabel('单注金额',{exact:true}).fill('1.001');await panel.getByRole('button',{name:'下注',exact:true}).click();await expect(page.getByRole('dialog',{name:'确认组合下注',exact:true})).toHaveCount(0);await expect(page.getByRole('status').filter({hasText:'最多两位小数'})).toBeVisible()
 await panel.getByRole('button',{name:'重置',exact:true}).click();await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('');await expect(summary).toContainText('0.00')
 await tail(0).click();await panel.getByRole('button',{name:'普通模式',exact:true}).click();await expect(panel.locator('.combo-selection button[aria-pressed="true"]')).toHaveCount(0)
 await panel.locator('.combo-selection').getByRole('button',{name:'0尾',exact:true}).click();await page.getByLabel('单注金额',{exact:true}).fill('5');await panel.getByRole('button',{name:'四尾连',exact:true}).click()
 await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('');await expect(summary).toContainText('/ 4');await expect(panel.locator('.combo-selection button[aria-pressed="true"]')).toHaveCount(0)
 await page.route('**/api/bets/play-context?*',route=>route.fulfill({json:{code:0,data:{allowed:false,oddsA:25,oddsB:12,rebateRate:1,rebateEnabled:false,shareRate:null}}}))
 await panel.getByRole('button',{name:'二尾连',exact:true}).click();await expect(panel.locator('.combo-status')).not.toContainText('返水')
 for(const n of [0,1])await panel.locator('.combo-selection').getByRole('button',{name:`${n}尾`,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('5');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeDisabled()
 await expect(page.getByRole('status').filter({hasText:'不允许录入'})).toBeVisible()
})

test('tail mobile normal and drag controls stay inside the viewport',async({page})=>{
 test.skip(baseline);await login(page)
 for(const width of [390,320])for(const mode of ['normal','drag']){
  await page.setViewportSize({width,height:844});const panel=page.locator('.tail-entry')
  await panel.getByRole('button',{name:mode==='normal'?'普通模式':'拖头模式',exact:true}).click()
  const boxes=await panel.evaluate(root=>[root,...root.querySelectorAll('[data-tail-panel],button,input,.drag-group')].map(el=>{const r=el.getBoundingClientRect();return {left:r.left,right:r.right,width:r.width}}))
  for(const box of boxes){expect(box.left).toBeGreaterThanOrEqual(0);expect(box.right).toBeLessThanOrEqual(width);expect(box.width).toBeGreaterThan(0)}
  await page.screenshot({path:path.resolve(`../docs/verification/local-tail-entry-${mode}-${width}-20261128.png`),fullPage:true})
 }
})

test('tail panels match retained source template and full CSS replay at four container widths',async({page})=>{
 test.skip(baseline);const observations=[]
 for(const width of [1080,700,390,300])for(const mode of ['normal','drag']){
  await page.setViewportSize({width,height:1000});await page.goto('/login')
  await page.evaluate(async({mode})=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Component=(await import('/src/components/TailCombinationEntry.vue')).default
   const host=document.createElement('div');host.id='tail-replay-local';host.style.cssText='position:absolute;top:0;left:0;width:100%;z-index:99999;background:white';document.body.append(host)
   Vue.createApp({render:()=>Vue.h(Component,{play:'三尾连',plays:['二尾连','三尾连','四尾连','五尾连'],size:3,mode,selected:[0,1,2,3],heads:[0],tails:[1,2,3,4],amount:'5',context:{oddsA:25,oddsB:12,rebateRate:1,rebateRateB:2,shareRate:5},count:mode==='normal'?4:6,total:mode==='normal'?20:30,ready:true})}).mount(host)
  },{mode})
  const local=await page.locator('#tail-replay-local .tail-entry').evaluate(tailMetrics)
  const html=await sourceTailHtml(mode)
  await page.route('**/__tail_source__/reference.html',route=>route.fulfill({contentType:'text/html',body:html}))
  await page.evaluate(()=>{const frame=document.createElement('iframe');frame.id='tail-replay-source';frame.src='/__tail_source__/reference.html';frame.style.cssText='position:absolute;top:0;left:0;width:100%;height:3500px;border:0;z-index:100000';document.body.append(frame)})
  const reference=page.frameLocator('#tail-replay-source').locator('.sales-main');await expect(reference.locator('[data-tail-panel]')).toHaveCount(4)
  const source=await reference.evaluate(tailMetrics),deltas=[]
  for(const[key,values]of Object.entries(source))for(const[field,value]of Object.entries(values)){
   const current=local[key]?.[field]
   if(typeof value==='number'?Math.abs(current-value)>.1:current!==value)deltas.push({element:key,field,source:value,local:current})
  }
  observations.push({width,mode,measurements:Object.keys(source).length*7,deltas})
  if(width===390&&mode==='drag'){await page.screenshot({path:path.resolve('../docs/verification/retained-tail-drag-css-replay-390-20261128.png')});await page.locator('#tail-replay-source').evaluate(el=>el.remove());await page.screenshot({path:path.resolve('../docs/verification/local-tail-drag-css-replay-390-20261128.png')})}
 }
 await fs.writeFile(path.resolve('../docs/verification/tail-entry-geometry-20261128.json'),JSON.stringify({kind:'Static retained template transcription and original full CSS replay, not live source runtime',observations},null,2)+'\n')
 expect(observations.flatMap(row=>row.deltas)).toEqual([])
})
