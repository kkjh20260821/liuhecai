import test from 'node:test'
import assert from 'node:assert/strict'
import {createBusinessRefreshBridge,isBusinessMutation,BUSINESS_REFRESH_EVENT,BUSINESS_REFRESH_CHANNEL} from '../src/domain/businessRefresh.js'
test('broadcast sends fixed hints, same-window change once and subscriptions dispose cleanly',()=>{
 const target=new EventTarget(),bus=new EventTarget(),messages=[];let count=0,created=[]
 bus.postMessage=value=>messages.push(value)
 const bridge=createBusinessRefreshBridge(target,{createChannel:name=>{created.push(name);return bus}})
 const stop=bridge.subscribe(()=>count++);bridge.publish();assert.equal(count,1);assert.deepEqual(messages,['refresh']);assert.deepEqual(created,[BUSINESS_REFRESH_CHANNEL])
 bus.dispatchEvent(new Event('message'));assert.equal(count,2);assert.equal(messages.length,1)
 stop();stop();bridge.publish();bus.dispatchEvent(new Event('message'));assert.equal(count,2)
})
test('missing or denied channel falls back to a value without any business payload',()=>{
 for(const createChannel of [()=>null,()=>{throw new Error('disabled')}]){
  const target=new EventTarget(),writes=[];let count=0
  const bridge=createBusinessRefreshBridge(target,{createChannel,storage:{setItem:(...args)=>writes.push(args)},now:()=>1000,random:()=>0.5})
  const stop=bridge.subscribe(()=>count++);bridge.publish();assert.equal(count,1);assert.deepEqual(writes,[[BUSINESS_REFRESH_EVENT,'1000:0.5']])
  const unrelated=new Event('storage');unrelated.key='unrelated';target.dispatchEvent(unrelated);assert.equal(count,1)
  const event=new Event('storage');event.key=BUSINESS_REFRESH_EVENT;target.dispatchEvent(event);assert.equal(count,2)
  stop();target.dispatchEvent(event);assert.equal(count,2)
 }
})
test('denied storage or failed messaging cannot throw from an already saved write',()=>{
 const target=new EventTarget()
 const fallback=createBusinessRefreshBridge(target,{storage:{setItem(){throw new Error('denied')}}})
 assert.doesNotThrow(()=>fallback.publish())
 const failed=createBusinessRefreshBridge(target,{createChannel:()=>({postMessage(){throw new Error('closed')}})})
 assert.doesNotThrow(()=>failed.publish());assert.doesNotThrow(()=>createBusinessRefreshBridge(null).publish())
})
test('only actual supported business mutation routes publish, never previews or reads',()=>{
 for(const [path,method] of [['/api/bets/tema','POST'],['/api/bets/manual','POST'],['/api/bets/manual/combination','POST'],['/api/bets/tema/current?requestId=x','DELETE'],['/api/bets/tema/order/items/item','DELETE'],['/api/bets/tema/order/save-modification','PUT'],['/api/bets/quick/source/insert-after','POST'],['/api/salespersons/123','PUT']])assert.equal(isBusinessMutation(path,method),true,path)
 for(const [path,method] of [['/api/bets/tema','GET'],['/api/bets/quick/preview','POST'],['/api/bets/quick/trace','POST'],['/api/bets/quick/tasks','POST'],['/api/auth/login','POST'],['/api/invites','POST'],['/api/account/order-exports','POST']])assert.equal(isBusinessMutation(path,method),false,path)
})
test('multiple subscribers receive hints independently; removing one does not affect others',()=>{
 const target=new EventTarget(),bridge=createBusinessRefreshBridge(target);let one=0,two=0
 const stopOne=bridge.subscribe(()=>one++),stopTwo=bridge.subscribe(()=>two++)
 bridge.publish();stopOne();bridge.publish();assert.equal(one,1);assert.equal(two,2);stopTwo();bridge.publish();assert.equal(two,2)
})
