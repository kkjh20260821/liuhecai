import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import {playGroups,playRule,combinationCount} from '../../src/domain/plays.js'
import {sourceCombinationHtml,combinationMetrics} from './support/combination-source.mjs'
const baseline=process.env.DFH_COMBINATION_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
test('combination groups baseline and source structure',async({page})=>{
 await login(page);const observations=[]
 for(const group of ['连码','不中','生肖连']){
  await page.getByRole('button',{name:group,exact:true}).click()
  for(const mode of ['normal','drag']){
   await page.getByRole('button',{name:mode==='normal'?'普通模式':'拖头模式',exact:true}).click()
   const row={group,mode,genericPicker:await page.locator('.number-picker').count(),sourceCards:await page.locator('.combination-entry .combo-selection>button').count(),sourceDragColumns:await page.locator('.combination-entry .drag-number-column').count(),sourceZodiacCards:await page.locator('.combination-entry .drag-category-grid>button').count()}
   observations.push(row)
   await page.screenshot({path:path.resolve(`../docs/verification/local-combination-${group}-${mode}-${baseline?'before':'after'}-20261128.png`)})
   if(baseline)expect(await page.locator('.combination-entry').count()).toBe(0)
   else if(mode==='normal')expect(row.sourceCards).toBe(group==='生肖连'?12:49)
   else expect(group==='生肖连'?row.sourceZodiacCards:row.sourceDragColumns).toBe(group==='生肖连'?24:10)
  }
 }
 await fs.writeFile(path.resolve(`../docs/verification/combination-entry-${baseline?'before':'after'}-20261128.json`),JSON.stringify({kind:'Isolated local Vue/webman, not source runtime',observations},null,2)+'\n')
})

for(const group of ['连码','不中','生肖连'])test(`${group} all subplays persist normal and drag combinations with authoritative readback`,async({page})=>{
 test.skip(baseline);await login(page);await page.getByRole('button',{name:group,exact:true}).click()
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data,year=issue.zodiacConfig.yearZodiac,records=[]
 if(group==='生肖连'){
  const profile=(await (await page.request.get('/api/salespersons/manager-replenishment/current')).json()).data
  for(const row of profile.playConfigs)if(row.playCode.startsWith('XIAO_LIAN_')){row.odds=row.variantCode==='B'?12:25;row.rebateRate=row.variantCode==='B'?2:1}
  expect((await page.request.put('/api/salespersons/manager-replenishment/current',{data:{wechatName:profile.wechatName,wechatId:profile.wechatId,playConfigs:profile.playConfigs}})).ok()).toBeTruthy()
  await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(page.locator('.combo-status')).toContainText('赔率A：25')
 }
 const panel=page.locator('.combination-entry')
 for(const play of playGroups[group])for(const mode of ['normal','drag']){
  const rule=playRule(play),pool=group==='生肖连'?[year,...rule.options.filter(n=>n!==year)]:rule.options
  await panel.getByRole('button',{name:rule.single?`${rule.size}不中`:play,exact:true}).click();await panel.getByRole('button',{name:mode==='normal'?'普通模式':'拖头模式',exact:true}).click()
  const selected=mode==='normal'?pool.slice(0,rule.size+(rule.single?0:1)):[],heads=mode==='drag'?[pool[0]]:[],tails=mode==='drag'?pool.slice(1,rule.size+(rule.single?0:1)):[]
  const label=n=>group==='生肖连'?n:String(n).padStart(2,'0')
  if(mode==='normal')for(const n of selected)await panel.locator('.combo-selection').getByRole('button',{name:label(n),exact:true}).click()
  else{for(const [key,values]of [['heads',heads],['tails',tails]])for(const n of values)await panel.locator(`[data-combination-group="${key}"]`).getByRole('button',{name:label(n),exact:true}).click()}
  const count=combinationCount(play,mode,selected,heads,tails),total=(count*1.25).toFixed(2)
  await page.getByLabel('单注金额',{exact:true}).fill('1.25');await panel.getByRole('button',{name:'下注',exact:true}).click()
  const dialog=page.getByRole('dialog',{name:'确认组合下注',exact:true});await expect(dialog.locator('.combination-preview-list>div')).toHaveCount(count)
  if(group==='生肖连'){await expect(dialog.locator('.combination-preview-list')).toContainText('B · 12');if(mode==='normal')await expect(dialog.locator('.combination-preview-list')).toContainText('A · 25')}
  const pending=page.waitForResponse(r=>r.url().endsWith('/api/bets/manual/combination')&&r.request().method()==='POST')
  await dialog.getByRole('button',{name:`确认下注 ${total} 元`,exact:true}).click();const response=await pending;expect(response.status()).toBe(201)
  const order=(await response.json()).data.order;expect(order.items).toHaveLength(count);expect(order.totalAmount).toBe(total)
  const items=(await (await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data;expect(items).toHaveLength(count)
  for(const item of items){expect(item.selection).toHaveLength(rule.size);expect(item.amount).toBe('1.25');if(mode==='drag')expect(item.selection).toContain(heads[0]);if(group==='生肖连'){expect(Number(item.odds)).toBe(item.selection.includes(year)?12:25);expect(Number(item.rebateRate)).toBe(item.selection.includes(year)?2:1)}}
  const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+order.requestId)).json()).data
  expect(receipt.status).toBe('RECORDED');expect(receipt.order.totalAmount).toBe(total);expect(receipt.order.items).toHaveLength(count)
  await expect(dialog).toHaveCount(0);await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('')
  records.push({play,mode,count,total,readBack:items.length,yearZodiac:group==='生肖连'?year:null})
 }
 await fs.writeFile(path.resolve(`../docs/verification/combination-entry-records-${group}-20261128.json`),JSON.stringify({kind:'Actual isolated webman writes and readback, not source financial evidence',records},null,2)+'\n')
})

test('combination head transfer, exact unhit limit, clearing, annual mapping and mobile scrolling',async({page})=>{
 test.skip(baseline);await login(page);await page.getByRole('button',{name:'不中',exact:true}).click();const panel=page.locator('.combination-entry')
 for(let n=1;n<=5;n++)await panel.locator('.combo-selection').getByRole('button',{name:String(n).padStart(2,'0'),exact:true}).click()
 await expect(panel.locator('.combo-selection button[aria-pressed="true"]')).toHaveCount(4)
 await page.getByLabel('单注金额',{exact:true}).fill('3');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeEnabled()
 await panel.getByRole('button',{name:'拖头模式',exact:true}).click();await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('')
 const head=n=>panel.locator('[data-combination-group="heads"]').getByRole('button',{name:String(n).padStart(2,'0'),exact:true}),tail=n=>panel.locator('[data-combination-group="tails"]').getByRole('button',{name:String(n).padStart(2,'0'),exact:true})
 await tail(1).click();await head(1).click();await expect(head(1)).toHaveAttribute('aria-pressed','true');await expect(tail(1)).toHaveAttribute('aria-pressed','false')
 await head(2).click();await head(3).click();await head(4).click();await expect(head(4)).toHaveAttribute('aria-pressed','false')
 await tail(4).click();await tail(5).click();await expect(tail(5)).toHaveAttribute('aria-pressed','false');await page.getByLabel('单注金额',{exact:true}).fill('3');await expect(panel.getByRole('button',{name:'下注',exact:true})).toBeEnabled()
 await tail(1).click();await expect(head(1)).toHaveAttribute('aria-pressed','false');await expect(tail(1)).toHaveAttribute('aria-pressed','true')
 await panel.getByRole('button',{name:'5不中',exact:true}).click();await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('');await expect(panel.locator('.drag-columns button[aria-pressed="true"]')).toHaveCount(0)
 await page.getByRole('button',{name:'生肖连',exact:true}).click()
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data
 const card=panel.locator('.combo-selection').getByRole('button',{name:issue.zodiacConfig.yearZodiac,exact:true})
 await expect(card.locator('i')).toHaveText(['01','13','25','37','49']);await expect(panel.locator('.combo-status')).toContainText(`含本年：${issue.zodiacConfig.yearZodiac}`)
 await card.click();await page.getByLabel('单注金额',{exact:true}).fill('3');await panel.getByRole('button',{name:'重置',exact:true}).click();await expect(card).toHaveAttribute('aria-pressed','false');await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('')
 for(const group of ['连码','不中','生肖连'])for(const mode of ['normal','drag']){
  await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:group,exact:true}).click();await panel.getByRole('button',{name:mode==='normal'?'普通模式':'拖头模式',exact:true}).click()
  const bounds=await panel.boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390)
  const dims=await panel.evaluate(el=>({scroll:el.scrollWidth,width:el.clientWidth}));if(group!=='生肖连'&&mode==='normal')expect(dims.scroll).toBeGreaterThan(dims.width)
  if(group!=='生肖连'){
   const last=mode==='normal'?panel.locator('.combo-selection').getByRole('button',{name:'49',exact:true}):panel.locator('[data-combination-group="tails"]').getByRole('button',{name:'49',exact:true})
   await last.click();await expect(last).toHaveAttribute('aria-pressed','true')
  }
  await page.screenshot({path:path.resolve(`../docs/verification/local-combination-${group}-${mode}-390-20261128.png`),fullPage:true})
 }
})

test('three combination groups match retained template and original CSS replay',async({page})=>{
 test.skip(baseline);const observations=[]
 for(const width of [1080,700,390])for(const group of ['连码','不中','生肖连'])for(const mode of ['normal','drag']){
  await page.setViewportSize({width,height:1000});await page.goto('/login')
  await page.evaluate(async({group,mode,plays})=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Component=(await import('/src/components/CombinationEntry.vue')).default
   const category=group==='生肖连',single=group==='不中',host=document.createElement('div');host.id='combination-replay-local';host.style.cssText='position:absolute;top:0;left:0;width:100%;z-index:99999;background:white';document.body.append(host)
   Vue.createApp({render:()=>Vue.h(Component,{group,play:plays[0],plays,size:single?4:category?2:3,mode,selected:category?['马','鼠','牛']:[1,2,3,4],heads:category?['马']:[1],tails:category?['鼠','牛','虎']:[2,3,4],amount:'5',context:category?{oddsA:25,oddsB:12,rebateRate:1,rebateRateB:2,shareRate:5}:{oddsA:600,oddsB:null,rebateRate:8,shareRate:5},count:group==='连码'&&mode==='normal'?4:3,ready:true,yearZodiac:'马'})}).mount(host)
  },{group,mode,plays:playGroups[group]})
  const local=await page.locator('#combination-replay-local .combination-entry').evaluate(combinationMetrics),html=await sourceCombinationHtml(group,mode)
  await page.route('**/__combination_source__/reference.html',route=>route.fulfill({contentType:'text/html',body:html}))
  await page.evaluate(()=>{const frame=document.createElement('iframe');frame.id='combination-replay-source';frame.src='/__combination_source__/reference.html';frame.style.cssText='position:absolute;top:0;left:0;width:100%;height:3500px;border:0;z-index:100000';document.body.append(frame)})
  const reference=page.frameLocator('#combination-replay-source').locator('.sales-main');await expect(reference.locator('.combo-footer')).toBeAttached()
  const source=await reference.evaluate(combinationMetrics),deltas=[]
  for(const[key,values]of Object.entries(source))for(const[field,value]of Object.entries(values)){const current=local[key]?.[field];if(typeof value==='number'?Math.abs(current-value)>.1:current!==value)deltas.push({element:key,field,source:value,local:current})}
  observations.push({width,group,mode,measurements:Object.keys(source).length*7,deltas})
 }
 await fs.writeFile(path.resolve('../docs/verification/combination-entry-geometry-20261128.json'),JSON.stringify({kind:'Retained template HTML transcription and original full CSS replay, not live source',numericTolerancePixels:.1,observations},null,2)+'\n')
 expect(observations.flatMap(row=>row.deltas)).toEqual([])
})
