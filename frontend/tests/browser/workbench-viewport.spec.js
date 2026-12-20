import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'

const baseline=process.env.DFH_SCROLL_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 let items=Array.from({length:50},(_,index)=>({id:'viewport-'+index,lotteryCode:'MACAU',issueNumber:'2026327',salespersonId:'manager',salespersonName:'管理员',salesperson:'管理员',
  createdAt:'2026-11-28T00:00:00Z',rawText:`滚动核对 ${index} 特码01 02 03各10；`+'保留完整原文以便检查阅读位置。'.repeat(index%3+2),status:'RECORDED',displayStatus:'PENDING',totalAmount:'30.00',amount:'30.00',rebate:'1.20',rebateAmount:'1.20',win:null}))
 await page.route('**/api/bets/tema?*',route=>route.fulfill({json:{code:'0',data:{items,total:items.length,visibleTotal:items.length,summary:{amount:'1500.00',rebate:'60.00',win:null,settlement:null},page:1,hasMore:false,viewRevision:'viewport-fixture-'+items.map(row=>row.id).join('-')}}}))
 // This controlled order list must expose its own change stamp, not the unrelated empty server fixture's stamp.
 await page.route('**/api/bets/workbench-read/orders?*',async route=>{const response=await route.fetch(),body=await response.json();body.data.revision='viewport-fixture-'+items.map(row=>row.id).join('-');await route.fulfill({response,json:body})})
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.order-list tbody tr')).toHaveCount(50)
 return {prepend:()=>{items=[{...items[0],id:'viewport-new'},...items.slice(0,-1)]},remove:id=>{items=items.filter(row=>row.id!==id)}}
}
async function anchor(page){return page.evaluate(()=>{
 const viewport=document.querySelector('.sales-results-scroll'),table=document.querySelector('.order-list .table-scroll'),bounds=viewport.getBoundingClientRect()
 const row=[...table.querySelectorAll('tbody tr')].find(row=>row.getBoundingClientRect().bottom>bounds.top&&row.getBoundingClientRect().top<bounds.bottom)
 return {id:row?.dataset.orderId,top:row?.getBoundingClientRect().top,scrollTop:viewport.scrollTop,tableWidth:table.scrollWidth,viewportWidth:table.clientWidth}
})}

test('zoom keeps the current visible order row at the same reading position',async({page})=>{
 await page.setViewportSize({width:1100,height:850});await login(page)
 await page.evaluate(()=>{const viewport=document.querySelector('.sales-results-scroll'),row=document.querySelector('[data-order-id="viewport-18"]');viewport.scrollTop+=row.getBoundingClientRect().top-viewport.getBoundingClientRect().top-25})
 const before=await anchor(page);expect(before.id).toBeTruthy();await page.getByRole('button',{name:'放大表格',exact:true}).click()
 await expect(page.getByRole('button',{name:'恢复表格默认比例'})).toHaveText('110%')
 const after=await page.locator(`[data-order-id="${before.id}"]`).evaluate(row=>row.getBoundingClientRect().top)
 const evidence={kind:'Isolated local DOM geometry with injected fifty-row read DTO; no source runtime or bet writes',before,after,delta:after-before.top,scrollbarCount:await page.locator('.tema-viewport-scrollbar').count()}
 await fs.writeFile(path.resolve(`../docs/verification/workbench-viewport-${baseline?'before':'after'}-20261128.json`),JSON.stringify(evidence,null,2)+'\n')
 if(!baseline){expect(Math.abs(evidence.delta)).toBeLessThanOrEqual(1);await page.screenshot({path:path.resolve('../docs/verification/local-workbench-viewport-desktop-20261128.png')})}
})

test('desktop overflow scrollbar synchronizes both directions and disappears for mobile and other plays',async({page})=>{
 test.skip(baseline,'Baseline records the missing behavior without asserting a future implementation')
 await page.setViewportSize({width:980,height:850});await login(page)
 const scroll=page.locator('.sales-results-scroll'),table=page.locator('.order-list .table-scroll'),bar=page.getByRole('region',{name:'统计明细横向滚动条，可左右滚动',exact:true})
 await scroll.evaluate(el=>el.scrollTop=document.querySelector('[data-order-id="viewport-12"]').offsetTop)
 await page.getByRole('button',{name:'放大表格',exact:true}).click();await page.getByRole('button',{name:'放大表格',exact:true}).click()
 await expect(bar).toBeVisible();const dimensions=await table.evaluate(el=>({width:el.clientWidth,content:el.scrollWidth}));expect(dimensions.content).toBeGreaterThan(dimensions.width+1)
 await bar.evaluate(el=>{el.scrollLeft=el.scrollWidth-el.clientWidth;el.dispatchEvent(new Event('scroll'))})
 await expect.poll(()=>table.evaluate(el=>el.scrollLeft)).toBeGreaterThan(0)
 await table.evaluate(el=>{el.scrollLeft=0;el.dispatchEvent(new Event('scroll'))});await expect.poll(()=>bar.evaluate(el=>el.scrollLeft)).toBe(0)
 const positions=await page.evaluate(()=>{const bar=document.querySelector('.tema-viewport-scrollbar').getBoundingClientRect(),table=document.querySelector('.order-list .table-scroll').getBoundingClientRect(),scroll=document.querySelector('.sales-results-scroll').getBoundingClientRect();return {barLeft:bar.left,tableLeft:table.left,barBottom:bar.bottom,scrollBottom:scroll.bottom}})
 expect(Math.abs(positions.barLeft-positions.tableLeft)).toBeLessThanOrEqual(1);expect(positions.barBottom-positions.scrollBottom).toBeLessThanOrEqual(19)
 await page.setViewportSize({width:390,height:844});await expect(bar).toBeHidden();expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
 await page.setViewportSize({width:980,height:850});await expect(bar).toBeVisible();await page.getByRole('button',{name:'平码',exact:true}).click();await expect(bar).toBeHidden()
})

test('same-scope quiet refresh retains the visible surviving row and cleans the scrollbar on navigation',async({page})=>{
 test.skip(baseline,'Post-change refresh behavior')
 const errors=[];page.on('pageerror',error=>errors.push(error.message))
 await page.setViewportSize({width:1100,height:850});const fixture=await login(page)
 const automatic=page.getByRole('switch',{name:'自动刷新单据',exact:true});await automatic.check()
 await page.evaluate(()=>{const viewport=document.querySelector('.sales-results-scroll'),row=document.querySelector('[data-order-id="viewport-18"]');viewport.scrollTop+=row.getBoundingClientRect().top-viewport.getBoundingClientRect().top-25})
 const original=await anchor(page)
 fixture.prepend();await expect(page.locator('[data-order-id="viewport-new"]')).toHaveCount(1,{timeout:15000})
 expect(Math.abs(await page.locator(`[data-order-id="${original.id}"]`).evaluate(row=>row.getBoundingClientRect().top)-original.top)).toBeLessThanOrEqual(1)
 const survivor=await page.locator(`[data-order-id="${original.id}"]`).evaluate(row=>({id:row.nextElementSibling.dataset.orderId,top:row.nextElementSibling.getBoundingClientRect().top}))
 fixture.remove(original.id);await expect(page.locator(`[data-order-id="${original.id}"]`)).toHaveCount(0,{timeout:15000})
 expect(Math.abs(await page.locator(`[data-order-id="${survivor.id}"]`).evaluate(row=>row.getBoundingClientRect().top)-survivor.top)).toBeLessThanOrEqual(1)
 await page.goto('/bet-details');await expect(page.locator('.statistics-orders')).toBeVisible();await expect(page.locator('.tema-viewport-scrollbar')).toHaveCount(0)
 expect(errors).toEqual([])
})
