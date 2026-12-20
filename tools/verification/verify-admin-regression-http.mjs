// Isolated real webman/worker verification. No source or daily-preview requests.
import assert from 'node:assert/strict'
import {spawn} from 'node:child_process'
import {readFile,writeFile} from 'node:fs/promises'
import {randomUUID} from 'node:crypto'
import path from 'node:path'

const root=path.resolve('.'),run=`regression-http-${Date.now()}`,statePath=path.join(root,'backend/runtime',run+'.json')
const origin='http://127.0.0.1:8792',base='/api/admin/regression-cases',cookies=new Map()
const evidence={scope:'Isolated localhost real webman routes, durable regression worker and process restart',assertions:[],statePath,success:false}
const environment={...process.env,APP_HOST:'127.0.0.1',APP_PORT:'8792',DB_DRIVER:'json',DFH_STATE_PATH:statePath,COOKIE_SECURE:'false',WEBMAN_WORKERS:'1',QUICK_WORKER_ENABLED:'true',REGRESSION_WORKER_ENABLED:'true',BILLING_DEMO_MODE:'false',DEMO_ACCESS_CODE:'local-demo-gate',DEMO_LOGIN:'demo@example.test',DEMO_PASSWORD:'ChangeMe_12345',DEMO_ADMIN_LOGIN:'admin@example.test',DEMO_ADMIN_PASSWORD:'ChangeAdmin_12345'}
let child,output=''
const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms))
const check=(value,label)=>{assert.ok(value,label);evidence.assertions.push(label)}
async function call(url,method='GET',body,expected=200){
 const response=await fetch(origin+url,{method,redirect:'error',signal:AbortSignal.timeout(30000),headers:{Accept:'application/json','Content-Type':'application/json',Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body===undefined?undefined:JSON.stringify(body)})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],index=pair.indexOf('=');cookies.set(pair.slice(0,index),pair.slice(index+1))}
 const text=await response.text();assert.equal(response.status,expected,`${method} ${url}: ${text}`)
 return JSON.parse(text).data
}
async function start(){
 child=spawn('php',['windows.php'],{cwd:path.join(root,'backend'),windowsHide:true,env:environment,stdio:['ignore','pipe','pipe']})
 child.stdout.on('data',d=>output+=d);child.stderr.on('data',d=>output+=d)
 for(let i=0;i<80;i++){try{await call('/health');return}catch(e){if(child.exitCode!==null||i===79)throw e;await delay(100)}}
}
async function stop(){if(!child||child.exitCode!==null)return;const current=child;const exited=new Promise(resolve=>current.once('exit',resolve));current.kill();await exited;child=null}
const state=async()=>JSON.parse(await readFile(statePath,'utf8'))
const list=()=>call(base)
const detail=id=>call(`${base}/${id}`)
async function globalWrite(suffix,body={}){return call(base+suffix,'POST',{...body,expectedRevision:(await list()).revision,requestId:randomUUID()})}
async function create(rawText='特码 01 02 各10',extra={}){return globalWrite('',{rawText,lotteryCode:'MACAU',issueNumber:'2026111',sourceAccount:'',category:'HTTP验证',reviewNote:'',...extra})}
async function inspect(id,context={referenceYear:2026,yearZodiac:'马'}){return call(`${base}/${id}/inspect`,'POST',{...context,requestId:randomUUID()})}
async function audit(id,expected,decision='INCORRECT',runId=null){const c=await detail(id);return call(`${base}/${id}/audit`,'POST',{revision:c.revision,decision,category:c.category,note:'人工核对HTTP固定预期',expectedNote:'逐项核对了选择顺序、单价和金额',context:{referenceYear:2026,yearZodiac:'马'},expected,runId,requestId:randomUUID()})}
async function action(id,name,runId=null){const c=await detail(id);return call(`${base}/${id}/actions`,'POST',{revision:c.revision,action:name,runId,requestId:randomUUID()})}
async function progress(id){return call(`${base}/progress/${id}`)}

try{
 await start()
 await call(base,'GET',undefined,401);check(true,'anonymous access denied')
 await call('/api/auth/access','POST',{accessCode:'local-demo-gate'});await call('/api/auth/login','POST',{username:'demo@example.test',password:'ChangeMe_12345'})
 await call(base,'GET',undefined,401);check(true,'business identity cannot access administrator cases')
 await call('/api/admin/auth/login','POST',{username:'admin@example.test',password:'ChangeAdmin_12345'})
 const before=await state(),initial=await list(),context=await call(base+'/context'),options=await call(base+'/options')
 check(initial.total===0&&initial.revision===0,'fresh case repository is empty')
 check(!('regressionState' in await state()),'GET requests do not initialize persistent regression state')
 check(context.referenceYear===2026&&options.some(x=>x.value==='TE_MA'),'context and play choices read actual runtime')
 const c=await create('特码 01 02 各10\r\n'),first=await inspect(c.id)
 check((await list()).issues.every(issue=>typeof issue==='string'),'nonempty issue options retain string identity across PHP array keys')
 check(c.rawText.endsWith('\r\n')&&first.parseResult.betCount===2&&first.actual.totalAmount===20,'creation preserves original text and inspect executes the parser')
 check(first.outcome==='UNREVIEWED'&&first.comparisonComplete===true,'unreviewed deterministic output does not become a passing case')
 // Human fixed oracle: do not copy parser output into the expectation.
 const expected={statuses:['CONFIRMED'],amountComplete:true,totalAmount:20,recognizedAmount:20,betCount:2,clauses:[{region:'MACAU',play:'TE_MA',selection:'01、02',expandedNumbers:'01、02',amountScope:'EACH_NUMBER',unitAmount:10,betCount:2,totalAmount:20}],unresolvedTexts:[]}
 await audit(c.id,expected)
 const passed=await inspect(c.id);check(passed.outcome==='PASSED'&&(await detail(c.id)).workflowState==='VERIFY','reviewed fixed oracle passes and enters manual acceptance')
 await action(c.id,'ACCEPT',passed.id);check((await detail(c.id)).workflowState==='FIXED','current matching run can be accepted as repaired')
 const wrong=structuredClone(expected);wrong.clauses[0].selection='02、01'
 await audit(c.id,wrong)
 const failed=await inspect(c.id);check(failed.outcome==='FAILED'&&failed.differences.some(x=>x.includes('selection')),'same totals with reversed selection fail full semantic comparison')
 await action(c.id,'ADD_GOLD');check((await detail(c.id)).gold===true,'reviewed failing example can be retained as gold')
 const latest=await detail(c.id)
 await call(`${base}/${c.id}/actions`,'POST',{revision:latest.revision,action:'ACCEPT',runId:passed.id,requestId:randomUUID()},409)
 check(true,'stale passed run cannot accept a changed case')
 const retry={rawText:'特码 03 各5',lotteryCode:'MACAU',issueNumber:'2026111',sourceAccount:'重试',category:'',reviewNote:'',expectedRevision:(await list()).revision,requestId:randomUUID()}
 const retry1=await call(base,'POST',retry),retry2=await call(base,'POST',retry)
 check(retry1.id===retry2.id,'same successful request replays without duplicate case')
 await call(base,'POST',{...retry,rawText:'特码 04 各5'},409);check(true,'request ID cannot be reused with different contents')
 const longText='特码 01 各10'+' '.repeat(21000),longCase=await create(longText),longRun=await inspect(longCase.id)
 check(longCase.rawText===longText&&longRun.parseResult?.betCount===1,'administrator case supports original text longer than business 20000 limit')
 const zodiac=await create('特码 蛇 各10',{issueNumber:'2025111'}),historical=await inspect(zodiac.id,{referenceYear:2025,yearZodiac:'蛇'})
 check(historical.actual.betCount===5,'historical zodiac context changes only the test interpretation')
 const sourceA=await create('特码 07 各7',{sourceAccount:'甲'}),sourceB=await create('特码 07 各7',{sourceAccount:'乙'}),duplicate=await create('特码 07 各7',{sourceAccount:'甲'})
 const dedup=await globalWrite('/deduplicate',{issueNumber:'2026111',lotteryCode:'MACAU'})
 check(dedup.removed>=1&&!(await detail(sourceB.id)).deletedAt,'deduplication respects source identity')
 const sourceRows=await Promise.all([detail(sourceA.id),detail(duplicate.id)]),deleted=sourceRows.find(x=>x.deletedAt)
 check(!!deleted&&sourceRows.filter(x=>!x.deletedAt).length===1,'duplicate is soft deleted while one original remains')
 await action(deleted.id,'RESTORE');check(!(await detail(deleted.id)).deletedAt,'recycle-bin restore preserves the original case')
 const importData={sourceUrl:'https://source.example.invalid/export',account:'cc133',rows:[{id:'source-1',rawText:'特码 08 各8',lotteryCode:'MACAU',issueNumber:'2026111',errorMessage:'来源异常原文'}]}
 const imported=await globalWrite('/import',importData),again=await globalWrite('/import',importData)
 check(imported.imported===1&&again.imported===0&&again.skipped===1,'file import preserves unique source identity across requests')
 const importedCase=(await call(base+'?keyword=特码%2008')).items.find(x=>x.rawText==='特码 08 各8')
 check(importedCase&&importedCase.workflowState==='PENDING'&&!importedCase.gold,'import creates pending nongold cases')
 const missingPreview=await call(base+'/import-preview?issue=2026111')
 check(missingPreview.rows.length===0,'local source preview does not fetch remote data or invent a cc133 account')
 const periodId=randomUUID(),periodRequest={issueNumber:'2026111',requestId:randomUUID(),expectedRevision:(await list()).revision}
 const started=await call(base+`/run-period?progressId=${periodId}`,'POST',periodRequest)
 check(started.progressId===periodId&&started.total>1,'period run returns a persisted job receipt')
 const early=await progress(periodId);check(early.completed<early.total,'progress reports real unfinished work')
 await stop();await start()
 let final
 for(let i=0;i<100;i++){final=await progress(periodId);if(['COMPLETED','FAILED'].includes(final.state))break;await delay(150)}
 check(final.state==='COMPLETED'&&final.completed===final.total&&final.items.length===final.total,'period worker resumes after process restart and completes every saved item')
 const unique=new Set(final.items.map(x=>x.id));check(unique.size===final.total,'job replay never produces duplicate result IDs')
 const replay=await call(base+`/run-period?progressId=${periodId}`,'POST',periodRequest)
 check(replay.progressId===periodId&&(await progress(periodId)).completed===final.total,'retrying accepted period request does not enqueue again')
 const after=await state()
 for(const key of ['orders','salespersons','feedback','payments','walletReceipts','parserRuleConfig','zodiacConfigs','accountBusiness'])check(JSON.stringify(after[key])===JSON.stringify(before[key]),`regression workflow preserves ${key}`)
 await call('/api/admin/auth/logout','POST',{});await call(base,'GET',undefined,401);check(true,'logout revokes regression access')
 evidence.success=true
}finally{
 await stop()
 await writeFile(path.join(root,'backend/runtime',run+'.log'),output)
 await writeFile(path.join(root,'docs/verification/admin-regression-http.json'),JSON.stringify(evidence,null,2)+'\n')
}
console.log(JSON.stringify({success:evidence.success,assertions:evidence.assertions.length,statePath}))
