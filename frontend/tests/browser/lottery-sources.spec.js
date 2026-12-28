import {test,expect} from '@playwright/test'
const { adminEntryPaths } = require('./adminEntryPaths')
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminEntryPaths()
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const entry=ADMIN_ENTRY,base='/api/admin/lottery/sources',dialog=page=>page.getByRole('dialog',{name:'开奖数据源',exact:true})
async function values(response,status=200){expect(response.status(),await response.text()).toBe(status);return (await response.json()).data}
async function login(page){await values(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(entry);await page.getByRole('button',{name:'开奖管理',exact:true}).click()}
async function open(page,market='澳门'){await page.locator('.dfh-lottery-manual').getByRole('button',{name:market,exact:true}).click();await page.getByRole('button',{name:'管理开奖数据源',exact:true}).click();await expect(dialog(page)).toBeVisible();await expect(dialog(page).getByText('正在读取数据源…')).toHaveCount(0)}
async function fill(page,name='HTTP 真实读取测试',endpoint='/macau'){
 await dialog(page).getByRole('button',{name:'添加数据源'}).click();await dialog(page).getByRole('button',{name:'181649 备用源',exact:true}).click();await dialog(page).getByLabel('名称',{exact:true}).fill(name);await dialog(page).getByLabel('接口地址',{exact:true}).fill('http://127.0.0.1:8794'+endpoint)
}
async function save(page){await dialog(page).getByRole('button',{name:'保存配置',exact:true}).click();await expect(dialog(page).locator('.source-notice')).toContainText('配置已保存')}
async function create(page,name,endpoint,market='MACAU'){
 return values(await page.request.post(base+'?lotteryCode='+market,{data:{name,endpoint:'http://127.0.0.1:8794'+endpoint,format:'UNITE49',priority:20,enabled:false,revision:0,requestId:crypto.randomUUID()}}))
}

test('source configuration and actual HTTP replay preserve business catalogue and both markets',async({page})=>{
 expect((await page.request.get(base)).status()).toBe(401);await login(page)
 const before=await values(await page.request.get('/api/admin/issues'))
 await open(page);await fill(page);await save(page)
 const row=dialog(page).locator('.source-row').filter({hasText:'HTTP 真实读取测试'});await expect(row).toContainText('已停用')
 await row.getByRole('button',{name:'测试读取',exact:true}).click();await expect(dialog(page).locator('.source-result')).toContainText('2026330');await expect(dialog(page).locator('.source-test-balls i')).toHaveCount(7)
 await expect(dialog(page).locator('.source-result')).toContainText('数据完整');await expect(dialog(page).locator('.source-history tbody tr')).toHaveCount(2)
 await row.getByRole('button',{name:'启用',exact:true}).click();await expect(row).toContainText('主源')
 await page.screenshot({path:path.resolve('../docs/verification/local-lottery-sources-desktop.png'),fullPage:true})
 await page.setViewportSize({width:390,height:844});const box=await dialog(page).boundingBox();expect(box.x).toBeGreaterThanOrEqual(-1);expect(box.x+box.width).toBeLessThanOrEqual(391)
 expect(await dialog(page).evaluate(root=>[...root.querySelectorAll('.source-row,.source-result,.source-header,.source-fields input,.source-fields select')].every(el=>{const b=el.getBoundingClientRect();return b.left>=-1&&b.right<=innerWidth+1}))).toBe(true)
 await page.screenshot({path:path.resolve('../docs/verification/local-lottery-sources-mobile.png'),fullPage:false})
 await dialog(page).getByRole('button',{name:'关闭数据源管理'}).click();await open(page,'香港');await fill(page,'香港 真实读取测试','/hongkong');await save(page)
 await dialog(page).locator('.source-row').getByRole('button',{name:'测试读取',exact:true}).click();await expect(dialog(page).locator('.source-result')).toContainText('2026125');await expect(dialog(page).locator('.source-result')).toContainText('2026-11-28')
 const after=await values(await page.request.get('/api/admin/issues'));expect(after.markets).toEqual(before.markets);expect(after.settings).toEqual(before.settings)
})

test('lost create response retries the same configuration receipt once',async({page})=>{
 await login(page);await open(page);await fill(page,'丢回执源');let committed=false
 await page.route('**/api/admin/lottery/sources?lotteryCode=MACAU',async route=>{if(route.request().method()!=='POST')return route.continue();await route.fetch();committed=true;await route.abort('failed')})
 await dialog(page).getByRole('button',{name:'保存配置',exact:true}).click();await expect.poll(()=>committed).toBe(true);await expect(dialog(page).getByRole('alert')).toContainText('保存未确认');await expect(dialog(page).getByLabel('名称',{exact:true})).toBeDisabled()
 await page.unroute('**/api/admin/lottery/sources?lotteryCode=MACAU');await dialog(page).getByRole('button',{name:'重试保存',exact:true}).click();await expect(dialog(page).locator('.source-notice')).toContainText('配置已保存')
 const rows=(await values(await page.request.get(base+'?lotteryCode=MACAU'))).sources;expect(rows.filter(row=>row.name==='丢回执源')).toHaveLength(1)
})

test('revision conflict requires explicitly reopening the current server configuration',async({page})=>{
 await login(page);const created=await create(page,'并发测试源','/macau');await open(page)
 const row=dialog(page).locator('.source-row').filter({hasText:'并发测试源'});await row.getByRole('button',{name:'编辑',exact:true}).click();await dialog(page).getByLabel('名称',{exact:true}).fill('本地未保存名字')
 const changed=await values(await page.request.put(base+'/'+created.id+'?lotteryCode=MACAU',{data:{name:'其他管理员已修改',endpoint:created.endpoint,format:created.format,priority:created.priority,enabled:created.enabled,revision:created.revision,requestId:crypto.randomUUID()}}))
 await dialog(page).getByRole('button',{name:'保存配置',exact:true}).click();await expect(dialog(page).getByRole('alert')).toContainText('数据源配置已变化');await expect(dialog(page).getByRole('button',{name:'保存配置',exact:true})).toBeDisabled()
 await dialog(page).getByRole('button',{name:'刷新记录',exact:true}).click();const current=dialog(page).locator('.source-row').filter({hasText:'其他管理员已修改'});await current.getByRole('button',{name:'编辑',exact:true}).click();await expect(dialog(page).getByLabel('名称',{exact:true})).toHaveValue(changed.name)
})

test('bad redirected and oversized responses never become valid draw snapshots',async({page})=>{
 await login(page);for(const [suffix,name] of [['/bad','坏JSON源'],['/redirect','重定向源'],['/oversize','超限源']])await create(page,name,suffix)
 await open(page)
 for(const name of ['坏JSON源','重定向源','超限源']){await dialog(page).locator('.source-row').filter({hasText:name}).getByRole('button',{name:'测试读取',exact:true}).click();await expect(dialog(page).locator('.source-result')).toContainText(name==='坏JSON源'?'数据不完整':'请求失败');await expect(dialog(page).locator('.source-test-balls')).toHaveCount(0)}
})

test('late closed market listing cannot replace the next open market',async({page})=>{
 await login(page);await create(page,'旧澳门源','/macau');await create(page,'新香港源','/hongkong','HONG_KONG');let entered=false,release;const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/admin/lottery/sources?lotteryCode=MACAU',async route=>{const response=await route.fetch();entered=true;await gate;await route.fulfill({response})})
 await page.getByRole('button',{name:'管理开奖数据源',exact:true}).click();await expect.poll(()=>entered).toBe(true);await dialog(page).getByRole('button',{name:'关闭数据源管理'}).click();await open(page,'香港');release();await expect(dialog(page).locator('.source-list')).toContainText('新香港源');await expect(dialog(page)).not.toContainText('旧澳门源')
})

test('revoked administrator session clears the native source dialog',async({page})=>{
 await login(page);await open(page);await page.request.post('/api/admin/auth/logout',{data:{}});await dialog(page).getByRole('button',{name:'刷新记录',exact:true}).click();await expect(page).toHaveURL(/login\?expired=1/);await expect(dialog(page)).toHaveCount(0)
})
