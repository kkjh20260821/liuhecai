import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'

const baseline=process.env.DFH_DASHBOARD_ACCESS_BASELINE==='true'
const issues=[]
test.beforeEach(({page})=>{issues.length=0;page.on('pageerror',e=>issues.push(e.message))})
test.afterEach(()=>expect(issues).toEqual([]))
async function login(page){
 await page.goto('/');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49);await page.getByRole('switch',{name:'自动',exact:true}).uncheck()
}
async function data(response){expect(response.ok(),await response.text()).toBe(true);return(await response.json()).data}
const row=(page,value)=>page.locator(`.dc-main tr[data-selection="${value}"]`)
async function omitFrequency(page){
 await page.route('**/api/data-center/snapshot?*',async route=>{
  const response=await route.fetch(),body=await response.json()
  if(body.data){body.data.frequencyAvailable=false;for(const item of body.data.rows)delete item.betCount;for(const group of body.data.groups)delete group.itemCount}
  await route.fulfill({response,json:body})
 })
}

test('omitted frequency DTO preserves actual original sources; a real restricted plan has no salesperson filter',async({page})=>{
 await omitFrequency(page)
 await login(page)
 const identity=await data(await page.request.get('/api/auth/me'))
 expect(identity.permissions).toContain('FREQUENCY_RANK');expect(identity.permissions).not.toContain('SALESPERSON_VIEW')
 const snapshot=await data(await page.request.get('/api/data-center/snapshot?lotteryCode=MACAU'))
 expect(snapshot.frequencyAvailable).toBe(true)
 const saved=snapshot.rows.find(item=>item.selection==='1')
 expect(saved).toMatchObject({amount:'13.00',averageOdds:48,hasSource:true,betCount:13})
 const records=await data(await page.request.get('/api/data-center/play-bet-records?lotteryCode=MACAU&playCode=TE_MA&selection=1&page=1&pageSize=10'))
 expect(records.total).toBe(13);expect(records.items).toHaveLength(10)
 const facts={kind:'Real purchased plan without salesperson view; controlled actual snapshot projection omits frequency fields, source endpoint stays real. New plans require frequency, so no false claim of a valid no-frequency purchase.',frequencyAvailableInControlledDTO:false,backendSourceCount:records.total,sourceButtons:await row(page,'1').getByRole('button').count(),displayedOdds:await row(page,'1').locator('td').nth(1).textContent(),frequencyButtons:await page.getByRole('button',{name:'次数',exact:true}).count(),staffInputs:await page.getByRole('combobox',{name:'搜索业务员'}).count()}
 await fs.writeFile(`../docs/verification/dashboard-access-${baseline?'before':'after'}-20261128.json`,JSON.stringify(facts,null,2)+'\n')
 if(baseline){expect(facts.sourceButtons).toBe(0);expect(facts.displayedOdds).toBe('-');return}
 expect(facts.sourceButtons).toBe(1);expect(facts.displayedOdds).toBe('48.00');expect(facts.frequencyButtons).toBe(0);expect(facts.staffInputs).toBe(0)
 await row(page,'1').getByRole('button',{name:'查看 1 来源',exact:true}).click()
 const dialog=page.getByRole('dialog',{name:'投注来源列表',exact:true})
 await expect(dialog.locator('tbody tr')).toHaveCount(10);await dialog.getByRole('button',{name:'下一页',exact:true}).click();await expect(dialog.locator('tbody tr')).toHaveCount(3)
 await dialog.press('Escape');await expect(dialog).toHaveCount(0)
 expect((await page.request.get('/api/data-center/snapshot?lotteryCode=MACAU&salespersonId=dc-person')).status()).toBe(403)
})

test('source access works across numeric, attribute and combination groups and stays absent for empty rows',async({page})=>{
 test.skip(baseline,'Functional behavior after source access repair')
 await omitFrequency(page);await login(page);await expect(row(page,'49').getByRole('button')).toHaveCount(0)
 for(const [name,selection,expected] of [['平码','49','0.30'],['平特尾','0尾','2.00'],['平特肖','马','3.00'],['连码','1,2','5.00'],['不中','1,2,3,4','4.00'],['生肖连',null,'5.00'],['尾数连','0尾,1尾','6.00']]){
  await page.getByRole('button',{name:`查看${name}汇总`,exact:true}).click();await expect(page.locator('.dc-toolbar>b')).toHaveText(name+'投注明细')
  const target=selection?row(page,selection):page.locator('.dc-main .dc-table tbody tr');await expect(target).toHaveCount(1);await expect(target.getByRole('button')).toHaveText(expected);await target.getByRole('button').click()
  const dialog=page.getByRole('dialog',{name:'投注来源列表',exact:true});await expect(dialog.locator('tbody tr').first()).toBeVisible();await dialog.press('Escape')
 }
})

test('the valid restricted purchase still supports frequency and mobile source navigation',async({page})=>{
 test.skip(baseline,'Valid real purchase without salesperson view')
 await page.setViewportSize({width:390,height:844});await login(page)
 await expect(page.getByRole('combobox',{name:'搜索业务员'})).toHaveCount(0)
 await page.getByRole('button',{name:'次数',exact:true}).click();await expect(row(page,'1').locator('td').nth(4)).toHaveText('13')
 await row(page,'1').getByRole('button').click();const dialog=page.getByRole('dialog',{name:'投注来源列表',exact:true})
 await expect(dialog.locator('tbody tr')).toHaveCount(10);await dialog.press('Escape');await expect(row(page,'1').getByRole('button')).toBeFocused()
 await page.screenshot({path:'../docs/verification/dashboard-access-mobile-20261128.png',fullPage:true})
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
})
