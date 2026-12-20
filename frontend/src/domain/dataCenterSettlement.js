const fields=['stake','payout','rebate','playerNet','operatorNet','allocatedShare','retained']
const complete=s=>['SETTLED','EMPTY'].includes(s?.status)
const error=()=>{throw Error('数据中心结算回执不完整，请刷新核对')}
function cents(value){if(typeof value!=='string'||! /^-?\d{1,18}\.\d{2}$/.test(value))error();const parts=value.replace(/^-/, '').split('.');return (value.startsWith('-')?-1n:1n)*(BigInt(parts[0])*100n+BigInt(parts[1]))}
export function persistedMoney(value){if(value==null)return '—';cents(value);return value}
export function dataCenterSettlement(value){
 if(!value||!['PENDING','INCOMPLETE','SETTLED','EMPTY'].includes(value.status)||value.basis!=='LOCAL_PERSISTED_REFERENCE_RECEIPTS'||value.sourceFormulaProven!==false||!['rowCount','settledRowCount','pendingRowCount','invalidRowCount'].every(f=>Number.isSafeInteger(value[f])&&value[f]>=0)||!value.money)error()
 if(complete(value)){
  if(value.pendingRowCount||value.invalidRowCount||value.settledRowCount!==value.rowCount||value.status==='EMPTY'&&value.rowCount!==0||value.status==='SETTLED'&&value.rowCount===0)error()
  const m=Object.fromEntries(fields.map(f=>[f,cents(value.money[f])]))
  if(m.stake<0n||m.payout<0n||m.rebate<0n||m.rebate>m.stake||m.playerNet!==m.payout+m.rebate-m.stake||m.operatorNet!==-m.playerNet||m.allocatedShare+m.retained!==m.operatorNet||value.status==='EMPTY'&&Object.values(m).some(v=>v!==0n))error()
 }else if(fields.some(f=>value.money[f]!==null))error()
 return value
}
export function validateDataCenterSettlement(snapshot){
 if(snapshot?.settlement===undefined)return snapshot
 const total=dataCenterSettlement(snapshot.settlement);if(!Array.isArray(snapshot.groups)||!Array.isArray(snapshot.rows))error()
 for(const group of snapshot.groups)dataCenterSettlement(group.settlement)
 for(const row of snapshot.rows){dataCenterSettlement(row.settlement);if(row.settlement.status==='SETTLED'&&row.profitLoss!==row.settlement.money.operatorNet||!complete(row.settlement)&&row.profitLoss!==null)error()}
 if(complete(total))for(const f of fields){let n=0n;for(const group of snapshot.groups){if(!complete(group.settlement))error();n+=cents(group.settlement.money[f])}if(n!==cents(total.money[f]))error()}
 return snapshot
}
