import test from 'node:test'
import assert from 'node:assert/strict'
import { workbenchOrders } from '../src/domain/workbenchOrders.js'
import { prepareSalesReport } from '../src/domain/orderImages.js'
import { salesOrdersCsv, ordersCsv } from '../src/domain/orderRead.js'

const fixture = () => ({ items: [
  { id: 'a', status: 'ERROR', amount: '40.00', totalAmount: '40.00', rebate: '0.40', rebateAmount: '0.40', rawText: '原文', settlementRead: { status: 'UNKNOWN' }, items: [{ amount: '40.00' }] },
  { id: 2, status: 'RECORDED', totalAmount: '10.00', rebateAmount: '0.10' }
], disputedRowIds: ['a'], disputedRecognizedAmounts: { a: '30.00', 2: 0 }, disputedRecognizedRebates: { a: '0.30', 2: null }, summary: { amount: '50.00' } })

test('recognized display values preserve original stake, items, status, receipt and server summary', () => {
  const page = fixture(), before = structuredClone(page), rows = workbenchOrders(page)
  assert.deepEqual(page, before)
  assert.equal(rows[0].amount, '30.00'); assert.equal(rows[0].rebate, '0.30'); assert.equal(rows[0].accountedAmount, '40.00')
  assert.equal(rows[0].accountedRebate, '0.40')
  assert.equal(rows[0].totalAmount, '40.00'); assert.equal(rows[0].rebateAmount, '0.40'); assert.equal(rows[0].disputed, true)
  assert.equal(rows[0].status, 'ERROR'); assert.deepEqual(rows[0].items, before.items[0].items); assert.deepEqual(rows[0].settlementRead, before.items[0].settlementRead)
  assert.equal(rows[1].amount, 0); assert.equal(rows[1].rebate, '0.10'); assert.equal(rows[1].disputed, false)
})

test('sales CSV reads recognized display fields while statistics CSV retains native ledger fields', () => {
  const page = fixture(); Object.assign(page.items[0], {lotteryCode:'MACAU',issueNumber:'2026328',salespersonName:'人员'})
  delete page.items[0].settlementRead
  const rows = workbenchOrders(page), summary = {amount:'50.00',rebate:'0.50',win:null,settlement:null}
  const sales = salesOrdersCsv(rows,summary), statistics = ordersCsv(rows,summary)
  assert.match(sales, /"原文","30.00","0.30"/); assert.match(sales, /"金额","50.00"/)
  assert.match(statistics, /"原文","40.00","0.40"/)
  assert.ok(!salesOrdersCsv(rows,summary,false).includes('退水'))
  assert.equal(page.items[0].totalAmount,'40.00')
})

test('image report displays recognized error amounts but excludes them from active totals and plays', () => {
  const source = fixture(), page = {rows:[source.items[0]],total:1,details:[],...Object.fromEntries(Object.entries(source).filter(([k])=>k.startsWith('disputed')))}
  delete page.rows[0].settlementRead
  const before=structuredClone(page), report=prepareSalesReport(page)
  assert.equal(report.rows[0].amount,'30.00'); assert.equal(report.rows[0].rebate,'0.30'); assert.equal(report.rows[0].accountedAmount,'40.00')
  assert.equal(report.amount,0); assert.equal(report.rebate,0); assert.equal(report.win,0); assert.equal(report.settlement,0); assert.equal(report.plays.length,0)
  assert.deepEqual(page,before)
})

test('recognized display amount cannot bypass active item consistency', () => {
  const page={rows:[{id:'a',rawText:'活动单',status:'PENDING',amount:'10.00',rebate:'0.40',win:null}],total:1,
    details:[{orderId:'a',items:[{id:'i',playCode:'TE_MA',orderStatus:'PENDING',amount:'10.00',rebateAmount:'0.40',rebateRate:4,odds:47}]}],
    disputedRowIds:['a'],disputedRecognizedAmounts:{a:'30.00'},disputedRecognizedRebates:{a:'0.30'}}
  assert.throws(()=>prepareSalesReport(page),/子项金额不一致/)
  page.disputedRecognizedAmounts.a=null
  const report=prepareSalesReport(page); assert.equal(report.amount,10); assert.equal(report.rebate,.3); assert.equal(report.rebateDifference,-.1)
})

test('null and absent overrides fall back without turning unknown money into zero', () => {
  const page = fixture(); page.disputedRecognizedAmounts = { a: null }; page.disputedRecognizedRebates = {}
  delete page.items[0].rebate; delete page.items[0].rebateAmount
  const rows = workbenchOrders(page)
  assert.equal(rows[0].amount, '40.00'); assert.equal(rows[0].rebate, null); assert.equal(rows[1].amount, '10.00')
  const legacy = { items: page.items }; assert.equal(workbenchOrders(legacy), legacy.items)
})

test('page-local metadata and strict IDs do not transfer dispute flags across rows', () => {
  const first = workbenchOrders(fixture()), next = fixture()
  next.disputedRowIds = ['2']; next.disputedRecognizedAmounts = { a: '12.00' }
  const second = workbenchOrders(next)
  assert.equal(first[0].amount, '30.00'); assert.equal(second[0].amount, '12.00'); assert.equal(second[0].disputed, false)
  assert.equal(second[1].disputed, false)
  next.disputedRowIds = [2]; assert.equal(workbenchOrders(next)[1].disputed, true)
})

test('malformed display metadata fails the load without modifying its source', () => {
  for (const mutate of [p => p.disputedRowIds = {}, p => p.disputedRowIds = [{}], p => p.disputedRecognizedAmounts = [], p => p.disputedRecognizedRebates = 'bad',
    p => p.disputedRecognizedAmounts.a = '-1', p => p.disputedRecognizedAmounts.a = 'NaN', p => p.disputedRecognizedAmounts.a = '1.001', p => p.disputedRecognizedAmounts.a = true]) {
    const page = fixture(); mutate(page); const before = structuredClone(page)
    assert.throws(() => workbenchOrders(page), /争议单显示/); assert.deepEqual(page, before)
  }
})
