import { test, expect } from '@playwright/test'
import { readFile, readdir } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { resolve } from 'node:path'

const backend=resolve('../backend')
async function login(page){
  await page.goto('/bet-details')
  await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345')
  await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page).toHaveURL('/bet-details')
  await expect(page.locator('tr[data-order-id]')).toHaveCount(3)
}
async function data(response){expect(response.status(),await response.text()).toBe(200);return (await response.json()).data}
async function bindCap(page,limit){
  const token=(await page.context().cookies()).find(cookie=>cookie.name==='dfh_session')?.value
  expect(token).toBeTruthy();const hash='sha256:'+createHash('sha256').update(token).digest('hex')
  const matches=[]
  for(const name of await readdir(resolve(backend,'runtime'))){
    if(!/^verification-browser-order-view-limit-[\w-]+\.json$/.test(name))continue
    const path=resolve(backend,'runtime',name),state=JSON.parse(await readFile(path,'utf8'))
    if(state.sessions?.[hash])matches.push(path)
  }
  expect(matches).toHaveLength(1)
  const code=`require 'scripts/bootstrap.php';require 'scripts/order-view-limit-fixture.php';
    if(!str_starts_with(basename($argv[1]),'verification-browser-order-view-limit-'))throw new RuntimeException('Not a verification fixture');
    $store=new app\\support\\JsonStore($argv[1]);if(!isset($store->read()['sessions'][$argv[2]]))throw new RuntimeException('Wrong fixture session');
    $store->update(fn($s)=>view_limit_bind($s,'demo-account',(int)$argv[3],'browser-'.$argv[3]));`
  execFileSync('php',['-r',code,matches[0],hash,String(limit)],{cwd:backend,windowsHide:true})
}
test('real purchased cap is shared before filtering and keeps full summary',async({page})=>{
  await login(page)
  expect(await page.locator('tr[data-order-id]').evaluateAll(rows=>rows.map(row=>row.dataset.orderId))).toEqual(['export_order_6','export_order_5','export_order_4'])
  await expect(page.locator('.order-view-limit')).toContainText('最多查看最新 3 条')
  await expect(page.locator('.stat-strip')).toContainText('60.00')
  expect((await data(await page.request.get('/api/account/membership'))).rankingLimit).toBe(3)
  await page.screenshot({path:resolve('../docs/verification/local-order-view-limit-desktop.png'),fullPage:true})
  await page.getByLabel('业务员范围',{exact:true}).selectOption('1');await page.getByRole('button',{name:'应用筛选',exact:true}).click()
  await expect(page.locator('tr[data-order-id]')).toHaveCount(1)
  await expect(page.locator('tr[data-order-id]')).toHaveAttribute('data-order-id','export_order_5')
  await expect(page.locator('.stat-strip')).toContainText('30.00')
  const hidden=await page.request.get('/api/bets/tema?lotteryCode=MACAU&keyword='+encodeURIComponent('窗口样本 1'))
  expect(await data(hidden)).toMatchObject({items:[],total:1,visibleTotal:0,viewLimited:true,summary:{amount:'10.00'}})
  const direct=await page.request.post('/api/account/order-exports',{data:{exportType:'TABLE',orderIds:['export_order_1'],requestId:'browser-hidden-export'}})
  expect(direct.status()).toBe(403);expect((await direct.json()).code).toBe('ORDER_VIEW_LIMIT_EXCEEDED')
  expect((await page.request.get('/api/bets/tema/export_order_1/items')).status()).toBe(403)
  expect((await page.request.get('/api/bets/tema/export_order_5/items')).status()).toBe(200)
  await page.setViewportSize({width:390,height:844})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
  await page.screenshot({path:resolve('../docs/verification/local-order-view-limit-mobile.png'),fullPage:true})
})
test('downgrade clears selected old rows even while normal polling is paused',async({page})=>{
  await login(page)
  const before=await data(await page.request.get('/api/bets/tema?lotteryCode=MACAU'))
  await page.getByLabel('选择订单 export_order_5',{exact:true}).check()
  await bindCap(page,1)
  await expect(page.locator('tr[data-order-id]')).toHaveCount(1,{timeout:15000})
  await expect(page.locator('tr[data-order-id]')).toHaveAttribute('data-order-id','export_order_6')
  await expect(page.locator('.order-view-limit')).toContainText('最多查看最新 1 条')
  await expect(page.locator('tr[data-order-id] input[type=checkbox]:checked')).toHaveCount(0)
  await expect(page.locator('.stat-strip')).toContainText('60.00')
  const old=await page.request.post('/api/account/order-exports',{data:{exportType:'TABLE',orderIds:['export_order_6'],requestId:'browser-stale-view-export',context:{lotteryCode:'MACAU'},expectedViewRevision:before.viewRevision}})
  expect(old.status()).toBe(409);expect((await old.json()).code).toBe('EXPORT_VIEW_CHANGED')
  const images=await data(await page.request.get('/api/bets/tema/image-export?lotteryCode=MACAU&variant=simple'))
  expect(images.rows.map(row=>row.id)).toEqual(['export_order_6'])
  await page.goto('/subscription')
  await expect(page.locator('.subscription-quota')).toContainText('1 条')
})
