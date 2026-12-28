import {test,expect} from '@playwright/test'
const { adminEntryPaths } = require('./adminEntryPaths')
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminEntryPaths()
import fs from 'node:fs/promises'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/lottery/deletions',query='?lotteryCode=MACAU',baseline=process.env.DFH_DELETION_CURRENT_BASELINE==='true'
const modal=page=>page.locator('.issue-deletion-dialog')
async function data(response){expect(response.ok(),await response.text()).toBe(true);return(await response.json()).data}
async function admin(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(ADMIN_ENTRY);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(page.locator('.dfh-lottery-manual .admin-lottery')).toHaveAttribute('aria-busy','false')}
async function open(page){await page.locator('[data-issue="2026801"]').getByRole('button',{name:/删除|查看清理结果/}).click();await expect(modal(page)).toBeVisible()}
const queued={id:'controlled-purge',lotteryCode:'MACAU',issueNumber:'2026801',generation:1,revision:1,status:'QUEUED',prepared:false,fenced:false,completed:0,total:0,createdAt:'2026-11-28T00:00:00Z',updatedAt:'2026-11-28T00:00:01Z',finishedAt:null,error:null}
const reply=(route,value)=>route.fulfill({json:{code:'0',message:'Explicit controlled webpage DTO',data:value}})

test('controlled lost retry and cancel receipts recover original task; older revisions cannot undo progress',async({page})=>{
 test.skip(baseline);await admin(page);let current={...queued,status:'FAILED',revision:2,error:'Controlled pause before preparation'},lose='retry',reads=0,actions=[]
 await page.route('**/api/admin/lottery/deletions**',async route=>{const request=route.request(),url=new URL(request.url());if(request.method()==='GET'&&url.pathname===base){reads++;return reply(route,[current])}if(request.method()==='POST'&&/\/(retry|cancel)$/.test(url.pathname)){const action=url.pathname.split('/').pop();actions.push(action);current={...current,revision:current.revision+1,status:action==='retry'?'QUEUED':'CANCELLED',error:null,finishedAt:action==='cancel'?'2026-11-28T00:00:30Z':null};if(lose===action)return route.abort('failed');return reply(route,current)}return route.continue()})
 await open(page);await expect(modal(page)).toContainText('删除尚未完成');await expect(modal(page).getByRole('progressbar')).toHaveCount(0);await expect(modal(page).getByText('确认范围',{exact:true})).toHaveAttribute('aria-current','step')
 await modal(page).getByRole('button',{name:'继续删除',exact:true}).click();await expect(modal(page).locator('.deletion-progress')).toHaveAttribute('data-status','QUEUED');await expect(modal(page).getByRole('alert')).toHaveCount(0)
 lose='cancel';await modal(page).getByRole('button',{name:'取消等待',exact:true}).click();await expect(modal(page).locator('.deletion-progress')).toHaveAttribute('data-status','CANCELLED');await expect(modal(page).getByRole('alert')).toHaveCount(0);expect(actions).toEqual(['retry','cancel']);expect(reads).toBeGreaterThanOrEqual(3)
 await modal(page).getByRole('button',{name:'确定',exact:true}).click()
 current={...queued,id:'controlled-purge-next',generation:2,revision:10,status:'RUNNING',prepared:true,fenced:true,total:10,completed:4};await open(page);await expect(modal(page).getByRole('progressbar')).toHaveAttribute('value','40');await expect(modal(page).getByText('分批清理',{exact:true})).toHaveAttribute('aria-current','step');await expect(modal(page).getByRole('button',{name:/取消/})).toHaveCount(0)
 current={...current,revision:9,completed:1};await expect.poll(()=>reads).toBeGreaterThan(4);await expect(modal(page).getByRole('progressbar')).toHaveAttribute('value','40')
 current={...current,revision:11,completed:10};await expect(modal(page).getByRole('progressbar')).toHaveAttribute('value','99');await expect(modal(page).getByText('校验结果',{exact:true})).toHaveAttribute('aria-current','step')
 await page.setViewportSize({width:390,height:844});expect(await modal(page).evaluate(el=>{const b=el.getBoundingClientRect();return b.left>=0&&b.right<=innerWidth&&b.top>=0&&b.bottom<=innerHeight})).toBe(true);await page.screenshot({path:'../docs/verification/deletion-current-mobile-20261128.png'})
 current={...current,revision:12,status:'COMPLETED',finishedAt:'2026-11-28T00:02:30Z'};await expect(modal(page).getByRole('progressbar')).toHaveAttribute('value','100');await expect(modal(page)).toContainText('2 分 30 秒');await expect(modal(page).locator('.purge-steps .passed')).toHaveCount(3)
})

test('lost actual submit receipt automatically reads the authoritative task without duplicate submission',async({page})=>{
 await admin(page);await open(page);await expect(modal(page).locator('.deletion-stats')).toBeVisible();let submitted=0,reads=0,uncertain=false
 await page.route('**/api/admin/lottery/deletions?*',async route=>{
  if(route.request().method()==='POST'){submitted++;await route.fetch();uncertain=true;return route.abort('failed')}
  if(uncertain)reads++;return route.continue()
 })
 await modal(page).getByRole('button',{name:'确认删除本期 →',exact:true}).click()
 if(baseline){await page.waitForTimeout(800);await expect(modal(page).getByRole('button',{name:'查询任务状态',exact:true})).toBeVisible();expect(reads).toBe(0)}
 else{await expect(modal(page).locator('.deletion-progress')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});await expect(modal(page).getByRole('alert')).toHaveCount(0);expect(reads).toBeGreaterThan(0);await expect(modal(page).getByRole('progressbar')).toHaveAttribute('value','100')}
 expect(submitted).toBe(1);await fs.writeFile(`../docs/verification/deletion-current-${baseline?'before':'after'}-20261128.json`,JSON.stringify({kind:'Actual local multi-owner cleanup;source financial equivalence not asserted',submitted,reads,status:await modal(page).locator('.deletion-progress').getAttribute('data-status')},null,2)+'\n')
 if(baseline)return
 await modal(page).getByRole('button',{name:'确定',exact:true}).click();await expect(page.locator('[data-issue="2026801"]')).toHaveCount(0)
 const tasks=await data(await page.request.get(base+query));expect(tasks).toHaveLength(1);expect(tasks[0].completed).toBe(tasks[0].total)
 expect((await page.request.get('/api/admin/order-statistics/trace/settlement-win?ownerUserId=demo-account&salespersonId=manager')).status()).toBe(404)
 expect((await page.request.get('/api/admin/order-statistics/trace/deletion-next?ownerUserId=demo-account&salespersonId=manager')).status()).toBe(200)
 expect((await data(await page.request.get('/api/admin/lottery/issues'+query))).items.some(row=>row.issueNumber==='2026801')).toBe(false)
})

