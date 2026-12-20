import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import {sourceDirectHtml,directMetrics} from './support/direct-source.mjs'
const baseline=process.env.DFH_DIRECT_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
test('three direct amount pages baseline and table structure',async({page})=>{
 await login(page);const observations=[]
 for(const play of ['平码','平特尾','平特肖']){
  await page.getByRole('button',{name:play,exact:true}).click()
  const row={play,oldParams:await page.locator('.params').count(),plainInputs:await page.locator('.direct-entry .plain-number-grid input').count(),categoryRows:await page.locator('.direct-entry .category-table>div').count(),balls:await page.locator('.direct-entry .category-table i').count()};observations.push(row)
  await page.screenshot({path:path.resolve(`../docs/verification/local-direct-${play}-${baseline?'before':'after'}-20261128.png`)})
  if(baseline){expect(row.oldParams).toBe(1);expect(row.plainInputs+row.categoryRows).toBe(0)}
  else{expect(row.oldParams).toBe(0);expect(play==='平码'?row.plainInputs:row.categoryRows).toBe(play==='平码'?49:play==='平特尾'?10:12);if(play!=='平码')expect(row.balls).toBe(49)}
 }
 await fs.writeFile(path.resolve(`../docs/verification/direct-entry-${baseline?'before':'after'}-20261128.json`),JSON.stringify({kind:'Isolated local Vue/webman, not live source',observations},null,2)+'\n')
})

test('all71direct selections save once with source row order and original A/B snapshots',async({page})=>{
 test.skip(baseline);await login(page)
 const profile=(await (await page.request.get('/api/salespersons/manager-replenishment/current')).json()).data
 for(const row of profile.playConfigs)if(['PING_MA','PING_TE_WEI','PING_TE_XIAO'].includes(row.playCode)){row.odds=row.variantCode==='B'?12:25;row.rebateRate=row.variantCode==='B'?2:1}
 expect((await page.request.put('/api/salespersons/manager-replenishment/current',{data:{wechatName:profile.wechatName,wechatId:profile.wechatId,playConfigs:profile.playConfigs}})).ok()).toBeTruthy()
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data
 const names=['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪'],offset=names.indexOf(issue.zodiacConfig.yearZodiac),records=[]
 for(const play of ['平码','平特尾','平特肖']){
  await page.getByRole('button',{name:play,exact:true}).click();const panel=page.locator('.direct-entry')
  await expect(panel.locator('.simple-status')).toContainText('25')
  const keys=play==='平码'?Array.from({length:49},(_,i)=>i+1):play==='平特尾'?Array.from({length:10},(_,i)=>i):Array.from({length:12},(_,i)=>names[(offset-i+12)%12])
  for(const key of [...keys].reverse())await page.getByLabel(play==='平码'?`号码 ${key} 金额`:`${key} 金额`,{exact:true}).fill('0.25')
  let posts=0,payload;const listener=request=>{if(request.method()==='POST'&&request.url().endsWith('/api/bets/manual')){posts++;payload=request.postDataJSON()}};page.on('request',listener)
  const pending=page.waitForResponse(r=>r.url().endsWith('/api/bets/manual')&&r.request().method()==='POST')
  await panel.getByRole('button',{name:'下注',exact:true}).click();const response=await pending;expect(response.status()).toBe(201);expect(posts).toBe(1)
  await expect(page.getByRole('dialog',{name:'确认组合下注',exact:true})).toHaveCount(0)
  const expected=keys.map(key=>play==='平特尾'?`${key}尾`:String(key));expect(payload.items.map(item=>item.selection)).toEqual(expected)
  const order=(await response.json()).data.order,total=(keys.length*.25).toFixed(2);expect(order.totalAmount).toBe(total);expect(order.items).toHaveLength(keys.length)
  const items=(await (await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data;expect(items).toHaveLength(keys.length)
  for(const item of items){const B=play==='平特尾'?item.selection.includes(0):play==='平特肖'&&item.selection.includes(issue.zodiacConfig.yearZodiac);expect(Number(item.odds)).toBe(B?12:25);expect(Number(item.rebateRate)).toBe(B?2:1);expect(item.amount).toBe('0.25')}
  const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+order.requestId)).json()).data;expect(receipt.status).toBe('RECORDED');expect(receipt.order.totalAmount).toBe(total)
  for(const input of await panel.locator('input').all())await expect(input).toHaveValue('')
  records.push({play,count:keys.length,total,readBack:items.length,posts,selectionOrder:payload.items.map(item=>item.selection)});page.off('request',listener)
 }
 await fs.writeFile(path.resolve('../docs/verification/direct-entry-records-20261128.json'),JSON.stringify({kind:'Real isolated local writes and readbacks, not source financial evidence',records},null,2)+'\n')
})

test('direct rows show current zodiac map and per-row odds; reset and invalid amounts never save',async({page})=>{
 test.skip(baseline);await login(page);await page.getByRole('button',{name:'平特尾',exact:true}).click();const panel=page.locator('.direct-entry')
 await expect(panel.locator('[data-selection="0"] i')).toHaveText(['10','20','30','40']);await expect(panel.locator('[data-selection="1"] i')).toHaveText(['01','11','21','31','41'])
 const context=(await (await page.request.get('/api/bets/play-context?playCode=PING_TE_WEI')).json()).data
 await expect(panel.locator('[data-selection="0"] em')).toHaveText(String(Number(context.oddsB)));await expect(panel.locator('[data-selection="1"] em')).toHaveText(String(Number(context.oddsA)))
 await page.getByLabel('0 金额',{exact:true}).fill('10');await panel.getByRole('button',{name:'重置',exact:true}).click();await expect(page.getByLabel('0 金额',{exact:true})).toHaveValue('')
 let posts=0;page.on('request',r=>{if(r.method()==='POST'&&r.url().endsWith('/api/bets/manual'))posts++})
 await page.getByLabel('0 金额',{exact:true}).fill('0');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeDisabled()
 await page.getByLabel('0 金额',{exact:true}).fill('1.001');await panel.getByRole('button',{name:'下注',exact:true}).click();await expect(page.getByRole('status').filter({hasText:'最多两位小数'})).toBeVisible();expect(posts).toBe(0)
 await page.getByRole('button',{name:'平特肖',exact:true}).click();const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data,year=issue.zodiacConfig.yearZodiac
 await expect(panel.locator('.category-table>div').first().locator('b')).toHaveText(year);await expect(panel.locator('.category-table>div').first().locator('i')).toHaveText(['01','13','25','37','49'])
 await page.getByLabel(`${year} 金额`,{exact:true}).fill('2')
 await page.evaluate(async()=>{const {market}=await import('/src/state/market.js');market.issue.zodiacConfig.yearZodiac='';market.issue.zodiacConfig.revision++})
 await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeDisabled();await expect(panel.locator('.category-table>div')).toHaveCount(0);expect(posts).toBe(0)
 await page.evaluate(async year=>{const {market}=await import('/src/state/market.js');market.issue.zodiacConfig.yearZodiac=year;market.issue.zodiacConfig.revision++},year)
 await expect(panel.locator('.category-table>div')).toHaveCount(12);await panel.getByRole('button',{name:'重置',exact:true}).click()
 await page.getByRole('button',{name:'平码',exact:true}).click();await expect(page.getByLabel('号码 1 金额',{exact:true})).toHaveValue('')
 await page.route('**/api/bets/play-context?*',route=>route.fulfill({json:{code:0,data:{allowed:false,oddsA:25,oddsB:null,rebateRate:1,rebateEnabled:false,shareRate:null}}}))
 await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(panel.locator('.simple-status')).not.toContainText('返水')
 await page.getByLabel('号码 1 金额',{exact:true}).fill('2');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeDisabled();expect(posts).toBe(0)
})

test('direct lost response recovery preserves request and amount editing while avoiding duplicate writes',async({page})=>{
 test.skip(baseline);await login(page);await page.getByRole('button',{name:'平特尾',exact:true}).click();const panel=page.locator('.direct-entry'),payloads=[]
 await page.getByLabel('0 金额',{exact:true}).fill('7.25')
 await page.route('**/api/bets/manual',async route=>{
  payloads.push(route.request().postDataJSON())
  if(payloads.length===1)return route.fulfill({status:503,json:{code:'TEST_NO_COMMIT',message:'controlled before commit failure'}})
  const response=await route.fetch();expect(response.status()).toBe(201);return route.fulfill({status:503,json:{code:'TEST_LOST_REPLY',message:'controlled after commit lost reply'}})
 })
 await panel.getByRole('button',{name:'下注',exact:true}).click();await expect(page.getByRole('button',{name:'重试本次下注',exact:true})).toBeVisible();await expect(page.getByLabel('0 金额',{exact:true})).toHaveValue('7.25')
 await page.getByLabel('0 金额',{exact:true}).fill('8.25');await page.getByRole('button',{name:'重试本次下注',exact:true}).click()
 await expect(page.getByRole('button',{name:'重试本次下注',exact:true})).toHaveCount(0);expect(payloads).toHaveLength(2);expect(payloads[1]).toEqual(payloads[0]);await expect(page.getByLabel('0 金额',{exact:true})).toHaveValue('8.25')
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+payloads[0].requestId)).json()).data;expect(receipt.status).toBe('RECORDED');expect(receipt.order.totalAmount).toBe('7.25')
})

test('ordinary mobile direct tables scroll to every last selection without widening the page',async({page})=>{
 test.skip(baseline);await login(page);await page.setViewportSize({width:390,height:844})
 for(const play of ['平码','平特尾','平特肖']){
  await page.getByRole('button',{name:play,exact:true}).click();const panel=page.locator('.direct-entry'),last=panel.locator('input').last()
  await last.fill('3.25');await expect(last).toHaveValue('3.25')
  const bounds=await panel.boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390)
  const dimensions=await panel.evaluate(el=>({width:el.clientWidth,scroll:el.scrollWidth}));if(play==='平码')expect(dimensions.scroll).toBeGreaterThan(dimensions.width)
  await page.screenshot({path:path.resolve(`../docs/verification/local-direct-${play}-390-20261128.png`),fullPage:true})
  await panel.getByRole('button',{name:'重置',exact:true}).click();await expect(last).toHaveValue('')
 }
})

test('direct tables match retained ordinary web template and original CSS at three widths',async({page})=>{
 test.skip(baseline);const observations=[]
 for(const width of [1080,700,390])for(const play of ['平码','平特尾','平特肖']){
  await page.setViewportSize({width,height:1000});await page.goto('/login')
  await page.evaluate(async play=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Component=(await import('/src/components/DirectAmountEntry.vue')).default
   const host=document.createElement('div');host.id='direct-replay-local';host.style.cssText='position:absolute;top:0;left:0;width:100%;z-index:99999;background:white';document.body.append(host)
   Vue.createApp({render:()=>Vue.h(Component,{play,amounts:{[play==='平码'?'1':play==='平特尾'?'0':'马']:'2.50'},context:{oddsA:25,oddsB:play==='平码'?null:12,rebateRate:1,rebateRateB:play==='平码'?null:2,shareRate:5},yearZodiac:'马',ready:true})}).mount(host)
  },play)
  const local=await page.locator('#direct-replay-local .direct-entry').evaluate(directMetrics),html=await sourceDirectHtml(play)
  await page.route('**/__direct_source__/reference.html',route=>route.fulfill({contentType:'text/html',body:html}))
  await page.evaluate(()=>{const frame=document.createElement('iframe');frame.id='direct-replay-source';frame.src='/__direct_source__/reference.html';frame.style.cssText='position:absolute;top:0;left:0;width:100%;height:2000px;border:0;z-index:100000';document.body.append(frame)})
  const reference=page.frameLocator('#direct-replay-source').locator('.sales-main');await expect(reference.locator('.simple-actions')).toBeAttached()
  const source=await reference.evaluate(directMetrics),deltas=[]
  for(const[key,values]of Object.entries(source))for(const[field,value]of Object.entries(values)){const current=local[key]?.[field];if(typeof value==='number'?Math.abs(current-value)>.1:current!==value)deltas.push({element:key,field,source:value,local:current})}
  observations.push({width,play,measurements:Object.keys(source).length*9,deltas})
 }
 await fs.writeFile(path.resolve('../docs/verification/direct-entry-geometry-20261128.json'),JSON.stringify({kind:'Independent retained HTML transcription and full original CSS replay, not live source',numericTolerancePixels:.1,observations},null,2)+'\n')
 expect(observations.flatMap(row=>row.deltas)).toEqual([])
})
