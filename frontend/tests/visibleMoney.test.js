import test from 'node:test'
import assert from 'node:assert/strict'
import {visibleMoneyPatch} from '../src/domain/visibleMoney.js'
const row=(id,status='RECORDED')=>({id,lotteryCode:'MACAU',issueNumber:'2026801',salespersonId:'manager',rawText:'特码07各10',totalAmount:'10.00',status,displayStatus:status==='RECORDED'?'PENDING':status,winAmount:status==='SETTLED'?'470.00':null,win:status==='SETTLED'?'470.00':null,items:[{id:id+'-item',selection:[7],amount:'10.00'}]})
const loaded=()=>Array.from({length:150},(_,i)=>row('r'+i))
const meta={total:150,visibleTotal:150,viewLimit:null,viewLimited:false}
const page=(p,items)=>({...meta,page:p,items,hasMore:p<3,viewRevision:'new',summary:{amount:'1500.00',rebate:'0.00',win:'70500.00',settlement:'69000.00'}})
const pages=()=>[2,3].map(p=>page(p,Array.from({length:50},(_,i)=>row('r'+((p-1)*50+i),'SETTLED'))))
test('only matching visible pages change their money;original row order,text and offscreen references survive',()=>{
 const old=loaded(),result=visibleMoneyPatch(old,pages(),meta)
 assert.equal(result.updated,100);assert.equal(result.rows.length,150);assert.equal(result.rows[0],old[0]);assert.equal(result.rows[0].winAmount,null)
 assert.equal(result.rows[50].winAmount,'470.00');assert.equal(result.rows[50].rawText,old[50].rawText);assert.deepEqual(result.rows.map(r=>r.id),old.map(r=>r.id));assert.equal(old[50].winAmount,null)
})
test('raw text,stake,selection,configuration,order positions and total changes refuse a financial merge',()=>{
 for(const mutate of [p=>p[0].items[0].rawText='modified',p=>p[0].items[0].totalAmount='11.00',p=>p[0].items[0].items[0].selection=[8],p=>p[0].items[0].configSnapshot={oddsA:99},p=>p[0].items.reverse(),p=>p[0].total=151]){
  const incoming=pages();mutate(incoming);assert.throws(()=>visibleMoneyPatch(loaded(),incoming,meta),{code:'VISIBLE_MONEY_CHANGED'})
 }
})
test('different page revisions or summaries never produce mixed financial results',()=>{
 for(const mutate of [p=>p[1].viewRevision='other',p=>p[1].summary.win='1.00',p=>p[1].viewLimit=10,p=>p[1].page=2,p=>p[1].items.pop()]){
  const incoming=pages();mutate(incoming);assert.throws(()=>visibleMoneyPatch(loaded(),incoming,meta),{code:'VISIBLE_MONEY_CHANGED'})
 }
})
test('pending null remains unknown after undo and a known settled zero remains zero',()=>{
 const old=[row('zero')],metadata={...meta,total:1,visibleTotal:1},next=row('zero','SETTLED');next.winAmount=next.win='0.00'
 const incoming={...metadata,page:1,items:[next],hasMore:false,viewRevision:'zero',summary:{amount:'10.00',rebate:'0.00',win:'0.00',settlement:'-10.00'}}
 const settled=visibleMoneyPatch(old,[incoming],metadata);assert.equal(settled.rows[0].winAmount,'0.00')
 const undone=visibleMoneyPatch(settled.rows,[{...incoming,items:[row('zero')],viewRevision:'undo',summary:{amount:'10.00',rebate:null,win:null,settlement:null}}],metadata)
 assert.equal(undone.rows[0].winAmount,null);assert.equal(undone.rows[0].displayStatus,'PENDING')
})
test('settled rows require known payout;malformed summary or payout refuses the merge',()=>{
 for(const mutate of [p=>p[0].summary.amount=undefined,p=>p[0].summary.win='NaN',p=>p[0].items[0].win=null,p=>p[0].items[0].win='-1.00',p=>p[0].items[0].win='1.00']){
  const incoming=pages();mutate(incoming);assert.throws(()=>visibleMoneyPatch(loaded(),incoming,meta),{code:'VISIBLE_MONEY_CHANGED'})
 }
})
test('contradictory persisted settlement receipt is rejected before any mutation',()=>{
 const incoming=pages();incoming[0].items[0].settlementRead={status:'SETTLED',basis:'LOCAL_PERSISTED_REFERENCE_RECEIPTS',sourceFormulaProven:false,rowCount:1,settledRowCount:1,pendingRowCount:0,invalidRowCount:0,money:{stake:'10.00',payout:'470.00',rebate:'0.00',playerNet:'999.00',operatorNet:'-999.00',allocatedShare:'0.00',retained:'-999.00'}}
 const old=loaded();assert.throws(()=>visibleMoneyPatch(old,incoming,meta),/结算回执不完整/);assert.equal(old[50].winAmount,null)
})
test('error rows keep their original identity and diagnostic content',()=>{
 const old=loaded();old[50]={...old[50],status:'ERROR',displayStatus:'ERROR',errorMessage:'待核对'}
 const result=visibleMoneyPatch(old,pages(),meta);assert.equal(result.updated,99);assert.equal(result.rows[50],old[50]);assert.equal(result.rows[50].errorMessage,'待核对')
})
