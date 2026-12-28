import {test,expect} from '@playwright/test'
const { adminEntryPaths } = require('./adminEntryPaths')
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminEntryPaths()
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const entry=ADMIN_ENTRY,base='/api/admin/parser-rules'
const panel=p=>p.locator('.dfh-parser')
const pageErrors=new WeakMap()
test.beforeEach(async({page})=>{pageErrors.set(page,[]);page.on('pageerror',e=>pageErrors.get(page).push(e.message))})
test.afterEach(async({page})=>{expect(pageErrors.get(page)).toEqual([])})
async function data(r){const text=await r.text();expect(r.ok(),text).toBeTruthy();return JSON.parse(text).data}
async function overview(p){return data(await p.request.get(base))}
async function write(p,url,body={},method='post'){const o=await overview(p);return data(await p.request[method](base+url,{data:{...body,expectedRevision:o.revision,requestId:crypto.randomUUID()}}))}
async function login(p){await data(await p.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await p.goto(entry);await p.getByRole('button',{name:'规则配置',exact:true}).click();await expect(panel(p)).toBeVisible();await idle(p);await expect(panel(p).getByRole('alert')).toHaveCount(0)}
async function idle(p){await expect(panel(p)).toHaveAttribute('aria-busy','false')}
async function tab(p,key){await panel(p).locator('.parser-menu button').filter({hasText:key}).click();await idle(p)}
async function ruleForm(p,name,alias,target='TE_MA',type='PLAY_ALIAS',enabled=true){await tab(p,'玩法与别名');await panel(p).getByRole('button',{name:'＋ 新建规则',exact:true}).click();const form=panel(p).locator('.rule-editor');await form.getByLabel('规则名称',{exact:true}).fill(name);await form.getByLabel('分类',{exact:true}).selectOption(type);await form.getByLabel('别名（每行一个，兼容逗号分隔）').fill(alias);await form.getByLabel('结果类型',{exact:true}).fill(target);await form.getByLabel('启用状态',{exact:true}).selectOption(String(enabled));return form}
async function saveRule(p){await panel(p).getByRole('button',{name:'保存到草稿',exact:true}).click();await expect(panel(p).locator('.rule-editor')).toHaveCount(0);await idle(p)}
function payload(r,overrides={}){return Object.fromEntries(['name','category','aliases','conditionJson','resultType','amountScope','priority','enabled','effectiveTime','description'].map(k=>[k,r[k]??(k==='aliases'?[]:'')]).concat(Object.entries(overrides)))}
async function disableRule(p,name){const r=(await overview(p)).rules.find(r=>r.name===name);if(r)await write(p,'/rules/'+r.id,payload(r,{enabled:false}),'put')}

test('category editor preserves source target choices and only treats EQ true as trailing drag',async({page})=>{
 // Choices here are synthetic, as in the saved-source replay; they assert editor
 // behavior only and never advertise new execution capabilities on the backend.
 await page.route('**/api/admin/parser-rules',async route=>{
  const response=await route.fetch(),body=await response.json()
  body.data.contextualTokenTargets=[{value:'SYNTHETIC_CONTEXT',label:'合成上下文目标'}]
  body.data.playFamilyTargets=[{value:'LIAN_MA',label:'合成玩法族'}]
  await route.fulfill({response,json:body})
 })
 await login(page)
 const form=await ruleForm(page,'分类转换观察','合成别名','SYNTHETIC_CONTEXT', 'PLAY_ALIAS',false)
 const category=form.getByLabel('分类',{exact:true}),target=()=>form.getByLabel('结果类型',{exact:true}),scope=form.getByLabel('金额作用域',{exact:true}),condition=form.getByLabel('安全条件 JSON',{exact:true})
 await scope.selectOption('EACH_NUMBER');await condition.fill('{"field":"selectionShape","operator":"EQ","value":"PLAIN_NUMBER"}')
 await category.selectOption('CONTEXTUAL_TOKEN_ROLE')
 await expect(target()).toHaveValue('SYNTHETIC_CONTEXT')
 await expect(scope).toHaveValue('');await expect(scope).toBeDisabled();await expect(condition).toHaveValue('{}')
 await expect(form).toContainText('只在所选结构完整成立时解释别名')
 await category.selectOption('PLAY_ALIAS');await target().fill('UNKNOWN')
 await category.selectOption('CONTEXTUAL_TOKEN_ROLE');await expect(target()).toHaveValue('')
 await category.selectOption('PLAY_ALIAS');await target().fill('LIAN_MA');await scope.selectOption('EACH_NUMBER')
 await category.selectOption('CONDITIONAL_PLAY_FAMILY_ALIAS')
 await expect(target()).toHaveValue('LIAN_MA');await expect(scope).toHaveValue('')
 await scope.selectOption('EACH_COMBINATION')
 await category.selectOption('PLAY_ALIAS');await category.selectOption('CONDITIONAL_PLAY_FAMILY_ALIAS')
 await expect(scope).toHaveValue('EACH_COMBINATION')
 const shape=form.getByLabel('适用选择内容',{exact:true})
 await condition.fill('{"field":"trailingZodiacDrag","operator":"NE","value":true}')
 await expect(shape).not.toHaveValue('TRAILING_ZODIAC_DRAG')
 await condition.fill('{"field":"trailingZodiacDrag","operator":"EQ","value":true}')
 await expect(shape).toHaveValue('TRAILING_ZODIAC_DRAG')
 await shape.selectOption('PLAIN_NUMBER')
 await expect(condition).toHaveValue('{"field":"selectionShape","operator":"EQ","value":"PLAIN_NUMBER"}')
 await category.selectOption('CONDITIONAL_PLAY_ALIAS')
 await expect(form).toContainText('复式策略不覆盖显式胆拖关系')
 await category.selectOption('PLAY_ALIAS');await target().fill('UNKNOWN')
 await category.selectOption('PLAY_FAMILY_ALIAS');await category.selectOption('PLAY_ALIAS')
 await expect(target()).toHaveValue('UNKNOWN')
 await category.selectOption('REVIEW_WORD')
 await expect(target()).toHaveValue('AMBIGUOUS');await expect(scope).toBeDisabled();await expect(condition).toHaveValue('{}')
 await category.selectOption('REJECT_WORD');await expect(target()).toHaveValue('UNSUPPORTED')
 await page.setViewportSize({width:390,height:844})
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
 // Leave the observer draft without persisting any synthetic targets.
 page.once('dialog',d=>d.accept());await form.getByRole('button',{name:'关闭规则编辑'}).click()
 await expect(form).toHaveCount(0)
})

test('scheduled rule form saves local timezone and applies only after its effective date',async({page})=>{
 await login(page)
 const name='浏览器定时生效',raw='@时控@ 01 02各10'
 const form=await ruleForm(page,name,'@时控@','PING_MA')
 await form.getByLabel('生效时间',{exact:true}).fill('2099-01-01T08:30')
 await saveRule(page)
 let saved=(await overview(page)).rules.find(r=>r.name===name)
 expect(saved.effectiveTime).toBe('2099-01-01T00:30:00.000Z')
 expect((await overview(page)).diagnostics).toEqual([])
 try{
  const before=await data(await page.request.post(base+'/tryout',{data:{sourceText:raw}}))
  expect(before.newVersion.status).toBe('UNSUPPORTED')
  expect(before.newVersion.ruleHits||[]).not.toEqual(expect.arrayContaining([expect.objectContaining({ruleId:saved.id})]))
  await tab(page,'玩法与别名');await panel(page).locator('.rule-table>button').filter({hasText:name}).click()
  await panel(page).getByLabel('生效时间',{exact:true}).fill('2000-01-01T08:30');await saveRule(page)
  saved=(await overview(page)).rules.find(r=>r.name===name)
  expect(saved.effectiveTime).toBe('2000-01-01T00:30:00.000Z')
  await tab(page,'规则试算区');await panel(page).getByLabel('试算原文').fill(raw)
  await panel(page).getByRole('button',{name:'开始试算',exact:true}).click();await idle(page)
  const output=panel(page).locator('.tryout-columns>.tryout-result').nth(1)
  await expect(output.locator('header em').first()).toHaveText('解析确认')
  await expect(output.locator('.result-metrics')).toContainText('20.00')
  const after=await data(await page.request.post(base+'/tryout',{data:{sourceText:raw}}))
  expect(after.newVersion.clauses[0].play).toBe('PING_MA')
  expect(after.newVersion.ruleHits).toEqual(expect.arrayContaining([expect.objectContaining({ruleId:saved.id})]))
 }finally{await disableRule(page,name)}
})

test('all menus, draft trial, confirmed gold, publication and rollback use real state',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));await login(page);const original=await overview(page)
 expect(await panel(page).locator('.parser-menu button').count()).toBe(13)
 for(const name of ['彩种与年份','生肖号码表','波色号码表','快捷条件号码表','金额作用域','地区与共享标题','分隔符和噪声词','特殊业务规则','规则试算区','金标测试案例','版本发布','操作日志']){await tab(page,name);await expect(panel(page)).toContainText(name==='波色号码表'?'波色号码快照':name==='生肖号码表'?'生肖号码快照':name)}
 const form=await ruleForm(page,'浏览器玩法别名','@界面@','PING_MA');expect(await form.getByLabel('分类',{exact:true}).locator('option').count()).toBe(41);await saveRule(page)
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-rules-desktop.png'),fullPage:true})
 await tab(page,'规则试算区');await panel(page).getByLabel('试算原文').fill('@界面@ 01 02 各10');await panel(page).getByRole('button',{name:'开始试算',exact:true}).click();await idle(page)
 const results=panel(page).locator('.tryout-columns>.tryout-result');await expect(results).toHaveCount(2);await expect(results.nth(1).locator('.result-metrics')).toContainText('20.00');await expect(results.nth(1).locator('header em').first()).toHaveText('解析确认');await expect(results.first().locator('header em').first()).not.toHaveText('解析确认')
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-tryout-desktop.png'),fullPage:true})
 page.once('dialog',d=>d.accept());await panel(page).getByRole('button',{name:'✓ 确认无误，加入金标'}).click();await idle(page);await expect(panel(page).getByRole('status')).toContainText('已加入金标');expect((await overview(page)).goldRun.publishable).toBe(true)
 await tab(page,'金标测试案例');await panel(page).getByRole('button',{name:'运行金标',exact:true}).click();await idle(page);await expect(panel(page).locator('.gold-summary')).toContainText('全部通过')
 await tab(page,'版本发布');const publish=panel(page).getByRole('button',{name:/2. 确认发布/});await expect(publish).toBeEnabled();page.once('dialog',d=>d.accept());await publish.click();await idle(page);const after=await overview(page);expect(after.generation).toBe(original.generation+1);expect(after.published.versionNo).toBe(original.draft.versionNo)
 const result=await data(await page.request.post(base+'/tryout',{data:{sourceText:'@界面@ 01 02 各10'}}));expect(result.oldVersion.betCount).toBe(2)
 const history=panel(page).locator('.history article').filter({hasText:original.published.name});page.once('dialog',d=>d.accept('浏览器验证回滚原版本'));await history.getByRole('button',{name:'回滚到此版本'}).click();await idle(page);const rolled=await overview(page);expect(rolled.generation).toBe(after.generation+1);expect(rolled.published.id).toBe(original.published.id);expect(rolled.draft.id).toBe(after.draft.id)
 await disableRule(page,'浏览器玩法别名')
 const confirmed=(await data(await page.request.get(base+'/gold-tests/cases'))).find(c=>c.sourceText==='@界面@ 01 02 各10');await write(page,'/gold-tests/cases/'+confirmed.id,{caseKey:confirmed.caseKey,category:confirmed.category,sourceText:confirmed.sourceText,expectedStatus:confirmed.expectedStatus,expectedBlocks:confirmed.expectedBlocks,expectedBets:confirmed.expectedBets,expectedTotal:confirmed.expectedTotal,provisional:false,enabled:false,sourceReference:confirmed.sourceReference},'put')
 expect(errors).toEqual([])
})

test('drag marker aliases compose with play rules through gold, publication and rollback',async({page})=>{
 await login(page);const original=await overview(page),raw='三中三 01拖选02 03 04各10'
 await ruleForm(page,'浏览器拖码别名','拖选','DRAG','DRAG_MARKER');await saveRule(page)
 await tab(page,'规则试算区');await panel(page).getByLabel('试算原文').fill(raw);await panel(page).getByRole('button',{name:'开始试算',exact:true}).click();await idle(page)
 let result=panel(page).locator('.tryout-columns>.tryout-result').nth(1)
 await expect(result.locator('.result-metrics')).toContainText('3')
 await expect(result.locator('.result-metrics')).toContainText('30.00')
 await expect(result).toContainText('拖选')
 page.once('dialog',d=>d.accept());await panel(page).getByRole('button',{name:'✓ 确认无误，加入金标'}).click();await idle(page)
 await tab(page,'金标测试案例');await panel(page).getByRole('button',{name:'运行金标',exact:true}).click();await idle(page);await expect(panel(page).locator('.gold-summary')).toContainText('全部通过')
 await tab(page,'版本发布');page.once('dialog',d=>d.accept());await panel(page).getByRole('button',{name:/2. 确认发布/}).click();await idle(page)
 const published=await overview(page);expect(published.published.versionNo).toBe(original.draft.versionNo);expect(published.generation).toBe(original.generation+1)
 const production=await data(await page.request.post(base+'/tryout',{data:{sourceText:raw}}));expect(production.oldVersion.betCount).toBe(3);expect(production.oldVersion.totalAmount).toBe(30);expect(production.newVersion.betCount).toBe(3)
 const history=panel(page).locator('.history article').filter({hasText:original.published.name});page.once('dialog',d=>d.accept('回滚拖码别名隔离验收'));await history.getByRole('button',{name:'回滚到此版本'}).click();await idle(page)
 expect((await overview(page)).published.id).toBe(original.published.id)
 await disableRule(page,'浏览器拖码别名')
 const cases=await data(await page.request.get(base+'/gold-tests/cases')),gold=cases.find(c=>c.sourceText===raw)
 if(gold)await write(page,'/gold-tests/cases/'+gold.id,{caseKey:gold.caseKey,category:gold.category,sourceText:gold.sourceText,expectedStatus:gold.expectedStatus,expectedBlocks:gold.expectedBlocks,expectedBets:gold.expectedBets,expectedTotal:gold.expectedTotal,provisional:gold.provisional,enabled:false,sourceReference:gold.sourceReference},'put')
})

test('unknown write response retries identical payload and blocks duplicate submissions',async({page})=>{
 await login(page);const bodies=[];await page.route('**/api/admin/parser-rules/rules',async route=>{if(route.request().method()!=='POST')return route.continue();bodies.push(route.request().postDataJSON());const response=await route.fetch();expect(response.ok()).toBeTruthy();if(bodies.length===1)return route.abort('failed');return route.fulfill({response})})
 await ruleForm(page,'浏览器幂等规则','幂等别名');await panel(page).getByRole('button',{name:'保存到草稿'}).click();await expect(panel(page).getByRole('alert')).toContainText('尚未确认');await expect(panel(page).getByLabel('规则名称')).toBeDisabled();await expect(panel(page).getByRole('button',{name:'保存到草稿'})).toBeDisabled()
 await panel(page).getByRole('button',{name:'重试本次操作'}).click();await expect(panel(page).locator('.rule-editor')).toHaveCount(0);await idle(page);expect(bodies).toHaveLength(2);expect(bodies[0]).toEqual(bodies[1]);expect((await overview(page)).rules.filter(r=>r.name==='浏览器幂等规则')).toHaveLength(1);await disableRule(page,'浏览器幂等规则')
})

test('revision conflicts preserve editor text and refreshed revision permits deliberate save',async({page})=>{
 await login(page);await ruleForm(page,'浏览器并发草稿','并发别名')
 await write(page,'/rules',{name:'另窗口规则',category:'NOISE_WORD',aliases:['其他无效'],conditionJson:'{}',priority:100,enabled:false})
 await panel(page).getByRole('button',{name:'保存到草稿'}).click();await expect(panel(page).getByRole('alert')).toContainText('已变化');await expect(panel(page).getByLabel('规则名称')).toHaveValue('浏览器并发草稿')
 await panel(page).getByRole('button',{name:'重新读取配置'}).click();await idle(page);await expect(panel(page).getByLabel('规则名称')).toHaveValue('浏览器并发草稿');await saveRule(page);await disableRule(page,'浏览器并发草稿')
})

test('unsupported rule diagnostics block publishing and numbers reject silent filtering',async({page})=>{
 await login(page);await ruleForm(page,'未实现规则测试','测试上下文','','CONTEXT_POLICY');await saveRule(page);await expect(panel(page).locator('.parser-diagnostics').first()).toContainText('CONTEXT_POLICY');await tab(page,'版本发布');await expect(panel(page).getByRole('button',{name:/2. 确认发布/})).toBeDisabled();await tab(page,'规则试算区');await panel(page).getByLabel('试算原文').fill('特码 01 各10');await panel(page).getByRole('button',{name:'开始试算'}).click();await idle(page);await expect(panel(page).locator('.tryout-columns>.tryout-result').nth(1)).toContainText('规则尚不可执行');await disableRule(page,'未实现规则测试');await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await idle(page)
 await tab(page,'快捷条件号码表');await panel(page).getByRole('button',{name:'＋ 新建快捷条件'}).click();await panel(page).getByLabel('条件编号').fill('browser-set');await panel(page).getByLabel('显示名称').fill('浏览器选码');await panel(page).getByLabel('号码',{exact:true}).fill('01 foo 02');await panel(page).getByRole('button',{name:'保存快捷条件'}).click();await expect(panel(page).getByRole('alert')).toContainText('整数');await panel(page).getByLabel('号码',{exact:true}).fill('01、02');await panel(page).getByRole('button',{name:'保存快捷条件'}).click();await expect(panel(page).locator('.number-set-editor')).toHaveCount(0);await idle(page);const mappings=await data(await page.request.get(base+'/mappings'));expect(mappings.numberSetMappings.find(r=>r.propertyKey==='browser-set').numbers).toEqual([1,2])
})

test('gold CRUD, filtering and diagnostic repair preserve actual expectations',async({page})=>{
 await login(page);await tab(page,'金标测试案例');await panel(page).getByRole('button',{name:'＋ 新建案例'}).click();const form=panel(page).locator('.gold-case-editor');await form.getByLabel('案例编号').fill('browser-gold');await form.getByLabel('案例分类').fill('浏览器测试');await form.getByLabel('案例原文').fill('特码 01 02 各10');await form.getByLabel('预期注数').fill('3');await form.getByLabel('预期总额').fill('30');await panel(page).getByRole('button',{name:'保存金标案例'}).click();await expect(form).toHaveCount(0);await idle(page)
 await panel(page).getByRole('button',{name:'运行金标',exact:true}).click();await idle(page);await panel(page).getByLabel('金标结果筛选').selectOption('FAILED');await panel(page).getByPlaceholder('搜索案例编号或原文').fill('browser-gold');const row=panel(page).locator('.gold-case');await expect(row).toHaveCount(1);await expect(row).toContainText('失败');await row.getByRole('button',{name:'生成修复方案'}).click();await idle(page);await expect(panel(page).locator('.repair-plan')).toContainText('没有可自动应用的修复');await expect(panel(page).getByRole('button',{name:'应用到草稿'})).toBeDisabled()
 await row.getByRole('button',{name:'编辑',exact:true}).click();await panel(page).getByLabel('预期注数').fill('2');await panel(page).getByLabel('预期总额').fill('20');await panel(page).getByRole('button',{name:'保存金标案例'}).click();await idle(page);await panel(page).getByRole('button',{name:'运行金标',exact:true}).click();await idle(page);await expect(panel(page).locator('.gold-case')).toHaveCount(0);await panel(page).getByLabel('金标结果筛选').selectOption('PASSED');await expect(panel(page).locator('.gold-case')).toHaveCount(1);await expect(panel(page).locator('.gold-case')).toContainText('通过')
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-gold-desktop.png'),fullPage:true});await page.setViewportSize({width:390,height:844});await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-gold-mobile.png'),fullPage:true});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
})

test('pending writes block navigation and outside navigation confirms dirty editors',async({page})=>{
 await login(page);await ruleForm(page,'浏览器待保存','待保存别名');let prompt='';page.once('dialog',async d=>{prompt=d.message();await d.dismiss()});await page.getByRole('button',{name:'会员管理',exact:true}).click();expect(prompt).toContain('未保存');await expect(panel(page)).toBeVisible()
 let release,arrived;const ready=new Promise(r=>arrived=r),hold=new Promise(r=>release=r)
 await page.route('**/api/admin/parser-rules/rules',async route=>{const response=await route.fetch();arrived();await hold;await route.fulfill({response})});await panel(page).getByRole('button',{name:'保存到草稿'}).click();await ready;await expect(page.getByRole('button',{name:'会员管理',exact:true})).toBeDisabled();await expect(page.getByRole('button',{name:'退出',exact:true})).toBeDisabled();release();await expect(panel(page).locator('.rule-editor')).toHaveCount(0);await idle(page);await disableRule(page,'浏览器待保存')
})

test('late reads cannot replace newer data and malformed DTOs disable mutation',async({page})=>{
 await login(page);let release,arrived,seen=0;const ready=new Promise(r=>arrived=r),hold=new Promise(r=>release=r)
 await page.route('**/api/admin/parser-rules',async route=>{if(route.request().method()!=='GET')return route.continue();const response=await route.fetch();if(++seen!==1)return route.fulfill({response});const payload=await response.json();payload.data.draft.versionNo=999;arrived();await hold;await route.fulfill({json:payload}).catch(()=>{})})
 await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await ready;await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await idle(page);release();await page.unrouteAll({behavior:'wait'});await expect(panel(page).locator('.version-state')).not.toContainText('v999')
 await page.route('**/api/admin/parser-rules',route=>route.fulfill({json:{code:0,data:{revision:0}}}));await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(panel(page).getByRole('alert')).toContainText('响应不完整');await expect(panel(page).getByRole('button',{name:'＋ 新建规则'})).toBeDisabled();await page.unrouteAll()
})

test('mobile form remains readable and expired session leaves the workbench',async({page})=>{
 await login(page);await page.setViewportSize({width:390,height:844});await ruleForm(page,'手机草稿','手机别名');await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-editor-mobile.png'),fullPage:true});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy();expect(await panel(page).locator('.editor-fields').evaluate(e=>e.scrollWidth<=e.clientWidth)).toBeTruthy()
 await page.request.post('/api/admin/auth/logout',{data:{}});await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(page).toHaveURL(/login\?expired=1/);await expect(panel(page)).toHaveCount(0)
})

test('verified repair enables an existing draft rule and sync captures changed annual source',async({page})=>{
 await login(page)
 const saved=await write(page,'/rules',{name:'浏览器修复候选',category:'PLAY_ALIAS',aliases:['@补平@'],conditionJson:'{}',resultType:'PING_MA',priority:100,enabled:false})
 const sample={caseKey:'browser-repair',category:'浏览器修复',sourceText:'@补平@ 01 02 各10',expectedStatus:'CONFIRMED',expectedBlocks:1,expectedBets:2,expectedTotal:20,enabled:true,provisional:false,sourceReference:'隔离浏览器验收'}
 const created=await write(page,'/gold-tests/cases',sample);await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await idle(page)
 await tab(page,'金标测试案例');await panel(page).getByRole('button',{name:'运行金标',exact:true}).click();await idle(page);await panel(page).getByPlaceholder('搜索案例编号或原文').fill('browser-repair');const row=panel(page).locator('.gold-case');await expect(row).toContainText('失败');await row.getByRole('button',{name:'生成修复方案'}).click();await idle(page);await expect(panel(page).getByRole('button',{name:'应用到草稿'})).toBeEnabled()
 page.once('dialog',d=>d.accept());await panel(page).getByRole('button',{name:'应用到草稿'}).click();await idle(page);expect((await overview(page)).rules.find(r=>r.id===saved.id).enabled).toBe(true);await expect(row).toContainText('通过')
 await tab(page,'彩种与年份');const mapped=await data(await page.request.get(base+'/mappings')),year=mapped.sourceYear;const zodiac=await data(await page.request.get('/api/admin/zodiac-configs/'+year));const chosen=zodiac.yearZodiac==='鼠'?'牛':'鼠'
 const changed=await data(await page.request.put('/api/admin/zodiac-configs/'+year,{data:{yearZodiac:chosen,expectedRevision:zodiac.revision}}));await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await idle(page);await expect(panel(page).getByRole('button',{name:'同步到规则草稿',exact:true})).toBeEnabled();await panel(page).getByRole('button',{name:'同步到规则草稿',exact:true}).click();await idle(page);expect((await overview(page)).draft.yearZodiac).toBe(chosen);expect((await overview(page)).goldRun).toBeNull();await expect(panel(page).getByRole('button',{name:'快照已是最新',exact:true})).toBeDisabled()
 await data(await page.request.put('/api/admin/zodiac-configs/'+year,{data:{yearZodiac:zodiac.yearZodiac,expectedRevision:changed.revision}}));await write(page,'/reference-snapshots/sync');await disableRule(page,'浏览器修复候选');await write(page,'/gold-tests/cases/'+created.id,{...sample,enabled:false},'put')
})

test('gold entry and case save run once with separate revision keys, lost run response retries only gold',async({page})=>{
 await login(page);await write(page,'/rules',{name:'自动金标前置',category:'NOISE_WORD',aliases:['自动金标前置'],conditionJson:'{}',priority:100,enabled:false});await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await idle(page)
 const goldBodies=[],caseBodies=[];let loseNext=false
 await page.route('**/api/admin/parser-rules/gold-tests',async route=>{if(route.request().method()!=='POST')return route.continue();goldBodies.push(route.request().postDataJSON());const response=await route.fetch();expect(response.ok()).toBeTruthy();if(loseNext){loseNext=false;return route.abort('failed')}return route.fulfill({response})})
 await page.route('**/api/admin/parser-rules/gold-tests/cases',async route=>{if(route.request().method()==='POST')caseBodies.push(route.request().postDataJSON());return route.continue()})
 await tab(page,'金标测试案例');await expect(panel(page).locator('.gold-summary')).toBeVisible();expect(goldBodies).toHaveLength(1)
 await tab(page,'版本发布');await tab(page,'金标测试案例');expect(goldBodies).toHaveLength(1)
 await panel(page).getByRole('button',{name:'＋ 新建案例'}).click();const form=panel(page).locator('.gold-case-editor');await form.getByLabel('案例编号').fill('browser-auto-gold');await form.getByLabel('案例分类').fill('自动回归');await form.getByLabel('案例原文').fill('特码 01 各10');await form.getByLabel('预期总额').fill('10');loseNext=true
 await panel(page).getByRole('button',{name:'保存金标案例'}).click();await expect(panel(page).getByRole('alert')).toContainText('金标案例已保存');await expect(panel(page).getByRole('alert')).toContainText('尚未确认');await expect(form).toHaveCount(0)
 expect(caseBodies).toHaveLength(1);expect(goldBodies).toHaveLength(2);expect(goldBodies[1].requestId).not.toBe(caseBodies[0].requestId);expect(goldBodies[1].expectedRevision).toBe(caseBodies[0].expectedRevision+1)
 await panel(page).getByRole('button',{name:'重试本次操作'}).click();await idle(page);expect(goldBodies).toHaveLength(3);expect(goldBodies[2]).toEqual(goldBodies[1]);expect(caseBodies).toHaveLength(1);expect((await data(await page.request.get(base+'/gold-tests/cases'))).filter(c=>c.caseKey==='browser-auto-gold')).toHaveLength(1);expect((await overview(page)).goldRun.publishable).toBe(true)
})

test('normalization and token evidence present readable source ranges before optional JSON',async({page})=>{
 await login(page);await tab(page,'规则试算区');await panel(page).getByLabel('试算原文').fill('特码 ０１ ０２ 各１０');await panel(page).getByRole('button',{name:'开始试算',exact:true}).click();await idle(page)
 const result=panel(page).locator('.tryout-columns>.tryout-result').nth(1)
 await expect(result.locator('.normalized-evidence')).toContainText('01');await expect(result.locator('.normalization-evidence')).toContainText('→');await expect(result.locator('.normalization-evidence')).toContainText('原文范围 [');await expect(result.locator('.token-evidence')).toContainText('０１');await expect(result.locator('.token-evidence')).toContainText('原文范围 [');await expect(result.locator('.raw-details')).not.toHaveAttribute('open','')
 await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-evidence-desktop.png'),fullPage:true});await page.setViewportSize({width:390,height:844});await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-parser-evidence-mobile.png'),fullPage:true});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
})
