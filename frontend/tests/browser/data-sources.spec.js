import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'

const baseline=process.env.DFH_SOURCE_DIALOG_BASELINE==='true'
async function login(page){
 await page.goto('/');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49);await page.getByRole('switch',{name:'自动',exact:true}).uncheck()
}
const dialog=page=>page.getByRole('dialog',{name:'投注来源列表',exact:true})
const measure=page=>page.evaluate(()=>{
 const box=selector=>{const el=document.querySelector(selector),r=el?.getBoundingClientRect();return r?{x:r.x,y:r.y,width:r.width,height:r.height}:null}
 const mask=getComputedStyle(document.querySelector('.dc-source-dialog').parentElement)
 return {dialog:box('.dc-source-dialog'),header:box('.dc-source-dialog>header'),body:box('.dc-source-content'),table:box('.dc-source-table'),pagination:box('.dc-source-pagination'),firstRow:box('.dc-source-table tbody tr'),time:document.querySelector('.dc-source-table tbody td small')?.textContent,mask:{background:mask.backgroundColor,blur:mask.backdropFilter,padding:mask.padding},columns:[...document.querySelectorAll('.dc-source-table th')].map(el=>el.getBoundingClientRect().width)}
})
async function sourceReplay(context,viewport,body){
 const source=await context.newPage();await source.setViewportSize(viewport)
 await source.route('**/*',route=>route.abort())
 const css=await fs.readFile(path.resolve('../docs/evidence/live-assets-2026-11-27/index-DcC56Mes.css'),'utf8')
 const escape=value=>String(value??'').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('"','&quot;')
 const money=value=>value==null?'—':Number(value).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})
 const rows=body.items.map(row=>`<tr><td><b>${escape(row.issueNumber)}期</b><small>${new Intl.DateTimeFormat('zh-CN',{timeZone:'Asia/Shanghai',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}).format(new Date(row.createdAt))}</small></td><td>${escape(row.salesperson)}</td><td>${escape(row.issueNumber)}</td><td><span>${String(row.betNumber).padStart(2,'0')}</span><em>@${Number(row.odds).toFixed(2)}</em></td><td>${money(row.amount)}</td><td>${money(row.shareAmount)}</td><td>${Number(row.rebateRate).toLocaleString('zh-CN',{maximumFractionDigits:2})}%</td><td title="${escape(row.rawText)}">下注</td></tr>`).join('')
 await source.setContent(`<style>${css}</style><div class="modal-mask bet-source-mask"><section class="bet-source-dialog dc-source-dialog"><header><h2>投注列表 - 特码 / 1 / 期数 2026327</h2><button>×</button></header><div class="bet-source-body dc-source-content"><table class="bet-source-table dc-source-table"><colgroup>${['issue','account','period','bet','money','share','rebate','type'].map(name=>`<col class="source-${name}-col">`).join('')}</colgroup><thead><tr>${['期数/时间','账号','期数','下注内容@赔率','下注金额','占成金额','退水','类型'].map(label=>`<th>${label}</th>`).join('')}</tr></thead><tbody>${rows}</tbody></table><div class="bet-source-pagination dc-source-pagination"><span>第 ${body.page} / ${Math.max(1,Math.ceil(body.total/body.pageSize))} 页，共 ${body.total} 条</span><div><button>上一页</button><button>下一页</button></div></div></div></section></div>`)
 const geometry=await measure(source);await source.close();return geometry
}
for(const width of [1440,390])test(`source list geometry and timestamp at ${width}px`,async({page})=>{
 await page.setViewportSize({width,height:width===390?844:1000});await login(page)
 const response=page.waitForResponse(response=>response.url().includes('/api/data-center/play-bet-records?'))
 await page.getByRole('button',{name:'查看 1 来源',exact:true}).click();await expect(dialog(page).locator('tbody tr')).toHaveCount(10)
 const body=(await (await response).json()).data,result=await measure(page)
 const reference=await sourceReplay(page.context(),page.viewportSize(),body)
 result.reference=reference
 await fs.writeFile(path.resolve(`../docs/verification/data-sources-${width}-${baseline?'before':'after'}-20261128.json`),JSON.stringify(result,null,2)+'\n')
 if(!baseline){expect(result.time).toMatch(/^\d{2}:\d{2}:\d{2}$/);await expect(dialog(page)).toContainText('第 1 / 2 页，共 13 条');await expect(dialog(page).locator('tbody tr').first().locator('td').nth(5)).toHaveText('—')
  for(const key of ['dialog','header','body','table','pagination','firstRow'])for(const field of ['x','y','width','height'])expect(Math.abs(result[key][field]-reference[key][field]),`${width} ${key}.${field}`).toBeLessThanOrEqual(1)
  for(let i=0;i<8;i++)expect(Math.abs(result.columns[i]-reference.columns[i])).toBeLessThanOrEqual(1)
  expect(result.mask).toEqual(reference.mask)
 }
 await page.screenshot({path:path.resolve(`../docs/verification/local-data-sources-${width}-${baseline?'before':'after'}-20261128.png`)})
})

test('short desktop viewport matches the final source cascade and scrollable mask',async({page})=>{
 test.skip(baseline,'Final source mask rule overrides its earlier short-height rule')
 await page.setViewportSize({width:1440,height:560});await login(page)
 const pending=page.waitForResponse(response=>response.url().includes('/api/data-center/play-bet-records?'))
 await page.getByRole('button',{name:'查看 1 来源',exact:true}).click();await expect(dialog(page).locator('tbody tr')).toHaveCount(10)
 const data=(await (await pending).json()).data,actual=await measure(page),reference=await sourceReplay(page.context(),page.viewportSize(),data)
 expect(actual.dialog).toEqual(reference.dialog);expect(actual.mask).toEqual(reference.mask)
 await dialog(page).getByRole('button',{name:'关闭来源列表',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
})

test('source formatting preserves unknown money and full original-text tooltip',async({page})=>{
 test.skip(baseline,'Display follow-up after source alignment')
 await login(page)
 await page.route('**/api/data-center/play-bet-records?*',async route=>{
  const response=await route.fetch(),body=await response.json(),row=body.data.items[0]
  body.data={...body.data,total:1,hasMore:false,items:[{...row,createdAt:'2026-11-28T00:01:02+08:00',amount:'12345.60',odds:'600.125',rebateRate:'4.125',shareAmount:null,rawText:'完整原文 <保留> 01各12345.60'}]}
  await route.fulfill({json:body})
 })
 await page.getByRole('button',{name:'查看 1 来源',exact:true}).click()
 const row=dialog(page).locator('tbody tr').first()
 await expect(row.locator('td').first()).toHaveText('2026327期00:01:02')
 await expect(row.locator('td').nth(3).locator('em')).toHaveText('@600.13')
 await expect(row.locator('td').nth(4)).toHaveText('12,345.60');await expect(row.locator('td').nth(5)).toHaveText('—')
 await expect(row.locator('td').nth(6)).toHaveText('4.13%');await expect(row.locator('td').last()).toHaveAttribute('title','完整原文 <保留> 01各12345.60')
})

test('pagination stays inside the source body, preserves ten-row pages and returns keyboard focus',async({page})=>{
 test.skip(baseline,'Pagination and focus regression for the source structure')
 await page.setViewportSize({width:390,height:844});await login(page)
 const trigger=page.getByRole('button',{name:'查看 1 来源',exact:true});await trigger.click()
 await expect(dialog(page).locator('tbody tr')).toHaveCount(10)
 const body=dialog(page).locator('.dc-source-content')
 expect(await body.evaluate(el=>el.scrollWidth>el.clientWidth)).toBe(true)
 await dialog(page).getByRole('button',{name:'下一页',exact:true}).click()
 await expect(dialog(page).locator('tbody tr')).toHaveCount(3);await expect(dialog(page)).toContainText('第 2 / 2 页，共 13 条')
 await expect(dialog(page).getByRole('button',{name:'下一页',exact:true})).toBeDisabled()
 await dialog(page).getByRole('button',{name:'上一页',exact:true}).click();await expect(dialog(page).locator('tbody tr')).toHaveCount(10)
 await dialog(page).getByRole('button',{name:'下一页',exact:true}).focus();await page.keyboard.press('Tab')
 await expect(dialog(page).getByRole('button',{name:'关闭来源列表',exact:true})).toBeFocused()
 await page.keyboard.press('Escape');await expect(dialog(page)).toHaveCount(0);await expect(trigger).toBeFocused()
 expect(await page.evaluate(()=>document.documentElement.scrollWidth)).toBe(390)
})

test('timed-out and superseded source reads cannot replace a newer selection or account',async({page})=>{
 test.skip(baseline,'Bounded read and cancellation without business writes')
 await login(page);let release,received=false
 const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/data-center/play-bet-records?*',async route=>{
  const response=await route.fetch();if(new URL(route.request().url()).searchParams.get('selection')==='1'){received=true;await gate}
  try{await route.fulfill({response})}catch{}
 })
 await page.clock.install()
 await page.getByRole('button',{name:'查看 1 来源',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await page.clock.fastForward(15001);await expect(dialog(page).getByRole('alert')).toContainText('投注来源读取超时')
 await dialog(page).getByRole('button',{name:'关闭来源列表',exact:true}).click()
 await page.getByRole('button',{name:'查看 2 来源',exact:true}).click();await expect(dialog(page).locator('tbody tr')).toHaveCount(1)
 release();await expect(dialog(page).locator('tbody tr')).toHaveCount(1);await expect(dialog(page).locator('tbody td').nth(3)).toContainText('02')
 await page.evaluate(async()=>{const {identity,setAccount}=await import('/src/state/account.js');setAccount({...identity.account,id:'data-source-other-account'})})
 await expect(dialog(page)).toHaveCount(0);await expect(page.locator('body')).not.toHaveCSS('overflow','hidden')
})
