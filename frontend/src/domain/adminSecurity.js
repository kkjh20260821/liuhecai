import countryLabelsData from '../data/securityCountryLabels.js'
export const securityCategories={GLOBAL:'全部接口',AUTH:'登录与入口',WRITE:'录单与变更',PARSE:'解析与图片',WECHAT:'微信与设备',ADMIN:'管理端',READ:'查询与报表',OTHER:'其他接口'}
export const securityModes={OBSERVE:'观察',ENFORCE:'拦截',DISABLED:'停用'}
export const historyWindows=[{value:15,label:'近 15 分钟'},{value:60,label:'近 1 小时'},{value:1440,label:'近 24 小时'},{value:10080,label:'近 7 天'}]
const record=v=>v!==null&&typeof v==='object'&&!Array.isArray(v),integer=v=>Number.isSafeInteger(v)&&v>=0,number=v=>typeof v==='number'&&Number.isFinite(v),date=v=>typeof v==='string'&&Number.isFinite(Date.parse(v)),text=v=>typeof v==='string'
const valid=(condition,message)=>{if(!condition)throw new Error(message)}
export const cloneSecurity=v=>JSON.parse(JSON.stringify(v))
export function validateRules(rules){
 valid(Array.isArray(rules)&&rules.length>0&&rules.length<=16,'请保留 1 至 16 条规则')
 const seen=new Set()
 for(const r of rules){valid(record(r)&&Object.hasOwn(securityCategories,r.category)&&['IP','ACCOUNT'].includes(r.subject)&&Object.hasOwn(securityModes,r.mode),'请核对规则类别、统计主体和模式');valid(integer(r.perMinute)&&r.perMinute>=1&&r.perMinute<=100000,'每分钟次数须为 1 至 100000 的整数');valid(integer(r.burst)&&r.burst>=1&&r.burst<=10000,'突发容量须为 1 至 10000 的整数');valid(integer(r.maxConcurrent)&&r.maxConcurrent<=1000,'并发上限须为 0 至 1000 的整数');const key=r.category+':'+r.subject;valid(!seen.has(key),'同一接口类别与统计主体只能有一条规则');seen.add(key)}
 return rules
}
export function nextSecurityRule(rules){const used=new Set(rules.map(r=>r.category+':'+r.subject));for(const category of Object.keys(securityCategories))for(const subject of ['IP','ACCOUNT'])if(!used.has(category+':'+subject))return {category,subject,perMinute:120,burst:20,maxConcurrent:0,mode:'OBSERVE'};return null}
export function normalizeSecurityPolicy(v){
 valid(record(v)&&integer(v.draftRevision)&&integer(v.publishedVersion)&&(v.publishedAt===null||date(v.publishedAt))&&Array.isArray(v.historyVersions)&&v.historyVersions.every(integer)&&typeof v.algorithm==='string'&&typeof v.algorithmNote==='string','安全策略响应不完整，请重新读取');validateRules(v.draftRules);validateRules(v.publishedRules);valid(new Set(v.historyVersions).size===v.historyVersions.length&&v.historyVersions.includes(v.publishedVersion),'历史版本响应重复或缺少当前版本，请重新读取');return v
}
export function normalizeSecurityMonitor(v){
 valid(record(v)&&date(v.generatedAt)&&integer(v.rejected)&&integer(v.observed)&&integer(v.sampleLimit)&&typeof v.truncated==='boolean'&&typeof v.geoAvailable==='boolean'&&Array.isArray(v.recent)&&record(v.locations)&&date(v.accumulatedSince)&&integer(v.retentionHours)&&typeof v.persistence==='string'&&text(v.note),'安全监控响应不完整')
 for(const e of v.recent)valid(record(e)&&date(e.time)&&['IP','ACCOUNT'].includes(e.subjectType)&&text(e.subject)&&['REJECTED','OBSERVED'].includes(e.action)&&text(e.requestCategory)&&text(e.ruleCategory)&&integer(e.version),'安全事件响应不完整')
 for(const l of Object.values(v.locations)){valid(record(l)&&text(l.status),'IP 位置响应不完整');if(l.status==='LOCATED')valid(text(l.country)&&text(l.province)&&text(l.city)&&(l.countryCode===null||text(l.countryCode)),'IP 位置响应不完整');if(l.isp!==undefined)valid(text(l.isp),'IP 运营商响应不完整')}
 return v
}
export function normalizeRequestSummary(v){valid(record(v)&&['requests','serverErrors','clientErrors','limited','success'].every(k=>integer(v[k]))&&['averageMs','p95UpperMs'].every(k=>v[k]===null||number(v[k])),'流量汇总响应不完整');return v}
export function normalizeSecurityTraffic(v){
 valid(record(v)&&record(v.traffic)&&record(v.edge)&&record(v.resources)&&record(v.history),'实时流量响应不完整');const t=v.traffic
 valid((t.generatedAt===null||date(t.generatedAt))&&integer(t.windowSeconds)&&t.windowSeconds>0&&['monitoringRequests','active','droppedSamples'].every(k=>integer(t[k]))&&Array.isArray(t.trend)&&record(t.categories)&&record(t.currentMinuteDetails)&&text(t.scope)&&text(t.note),'实时流量采样响应不完整');normalizeRequestSummary(t.rolling)
 for(const p of t.trend){valid(record(p)&&date(p.time),'流量趋势响应不完整');normalizeRequestSummary(p.summary)}
 Object.values(t.categories).forEach(normalizeRequestSummary);for(const [key,s]of Object.entries(t.currentMinuteDetails)){valid(key.split('|').length>=3,'流量接口维度响应不完整');normalizeRequestSummary(s)}
 valid(typeof v.edge.available==='boolean'&&text(v.edge.note),'网站入口统计响应不完整');if(v.edge.available)valid(['requestsPerSecond','receivedBytesPerSecond','sentBytesPerSecond'].every(k=>v.edge[k]===null||number(v.edge[k])),'网站入口指标响应不完整')
 valid(['processCpu','heapUsed','heapMax','databaseActive','databaseWaiting'].every(k=>v.resources[k]===null||number(v.resources[k]))&&text(v.resources.runtime)&&text(v.resources.scope)&&text(v.resources.workerId)&&(v.resources.sampledAt===null||date(v.resources.sampledAt))&&text(v.resources.note)&&(v.history.state==='AVAILABLE'||v.history.state==='UNAVAILABLE'),'后端资源响应不完整');return v
}
export function normalizeSecurityHistory(v){valid(record(v)&&typeof v.available==='boolean'&&text(v.note)&&integer(v.bucketSeconds)&&v.bucketSeconds>0&&Array.isArray(v.points),'流量历史响应不完整');for(const p of v.points){valid(record(p)&&date(p.time),'流量历史时间响应不完整');if(Object.hasOwn(p,'partial')||Object.hasOwn(p,'coveredSeconds'))valid(typeof p.partial==='boolean'&&integer(p.coveredSeconds)&&p.coveredSeconds<=60,'流量历史覆盖范围响应不完整');normalizeRequestSummary(p.summary)}return v}
export const securityTime=v=>date(v)?new Date(v).toLocaleString('zh-CN',{hour12:false}):'—'
export const securityClock=v=>date(v)?new Date(v).toLocaleTimeString('zh-CN',{hour:'2-digit',minute:'2-digit',hour12:false}):'—'
export const durationLabel=v=>v===null||!number(v)?'—':v<0?'> 60 秒':v.toFixed(1)+' ms'
export const bytesLabel=v=>v===null||!number(v)||v<0?'—':v>=1048576?(v/1048576).toFixed(1)+' MB':(v/1024).toFixed(1)+' KB'
export const stripProvince=v=>(v||'').replace(/特别行政区|壮族自治区|回族自治区|维吾尔自治区|自治区|省|市/g,'')
export function countryKey(l){if(!l||l.status!=='LOCATED')return 'UNKNOWN';const code=l.countryCode?.trim().toUpperCase();return code&&/^[A-Z]{2}$/.test(code)&&!['ZZ','XX'].includes(code)?code:l.country?'name:'+l.country:'UNKNOWN'}
const countryNames=new Intl.DisplayNames(['zh-CN'],{type:'region'}),countryLabelFallback=new Map(countryLabelsData.map(x=>[x.code,x.name]))
export const countryLabel=key=>key==='UNKNOWN'?'未知 / 内网':key.startsWith('name:')?key.slice(5):/^[A-Z]{2}$/.test(key)?countryNames.of(key)||countryLabelFallback.get(key)||key:countryLabelFallback.get(key)||key
export function provinceKey(l){if(!l||l.status!=='LOCATED')return '未知 / 内网';const province=stripProvince(l.province),country=stripProvince(l.country);return ['香港','澳门','台湾'].includes(country)?country:['香港','澳门','台湾'].includes(province)?province:l.countryCode==='CN'||l.country==='中国'?province||'未知 / 内网':'境外'}
export function locationLabel(l){return l?.status==='PRIVATE'?'内网 / 保留地址':!l||l.status!=='LOCATED'?'归属地未知':[...new Set([countryLabel(countryKey(l)),l.province,l.city].filter(Boolean))].join(' · ')}
export function securityEvents(monitor,hours){if(!monitor)return [];const end=Date.parse(monitor.generatedAt);return monitor.recent.filter(e=>{const t=Date.parse(e.time);return t<=end&&t>=end-hours*3600000})}
export function securityBuckets(events,end,hours){const step=hours*3600000/12,start=end-hours*3600000,buckets=Array.from({length:12},(_,i)=>({time:start+i*step,rejected:0,observed:0}));for(const e of events){const t=Date.parse(e.time);if(!Number.isFinite(t)||t<start||t>end)continue;const b=buckets[Math.min(11,Math.floor((t-start)/step))];e.action==='REJECTED'?b.rejected++:b.observed++}return buckets}
export function securitySubjects(events,locations={}){const rows=new Map();for(const e of events){const key=e.subjectType+':'+e.subject;let row=rows.get(key);if(!row){const location=e.subjectType==='IP'?locations[e.subject]:undefined;row={key,subject:e.subject,type:e.subjectType,total:0,rejected:0,observed:0,last:e.time,region:e.subjectType==='IP'?provinceKey(location):'账号主体',location};rows.set(key,row)}row.total++;e.action==='REJECTED'?row.rejected++:row.observed++;if(Date.parse(e.time)>Date.parse(row.last))row.last=e.time}return [...rows.values()].sort((a,b)=>b.total-a.total||a.key.localeCompare(b.key))}
export function trafficDetails(t,host='',category='',sort='requests'){return Object.entries(t?.currentMinuteDetails||{}).map(([key,summary])=>{const [category,host,...route]=key.split('|');return {key,category,host,route:route.join('|'),summary}}).filter(r=>(!host||r.host===host)&&(!category||r.category===category)).sort((a,b)=>(b.summary[sort]??0)-(a.summary[sort]??0))}
export function securityBoundedRead(read,timeoutMs=4000){const controller=new AbortController();let rejectDeadline;const deadline=new Promise((_,reject)=>{rejectDeadline=reject});const timer=setTimeout(()=>{controller.abort();rejectDeadline(new Error('读取超时，请重试'))},timeoutMs);const promise=Promise.race([Promise.resolve().then(()=>read(controller.signal)),deadline]).finally(()=>clearTimeout(timer));return {promise,cancel(){controller.abort();rejectDeadline(new Error('读取已取消'))}}}
export function visibleSecurityPoller({read,apply,error,visible=()=>true,intervalMs=5000,timeoutMs=4000}){let disposed=false,pending=null,timer,request;async function refresh(){if(disposed||!visible())return;if(pending)return pending;clearTimeout(timer);request=securityBoundedRead(read,timeoutMs);pending=request.promise.then(v=>{if(!disposed)apply(v)}).catch(e=>{if(!disposed)error(e)}).finally(()=>{pending=null;if(!disposed)timer=setTimeout(refresh,intervalMs)});return pending}return {refresh,dispose(){disposed=true;clearTimeout(timer);request?.cancel()}}}
