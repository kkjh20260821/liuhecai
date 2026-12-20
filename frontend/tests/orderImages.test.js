import test from 'node:test'
import assert from 'node:assert/strict'
import { prepareSalesReport, exportCents } from '../src/domain/orderImages.js'
import { salesOrdersCsv, ordersCsv } from '../src/domain/orderRead.js'

const fixture = () => ({ total: 2, rows: [
  { id: 'pending', rawText: '苹果 待开奖', status: 'PENDING', amount: '0.30', rebate: '0.03', win: null },
  { id: 'settled', rawText: '苹果 已中奖', status: 'SETTLED', amount: '10.00', rebate: '0.41', win: '470.00' }
], details: [
  { orderId: 'pending', items: [{ id: 'a', playCode: 'TE_MA', orderStatus: 'PENDING', amount: '0.10', rebateRate: 8, rebateAmount: '0.01', odds: 47 },{ id: 'b', playCode: 'TE_MA', orderStatus: 'PENDING', amount: '0.20', rebateRate: 8, rebateAmount: '0.02', odds: 47 }] },
  { orderId: 'settled', items: [{ id: 'c', playCode: 'TE_MA', orderStatus: 'SETTLED', amount: '10.00', rebateRate: 4, rebateAmount: '0.40', odds: 47, winAmount: '470.00' }] }
] })
test('sales report preserves cents, actual item rebate, order tail difference and pending meaning', () => {
  const report = prepareSalesReport(fixture())
  assert.equal(report.amount, 10.3); assert.equal(report.rebate, .44); assert.equal(report.rebateDifference, .01)
  assert.equal(report.win, 470); assert.equal(report.pending, 1); assert.equal(report.rows[0].id, 'settled')
  assert.equal(report.wins[0].win, 470); assert.equal(report.wins[0].amount, 10)
  const hidden=prepareSalesReport(fixture(),{showRebate:false,keyword:'苹果 待开奖'})
  assert.equal(hidden.rows.length,1); assert.equal(hidden.amount,.3); assert.equal(hidden.rebate,0)
})
test('sales report rejects incomplete and duplicate aggregates, item mismatch and missing odds', () => {
  for (const mutate of [d=>d.total++,d=>d.rows.push(d.rows[0]),d=>d.details.push(d.details[0]),d=>d.details[0].items[0].id='c',d=>d.details[0].items[0].amount='0.11',d=>d.details[1].items[0].winAmount='469.99',d=>d.details[0].items[0].odds=null]) {
    const data=fixture();mutate(data);assert.throws(()=>prepareSalesReport(data))
  }
  for(const value of [null,undefined,NaN,Infinity,-1,'0.001','1e4'])assert.throws(()=>exportCents(value))
})
test('sales CSV uses loaded rows in chronological order and neutralizes formula text', () => {
  const rows=[{id:'new',lotteryCode:'MACAU',issueNumber:'2026327',salespersonName:'测试',rawText:' \t=1+1',totalAmount:'2.00',status:'RECORDED'},
    {id:'old',lotteryCode:'MACAU',issueNumber:'2026327',salespersonName:'测试',rawText:'older\n source',totalAmount:'1.00',status:'RECORDED'}]
  const csv=salesOrdersCsv(rows,{amount:'300.00'},false)
  assert.ok(csv.startsWith('\ufeff'));assert.ok(csv.indexOf('older source')<csv.indexOf("'=1+1"));assert.ok(csv.includes('300.00'));assert.ok(!csv.includes('退水'))
})

test('image keywords use the source manual display text without changing original text or amounts', () => {
  const data=fixture();data.rows[0].rawText='#1. special 1 0.10元\n#2. special 2 0.20元'
  const before=structuredClone(data),report=prepareSalesReport(data,{keyword:'手动投注 特码 01'})
  assert.equal(report.rows.length,1);assert.equal(report.rows[0].displayRaw,'手动投注： #1 特码 01，0.10元； #2 特码 02，0.20元')
  assert.equal(report.rows[0].rawText,before.rows[0].rawText);assert.equal(report.amount,.3);assert.equal(report.rebate,.03);assert.equal(report.pending,1)
  assert.deepEqual(data,before)
  assert.throws(()=>prepareSalesReport(data,{keyword:'special 01'}),/没有可导出/)
})

test('manual CSV display conversion preserves original raw text for statistics and ledger actions', () => {
  const raw='前言 #12. normal 2 10元 未匹配后缀',row={id:'manual',lotteryCode:'MACAU',issueNumber:'2026328',salespersonName:'人员',status:'RECORDED',rawText:raw,totalAmount:'10.00',rebateAmount:'0.40'}
  const before=structuredClone(row),summary={amount:'10.00',rebate:'0.40',win:null,settlement:null}
  assert.ok(salesOrdersCsv([row],summary).includes('手动投注： #1 平码 02，10元'))
  assert.ok(ordersCsv([row],summary).includes(raw));assert.deepEqual(row,before)
})
