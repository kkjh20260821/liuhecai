import {test,expect} from '@playwright/test'
async function login(page){
 await page.goto('/');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49);await page.getByRole('switch',{name:'自动',exact:true}).uncheck()
}
// These transitions exercise the reactive client identity; server rights stay unchanged.
async function permissions(page,feature,enabled){await page.evaluate(async({feature,enabled})=>{const{identity,setAccount}=await import('/src/state/account.js');setAccount({...identity.account,permissions:enabled?[...new Set([...identity.account.permissions,feature])]:identity.account.permissions.filter(value=>value!==feature)})},{feature,enabled})}
test('same account frequency loss exits count mode and restoring the client grant restores the control',async({page})=>{
 await login(page);await page.getByRole('button',{name:'次数',exact:true}).click();await expect(page.locator('.dc-table th').filter({hasText:'次数'}).first()).toBeVisible()
 await permissions(page,'FREQUENCY_RANK',false)
 await expect(page.getByRole('button',{name:'次数',exact:true})).toHaveCount(0);await expect(page.getByRole('button',{name:'金额',exact:true})).toHaveAttribute('aria-pressed','true')
 await expect(page.locator('.dc-table th').filter({hasText:'次数'})).toHaveCount(0)
 await permissions(page,'FREQUENCY_RANK',true);await page.getByRole('button',{name:'次数',exact:true}).click();await expect(page.locator('[data-selection="1"] td').nth(4)).toHaveText('13')
})
test('same account salesperson loss clears its old scope and rejects its pending snapshot',async({page})=>{
 await login(page);let release,received=false
 const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/data-center/snapshot?*',async route=>{
  const response=await route.fetch(),body=await response.json()
  if(new URL(route.request().url()).searchParams.get('salespersonId')==='dc-person'){body.data.businessDate='2099-12-31';received=true;await gate}
  try{await route.fulfill({response,json:body})}catch{}
 })
 const input=page.getByRole('combobox',{name:'搜索业务员'});await input.fill('来源验证');await page.getByRole('option',{name:'来源验证业务员',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await permissions(page,'SALESPERSON_VIEW',false);await expect(input).toHaveCount(0);await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49)
 release();await expect(page.locator('.dc-context b').first()).not.toHaveText('2099-12-31');await expect(page.locator('[data-selection="1"] .dc-source-amount')).toHaveText('13.00')
 await permissions(page,'SALESPERSON_VIEW',true);await expect(input).toBeVisible();await expect(input).toHaveValue('');await input.focus();await expect(page.getByRole('option',{name:'来源验证业务员',exact:true})).toBeVisible()
})
