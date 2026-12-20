import test from 'node:test'
import assert from 'node:assert/strict'
import {createSalesSettlementReader,formatSidebarSettlement,settlementCents,sidebarSettlementTone} from '../src/domain/salesSettlements.js'
const scope={account:'one',lottery:'MACAU',issue:'2026801',ids:['manager','person']}
const rows=(value='460.40',lottery='MACAU',issue='2026801')=>[{salespersonId:'manager',lotteryCode:lottery,issueNumber:issue,settlement:value,status:'SETTLED'},{salespersonId:'person',lotteryCode:lottery,issueNumber:issue,settlement:'-9.60',status:'SETTLED'}]
const deferred=()=>{let resolve,reject;const promise=new Promise((a,b)=>{resolve=a;reject=b});return {promise,resolve,reject}}
function clock(){let id=0;const tasks=new Map();return {set:(fn,ms)=>{tasks.set(++id,{fn,ms});return id},clear:key=>tasks.delete(key),tasks,run(ms){const entry=[...tasks].find(([,t])=>t.ms===ms);assert.ok(entry,`expected timer ${ms}`);tasks.delete(entry[0]);entry[1].fn()}}}
test('sidebar exact signed decimals, negative zero and large values preserve cents',()=>{
 assert.equal(formatSidebarSettlement({status:'ready',value:'460.40'}),'结 +460.40');assert.equal(formatSidebarSettlement({status:'ready',value:'-9.60',stale:true}),'结 -9.60 · 未更新');assert.equal(formatSidebarSettlement({status:'ready',value:'-0.00'}),'结 0.00');assert.equal(formatSidebarSettlement({status:'ready',value:'900719925474099.01'}),'结 +900719925474099.01');assert.equal(sidebarSettlementTone({status:'ready',value:'-0.01'}),'negative');assert.equal(formatSidebarSettlement({status:'pending'}),'结 待结算');for(const v of [null,'',true,'1e3','1.001','92233720368547758.08'])assert.throws(()=>settlementCents(v))
})
test('changing owner or market cancels and rejects late in-flight responses',async()=>{
 const first=deferred(),second=deferred();let value;const seen=[];const reader=createSalesSettlementReader((s,signal)=>{seen.push(signal);return s.account==='one'?first.promise:second.promise},v=>value=v)
 reader.select(scope);const pending=reader.refresh();reader.select({...scope,account:'two'});const next=reader.refresh();assert.equal(seen[0].aborted,true);first.resolve(rows('999.00'));await pending;assert.equal(value.manager.status,'loading');second.resolve(rows('5.00'));await next;assert.equal(value.manager.value,'5.00');reader.stop()
})
test('failure preserves verified values as stale and retry is bounded, forbidden stops it',async()=>{
 const c=clock();let value,fail=false,calls=0;const reader=createSalesSettlementReader(async()=>{calls++;if(fail)throw Error('offline');return rows()},v=>value=v,c)
 reader.select(scope);await reader.refresh();fail=true;reader.invalidate();await reader.refresh();assert.equal(value.manager.value,'460.40');assert.equal(value.manager.stale,true)
 for(const ms of [1000,2000,4000,8000,16000]){c.run(ms);await Promise.resolve();await Promise.resolve()}
 assert.equal(c.tasks.size,0);assert.equal(calls,7);reader.stop()
 const c2=clock();const r2=createSalesSettlementReader(async()=>{throw Object.assign(Error('forbidden'),{status:403})},()=>{},c2);r2.select(scope);await r2.refresh();assert.equal(c2.tasks.size,0);r2.stop()
})
test('partial response retains stale prior value, pending never becomes fake zero',async()=>{
 const c=clock();let value,payload=rows();const reader=createSalesSettlementReader(async()=>payload,v=>value=v,c);reader.select(scope);await reader.refresh();payload=[{...rows()[0],settlement:null,status:'PENDING'}];reader.invalidate();await reader.refresh();assert.equal(value.manager.status,'pending');assert.equal(value.person.stale,true);assert.equal(value.person.value,'-9.60');reader.stop()
})
test('wrong issue or duplicate identity cannot replace cached totals',async()=>{
 const c=clock();let value,payload=rows();const reader=createSalesSettlementReader(async()=>payload,v=>value=v,c);reader.select(scope);await reader.refresh();payload=rows('666.00','MACAU','2026802');reader.invalidate();await reader.refresh();assert.equal(value.manager.value,'460.40');assert.equal(value.manager.stale,true);payload=[...rows(),rows()[0]];reader.invalidate();await reader.refresh();assert.equal(value.manager.value,'460.40');reader.stop()
})
test('hung request timeout publishes stale state and late ignored resolution cannot replace retry',async()=>{
 const c=clock(),wait=deferred();let value,call=0;const reader=createSalesSettlementReader(()=>++call===1?wait.promise:Promise.resolve(rows('8.00')),v=>value=v,c);reader.select(scope);const initial=reader.refresh();c.run(10000);assert.equal(value.manager.status,'error');c.run(1000);await Promise.resolve();await Promise.resolve();assert.equal(value.manager.value,'8.00');wait.resolve(rows('999.00'));await initial;assert.equal(value.manager.value,'8.00');reader.stop()
})
test('returning to cached market marks values stale, account reset drops all old data',async()=>{
 const c=clock();let value;const reader=createSalesSettlementReader(async s=>rows(s.lottery==='MACAU'?'1.00':'2.00',s.lottery),v=>value=v,c);reader.select(scope);await reader.refresh();reader.select({...scope,lottery:'HONGKONG'});await reader.refresh();reader.select(scope);assert.equal(value.manager.value,'1.00');assert.equal(value.manager.stale,true);reader.select({...scope,account:'other'});assert.equal(value.manager.status,'loading');reader.select(null);assert.deepEqual(value,{});reader.stop()
})
