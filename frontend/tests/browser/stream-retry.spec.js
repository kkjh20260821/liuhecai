import {test,expect} from '@playwright/test'
async function login(page){
 await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}})
 expect((await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}})).ok()).toBe(true)
 await page.goto('/rewards');await expect(page.getByRole('heading',{name:'邀请奖励',exact:true})).toBeVisible()
}
const instant=new Date('2026-11-28T03:00:00Z')
test('reward failures and repeated online events schedule a single 750ms retry, then exponential delay',async({page})=>{
 await page.clock.install({time:instant});await page.clock.pauseAt(new Date(instant.getTime()+1000));await page.addInitScript(()=>Math.random=()=>0)
 let requests=0;await page.route('**/api/invites/rewards/events',route=>{requests++;return route.fulfill({status:503,body:''})})
 await login(page);await expect.poll(()=>requests).toBe(1);await expect(page.locator('.reward-connection-notice')).toContainText('暂不可用')
 await page.evaluate(()=>{window.dispatchEvent(new Event('online'));window.dispatchEvent(new Event('online'))});expect(requests).toBe(1)
 await page.clock.fastForward(749);expect(requests).toBe(1);await page.clock.fastForward(1);await expect.poll(()=>requests).toBe(2)
 await page.clock.fastForward(1499);expect(requests).toBe(2);await page.clock.fastForward(1);await expect.poll(()=>requests).toBe(3)
 await page.goto('/tutorials');await page.clock.fastForward(30000);expect(requests).toBe(3)
})
test('reward unauthorized stream does not reconnect on online or a later timer',async({page})=>{
 await page.clock.install({time:instant});await page.clock.pauseAt(new Date(instant.getTime()+1000))
 let requests=0;await page.route('**/api/invites/rewards/events',route=>{requests++;return route.fulfill({status:401,body:''})})
 await login(page);await expect(page.locator('.reward-connection-notice')).toContainText('登录状态已失效')
 await page.evaluate(()=>window.dispatchEvent(new Event('online')));await page.clock.fastForward(90000);expect(requests).toBe(1)
})
test('online preserves an active reward connection and navigation aborts it',async({page})=>{
 await page.addInitScript(()=>{
  const original=window.fetch.bind(window);window.retryProbe={calls:0,signal:null}
  window.fetch=(url,options)=>{
   if(!String(url).includes('/api/invites/rewards/events'))return original(url,options)
   window.retryProbe.calls++;window.retryProbe.signal=options.signal
   return Promise.resolve(new Response(new ReadableStream({start(controller){controller.enqueue(new TextEncoder().encode('event: ready\nid: live\n\n'))}}),{headers:{'content-type':'text/event-stream'}}))
  }
 })
 await login(page);await expect.poll(()=>page.evaluate(()=>retryProbe.calls)).toBe(1)
 await page.evaluate(()=>{window.dispatchEvent(new Event('online'));window.dispatchEvent(new Event('online'))})
 await expect.poll(()=>page.evaluate(()=>({calls:retryProbe.calls,aborted:retryProbe.signal.aborted}))).toEqual({calls:1,aborted:false})
 await page.getByRole('link',{name:'数据中心',exact:true}).click();await expect.poll(()=>page.evaluate(()=>retryProbe.signal.aborted)).toBe(true)
})
