import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'

const baseline=process.env.DFH_MANUAL_FLOW_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.params strong').first()).not.toHaveText('—')
}
test('amount entry submits on the first click while combinations remain a two-step preview',async({page})=>{
 await login(page);let posts=0
 await page.route('**/api/bets/tema',route=>{if(route.request().method()==='POST')posts++;return route.continue()})
 await page.getByLabel('号码 1 金额',{exact:true}).fill('10');await page.getByRole('button',{name:'下注',exact:true}).click()
 if(baseline){await expect(page.locator('.confirm-dialog')).toBeVisible()}else await expect.poll(()=>posts).toBe(1)
 const observed={kind:'Isolated local Webman and Vue, not source runtime',postCount:posts,confirmationCount:await page.locator('.confirm-dialog').count()}
 await fs.writeFile(path.resolve(`../docs/verification/manual-flow-direct-${baseline?'before':'after'}-20261128.json`),JSON.stringify(observed,null,2)+'\n')
 if(!baseline){await expect(page.getByLabel('号码 1 金额',{exact:true})).toHaveValue('');expect(observed.confirmationCount).toBe(0)}
})
test('combination preview lists actual normal groups before any write',async({page})=>{
 await login(page);await page.getByRole('button',{name:'连码',exact:true}).click()
 for(const n of ['04','01','03','02'])await page.locator('.combination-entry .combo-selection').getByRole('button',{name:n,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('10');let posts=0
 page.on('request',request=>{if(request.method()==='POST'&&request.url().endsWith('/api/bets/manual/combination'))posts++})
 await page.getByRole('button',{name:'下注',exact:true}).click();await expect(page.locator('.confirm-dialog')).toBeVisible()
 const observed={kind:'Isolated local combination confirmation; no POST',previewRows:await page.locator('.combination-preview-list > div').count(),posts}
 await fs.writeFile(path.resolve(`../docs/verification/manual-flow-combination-${baseline?'before':'after'}-20261128.json`),JSON.stringify(observed,null,2)+'\n')
 expect(posts).toBe(0)
 if(!baseline){expect(observed.previewRows).toBe(4);await expect(page.locator('.combination-preview-list > div').first()).toContainText('01、02、03');await expect(page.locator('.combination-preview-summary')).toContainText('40.00')}
})

test('four direct amount plays record real API orders with no confirmation dialog',async({page})=>{
 test.skip(baseline,'Direct source-compatible flow after implementation')
 await login(page)
 const inputs=[['特码','号码 6 金额','/api/bets/tema'],['平码','号码 7 金额','/api/bets/manual'],['平特尾','0 金额','/api/bets/manual'],['平特肖','鼠 金额','/api/bets/manual']]
 for(const [play,input,endpoint] of inputs){
  await page.getByRole('button',{name:play,exact:true}).click();await page.getByLabel(input,{exact:true}).fill('10')
  const result=page.waitForResponse(response=>new URL(response.url()).pathname===endpoint&&response.request().method()==='POST')
  await page.getByRole('button',{name:'下注',exact:true}).click();const response=await result;expect(response.status()).toBe(201)
  const order=(await response.json()).data.order
  await expect(page.locator('.confirm-dialog')).toHaveCount(0);await expect(page.getByLabel(input,{exact:true})).toHaveValue('')
  const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+order.requestId)).json()).data
  expect(receipt.status).toBe('RECORDED');expect(receipt.order.totalAmount).toBe('10.00')
 }
})

test('large combination preview truncates only the rendered list and records all 120 groups',async({page})=>{
 test.skip(baseline,'Source first-100 preview and actual full backend expansion')
 await login(page);await page.getByRole('button',{name:'连码',exact:true}).click()
 for(let n=1;n<=10;n++)await page.locator('.combination-entry .combo-selection').getByRole('button',{name:String(n).padStart(2,'0'),exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('2.50');await page.getByRole('button',{name:'下注',exact:true}).click()
 const dialog=page.getByRole('dialog',{name:'确认组合下注',exact:true})
 await expect(dialog.locator('.combination-preview-list > div')).toHaveCount(100)
 await expect(dialog).toContainText('其余 20 注将在提交时由后端完整生成')
 await expect(dialog.locator('.combination-preview-list > div').last()).toContainText('04、09、10')
 await page.screenshot({path:path.resolve('../docs/verification/local-manual-combination-desktop-20261128.png')})
 await page.setViewportSize({width:390,height:844});const bounds=await dialog.boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390)
 await expect(dialog.getByRole('button',{name:'关闭',exact:true})).toBeFocused();await page.keyboard.press('Shift+Tab')
 await expect(dialog.getByRole('button',{name:'确认下注 300.00 元',exact:true})).toBeFocused()
 await page.screenshot({path:path.resolve('../docs/verification/local-manual-combination-mobile-20261128.png')})
 const pending=page.waitForResponse(response=>response.url().endsWith('/api/bets/manual/combination')&&response.request().method()==='POST')
 await dialog.getByRole('button',{name:'确认下注 300.00 元',exact:true}).click();const response=await pending;expect(response.status()).toBe(201)
 const order=(await response.json()).data.order;expect(order.items).toHaveLength(120);expect(order.totalAmount).toBe('300.00')
 const items=(await (await page.request.get(`/api/bets/tema/${order.id}/items`)).json()).data;expect(items).toHaveLength(120)
 await expect(dialog).toHaveCount(0)
})

test('drag, unhit, zodiac and zero tail preview match the original selection and A/B conditions',async({page})=>{
 test.skip(baseline,'Source-specific combination group and odds preview')
 await login(page);await page.getByRole('button',{name:'连码',exact:true}).click();await page.getByRole('button',{name:'拖头模式',exact:true}).click()
 await page.locator('.drag-columns>div').first().getByRole('button',{name:'04',exact:true}).click()
 for(const n of ['01','02','03'])await page.locator('.drag-columns>div').last().getByRole('button',{name:n,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('5');await page.getByRole('button',{name:'下注',exact:true}).click()
 const dialog=page.getByRole('dialog',{name:'确认组合下注',exact:true})
 await expect(dialog.locator('.combination-preview-list > div')).toHaveCount(3)
 await expect(dialog.locator('.combination-preview-source')).toContainText('胆码：04');await expect(dialog.locator('.combination-preview-list > div').first()).toContainText('01、02、04')
 await dialog.getByRole('button',{name:'返回修改',exact:true}).click();await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('5')
 await page.getByRole('button',{name:'三中二',exact:true}).click();await page.getByRole('button',{name:'普通模式',exact:true}).click()
 for(const n of ['01','02','03'])await page.locator('.combination-entry .combo-selection').getByRole('button',{name:n,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('5');await page.getByRole('button',{name:'下注',exact:true}).click()
 await expect(dialog.locator('.combination-preview-list')).toContainText('A/B 开奖判定');await page.keyboard.press('Escape')
 await page.getByRole('button',{name:'不中',exact:true}).click()
 for(const n of ['01','02','03','04'])await page.locator('.combination-entry .combo-selection').getByRole('button',{name:n,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('5');await page.getByRole('button',{name:'下注',exact:true}).click()
 await expect(dialog.locator('.combination-preview-list > div')).toHaveCount(1);await page.keyboard.press('Escape')
 await page.getByRole('button',{name:'生肖连',exact:true}).click()
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data,year=issue.zodiacConfig.yearZodiac,other=year==='鼠'?'牛':'鼠'
 for(const name of [year,other])await page.locator('.combination-entry .combo-selection').getByRole('button',{name,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('5');await page.getByRole('button',{name:'下注',exact:true}).click()
 await expect(dialog.locator('.combination-preview-list')).toContainText('B ·');await page.keyboard.press('Escape')
 await page.getByRole('button',{name:'尾数连',exact:true}).click()
 for(const name of ['0尾','1尾'])await page.locator('.tail-entry .combo-selection').getByRole('button',{name,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('5');await page.getByRole('button',{name:'下注',exact:true}).click()
 await expect(dialog.locator('.combination-preview-list')).toContainText('B ·')
})

async function calendar(page,mode='rest'){
 let calls=0
 const date=delta=>new Date(Date.now()+delta*86400000).toISOString(),past={lotteryCode:'HONG_KONG',issueNumber:'2026101',drawAt:date(-1)},future={lotteryCode:'HONG_KONG',issueNumber:'2026102',drawAt:date(1)}
 await page.route('**/api/issues?*',route=>{
  const url=new URL(route.request().url())
  if(url.searchParams.get('includeBetCount')!=='false')return route.continue()
  calls++;expect(url.searchParams.get('lotteryCode')).toBe('HONG_KONG');expect(url.searchParams.get('pageSize')).toBe('100')
  if(mode==='error')return route.fulfill({status:503,json:{code:'TEST_SCHEDULE_ERROR',message:'controlled unavailable'}})
  const items=mode==='today'?[past,{...future,drawAt:date(0)}]:mode==='unknown'?[future]:[past,future]
  return route.fulfill({json:{code:0,data:{items,total:items.length}}})
 })
 return ()=>calls
}
async function hongKong(page){await page.locator('.lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();await expect(page.locator('.lottery-tabs button.active')).toHaveText('香港');await expect(page.getByRole('button',{name:'下注',exact:true})).toBeDisabled();await expect(page.locator('.params strong').first()).not.toHaveText('—')}
const warning=page=>page.getByRole('alertdialog',{name:'香港今日休市',exact:true})
test('Hong Kong resting-day cancel preserves draft; acceptance is shared by later manual and quick input',async({page})=>{
 test.skip(baseline,'Calendar-based source warning')
 await login(page);const calls=await calendar(page);await hongKong(page);let posts=0
 page.on('request',request=>{if(request.method()==='POST'&&request.url().endsWith('/api/bets/tema'))posts++})
 await page.getByLabel('号码 8 金额',{exact:true}).fill('13');await page.getByRole('button',{name:'下注',exact:true}).click()
 await expect(warning(page)).toBeVisible();await expect(warning(page).getByRole('button',{name:'取消',exact:true})).toBeFocused();expect(posts).toBe(0)
 await page.screenshot({path:path.resolve('../docs/verification/local-hong-kong-warning-20261128.png')})
 await warning(page).getByRole('button',{name:'取消',exact:true}).click();await expect(page.getByLabel('号码 8 金额',{exact:true})).toHaveValue('13');expect(posts).toBe(0)
 await page.getByRole('button',{name:'下注',exact:true}).click();await warning(page).getByRole('button',{name:'继续录入',exact:true}).click()
 await expect(page.getByLabel('号码 8 金额',{exact:true})).toHaveValue('');expect(posts).toBe(1);const acceptedCalls=calls()
 await page.getByLabel('号码 9 金额',{exact:true}).fill('14');await page.getByRole('button',{name:'下注',exact:true}).click();await expect.poll(()=>posts).toBe(2)
 await page.getByLabel('原文录入',{exact:true}).fill('香港 特码10各15');const task=page.waitForResponse(response=>response.url().endsWith('/api/bets/quick/tasks')&&response.request().method()==='POST')
 await page.getByRole('button',{name:'快捷统计',exact:true}).click();expect((await task).status()).toBe(202)
 await expect(warning(page)).toHaveCount(0);expect(calls()).toBe(acceptedCalls)
})

for(const mode of ['today','unknown','error'])test(`Hong Kong ${mode} schedule does not invent a resting-day warning`,async({page})=>{
 test.skip(baseline,'Only a complete calendar can establish today resting')
 await login(page);const calls=await calendar(page,mode);await hongKong(page)
 await page.getByLabel('号码 11 金额',{exact:true}).fill('10');const pending=page.waitForResponse(response=>response.url().endsWith('/api/bets/tema')&&response.request().method()==='POST')
 await page.getByRole('button',{name:'下注',exact:true}).click();expect((await pending).status()).toBe(201)
 await expect(warning(page)).toHaveCount(0);expect(calls()).toBeGreaterThan(0)
})

test('quick Hong Kong warning is cancellable, mixed-MACAU preview skips it, and an account change cancels pending consent',async({page})=>{
 test.skip(baseline,'Source preview-market routing and cross-account consent')
 await login(page);const calls=await calendar(page);const raw='香港 特码12各10'
 await page.getByLabel('原文录入',{exact:true}).fill(raw);let tasks=0
 page.on('request',request=>{if(request.method()==='POST'&&request.url().endsWith('/api/bets/quick/tasks'))tasks++})
 await page.getByRole('button',{name:'快捷统计',exact:true}).click();await expect(warning(page)).toBeVisible();await page.keyboard.press('Escape')
 await expect(page.getByLabel('原文录入',{exact:true})).toHaveValue(raw);expect(tasks).toBe(0)
 await page.getByRole('button',{name:'快捷统计',exact:true}).click();await expect(warning(page)).toBeVisible()
 await page.evaluate(async()=>{const {identity,setAccount}=await import('/src/state/account.js');setAccount({...identity.account,id:'manual-flow-other-account'})})
 await expect(warning(page)).toHaveCount(0);await expect(page.getByLabel('原文录入',{exact:true})).toHaveValue('');expect(tasks).toBe(0)
 const prior=calls();await page.getByLabel('原文录入',{exact:true}).fill('澳门 特码13各10\n香港 特码14各20')
 await page.getByRole('button',{name:'快捷统计',exact:true}).click();await expect.poll(()=>tasks).toBe(1)
 await expect(warning(page)).toHaveCount(0);expect(calls()).toBe(prior)
})
