// Starts an isolated local API and never connects to the source or daily preview.
import assert from 'node:assert/strict'
import {spawn} from 'node:child_process'
import {readFile,writeFile} from 'node:fs/promises'
import path from 'node:path'
const root=path.resolve('.'),run=`parser-http-${Date.now()}`,statePath=path.join(root,'backend/runtime',run+'.json'),base='http://127.0.0.1:8791'
const evidence={scope:'isolated localhost webman, real routes and business queue',assertions:[],statePath,success:false},cookies=new Map()
const child=spawn('php',['windows.php'],{cwd:path.join(root,'backend'),windowsHide:true,env:{...process.env,APP_HOST:'127.0.0.1',APP_PORT:'8791',DB_DRIVER:'json',DFH_STATE_PATH:statePath,COOKIE_SECURE:'false',WEBMAN_WORKERS:'1',BILLING_DEMO_MODE:'false',DEMO_ACCESS_CODE:'local-demo-gate',DEMO_LOGIN:'demo@example.test',DEMO_PASSWORD:'ChangeMe_12345',DEMO_ADMIN_LOGIN:'admin@example.test',DEMO_ADMIN_PASSWORD:'ChangeAdmin_12345'},stdio:['ignore','pipe','pipe']})
let output='';child.stdout.on('data',d=>{output+=d});child.stderr.on('data',d=>{output+=d})
function check(value,label){assert.ok(value,label);evidence.assertions.push(label)}
async function call(url,method='GET',data,expected=200){const response=await fetch(base+url,{method,redirect:'error',signal:AbortSignal.timeout(20000),headers:{Accept:'application/json','Content-Type':'application/json',Cookie:[...cookies].map(([k,v])=>k+'='+v).join('; ')},body:data===undefined?undefined:JSON.stringify(data)});for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}assert.equal(response.status,expected,method+' '+url+' '+await response.clone().text());return (await response.json()).data}
const admin='/api/admin/parser-rules';let overview
async function refresh(){return overview=await call(admin)}
let sequence=0
async function mutate(url,method='POST',data={}){const result=await call(admin+url,method,{...data,expectedRevision:overview.revision,requestId:`http-parser-${++sequence}`});await refresh();return result}
try{
 for(let i=0;i<60;i++){try{await call('/health');break}catch(e){if(child.exitCode!==null||i===59)throw e;await new Promise(r=>setTimeout(r,100))}}
 await call(admin,'GET',undefined,401);check(true,'anonymous cannot read global parser config')
 await call('/api/auth/access','POST',{accessCode:'local-demo-gate'});await call('/api/auth/login','POST',{username:'demo@example.test',password:'ChangeMe_12345'})
 await call(admin,'GET',undefined,401);check(true,'business session cannot act as administrator')
 const directory=await call('/api/salespersons'),people=Array.isArray(directory)?directory:directory?.items
 assert.ok(Array.isArray(people)&&people.length>1,'salesperson directory exposes at least two usable entries')
 const person=people[1],text='组合别名 01 02 各10',input={salespersonId:person.id,rawText:text,fallbackLotteryCode:'MACAU'}
 const oldPreview=await call('/api/bets/quick/preview','POST',input)
 const traced=await call('/api/bets/quick/trace','POST',{rawText:'特码 ０１ ０２ 各１０'})
 const tokenText=traced.parseResult.tokens.filter(t=>t.type==='NUMBER').map(t=>t.sourceSpan.text)
 check(JSON.stringify(tokenText)===JSON.stringify(['０１','０２'])&&traced.parseResult.tokens.some(t=>t.type==='AMOUNT'&&t.normalizedText==='10'),'trace exposes real parser tokens with fullwidth original source')
 await call('/api/admin/auth/login','POST',{username:'admin@example.test',password:'ChangeAdmin_12345'});await refresh();check(overview.revision===0&&overview.generation===0,'fresh admin overview exposes unpersisted baseline')
 const baseline=JSON.parse(await readFile(statePath,'utf8'))
 await call(admin+'/tryout?sourceTable=true','POST',{sourceText:text,_parserRuleSnapshot:{}},422);check(true,'client cannot inject draft snapshot override')
 await mutate('/reference-snapshots/sync');const maps=await call(admin+'/mappings');check(maps.zodiacSnapshotInSync&&maps.waveSnapshotInSync,'reference snapshots synchronized')
 const rule=await mutate('/rules','POST',{name:'HTTP组合别名',category:'PLAY_ALIAS',aliases:['组合别名'],resultType:'ER_ZHONG_ER',conditionJson:'{}',amountScope:'',priority:100,enabled:true})
 check(overview.rules.some(r=>r.id===rule.id),'created rule appears in draft')
 const trial=await call(admin+'/tryout?sourceTable=true','POST',{sourceText:text});check(trial.newVersion.betCount===1&&trial.newVersion.totalAmount===10,'draft trial executes real alias')
 check((await call('/api/bets/quick/preview','POST',input)).previewCheck===oldPreview.previewCheck,'draft changes leave production preview unchanged')
 const confirmed=await mutate('/gold-tests/cases/confirm-parsed','POST',{sourceText:text});check(confirmed.expectedBets===1&&confirmed.expectedStatus==='CONFIRMED','confirm-parsed saves actual trial expectations')
 const cases=await call(admin+'/gold-tests/cases');check(cases.length===4,'seed and confirmed gold cases readable')
 const plan=await call(admin+`/gold-tests/cases/${confirmed.id}/repair-plan`,'POST',{});check(!plan.applicable&&plan.projectedMatches,'already passing gold requires no repair')
 const gold=await mutate('/gold-tests');check(gold.publishable&&gold.total===4&&gold.passed===4,'all current gold cases pass')
 const issue=oldPreview.issueNumber
 const taskId='parser-http-old-queue';await call('/api/bets/quick/tasks','POST',{...input,taskId,sourceIssueNumber:issue,previewCheck:oldPreview.previewCheck},202)
 await mutate('/publish','POST',{force:false,reason:'HTTP发布验收'});check(overview.generation===1,'publication commits a new generation')
 const fresh=await call('/api/bets/quick/preview','POST',input);check(fresh.betCount===1&&fresh.totalAmount===10&&fresh.previewCheck!==oldPreview.previewCheck,'business preview uses published snapshot')
 let task;for(let i=0;i<40;i++){task=await call('/api/bets/quick/tasks/'+taskId);if(['FAILED','SUCCESS'].includes(task.status))break;await new Promise(r=>setTimeout(r,100))}
 check(task.status==='FAILED'&&task.errorCode==='QUICK_PREVIEW_CHANGED','queued old preview fails after publication')
 await mutate('/versions/rules_baseline/rollback?reason='+encodeURIComponent('HTTP回滚验证原因'))
 const rolled=await call('/api/bets/quick/preview','POST',input);check(overview.generation===2&&rolled.betCount===oldPreview.betCount&&rolled.previewCheck!==oldPreview.previewCheck,'rollback restores baseline with new identity, preventing ABA')
 const logs=await call(admin+'/audit');check(logs.length>=6&&logs.every(r=>r.operator),'real admin audit rows readable')
 await call('/api/admin/auth/logout','POST',{});await call(admin,'GET',undefined,401);check(true,'logout invalidates parser access')
 const after=JSON.parse(await readFile(statePath,'utf8'));for(const key of ['orders','salespersons','feedback','payments','walletReceipts'])check(JSON.stringify(after[key])===JSON.stringify(baseline[key]),'workflow preserves '+key)
 evidence.success=true
}finally{
 child.kill();await Promise.race([new Promise(r=>child.once('exit',r)),new Promise(r=>setTimeout(r,3000))])
 await writeFile(path.join(root,'docs/verification/admin-parser-http.json'),JSON.stringify(evidence,null,2)+'\n');await writeFile(path.join(root,'backend/runtime',run+'.log'),output)
}
console.log(JSON.stringify({passed:evidence.assertions.length,success:evidence.success,evidence:'docs/verification/admin-parser-http.json'}))
