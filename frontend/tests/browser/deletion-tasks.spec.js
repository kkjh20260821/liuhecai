import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const baseline=process.env.DFH_DELETION_TASKS_BASELINE==='true',base='/api/admin/lottery',panel=page=>page.locator('.dfh-lottery-manual'),strip=page=>page.getByLabel('整期删除任务',{exact:true}),dialog=page=>page.locator('.issue-deletion-dialog')
async function data(response,status=200){expect(response.status(),await response.text()).toBe(status);return(await response.json()).data}
async function login(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(ADMIN_ENTRY);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false')}
const fixture={id:'controlled-task',lotteryCode:'MACAU',issueNumber:'2026801',generation:1,revision:1,status:'RUNNING',prepared:true,fenced:true,completed:2,total:10,createdAt:'2026-11-28T00:00:00Z',updatedAt:'2026-11-28T00:00:02Z',error:null}
const reply=(route,value)=>route.fulfill({json:{code:'0',message:'Explicit controlled task list',data:value}})

test('task strip discovers a running task, reopens actual cleanup completion after returning to list and acknowledges it',async({page})=>{
 await login(page);let hold=true,job,reads=0,posts=0
 await page.route('**/api/admin/lottery/deletions?*',async route=>{
  const request=route.request();if(request.method()==='POST'){posts++;const response=await route.fetch();job=(await response.json()).data;return route.fulfill({response})}
  reads++;if(job&&hold)return reply(route,[{...job,status:'RUNNING',prepared:true,fenced:true,completed:0,total:1}]);return route.continue()
 })
 await panel(page).locator('[data-issue="2026801"]').getByRole('button',{name:'删除',exact:true}).click();await expect(dialog(page).locator('.deletion-stats')).toBeVisible();await dialog(page).getByRole('button',{name:'确认删除本期 →',exact:true}).click();await expect(dialog(page).locator('.deletion-progress')).toHaveAttribute('data-status',/QUEUED|RUNNING/);await dialog(page).getByRole('button',{name:'后台运行',exact:true}).click()
 if(baseline){await page.waitForTimeout(100);expect(await strip(page).count()).toBe(0);await fs.writeFile('../docs/verification/deletion-tasks-before-20261128.json',JSON.stringify({kind:'Actual local cleanup submitted then progress window closed',visibleTaskStrip:0,posts,reads},null,2)+'\n');return}
 await expect(strip(page).locator('[data-deletion-task]')).toHaveCount(1);await expect(dialog(page)).toHaveCount(0);hold=false
 await expect(dialog(page).locator('.deletion-progress')).toHaveAttribute('data-status','COMPLETED',{timeout:15000});await expect(panel(page).locator('[data-issue="2026801"]')).toHaveCount(0);expect(posts).toBe(1)
 const task=(await data(await page.request.get(base+'/deletions?lotteryCode=MACAU')))[0];expect(task.status).toBe('COMPLETED');expect(task.completed).toBe(task.total)
 await dialog(page).getByRole('button',{name:'确定',exact:true}).click();await expect(strip(page)).toHaveCount(0);await expect(dialog(page)).toHaveCount(0)
 await page.reload();await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false');await expect(strip(page)).toHaveCount(0);await expect(dialog(page)).toHaveCount(0)
 await fs.writeFile('../docs/verification/deletion-tasks-after-20261128.json',JSON.stringify({kind:'Actual local cleanup,controlled intermediate GET state,actual completed receipt and removed activity issue',posts,reads,taskStatus:task.status,taskId:task.id,confirmedHidden:true,reloadDoesNotInventHistory:true},null,2)+'\n')
})

test('controlled failed and active tasks use exact id, reject older revisions and retain task list through read failures',async({page})=>{
 test.skip(baseline);let current={...fixture,status:'FAILED',error:'隔离批次暂停'},fail=false,requests=0,actions=[]
 await page.route('**/api/admin/lottery/deletions**',async route=>{const request=route.request(),url=new URL(request.url());if(request.method()==='GET'&&url.pathname===base+'/deletions'){requests++;if(fail)return route.fulfill({status:503,json:{code:'TEMPORARY',message:'隔离任务读取失败'}});return reply(route,[current])}if(request.method()==='POST'&&url.pathname.endsWith('/retry')){actions.push(url.pathname);current={...current,status:'RUNNING',revision:4,error:null};return reply(route,current)}return route.continue()})
 await login(page);await expect(strip(page)).toContainText('已暂停');await expect(dialog(page)).toHaveCount(0);await strip(page).getByRole('button',{name:/查看进度/}).click();await expect(dialog(page)).toContainText('隔离批次暂停');await dialog(page).getByRole('button',{name:'继续删除',exact:true}).click();await expect(dialog(page).locator('.deletion-progress')).toHaveAttribute('data-status','RUNNING');expect(actions).toEqual([base+'/deletions/controlled-task/retry']);await dialog(page).getByRole('button',{name:'后台运行',exact:true}).click()
 const previousReads=requests;current={...current,revision:3,completed:1};await expect.poll(()=>requests,{timeout:8000}).toBeGreaterThan(previousReads);await expect(strip(page)).toContainText('2 / 10')
 fail=true;await expect(strip(page).getByRole('alert')).toContainText('隔离任务读取失败',{timeout:8000});await expect(strip(page)).toContainText('2 / 10');fail=false;current={...current,revision:5,status:'FAILED',error:'再次暂停'};await strip(page).getByRole('button',{name:'重新连接',exact:true}).click();await expect(dialog(page)).toContainText('再次暂停');await expect(strip(page).getByRole('alert')).toHaveCount(0);await dialog(page).getByRole('button',{name:'返回列表',exact:true}).click()
 await page.setViewportSize({width:390,height:844});expect(await strip(page).evaluate(el=>{const b=el.getBoundingClientRect();return b.left>=0&&b.right<=innerWidth})).toBe(true);await page.screenshot({path:'../docs/verification/deletion-tasks-mobile-20261128.png'})
})

test('old market list responses and denied sessions cannot display stale task details',async({page})=>{
 test.skip(baseline);let release,held=false,deny=false
 await page.route('**/api/admin/lottery/deletions?*',async route=>{const url=new URL(route.request().url());if(url.searchParams.get('lotteryCode')==='MACAU'){held=true;await new Promise(resolve=>release=resolve);return reply(route,[fixture]).catch(()=>{})}if(deny)return route.fulfill({status:403,json:{code:'FORBIDDEN',message:'无整期清理权限'}});return reply(route,[{...fixture,id:'hongkong-task',lotteryCode:'HONGKONG',status:'FAILED',error:'香港暂停'}])})
 await login(page);await expect.poll(()=>held).toBe(true);await panel(page).getByRole('button',{name:'香港',exact:true}).click();await expect(strip(page)).toContainText('已暂停');release();await page.waitForTimeout(150);await expect(strip(page).locator('[data-deletion-task="controlled-task"]')).toHaveCount(0);await expect(dialog(page)).toHaveCount(0)
 deny=true;await expect(strip(page).getByRole('alert')).toContainText('无整期清理权限',{timeout:8000});await expect(strip(page).locator('[data-deletion-task]')).toHaveCount(0)
})

test('exact task history cannot open a newer generation or fall back to a fresh delete confirmation',async({page})=>{
 test.skip(baseline);const older={...fixture,status:'FAILED',id:'old-task',generation:1,revision:3,error:'第一代暂停'},newer={...fixture,status:'FAILED',id:'new-task',generation:2,revision:5,error:'第二代暂停'};let omit=false,summaryReads=0
 await page.route('**/api/admin/lottery/deletions**',route=>{const url=new URL(route.request().url());if(url.pathname.endsWith('/summary')){summaryReads++;return route.continue()}if(route.request().method()==='GET')return reply(route,omit?[newer]:[older,newer]);return route.continue()})
 await login(page);await expect(strip(page).locator('[data-deletion-task]')).toHaveCount(2);await strip(page).locator('[data-deletion-task="old-task"]').click();await expect(dialog(page)).toContainText('第一代暂停');await expect(dialog(page)).not.toContainText('第二代暂停');await dialog(page).getByRole('button',{name:'返回列表',exact:true}).click()
 omit=true;await strip(page).locator('[data-deletion-task="old-task"]').click();await expect(dialog(page)).toContainText('暂未查到该删除任务');await expect(dialog(page).getByRole('button',{name:'确认删除本期 →'})).toHaveCount(0);await expect(dialog(page)).not.toContainText('第二代暂停');expect(summaryReads).toBe(0)
})

test('active task resumes on entry, waits behind an editor and session loss removes task UI',async({page})=>{
 test.skip(baseline);let tasks=[],deny=false
 await page.route('**/api/admin/lottery/deletions?*',route=>deny?route.fulfill({status:401,json:{code:'AUTH_REQUIRED',message:'当前会话已失效'}}):reply(route,tasks))
 await login(page);await panel(page).locator('[data-issue="2026802"]').getByRole('button',{name:/^(录入开奖|修改开奖)$/}).click();await expect(page.getByRole('dialog',{name:'修改开奖结果'})).toBeVisible();tasks=[fixture]
 await expect(strip(page).locator('[data-deletion-task]')).toHaveCount(1,{timeout:8000});await expect(dialog(page)).toHaveCount(0);await page.getByRole('dialog',{name:'修改开奖结果'}).getByRole('button',{name:'取消',exact:true}).click();await expect(dialog(page).locator('.deletion-progress')).toHaveAttribute('data-status','RUNNING')
 deny=true;await expect(page).toHaveURL(/login\?expired=1/,{timeout:8000});await expect(strip(page)).toHaveCount(0);await expect(dialog(page)).toHaveCount(0)
})
