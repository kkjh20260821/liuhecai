import test from 'node:test'
import assert from 'node:assert/strict'
import {resourcePaths,resourceFindings,defaultResourcePolicy,appendResourceSample,normalizeResources,normalizeResourceHistory} from '../src/domain/adminResources.js'
const summary={requests:10,serverErrors:0,clientErrors:0,limited:0,success:10,averageMs:10,p95UpperMs:50}
const sample=(seconds=0)=>({runtime:'PHP',instanceId:'unit-instance',sampledAt:new Date(Date.UTC(2026,10,26)+seconds*1000).toISOString(),operatingSystem:'Windows',processors:16,uptimeMs:seconds*1000,systemCpu:.9,processCpu:.1,memoryTotal:100,memoryFree:20,heapUsed:10,heapMax:100,heapCommitted:10,diskTotal:100,diskUsable:50,threads:4,peakThreads:null,loadAverage:null,garbageCollectors:[],pools:[{purpose:'业务连接',name:'unknown',status:'UNAVAILABLE',active:null,idle:null,total:null,waiting:null,maximum:null,minimumIdle:null,connectionTimeoutMs:null}],requests:{windowSeconds:60,summary:{...summary},active:0,droppedSamples:0,currentMinuteDetails:{}}})
test('sustained alert requires uninterrupted real-time samples from the same instance',()=>{
 const policy={...defaultResourcePolicy,enabled:true,cpu:85,duration:10},a=[sample(0),sample(5),sample(10)]
 assert.ok(resourceFindings(a[2],a,policy).some(row=>row.key==='alert-cpu'))
 for(const values of [[sample(0),sample(20)],a.map((row,i)=>i===1?{...row,systemCpu:null}:row),a.map((row,i)=>i===1?{...row,instanceId:'different'}:row)])assert.equal(resourceFindings(values.at(-1),values,policy).some(row=>row.key==='alert-cpu'),false)
})
test('restart and duplicate samples cannot blend separate instances into one trend',()=>{
 const a=sample(0),b=sample(5);assert.equal(appendResourceSample([a],a).length,1);assert.deepEqual(appendResourceSample([a],{...b,instanceId:'new-worker'}),[{...b,instanceId:'new-worker'}])
})
test('chart separates missing and long-gap observations rather than drawing a continuous line',()=>{
 const values=[{time:sample(0).sampledAt,value:10},{time:sample(5).sampledAt,value:null},{time:sample(10).sampledAt,value:20},{time:sample(30).sampledAt,value:30}]
 assert.equal(resourcePaths(values,100,15000).length,3)
})
test('bad telemetry and history shapes are rejected while unknown metrics remain explicit',()=>{
 assert.equal(normalizeResources(sample()).pools[0].active,null)
 for(const broken of [{...sample(),systemCpu:NaN},{...sample(),systemCpu:1.01},{...sample(),memoryFree:101},{...sample(),requests:{...sample().requests,currentMinuteDetails:[]}}])assert.throws(()=>normalizeResources(broken))
 assert.throws(()=>normalizeResourceHistory({state:'OK',end:sample().sampledAt,note:'invalid',truncated:false,points:[{snapshot:sample(),routesAt:'not a date',routes:[],routeCount:0}]}))
})
