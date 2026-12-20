import test from 'node:test'
import assert from 'node:assert/strict'
import {connectFeedbackStream} from '../src/domain/feedbackStream.js'
import {streamRetryDelay} from '../src/domain/streamRetry.js'

const flush=()=>new Promise(resolve=>setImmediate(resolve))
async function fixture(callback){
 const original={window:globalThis.window,fetch:globalThis.fetch,setTimeout:globalThis.setTimeout,clearTimeout:globalThis.clearTimeout}
 const timers=new Map(),events=new EventTarget();let serial=0,calls=0,signals=[],stream
 globalThis.window=events;globalThis.setTimeout=(fn,delay)=>{const id=++serial;timers.set(id,{fn,delay});return id};globalThis.clearTimeout=id=>timers.delete(id)
 let response=()=>new Response('',{status:503})
 globalThis.fetch=async(url,options)=>{calls++;signals.push(options.signal);return response(options.signal)}
 const states=[],changes=[],auth=[]
 const run=()=>{const entry=[...timers].find(([,v])=>v.delay!==65000);assert.ok(entry);timers.delete(entry[0]);entry[1].fn()}
 const start=()=>stream=connectFeedbackStream('/test',{onChange:()=>changes.push(true),onState:v=>states.push(v),onAuthError:e=>auth.push(e.status),random:()=>0})
 try{await callback({start,timers,events,run,states,changes,auth,get calls(){return calls},get signals(){return signals},respond:fn=>response=fn});}
 finally{stream?.();Object.assign(globalThis,original)}
}

test('published jitter rounds the full 75–100 percent delay range',()=>{
 assert.equal(streamRetryDelay(1000,()=>0),750);assert.equal(streamRetryDelay(1000,()=>1),1000)
 assert.equal(streamRetryDelay(30000,()=>0),22500);assert.equal(streamRetryDelay(1001,()=>0.5),876)
})
test('failed streams back off to a capped base and online replaces just one retry',async()=>fixture(async f=>{
 f.start();await flush();assert.equal(f.calls,1);assert.deepEqual([...f.timers.values()].map(t=>t.delay),[750])
 f.run();await flush();assert.equal(f.calls,2);assert.deepEqual([...f.timers.values()].map(t=>t.delay),[1500])
 f.events.dispatchEvent(new Event('online'));f.events.dispatchEvent(new Event('online'));assert.equal(f.calls,2);assert.deepEqual([...f.timers.values()].map(t=>t.delay),[750])
 for(let i=0;i<8;i++){f.run();await flush()}
 assert.deepEqual([...f.timers.values()].map(t=>t.delay),[22500]);assert.equal(f.signals.every(signal=>signal.aborted),true)
}))
test('online does not interrupt a live stream; ready deduplicates and resets retry',async()=>fixture(async f=>{
 let source
 f.respond(()=>new Response(new ReadableStream({start(controller){source=controller}}),{headers:{'content-type':'text/event-stream'}}))
 const stop=f.start();await flush();source.enqueue(new TextEncoder().encode('event: ready\nid: one\n\nevent: feedback-changed\nid: one\n\n'));await flush()
 assert.equal(f.changes.length,1);assert.equal(f.states.at(-1),'connected')
 f.events.dispatchEvent(new Event('online'));assert.equal(f.calls,1);assert.equal(f.signals[0].aborted,false);assert.deepEqual([...f.timers.values()].map(t=>t.delay),[65000])
 source.close();await flush();assert.deepEqual([...f.timers.values()].map(t=>t.delay),[750]);stop();assert.equal(f.timers.size,0)
}))
test('401 and 403 streams remain terminal across online and disposal',async()=>{
 for(const status of [401,403])await fixture(async f=>{f.respond(()=>new Response('',{status}));const stop=f.start();await flush();f.events.dispatchEvent(new Event('online'));assert.equal(f.calls,1);assert.deepEqual(f.auth,[status]);assert.equal(f.timers.size,0);stop();assert.equal(f.timers.size,0)})
})
test('auth-expired event terminates retries and dispose cancels an active reader',async()=>fixture(async f=>{
 f.respond(()=>new Response(new ReadableStream({start(controller){controller.enqueue(new TextEncoder().encode('event: auth-expired\n\n'))}}),{headers:{'content-type':'text/event-stream'}}))
 const stop=f.start();await flush();await flush();assert.deepEqual(f.auth,[401]);assert.equal(f.timers.size,0);f.events.dispatchEvent(new Event('online'));assert.equal(f.calls,1);stop()
}))
test('disposing an active reader removes its watchdog and online listener without reconnecting',async()=>fixture(async f=>{
 f.respond(()=>new Response(new ReadableStream(),{headers:{'content-type':'text/event-stream'}}))
 const stop=f.start();await flush();assert.equal(f.signals[0].aborted,false);stop();await flush();f.events.dispatchEvent(new Event('online'))
 assert.equal(f.calls,1);assert.equal(f.signals[0].aborted,true);assert.equal(f.timers.size,0)
}))
