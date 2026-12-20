const object=v=>v!==null&&typeof v==='object'&&!Array.isArray(v)
const date=v=>typeof v==='string'&&Number.isFinite(Date.parse(v))
const statuses=['SAVED','COMPLETE','SYNCED','ERROR','INCOMPLETE','STALE','CONFLICT']
function requireValue(ok){if(!ok)throw Error('数据源响应不完整，请重新读取')}
export const sourceStatus=status=>({SAVED:'已保存',COMPLETE:'数据完整',SYNCED:'已同步',ERROR:'请求失败',INCOMPLETE:'数据不完整',STALE:'数据未更新',CONFLICT:'数据冲突'})[status]||status
export const sourceTime=value=>date(value)?new Date(value).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false}):'—'
export function sourceSnapshot(v){
 requireValue(object(v)&&['MACAU','HONG_KONG'].includes(v.lotteryCode)&&/^20\d{5}$/.test(v.drawnIssueNumber)&&/^20\d{5}$/.test(v.issueNumber)&&date(v.drawDate)&&date(v.nextDrawDate)&&Array.isArray(v.winningNumbers)&&v.winningNumbers.length===7)
 const numbers=[];for(const b of v.winningNumbers){requireValue(object(b)&&/^\d{1,2}$/.test(b.number)&&Number(b.number)>=1&&Number(b.number)<=49&&['red','blue','green'].includes(b.color)&&typeof b.zodiac==='string');numbers.push(Number(b.number))}requireValue(new Set(numbers).size===7)
 return v
}
export function sourceConfiguration(v){
 requireValue(object(v)&&/^source_[a-f0-9]{24}$/.test(v.id)&&typeof v.name==='string'&&v.name.length>0&&typeof v.endpoint==='string'&&['UNITE49','STANDARD_JSON'].includes(v.format)&&Number.isSafeInteger(v.priority)&&v.priority>=0&&typeof v.enabled==='boolean'&&Number.isSafeInteger(v.revision)&&v.revision>=1&&Number.isSafeInteger(v.ordinal))
 return v
}
export function sourceListing(v,market){
 requireValue(object(v)&&v.lotteryCode===market&&typeof v.canManage==='boolean'&&typeof v.autoMode==='boolean'&&typeof v.synchronizationAvailable==='boolean'&&typeof v.testingAvailable==='boolean'&&object(v.active)&&typeof v.note==='string'&&Array.isArray(v.sources)&&v.sources.length<=20&&Array.isArray(v.logs)&&v.logs.length<=30)
 const ids=[];for(const row of v.sources){sourceConfiguration(row);ids.push(row.id)}requireValue(new Set(ids).size===ids.length)
 for(const row of v.logs)requireValue(object(row)&&typeof row.id==='string'&&typeof row.sourceName==='string'&&Number.isSafeInteger(row.revision)&&['TEST','CONFIG','SYNC'].includes(row.purpose)&&statuses.includes(row.status)&&date(row.createdAt)&&typeof row.message==='string'&&(row.snapshot===null||typeof row.snapshot==='string'))
 return v
}
export function sourceTestResult(v){requireValue(object(v)&&typeof v.sourceName==='string'&&statuses.includes(v.status)&&typeof v.message==='string'&&date(v.testedAt)&&(!['COMPLETE','SYNCED'].includes(v.status)||object(v.snapshot)));if(v.snapshot!==null)sourceSnapshot(v.snapshot);return v}
export function sourceFields(v){return {name:v.name,endpoint:v.endpoint,format:v.format,priority:v.priority,enabled:v.enabled,revision:v.revision}}
