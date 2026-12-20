import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import crypto from 'node:crypto'
const source=await fs.readFile('../docs/evidence/live-assets-2026-11-28/AdminDashboardView-rfVzssnD.js','utf8'),begin=source.indexOf('function mp('),end=source.indexOf(',Yp=e=>',begin)
if(begin<0||end<begin)throw Error('Retained source component boundaries changed')
const componentSource=source.slice(begin,end)+';return Jp'
test('retained deployed task template and CSS match desktop and mobile geometry',async({page})=>{
 const errors=[];page.on('pageerror',error=>errors.push(error.message));await page.goto('/');await page.setContent('<html><head><style>body{font-family:Inter,-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;font-size:12px;color:#202938;line-height:normal}*{box-sizing:border-box}button{font-family:inherit}</style></head><body><div id="comparison-root"></div></body></html>')
 const cases=[]
 for(const width of [1440,800,390])for(const status of ['QUEUED','RUNNING','FAILED','CANCELLED','COMPLETED']){
  await page.setViewportSize({width,height:1000});const prepared=['RUNNING','COMPLETED'].includes(status),job={id:'reference-job',lotteryCode:'MACAU',issueNumber:'2026801',status,prepared,fenced:prepared,phase:status==='COMPLETED'?7:4,total:prepared?10:0,completed:status==='COMPLETED'?10:prepared?4:0,createdAt:'2026-11-28T00:00:00Z',updatedAt:'2026-11-28T00:00:20Z',finishedAt:['CANCELLED','COMPLETED'].includes(status)?'2026-11-28T00:00:20Z':null,error:null}
  const result=await page.evaluate(async({componentSource,job})=>{
   const Vue=await import('/node_modules/.vite/deps/vue.js'),Local=(await import('/src/components/IssueDeletionTask.vue')).default
   const bindings={Z:(component,fields)=>{for(const [key,value] of fields)component[key]=value;return component},y:Vue.defineComponent,p:Vue.ref,C:Vue.computed,o:Vue.watch,d:Vue.nextTick,r:Vue.onBeforeUnmount,l:Vue.openBlock,D:Vue.createElementBlock,E:Vue.createElementVNode,w:Vue.createTextVNode,v:Vue.toDisplayString,T:Vue.Fragment,n:Vue.renderList,O:Vue.normalizeClass,x:Vue.createCommentVNode,$:Vue.withModifiers}
   const Source=new Function(...Object.keys(bindings),componentSource)(...Object.values(bindings)),selectors=['.purge-dialog','.purge-panel','.purge-eyebrow','.purge-heading','.purge-symbol','h2','.purge-description','.purge-steps','.purge-progress-card','.purge-progress-label','progress','.purge-count','.purge-details','.purge-footer']
   async function measure(component,props){const root=document.querySelector('#comparison-root'),app=Vue.createApp(component,props);app.mount(root);await Vue.nextTick();await Vue.nextTick();await new Promise(resolve=>requestAnimationFrame(resolve));const values=Object.fromEntries(selectors.map(selector=>{const el=root.querySelector(selector);if(!el)return [selector,null];const rect=el.getBoundingClientRect(),style=getComputedStyle(el);return [selector,{rect:[rect.x,rect.y,rect.width,rect.height],style:[style.fontSize,style.color,style.backgroundColor,style.borderRadius,style.padding,style.display]}]}));app.unmount();return values}
   return {source:await measure(Source,{job,busy:false}),local:await measure(Local,{job,market:'MACAU',issue:job.issueNumber,busy:false,loading:false,error:'',connectionError:'',uncertain:false})}
  },{componentSource,job})
  let checks=0,maxDelta=0
  for(const selector of Object.keys(result.source)){const a=result.source[selector],b=result.local[selector];expect(!!b,`${width}/${status}/${selector} existence`).toBe(!!a);if(!a)continue;expect(b.style,`${width}/${status}/${selector} styles`).toEqual(a.style);for(let i=0;i<4;i++){const delta=Math.abs(a.rect[i]-b.rect[i]);maxDelta=Math.max(maxDelta,delta);expect(delta,`${width}/${status}/${selector}/${i}`).toBeLessThanOrEqual(.1);checks++}}
  cases.push({width,status,geometryChecks:checks,maxDelta,passed:true})
 }
 expect(errors).toEqual([]);await fs.writeFile('../docs/verification/deletion-current-visual-20261128.json',JSON.stringify({kind:'Retained deployed Vue component rendered offline against local component;not source authenticated runtime',sourceSha256:crypto.createHash('sha256').update(source).digest('hex'),cases,passed:true,adaptations:['Local phase labels derive fixed-list committed counts','Local completion description excludes source issue/draw removal','Source database blockers and auto-retry fields not fabricated']},null,2)+'\n')
})
