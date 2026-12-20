export const parserMenus = [
  ['lottery','彩种与年份','彩','年度基线与生肖'],['zodiac','生肖号码表','肖','01—49 映射'],['waves','波色号码表','波','红蓝绿集合'],
  ['properties','快捷条件号码表','选','五行、头尾与属性'],['rules','玩法与别名','玩','玩法词典与优先级'],['scopes','金额作用域','额','逐号、逐肖、逐组'],
  ['regions','地区与共享标题','区','澳门、香港及标题'],['separators','分隔符和噪声词','隔','普通与强边界'],['special','特殊业务规则','特','受控条件分支'],
  ['tryout','规则试算区','算','新旧版本差异'],['gold','金标测试案例','测','发布前自动回归'],['publish','版本发布','版','历史与回滚'],['audit','操作日志','志','规则变更审计']
]
export const ruleGroups = {
  rules: ['PLAY_ALIAS','PLAY_FAMILY_ALIAS','CONDITIONAL_PLAY_ALIAS','CONDITIONAL_PLAY_FAMILY_ALIAS','ZODIAC_ALIAS','DIGIT_ALIAS','PLAY_SCOPED_ZODIAC_ALIAS'],
  scopes: ['AMOUNT_SCOPE','GENERIC_AMOUNT_SCOPE','POSTFIX_REDUNDANT_SCOPE','CONTEXTUAL_TOKEN_ROLE','AMOUNT_UNIT','AMOUNT_BINDER','AMOUNT_VALUE_ALIAS','NUMBER_SUFFIX'],
  regions: ['REGION_ALIAS','REGION_TITLE'],
  separators: ['SEPARATOR','GROUP_CLOSE_ALIAS','GROUP_BOUNDARY','NOISE_WORD','REVIEW_WORD','REJECT_WORD','TOTAL_MARKER','CANCEL_MARKER','CONTEXTUAL_SUM_MARKER','CONTEXTUAL_SUM_UNIT','CONJUNCTION_MARKER','DECLARED_COUNT_MARKER','DECLARED_COUNT_SUFFIX'],
  special: ['SPECIAL_BUSINESS','PACKAGE_MARKER','POOL_MARKER','PLAY_SIZE_PREFIX','INTERSECTION_MARKER','WAVE_ALIAS','NUMBER_PROPERTY_ALIAS','BANKER_MARKER','DRAG_MARKER','CONTEXT_RESET_MARKER','CONTEXT_POLICY']
}
export const ruleCategories = 'PLAY_ALIAS.PLAY_FAMILY_ALIAS.CONDITIONAL_PLAY_ALIAS.CONDITIONAL_PLAY_FAMILY_ALIAS.ZODIAC_ALIAS.DIGIT_ALIAS.PLAY_SCOPED_ZODIAC_ALIAS.AMOUNT_SCOPE.GENERIC_AMOUNT_SCOPE.POSTFIX_REDUNDANT_SCOPE.CONTEXTUAL_TOKEN_ROLE.AMOUNT_UNIT.AMOUNT_BINDER.AMOUNT_VALUE_ALIAS.NUMBER_SUFFIX.REGION_ALIAS.REGION_TITLE.WAVE_ALIAS.SEPARATOR.GROUP_CLOSE_ALIAS.GROUP_BOUNDARY.PACKAGE_MARKER.POOL_MARKER.PLAY_SIZE_PREFIX.INTERSECTION_MARKER.NUMBER_PROPERTY_ALIAS.BANKER_MARKER.DRAG_MARKER.CONTEXT_RESET_MARKER.CONTEXT_POLICY.NOISE_WORD.REVIEW_WORD.REJECT_WORD.TOTAL_MARKER.CANCEL_MARKER.CONTEXTUAL_SUM_MARKER.CONTEXTUAL_SUM_UNIT.CONJUNCTION_MARKER.DECLARED_COUNT_MARKER.DECLARED_COUNT_SUFFIX.SPECIAL_BUSINESS'.split('.')
export const mappingCategories = ['五行','大小单双','波色组合','合数','头数','尾数','生肖分组','围码']
export const amountScopes = ['EACH_NUMBER','EACH_TAIL','EACH_ZODIAC','EACH_COMBINATION','PACKAGE_TOTAL']
export const statusLabels = {CONFIRMED:'解析确认',AMBIGUOUS:'存在歧义',UNSUPPORTED:'不支持',BLOCKED:'规则尚不可执行'}
export const scopeLabels = {EACH_NUMBER:'每个号码',EACH_TAIL:'每个尾数',EACH_ZODIAC:'每个生肖',EACH_COMBINATION:'每组组合',PACKAGE_TOTAL:'选择池包额'}
export const money = value => value == null || !Number.isFinite(Number(value)) ? '—' : Number(value).toFixed(2)
export const parserTime = value => value && Number.isFinite(Date.parse(value)) ? new Date(value).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false}) : '—'
export const diagnosticText = item => typeof item === 'string' ? item : [item?.ruleName || item?.category || item?.code,item?.message || item?.reason].filter(Boolean).join('：') || JSON.stringify(item)
export function aliasesToText(values) { return values.map(v=>v!==','&&v!=='，'&&/[,，"]/.test(v)?JSON.stringify(v):v).join('\n') }
export function parseAliases(text) {
  return text.replace(/\r\n?/g,'\n').split('\n').flatMap(line=>{
    const value=line.trim();if(!value)return [];if(value===','||value==='，')return [value]
    if(value.startsWith('"')) {try {const parsed=JSON.parse(value);if(typeof parsed==='string')return parsed?[parsed]:[]} catch {throw new Error('带引号的别名必须是完整 JSON 字符串，请检查该行')}}
    return value.split(/[,，]/).map(v=>v.trim()).filter(Boolean)
  })
}
export function parseNumbers(text) {
  const tokens=String(text).trim().split(/[,，、\s]+/).filter(Boolean)
  if(!tokens.length||tokens.some(v=>!/^\d{1,2}$/.test(v)||+v<1||+v>49))throw new Error('号码须为 01–49 的整数，使用逗号、顿号或空白分隔')
  const values=tokens.map(Number);if(new Set(values).size!==values.length)throw new Error('号码不能重复');return values
}
const record=v=>v&&typeof v==='object'&&!Array.isArray(v)
const integer=(v,min=0)=>Number.isSafeInteger(v)&&v>=min
export function normalizeParserOverview(v) {
  if(!record(v)||!integer(v.revision)||!integer(v.generation)||!record(v.draft)||!record(v.published)||!integer(v.draft.versionNo,1)||!integer(v.published.versionNo,1)||!Array.isArray(v.rules)||!Array.isArray(v.history)||!Array.isArray(v.diagnostics)||!Array.isArray(v.playFamilyTargets)||!Array.isArray(v.contextualTokenTargets))throw new Error('规则配置响应不完整，请重新读取')
  const ids=new Set();for(const row of v.rules){if(!record(row)||row.id==null||ids.has(String(row.id))||!ruleCategories.includes(row.category)||typeof row.name!=='string'||!Array.isArray(row.aliases)||!row.aliases.every(x=>typeof x==='string')||typeof row.enabled!=='boolean'||typeof row.conditionJson!=='string')throw new Error('规则字段响应不完整，请重新读取');ids.add(String(row.id))}
  for(const targets of [v.playFamilyTargets,v.contextualTokenTargets])if(targets.some(x=>!record(x)||typeof x.value!=='string'||typeof x.label!=='string'))throw new Error('规则目标响应不完整')
  return v
}
export function normalizeMappings(v) {
  if(!record(v)||!Array.isArray(v.zodiacMappings)||!Array.isArray(v.waveMappings)||!Array.isArray(v.numberSetMappings)||typeof v.zodiacSnapshotInSync!=='boolean'||typeof v.waveSnapshotInSync!=='boolean')throw new Error('号码映射响应不完整，请重新读取')
  for(const row of [...v.zodiacMappings,...v.waveMappings,...v.numberSetMappings])if(!record(row)||!Array.isArray(row.numbers)||row.numbers.some(n=>!integer(n,1)||n>49)||new Set(row.numbers).size!==row.numbers.length)throw new Error('号码映射包含无效号码')
  return v
}
export function normalizeCases(v) {
  if(!Array.isArray(v)||v.some(r=>!record(r)||r.id==null||typeof r.caseKey!=='string'||typeof r.sourceText!=='string'||!['CONFIRMED','AMBIGUOUS','UNSUPPORTED'].includes(r.expectedStatus)||typeof r.enabled!=='boolean'))throw new Error('金标案例响应不完整，请重新读取')
  return v
}
export function normalizeTryout(value) {
  if(!record(value))throw new Error('试算响应不完整')
  const v=structuredClone(value),table=v.sourceTextTable
  const hydrate=x=>{if(!x||typeof x!=='object')return;if(typeof x.sourceText==='number'){if(!table||typeof table[x.sourceText]!=='string')throw new Error('解析结果原文索引无效');x.sourceText=table[x.sourceText]}Object.values(x).forEach(hydrate)}
  for(const key of ['oldVersion','newVersion']){
    if(!record(v[key])||typeof v[key].status!=='string')throw new Error('试算版本结果不完整')
    hydrate(v[key]);if(typeof v[key].sourceText!=='string')throw new Error('试算原文缺失')
  }
  return v
}
export function spanText(span,source='') { if(!span)return '';if(typeof span.text==='string')return span.text;const text=typeof span.sourceText==='string'?span.sourceText:source;return integer(span.start)&&integer(span.end)&&span.start<=span.end&&span.end<=text.length?text.slice(span.start,span.end):'来源范围无效' }
export function traceEvidenceRows(result,kind) {
  const rows=kind==='normalization'?result?.normalizationEdits:result?.tokens
  return (Array.isArray(rows)?rows:[]).map(row=>{
    const span=row?.sourceSpan,source=typeof span?.sourceText==='string'?span.sourceText:result?.sourceText||''
    const valid=integer(span?.start)&&integer(span?.end)&&span.start<=span.end&&span.end<=source.length
    return {type:typeof row?.type==='string'?row.type:'UNKNOWN',original:kind==='normalization'&&typeof row?.originalText==='string'?row.originalText:spanText(span,source),normalized:typeof row?.normalizedText==='string'?row.normalizedText:'',range:valid?`[${span.start}, ${span.end})`:'来源范围无效'}
  })
}
export function ruleDraft(row,category='PLAY_ALIAS') {return {...{id:null,name:'',category,aliases:[],conditionJson:'{}',resultType:'',amountScope:'',priority:100,enabled:true,effectiveTime:'',description:''},...row,aliasesText:aliasesToText(row?.aliases||[])}}
export function ruleEffectiveTime(value) {
  const m=typeof value==='string'&&value.match(/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.(\d{1,3}))?(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/)
  if(!m)throw new Error('生效时间须为有效日历日期及含时区的 ISO 时间')
  const year=Number(m[1]),month=Number(m[2]),day=Number(m[3]),leap=year%4===0&&(year%100!==0||year%400===0)
  const days=[31,leap?29:28,31,30,31,30,31,31,30,31,30,31]
  const time=new Date(value)
  if(month<1||month>12||day<1||day>days[month-1]||!Number.isFinite(time.getTime()))throw new Error('生效时间须为有效日历日期及含时区的 ISO 时间')
  return time.toISOString()
}
export function rulePayload(row) {
  if(!row.name.trim()||row.name.trim().length>120)throw new Error('规则名称须为 1–120 个字符')
  if(!ruleCategories.includes(row.category)||!integer(Number(row.priority))||Number(row.priority)>10000)throw new Error('规则分类或优先级无效')
  let condition;try{condition=JSON.parse(row.conditionJson||'{}')}catch{throw new Error('安全条件 JSON 格式无效')}
  if(!record(condition))throw new Error('安全条件必须是 JSON 对象')
  const result={name:row.name.trim(),category:row.category,aliases:parseAliases(row.aliasesText),conditionJson:row.conditionJson||'{}',priority:Number(row.priority),enabled:row.enabled===true}
  for(const key of ['resultType','amountScope','description'])if(row[key]?.trim())result[key]=row[key].trim()
  if(row.effectiveTime!==undefined&&row.effectiveTime!==null&&row.effectiveTime!=='')result.effectiveTime=ruleEffectiveTime(row.effectiveTime)
  return result
}
export function casePayload(row) {
  if(!row.caseKey.trim()||!row.category.trim()||!row.sourceText.trim())throw new Error('请填写案例编号、分类和原文')
  if(!['CONFIRMED','AMBIGUOUS','UNSUPPORTED'].includes(row.expectedStatus))throw new Error('预期状态无效')
  const blocks=Number(row.expectedBlocks),bets=Number(row.expectedBets),total=String(row.expectedTotal)
  if(!integer(blocks)||!integer(bets)||!/^\d+(?:\.\d{1,2})?$/.test(total)||Number(total)>1e9)throw new Error('子句和注数须为非负整数，金额最多两位小数')
  return {caseKey:row.caseKey.trim(),category:row.category.trim(),sourceText:row.sourceText,expectedStatus:row.expectedStatus,expectedBlocks:row.expectedStatus==='UNSUPPORTED'?0:blocks,expectedBets:row.expectedStatus==='UNSUPPORTED'?0:bets,expectedTotal:row.expectedStatus==='UNSUPPORTED'?0:Number(total),provisional:row.provisional===true,enabled:row.enabled===true,sourceReference:row.sourceReference||''}
}
export function filterGoldCases(cases,run,query,category,status) {
  const lookup=new Map((run?.cases||[]).map(r=>[r.caseKey,r])),needle=query.toLocaleLowerCase('zh-CN')
  return cases.filter(r=>r.enabled).map(r=>({...r,result:lookup.get(r.caseKey)})).filter(r=>(category==='ALL'||r.category===category)&&(status==='ALL'||status==='PROVISIONAL'&&r.provisional||status==='PASSED'&&r.result?.passed===true||status==='FAILED'&&r.result?.passed===false)&&(!needle||[r.caseKey,r.sourceText].some(v=>v.toLocaleLowerCase('zh-CN').includes(needle))))
}
