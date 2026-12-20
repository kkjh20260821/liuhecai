import fs from 'node:fs/promises'
import path from 'node:path'
import vm from 'node:vm'
import { fileURLToPath } from 'node:url'
import { createHash } from 'node:crypto'
import assert from 'node:assert/strict'
import { prepareSalesReport } from '../../frontend/src/domain/orderImages.js'

const root=fileURLToPath(new URL('../../',import.meta.url))
const file='docs/evidence/live-assets-2026-11-27/SalesView-CYGQki3z.js'
const raw=await fs.readFile(path.join(root,file)), source=raw.toString('utf8')
const sha256=createHash('sha256').update(raw).digest('hex')
assert.equal(sha256,'99a1c2b81f3ef6686f96615ca04c062d9a63510c40a4760f53f4b2b2e05851ca')
function section(begin,end){const start=source.indexOf(begin);assert.ok(start>=0);const stop=source.indexOf(end,start+begin.length);assert.ok(stop>start);return {start,end:stop,text:source.slice(start,stop)}}
const mapping=section('function sl(','function ul('),aggregate=section('function H(','var Fn=')
const snippets=[mapping,aggregate,section('async function hf()','function gf('),section('async function vf(','function yf(')]
const gr=source.indexOf('async function gr(');assert.ok(gr>0);snippets.push({start:gr,end:gr+240,text:source.slice(gr,gr+240)})
// Only the reviewed, self-contained mapping and summary functions run. No bundle imports or HTTP are evaluated.
const retained=vm.runInNewContext(mapping.text+'\n'+aggregate.text+'\n({ll,Pn})',{}, {timeout:1000})
const base={salespersonId:'manager',salesperson:'人员',issueNumber:'2026328',lotteryCode:'MACAU',createdAt:'2026-11-28T00:00:00Z',shareRate:0}
function fixture(){return {total:3,rows:[
  {...base,id:'p',status:'PENDING',rawText:'active normal',amount:'10.00',rebate:'0.40',win:'0.00'},
  {...base,id:'e',status:'ERROR',rawText:'error recognized',amount:'0.00',rebate:'0.00',win:'0.00'},
  {...base,id:'c',status:'CANCELLED',rawText:'cancelled normal',amount:'5.00',rebate:'0.20',win:'0.00'}],
  details:[{orderId:'p',items:[{id:'pi',playCode:'TE_MA',orderStatus:'PENDING',amount:'10.00',rebateRate:4,rebateAmount:'0.40',winAmount:'0.00',odds:47}]}],
  disputedRowIds:['e'],disputedRecognizedAmounts:{e:'30.00'},disputedRecognizedRebates:{e:'0.30'}}}
const cases=[
 {name:'mixed-error',change:()=>{}},
 {name:'error-only',change:d=>{d.rows=d.rows.filter(r=>r.id==='e');d.total=1;d.details=[]}},
 {name:'zero-recognized',change:d=>{d.disputedRecognizedAmounts.e=0;d.disputedRecognizedRebates.e=0}},
 {name:'null-fallback',change:d=>{d.disputedRecognizedAmounts.e=null;d.disputedRecognizedRebates.e=null}},
 {name:'cancelled-recognized',change:d=>{d.disputedRecognizedAmounts.c='12.00';d.disputedRecognizedRebates.c='0.50'}},
 {name:'keyword-error-only',keyword:'error recognized',change:()=>{}},
 {name:'active-item-mismatch',reject:true,change:d=>{d.disputedRecognizedAmounts.p='30.00'}},
 {name:'settled-original',change:d=>{Object.assign(d.rows[0],{status:'SETTLED',win:'470.00'});Object.assign(d.details[0].items[0],{orderStatus:'SETTLED',winAmount:'470.00'})}}
]
const observations=[]
for(const c of cases)for(const showRebate of [true,false]){
 const payload=fixture();c.change(payload)
 const keyword=c.keyword||'',before=JSON.stringify(payload),details=new Map(payload.details.map(d=>[d.orderId,d]))
 const sourceRows=payload.rows.map(row=>retained.ll(row,payload.disputedRowIds,payload.disputedRecognizedAmounts,payload.disputedRecognizedRebates))
  .filter(row=>keyword.toLowerCase().split(/\s+/).filter(Boolean).every(t=>row.raw.toLowerCase().includes(t))).map(row=>({...row,itemLoadMessage:details.get(row.id)?.error||'',items:(details.get(row.id)?.items||[]).map(item=>({...item,play:'特码',amount:Number(item.amount),rebateAmount:Number(item.rebateAmount),rebateRate:Number(item.rebateRate),winAmount:Number(item.winAmount)}))}))
 if(c.reject){
  assert.throws(()=>retained.Pn({rows:sourceRows,showRebate}),/子项金额不一致/)
  assert.throws(()=>prepareSalesReport(payload,{showRebate,keyword}),/子项金额不一致/)
  observations.push({case:c.name,showRebate,bothRejected:true});continue
 }
 const expected=retained.Pn({rows:sourceRows,showRebate}),actual=prepareSalesReport(payload,{showRebate,keyword})
 for(const key of ['amount','rebate','win','settlement'])assert.equal(actual[key],expected[key],c.name+':'+key)
 const display=rows=>rows.map(r=>({id:r.id,amount:Number(r.amount),rebate:Number(r.rebate)})).sort((a,b)=>a.id.localeCompare(b.id))
 assert.equal(JSON.stringify(display(actual.rows)),JSON.stringify(display(sourceRows)))
 assert.equal(JSON.stringify(payload),before)
 observations.push({case:c.name,showRebate,rowCount:actual.rows.length,money:Object.fromEntries(['amount','rebate','win','settlement'].map(k=>[k,actual[k]])),matched:true})
}
const report={observedAt:new Date().toISOString(),kind:'Retained source pure functions evaluated offline with synthetic DTOs; not live source responses, financial write evidence or a new REA result',
 file,sha256,offsetUnit:'zero-based UTF-16 code units; end exclusive',snippets,observations,
 passedCases:observations.length,sourceMappingAndSummaryOnly:true,
 limitations:['Source network, queue, admin and financial writes not executed','CSV display-field consumption proven statically; local saved-receipt and unknown-result policies remain explicit differences']}
const output=path.join(root,'docs/evidence/disputed-export-source-functions-20261128.json')
await fs.writeFile(output,JSON.stringify(report,null,2)+'\n')
process.stdout.write(JSON.stringify({evidence:output,passedCases:report.passedCases,sourceSha256:sha256})+'\n')
