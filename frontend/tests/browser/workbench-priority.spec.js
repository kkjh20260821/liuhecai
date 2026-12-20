import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
const baseline=process.env.DFH_PRIORITY_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 let version='before',count=500,mode='',hold,release,held=false;const calls=[]
 await page.route('**/api/bets/tema?*',async route=>{
  const params=new URL(route.request().url()).searchParams,p=Number(params.get('page')||1)
  calls.push({page:p,version})
  const total=count,items=Array.from({length:Math.max(0,Math.min(50,total-(p-1)*50))},(_,i)=>({id:'priority-'+((p-1)*50+i),lotteryCode:'MACAU',issueNumber:'2026327',salespersonId:'manager',salespersonName:'管理员',createdAt:'2026-11-28T00:00:00Z',rawText:`优先读取 ${(p-1)*50+i} ${version} 特码01各10`,status:'RECORDED',totalAmount:'10.00',rebateAmount:'0.00',winAmount:null}))
  const result={items,total,visibleTotal:total,viewLimit:null,viewLimited:false,summary:{amount:(total*10).toFixed(2),rebate:'0.00',win:null,settlement:null},page:p,pageSize:50,hasMore:p*50<total,viewRevision:version}
  if(version==='after'&&p===1){
   if(mode==='revision')result.viewRevision='conflicting'
   if(mode==='summary')result.summary.amount='1.00'
   if(mode==='hold'){held=true;await hold}
   if(mode==='network'){await route.fulfill({status:503,json:{code:'FIXTURE_READ_FAILED',message:'隔离读取失败'}});return}
  }
  try{await route.fulfill({json:{code:0,data:result}})}catch{}
 })
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.order-list tbody tr')).toHaveCount(50)
 for(let p=2;p<=10;p++){await page.getByRole('button',{name:'加载更多',exact:true}).click();await expect(page.locator('.order-list tbody tr')).toHaveCount(p*50)}
 await page.evaluate(()=>{const viewport=document.querySelector('.sales-results-scroll'),row=document.querySelector('[data-order-id="priority-455"]');viewport.scrollTop+=row.getBoundingClientRect().top-viewport.getBoundingClientRect().top-30})
 return{calls,change:(kind='')=>{version='after';mode=kind;calls.length=0;if(kind==='hold')hold=new Promise(resolve=>release=resolve)},shrink:()=>{count=60;version='shrunk';calls.length=0},get held(){return held},release:()=>release?.()}
}
test('quiet refresh reads the visible ninth-page batch first and retains natural row order and its reading position',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));const fixture=await login(page)
 const top=await page.locator('[data-order-id="priority-455"]').evaluate(row=>row.getBoundingClientRect().top)
 fixture.change();await page.getByRole('switch',{name:'自动刷新单据',exact:true}).evaluate(element=>element.click());await expect.poll(()=>fixture.calls.length).toBeGreaterThanOrEqual(baseline?1:2)
 const first=fixture.calls[0].page
 await expect.poll(()=>fixture.calls.length).toBeGreaterThanOrEqual(10)
 const evidence={kind:'Controlled500-row10page local read DTO, no source runtime or business writes',firstPage:first,requestPages:fixture.calls.slice(0,10).map(r=>r.page),anchorDelta:await page.locator('[data-order-id="priority-455"]').evaluate(row=>row.getBoundingClientRect().top)-top,rows:await page.locator('.order-list tbody tr').count()}
 await fs.writeFile(`../docs/verification/workbench-priority-${baseline?'before':'after'}-20261128.json`,JSON.stringify(evidence,null,2)+'\n')
 expect(first).toBe(baseline?1:9)
 if(!baseline){expect(evidence.requestPages.slice(0,2).sort((a,b)=>a-b)).toEqual([9,10]);expect(Math.abs(evidence.anchorDelta)).toBeLessThanOrEqual(1);expect(await page.locator('.order-list tbody tr').first().getAttribute('data-order-id')).toBe('priority-0');expect(await page.locator('.order-list tbody tr').last().getAttribute('data-order-id')).toBe('priority-499');await expect(page.locator('[data-order-id="priority-455"]')).toContainText('after')}
 expect(errors).toEqual([])
})
for(const mode of ['revision','summary','network'])test(`a ${mode} failure in a later batch preserves the previous complete table and totals`,async({page})=>{
 test.skip(baseline,'Failed batch isolation')
 const fixture=await login(page);fixture.change(mode);await page.getByRole('switch',{name:'自动刷新单据',exact:true}).evaluate(element=>element.click())
 await expect.poll(()=>fixture.calls.length).toBeGreaterThanOrEqual(6)
 if(mode==='network')await expect(page.locator('.order-list').getByRole('alert').first()).toContainText('隔离读取失败')
 await page.waitForTimeout(200)
 await page.getByRole('switch',{name:'自动刷新单据',exact:true}).evaluate(element=>element.click())
 await expect(page.locator('.order-list tbody tr')).toHaveCount(500);await expect(page.locator('[data-order-id="priority-455"]')).toContainText('before');await expect(page.locator('.stat-strip')).toContainText('5000.00')
})
test('turning automatic refresh off while a later page waits prevents the late snapshot from applying',async({page})=>{
 test.skip(baseline,'Quiet response permission guard')
 const fixture=await login(page);fixture.change('hold');await page.getByRole('switch',{name:'自动刷新单据',exact:true}).evaluate(element=>element.click());await expect.poll(()=>fixture.held).toBe(true)
 await page.getByRole('switch',{name:'自动刷新单据',exact:true}).evaluate(element=>element.click());fixture.release();await page.waitForTimeout(300)
 await expect(page.locator('[data-order-id="priority-455"]')).toContainText('before');await expect(page.locator('.order-list tbody tr')).toHaveCount(500)
})
test('a shrunk snapshot drops old far-page rows and retains only the complete new pages',async({page})=>{
 test.skip(baseline,'Post-change clamped refresh')
 const fixture=await login(page);fixture.shrink();await page.getByRole('switch',{name:'自动刷新单据',exact:true}).evaluate(element=>element.click())
 await expect(page.locator('.order-list tbody tr')).toHaveCount(60,{timeout:15000});await expect(page.locator('.table-footer')).toContainText('已加载 60 / 60')
 await expect(page.locator('[data-order-id="priority-455"]')).toHaveCount(0);await expect(page.locator('.stat-strip')).toContainText('600.00')
})
