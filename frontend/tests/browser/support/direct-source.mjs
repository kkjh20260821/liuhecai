import fs from 'node:fs/promises'
import path from 'node:path'
// Independently transcribed ordinary-web render branches; no source application JS executes.
export async function sourceDirectHtml(play){
 const dir=path.resolve('../docs/evidence/live-assets-2026-11-27')
 const css=await fs.readFile(path.join(dir,'index-DcC56Mes.css'),'utf8')+'\n'+await fs.readFile(path.join(dir,'SalesView-DJ0RjVYw.css'),'utf8')
 const numbers=Array.from({length:49},(_,i)=>i+1),names=['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪']
 const red=[1,2,7,8,12,13,18,19,23,24,29,30,34,35,40,45,46],blue=[3,4,9,10,14,15,20,25,26,31,36,37,41,42,47,48]
 const ball=n=>`<i class="ball-${red.includes(n)?'red':blue.includes(n)?'blue':'green'}">${String(n).padStart(2,'0')}</i>`
 const plain=play==='平码',tail=play==='平特尾'
 const rows=tail?Array.from({length:10},(_,i)=>({name:`${i}尾`,numbers:numbers.filter(n=>n%10===i),B:i===0})):Array.from({length:12},(_,i)=>({name:names[(6-i+12)%12],numbers:numbers.filter(n=>(n-1)%12===i),B:i===0}))
 const status=`<section class="simple-status">${plain?'<span>赔率：25</span>':`<span>赔率A：25</span><span>赔率B：12${tail?'（0尾）':'（本年：马）'}</span>`}<span>${plain?'返水：1%':'返水A：1%　返水B：2%'}</span><span>占成：5%</span></section>`
 const grid=plain?`<section class="plain-number-grid">${numbers.map(n=>`<div>${ball(n)}<input type="number" min="0" step="1" placeholder="金额" value="${n===1?'2.50':''}"></div>`).join('')}</section>`:`<section class="category-table"><header><b>${tail?'尾数':'正肖'}</b><b>号码</b><b>赔率</b><b>金额</b></header>${rows.map((row,i)=>`<div><b>${row.name}</b><span>${row.numbers.map(ball).join('')}</span><em>${row.B?12:25}</em><input type="number" min="0" step="1" placeholder="金额" value="${i===0?'2.50':''}"></div>`).join('')}</section>`
 return `<!doctype html><html><head><style>${css}</style></head><body><div class="dfh-page" style="display:block;min-width:0;min-height:0;width:100%;margin:0;padding:0"><main class="sales-main" style="display:block;min-width:0;width:100%;margin:0;padding:0;overflow-x:auto;overflow-y:hidden">${status}${grid}<section class="simple-actions"><button>下注</button><button>重置</button></section></main></div></body></html>`
}
export function directMetrics(root){
 const origin=root.getBoundingClientRect(),out={}
 for(const selector of ['.simple-status','.simple-status span','.plain-number-grid','.plain-number-grid>div','.plain-number-grid i','.plain-number-grid input','.category-table','.category-table header','.category-table header b','.category-table>div','.category-table>div>b','.category-table>div>span','.category-table i','.category-table em','.category-table input','.simple-actions','.simple-actions button']){
  [...root.querySelectorAll(selector)].forEach((el,i)=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);out[`${selector}:${i}`]={x:r.x-origin.x,y:r.y-origin.y,width:r.width,height:r.height,font:parseFloat(s.fontSize),color:s.color,background:s.backgroundImage==='none'?s.backgroundColor:s.backgroundImage,border:s.borderColor,radius:s.borderRadius}})
 }
 return out
}
