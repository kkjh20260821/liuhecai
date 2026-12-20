import test from 'node:test'
import assert from 'node:assert/strict'
import {collectPriorityRefresh,refreshGroups} from '../src/domain/workbenchRefresh.js'
const page=(index,total=500,revision='one')=>({page:index,items:Array.from({length:Math.max(0,Math.min(50,total-(index-1)*50))},(_,i)=>({id:'row-'+((index-1)*50+i)})),total,visibleTotal:total,hasMore:index*50<total,viewRevision:revision,viewLimit:null,viewLimited:false,summary:{amount:String(total),win:null}})
const tick=()=>new Promise(resolve=>setImmediate(resolve))
test('visible group starts first while other groups retain natural ordering',()=>{
 assert.deepEqual(refreshGroups(10,10),[[9,10],[1,2,3,4],[5,6,7,8]])
 assert.deepEqual(refreshGroups(6,5),[[5,6],[1,2,3,4]])
 assert.deepEqual(refreshGroups(1,100),[[1]]);assert.deepEqual(refreshGroups(5,0),[[1,2,3,4],[5]])
 assert.throws(()=>refreshGroups(0));assert.throws(()=>refreshGroups(2.5))
})
test('four requests maximum run per batch and output stays in natural page order',async()=>{
 const calls=[];let active=0,peak=0
 const result=await collectPriorityRefresh(10,10,async index=>{calls.push(index);peak=Math.max(peak,++active);await tick();active--;return page(index)})
 assert.deepEqual(calls,[9,10,1,2,3,4,5,6,7,8]);assert.equal(peak,4)
 assert.deepEqual(result.pages.map(p=>p.page),[1,2,3,4,5,6,7,8,9,10]);assert.equal(result.metadata.page,10)
 assert.equal(result.pages.flatMap(p=>p.items).length,500)
})
test('a changed revision stops after its current batch without returning mixed rows',async()=>{
 const calls=[]
 await assert.rejects(collectPriorityRefresh(10,10,async index=>{calls.push(index);return page(index,500,index===1?'two':'one')}),{code:'WORKBENCH_REFRESH_CHANGED'})
 assert.deepEqual(calls,[9,10,1,2,3,4])
})
test('summary or access changes reject even if a server incorrectly reuses the content revision',async()=>{
 for(const field of ['summary','viewLimit','visibleTotal'])await assert.rejects(collectPriorityRefresh(2,2,async index=>{const result=page(index,100);if(index===2)result[field]=field==='summary'?{amount:'1',win:'10'}:field==='viewLimit'?50:80;return result}),{code:'WORKBENCH_REFRESH_CHANGED'})
})
test('shrinkage while far down the table reads remaining valid pages and discards empty old pages',async()=>{
 const calls=[];const result=await collectPriorityRefresh(10,10,async index=>{calls.push(index);return page(index,60)})
 assert.deepEqual(calls,[9,10,1,2]);assert.equal(result.metadata.page,2);assert.equal(result.metadata.hasMore,false)
 assert.equal(result.pages.flatMap(p=>p.items).length,60)
})
test('malformed pages, duplicate stable IDs and missing rows never produce a partial result',async()=>{
 await assert.rejects(collectPriorityRefresh(2,1,async index=>{const result=page(index,100);if(index===2)result.page=1;return result}),/分页响应不完整/)
 await assert.rejects(collectPriorityRefresh(2,1,async index=>{const result=page(index,100);if(index===2)result.items[0].id='row-0';return result}),{code:'WORKBENCH_REFRESH_CHANGED'})
 await assert.rejects(collectPriorityRefresh(2,1,async index=>{const result=page(index,100);if(index===2)result.items.pop();return result}),{code:'WORKBENCH_REFRESH_CHANGED'})
})
test('aborting a live batch discards its replies and prevents later page batches',async()=>{
 const controller=new AbortController(),calls=[]
 await assert.rejects(collectPriorityRefresh(10,10,async index=>{calls.push(index);await tick();controller.abort();return page(index)},controller.signal),{name:'AbortError'})
 assert.deepEqual(calls,[9,10])
})
test('an empty current snapshot yields its one authoritative empty page',async()=>{
 const result=await collectPriorityRefresh(1,1,async index=>page(index,0))
 assert.equal(result.pages.length,1);assert.equal(result.metadata.total,0);assert.deepEqual(result.pages[0].items,[])
})
