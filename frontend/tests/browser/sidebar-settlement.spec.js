import {test,expect} from '@playwright/test'
import path from 'node:path'
const base='/api/admin/lottery',query='?lotteryCode=MACAU',label=(page,id)=>page.locator(`.salesperson[data-person-id="${id}"] .sidebar-settlement`)
async function data(response,status=200){expect(response.status(),await response.text()).toBe(status);return(await response.json()).data}
async function login(page){await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}));await page.goto('/sales');await expect(label(page,'manager')).toBeVisible()}
async function admin(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))}
async function settle(page,action='settle-task'){
 const job=await data(await page.request.post(base+'/issues/2026801/'+action+query,{data:{},headers:{'Idempotency-Key':crypto.randomUUID()}}));await expect.poll(async()=>{const t=await data(await page.request.get(base+'/operations/'+job.id+query));return t.status}).toBe('COMPLETED');return job
}
test('actual settle and undo refresh signed sidebar values through account SSE without reload',async({page})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));expect((await page.request.get('/api/bets/settlements'+query+'&issueNumber=2026801')).status()).toBe(401);await login(page)
 await expect(label(page,'manager')).toHaveText('结 待结算');await expect(label(page,'settlement-person')).toHaveText('结 待结算');await expect(label(page,'1')).toHaveText('结 0.00')
 const response=await page.request.get('/api/bets/settlements'+query+'&issueNumber=2026801');expect(response.headers()['cache-control']).toBe('no-store');expect((await response.json()).data.some(r=>r.salespersonId==='manager')).toBe(true)
 expect((await page.request.get('/api/bets/settlements'+query+'&issueNumber=2026802')).status()).toBe(409);expect((await page.request.post('/api/bets/settlements'+query,{data:{}})).status()).toBe(405)
 await admin(page);const policy=await data(await page.request.get(base+'/settlement-policy'+query));await data(await page.request.put(base+'/settlement-policy'+query,{data:{expectedRevision:policy.revision,modelVersion:policy.modelVersion,oddsMode:'GROSS'}}));await settle(page)
 await expect(label(page,'manager')).toHaveText('结 +460.40',{timeout:10000});await expect(label(page,'settlement-person')).toHaveText('结 -9.60');await expect(label(page,'manager')).toHaveClass(/positive/);await expect(label(page,'settlement-person')).toHaveClass(/negative/)
 await page.setViewportSize({width:390,height:844});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);await page.screenshot({path:path.resolve('../docs/verification/local-sidebar-settlement-mobile-20261128.png')});await page.setViewportSize({width:1440,height:1000})
 await settle(page,'undo-task');await expect(label(page,'manager')).toHaveText('结 待结算',{timeout:10000});await expect(label(page,'settlement-person')).toHaveText('结 待结算');expect(errors).toEqual([])
})
test('network failure retains last verified value as stale, then recovers and isolates HK scope',async({page})=>{
 await login(page);await admin(page);await settle(page);await expect(label(page,'manager')).toHaveText('结 +460.40',{timeout:10000})
 const failed=route=>route.abort('failed');await page.route('**/api/bets/settlements?**',failed);await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(label(page,'manager')).toHaveText('结 +460.40 · 未更新');await expect(label(page,'manager')).toHaveAttribute('title',/上次结果/)
 await page.unroute('**/api/bets/settlements?**',failed);await page.evaluate(()=>window.dispatchEvent(new Event('online')));await expect(label(page,'manager')).toHaveText('结 +460.40')
 await page.locator('.lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();await expect(label(page,'manager')).toHaveText('结 0.00');await expect(label(page,'settlement-person')).toHaveText('结 待结算');await expect(label(page,'manager')).toHaveAttribute('title',/香港/)
 await page.locator('.lottery-tabs').getByRole('button',{name:'澳门',exact:true}).click();await expect(label(page,'manager')).toHaveText('结 +460.40')
})
test('late old market response cannot overwrite current sidebar and does not expose another account',async({page})=>{
 await login(page);await expect(label(page,'manager')).toHaveText('结 +460.40');let release,held=false;const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/settlements?lotteryCode=MACAU&*',async route=>{held=true;const result=await route.fetch();await gate;await route.fulfill({response:result})},{times:1})
 await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect.poll(()=>held).toBe(true);await page.locator('.lottery-tabs').getByRole('button',{name:'香港',exact:true}).click();await expect(label(page,'manager')).toHaveText('结 0.00');release();await expect(label(page,'manager')).toHaveText('结 0.00');await expect(label(page,'manager')).toHaveAttribute('title',/香港/)
 const child=await page.context().browser().newContext({baseURL:'http://127.0.0.1:5174'});try{const childPage=await child.newPage();await data(await child.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await child.request.post('/api/auth/login',{data:{username:'settlement-child@example.test',password:'Fixture_12345'}}));await childPage.goto('/sales');await expect(childPage.locator('.salesperson')).toHaveCount(1);await expect(label(childPage,'manager')).toHaveText('结 +460.40');const rows=await data(await child.request.get('/api/bets/settlements?lotteryCode=MACAU&issueNumber=2026801'));expect(rows).toHaveLength(1);expect(rows[0].email).toBe('settlement-child@example.test')}finally{await child.close()}
})
