const money = /^-?\d{1,17}(?:\.\d{1,2})?$/
export function settlementCents(value) {
  if (!['string','number'].includes(typeof value) || !money.test(String(value))) throw Error('结算金额格式无效')
  const text=String(value),negative=text.startsWith('-'),[whole,fraction='']=text.replace(/^-/,'').split('.')
  const cents=BigInt(whole)*100n+BigInt(fraction.padEnd(2,'0'))
  if(cents>9223372036854775807n)throw Error('结算金额超出范围')
  return negative?-cents:cents
}
export function formatSidebarSettlement(state) {
  if(state?.status==='ready') {
    const cents=settlementCents(state.value),abs=cents<0n?-cents:cents
    return `结 ${cents>0n?'+':cents<0n?'-':''}${abs/100n}.${String(abs%100n).padStart(2,'0')}${state.stale?' · 未更新':''}`
  }
  return state?.status==='pending'?'结 待结算':state?.status==='error'?'结 暂不可用':'结 加载中…'
}
export function sidebarSettlementTone(state) {
  if(state?.status!=='ready')return 'unavailable'
  const cents=settlementCents(state.value);return cents>0n?'positive':cents<0n?'negative':'zero'
}
const stale = value => value?.status==='ready'?{...value,stale:true}:{status:'error'}
function rowsFor(payload,scope,previous) {
  if(!Array.isArray(payload))throw Error('结算响应格式无效')
  const byId=new Map()
  for(const row of payload){
    if(!row||typeof row.salespersonId!=='string'||!row.salespersonId||byId.has(row.salespersonId)||row.lotteryCode!==scope.lottery||row.issueNumber!==scope.issue)throw Error('结算响应范围或标识无效')
    byId.set(row.salespersonId,row)
  }
  const out={}
  for(const id of scope.ids){const row=byId.get(id)
    if(row?.settlement===null&&row.status==='PENDING')out[id]={status:'pending',limited:row.scope?.viewLimited===true}
    else if(row?.settlement!==null&&row?.settlement!==undefined){try{settlementCents(row.settlement);out[id]={status:'ready',value:String(row.settlement),stale:false,limited:row.scope?.viewLimited===true}}catch{out[id]=stale(previous[id])}}
    else out[id]=stale(previous[id])
  }return out
}
/** Eight scoped snapshots, cancellation guards and bounded retries follow the published sidebar. */
export function createSalesSettlementReader(fetchRows,publish,{set=setTimeout,clear=clearTimeout,timeoutMs=10000}={}) {
  const cache=new Map();let scope,key='',account='',flight=null,retryTimer,attempt=0,denied=false,stopped=false
  const cancelTimer=()=>{if(retryTimer!==undefined)clear(retryTimer);retryTimer=undefined}
  function cancel(){cancelTimer();if(flight){clear(flight.timeout);flight.controller.abort();flight=null}}
  function select(next){
    if(stopped)return
    const nextKey=next?JSON.stringify(next):'';if(nextKey===key)return
    cancel();scope=next;key=nextKey;attempt=0;denied=false
    if(!next){cache.clear();account='';publish({});return}
    if(account!==next.account){cache.clear();account=next.account}
    if(!cache.has(key)){if(cache.size>=8)cache.delete(cache.keys().next().value);cache.set(key,{dirty:true,values:Object.fromEntries(next.ids.map(id=>[id,{status:'loading'}]))})}
    else {const entry=cache.get(key);entry.dirty=true;entry.values=Object.fromEntries(Object.entries(entry.values).map(([id,v])=>[id,v.status==='ready'?{...v,stale:true}:v]))}
    publish(cache.get(key).values)
  }
  function invalidate(){cache.forEach(entry=>entry.dirty=true)}
  function schedule(){if(retryTimer!==undefined||attempt>=5||stopped||denied)return;retryTimer=set(()=>{retryTimer=undefined;invalidate();refresh()},Math.min(1000*2**attempt++,16000))}
  async function refresh(){
    const entry=cache.get(key);if(stopped||denied||!scope||!entry?.dirty||flight)return
    cancelTimer();entry.dirty=false;const activeScope=scope,activeKey=key,controller=new AbortController();const token={controller,timeout:undefined};flight=token
    token.timeout=set(()=>{controller.abort();if(flight!==token)return;flight=null;entry.values=Object.fromEntries(activeScope.ids.map(id=>[id,stale(entry.values[id])]));publish(entry.values);schedule()},timeoutMs)
    try{const payload=await fetchRows(activeScope,controller.signal);if(flight!==token||key!==activeKey||stopped)return
      entry.values=rowsFor(payload,activeScope,entry.values);publish(entry.values)
      if(Object.values(entry.values).some(v=>v.status==='error'||v.stale))schedule();else attempt=0
    }catch(error){if(flight!==token||key!==activeKey||stopped)return;denied=[401,403].includes(error.status);entry.values=Object.fromEntries(activeScope.ids.map(id=>[id,stale(entry.values[id])]));publish(entry.values);schedule()}
    finally{clear(token.timeout);if(flight===token){flight=null;if(entry.dirty)refresh()}}
  }
  function markStale(){const entry=cache.get(key);if(entry){entry.values=Object.fromEntries(Object.entries(entry.values).map(([id,v])=>[id,stale(v)]));publish(entry.values)}}
  function suspend(){cancel();invalidate()}
  function deny(){suspend();denied=true;markStale()}
  function stop(){cancel();stopped=true;cache.clear();publish({})}
  return {select,invalidate,refresh,suspend,markStale,deny,stop}
}
