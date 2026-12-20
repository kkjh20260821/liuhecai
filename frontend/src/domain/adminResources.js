import {normalizeRequestSummary} from './adminSecurity.js'
export {defaultResourcePolicy,validResourcePolicy,resourceFindings,resourceFindingGuide} from './resourcePolicy.js'
const object=v=>v!==null&&typeof v==='object'&&!Array.isArray(v)
const date=v=>typeof v==='string'&&Number.isFinite(Date.parse(v))
const number=v=>typeof v==='number'&&Number.isFinite(v)
const integer=v=>Number.isSafeInteger(v)&&v>=0
function requireValue(ok,message='资源监控响应不完整'){if(!ok)throw Error(message)}
export function normalizeResources(v){
 requireValue(object(v)&&date(v.sampledAt)&&typeof v.instanceId==='string'&&v.instanceId&&v.runtime==='PHP'&&typeof v.operatingSystem==='string'&&integer(v.processors)&&v.processors>0&&number(v.uptimeMs)&&v.uptimeMs>=0&&Array.isArray(v.pools)&&Array.isArray(v.garbageCollectors)&&object(v.requests))
 for(const key of ['systemCpu','processCpu','memoryTotal','memoryFree','heapUsed','heapMax','heapCommitted','diskTotal','diskUsable','threads','peakThreads','loadAverage'])requireValue(v[key]===null||(number(v[key])&&v[key]>=0))
 for(const key of ['systemCpu','processCpu'])requireValue(v[key]===null||v[key]<=1)
 requireValue(v.memoryTotal===null||v.memoryFree===null||v.memoryFree<=v.memoryTotal)
 for(const pool of v.pools){requireValue(object(pool)&&typeof pool.purpose==='string'&&typeof pool.name==='string'&&['AVAILABLE','CLOSED','NOT_STARTED','UNAVAILABLE'].includes(pool.status));for(const k of ['active','idle','total','waiting','maximum','minimumIdle','connectionTimeoutMs'])requireValue(pool[k]===null||integer(pool[k]))}
 for(const gc of v.garbageCollectors)requireValue(object(gc)&&typeof gc.name==='string'&&(gc.count===null||integer(gc.count))&&(gc.timeMs===null||number(gc.timeMs)))
 requireValue(integer(v.requests.windowSeconds)&&v.requests.windowSeconds>0&&integer(v.requests.active)&&integer(v.requests.droppedSamples)&&object(v.requests.currentMinuteDetails))
 normalizeRequestSummary(v.requests.summary);for(const row of Object.values(v.requests.currentMinuteDetails))normalizeRequestSummary(row)
 return v
}
export function normalizeResourceHistory(v){
 requireValue(object(v)&&date(v.end)&&['OK','STALE','DEGRADED','UNAVAILABLE'].includes(v.state)&&typeof v.note==='string'&&typeof v.truncated==='boolean'&&Array.isArray(v.points),'资源历史响应不完整')
 for(const point of v.points){normalizeResources(point.snapshot);requireValue(date(point.routesAt)&&integer(point.routeCount)&&Array.isArray(point.routes)&&point.routes.length<=point.routeCount,'历史接口线索不完整');for(const row of point.routes){requireValue(typeof row.key==='string');normalizeRequestSummary(row)}}
 return v
}
export function normalizeResourceDiagnostics(v){
 requireValue(object(v)&&object(v.requests)&&date(v.requests.generatedAt)&&object(v.requests.currentMinuteDetails)&&object(v.database),'诊断现场响应不完整')
 for(const row of Object.values(v.requests.currentMinuteDetails))normalizeRequestSummary(row)
 const d=v.database;requireValue(typeof d.available==='boolean'&&date(d.sampledAt)&&typeof d.note==='string'&&typeof d.truncated==='boolean'&&Array.isArray(d.rows)&&d.rows.length<=20)
 for(const row of d.rows)requireValue(integer(row.pid)&&typeof row.state==='string'&&(row.queryMs===null||number(row.queryMs))&&(row.transactionMs===null||number(row.transactionMs)))
 return v
}
export const resourcePercent=v=>v===null||!number(v)?'—':(v*100).toFixed(1)+'%'
export const resourceBytes=v=>v===null||!number(v)?'—':v>=1024**3?(v/1024**3).toFixed(2)+' GB':(v/1024**2).toFixed(1)+' MB'
export const resourceDuration=v=>v===null||!number(v)?'—':v<0?'> 60 秒':v.toFixed(1)+' ms'
export const resourceClock=v=>date(v)?new Date(v).toLocaleString('zh-CN',{hour12:false}):'—'
export const resourceRatio=(used,max)=>used!==null&&max!==null&&max>0?used/max:null
export function appendResourceSample(previous,next){return [...(previous.at(-1)?.instanceId===next.instanceId?previous:[]).filter(row=>row.sampledAt!==next.sampledAt),next].slice(-60)}
export function resourcePaths(values,scale,gapMs,width=560){
 let paths=[],line=[];const valid=values.filter(row=>Number.isFinite(Date.parse(row.time))),start=Date.parse(valid[0]?.time),end=Date.parse(valid.at(-1)?.time),span=Math.max(1,end-start)
 for(const point of values){const time=Date.parse(point.time),prior=line.at(-1);if(point.value===null||!Number.isFinite(point.value)||!Number.isFinite(time)||(prior&&time-prior.time>gapMs)){if(line.length)paths.push(line);line=[]}if(point.value===null||!Number.isFinite(point.value)||!Number.isFinite(time))continue;line.push({time,x:44+(time-start)/span*(width-62),y:160-Math.max(0,point.value)/scale*135})}
 if(line.length)paths.push(line)
 return paths.map(line=>line.map((p,i)=>(i?'L':'M')+p.x.toFixed(2)+','+p.y.toFixed(2)).join(' '))
}
