export const reviewStates=[['','全部','total'],['PENDING','待审核','pending'],['INCORRECT','待修复','incorrect'],['VERIFY','待验收','verify'],['FIXED','已修复','fixed'],['CORRECT','审核正确','correct'],['UNCERTAIN','待确认','uncertain']]
export const reviewLabels=Object.fromEntries([...reviewStates,['DELETED','已删除'],['GOLD','案例金标']].map(([k,v])=>[k,v]))
export const parseLabels={CONFIRMED:'解析确认',AMBIGUOUS:'待复核',UNSUPPORTED:'无法解析',ERROR:'解析异常',NOT_RUN:'未解析',BLOCKED:'规则不可执行'}
export const outcomeLabels={PASSED:'回归通过',FAILED:'与预期不符',UNREVIEWED:'尚无核对预期',ERROR:'执行异常',STALE:'结果已过期'}
export const amountLabels={EACH_NUMBER:'各号',EACH_TAIL:'各尾',EACH_ZODIAC:'各肖',EACH_COMBINATION:'每组 / 每注',PACKAGE_TOTAL:'包额'}
export const zodiacNames=['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪']
export const regionLabel=v=>({MACAU:'澳门',HONG_KONG:'香港',DEFAULT:'默认地区',BOTH:'港澳'}[v]||v)
export const money=v=>v!==null&&v!==''&&Number.isFinite(Number(v))?Number(v).toFixed(2):'—'
export const time=v=>v&&Number.isFinite(Date.parse(v))?new Date(v).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false}):'—'
export const percentage=(n,d)=>d?`${(100*n/d).toFixed(1)}%`:'—'
export const progressPercent=v=>!v?0:v.state==='COMPLETED'?100:v.total?Math.min(99,Math.floor(v.completed/v.total*100)):0
export const eventLabel=v=>v?.startsWith('DEDUPLICATED_TO_')?'清理重复，保留案例 #'+v.slice(16):({CREATED:'录入案例',IMPORTED:'迁入原单',AUDITED:'审核结论',REVIEWED:'保存预期',ADD_GOLD:'设为金标',REMOVE_GOLD:'移出金标',DELETE:'删除案例',RESTORE:'恢复案例',ACCEPT:'验收修复'}[v]||v)
export function amountFormula(c){
 const total='¥'+money(c.totalAmount),zodiacs=items=>(items||[]).reduce((n,s)=>n+(s.zodiac?1:s.left?zodiacs(s.left):0),0)
 if(c.amountScope==='PACKAGE_TOTAL')return '本段共包 '+total
 const pair={EACH_ZODIAC:[zodiacs(c.selectors),'个生肖'],EACH_TAIL:[(c.selectors||[]).filter(s=>s.tail!==undefined).length,'个尾数'],EACH_NUMBER:[c.betCount,'个号码'],EACH_COMBINATION:[c.betCount,'注']}[c.amountScope]
 if(!pair)return '本段小计 '+total
 return pair[0]>0&&Math.abs(pair[0]*c.unitAmount-c.totalAmount)<0.005?`${pair[0]} ${pair[1]} × ¥${money(c.unitAmount)} = ${total}`:`原文单价 ¥${money(c.unitAmount)} · 本段小计 ${total}`
}
export function declaredComparison(clauses,c){if(!c.declaredTotal)return null;const groups=new Set(clauses.filter(x=>x.declaredTotal).map(x=>x.blockOrder)),last=Math.max(...clauses.map(x=>x.blockOrder)),whole=groups.size===1&&groups.has(last),calculated=(whole?clauses:clauses.filter(x=>x.blockOrder===c.blockOrder)).reduce((n,x)=>n+x.totalAmount,0),declared=c.declaredTotal.amount;return {label:whole?'正文合计':'本组正文合计',calculated,declared,difference:Math.round((declared-calculated)*100)/100,matched:c.declaredTotalMatched}}
const record=v=>v&&typeof v==='object'&&!Array.isArray(v)
const integer=v=>Number.isSafeInteger(v)&&v>=0
const identity=v=>(typeof v==='string'&&v.length>0)||(Number.isSafeInteger(v)&&v>0)
const statuses=['CONFIRMED','AMBIGUOUS','UNSUPPORTED']
const amount=v=>typeof v==='number'&&Number.isFinite(v)&&v>=0&&v<=1e9&&Math.abs(v*100-Math.round(v*100))<0.00001
export function normalizeList(v){
 if(!record(v)||!integer(v.revision)||!integer(v.page)||v.page<1||!integer(v.total)||!Array.isArray(v.items)||!Array.isArray(v.issues)||v.issues.some(x=>typeof x!=='string')||!record(v.summary)||reviewStates.some(([, ,key])=>!integer(v.summary[key])))throw new Error('案例列表响应不完整，请重新读取')
 const ids=new Set();for(const row of v.items){if(!record(row)||!identity(row.id)||ids.has(String(row.id))||!integer(row.revision)||typeof row.rawText!=='string'||!['MACAU','HONG_KONG'].includes(row.lotteryCode)||typeof row.workflowState!=='string')throw new Error('案例字段响应不完整，请重新读取');ids.add(String(row.id))}
 return v
}
export function normalizeRun(v){
 if(!record(v)||!identity(v.id)||!identity(v.caseId)||!Object.hasOwn(outcomeLabels,v.outcome)||!Array.isArray(v.differences)||v.differences.some(x=>typeof x!=='string'))throw new Error('运行结果响应不完整，请核对运行记录')
 if(v.parseResult!==null&&v.parseResult!==undefined){const p=v.parseResult;if(!record(p)||typeof p.status!=='string'||!Array.isArray(p.clauses)||!Array.isArray(p.tokens)||!Array.isArray(p.warnings))throw new Error('解析过程响应不完整')}
 if(v.actual)validateExpected(v.actual)
 return v
}
export function normalizeDetail(v){
 if(!record(v)||!identity(v.id)||!integer(v.revision)||typeof v.rawText!=='string'||!['MACAU','HONG_KONG'].includes(v.lotteryCode)||!Array.isArray(v.runs)||!Array.isArray(v.events))throw new Error('案例详情响应不完整，请重新读取')
 v.runs.forEach(normalizeRun);if(v.expected)validateExpected(v.expected)
 for(const e of v.events)if(!record(e)||!record(e.snapshot)||typeof e.eventType!=='string')throw new Error('审核记录响应不完整')
 return v
}
export function normalizeContext(v){if(!record(v)||!validContext(v.referenceYear,v.yearZodiac)||!record(v.issues)||typeof v.ruleVersion!=='string')throw new Error('解析上下文响应不完整');return v}
export function normalizeOptions(v){if(!Array.isArray(v)||v.some(r=>!record(r)||typeof r.value!=='string'||typeof r.label!=='string'))throw new Error('玩法选项响应不完整');return v}
export function normalizeBatch(v){if(!record(v)||!integer(v.total)||!Array.isArray(v.items)||v.items.length!==v.total)throw new Error('批量运行结果响应不完整');v.items.forEach(normalizeRun);return v}
export function normalizeProgress(v){
 if(!record(v)||typeof v.progressId!=='string'||!['RUNNING','SAVING','COMPLETED','FAILED'].includes(v.state)||['total','completed','confirmed','ambiguous','unsupported','errors','passed','failed','unreviewed'].some(k=>!integer(v[k]))||v.completed>v.total||!Array.isArray(v.items))throw new Error('进度响应不完整，请重新读取')
 if(v.state==='COMPLETED'&&(v.completed!==v.total||v.items.length!==v.total))throw new Error('完成回执缺少运行记录')
 v.items.forEach(normalizeRun);return v
}
export function validContext(year,zodiac){return Number.isInteger(year)&&year>=1900&&year<=2100&&zodiacNames.includes(zodiac)}
export function emptyExpected(){return {statuses:[],amountComplete:false,totalAmount:0,recognizedAmount:0,betCount:0,clauses:[],unresolvedTexts:[]}}
export function emptyClause(region='MACAU'){return {region,play:'',selection:'',expandedNumbers:'',amountScope:'EACH_NUMBER',unitAmount:0,betCount:0,totalAmount:0}}
export function validateExpected(v){
 if(!record(v)||!Array.isArray(v.statuses)||!v.statuses.length||v.statuses.some(x=>!statuses.includes(x))||new Set(v.statuses).size!==v.statuses.length||typeof v.amountComplete!=='boolean'||!amount(v.totalAmount)||!amount(v.recognizedAmount)||!integer(v.betCount)||!Array.isArray(v.clauses)||!Array.isArray(v.unresolvedTexts)||v.unresolvedTexts.some(x=>typeof x!=='string'))throw new Error('请核对预期状态、金额、注数和未识别范围；金额最多两位小数')
 for(const c of v.clauses)if(!record(c)||!['MACAU','HONG_KONG','BOTH'].includes(c.region)||typeof c.play!=='string'||!c.play||typeof c.selection!=='string'||typeof c.expandedNumbers!=='string'||!Object.hasOwn(amountLabels,c.amountScope)||!amount(c.unitAmount)||!amount(c.totalAmount)||!integer(c.betCount))throw new Error('请完整填写每条预期的地区、玩法、选择、计价、金额及注数')
 return v
}
export function validateImport(v,size=0){
 if(size>5*1024*1024)throw new Error('文件超过5MB，请分批导入')
 if(!record(v)||typeof v.sourceUrl!=='string'||!v.sourceUrl.trim()||typeof v.account!=='string'||!/^cc133(@qq\.com)?$/.test(v.account)||!Array.isArray(v.rows))throw new Error('请使用含 sourceUrl、account 和 rows 的 cc133 来源导出文件')
 if(!v.rows.length||v.rows.length>200)throw new Error('每次迁入1至200条')
 if(v.rows.some(r=>!record(r)||!identity(r.id)||typeof r.rawText!=='string'||!r.rawText.trim()||r.rawText.length>60000||!['MACAU','HONG_KONG'].includes(r.lotteryCode)||typeof r.issueNumber!=='string'||!/^\d{7}$/.test(r.issueNumber)))throw new Error('文件中有不完整的原单，请核对原文、地区和7位期号')
 return v
}
export function editorFor(v,context){const year=v.referenceYear||Number(v.issueNumber?.slice(0,4))||context.referenceYear;return {category:v.category||'',note:v.reviewNote||'',expectedNote:v.expectedNote||'',decision:v.auditState||'PENDING',referenceYear:year,yearZodiac:v.yearZodiac||(year===context.referenceYear?context.yearZodiac:''),expected:v.expected?JSON.parse(JSON.stringify(v.expected)):null}}
export function auditPayload(editor,detail,run,confirmed){
 const e=JSON.parse(JSON.stringify(editor)),sameExpected=JSON.stringify(e.expected)===JSON.stringify(detail.expected||null)&&e.referenceYear===detail.referenceYear&&e.yearZodiac===detail.yearZodiac
 if(!['PENDING','CORRECT','INCORRECT','UNCERTAIN'].includes(e.decision))throw new Error('审核状态无效')
 if(e.decision!=='PENDING'&&!e.note.trim())throw new Error('请填写审核意见')
 if(e.expected){validateExpected(e.expected);if(!validContext(e.referenceYear,e.yearZodiac))throw new Error('请核对年份和生肖');if(!sameExpected&&!confirmed)throw new Error('请逐项核对预期明细并勾选确认')}
 if(e.decision==='CORRECT'&&(!run?.parseResult||String(run.caseId)!==String(detail.id)))throw new Error('请先取得当前案例的解析结果')
 return {revision:detail.revision,decision:e.decision,category:e.category,note:e.note,expectedNote:e.expectedNote,context:validContext(e.referenceYear,e.yearZodiac)?{referenceYear:e.referenceYear,yearZodiac:e.yearZodiac}:null,expected:e.expected,runId:run?.id||null}
}
