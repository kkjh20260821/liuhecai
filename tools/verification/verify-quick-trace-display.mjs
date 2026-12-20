import fs from 'node:fs/promises'
import path from 'node:path'
import vm from 'node:vm'
import crypto from 'node:crypto'
import assert from 'node:assert/strict'
import {tracePlayLabel,traceSelector,traceSelectors,traceFormula,traceDeclaredTotal,traceMoney,traceNormalization,traceWarning,traceSummary} from '../../frontend/src/domain/quickTraceDisplay.js'
const root=path.resolve(import.meta.dirname,'../..'),file=path.join(root,'docs/evidence/live-assets-2026-11-27/QuickParseTracePage-BL5ASd9o.js'),asset=await fs.readFile(file),text=asset.toString(),source=vm.createContext({Intl})
for(const [start,end]of [['var v=','function b('],['function b(','var C='],['function E(','var ce='],['function St(','function G(']]){
 const a=text.indexOf(start),b=text.indexOf(end,a);assert(a>=0&&b>a);vm.runInContext(text.slice(a,b),source,{timeout:1000})
}
let checks=0,clauses=0,records=0;const files=[]
const equal=(a,b,label)=>{assert.deepEqual(JSON.parse(JSON.stringify(a)),JSON.parse(JSON.stringify(b)),label);checks++}
for(const name of await fs.readdir(path.join(root,'docs/evidence'))){
 if(!/^quick-.*live-.*\.json$/.test(name))continue
 const data=JSON.parse(await fs.readFile(path.join(root,'docs/evidence',name),'utf8'));let used=false
 for(const sample of data.observations??[]){
  const trace=sample.result?.data;if(!trace?.parseResult?.clauses)continue;records++;used=true
  for(const clause of trace.parseResult.clauses){
   clauses++;equal(tracePlayLabel(clause.play),source.y(clause.play),name+' play label '+sample.sample);equal(traceSelectors(clause.selectors),source.x(clause.selectors),name+' selectors '+sample.sample)
   equal(traceFormula(clause),source.O(clause),name+' formula '+sample.sample)
   equal(traceDeclaredTotal(trace.parseResult.clauses,clause),source.S(trace.parseResult.clauses,clause),name+' declared total '+sample.sample)
  }
 }
 if(used)files.push(name)
}
for(const selector of [{bankers:[{number:1}],drags:[{number:2},{number:3}]},{left:[{zodiac:'鼠'}],right:[{wave:'红波'}]},{members:[{number:1},{tail:0}]},{property:'DIGIT_SUM_ODD'},{source:{text:'未知选择'}},{numberSet:'大单'}])equal(traceSelector(selector),source.b(selector),'structured selector')
for(const value of ['12345.67',0,-12.5])equal(traceMoney(value),Number(value).toLocaleString('zh-CN',{maximumFractionDigits:2}),'grouped money')
for(const value of ['UNICODE_WIDTH','FINANCIAL_NUMERAL','USER_CONFIRMED_ANNOTATION','UNKNOWN'])equal(traceNormalization(value),source.St(value),'normalization label')
assert.equal(traceWarning('UNKNOWN_CONTENT',{start:2,end:4},[{type:'UNKNOWN',sourceSpan:{start:3,end:5}}]),'存在未识别文字');checks++
assert.equal(traceWarning('UNKNOWN_CONTENT',{start:2,end:4},[]),'选择内容、金额或玩法关系未确定');checks++
const partial={executable:false,executableTotal:0,canonicalCommands:[],parseResult:{status:'AMBIGUOUS',clauses:[{}],recognizedBetCount:2,recognizedAmount:12.34,totalAmount:56.78,unrecognizedCount:1,unresolvedBlocks:[{}]}}
assert.deepEqual([traceSummary(partial).count,traceSummary(partial).amount,traceSummary(partial).label],[2,56.78,'待复核金额']);checks++
const report={observedAt:new Date().toISOString(),scope:'Offline source b/x/O/S/St pure function comparison against retained trace DTOs; no source network or persistence',sourceSha256:crypto.createHash('sha256').update(asset).digest('hex'),sourceRecords:records,sourceClauses:clauses,files,checks,passed:true,sourceNetworkRequests:0}
await fs.writeFile(path.join(root,'docs/verification/trace-display-source-functions-20261128.json'),JSON.stringify(report,null,2)+'\n')
console.log(JSON.stringify({passed:true,checks,records,clauses}))
