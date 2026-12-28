import {test,expect} from '@playwright/test'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const base='/api/admin/lottery',panel=page=>page.locator('.dfh-lottery-manual'),dialog=page=>page.getByRole('dialog',{name:/修改开奖结果/})
const balls=[1,2,3,4,5,6,7].map(n=>({number:String(n).padStart(2,'0'),color:'red',zodiac:'马'}))
async function value(response){expect(response.status()).toBe(200);return(await response.json()).data}
async function setup(page){
 await value(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))
 const current=await value(await page.request.get(base+'/current?lotteryCode=MACAU'))
 let row=(await value(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'))).items.find(r=>r.issueNumber===current.issueNumber)
 const clock=Date.now();await value(await page.request.put(base+'/issues/'+row.issueNumber+'?lotteryCode=MACAU',{data:{requestId:crypto.randomUUID(),expectedRevision:row.revision,openAt:new Date(clock-7200000).toISOString(),drawAt:new Date(clock-3600000).toISOString(),numbers:[]}}))
 await page.goto(ADMIN_ENTRY);await page.getByRole('button',{name:'开奖管理',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false')
 row=(await value(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'))).items.find(r=>r.issueNumber===current.issueNumber)
 const index=(await value(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'))).items.findIndex(r=>r.issueNumber===row.issueNumber)
 for(let i=0;i<Math.floor(index/20);i++){await panel(page).getByRole('button',{name:'下一页',exact:true}).click();await expect(panel(page).locator('.admin-lottery')).toHaveAttribute('aria-busy','false')}
 return row
}
async function open(page,row){await panel(page).locator(`[data-issue="${row.issueNumber}"]`).getByRole('button',{name:'录入开奖',exact:true}).click();await expect(dialog(page)).toBeVisible()}
async function source(page,row,{issue=row.issueNumber,delay}={}){
 await page.route('**/api/admin/lottery/sources?lotteryCode=MACAU',async route=>{
  const response=await route.fetch(),json=await response.json()
  if(delay)await delay
  json.data.logs=[{id:'test-sync',sourceName:'验收采集源',revision:1,purpose:'SYNC',status:'SYNCED',createdAt:new Date().toISOString(),message:'synced',snapshot:JSON.stringify({lotteryCode:'MACAU',drawnIssueNumber:issue,issueNumber:String(Number(issue)+1),drawDate:row.businessDate,nextDrawDate:'2099-12-31',winningNumbers:balls})}]
  await route.fulfill({response,json})
 })
}
test('opening an empty result auto-fills exactly the selected collected draw and saves only on confirmation',async({page})=>{
 const row=await setup(page);await source(page,row);let writes=0
 page.on('request',r=>{if(r.method()==='PUT'&&r.url().includes('/issues/'))writes++})
 await open(page,row);await expect(dialog(page).getByRole('status')).toContainText('已自动填写')
 for(let i=1;i<=7;i++)await expect(dialog(page).getByLabel(i===7?'特码':'正码'+i,{exact:true})).toHaveValue(String(i).padStart(2,'0'))
 expect(writes).toBe(0)
 await dialog(page).getByRole('button',{name:'保存修改',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
 const saved=(await value(await page.request.get(base+'/issues?lotteryCode=MACAU&pageSize=100'))).items.find(r=>r.issueNumber===row.issueNumber)
 expect(saved.winningNumbers.map(b=>b.number)).toEqual(balls.map(b=>b.number));expect(writes).toBe(1)
})
test('the previous drawn issue never fills the current issue, even if its next-issue field matches',async({page})=>{
 const row=await setup(page);await source(page,row,{issue:String(Number(row.issueNumber)-1)});await open(page,row)
 await expect(dialog(page).getByRole('status')).toContainText('尚未采集到本期完整开奖结果')
 for(let i=1;i<=7;i++)await expect(dialog(page).getByLabel(i===7?'特码':'正码'+i,{exact:true})).toHaveValue('')
})
test('a late response cannot replace hand-entered numbers or populate a newly opened editor',async({page})=>{
 const row=await setup(page);let release;const pending=new Promise(resolve=>{release=resolve});await source(page,row,{delay:pending});await open(page,row)
 await dialog(page).getByLabel('正码1',{exact:true}).fill('49');release()
 await expect(dialog(page).getByRole('status')).toContainText('已保留手工输入')
 await expect(dialog(page).getByLabel('正码1',{exact:true})).toHaveValue('49')
 await expect(dialog(page).getByLabel('特码',{exact:true})).toHaveValue('')
 page.once('dialog',d=>d.accept());await dialog(page).getByRole('button',{name:'取消',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
 await page.unroute('**/api/admin/lottery/sources?lotteryCode=MACAU');await open(page,row)
 await expect(dialog(page).getByRole('status')).toContainText('尚未采集到本期完整开奖结果');await expect(dialog(page).getByLabel('正码1',{exact:true})).toHaveValue('')
})
