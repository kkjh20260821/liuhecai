import { test, expect } from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'
import { createHash } from 'node:crypto'

async function login(page, target='/download') {
  await page.goto(target)
  await page.getByLabel(target.includes('mobile=1') ? '入口验证内容' : 'access', { exact:true }).fill('local-demo-gate')
  await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('账号',{exact:true}).fill('demo@example.test')
  await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345')
  await page.getByRole('button',{name:'登录',exact:true}).click()
  await expect(page).toHaveURL(target)
}
test('private release download returns its exact archive and handles missing releases', async ({page,request})=>{
  expect((await request.get('/api/client-downloads')).status()).toBe(401)
  expect((await request.get('/api/client-downloads/windows/portable')).status()).toBe(401)
  await login(page)
  await expect(page.locator('.topbar')).toHaveCount(0)
  await expect(page.locator('.issue-strip')).toHaveCount(0)
  await expect(page.getByRole('button',{name:'下载安装版',exact:true})).toBeDisabled()
  await expect(page.getByRole('link',{name:'下载免安装版',exact:true})).toBeVisible()
  const manifest=await (await page.request.get('/api/client-downloads')).json()
  expect(manifest.data.releases.filter(r=>r.available).map(r=>r.id)).toEqual(['windows/portable'])
  const windowsMetadata=await (await page.request.get('/api/client-downloads/windows')).json()
  expect(windowsMetadata.data.portable).toMatchObject({name:'verification-portable.zip',version:'0.0.0-test'})
  expect(windowsMetadata.data.portable.sha512).toBe(createHash('sha512').update(Buffer.from('UEsFBgAAAAAAAAAAAAAAAAAAAAAAAA==','base64')).digest('base64'))
  const response=await page.request.get('/api/client-downloads/windows/portable')
  expect(response.status()).toBe(200)
  expect(response.headers()['content-disposition']).toContain('verification-portable.zip')
  expect(response.headers()['cache-control']).toContain('no-store')
  expect(response.headers()['x-content-type-options']).toBe('nosniff')
  const expected=Buffer.from('UEsFBgAAAAAAAAAAAAAAAAAAAAAAAA==','base64')
  expect(await response.body()).toEqual(expected)
  await page.route('**/api/client-downloads/windows',route=>route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({code:'UNAVAILABLE',message:'测试预检失败',data:null})}),{times:1})
  await page.getByRole('link',{name:'下载免安装版',exact:true}).click()
  await expect(page.locator('.client-error')).toContainText('测试预检失败')
  await expect(page).toHaveURL('/download')
  const downloaded=page.waitForEvent('download')
  await page.getByRole('link',{name:'下载免安装版',exact:true}).click()
  const file=await downloaded
  expect(await fs.readFile(await file.path())).toEqual(expected)
  expect(file.suggestedFilename()).toBe('verification-portable.zip')
  expect((await page.request.get('/api/client-downloads/windows/setup')).status()).toBe(404)
  expect((await page.request.get('/api/client-downloads/android/apk')).status()).toBe(404)
  expect((await page.request.get('/api/client-downloads/unknown')).status()).toBe(404)
  expect((await page.request.post('/api/client-downloads/windows/portable')).status()).toBe(405)
  expect((await page.request.get('http://127.0.0.1:8789/storage/client-releases/manifest.json')).status()).toBe(404)
  await page.screenshot({path:path.resolve('../docs/verification/local-download-desktop.png'),fullPage:true})
  await page.getByRole('link',{name:'返回业务系统',exact:true}).click()
  await expect(page).toHaveURL('/')
})

test('tutorial routes preserve mobile mode; release load failure can retry', async ({page})=>{
  const errors=[];page.on('pageerror',e=>errors.push(e.message))
  await login(page,'/tutorials?mobile=1')
  await expect(page.getByRole('heading',{name:'教程中心',exact:true})).toBeVisible()
  await expect(page.locator('.issue-strip')).toHaveCount(0)
  await expect(page.locator('.help-steps article')).toHaveCount(4)
  await expect(page.locator('.help-steps article').nth(2)).toContainText('开奖后查看系统自动结算数据')
  await expect(page.locator('.help-steps article').nth(3)).toContainText('从设置菜单给直属下级充值')
  await page.screenshot({path:path.resolve('../docs/verification/local-tutorials-desktop.png'),fullPage:true})
  for (const [label,target,index] of [['进入业务员','/sales',0],['进入业务员','/sales',1],['进入统计明细','/bet-details',0],['进入邀请奖励','/rewards',0]]) {
    await page.getByRole('link',{name:label,exact:true}).nth(index).click()
    await expect(page).toHaveURL(`${target}?mobile=1`)
    await page.goto('/tutorials?mobile=1')
  }
  await page.setViewportSize({width:390,height:844})
  await expect(page.locator('.help-steps article')).toHaveCount(4)
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
  await page.screenshot({path:path.resolve('../docs/verification/local-tutorials-mobile.png'),fullPage:true})
  await page.route('**/api/client-downloads',route=>route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({code:'UNAVAILABLE',message:'测试重试',data:null})}),{times:1})
  await page.goto('/download?mobile=1')
  await expect(page.getByRole('alert')).toContainText('测试重试')
  await page.getByRole('button',{name:'重试',exact:true}).click()
  await expect(page.getByRole('link',{name:'下载免安装版',exact:true})).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
  await expect(page.locator('.client-actions')).toHaveCSS('flex-direction','column')
  await expect(page.locator('.client-platforms')).toHaveCSS('grid-template-columns','360px')
  await expect(page.locator('.client-feature-grid')).toHaveCSS('grid-template-columns','360px')
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
  await page.screenshot({path:path.resolve('../docs/verification/local-download-mobile.png'),fullPage:true})
  await page.getByRole('link',{name:'返回业务系统',exact:true}).click()
  await expect(page).toHaveURL('/?mobile=1')
  expect(errors).toEqual([])
})

test('tutorial source layout retains its columns and card positions across four measured widths', async ({page})=>{
  const source=JSON.parse(await fs.readFile(path.resolve('../docs/evidence/tutorial-layout-source-20261127.json'),'utf8'))
  await login(page,'/tutorials')
  const selectors={head:'.help-heading',icon:'.help-heading>span',title:'.help-heading h1',subtitle:'.help-heading p',grid:'.help-tutorial',intro:'.help-intro',introTitle:'.help-intro h2',steps:'.help-steps',card:'.help-steps article',number:'.help-step-number',cardIcon:'.help-steps article>i',cardSvg:'.help-steps article>i svg',category:'.help-steps small',cardTitle:'.help-steps h3',description:'.help-steps p',link:'.help-steps a',tip:'.help-tip',tipTitle:'.help-tip h3',tipText:'.help-tip p'}
  for(const reference of source.pages){
    await page.setViewportSize({width:reference.viewport.width,height:reference.viewport.height})
    await page.evaluate(()=>document.fonts.ready)
    const actual=await page.evaluate(map=>{
      const rootY=document.querySelector('.help-center').getBoundingClientRect().y
      const boxes=Object.fromEntries(Object.entries(map).map(([key,selector])=>[key,[...document.querySelectorAll(selector)].map(n=>{const r=n.getBoundingClientRect();return{x:r.x,y:r.y,width:r.width,height:r.height}})]))
      return {rootY,boxes,overflow:document.documentElement.scrollWidth>innerWidth}
    },selectors)
    expect(actual.overflow).toBe(false)
    for(const [key,boxes] of Object.entries(reference.boxes)){
      expect(actual.boxes[key],`${reference.viewport.name} ${key} count`).toHaveLength(boxes.length)
      for(let i=0;i<boxes.length;i++)for(const field of ['x','y','width','height']){
        const observed=actual.boxes[key][i][field]-(field==='y'?actual.rootY:0)
        const expected=boxes[i][field]-(field==='y'?reference.rootY:0)
        expect(Math.abs(observed-expected),`${reference.viewport.name} ${key}[${i}] ${field}`).toBeLessThanOrEqual(1)
      }
    }
  }
})
