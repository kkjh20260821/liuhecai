// Display formulas from retained QuickParseTracePage b/x/S/E/D/O functions.
// These explain the returned DTO; authoritative amounts remain on the server.
export const traceMoney=value=>Number(value||0).toLocaleString('zh-CN',{minimumFractionDigits:0,maximumFractionDigits:2})
const tracePlayNames={TE_MA:'特码',PING_MA:'平码',PING_TE:'平特一肖',PING_MA_XIAO:'平码生肖',PING_TE_WEI:'平特尾',ER_ZHONG_ER:'二中二',SAN_ZHONG_SAN:'三中三',SAN_ZHONG_ER:'三中二',TE_CHUAN:'特串',TE_CHUAN_PAIR:'特串',ER_ZHONG_TE:'二中特'}
const digits={2:'二',3:'三',4:'四',5:'五',6:'六',7:'七',8:'八',9:'九',10:'十',11:'十一',12:'十二',13:'十三',14:'十四',15:'十五'}
for(const [value,label]of Object.entries(digits)){
 if(Number(value)>=4)tracePlayNames[`BU_ZHONG_${value}`]=`${label}不中`
 if(Number(value)<=5){const code={2:'ER',3:'SAN',4:'SI',5:'WU'}[value];tracePlayNames[`${code}_XIAO_LIAN`]=`${label}肖连`;tracePlayNames[`${code}_WEI_LIAN`]=`${label}连尾`}
}
export const tracePlayLabel=value=>tracePlayNames[value]??value
export function traceRuleVersion(result){
 const value=result.ruleSetVersion||''
 if(!value.startsWith('literal-mapped-runtime-'))return value
 const generation=result.parserIdentity?.generation
 return Number.isInteger(generation)&&generation>=0?`${result.defaultLotteryCode}-v${generation}`:'当前发布规则'
}
export function traceSelector(selector){
 if(selector.bankers!==undefined||selector.drags!==undefined)return `胆：${traceSelectors(selector.bankers??[])}；拖：${traceSelectors(selector.drags??[])}`
 if(selector.left!==undefined||selector.right!==undefined)return `(${traceSelectors(selector.left??[])}) ∩ (${traceSelectors(selector.right??[])})`
 if(selector.members!==undefined)return `[${traceSelectors(selector.members)}]`
 if(selector.number!==undefined)return String(selector.number).padStart(2,'0')
 if(selector.zodiac)return `${selector.zodiac}肖`
 if(selector.wave)return selector.wave
 if(selector.tail!==undefined)return `${selector.tail}尾`
 if(selector.numberSet)return selector.numberSet
 if(selector.property)return {ODD:'单号',EVEN:'双号',DIGIT_SUM_ODD:'合数单',DIGIT_SUM_EVEN:'合数双'}[selector.property]??selector.property
 const source=selector.source
 return source?.text||source?.sourceText?.slice(source.start,source.end)||'未识别选择内容'
}
export const traceSelectors=selectors=>selectors.map(traceSelector).join('、')||'尚未确定'
const zodiacCount=selectors=>selectors.reduce((total,s)=>total+(s.zodiac?1:s.left?zodiacCount(s.left):0),0)
export function traceFormula(clause){
 const total=`¥${traceMoney(clause.totalAmount)}`
 if(clause.amountScope==='PACKAGE_TOTAL')return {formula:`本段共包 ${total}`,explanation:'所选内容共用一个包额'}
 let count,unit,explanation
 switch(clause.amountScope){
  case 'EACH_ZODIAC':count=zodiacCount(clause.selectors);unit='个生肖';explanation=`${count} 个生肖分别包额`;break
  case 'EACH_TAIL':count=clause.selectors.filter(s=>s.tail!==undefined).length;unit='个尾数';explanation=`${count} 个尾数分别计价`;break
  case 'EACH_NUMBER':count=clause.betCount;unit='个号码';explanation=`${count} 个号码逐个计价`;break
  case 'EACH_COMBINATION':count=clause.betCount;unit='注';explanation=`${count} 注分别计价`;break
  default:return {formula:`本段小计 ${total}`,explanation:'按解析结果核对金额'}
 }
 return {formula:count>0&&Math.abs(count*clause.unitAmount-clause.totalAmount)<.005?`${count} ${unit} × ¥${traceMoney(clause.unitAmount)} = ${total}`:`原文单价 ¥${traceMoney(clause.unitAmount)} · 本段小计 ${total}`,explanation}
}
export function traceDeclaredTotal(clauses,clause){
 if(!clause.declaredTotal)return null
 const blocks=new Set(clauses.filter(c=>c.declaredTotal).map(c=>c.blockOrder)),last=Math.max(...clauses.map(c=>c.blockOrder)),whole=blocks.size===1&&blocks.has(last)
 const calculated=(whole?clauses:clauses.filter(c=>c.blockOrder===clause.blockOrder)).reduce((total,c)=>total+c.totalAmount,0),declared=clause.declaredTotal.amount
 return {label:whole?'正文合计':'本组正文合计',calculated,declared,difference:Math.round((declared-calculated)*100)/100,matched:clause.declaredTotalMatched}
}
export const traceStatus=value=>({CONFIRMED:'解析确认',AMBIGUOUS:'存在歧义',UNSUPPORTED:'无法识别'})[value]||value
export const traceStatusClass=value=>value==='CONFIRMED'?'is-ready':value==='AMBIGUOUS'?'is-warning':'is-error'
export const traceScope=value=>({EACH_NUMBER:'每个号码',EACH_TAIL:'每个尾数',EACH_ZODIAC:'每个生肖包额',EACH_COMBINATION:'每组组合',PACKAGE_TOTAL:'选择池包额',EACH_NUMBER_SET:'每个属性组'})[value]||value
export const traceSource=span=>span.text||span.sourceText?.slice(span.start,span.end)||''
export function traceWarning(type,span,tokens=[]){
 if(type==='UNKNOWN_CONTENT'&&span)return tokens.some(t=>t.type==='UNKNOWN'&&t.sourceSpan.start<span.end&&span.start<t.sourceSpan.end)?'存在未识别文字':'选择内容、金额或玩法关系未确定'
 return {CONTEXTUAL_DISAMBIGUATION:'依据上下文识别',EXPLICIT_REJECTION:'原文命中拒绝规则',DUPLICATE_NUMBER:'重复号码（保留）',COMPOUND_POOL_DUPLICATE_REMOVED:'复式池重复项（已去重）',DUPLICATE_SOURCE_BLOCK:'重复内容',TEMPORARY_BUSINESS_RULE:'暂定规则',REGION_CONFLICT:'地区冲突',OUT_OF_RANGE:'号码越界',UNKNOWN_CONTENT:'存在未识别内容',CANCELLATION_INTENT:'检测到撤销意图',UNSUPPORTED_SELECTOR:'不支持的投注内容',UNSUPPORTED_PLAY:'不支持的玩法',DECLARED_TOTAL_MISMATCH:'声明总额不一致'}[type]||type
}
export const traceNormalization=value=>({LANGUAGE_INTERPRETATION:'语句解释',UNICODE_KEYCAP:'数字表情兼容',USER_CONFIRMED_ANNOTATION:'本单已确认附言',OCR_DIGIT:'数字/OCR兼容',UNICODE_WIDTH:'全角/半角兼容',UNICODE_PUNCTUATION:'中英文标点兼容',UNICODE_SPACE:'空格兼容',LINE_BREAK:'换行兼容',CONFIRMED_VARIANT:'已确认同义字',FINANCIAL_NUMERAL:'大写金额数字兼容',CONTEXTUAL_NOISE:'上下文噪音（待确认）',REVIEW_WORD:'争议提示词（已去词，整单待复核）'})[value]||value
export function traceSummary(result){
 const parsed=result.parseResult
 const count=result.executable?parsed.betCount:parsed.recognizedBetCount
 const amount=result.executable?result.executableTotal:parsed.status==='AMBIGUOUS'?parsed.totalAmount:parsed.recognizedAmount
 const label=result.executable?'解析总额':parsed.status==='AMBIGUOUS'?'待复核金额':'已识别金额'
 if(result.executable)return {count,amount,label,message:`${parsed.clauses.length} 段全部确认，${parsed.betCount} 注，合计 ${traceMoney(amount)} 元。`}
 const messages=[]
 if(parsed.recognizedBetCount>0)messages.push(`已识别 ${parsed.recognizedBetCount} 注、${traceMoney(parsed.recognizedAmount)} 元，等待人工确认`)
 if(parsed.status!=='CONFIRMED')messages.push(traceStatus(parsed.status))
 if(parsed.unrecognizedCount)messages.push(`${parsed.unrecognizedCount} 处未识别`)
 if(parsed.unresolvedBlocks?.length)messages.push(`待复核金额 ${traceMoney(parsed.totalAmount)} 元`)
 else if(!parsed.clauses.length)messages.push('没有识别到投注')
 if(result.executionErrors?.length)messages.push(...result.executionErrors)
 else if(!result.canonicalCommands.length)messages.push('没有生成可执行结果')
 return {count,amount,label,message:messages.join('；')||'安全校验未通过'}
}
