import { test } from 'node:test'
import assert from 'node:assert/strict'
import { orderStatus, orderValue, rowMoney, summaryMoney, orderTime, salesRaw } from '../src/domain/orderDisplay.js'
test('display aliases preserve unknowns and recorded ledger state',()=>{
 const row={status:'RECORDED',totalAmount:'1234.50',amount:null};assert.equal(orderStatus(row),'PENDING');assert.equal(row.status,'RECORDED');assert.equal(orderValue(row,'amount'),null);assert.equal(orderValue({totalAmount:'5.00'},'amount'),'5.00')
})
test('source table formats distinguish null, zero, compact and summary',()=>{
 assert.equal(rowMoney(null),'—');assert.equal(rowMoney('bad'),'—');assert.equal(rowMoney('1234.50',true),'1234.5');assert.equal(rowMoney('1234.50'),'1,234.5');assert.equal(summaryMoney('1234.5'),'1234.50');assert.equal(rowMoney(0),'0')
})
test('Shanghai time and manual display conversion do not mutate source',()=>{
 assert.equal(orderTime('2026-11-25T00:12:34Z'),'08:12:34');assert.equal(orderTime('2026-11-25 08:12:34'),'08:12:34');assert.equal(orderTime('bad'),'—');const row={rawText:'#1. special 1 10元'};assert.equal(salesRaw(row),'手动投注： #1 特码 01，10元');assert.equal(row.rawText,'#1. special 1 10元');assert.equal(salesRaw({rawText:'NORMAL 02'}),'平码 02')
})
