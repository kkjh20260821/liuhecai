// Real isolated webman requests. Never targets the source website or daily preview.
import assert from 'node:assert/strict'
import {spawn} from 'node:child_process'
import {readFile,writeFile,readdir,stat} from 'node:fs/promises'
import {randomUUID} from 'node:crypto'
import path from 'node:path'
const root=path.resolve('.'),run=`security-http-${Date.now()}`,statePath=path.join(root,'backend/runtime',run+'.json')
const securityPath=path.join(root,'backend/runtime',run+'-security'),origin='http://127.0.0.1:8793',base='/api/admin/security-config'
const admin=new Map(),business=new Map(),anonymous=new Map()
const evidence={scope:'Isolated localhost real webman, policy publication, request enforcement, traffic and SSE lifetime',assertions:[],statePath,securityPath,success:false}
const environment={...process.env,APP_HOST:'127.0.0.1',APP_PORT:'8793',DB_DRIVER:'json',DFH_STATE_PATH:statePath,SECURITY_STATE_PATH:securityPath,SECURITY_TRUSTED_PROXIES:'',COOKIE_SECURE:'false',WEBMAN_WORKERS:'1',QUICK_WORKER_ENABLED:'false',REGRESSION_WORKER_ENABLED:'false',BILLING_DEMO_MODE:'false',DEMO_ACCESS_CODE:'local-demo-gate',DEMO_LOGIN:'demo@example.test',DEMO_PASSWORD:'ChangeMe_12345',DEMO_ADMIN_LOGIN:'admin@example.test',DEMO_ADMIN_PASSWORD:'ChangeAdmin_12345'}
let child,output='',streamAbort
const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms)),check=(condition,label)=>{assert.ok(condition,label);evidence.assertions.push(label)}
function headers(jar,extra={}){return {Accept:'application/json','Content-Type':'application/json',Cookie:[...jar].map(([k,v])=>`${k}=${v}`).join('; '),...extra}}
async function request(url,{method='GET',body,expected=200,jar=admin,extra={}}={}){
 const response=await fetch(origin+url,{method,redirect:'error',signal:AbortSignal.timeout(20000),headers:headers(jar,extra),body:body===undefined?undefined:JSON.stringify(body)})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],index=pair.indexOf('=');jar.set(pair.slice(0,index),pair.slice(index+1))}
 const text=await response.text();assert.equal(response.status,expected,`${method} ${url}: ${text}`)
 const json=JSON.parse(text);return {data:json.data,code:json.code,headers:response.headers,status:response.status}
}
const get=async suffix=>(await request(base+suffix)).data
async function start(){
 child=spawn('php',['windows.php'],{cwd:path.join(root,'backend'),windowsHide:true,env:environment,stdio:['ignore','pipe','pipe']})
 child.stdout.on('data',d=>output+=d);child.stderr.on('data',d=>output+=d)
 for(let i=0;i<80;i++){try{await request('/health',{jar:anonymous});return}catch(e){if(child.exitCode!==null||i===79)throw e;await delay(150)}}
}
async function stop(){if(!child||child.exitCode!==null)return;const current=child,exited=new Promise(resolve=>current.once('exit',resolve));current.kill();await exited;child=null}
const rule=(mode,extra={})=>({category:'READ',subject:'IP',perMinute:1,burst:1,maxConcurrent:0,mode,...extra})
async function draft(rules){const current=await get('/rate-limits');return (await request(base+'/rate-limits/draft',{method:'PUT',body:{expectedRevision:current.draftRevision,rules,requestId:randomUUID()}})).data}
async function publish(){const current=await get('/rate-limits');return (await request(base+'/rate-limits/publish',{method:'POST',body:{expectedRevision:current.draftRevision,requestId:randomUUID()}})).data}
async function configure(rules){await draft(rules);return publish()}
const businessRead=options=>request('/api/current-issue',{jar:business,...options})
const loadState=async()=>JSON.parse(await readFile(statePath,'utf8'))
async function securityFiles(directory){const result=[];for(const item of await readdir(directory,{withFileTypes:true})){const file=path.join(directory,item.name);if(item.isDirectory())result.push(await securityFiles(file));else if(item.name.endsWith('.json')){try{if((await stat(file)).size<8*1024*1024)result.push(await readFile(file,'utf8'))}catch(error){if(error.code!=='ENOENT')throw error}}}return result.join('\n')}
try{
 await start()
 await request(base+'/rate-limits',{jar:anonymous,expected:401});check(true,'anonymous cannot read global security policy')
 await request('/api/auth/access',{method:'POST',jar:business,body:{accessCode:'local-demo-gate'}})
 await request('/api/auth/login',{method:'POST',jar:business,body:{username:'demo@example.test',password:'ChangeMe_12345'}})
 await request(base+'/monitor',{jar:business,expected:401});check(true,'business session does not grant administrator monitoring access')
 await request('/api/admin/auth/login',{method:'POST',body:{username:'admin@example.test',password:'ChangeAdmin_12345'}})
 const before=await loadState(),initial=await get('/rate-limits')
 check(initial.publishedRules.every(r=>r.mode==='DISABLED'),'initial published rules are explicitly disabled')
 const saved=await draft([rule('ENFORCE')]);await businessRead();await businessRead();check(saved.draftRules[0].mode==='ENFORCE','saving draft does not activate enforcement')
 const sameId=randomUUID(),saveRequest={expectedRevision:saved.draftRevision,rules:[rule('OBSERVE')],requestId:sameId}
 const once=(await request(base+'/rate-limits/draft',{method:'PUT',body:saveRequest})).data,twice=(await request(base+'/rate-limits/draft',{method:'PUT',body:saveRequest})).data
 check(once.draftRevision===twice.draftRevision,'lost draft response can retry without another revision')
 await request(base+'/rate-limits/draft',{method:'PUT',body:{...saveRequest,rules:[rule('DISABLED')]},expected:409});check(true,'request ID reuse with different data is rejected')
 await request(base+'/rate-limits/draft',{method:'PUT',body:{expectedRevision:initial.draftRevision,rules:[rule('DISABLED')],requestId:randomUUID()},expected:409});check(true,'stale draft revision cannot overwrite the current policy')
 await request(base+'/rate-limits/draft',{method:'PUT',body:{expectedRevision:once.draftRevision,rules:[rule('OBSERVE'),rule('OBSERVE')],requestId:randomUUID()},expected:422});check(true,'duplicate category and subject rules are rejected')
 const observed=await publish();await businessRead();await businessRead();await businessRead()
 const monitorObserved=await get('/monitor');check(monitorObserved.observed>=2&&monitorObserved.recent.some(r=>r.action==='OBSERVED'&&r.requestCategory==='READ'),'observe mode records real over-limit requests without rejecting them')
 const enforced=await configure([rule('ENFORCE')]);const limited=await businessRead({expected:429})
 check(Number(limited.headers.get('retry-after'))>=1,'enforcement returns HTTP 429 with Retry-After')
 check(enforced.publishedVersion>observed.publishedVersion,'publication creates an increasing immutable version')
 await businessRead({expected:429,extra:{'X-Forwarded-For':'198.51.100.11','X-Real-IP':'198.51.100.12'}});check(true,'untrusted forwarding headers do not create another IP allowance')
 await publish();await businessRead({expected:429});check(true,'republishing identical policy does not reset the exhausted bucket')
 const rejectionMonitor=await get('/monitor');check(rejectionMonitor.rejected>=3&&rejectionMonitor.recent.some(r=>r.action==='REJECTED'&&r.subject==='127.0.0.1'),'real rejected requests appear under the connection IP')
 const current=await get('/rate-limits'),rollback=(await request(base+'/rate-limits/rollback',{method:'POST',body:{expectedRevision:current.draftRevision,targetVersion:observed.publishedVersion,requestId:randomUUID()}})).data
 check(rollback.publishedVersion>current.publishedVersion&&rollback.publishedRules[0].mode==='OBSERVE','rollback republishes historical rules as a new version')
 await businessRead();check(true,'rollback changes actual request behavior')
 await configure([rule('ENFORCE',{perMinute:100000,burst:1000,maxConcurrent:1})])
 streamAbort=new AbortController()
 const stream=await fetch(origin+'/api/invites/rewards/events',{headers:headers(business,{Accept:'text/event-stream'}),signal:streamAbort.signal})
 check(stream.status===200&&stream.headers.get('content-type')?.includes('text/event-stream'),'real wallet event stream opens successfully')
 const reader=stream.body.getReader();await reader.read()
 await businessRead({expected:429});check(true,'SSE keeps its concurrency allowance after the response headers arrive')
 const active=await get('/traffic');check(active.traffic.active>=1,'traffic active count includes the open stream')
 await draft([rule('ENFORCE',{perMinute:100000,burst:1000,maxConcurrent:1})]);await publish();await businessRead({expected:429});check(true,'publication still counts streams admitted under an older policy')
 streamAbort.abort();streamAbort=null;await reader.cancel().catch(()=>{});await delay(400);await businessRead();check(true,'closing the stream releases concurrency exactly once')
 const restartedStreamAbort=new AbortController();streamAbort=restartedStreamAbort
 const restartedStream=await fetch(origin+'/api/invites/rewards/events',{headers:headers(business,{Accept:'text/event-stream'}),signal:restartedStreamAbort.signal});check(restartedStream.status===200,'second stream opens before process restart')
 await stop();streamAbort.abort();streamAbort=null;await start();await delay(6500);await businessRead();check(true,'process restart reclaims dead-owner concurrency without losing published policy')
 const afterRestart=await get('/rate-limits');check(afterRestart.publishedVersion>=rollback.publishedVersion,'policy and immutable version history survive process restart')
 await configure([rule('DISABLED')]);await businessRead();await businessRead();check(true,'disabled rules no longer reject requests')
 const marker='SECRET_QUERY_'+randomUUID().replaceAll('-','');await request('/api/current-issue?private='+marker,{jar:business,extra:{'X-Verification-Secret':marker}})
 await delay(1500)
 const metrics=await get('/traffic');check(metrics.traffic.rolling.requests>0&&metrics.traffic.rolling.limited>0&&metrics.traffic.rolling.clientErrors>=metrics.traffic.rolling.limited,'traffic aggregates actual completions and 429 status codes')
 check(metrics.traffic.monitoringRequests>0,'monitoring and health requests are counted separately')
 check(Object.keys(metrics.traffic.currentMinuteDetails).some(k=>k.includes('/api/current-issue')),'current-minute details expose a normalized route')
 check(metrics.edge.available===false,'unconfigured website ingress is unavailable instead of invented zero traffic')
 check(metrics.resources.heapUsed>0&&metrics.resources.databaseWaiting===null,'PHP memory is measured and unavailable pool waiting stays null')
 check(!(await securityFiles(securityPath)).includes(marker),'sensitive query/header marker is absent from persisted security records')
 const history=await get('/traffic/history?minutes=15');check(Array.isArray(history.points)&&history.bucketSeconds>0,'history returns persisted aggregate structure')
 await request(base+'/traffic/history?minutes=0',{expected:422});check(true,'invalid history duration is rejected')
 const after=await loadState()
 for(const key of ['orders','salespersons','feedback','payments','walletReceipts','accountBusiness','parserRuleConfig','regressionState','zodiacConfigs','adminCredentials'])check(JSON.stringify(before[key])===JSON.stringify(after[key]),`security workflow preserves ${key}`)
 await request('/api/admin/auth/logout',{method:'POST',body:{}});await request(base+'/rate-limits',{expected:401});check(true,'logout removes security configuration access')
 evidence.success=true
}finally{
 streamAbort?.abort();await stop();await writeFile(path.join(root,'backend/runtime',run+'.log'),output);await writeFile(path.join(root,'docs/verification/admin-security-http.json'),JSON.stringify(evidence,null,2)+'\n')
}
console.log(JSON.stringify({success:evidence.success,assertions:evidence.assertions.length,statePath,securityPath}))
