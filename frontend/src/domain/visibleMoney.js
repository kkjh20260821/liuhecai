import {dataCenterSettlement} from './dataCenterSettlement.js'
import {orderStatus,orderValue} from './orderDisplay.js'
const money = (value, signed = false) => value === null || typeof value === 'string' && (signed ? /^-?\d{1,15}\.\d{2}$/ : /^\d{1,15}\.\d{2}$/).test(value)
const fail = () => { const error = new Error('单据内容已变化，请完整刷新后核对金额'); error.code = 'VISIBLE_MONEY_CHANGED'; throw error }
const stableFields=['id','lotteryCode','issueNumber','salespersonId','rawText','selectionText','playCode','playName','totalAmount','amount','accountedAmount','createdAt','configSnapshot','sourceBatchId','quickTaskId']
const itemFields=['id','selection','number','amount','cents','odds','oddsB','rebateRate','variantCode']
const pick=(row,fields)=>fields.map(key=>[key,row[key]])
const structure=row=>JSON.stringify([pick(row,stableFields),(row.items||[]).map(item=>pick(item,itemFields))])
const signature=page=>JSON.stringify([page.viewRevision,page.total,page.visibleTotal,page.viewLimit,page.viewLimited,page.summary])
const financial=['status','displayStatus','win','winAmount','rebate','rebateAmount','settlement','settlementAmount','settlementRead','revision','items','settledAt','settlementOperationId','settlementModel','settlementResult']
function validate(row){
 const status=orderStatus(row),win=orderValue(row,'win')
 if(!['PENDING','SETTLED'].includes(status)||!money(win)||status==='SETTLED'&&win===null)fail()
 for(const [alias,field] of [['win','winAmount'],['rebate','rebateAmount'],['settlement','settlementAmount']])if(Object.hasOwn(row,alias)&&Object.hasOwn(row,field)&&row[alias]!==row[field])fail()
 if(row.settlementRead){
  const receipt=dataCenterSettlement(row.settlementRead)
  if(receipt.status==='SETTLED'){
   if(status!=='SETTLED'||row.totalAmount!==receipt.money.stake||row.winAmount!==receipt.money.payout||row.rebateAmount!==receipt.money.rebate||row.settlementAmount!==receipt.money.playerNet)fail()
  }else if(status==='SETTLED')fail()
 }
}

// Read-only partial refresh: keep original row structure, order and offscreen financial snapshot.
export function visibleMoneyPatch(loaded, pages, metadata) {
 if(!Array.isArray(pages)||pages.length<1||pages.length>2||!metadata)fail()
 const first=pages[0],updates=new Map(),ids=new Set()
 if(typeof first.viewRevision!=='string'||!first.viewRevision||!Number.isSafeInteger(first.total)||first.total<0||!Number.isSafeInteger(first.visibleTotal)||first.visibleTotal<0||first.visibleTotal>first.total||first.total!==metadata.total||first.visibleTotal!==metadata.visibleTotal||first.viewLimit!==metadata.viewLimit||first.viewLimited!==metadata.viewLimited)fail()
 if(!first.summary||!['amount','rebate','win','settlement'].every(key=>Object.hasOwn(first.summary,key)&&money(first.summary[key],key==='settlement'))||first.summary.amount===null)fail()
 for(let index=0;index<pages.length;index++){
  const page=pages[index]
  if(!Number.isSafeInteger(page.page)||page.page<1||index&&page.page!==pages[index-1].page+1||signature(page)!==signature(first)||!Array.isArray(page.items))fail()
  const offset=(page.page-1)*50,previous=loaded.slice(offset,offset+50)
  if(previous.length!==page.items.length||page.hasMore!==(page.page*50<page.visibleTotal))fail()
  for(let i=0;i<page.items.length;i++){
   const next=page.items[i],old=previous[i]
   if(!next?.id||ids.has(next.id)||old.id!==next.id||structure(old)!==structure(next))fail()
   ids.add(next.id)
   if(!['PENDING','SETTLED'].includes(orderStatus(old))||!['PENDING','SETTLED'].includes(orderStatus(next)))continue
   validate(next)
   const patched={...old}
   for(const key of financial){delete patched[key];if(Object.hasOwn(next,key))patched[key]=next[key]}
   updates.set(old.id,patched)
  }
 }
 return {rows:loaded.map(row=>updates.get(row.id)||row),summary:first.summary,updated:updates.size,revision:first.viewRevision}
}
