import {computed,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {identity} from './account'
import {market} from './market'
import {salesDirectory} from './salespeople'
import {createSalesSettlementReader,formatSidebarSettlement,sidebarSettlementTone} from '../domain/salesSettlements'
import {connectFeedbackStream} from '../domain/feedbackStream'

export function useSalesSettlements() {
  const values=ref({}),disconnected=ref(false)
  let active=false,stopStream,streamOwner='',refreshTimer
  const reader=createSalesSettlementReader((scope,signal)=>api.get(`/api/bets/settlements?${new URLSearchParams({lotteryCode:scope.lottery,issueNumber:scope.issue})}`,{signal}),next=>values.value=next)
  const scope=computed(()=>{
    const owner=String(identity.account?.id||''),issue=market.issue?.current
    return owner&&salesDirectory.owner===owner&&salesDirectory.loaded&&/^20\d{5}$/.test(issue||'')&&market.issue?.lotteryCode===market.lotteryCode?
      {account:owner,lottery:market.lotteryCode,issue,ids:salesDirectory.items.map(p=>p.id)}:null
  })
  function queue(){clearTimeout(refreshTimer);if(active&&!document.hidden&&!market.error)refreshTimer=setTimeout(()=>reader.refresh(),100)}
  function refresh(){reader.invalidate();queue()}
  function synchronize(){
    if(!active)return;reader.select(scope.value)
    const owner=scope.value?.account||''
    if(streamOwner!==owner){stopStream?.();stopStream=null;streamOwner=owner;disconnected.value=false
      if(owner)stopStream=connectFeedbackStream('/api/bets/updates',{changeEvent:'settlement-changed',onChange:refresh,onState:state=>disconnected.value=state!=='connected',onAuthError:()=>{reader.deny();disconnected.value=true}})
    }
    if(document.hidden||market.error){reader.suspend();reader.markStale()}else queue()
  }
  const stopWatch=watch([scope,()=>market.error,()=>market.loading],synchronize,{flush:'sync'})
  function visibility(){if(document.hidden){clearTimeout(refreshTimer);reader.suspend();reader.markStale()}else refresh()}
  function title(person){
    const state=values.value[person.id],base=`${market.lotteryCode==='MACAU'?'澳门':'香港'} · ${market.issue?.current||'—'} 期${state?.limited?' · 套餐可查看范围':''}`
    if(state?.status==='pending')return `${base} · 原单尚未全部结算`
    if(state?.status==='ready')return `${base} · ${state.stale?'上次结果，当前数据尚未核实':'已保存结算结果'}${disconnected.value?' · 通知连接中':''}`
    return `${base} · ${state?.status==='error'?'结算暂不可用，恢复连接或数据变化后重试':'正在读取结算'}`
  }
  onMounted(()=>{active=true;synchronize();document.addEventListener('visibilitychange',visibility);window.addEventListener('online',refresh);window.addEventListener('focus',refresh);window.addEventListener('dfh:refresh',refresh)})
  onBeforeUnmount(()=>{active=false;stopWatch();clearTimeout(refreshTimer);stopStream?.();reader.stop();document.removeEventListener('visibilitychange',visibility);window.removeEventListener('online',refresh);window.removeEventListener('focus',refresh);window.removeEventListener('dfh:refresh',refresh)})
  return {label:person=>formatSidebarSettlement(values.value[person.id]),tone:person=>sidebarSettlementTone(values.value[person.id]),title,refresh}
}
