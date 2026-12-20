import {test,expect} from '@playwright/test'
async function setup(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 let version='old',variant='',held=false,release;const calls=[],gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/tema?*',async route=>{
  const query=new URL(route.request().url()).searchParams,index=Number(query.get('page')),market=query.get('lotteryCode');calls.push(index)
  const active=version==='new',total=market==='MACAU'?150:0
  const items=Array.from({length:Math.max(0,Math.min(50,total-(index-1)*50))},(_,i)=>({id:'money-'+((index-1)*50+i),salespersonId:'manager',salespersonName:'管理员',lotteryCode:'MACAU',issueNumber:'2026327',rawText:'原文保留 '+((index-1)*50+i),createdAt:'2026-11-28T00:00:00Z',totalAmount:'10.00',status:active?'SETTLED':'RECORDED',displayStatus:active?'SETTLED':'PENDING',winAmount:active?'470.00':null,win:active?'470.00':null}))
  if(active&&variant==='raw')items[0].rawText='不应替换原文'
  if(active&&variant==='hold'){held=true;await gate}
  if(active&&variant==='failed'){await route.fulfill({status:503,json:{message:'金额读取失败'}});return}
  try{await route.fulfill({json:{code:0,data:{items,total,visibleTotal:total,viewLimit:null,viewLimited:false,page:index,pageSize:50,hasMore:index*50<total,viewRevision:active&&variant==='revision'&&index===3?'conflict':version,summary:{amount:(total*10).toFixed(2),rebate:'0.00',win:active?'70500.00':null,settlement:active?'69000.00':null}}}})}catch{}
 })
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.order-list tbody tr')).toHaveCount(50)
 for(const count of [100,150]){await page.getByRole('button',{name:'加载更多',exact:true}).click();await expect(page.locator('.order-list tbody tr')).toHaveCount(count)}
 await page.evaluate(()=>{const owner=document.querySelector('.sales-results-scroll'),row=document.querySelector('[data-order-id="money-60"]');owner.scrollTop+=row.getBoundingClientRect().top-owner.getBoundingClientRect().top-30})
 return{calls,change:(mode='')=>{version='new';variant=mode;calls.length=0},hint:()=>page.evaluate(()=>{for(let i=0;i<10;i++)window.dispatchEvent(new Event('dafuhao:wechat-business-changed'))}),get held(){return held},release}
}
const row=(page,id)=>page.locator(`[data-order-id="money-${id}"]`)
test('notification reads visible two pages once and keeps offscreen money,selection and reading position',async({page})=>{
 const f=await setup(page);await row(page,60).getByRole('checkbox').evaluate(el=>el.click());const top=await row(page,60).evaluate(el=>el.getBoundingClientRect().top)
 f.change();await f.hint();await expect(row(page,60).locator('td.order-money').last()).toHaveText('470');expect(f.calls).toEqual([2,3])
 await expect(row(page,0)).toContainText('待结算');await expect(row(page,60).getByRole('checkbox')).toBeChecked();await expect(row(page,60)).toContainText('原文保留 60')
 expect(Math.abs(await row(page,60).evaluate(el=>el.getBoundingClientRect().top)-top)).toBeLessThanOrEqual(1)
 await expect(page.locator('.stat-strip')).toContainText('70500.00')
})
for(const mode of ['revision','raw','failed'])test(`${mode} conflicts retain visible old values`,async({page})=>{
 const f=await setup(page);f.change(mode);await f.hint();await expect(page.locator('.order-error')).toContainText(mode==='failed'?'金额读取失败':'单据内容已变化')
 await expect(row(page,60)).toContainText('待结算');await expect(row(page,50)).toContainText('原文保留 50');await expect(page.locator('.order-list tbody tr')).toHaveCount(150)
 if(mode==='failed'){f.change();await f.hint();await expect(row(page,60).locator('td.order-money').last()).toHaveText('470');await expect(page.locator('.order-error')).toHaveCount(0)}
})
test('a late financial response cannot restore the old market after switching',async({page})=>{
 const f=await setup(page);f.change('hold');await f.hint();await expect.poll(()=>f.held).toBe(true)
 await page.locator('.lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();f.release();await expect(page.locator('.order-list tbody tr')).toHaveCount(0);await expect(page.locator('.intake-empty')).toBeVisible()
})
test('a financial hint waits for the open item dialog instead of discarding the refresh',async({page})=>{
 const f=await setup(page);await row(page,60).getByRole('button',{name:'查看投注子项'}).click()
 const dialog=page.getByRole('dialog',{name:'投注子项',exact:true});await expect(dialog).toBeVisible()
 f.change();await f.hint();await page.waitForTimeout(350);expect(f.calls).toEqual([])
 await dialog.getByRole('button',{name:'关闭',exact:true}).click();await expect(row(page,60).locator('td.order-money').last()).toHaveText('470');expect(f.calls).toEqual([2,3])
})
