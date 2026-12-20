import fs from 'node:fs/promises'
import path from 'node:path'
export const itemsReplay={
 number:[{id:'item-one',orderRevision:0,playCode:'TE_MA',betNumber:7,zodiac:'鼠',selectionText:'07',amount:'10.00',odds:47,oddsB:null,rebateRate:4,orderStatus:'SETTLED',resultStatus:'WON',winAmount:'470.00'},{id:'item-two',orderRevision:0,playCode:'SAN_ZHONG_ER',betNumber:null,selectionText:'01、02、03',amount:'2.50',odds:20,oddsB:100,rebateRate:8,orderStatus:'PENDING',resultStatus:'PENDING',winAmount:null}],
 category:[{id:'item-tail',orderRevision:0,playCode:'PING_TE_WEI',betNumber:null,selectionText:'0尾',amount:'0.25',odds:2,oddsB:2,rebateRate:5,orderStatus:'PENDING'},{id:'item-zodiac',orderRevision:0,playCode:'XIAO_LIAN_2',betNumber:null,selectionText:'马、蛇',amount:'3.75',odds:4,oddsB:3.5,rebateRate:8,orderStatus:'PENDING'}],
 error:[]
}
// Independent HTML transcription of retained SalesView bet-detail-modal,without local refresh/preview controls.
export async function sourceItemsHtml(kind){
 const dir=path.resolve('../docs/evidence/live-assets-2026-11-27'),css=await fs.readFile(path.join(dir,'index-DcC56Mes.css'),'utf8')+'\n'+await fs.readFile(path.join(dir,'SalesView-DJ0RjVYw.css'),'utf8')
 const labels={TE_MA:'特码',SAN_ZHONG_ER:'三中二',PING_TE_WEI:'平特尾',XIAO_LIAN_2:'二肖连'},money=v=>String(Number(Number(v).toFixed(2)))
 const header='<thead><tr><th>玩法</th><th>内容</th><th>倍数</th><th>金额</th><th>返水</th><th>操作</th></tr></thead>'
 const table=kind==='error'?`<table class="bet-item-table parse-error-detail-table">${header}<tbody><tr><td><span class="parse-error-play">解析错误</span></td><td class="parse-error-content">ERROR: 受控原文解析错误</td><td>0</td><td>0</td><td>0</td><td><button class="delete-order" title="删除错误订单">🗑️</button></td></tr></tbody></table>`:`<table class="bet-item-table">${header}<tbody>${itemsReplay[kind].map(item=>`<tr class="${item.resultStatus==='WON'?'bet-item-won':''}"><td>${labels[item.playCode]}</td><td>${item.betNumber?`<span class="detail-ball ball-red">07</span> 鼠`:item.selectionText}</td><td>${money(item.odds)}${item.oddsB==null?'':' / '+money(item.oddsB)}</td><td>${money(item.amount)}</td><td>${money(item.rebateRate)}</td><td><button class="delete-order" title="删除子订单">🗑️</button></td></tr>`).join('')}</tbody></table>`
 return `<!doctype html><html><head><style>${css}</style></head><body><div class="tema-order-modal-mask"><section class="tema-order-modal bet-detail-modal"><header><h3>📋 明细</h3><button>关闭</button></header><div class="bet-detail-original"><b>原文：</b><span>特码07各10\n保留原始内容</span></div>${table}</section></div></body></html>`
}
export function itemsMetrics(root){
 const origin=root.getBoundingClientRect(),out={}
 for(const selector of ['.bet-detail-modal','header','h3','header button','.bet-detail-original','.bet-detail-original b','.bet-detail-original span','.bet-item-table','th','td','.detail-ball','.delete-order'])[...root.querySelectorAll(selector)].forEach((el,i)=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);out[`${selector}:${i}`]={x:r.x-origin.x,y:r.y-origin.y,width:r.width,height:r.height,font:parseFloat(s.fontSize),color:s.color,background:s.backgroundColor,border:s.borderColor}})
 return out
}
