import fs from 'node:fs/promises'
import path from 'node:path'
import {traceRuleVersion} from '../../../src/domain/quickTraceDisplay.js'
const evidence=path.resolve('../docs/evidence/live-assets-2026-11-27')
export async function sourceDialog(page,row,fixture){
 fixture={...fixture,ruleSetVersion:traceRuleVersion(fixture)}
 let code=await fs.readFile(path.join(evidence,'QuickParseTracePage-BL5ASd9o.js'),'utf8')
 code=code.replace(/^import\{[^;]+;/,'import {renderList as e,unref as t,watch as n,openBlock as r,withDirectives as i,onMounted as a,ref as o,createBlock as ee,toDisplayString as s,defineComponent as c,createCommentVNode as l,computed as u,createTextVNode as d,Fragment as f,createElementVNode as p,createElementBlock as m,normalizeClass as h} from "/node_modules/.vite/deps/vue.js";')
 code=code.replace(/import\{[^;]+;import|import\{[^;]+;var v=/,match=>match.endsWith('var v=')?'import {withKeys as g,vModelText as ne,withModifiers as ae} from "/node_modules/.vite/deps/vue.js";const te=async()=>window.traceFixture,ie=async()=>[],_=((component,props)=>{for(const [key,value]of props)component[key]=value;return component}),re=()=>{throw Error("read-only replay")},oe=re,se=re;var v=':match)
 // Keep the compiled setup and render unchanged; only dependency imports are adapted.
 if(code.includes('from"./index-'))throw Error('Unadapted application import')
 await page.route('**/__trace_source__/component.js',route=>route.fulfill({contentType:'text/javascript',body:code}))
 const css=await fs.readFile(path.join(evidence,'QuickParseTracePage-BCAFnWg_.css'),'utf8')
 const parent=(await fs.readFile(path.join(evidence,'SalesView-DJ0RjVYw.css'),'utf8')).split('.order-text-dialog')[0]
 await page.addStyleTag({content:css+'\n'+parent})
 await page.evaluate(async({row,fixture})=>{
  const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))
  window.traceFixture=fixture
  const mask=document.createElement('div');mask.className='trace-modal-mask';mask.setAttribute('data-v-be6b921b','')
  mask.innerHTML=`<section class="trace-modal" role="dialog" aria-label="保留源模板重放"><header class="trace-modal-header"><div class="trace-modal-title"><span class="trace-icon">🔎</span><div><h2>解析过程</h2><small>订单 #${esc(row.id)} · 当前规则核对</small></div></div><div class="trace-order-meta"><span class="market macau">澳门</span><span>期号 <b>${esc(row.issueNumber)}</b></span><span>业务员 <b>${esc(row.salespersonName)}</b></span><span>原金额 <b>¥ ${Number(row.totalAmount).toLocaleString('zh-CN',{maximumFractionDigits:2})}</b></span><span class="status pending">待开奖</span></div><button class="trace-close" aria-label="关闭源重放"><i></i><i></i></button></header><div class="trace-modal-scroll"></div><footer class="trace-modal-footer"><span>本页只读核对</span><button>完成查看</button></footer></section>`
  for(const el of mask.querySelectorAll('*'))el.setAttribute('data-v-be6b921b','')
  document.body.append(mask)
  const Vue=await import('/node_modules/.vite/deps/vue.js'),{t:Source}=await import('/__trace_source__/component.js')
  window.traceSourceApp=Vue.createApp({render:()=>Vue.h(Source,{orderId:row.id,initialRawText:row.rawText,issueNumber:row.issueNumber,defaultLotteryCode:row.lotteryCode,sourceAmount:Number(row.totalAmount),embedded:true,autoAnalyze:true})})
  window.traceSourceApp.mount(mask.querySelector('.trace-modal-scroll'))
 },{row,fixture})
 await page.getByRole('dialog',{name:'保留源模板重放'}).locator('.gate-card').waitFor()
}
export async function metrics(dialog){
 return dialog.evaluate(root=>{
  const box=root.getBoundingClientRect(),out={}
  const elements={modal:root,header:root.querySelector('.trace-modal-header,.trace-modal-heading'),title:root.querySelector('.trace-modal-title h2,.trace-modal-heading h2'),editor:root.querySelector('textarea'),sectionTitle:root.querySelector('.section-heading h2,.section-heading h3'),card:root.querySelector('.result-card'),summary:root.querySelector('.embedded-clause-summary>p'),formula:root.querySelector('.embedded-clause-summary>footer'),gate:root.querySelector('.gate-card')}
  for(const[key,el]of Object.entries(elements)){const r=el.getBoundingClientRect(),s=getComputedStyle(el);out[key]={x:r.x-box.x,y:r.y-box.y,width:r.width,height:r.height,font:parseFloat(s.fontSize)}}
  return out
 })
}
