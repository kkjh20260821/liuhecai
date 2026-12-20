import test from 'node:test'
import assert from 'node:assert/strict'
import {createWorkbenchScheduler,createWorkbenchCheckpoint} from '../src/domain/workbenchScheduler.js'
function clock(random=()=>0.5){
 let at=0,id=0;const timers=new Map(),calls=[]
 const scheduler=createWorkbenchScheduler(()=>calls.push(at),{set:(run,delay)=>{const key=++id;timers.set(key,{run,at:at+delay});return key},clear:key=>timers.delete(key)},()=>at,random)
 function advance(ms){const end=at+ms;while(true){const next=[...timers].sort((a,b)=>a[1].at-b[1].at)[0];if(!next||next[1].at>end)break;at=next[1].at;timers.delete(next[0]);next[1].run()}at=end}
 return{scheduler,timers,calls,advance,now:()=>at}
}
test('randomized first interval and fixed repeats own exactly one timer',()=>{
 for(const [random,initial] of [[0,0],[0.5,1000],[0.999,1998]]){
  const f=clock(()=>random);f.scheduler.start();f.scheduler.start();assert.equal(f.timers.size,1);f.advance(initial);assert.deepEqual(f.calls,[initial]);assert.equal(f.timers.size,1)
  f.advance(4000);assert.deepEqual(f.calls,[initial,initial+2000,initial+4000]);f.scheduler.stop();assert.equal(f.timers.size,0)
 }
})
test('notification bursts only advance the next deadline and cannot postpone an earlier run',()=>{
 const f=clock();f.scheduler.start();f.advance(100);f.scheduler.hint();assert.equal([...f.timers.values()][0].at,600)
 f.advance(200);for(let i=0;i<20;i++)f.scheduler.hint();assert.equal([...f.timers.values()][0].at,600);assert.equal(f.timers.size,1)
 f.advance(300);assert.deepEqual(f.calls,[600]);assert.equal([...f.timers.values()][0].at,2600)
})
test('hints while stopped do nothing and stop/restart never leaves an old task',()=>{
 const f=clock();f.scheduler.hint();assert.equal(f.timers.size,0);f.scheduler.start();f.scheduler.stop();f.advance(5000);assert.deepEqual(f.calls,[])
 f.scheduler.start();f.advance(1000);assert.deepEqual(f.calls,[6000]);f.scheduler.stop();f.scheduler.stop();assert.equal(f.timers.size,0)
})
test('a callback may stop its already scheduled next task',()=>{
 let current,id=0;const timers=new Map()
 current=createWorkbenchScheduler(()=>current.stop(),{set:(run,delay)=>{timers.set(++id,{run,delay});return id},clear:key=>timers.delete(key)},()=>0,()=>0)
 current.start();const [key,first]=[...timers][0];timers.delete(key);first.run();assert.equal(timers.size,0)
})
test('unchanged signatures remain valid for exactly thirty seconds since successful apply',()=>{
 let time=0;const gate=createWorkbenchCheckpoint(()=>time)
 assert.equal(gate.due('a','one'),true);gate.applied('a','one');time=29999;assert.equal(gate.due('a','one'),false);time=30000;assert.equal(gate.due('a','one'),true)
 gate.applied('a','one');assert.equal(gate.due('a','one'),false)
})
test('scope, stamp, force and reset invalidate a checkpoint without marking pending requests applied',()=>{
 const gate=createWorkbenchCheckpoint(()=>0);gate.applied('a','one')
 assert.equal(gate.due('a','two'),true);assert.equal(gate.due('b','one'),true);assert.equal(gate.due('a','one',true),true)
 assert.equal(gate.due('a','one'),false);assert.equal(gate.due('a','two'),true);gate.reset();assert.equal(gate.due('a','one'),true)
 gate.applied('a','');assert.equal(gate.due('a','one'),true);assert.equal(gate.due('a',''),true)
})
