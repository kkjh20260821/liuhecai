import test from 'node:test'
import assert from 'node:assert/strict'
import {prepareSalesReport,situation} from '../src/domain/orderImages.js'
import {salesOrdersCsv} from '../src/domain/orderRead.js'
const receipt=()=>({status:'SETTLED',basis:'LOCAL_PERSISTED_REFERENCE_RECEIPTS',sourceFormulaProven:false,rowCount:1,settledRowCount:1,pendingRowCount:0,invalidRowCount:0,money:{stake:'10.00',payout:'470.00',rebate:'0.40',playerNet:'460.40',operatorNet:'-460.40',allocatedShare:'-69.06',retained:'-391.34'}})
const payload=()=>({total:1,rows:[{id:'r',rawText:'saved',status:'SETTLED',amount:'10.00',rebate:'0.40',win:'470.00',settlement:'460.40',settlementRead:receipt()}],details:[{orderId:'r',items:[{id:'i',playCode:'TE_MA',amount:'10.00',rebateRate:4,rebateAmount:'0.40',winAmount:'470.00',orderStatus:'SETTLED',resultStatus:'WON',odds:40,settlementOdds:'47',selectionText:'07'}]}]})
test('persisted image and CSV net remains unchanged when rebate column is hidden',()=>{
 const d=payload();assert.equal(prepareSalesReport(d).settlement,460.40);assert.equal(prepareSalesReport(d,{showRebate:false}).settlement,460.40)
 const row={...d.rows[0],lotteryCode:'MACAU',issueNumber:'2026801',salespersonName:'人员',totalAmount:'10.00',winAmount:'470.00',rebateAmount:'0.40'}
 for(const visible of [true,false])assert.ok(salesOrdersCsv([row],{amount:'10.00',settlement:'460.40'},visible).includes('"460.40"'))
 assert.match(situation({...d.rows[0],items:d.details[0].items})[0],/赔率 47$/)
})
test('winning outcome with zero rounded payout stays winning and preserves a negative net',()=>{
 const d=payload(),r=d.rows[0];r.amount='0.01';r.win='0.00';r.rebate='0.00';r.settlement='-0.01';r.settlementRead.money={stake:'0.01',payout:'0.00',rebate:'0.00',playerNet:'-0.01',operatorNet:'0.01',allocatedShare:'0.00',retained:'0.01'}
 Object.assign(d.details[0].items[0],{amount:'0.01',winAmount:'0.00',rebateAmount:'0.00',rebateRate:0,settlementOdds:'0.01'})
 const report=prepareSalesReport(d,{showRebate:false});assert.equal(report.settlement,-.01);assert.equal(report.wins.length,1);assert.doesNotMatch(situation(report.rows[0])[0],/未中奖/)
})
test('receipt disagreement rejects export and mixed pending scopes cannot show a partial final net',()=>{
 for(const change of [d=>d.rows[0].settlementRead.money.retained='1.00',d=>d.rows[0].settlement='460.00',d=>d.rows[0].rebate='0.00']){const d=payload();change(d);assert.throws(()=>prepareSalesReport(d))}
 const d=payload();d.total++;d.rows.push({id:'p',rawText:'pending',status:'PENDING',amount:'1.00',rebate:'0.00',win:null});d.details.push({orderId:'p',items:[{id:'pi',playCode:'TE_MA',amount:'1.00',rebateAmount:'0.00',rebateRate:0,odds:47,orderStatus:'PENDING'}]});assert.equal(prepareSalesReport(d).settlement,null)
})

test('recognized rebate display cannot replace or invalidate the original saved financial receipt',()=>{
 const d=payload();d.disputedRowIds=[];d.disputedRecognizedAmounts={};d.disputedRecognizedRebates={r:'0.30'}
 const report=prepareSalesReport(d);assert.equal(report.rows[0].rebate,'0.30');assert.equal(report.rows[0].accountedRebate,'0.40');assert.equal(report.settlement,460.40)
 d.disputedRecognizedAmounts.r='9.00';assert.throws(()=>prepareSalesReport(d),/子项金额不一致/)
 d.disputedRecognizedAmounts.r='10.00';d.rows[0].amount=null;assert.throws(()=>prepareSalesReport(d),/导出金额不完整/)
 d.rows[0].amount='10.00';d.rows[0].rebate=null;d.disputedRecognizedRebates.r='0.40';assert.throws(()=>prepareSalesReport(d),/导出金额不完整/)
})
