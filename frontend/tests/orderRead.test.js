import test from 'node:test'
import assert from 'node:assert/strict'
import { collectOrderPages, csvCell, ordersCsv } from '../src/domain/orderRead.js'

test('export reads 205 filtered rows across the 200-row boundary and keeps full summary', async () => {
  const all=Array.from({length:205},(_,i)=>({id:String(i)})), calls=[]
  const result=await collectOrderPages(async(page,pageSize)=>{
    calls.push([page,pageSize]);return {page,items:all.slice((page-1)*pageSize,page*pageSize),hasMore:page===1,total:205,visibleTotal:205,viewRevision:'stable',summary:{amount:'20.50'}}
  })
  assert.deepEqual(calls,[[1,200],[2,200]]);assert.equal(result.rows.length,205);assert.equal(result.summary.amount,'20.50')
})
test('export rejects content revisions, duplicate rows, truncated pages and stuck pagination', async () => {
  const first={page:1,items:[{id:'a'}],hasMore:true,total:2,visibleTotal:2,viewRevision:'v1',summary:{amount:'2.00'}}
  for(const change of [{viewRevision:'v2'},{items:[{id:'a'}]},{items:[]},{items:[],hasMore:true},{visibleTotal:3}]) {
    await assert.rejects(collectOrderPages(async page=>page===1?first:{...first,page:2,items:[{id:'b'}],hasMore:false,...change}))
  }
})
test('CSV protects leading-space formulas, preserves quoted multiline text and unknown settlement', () => {
  assert.equal(csvCell(' \t=1+1'),'"\' \t=1+1"')
  assert.equal(csvCell('a"b\nc'),'"a""b\nc"')
  assert.equal(csvCell(-2),'"-2"')
  const csv=ordersCsv([{lotteryCode:'MACAU',issueNumber:'2026327',salespersonName:'demo',createdAt:'2026-11-24 10:00:00',rawText:'1 2',totalAmount:'0.30'}],{amount:'0.30',rebate:null,win:null,settlement:null},false)
  assert.ok(csv.startsWith('\ufeff'));assert.ok(csv.includes('澳2026327'));assert.ok(!csv.includes('退水'));assert.ok(csv.includes('"结算金额","—"'))
})
