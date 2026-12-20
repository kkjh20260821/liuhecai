import {test,expect} from '@playwright/test'
import path from 'node:path'
const wrap=data=>({code:0,data})
async function json(response){expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data}
async function signIn(request,username='demo@example.test',password='ChangeMe_12345'){
  await json(await request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}))
  return json(await request.post('/api/auth/login',{data:{username,password}}))
}
async function login(page,url='/rewards'){await signIn(page.request);await page.goto(url);await expect(page.getByRole('heading',{name:'邀请奖励',exact:true})).toBeVisible()}
const self={id:'demo-account',login:'demo@example.test',displayName:'演示账号',depth:0,parentId:null,membershipStatus:'DEMO',status:'ACTIVE',rewardRate:20,revision:1,expiresAt:null}
const account=(id,parentId='demo-account',depth=1)=>({...self,id,login:id+'@example.test',displayName:'代理 '+id,parentId,depth,membershipStatus:'TRIAL',expiresAt:'2026-12-01T00:00:00+08:00'})
const event=(id,type='DEMO_CREDIT')=>({id,type,amount:'12.34',balanceBefore:'0.00',balanceAfter:'12.34',description:'本地演示流水 '+id,createdAt:'2026-11-24T16:00:00+08:00',referenceId:'ref-'+id})
const ledger=(items=[])=>items
const listing=(items=[self],page=1,pages=1,aggregate={})=>{
  const accounts=items.filter(row=>row.id!==self.id),trialCount=accounts.filter(row=>row.membershipStatus==='TRIAL').length,expiredCount=accounts.filter(row=>row.membershipStatus==='EXPIRED').length
  const inviteLimit=5,remainingInviteCount=Math.max(0,inviteLimit-trialCount),counts={all:items.length,trial:trialCount,paid:items.length-trialCount-expiredCount,expired:expiredCount,...aggregate.counts}
  const summary={invitedCount:accounts.length,trialCount,canCreateTrialAccount:remainingInviteCount>0,remainingInviteCount,usedInviteCount:trialCount,inviteLimit,trialDays:7,availableRate:20,walletAmount:'0.00',...aggregate.summary}
  return {complete:true,self,items,summary}
}
async function mockInvites(page,handler){await page.route('**/api/invites',route=>route.request().method()==='GET'?handler(route):route.continue())}
async function screenshot(page,name){await page.screenshot({path:path.resolve('../docs/verification/'+name),fullPage:true})}

test('invitation layout, empty ledger and hierarchical organization fit desktop and mobile',async({page})=>{
  const errors=[],warmed=new Set();page.on('pageerror',e=>errors.push(e.message));page.on('request',request=>{if(request.method()==='GET'){const path=new URL(request.url()).pathname;if(['/api/invites/plans','/api/invites/rebates','/api/invites/rewards'].includes(path))warmed.add(path)}})
  let includeInvitee=false
  await mockInvites(page,route=>route.fulfill({json:wrap(listing(includeInvitee?[self,account('child-a')]:[self]))}))
  await page.route('**/api/invites/rewards',route=>route.fulfill({json:wrap(ledger())}))
  const orgItems=[account('child-a'),account('child-b'),account('grandchild','child-a',2)],org={self,items:orgItems,directCount:2,total:3,ownRate:20,nodes:orgItems,totalCount:3}
  await page.route('**/api/invites/rebates',route=>route.fulfill({json:wrap(org)}))
  await login(page);await expect(page.locator('[data-account]')).toHaveCount(1);await expect.poll(()=>[...warmed].sort()).toEqual(['/api/invites/plans','/api/invites/rebates','/api/invites/rewards'])
  expect(await page.locator('.reward-form').evaluate(el=>Math.round(el.getBoundingClientRect().width))).toBe(360)
  await screenshot(page,'local-rewards-invite-desktop.png')
  includeInvitee=true;await page.locator('.reward-search').getByRole('button',{name:'刷新',exact:true}).click();await expect(page.locator('[data-account]')).toHaveCount(2)
  await page.getByRole('button',{name:'返利管理',exact:true}).click()
  await expect(page.locator('[data-org-account]')).toHaveCount(3)
  expect(await page.locator('[data-org-account]').evaluateAll(els=>els.map(e=>e.dataset.orgAccount))).toEqual(['child-a','grandchild','child-b'])
  await expect(page.locator('[data-org-account="grandchild"]')).toHaveCSS('margin-left','42px')
  await expect(page.locator('[data-org-account="grandchild"]').getByRole('button')).toHaveCount(0)
  await screenshot(page,'local-rewards-organization-desktop.png')
  await page.setViewportSize({width:390,height:844})
  await expect(page.locator('[data-org-account="grandchild"]')).toHaveCSS('margin-left','0px')
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await screenshot(page,'local-rewards-organization-mobile.png')
  await page.getByRole('button',{name:'邀请注册',exact:true}).click()
  await expect(page.getByLabel('搜索邀请账号')).toBeVisible()
  await expect(page.locator('[data-account="child-a"]').getByRole('button',{name:'备注',exact:true})).toBeVisible()
  await screenshot(page,'local-rewards-invite-mobile.png')
  await page.getByRole('button',{name:'奖励明细',exact:true}).click()
  await expect(page.getByText('暂无奖励流水',{exact:true})).toBeVisible()
  await expect(page.locator('.reward-pagination')).toHaveCount(0)
  await expect(page.locator('.rewards-ledger table')).toHaveCount(0)
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await screenshot(page,'local-rewards-empty-mobile.png')
  await page.setViewportSize({width:1440,height:1000});await screenshot(page,'local-rewards-empty-desktop.png')
  expect(errors).toEqual([])
})

test('expired invitation login draft displays the source-aligned re-claim prompt',async({page})=>{
  let claims=0
  await page.route('**/api/invites/account-drafts',route=>{
    claims++
    const expiresAt=new Date(Date.now()+(claims===1?-1000:60000)).toISOString()
    return route.fulfill({json:wrap({draftId:'draft-'+claims,account:'cc1234567890@qq.com',expiresAt})})
  })
  await login(page)
  await expect(page.locator('.main-nav a.selected')).toHaveCount(0)
  const notice=page.locator('.reward-form [role="status"]')
  await expect(notice).toContainText('登录账号领取已过期，请重新领取后再次确认注册')
  await expect(page.getByRole('button',{name:'重新领取账号',exact:true})).toBeVisible()
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue('')
  await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(notice).toContainText('登录账号领取已过期');expect(claims).toBe(1)
  await screenshot(page,'local-invite-draft-expired.png')
  expect(claims).toBe(1)
  await page.getByRole('button',{name:'重新领取账号',exact:true}).click()
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue('cc1234567890@qq.com')
  await expect(notice).toHaveCount(0)
  expect(claims).toBe(2)
})

test('draft claim failure stays beside the account field and does not mark the list stale',async({page})=>{
  let attempts=0
  await page.route('**/api/invites/account-drafts',route=>{
    attempts++
    if(attempts===1)return route.fulfill({status:503,json:{code:'UNAVAILABLE',message:'领取服务暂不可用',data:null}})
    return route.fulfill({json:wrap({draftId:'draft-retry',account:'cc1234567890@qq.com',expiresAt:new Date(Date.now()+60000).toISOString()})})
  })
  await login(page)
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue('')
  await expect(page.getByRole('status')).toContainText('领取服务暂不可用')
  await expect(page.locator('.rewards-error')).toHaveCount(0)
  await page.getByRole('button',{name:'重新领取账号',exact:true}).click()
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue('cc1234567890@qq.com')
  await expect(page.getByRole('status')).toHaveCount(0)
  expect(attempts).toBe(2)
})

test('registration plans render as selectable two-column cards on desktop and narrow mobile',async({page})=>{
  const plans=[
    {planCode:'BASIC',planName:'基础版',price:'399.00',durationDays:31,rankingLimit:399,revision:1},
    {planCode:'PROFESSIONAL',planName:'会员版',price:'888.00',durationDays:31,rankingLimit:888,revision:1},
    {planCode:'ENTERPRISE',planName:'专业版',price:'1888.00',durationDays:31,rankingLimit:1888,revision:1},
    {planCode:'CUSTOM',planName:'企业版',price:'2888.00',durationDays:31,rankingLimit:2888,revision:1},
    {planCode:'LEVEL_6',planName:'至尊版',price:'3888.00',durationDays:31,rankingLimit:3888,revision:1},
    {planCode:'LEVEL_7',planName:'定制版',price:'8888.00',durationDays:31,rankingLimit:888888,revision:1},
  ]
  await mockInvites(page,route=>route.fulfill({json:wrap(listing([self],1,1,{summary:{canCreateTrialAccount:false,paidRegistrationAvailable:true,catalogVersion:'catalog-v1',walletAmount:'0.00',registrationPlans:plans}}))}))
  await login(page)
  const cards=page.locator('.registration-plan-option'),grid=page.locator('.registration-plan-options')
  await expect(cards).toHaveCount(6)
  await expect(page.getByRole('button',{name:/基础版/})).toBeVisible()
  await expect(page.getByRole('button',{name:/基础版/})).toHaveAttribute('aria-pressed','true')
  const desktopColumns=await grid.evaluate(el=>getComputedStyle(el).gridTemplateColumns.split(' ').length)
  expect(desktopColumns).toBe(2)
  await page.getByRole('button',{name:/会员版/}).click()
  await expect(page.getByRole('button',{name:/会员版/})).toHaveAttribute('aria-pressed','true')
  await expect(page.locator('.registration-price')).toContainText('钱包支付')
  await expect(page.locator('.registration-price')).toContainText('返利后净成本')
  await expect(page.locator('.registration-price')).toContainText('当前钱包 ¥0.00 · 余额不足')
  await expect(page.getByRole('button',{name:'奖励钱包余额不足',exact:true})).toBeDisabled()
  await page.getByRole('button',{name:/基础版/}).click()
  await expect(page.getByRole('button',{name:/基础版/})).toHaveAttribute('aria-pressed','true')
  await page.setViewportSize({width:390,height:844})
  expect(await grid.evaluate(el=>getComputedStyle(el).gridTemplateColumns.split(' ').length)).toBe(2)
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await screenshot(page,'local-rewards-registration-plans-mobile.png')
})

test('account filtering and pagination are local; explicit search and refresh reread the full list',async({page})=>{
  const reads=[],items=[self,...Array.from({length:11},(_,i)=>account('trial-'+i))]
  await page.route('**/api/invites/rewards/events',route=>route.fulfill({status:503,body:''}))
  await mockInvites(page,route=>{reads.push(new URL(route.request().url()).search);return route.fulfill({json:wrap(listing(items))})})
  await page.route('**/api/invites/rewards',route=>route.fulfill({json:wrap(Array.from({length:21},(_,i)=>event('ledger-'+(i+1))))}))
  await login(page);await expect(page.locator('.reward-pagination')).toContainText('1 / 2');await expect(page.locator('.reward-account')).toHaveCount(10)
  const initial=reads.length
  await page.getByRole('button',{name:'下一页',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('2 / 2');await expect(page.locator('.reward-account')).toHaveCount(2);expect(reads).toHaveLength(initial)
  await page.getByRole('button',{name:'奖励明细',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('1 / 3');await page.getByRole('button',{name:'下一页',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('2 / 3')
  await page.getByRole('button',{name:'邀请注册',exact:true}).click();await expect.poll(()=>reads.length).toBe(initial+1);await expect(page.locator('.reward-pagination')).toContainText('2 / 2')
  await page.getByLabel('搜索邀请账号').fill('未提交搜索');const beforeFilter=reads.length
  await page.getByRole('button',{name:'正式 1',exact:true}).click();await expect(page.locator('.reward-account')).toHaveCount(1);await expect(page.locator('.reward-account')).toContainText('演示账号');expect(reads).toHaveLength(beforeFilter)
  await page.locator('.reward-search').getByRole('button',{name:'查找',exact:true}).click();await expect.poll(()=>reads.length).toBe(beforeFilter+1);await expect(page.getByText('没有符合当前条件的账号',{exact:true})).toBeVisible();await expect(page.getByRole('button',{name:'全部 12',exact:true})).toBeVisible()
  await page.locator('.reward-search').getByRole('button',{name:'刷新',exact:true}).click();await expect.poll(()=>reads.length).toBe(beforeFilter+2);await expect(page.getByLabel('搜索邀请账号')).toHaveValue('');await expect(page.getByRole('button',{name:'正式 1',exact:true})).toHaveAttribute('aria-pressed','true');await expect(page.locator('.reward-account')).toHaveCount(1)
  expect(reads.every(query=>query==='')).toBe(true)
  await page.getByRole('button',{name:'奖励明细',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('2 / 3')
})

test('explicit search supersedes a held full snapshot and rejects its late matching rows',async({page})=>{
  let hold=false,started=0;const releases=[]
  await page.route('**/api/invites/rewards/events',route=>route.fulfill({status:503,body:''}))
  await mockInvites(page,async route=>{
    if(hold&&started===0){started++;await new Promise(resolve=>releases.push(resolve));return route.fulfill({json:wrap(listing([self,account('no-account-matches')]))}).catch(()=>{})}
    return route.fulfill({json:wrap(listing([self]))})
  })
  await login(page);await expect(page.locator('[data-account]')).toHaveCount(1)
  hold=true;await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect.poll(()=>started).toBe(1)
  await page.getByLabel('搜索邀请账号').fill('no-account-matches');await page.locator('.reward-search').getByRole('button',{name:'查找',exact:true}).click()
  await expect(page.getByText('没有符合当前条件的账号',{exact:true})).toBeVisible()
  releases.forEach(release=>release());await expect(page.locator('[data-account]')).toHaveCount(0)
})

test('failed and malformed reads preserve the last snapshot; first failure is not an empty ledger',async({page})=>{
  let phase=0
  await page.route('**/api/invites/rewards',route=>phase===0||phase===2?route.fulfill({status:503,json:{code:'UNAVAILABLE',message:'测试读取失败'}}):route.fulfill({json:wrap(phase===3?{items:[null]}:ledger([event('preserved')]))}))
  await login(page,'/rewards?tab=rewards');await expect(page.getByRole('alert')).toContainText('测试读取失败');await expect(page.getByText('暂无奖励流水',{exact:true})).toHaveCount(0)
  phase=1;await page.getByRole('button',{name:'重试',exact:true}).click();await expect(page.locator('.reward-ledger-row')).toContainText('preserved')
  phase=2;await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(page.getByRole('alert')).toContainText('已有记录已保留');await expect(page.locator('.reward-ledger-row')).toContainText('preserved')
  phase=3;await page.getByRole('button',{name:'重试',exact:true}).click();await expect(page.getByRole('alert')).toContainText('格式不完整');await expect(page.locator('.reward-ledger-row')).toContainText('preserved')
})

test('detail can close while loading and delayed results cannot reopen it; balance signs and focus survive',async({page})=>{
  let release,started=false
  await page.route('**/api/invites/rewards',route=>route.fulfill({json:wrap(ledger([event('slow'),event('fast','DOWNLINE_TRANSFER_OUT')]))}))
  await page.route('**/api/invites/rewards/slow',async route=>{started=true;await new Promise(resolve=>release=resolve);await route.fulfill({json:wrap(event('slow'))}).catch(()=>{})})
  await page.route('**/api/invites/rewards/fast',route=>route.fulfill({json:wrap({...event('fast','DOWNLINE_TRANSFER_OUT'),balanceBefore:'25.00',balanceAfter:'12.66'})}))
  await login(page,'/rewards?tab=rewards');await page.getByRole('button',{name:'查看 模拟入账 流水详情',exact:true}).click();await expect.poll(()=>started).toBe(true)
  const dialog=page.getByRole('dialog',{name:'流水详情',exact:true});await expect(dialog.getByRole('status')).toContainText('正在读取')
  await page.keyboard.press('Escape');await expect(dialog).toHaveCount(0);await expect(page.getByRole('button',{name:'查看 模拟入账 流水详情',exact:true})).toBeFocused()
  await page.getByRole('button',{name:'查看 转给直属下级 流水详情',exact:true}).click();await expect(dialog).toContainText('12.66');release()
  await expect(dialog).toContainText('本地演示流水 fast');await expect(dialog).not.toContainText('本地演示流水 slow')
  await expect(dialog.locator('.ledger-balance-flow')).toContainText('−¥12.34')
  await page.keyboard.press('Shift+Tab');await expect(dialog.getByRole('button',{name:'关闭',exact:true})).toBeFocused()
  await screenshot(page,'local-rewards-detail-desktop.png');await page.setViewportSize({width:390,height:844});await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390);await screenshot(page,'local-rewards-detail-mobile.png')
  await dialog.getByRole('button',{name:'关闭',exact:true}).click();await expect(dialog).toHaveCount(0)
})

test('read timeout has a recovery action and late organization responses cannot cross tabs',async({page})=>{
  await login(page,'/rewards?tab=rebates');await expect(page.locator('.org-root')).toBeVisible()
  await page.clock.install()
  let release,started=false
  await page.route('**/api/invites/rebates',async route=>{started=true;await new Promise(resolve=>release=resolve);await route.fulfill({json:wrap({self:{...self,login:'late@example.test'},items:[],directCount:0,total:0,ownRate:20,nodes:[],totalCount:0})}).catch(()=>{})})
  await page.getByRole('button',{name:'刷新组织结构',exact:true}).click();await expect.poll(()=>started).toBe(true);await page.clock.fastForward(15001)
  await expect(page.getByRole('alert')).toContainText('读取超时');await expect(page.locator('.org-root')).toContainText('demo@example.test')
  await page.getByRole('button',{name:'奖励明细',exact:true}).click();release();await expect(page.locator('.rewards-ledger')).toBeVisible();await expect(page.locator('.org-root')).toHaveCount(0)
})

test('account switch discards delayed draft, clears form and preserves new owner',async({page})=>{
  await signIn(page.request)
  const d=await json(await page.request.post('/api/invites/account-drafts',{data:{}}))
  const child=await json(await page.request.post('/api/invites',{data:{draftId:d.draftId,name:'切换身份子账号',password:'RewardsChild_123',confirmPassword:'RewardsChild_123',rewardRate:0,planCode:'TRIAL'}}))
  let release,started=false
  await page.route('**/api/invites/account-drafts',async route=>{if(!started){started=true;const response=await route.fetch();await new Promise(resolve=>release=resolve);await route.fulfill({response}).catch(()=>{})}else await route.continue()})
  await page.goto('/rewards');await expect.poll(()=>started).toBe(true);await page.getByLabel('代理名称',{exact:true}).fill('旧账号草稿');await page.getByLabel('登录密码',{exact:true}).fill('PrivateOld_123')
  await signIn(page.request,child.login,'RewardsChild_123')
  const me=await json(await page.request.get('/api/auth/me'))
  await page.evaluate(async account=>{const state=await import('/src/state/account.js');state.setAccount(account)},me)
  await expect(page.locator('[data-account="'+child.id+'"]')).toBeVisible();release()
  await expect(page.getByLabel('代理名称',{exact:true})).toHaveValue('');await expect(page.getByLabel('登录密码',{exact:true})).toHaveValue('')
  await expect(page.locator('[data-account="demo-account"]')).toHaveCount(0)
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue(/^cc\d+@qq\.com$/)
  const ownDraft=await json(await page.request.post('/api/invites/account-drafts',{data:{}}));await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue(ownDraft.account)
})

test('real wallet events refresh invite wallet without switching tabs',async({page})=>{
  await login(page);await expect(page.locator('.reward-wallet')).toBeVisible()
  const before=await json(await page.request.get('/api/account/membership'))
  await json(await page.request.post('/api/account/wallet/demo-credit',{data:{amount:'3.00'},headers:{'Idempotency-Key':'rewards-sse-invite-01'}}))
  await expect(page.locator('.reward-wallet strong')).toHaveText('可用 '+(Number(before.walletAmount)+3).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2}))
  await page.getByRole('button',{name:'奖励明细',exact:true}).click();await expect(page.locator('.reward-ledger-row')).toHaveCount(1)
})

test('array pagination is local; failed refresh retains its page and shrinking lists clamp it',async({page})=>{
  let fail=false,reads=0,count=21
  await page.route('**/api/invites/rewards',route=>{reads++;return fail?route.fulfill({status:503,json:{code:'TEST',message:'刷新失败'}}):route.fulfill({json:wrap(Array.from({length:count},(_,i)=>event('page-'+(i+1))))})})
  await login(page,'/rewards?tab=rewards');await expect(page.locator('.reward-pagination')).toContainText('1 / 3')
  await expect(page.locator('.reward-ledger-row')).toHaveCount(10)
  // Wait for the initial SSE ready refresh, then page while all future reads would fail.
  await page.waitForTimeout(300);const before=reads;fail=true
  await page.getByRole('button',{name:'下一页',exact:true}).click()
  await expect(page.locator('.reward-pagination')).toContainText('2 / 3');await expect(page.locator('.reward-ledger-row').first()).toContainText('page-11')
  expect(reads).toBe(before)
  await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')))
  await expect(page.getByRole('alert')).toContainText('刷新失败');await expect(page.locator('.reward-pagination')).toContainText('2 / 3')
  await expect(page.locator('.reward-ledger-row')).toHaveCount(10)
  fail=false;count=3;await page.getByRole('button',{name:'重试',exact:true}).click()
  await expect(page.locator('.reward-pagination')).toContainText('1 / 1');await expect(page.locator('.reward-ledger-row')).toHaveCount(3)
})

test('malformed successful registration retains the same request for an idempotent retry',async({page})=>{
  await login(page);await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue(/^cc\d+@qq\.com$/)
  const loginName=await page.getByLabel('登录账号',{exact:true}).inputValue(),bodies=[]
  await page.route('**/api/invites',async route=>{
    if(route.request().method()!=='POST')return route.continue()
    bodies.push(route.request().postDataJSON());if(bodies.length===1){expect((await route.fetch()).ok()).toBe(true);return route.fulfill({json:wrap({})})}return route.continue()
  })
  await page.getByLabel('代理名称',{exact:true}).fill('异常响应重试');await page.getByLabel('登录密码',{exact:true}).fill('RetryPayload_123');await page.getByLabel('确认密码',{exact:true}).fill('RetryPayload_123')
  await page.getByRole('button',{name:'创建临时代理账户',exact:true}).click();const dialog=page.getByRole('dialog',{name:'确认邀请注册',exact:true})
  await dialog.getByRole('button',{name:'确认注册',exact:true}).click();await expect(dialog.getByRole('alert')).toContainText('注册响应不完整');await expect(dialog).toContainText(loginName)
  await dialog.getByRole('button',{name:'确认注册',exact:true}).click();await expect(dialog).toHaveCount(0);expect(bodies).toHaveLength(2);expect(bodies[0]).toEqual(bodies[1])
  await expect(page.locator('[data-account]').filter({hasText:loginName})).toHaveCount(1)
})

test('formal invitation registration debits the local account wallet and creates a login-ready paid member',async({page})=>{
  await signIn(page.request)
  await json(await page.request.post('/api/account/wallet/demo-credit',{data:{amount:'1000.00'},headers:{'Idempotency-Key':'invite-registration-wallet-001'}}))
  await page.goto('/rewards')
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue(/^cc\d+@qq\.com$/)
  await expect(page.getByRole('button',{name:/基础版/})).toBeVisible()
  await page.getByRole('button',{name:/基础版/}).click()
  await page.getByLabel('代理名称',{exact:true}).fill('正式套餐下级')
  await page.getByLabel('登录密码',{exact:true}).fill('PaidInvite_123')
  await page.getByLabel('确认密码',{exact:true}).fill('PaidInvite_123')
  await expect(page.getByText('本地账户钱包',{exact:false})).toBeVisible()
  await page.getByRole('button',{name:'确认套餐并开通',exact:true}).click()
  const dialog=page.getByRole('dialog',{name:'确认邀请注册',exact:true})
  await expect(dialog).toContainText('基础版')
  await expect(dialog).toContainText('本地流程不连接第三方支付')
  await dialog.getByRole('button',{name:'确认注册',exact:true}).click()
  await expect(dialog).toHaveCount(0)
  const childRow=page.locator('[data-account]').filter({hasText:'正式套餐下级'})
  await expect(childRow).toContainText('正式')
  await expect(page.locator('.reward-wallet')).not.toContainText('可用 1,000.00')
  const created=await json(await page.request.get('/api/invites?status=paid'))
  const child=created.items.find(row=>row.displayName==='正式套餐下级')
  expect(child).toBeTruthy()
  const member=await signIn(page.request,child.login,'PaidInvite_123')
  expect(member.account.id).toBe(child.id)
  expect(member.account.planCode).toBe('BASIC')
  expect(member.account.entitlementMode).toBe('BOUND')
  const detail=await json(await page.request.get('/api/account/membership'))
  expect(detail.status).toBe('PAID')
  expect(detail.planName).toBe('基础版')
  expect(detail.planSnapshot.planCode).toBe('BASIC')
})

test('reconnect ready event with unchanged revision retries a failed ledger read',async({page})=>{
  let connections=0,reads=0
  await page.route('**/api/invites/rewards/events',route=>{connections++;return route.fulfill({status:200,headers:{'content-type':'text/event-stream'},body:'event: ready\nid: unchanged-revision\ndata: {}\n\n'})})
  await page.route('**/api/invites/rewards',route=>{reads++;return connections<2?route.fulfill({status:503,json:{code:'UNAVAILABLE',message:'首次同步失败'}}):route.fulfill({json:wrap(ledger([event('reconnected')]))})})
  await login(page,'/rewards?tab=rewards');await expect(page.locator('.reward-ledger-row')).toContainText('reconnected');expect(connections).toBeGreaterThanOrEqual(2);expect(reads).toBeGreaterThanOrEqual(2)
})


test('reward array transport and local ledger metadata have separate authenticated contracts',async({page,browser})=>{
  await signIn(page.request)
  const entries=await json(await page.request.get('/api/invites/rewards'))
  const ledger=await json(await page.request.get('/api/invites/rewards-ledger?page=1'))
  expect(Array.isArray(entries)).toBe(true)
  expect(ledger.total).toBe(entries.length)
  expect(ledger.items.map(row=>row.id)).toEqual(entries.slice(0,10).map(row=>row.id))
  expect(typeof ledger.walletAmount).toBe('string')
  for(const row of entries){expect(row).not.toHaveProperty('ownerId');expect(typeof row.id).toBe('string')}
  const context=await browser.newContext()
  try {
    for(const endpoint of ['/api/invites/rewards','/api/invites/rewards-ledger'])expect((await context.request.get('http://127.0.0.1:5174'+endpoint)).status()).toBe(401)
  } finally { await context.close() }
})


test('source reward DTOs render signed amounts, nullable balances and a signed detail response',async({page})=>{
  const row={id:101,entryType:'RENEWAL_PAYMENT',title:'套餐费用',sourceAccount:'child@example.test',createdAt:'2026-11-27T12:00:00+08:00',amount:-123.45,balanceAfter:null}
  await page.route('**/api/invites/rewards',route=>route.fulfill({json:wrap([row,{...row,id:102,entryType:'CONSUMPTION_REBATE',title:'消费返利',amount:'6.78',balanceAfter:'883.33'}])}))
  await page.route('**/api/invites/rewards/101',route=>route.fulfill({json:wrap({...row,balanceBefore:'1000.00',balanceAfter:'876.55',ownerAccount:'parent@example.test',orderNo:'RN-SOURCE-FIXTURE',grossAmount:'123.45',rewardAmount:'6.78',netAmount:'116.67',planPrice:'399.00',creditAmount:'275.55'})}))
  await login(page,'/rewards?tab=rewards')
  const debit=page.locator('.reward-ledger-row').filter({hasText:'套餐费用'})
  await expect(debit).toContainText('来源：child@example.test');await expect(debit).toContainText('−123.45');await expect(debit).toContainText('余额 —')
  await expect(page.locator('.reward-ledger-row').filter({hasText:'消费返利'})).toContainText('+6.78')
  await debit.getByRole('button',{name:'查看 套餐费用 流水详情',exact:true}).click()
  const detail=page.getByRole('dialog',{name:'流水详情',exact:true})
  await expect(detail).toContainText('−¥123.45');await expect(detail).toContainText('¥876.55');await expect(detail).not.toContainText('−¥-')
  await expect(detail).toContainText('你的奖励钱包为 child@example.test 支付了 ¥123.45 套餐费用')
  await expect(detail.locator('.ledger-order-calculation')).toContainText('实际成本 ¥116.67')
  await expect(detail.locator('.ledger-order-calculation')).toContainText('旧套餐剩余价值 ¥275.55')
  await expect(detail).toContainText('parent@example.test')
  await page.setViewportSize({width:390,height:844});await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await screenshot(page,'local-source-reward-detail-mobile-2026-11-27.png')
})


test('inline rebate controls enforce raises, preserve drafts, retry failures and reconcile unknown receipts',async({page})=>{
  let child=account('rate-child');child={...child,rewardRate:5,editable:true}
  const readonly={...account('rate-readonly'),rewardRate:1,editable:false},grand={...account('rate-grand','rate-child',2),rewardRate:1,editable:false}
  const payloads=[];let phase='fail',release,started=false
  const organization=()=>{const items=[child,readonly,grand];return {self,items,directCount:2,total:3,ownRate:20,nodes:items,totalCount:3}}
  await page.route('**/api/invites/rebates',route=>phase==='postcommit-read-fail'?route.fulfill({status:503,json:{code:'TEST',message:'组织读取失败'}}):route.fulfill({json:wrap(organization())}))
  await page.route('**/api/invites/rebates/rate-child',async route=>{
    const payload=route.request().postDataJSON();payloads.push(payload)
    if(phase==='fail'){started=true;await new Promise(resolve=>release=resolve);return route.fulfill({status:503,json:{code:'TEST',message:'模拟保存失败'}})}
    child={...child,rewardRate:payload.rewardRate,revision:child.revision+1}
    return route.fulfill({json:wrap(phase==='unknown'?null:child)})
  })
  await login(page,'/rewards?tab=rebates')
  const node=page.locator('[data-org-account="rate-child"]'),input=node.getByRole('spinbutton'),save=node.getByRole('button',{name:'保存比例',exact:true})
  await expect(input).toHaveAttribute('min','5.01');await expect(input).toHaveAttribute('max','20');await expect(input).toHaveAttribute('step','0.01');await expect(save).toBeDisabled()
  for(const value of ['5','4.99','20.01','6.001']){await input.fill(value);await expect(save).toBeDisabled()}
  await expect(page.locator('[data-org-account="rate-readonly"]').getByRole('spinbutton')).toHaveCount(0)
  await expect(page.locator('[data-org-account="rate-grand"]').getByRole('spinbutton')).toHaveCount(0)
  await input.fill('7');await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(input).toHaveValue('7');await expect(save).toBeEnabled();expect(payloads).toHaveLength(0)
  await screenshot(page,'local-rebate-inline-desktop-2026-11-27.png')
  await page.setViewportSize({width:390,height:844});await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390);await screenshot(page,'local-rebate-inline-mobile-2026-11-27.png')
  await save.click();await expect.poll(()=>started).toBe(true);await expect(input).toBeDisabled();await expect(node.getByRole('button',{name:'保存中…',exact:true})).toBeDisabled()
  release();await expect(page.getByRole('alert')).toContainText('模拟保存失败');await expect(input).toHaveValue('7')
  phase='success';await save.click();await expect(page.getByRole('status')).toContainText('rate-child@example.test 的返利比例已保存');await expect(node).toContainText('当前 7.00%，只能上调');await expect(save).toBeDisabled()
  expect(payloads[1]).toEqual(payloads[0]);expect(payloads[1]).toEqual({revision:1,rewardRate:7})
  phase='unknown';await input.fill('8');await save.click();await expect(page.getByRole('alert')).toContainText('结果尚未确认');await expect(page.getByRole('status')).toHaveCount(0)
  await page.getByRole('button',{name:'刷新组织结构',exact:true}).click();await expect(node).toContainText('当前 8.00%，只能上调');await expect(input).toHaveValue('8');await expect(page.getByRole('alert')).toHaveCount(0)
  phase='postcommit-read-fail';await input.fill('9');await save.click();await expect(page.getByRole('alert')).toContainText('比例已保存，但组织刷新失败');await expect(node).toContainText('当前 9.00%，只能上调');await expect(save).toBeDisabled()
  const writes=payloads.length;phase='success';await page.getByRole('button',{name:'刷新组织结构',exact:true}).click();await expect(page.getByRole('alert')).toHaveCount(0);expect(payloads).toHaveLength(writes)
})

test('real inline rate saves update the owner-scoped organization without changing wallet events',async({page})=>{
  await signIn(page.request)
  const draft=await json(await page.request.post('/api/invites/account-drafts',{data:{}}))
  const child=await json(await page.request.post('/api/invites',{data:{draftId:draft.draftId,name:'行内比例验证',password:'InlineRate_123',confirmPassword:'InlineRate_123',rewardRate:0,planCode:'TRIAL'}}))
  const before=await json(await page.request.get('/api/invites/rewards'))
  await page.goto('/rewards?tab=rebates')
  const node=page.locator('[data-org-account="'+child.id+'"]'),input=node.getByRole('spinbutton')
  await input.fill('5.25');await node.getByRole('button',{name:'保存比例',exact:true}).click()
  await expect(node).toContainText('当前 5.25%，只能上调')
  let organization=await json(await page.request.get('/api/invites/rebates'))
  expect(organization.items.find(row=>row.id===child.id)).toMatchObject({rewardRate:5.25,revision:2,editable:true})
  await input.fill('20');await node.getByRole('button',{name:'保存比例',exact:true}).click()
  await expect(input).toHaveCount(0);await expect(node.locator('.reward-org-readonly')).toContainText('20.00%')
  organization=await json(await page.request.get('/api/invites/rebates'))
  expect(organization.items.find(row=>row.id===child.id)).toMatchObject({rewardRate:20,revision:3,editable:false})
  expect(await json(await page.request.get('/api/invites/rewards'))).toEqual(before)
})


test('paid-only registration retains an expired draft until explicit re-claim',async({page})=>{
  let claims=0
  await mockInvites(page,route=>route.fulfill({json:wrap(listing([self],1,1,{summary:{canCreateTrialAccount:false,paidRegistrationAvailable:true,walletAmount:'1000.00',registrationPlans:[{planCode:'BASIC',planName:'基础版',price:'399.00',durationDays:30,rankingLimit:100,revision:1}]}}))}))
  await page.route('**/api/invites/account-drafts',route=>{claims++;return route.fulfill({json:wrap({draftId:'paid-only-'+claims,account:'cc1234567890@qq.com',expiresAt:new Date(Date.now()+(claims===1?-1000:60000)).toISOString()})})})
  await login(page)
  const reclaim=page.getByRole('button',{name:'重新领取账号',exact:true})
  await expect(reclaim).toBeVisible();await expect(page.locator('.reward-form')).toContainText('登录账号领取已过期')
  await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(reclaim).toBeVisible();expect(claims).toBe(1)
  await reclaim.click();await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue('cc1234567890@qq.com');await expect(reclaim).toHaveCount(0);expect(claims).toBe(2)
})


test('late account refresh uses the current filter and page; incomplete snapshots retain all known rows',async({page})=>{
  let mode='initial',release,started=false
  await page.route('**/api/invites/rewards/events',route=>route.fulfill({status:503,body:''}))
  await mockInvites(page,async route=>{
    if(mode==='hold'){started=true;await new Promise(resolve=>release=resolve);return route.fulfill({json:wrap(listing([self,account('new-a'),account('new-b')]))}).catch(()=>{})}
    const result=listing([self,...Array.from({length:21},(_,i)=>account('old-'+i))])
    return route.fulfill({json:wrap(mode==='broken'?{...result,summary:{...result.summary,invitedCount:999}}:result)})
  })
  await login(page);await expect(page.locator('.reward-pagination')).toContainText('1 / 3')
  await page.getByRole('button',{name:'下一页',exact:true}).click();await page.getByRole('button',{name:'下一页',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('3 / 3')
  mode='hold';await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect.poll(()=>started).toBe(true)
  await page.getByRole('button',{name:'试用 21',exact:true}).click();await page.getByRole('button',{name:'下一页',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('2 / 3')
  release();await expect(page.locator('.reward-account')).toHaveCount(2);await expect(page.locator('.reward-pagination')).toContainText('1 / 1');await expect(page.getByRole('button',{name:'试用 2',exact:true})).toHaveAttribute('aria-pressed','true')
  mode='broken';await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(page.getByRole('alert')).toContainText('邀请账号列表不完整');await expect(page.locator('.reward-account')).toHaveCount(2);await expect(page.getByRole('button',{name:'全部 3',exact:true})).toBeVisible()
})
