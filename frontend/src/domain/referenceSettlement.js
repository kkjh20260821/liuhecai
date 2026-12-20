const moneyFields=['stake','payout','rebate','playerNet','operatorNet','allocatedShare','retained']
const hash=value=>typeof value==='string'&&/^[a-f0-9]{64}$/.test(value)
const integer=value=>Number.isSafeInteger(value)&&value>=0
const fail=()=>{throw new Error('结算试算回执无效，请重新读取核对')}
export function manualSeven(values){
  if(!Array.isArray(values)||values.length!==7||values.some(v=>!/^\d{1,2}$/.test(String(v))||Number(v)<1||Number(v)>49))throw new Error('请填写六个正码和一个特码，号码须为1至49')
  const numbers=values.map(Number)
  if(new Set(numbers).size!==7)throw new Error('七个开奖号码不能重复')
  return numbers
}
function moneyCents(value){
  if(typeof value!=='string'||! /^-?\d+\.\d{2}$/.test(value))fail()
  const sign=value.startsWith('-')?-1n:1n,parts=value.replace(/^-/, '').split('.')
  return sign*(BigInt(parts[0])*100n+BigInt(parts[1]))
}
export function settlementContext(value,id){
  if(!value||value.orderId!==id||!integer(value.orderRevision)||!['MACAU','HONGKONG'].includes(value.lotteryCode)||!/^20\d{5}$/.test(value.issueNumber)||typeof value.modelVersion!=='string'||!value.modelVersion||!hash(value.configSnapshotHash)||!value.terms||!Array.isArray(value.itemIds)||!value.itemIds.length||value.itemIds.length>5000||value.itemIds.some(x=>typeof x!=='string'||!x)||new Set(value.itemIds).size!==value.itemIds.length)fail()
  if(moneyCents(value.totalAmount)<=0n)fail()
  if(value.savedDraw!==null){manualSeven(value.savedDraw?.numbers);if(!hash(value.drawCheck))fail()}
  else if(value.drawCheck!==null)fail()
  return value
}
export function settlementPreview(value,context,request){
  if(!value||value.orderId!==context.orderId||value.orderRevision!==context.orderRevision||value.modelVersion!==context.modelVersion||value.configSnapshotHash!==context.configSnapshotHash||value.lotteryCode!==context.lotteryCode||value.issueNumber!==context.issueNumber||value.mode!=='REFERENCE_CALCULATION'||value.sourceSettlementProven!==false||!hash(value.resultCheck))fail()
  if(value.policy?.oddsMode!==request.oddsMode||value.policy?.version!==context.modelVersion||value.policy?.rebateBasis!=='ALL_STAKES'||value.policy?.shareBasis!=='OPERATOR_NET')fail()
  const expected=request.drawMode==='MANUAL'?manualSeven(request.numbers):manualSeven(context.savedDraw?.numbers)
  if(JSON.stringify([...value.draw?.numbers||[],value.draw?.special])!==JSON.stringify(expected)||value.drawSource?.kind!==(request.drawMode==='MANUAL'?'MANUAL':'CATALOG'))fail()
  if(!integer(value.betCount)||!integer(value.winCount)||value.winCount>value.betCount||!Array.isArray(value.items)||value.items.length!==value.betCount||value.items.length!==context.itemIds.length)fail()
  const totals=Object.fromEntries(moneyFields.map(key=>[key,0n]));let wins=0
  for(let i=0;i<value.items.length;i++){
    const row=value.items[i]
    if(row.itemId!==context.itemIds[i]||!['WIN','LOSE'].includes(row.outcome)||!['A','B'].includes(row.variantCode)||typeof row.label!=='string')fail()
    const cents={}
    for(const key of moneyFields){const amount=row[key+'Cents'];if(typeof amount!=='string'||! /^-?\d+$/.test(amount))fail();cents[key]=BigInt(amount);totals[key]+=cents[key]}
    if(cents.stake<=0n||cents.payout<0n||cents.rebate<0n||cents.playerNet!==cents.payout+cents.rebate-cents.stake||cents.playerNet+cents.operatorNet!==0n||cents.allocatedShare+cents.retained!==cents.operatorNet||row.outcome==='LOSE'&&cents.payout!==0n)fail()
    if(row.outcome==='WIN')wins++
  }
  if(wins!==value.winCount)fail()
  for(const key of moneyFields){if(typeof value.totals?.[key+'Cents']!=='string'||! /^-?\d+$/.test(value.totals[key+'Cents'])||BigInt(value.totals[key+'Cents'])!==totals[key]||moneyCents(value.money?.[key])!==totals[key])fail()}
  if(totals.stake!==moneyCents(context.totalAmount))fail()
  return value
}
export function centsLabel(value){
  const n=BigInt(value),absolute=n<0n?-n:n
  return `${n<0n?'-':''}${absolute/100n}.${String(absolute%100n).padStart(2,'0')}`
}
