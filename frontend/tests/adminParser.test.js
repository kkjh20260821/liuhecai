import {test} from 'node:test'
import assert from 'node:assert/strict'
import {aliasesToText,parseAliases,parseNumbers,rulePayload,ruleDraft,casePayload,normalizeParserOverview,normalizeMappings,normalizeTryout,spanText,traceEvidenceRows,filterGoldCases} from '../src/domain/adminParser.js'

test('literal commas, quoted comma phrases and escaped quotes round-trip without splitting',()=>{
 const aliases=[',','，','每个数','甲,乙','甲，乙','含"引号','带\\反斜线']
 assert.deepEqual(parseAliases(aliasesToText(aliases)),aliases)
 assert.deepEqual(parseAliases('各数\r\n每个数, 每个号码\r\n\r\n'),['各数','每个数','每个号码'])
 assert.throws(()=>parseAliases('"坏JSON'),/完整 JSON/)
})
test('number set validation rejects discarded garbage and duplicate canonical numbers',()=>{
 assert.deepEqual(parseNumbers('01、2，03 49'),[1,2,3,49])
 for(const input of ['01 foo 02','1.5 2','01 1','00','50','','1e1','-1','01;02'])assert.throws(()=>parseNumbers(input))
})
test('rule payload preserves source condition and omits empty optional fields',()=>{
 const draft=ruleDraft(null);Object.assign(draft,{name:'  别名  ',aliasesText:'新玩法',resultType:'TE_MA',effectiveTime:'2026-11-25T10:20:00.000Z'})
 const value=rulePayload(draft);assert.equal(value.name,'别名');assert.deepEqual(value.aliases,['新玩法']);assert.equal(value.conditionJson,'{}');assert.equal(value.effectiveTime,'2026-11-25T10:20:00.000Z');assert.equal('amountScope' in value,false);assert.equal('id' in value,false)
 for(const conditionJson of ['[]','null','broken'])assert.throws(()=>rulePayload({...draft,conditionJson}))
 assert.throws(()=>rulePayload({...draft,priority:0.5}));assert.throws(()=>rulePayload({...draft,priority:10001}))
})
test('gold input preserves exact source and enforces integer counts and decimal money',()=>{
 const row={caseKey:'case',category:'numbers',sourceText:'01\r\n02 各10',expectedStatus:'CONFIRMED',expectedBlocks:1,expectedBets:2,expectedTotal:'20.00',enabled:true,provisional:false}
 assert.equal(casePayload(row).sourceText,row.sourceText);assert.equal(casePayload(row).expectedTotal,20)
 assert.throws(()=>casePayload({...row,expectedTotal:'0.001'}));assert.throws(()=>casePayload({...row,expectedBets:1.5}))
 assert.equal(casePayload({...row,expectedStatus:'UNSUPPORTED'}).expectedBets,0)
})

test('scheduled form payload preserves milliseconds and rejects dates JavaScript would normalize',()=>{
 const draft={...ruleDraft(null),name:'定时玩法',aliasesText:'别名',resultType:'PING_MA'}
 assert.equal(rulePayload({...draft,effectiveTime:'2030-01-01T08:00:00.500+08:00'}).effectiveTime,'2030-01-01T00:00:00.500Z')
 assert.equal(rulePayload({...draft,effectiveTime:'2000-02-29T00:00:00Z'}).effectiveTime,'2000-02-29T00:00:00.000Z')
 for(const effectiveTime of ['2030-02-30T00:00:00Z','2100-02-29T00:00:00Z','2030-01-01T24:00:00Z','2030-01-01T00:00:00+14:01','2030-01-01T00:00:00','2030-01-01T00:00:00.1234Z',0,false,[]])assert.throws(()=>rulePayload({...draft,effectiveTime}),/生效时间/)
 assert.equal('effectiveTime' in rulePayload({...draft,effectiveTime:''}),false)
})
test('malformed overview and number DTOs fail closed instead of granting writes',()=>{
 const value={revision:0,generation:0,published:{versionNo:1},draft:{versionNo:2},rules:[],history:[],diagnostics:[],playFamilyTargets:[],contextualTokenTargets:[]}
 assert.equal(normalizeParserOverview(value),value)
 for(const field of ['revision','generation','draft','diagnostics','contextualTokenTargets']){const bad={...value};delete bad[field];assert.throws(()=>normalizeParserOverview(bad))}
 assert.throws(()=>normalizeMappings({zodiacMappings:[{numbers:[1,50]}],waveMappings:[],numberSetMappings:[],zodiacSnapshotInSync:true,waveSnapshotInSync:true}))
})
test('source table hydrates every nested span and rejects out of bounds references',()=>{
 const result={status:'CONFIRMED',sourceText:0,clauses:[{sourceSpan:{sourceText:0,start:2,end:4}}]},payload={sourceTextTable:['😀01各10'],oldVersion:result,newVersion:result}
 const hydrated=normalizeTryout(payload);assert.equal(hydrated.newVersion.sourceText,'😀01各10');assert.equal(spanText(hydrated.newVersion.clauses[0].sourceSpan),'01');assert.equal(result.sourceText,0)
 assert.throws(()=>normalizeTryout({...payload,sourceTextTable:[]}));assert.equal(spanText({sourceText:'abc',start:0,end:5}),'来源范围无效')
})
test('gold filters never call absent runs failed or mix disabled cases into totals',()=>{
 const cases=[{caseKey:'a',category:'number',sourceText:'甲',enabled:true},{caseKey:'b',category:'number',sourceText:'乙',enabled:true,provisional:true},{caseKey:'c',category:'number',sourceText:'甲',enabled:false}]
 assert.equal(filterGoldCases(cases,null,'','ALL','FAILED').length,0)
 const run={cases:[{caseKey:'a',passed:false},{caseKey:'b',passed:true}]}
 assert.deepEqual(filterGoldCases(cases,run,'甲','ALL','FAILED').map(r=>r.caseKey),['a']);assert.deepEqual(filterGoldCases(cases,run,'','ALL','PROVISIONAL').map(r=>r.caseKey),['b'])
})
test('readable evidence keeps original UTF-16 spans and explicit normalization pairs',()=>{
 const result={sourceText:'😀０１各１０',tokens:[{type:'NUMBER',sourceSpan:{start:2,end:4}}],normalizationEdits:[{type:'FULL_WIDTH_DIGIT',originalText:'０１',normalizedText:'01',sourceSpan:{start:2,end:4}}]}
 assert.deepEqual(traceEvidenceRows(result,'token'),[{type:'NUMBER',original:'０１',normalized:'',range:'[2, 4)'}])
 assert.deepEqual(traceEvidenceRows(result,'normalization'),[{type:'FULL_WIDTH_DIGIT',original:'０１',normalized:'01',range:'[2, 4)'}])
 assert.equal(traceEvidenceRows({...result,tokens:[{type:'NUMBER',sourceSpan:{start:1,end:100}}]},'token')[0].range,'来源范围无效')
 assert.deepEqual(traceEvidenceRows({},'token'),[])
})
