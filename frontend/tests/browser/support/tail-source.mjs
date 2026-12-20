import fs from 'node:fs/promises'
import path from 'node:path'

// Static HTML transcription of the retained SalesView tail render branch, not a live source page.
export async function sourceTailHtml(mode){
 const dir=path.resolve('../docs/evidence/live-assets-2026-11-27')
 const css=(await fs.readFile(path.join(dir,'index-DcC56Mes.css'),'utf8'))+'\n'+await fs.readFile(path.join(dir,'SalesView-DJ0RjVYw.css'),'utf8')
 const red=[1,2,7,8,12,13,18,19,23,24,29,30,34,35,40,45,46],blue=[3,4,9,10,14,15,20,25,26,31,36,37,41,42,47,48]
 const cards=group=>Array.from({length:10},(_,tail)=>{
  const selected=mode==='normal'?[0,1,2,3]:group==='heads'?[0]:[1,2,3,4],other=mode==='normal'?[]:group==='heads'?[1,2,3,4]:[0]
  const balls=Array.from({length:49},(_,i)=>i+1).filter(n=>n%10===tail).map(n=>`<i class="ball-${red.includes(n)?'red':blue.includes(n)?'blue':'green'}">${String(n).padStart(2,'0')}</i>`).join('')
  return `<button aria-pressed="${selected.includes(tail)}" class="${selected.includes(tail)?'selected':''} ${other.includes(tail)?'assigned-elsewhere':''}"><b>${tail}${mode==='drag'?' ':''}尾</b><span class="play-number-balls">${balls}</span></button>`
 }).join('')
 const selection=mode==='normal'?`<section data-tail-panel class="combo-selection category-mode">${cards()}</section>`:`<section data-tail-panel class="drag-panel category-drag"><div class="drag-columns">${['heads','tails'].map(group=>`<div class="drag-group"><h3><span>${group==='heads'?'胆码':'拖码'}</span><small>已选 ${group==='heads'?1:4} 个</small></h3><div class="drag-category-grid">${cards(group)}</div></div>`).join('')}</div><p>提示：拖头模式记为包含所有胆码并从拖码补足到 3 个尾数的所有组合。</p></section>`
 return `<!doctype html><html><head><style>${css}</style></head><body><div class="dfh-page tail-play-page" style="display:block;min-width:0;min-height:0;width:100%;margin:0;padding:0"><main class="sales-main" style="display:block;min-width:0;width:100%;margin:0;padding:0"><section data-tail-panel class="combo-status category-combo-status"><div><span>赔率A：25</span><span>赔率B：12（含0尾）</span><span>返水A：1%　返水B：2%</span><span>占成：5%</span></div><p>当前：三尾连</p><nav>${['二尾连','三尾连','四尾连','五尾连'].map(play=>`<button aria-pressed="${play==='三尾连'}" class="${play==='三尾连'?'active':''}">${play}</button>`).join('')}</nav></section><section data-tail-panel class="combo-toolbar"><div class="combo-mode-controls"><div class="combo-mode-switch" role="group" aria-label="选号模式"><button class="${mode==='normal'?'active':''}">普通模式</button><button class="${mode==='drag'?'active':''}">拖头模式</button></div><span class="combo-selection-hint">需选 3 个尾数</span></div><div class="combo-entry-controls"><label for="combo-unit-amount">单注金额</label><input id="combo-unit-amount" type="number" min="0.01" step="0.01" placeholder="输入金额" inputmode="decimal" value="5"><button class="combo-submit">下注</button><button>重置</button></div></section>${selection}<section data-tail-panel class="combo-footer" aria-label="当前选择汇总" aria-live="polite"><span>已选数量 <b>${mode==='normal'?4:5}</b><small>/ 3</small></span><span>组合注数 <b>${mode==='normal'?4:6}</b></span><span>当前模式 <b>${mode==='normal'?'普通模式':'拖头模式'}</b></span><span class="combo-total">合计金额 <strong>${mode==='normal'?'20.00':'30.00'}</strong><small>元</small></span></section></main></div></body></html>`
}

export function tailMetrics(root){
 const origin=root.getBoundingClientRect(),out={}
 const selectors=['[data-tail-panel]', '.combo-status span','.combo-status nav button','.combo-mode-switch','.combo-mode-switch button','.combo-entry-controls input','.combo-entry-controls>button','.combo-selection>button','.drag-group','.drag-group h3','.drag-category-grid>button','.play-number-balls','.play-number-balls>i','.combo-footer>span','.combo-footer strong']
 for(const selector of selectors)[...root.querySelectorAll(selector)].forEach((el,i)=>{
  const r=el.getBoundingClientRect(),s=getComputedStyle(el)
  out[`${selector}:${i}`]={x:r.x-origin.x,y:r.y-origin.y,width:r.width,height:r.height,font:parseFloat(s.fontSize),background:s.backgroundImage==='none'?s.backgroundColor:s.backgroundImage,color:s.color}
 })
 return out
}
