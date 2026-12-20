import fs from 'node:fs/promises'
import path from 'node:path'
// Static transcription of retained InsertOrderDialog; scoped source CSS remains untouched.
export async function sourceInsertHtml(){
 const dir=path.resolve('../docs/evidence/live-assets-2026-11-27')
 const css=await fs.readFile(path.join(dir,'index-DcC56Mes.css'),'utf8')+'\n'+await fs.readFile(path.join(dir,'SalesView-DJ0RjVYw.css'),'utf8')
 return `<!doctype html><html><head><style>${css}</style></head><body><div class="insert-order-mask" data-v-838184ae><section class="insert-order-dialog" role="dialog" aria-modal="true" aria-labelledby="insert-order-title" data-v-838184ae><header data-v-838184ae><h3 id="insert-order-title" data-v-838184ae>在此订单下方插入</h3><button type="button" data-v-838184ae>关闭</button></header><p data-v-838184ae>示例业务员 · 澳门 2026327 · 目标单号 order_replay</p><blockquote data-v-838184ae>特码21各10\n平码22各20</blockquote><textarea rows="6" maxlength="2000" aria-label="插入订单原文" placeholder="请输入要插入的订单原文" data-v-838184ae>特码23各2.50</textarea><p role="alert" data-v-838184ae>插入失败，请重试</p><footer data-v-838184ae><button type="button" data-v-838184ae>插入并入账</button></footer></section></div></body></html>`
}
export function insertMetrics(root){
 const origin=root.getBoundingClientRect(),out={}
 for(const selector of ['.insert-order-dialog','header','h3','header button','p','blockquote','textarea','footer','footer button']){
  [...root.querySelectorAll(selector)].forEach((el,i)=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);out[`${selector}:${i}`]={x:r.x-origin.x,y:r.y-origin.y,width:r.width,height:r.height,font:parseFloat(s.fontSize),line:s.lineHeight,color:s.color,background:s.backgroundColor,radius:s.borderRadius}})
 }
 return out
}
