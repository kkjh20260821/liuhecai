import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/lottery/opening-times/',form=page=>page.locator('.admin-opening-times'),modal=page=>page.getByRole('dialog',{name:'确认统一澳门开盘时间',exact:true})
async function data(r,status=200){expect(r.status(),await r.text()).toBe(status);return (await r.json()).data}
async function login(page,org=false){await data(await page.request.post('/api/admin/auth/login',{data:{username:org?'opening_org':'admin@example.test',password:org?'ChangeOrg_12345':'ChangeAdmin_12345'}}));await page.goto(ADMIN_ENTRY);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(form(page).getByLabel('统一每日开盘时间')).toBeEnabled()}
async function prepare(page,time){await form(page).getByLabel('统一每日开盘时间').fill(time);await form(page).getByRole('button',{name:'预览影响范围',exact:true}).click();await expect(modal(page)).toBeVisible()}

test('organization preview confirmation updates actual descendants and preserves independent Hong Kong override',async({page})=>{
 await login(page,true);await prepare(page,'21:22:33');await expect(modal(page)).toContainText('共 3 个账户');await expect(modal(page)).toContainText('自己及全部下级')
 await page.screenshot({path:path.resolve('../docs/verification/local-opening-times-desktop.png'),fullPage:true})
 await modal(page).getByRole('button',{name:'确认统一',exact:true}).click();await expect(modal(page)).toHaveCount(0);await expect(form(page).getByRole('status')).toContainText('已统一 3 个账户')
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'child@example.test',password:'ChangeChild_12345'}}))
 const child=await data(await page.request.get('/api/issue-settings/MACAU'));expect(child.openTime).toBe('21:22:33');expect(child.source).toBe('ORGANIZATION')
 await page.locator('.dfh-lottery-manual').getByRole('button',{name:'香港',exact:true}).click();await expect(form(page).getByLabel('统一每日开盘时间')).toBeEnabled();await form(page).getByLabel('统一每日开盘时间').fill('20:11:10');await form(page).getByRole('button',{name:'预览影响范围',exact:true}).click()
 const hk=page.getByRole('dialog',{name:'确认统一香港开盘时间',exact:true});await expect(hk).toBeVisible();await hk.getByRole('button',{name:'确认统一',exact:true}).click();await expect(hk).toHaveCount(0)
 expect((await data(await page.request.get('/api/issue-settings/HONG_KONG'))).openTime).toBe('20:11:10');expect((await data(await page.request.get('/api/issue-settings/MACAU'))).openTime).toBe('21:22:33')
})

test('platform preview includes all accounts and cancellation performs no write on narrow layout',async({page})=>{
 await login(page);const before=await data(await page.request.get(base+'MACAU'));await page.setViewportSize({width:390,height:844});await prepare(page,'15:16:17');await expect(modal(page)).toContainText('共 5 个账户');await expect(modal(page)).toContainText('全平台账户')
 const box=await modal(page).boundingBox();expect(box.x).toBeGreaterThanOrEqual(0);expect(box.x+box.width).toBeLessThanOrEqual(391);expect(box.height).toBeLessThanOrEqual(813)
 await page.screenshot({path:path.resolve('../docs/verification/local-opening-times-mobile.png'),fullPage:true});await modal(page).getByRole('button',{name:'取消',exact:true}).click();expect(await data(await page.request.get(base+'MACAU'))).toEqual(before)
})

test('changed personal setting invalidates preview and requires an explicit new preview',async({page})=>{
 await login(page,true);await prepare(page,'18:45:01')
 await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'child@example.test',password:'ChangeChild_12345'}}));await data(await page.request.put('/api/issue-settings/MACAU',{data:{openTime:'19:00:02'}}))
 await modal(page).getByRole('button',{name:'确认统一',exact:true}).click();await expect(modal(page)).toHaveCount(0);await expect(form(page).getByRole('alert')).toContainText('重新预览');expect((await data(await page.request.get('/api/issue-settings/MACAU'))).openTime).toBe('19:00:02')
 await form(page).getByRole('button',{name:'预览影响范围',exact:true}).click();await expect(modal(page)).toBeVisible();await modal(page).getByRole('button',{name:'确认统一',exact:true}).click();await expect(modal(page)).toHaveCount(0);expect((await data(await page.request.get('/api/issue-settings/MACAU'))).openTime).toBe('18:45:01')
})

test('lost confirmation response uses original token receipt without applying batch twice',async({page})=>{
 await login(page,true);const p=await data(await page.request.get(base+'MACAU/preview?openTime=18:12:13'));const body={openTime:p.openTime,previewToken:p.previewToken}
 const first=await data(await page.request.put(base+'MACAU',{data:body}));const again=await data(await page.request.put(base+'MACAU',{data:body}));expect(again).toEqual(first)
 await data(await page.request.put(base+'MACAU',{data:{...body,openTime:'19:00:00'}}),409);await data(await page.request.get(base+'MACAU/preview?openTime=18:12:13&ownerId=outside'),422)
})

test('revoked session clears pending preview and its sensitive controls',async({page})=>{
 await login(page,true);await prepare(page,'18:01:02');await page.request.post('/api/admin/auth/logout',{data:{}});await modal(page).getByRole('button',{name:'确认统一',exact:true}).click();await expect(page).toHaveURL(/login\?expired=1/);await expect(modal(page)).toHaveCount(0)
})
