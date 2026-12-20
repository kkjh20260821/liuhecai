import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import crypto from 'node:crypto'
const source=await fs.readFile('../docs/evidence/live-assets-2026-11-28/AdminDashboardView-rfVzssnD.js','utf8'),start=source.indexOf('cn.value.length||$t.value?(l(),D(`div`,Ym'),end=source.indexOf(',It.value.length||xt.value?',start)
if(start<0||end<start)throw Error('Source task strip template boundaries changed')
const fragment=source.slice(start,end),css=await fs.readFile('../docs/evidence/live-assets-2026-11-28/AdminDashboardView-DEMjf-T-.css','utf8'),rules=css.match(/[^{}]*deletion-task-strip[^{}]*\{[^{}]*\}/g).join('\n')
test('retained deployed task strip template matches queued/complete layouts at desktop and mobile widths',async({page})=>{
 let data=[];await page.route('**/api/admin/lottery/deletions?*',route=>route.fulfill({json:{code:'0',data}}));await page.goto('/');await page.setContent('<html><head><style>*{box-sizing:border-box}body{margin:0;font-family:Inter,-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;font-size:12px;line-height:normal}.dfh-lottery-manual{padding:16px;min-width:0}button{font-family:inherit}</style></head><body><div class="dfh-lottery-manual"><div id="comparison-root"></div></div></body></html>');await page.addStyleTag({content:rules});const cases=[]
 for(const width of [1440,800,390])for(const status of ['QUEUED','COMPLETED']){
  await page.setViewportSize({width,height:1000});data=[{id:'one',lotteryCode:'MACAU',issueNumber:'2026801',status,generation:1,revision:1,prepared:status==='COMPLETED',fenced:status==='COMPLETED',total:status==='COMPLETED'?10:0,completed:status==='COMPLETED'?10:0,createdAt:'2026-11-28T00:00:00Z',updatedAt:'2026-11-28T00:00:10Z'}]
  const result=await page.evaluate(async({fragment,rows})=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Local=(await import('/src/components/AdminDeletionTasks.vue')).default
   const bindings={cn:{value:rows},$t:{value:''},l:Vue.openBlock,D:Vue.createElementBlock,E:Vue.createElementVNode,T:Vue.Fragment,n:Vue.renderList,O:Vue.normalizeClass,w:Vue.createTextVNode,v:Vue.toDisplayString,x:Vue.createCommentVNode,a:value=>value,gp:job=>job.status==='COMPLETED'?'删除完成':'等待开始',ln:()=>{},yn:()=>{},Ym:{class:'deletion-task-strip'},Xm:['onClick'],Zm:{role:'alert'}}
   const render=new Function(...Object.keys(bindings),'return(e,r)=>('+fragment+')')(...Object.values(bindings)),Source={__scopeId:'data-v-adb2cc94',render}
   async function measure(component,props,isLocal){const el=document.querySelector('#comparison-root'),app=Vue.createApp(component,props),instance=app.mount(el);if(isLocal&&rows[0].status==='COMPLETED')instance.ingest(rows[0]);await Vue.nextTick();await new Promise(resolve=>setTimeout(resolve,100));const values={};for(const selector of ['.deletion-task-strip','.deletion-task-strip>button','.deletion-task-strip i','.deletion-task-strip span']){const node=el.querySelector(selector),rect=node.getBoundingClientRect(),style=getComputedStyle(node);values[selector]={rect:[rect.x,rect.y,rect.width,rect.height],styles:[style.color,style.fontSize,style.backgroundColor,style.padding,style.gap,style.borderRadius]}}app.unmount();return values}
   return {source:await measure(Source,{},false),local:await measure(Local,{market:'MACAU',sessionKey:'fixture',enabled:true,blocked:false},true)}
  },{fragment,rows:data})
  let maxDelta=0,checks=0;for(const selector of Object.keys(result.source)){const a=result.source[selector],b=result.local[selector];expect(b.styles).toEqual(a.styles);for(let i=0;i<4;i++){const delta=Math.abs(a.rect[i]-b.rect[i]);maxDelta=Math.max(maxDelta,delta);expect(delta,`${width}/${status}/${selector}/${i}`).toBeLessThanOrEqual(.1);checks++}}cases.push({width,status,checks,maxDelta,passed:true})
 }
 await fs.writeFile('../docs/verification/deletion-tasks-visual-20261128.json',JSON.stringify({kind:'Retained source compiled strip on local page;queued and completed states only,not source live runtime',sourceSha256:crypto.createHash('sha256').update(source).digest('hex'),cases,passed:true},null,2)+'\n')
})
