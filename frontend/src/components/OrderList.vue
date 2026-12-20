<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, defineAsyncComponent, onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import { market, lotteryName } from '../state/market'
import { collectOrderPages, orderQuery, ordersCsv, salesOrdersCsv } from '../domain/orderRead'
import { prepareSalesReport, renderSalesImage, renderStatisticsImages, downloadFile } from '../domain/orderImages'
import QuickTraceDialog from './QuickTraceDialog.vue'
import OrderActionDialog from './OrderActionDialog.vue'
import OrderInsertDialog from './OrderInsertDialog.vue'
import OrderItemsDialog from './OrderItemsDialog.vue'
import { identity } from '../state/account'
import { readSalesPreference, writeSalesPreference } from '../domain/salesPreferences'
import { orderStatus, orderValue, rowMoney, summaryMoney, orderTime, salesRaw } from '../domain/orderDisplay'
import { workbenchOrders } from '../domain/workbenchOrders'
import { collectPriorityRefresh, visibleWorkbenchPage } from '../domain/workbenchRefresh'
import { createWorkbenchScheduler, createWorkbenchCheckpoint } from '../domain/workbenchScheduler'
import { subscribeBusinessRefresh, publishBusinessRefresh } from '../domain/businessRefresh'
import { visibleMoneyPatch } from '../domain/visibleMoney'
import { useWorkbenchViewport } from '../state/useWorkbenchViewport'
import SalesReportDialog from './SalesReportDialog.vue'
import OrderTextDialog from './OrderTextDialog.vue'
import '../order-table.css'
const QuickImageCaseDialog=defineAsyncComponent(()=>import('./QuickImageCaseDialog.vue'))

const props=defineProps({salespersonId:{type:String,default:''},scale:{type:Number,default:100},compact:Boolean,intakePaused:Boolean,scopeFilter:Boolean,people:{type:Array,default:()=>[]},viewportScrollbar:Boolean,viewportScope:{type:String,default:''}})
const rows=ref([]),query=ref(''),scope=ref(''),appliedQuery=ref(''),appliedScope=ref('')
const traceDialog=ref(null)
const textDialog=ref(null),showSalesReport=ref(false),viewRange=ref(null)
const actionDialog=ref(null),selectedIds=ref([]),onlyErrors=ref(false)
const imageDialog=ref(null),imageLoading=ref(false)
const allSelected=computed(()=>rows.value.length>0&&rows.value.every(row=>selectedIds.value.includes(row.id)))
const canInsert=computed(()=>props.compact&&identity.account?.permissions?.includes('AUTO_PROCESS'))
const loading=ref(false),error=ref(''),exporting=ref(false),exportError=ref(''),exportMessage=ref(''),total=ref(0),page=ref(0),hasMore=ref(false)
const summary=ref({amount:'0.00',rebate:null,win:null,settlement:null})
const selectedIssue=ref(''),periods=ref([]),periodLoading=ref(false),periodError=ref('')
const historical=computed(()=>props.scopeFilter&&!!selectedIssue.value)
const statisticsIssue=computed(()=>historical.value?selectedIssue.value:market.issue?.current||'')
let periodController,periodGeneration=0
async function loadPeriods(){
  if(!props.scopeFilter||!identity.account?.id)return
  const own=++periodGeneration,code=market.lotteryCode,owner=identity.account.id,controller=new AbortController()
  periodController?.abort();periodController=controller;periodLoading.value=true;periodError.value=''
  const timeout=setTimeout(()=>controller.abort(),15000)
  try{
    const data=await api.get('/api/bets/tema/periods?lotteryCode='+code,{signal:controller.signal})
    if(disposed||own!==periodGeneration||code!==market.lotteryCode||owner!==identity.account?.id)return
    periods.value=data.items
  }catch(e){if(!disposed&&own===periodGeneration)periodError.value=e.name==='AbortError'?'期号读取超时，请重试':e.message}
  finally{clearTimeout(timeout);if(own===periodGeneration)periodLoading.value=false}
}
const autoRefresh=ref(readSalesPreference(identity.account?.id,'autoRefresh')),refreshing=ref(false)
let generation=0,imageRequest=0,revision='',readController,imageController,exportController,exportIntent,refreshTimer,disposed=false,accessController,lastViewLimit
let mounted=false,stopBusinessRefresh
let pageMetadata,visibleTimer,visibleController,visibleDirty=false,visibleReadError=''
const checkpoint=createWorkbenchCheckpoint()
const scheduler=createWorkbenchScheduler(pollAccess,{set:(run,delay)=>window.setTimeout(run,delay),clear:id=>window.clearTimeout(id)})
const checkpointScope=()=>JSON.stringify([identity.account?.id,context(),page.value])
const personId=computed(()=>props.scopeFilter?appliedScope.value:props.salespersonId)
const showRebate=computed(()=>!personId.value||personId.value==='manager'||props.people.find(p=>p.id===personId.value)?.rebateEnabled!==false)
const context=()=>({lotteryCode:market.lotteryCode,issueNumber:statisticsIssue.value,...(historical.value?{periodScope:'HISTORY'}:{}),salespersonId:personId.value,keyword:appliedQuery.value,status:onlyErrors.value?'ERROR':''})
const tableViewport=ref(null)
const {scrollbar:viewportBar,visible:viewportBarVisible,contentWidth,viewportWidth,leftOffset:viewportBarOffset,target:viewportTarget,syncFromTable,syncFromScrollbar}=useWorkbenchViewport(tableViewport,{
 enabled:()=>props.compact&&props.viewportScrollbar,
 scope:()=>JSON.stringify([identity.account?.id,context(),props.viewportScope])
})
const displayAmount=summaryMoney
const rawText=row=>props.compact?salesRaw(row):(row.rawText??row.selectionText??'')
const modalOpen=()=>traceDialog.value||textDialog.value||actionDialog.value||showSalesReport.value||imageDialog.value||imageLoading.value
async function openImage(row){
  if(imageLoading.value)return
  const own=generation,request=++imageRequest,owner=identity.account?.id,controller=new AbortController();imageLoading.value=true;imageController=controller
  const timer=setTimeout(()=>controller.abort(),15000)
  try{const item=await api.get(`/api/bets/quick/image-cases/order/${encodeURIComponent(row.id)}`,{signal:controller.signal});if(!disposed&&own===generation&&request===imageRequest&&owner===identity.account?.id)imageDialog.value=item}
  catch(e){if(!disposed&&own===generation&&request===imageRequest)error.value=e.name==='AbortError'?'原图关联读取超时，请重试':e.message}
  finally{clearTimeout(timer);if(imageController===controller)imageController=undefined;if(request===imageRequest)imageLoading.value=false}
}
function cancelExport(){exportController?.abort();exportController=undefined;exporting.value=false;exportError.value='';exportMessage.value=''}
function intakeFocused(){return !!document.activeElement?.closest('.entry-area,.quick-entry,.order-search')}
function refreshAllowed(){return !disposed&&(!props.compact||autoRefresh.value)&&(props.compact||!selectedIds.value.length)&&document.visibilityState==='visible'&&!props.intakePaused&&!intakeFocused()&&!loading.value&&!refreshing.value&&!visibleController&&!exporting.value&&!modalOpen()}
function backgroundRefresh(){if(refreshAllowed())return load(false,true)}
function clearDeniedRead(message){
  generation++;readController?.abort();cancelVisibleMoney();checkpoint.reset();cancelExport();exportIntent=undefined
  imageRequest++;imageController?.abort();imageDialog.value=null;imageLoading.value=false
  traceDialog.value=null;textDialog.value=null;actionDialog.value=null;showSalesReport.value=false;selectedIds.value=[]
  rows.value=[];summary.value={amount:'0.00',rebate:null,win:null,settlement:null};total.value=0;page.value=0;hasMore.value=false
  revision='';pageMetadata=undefined;viewRange.value=null;lastViewLimit=undefined;loading.value=false;refreshing.value=false;error.value=message
}
async function pollAccess(){
  if(historical.value){await backgroundRefresh();return}
  if(disposed||document.hidden||accessController||!market.issue?.current||!identity.account?.id)return
  const scope=JSON.stringify([identity.account.id,context()]),filter=context(),controller=new AbortController(),own=generation
  const active=()=>!disposed&&!controller.signal.aborted&&own===generation&&scope===JSON.stringify([identity.account?.id,context()])
  let confirmed=false,reloaded=false,stamp=null,key=checkpointScope()
  accessController=controller;const timeout=setTimeout(()=>controller.abort(),15000)
  try{
    const params=new URLSearchParams({lotteryCode:filter.lotteryCode,issueNumber:filter.issueNumber,...(filter.salespersonId?{salespersonId:filter.salespersonId}:{})})
    const data=await api.get('/api/bets/workbench-read/orders?'+params,{signal:controller.signal})
    if(!active())return
    const limit=data?.access?.viewLimit
    if(limit!==null&&(!Number.isSafeInteger(limit)||limit<0))return
    confirmed=true
    if(props.compact&&typeof data.revision==='string'&&data.revision&&data.access&&data.rule)stamp=JSON.stringify([data.revision,data.rule,data.access])
    if(lastViewLimit!==undefined&&limit!==lastViewLimit){
      reloaded=true;selectedIds.value=[];traceDialog.value=null;textDialog.value=null;actionDialog.value=null;showSalesReport.value=false;imageDialog.value=null;imageLoading.value=false
      checkpoint.reset();cancelExport();await load()
    }
  }catch(e){
    const code=e.payload?.code??e.code
    if(active()&&(e.status===401||e.status===403||['BET_SALESPERSON_NOT_FOUND','BET_SALESPERSON_DISABLED','BET_PLAY_NOT_ALLOWED','SALESPERSON_NOT_FOUND','SALESPERSON_DISABLED','PLAY_NOT_ALLOWED'].includes(code)))clearDeniedRead(e.message)
    // Temporary failures retain the last confirmed view and never start a full read.
  }
  finally{
    clearTimeout(timeout);if(accessController===controller)accessController=undefined
    if(confirmed&&!reloaded&&active()&&(!props.compact||checkpoint.due(key,stamp))){
      const committed=await backgroundRefresh()
      if(committed&&stamp&&key===checkpointScope())checkpoint.applied(key,stamp)
    }
  }
}
async function load(append=false,quiet=false){
  cancelVisibleMoney()
  const own=++generation, filter=context()
  const refreshPages=!append?Math.max(page.value,1):1
  readController?.abort();const controller=new AbortController();readController=controller
  if(!append&&!quiet){cancelExport();rows.value=[];total.value=0;page.value=0;hasMore.value=false;revision='';viewRange.value=null;summary.value={amount:'0.00',rebate:null,win:null,settlement:null}}
  error.value=''
  if(!filter.issueNumber){loading.value=false;refreshing.value=false;return}
  loading.value=!quiet;refreshing.value=quiet
  const nextPage=append?page.value+1:1
  const timeout=setTimeout(()=>controller.abort(),15000)
  try{
    let data,loaded
    if(quiet&&props.compact){
      const collected=await collectPriorityRefresh(refreshPages,visibleWorkbenchPage(tableViewport.value,refreshPages),requested=>api.get(`/api/bets/tema?${orderQuery(filter,requested)}`,{signal:controller.signal}),controller.signal)
      data=collected.metadata;loaded=collected.pages.flatMap(workbenchOrders)
    }else{
    data=await api.get(`/api/bets/tema?${orderQuery(filter,nextPage)}`,{signal:controller.signal});loaded=props.compact?workbenchOrders(data):[...data.items]
    if(own!==generation)return
    if(!append)for(let requestedPage=2;requestedPage<=refreshPages&&data.hasMore;requestedPage++){
      const next=await api.get(`/api/bets/tema?${orderQuery(filter,requestedPage)}`,{signal:controller.signal})
      if(own!==generation)return
      if(next.viewRevision!==data.viewRevision){if(quiet)return;page.value=0;await load();return}
      loaded.push(...(props.compact?workbenchOrders(next):next.items));data=next
    }
    }
    if(own!==generation)return
    if(quiet&&((props.compact&&!autoRefresh.value)||(!props.compact&&selectedIds.value.length)||props.intakePaused||intakeFocused()||modalOpen()||exporting.value||document.visibilityState!=='visible'))return
    if(append&&data.viewRevision!==revision){await load();return}
    rows.value=append?[...rows.value,...loaded]:loaded
    selectedIds.value=selectedIds.value.filter(id=>rows.value.some(row=>row.id===id))
    total.value=data.total;summary.value=data.summary;page.value=data.page;hasMore.value=data.hasMore;revision=data.viewRevision
    lastViewLimit=data.viewLimit
    pageMetadata={total:data.total,visibleTotal:data.visibleTotal,viewLimit:data.viewLimit,viewLimited:data.viewLimited}
    viewRange.value=data.viewLimited?{limit:data.viewLimit??0,total:data.visibleTotal??data.total}:null
    return true
  }catch(e){if(own===generation&&e.name!=='AbortError'&&!(quiet&&e.code==='WORKBENCH_REFRESH_CHANGED'))error.value=e.message}
  finally{clearTimeout(timeout);controller.abort();if(readController===controller)readController=undefined;if(own===generation){loading.value=false;refreshing.value=false}}
}
function search(){selectedIds.value=[];page.value=0;appliedQuery.value=query.value.trim();appliedScope.value=scope.value;load()}
function clearSearch(){selectedIds.value=[];page.value=0;query.value='';appliedQuery.value='';load()}
function selectAll(event){selectedIds.value=event.target.checked?rows.value.map(row=>row.id):[]}
function openAction(mode,row){actionDialog.value={mode,row:row?JSON.parse(JSON.stringify(row)):undefined,rows:row?[JSON.parse(JSON.stringify(row))]:[]}}
function askDelete(row){
  error.value=''
  const selected=row?[row]:rows.value.filter(item=>selectedIds.value.includes(item.id))
  if(selected.length){actionDialog.value={mode:'delete-selected',rows:JSON.parse(JSON.stringify(selected))};return}
  if(!props.compact)return
  if(query.value.trim()||appliedQuery.value||onlyErrors.value){error.value='搜索或错误筛选结果中请先勾选需要删除的订单';return}
  actionDialog.value={mode:'delete-current',context:{...context()},rows:[],count:total.value,viewRevision:revision}
}
async function exportFiles(kind='TABLE',variant='table'){
  if(exporting.value)return
  cancelExport()
  const filter={...context()}, controller=new AbortController(), rebate=showRebate.value
  const salesperson=props.people.find(person=>person.id===personId.value)?.name||rows.value[0]?.salespersonName||'统计明细'
  const snapshot=()=>JSON.stringify([identity.account?.id,context(),showRebate.value,personId.value,props.people.find(person=>person.id===personId.value)?.name])
  const original=snapshot(), day=new Date().toLocaleDateString('en-CA',{timeZone:'Asia/Shanghai'})
  const check=()=>{controller.signal.throwIfAborted();if(snapshot()!==original||new Date().toLocaleDateString('en-CA',{timeZone:'Asia/Shanghai'})!==day)throw new Error('导出期间账号或筛选条件发生变化，请重新导出')}
  exportController=controller;exporting.value=true
  let registered=false, registering=false
  try{
    let data,report,readContext=filter
    if(kind==='IMAGE'&&props.compact){
      readContext={...filter,keyword:''}
      const parameters=new URLSearchParams({...readContext,variant})
      const payload=await api.get(`/api/bets/tema/image-export?${parameters}`,{signal:controller.signal})
      report=prepareSalesReport(payload,{keyword:filter.keyword,showRebate:rebate,salesperson,variant})
      data={rows:report.rows,viewRevision:payload.viewRevision}
    }else{
      // Statistics exports traverse every page; salesperson CSV preserves its loaded-row scope.
      data=props.compact?{rows:[...rows.value],summary:{...summary.value},viewRevision:revision}:await collectOrderPages((p,s)=>api.get(`/api/bets/tema?${orderQuery(filter,p,s)}`,{signal:controller.signal}))
    }
    check();if(!data.rows.length)throw new Error('当前没有可导出的订单')
    const payload={exportType:kind,variant,orderIds:data.rows.map(row=>row.id),context:readContext,expectedViewRevision:data.viewRevision}
    const signature=JSON.stringify(payload)
    if(exportIntent?.signature!==signature)exportIntent={signature,payload:{...payload,requestId:createRequestId()}}
    exportMessage.value='正在登记导出…';registering=true
    await api.post('/api/account/order-exports',exportIntent.payload,{signal:controller.signal})
    registered=true;registering=false;check();exportMessage.value='正在生成文件…'
    let files
    const stamp=new Date().toISOString().replace(/[-:]/g,'').replace('T','_').slice(0,15)
    const name=`${salesperson}_统计明细_${stamp}`.replace(/[\\/:*?"<>|]/g,'_')
    if(kind==='TABLE')files=[{name:props.compact?`${name}.csv`:'统计明细.csv',blob:new Blob([(props.compact?salesOrdersCsv:ordersCsv)(data.rows,data.summary,rebate)],{type:'text/csv;charset=utf-8'})}]
    else if(props.compact)files=[{name:`${name}_${variant==='simple'?'简约图':'详情图'}.png`,blob:await renderSalesImage(report,variant,controller.signal)}]
    else files=await renderStatisticsImages(data.rows,data.summary,rebate,controller.signal)
    check()
    let copied=false
    if(kind==='IMAGE'&&props.compact&&files.length===1&&document.hasFocus()&&navigator.clipboard?.write&&typeof ClipboardItem!=='undefined'){
      try{await navigator.clipboard.write([new ClipboardItem({'image/png':files[0].blob})]);copied=true}catch{}
      check()
    }
    if(!copied)for(const file of files){check();downloadFile(file.name,file.blob)}
    exportMessage.value=copied?'图片已复制到剪贴板':`已生成 ${files.length} 个文件并触发下载，共 ${data.rows.length} 条记录`
    window.dispatchEvent(new Event('dfh:export-recorded'))
  }catch(e){
    if(!controller.signal.aborted){exportMessage.value='';exportError.value=registering&&(!e.status||e.status>=500)?'导出登记结果尚未确认，请重试；相同请求不会重复计额。':`${e.message}${registered?'；已登记的导出记录保留，重试不会重复计额。':''}`}
  }
  finally{if(exportController===controller){exporting.value=false;exportController=undefined}}
}
function recorded(){publishBusinessRefresh();window.dispatchEvent(new Event('dfh:refresh'))}
const refresh=()=>{if(!exporting.value){loadPeriods();load()}}
watch([()=>market.lotteryCode,()=>identity.account?.id],()=>{selectedIssue.value='';periods.value=[];loadPeriods()},{flush:'sync'})
watch(()=>market.issue?.current,()=>loadPeriods())
watch([()=>market.lotteryCode,statisticsIssue,()=>props.salespersonId,onlyErrors],()=>{imageRequest++;imageController?.abort();imageDialog.value=null;imageLoading.value=false;traceDialog.value=null;textDialog.value=null;actionDialog.value=null;showSalesReport.value=false;cancelExport();selectedIds.value=[];page.value=0;load()})
watch([()=>identity.account?.id,()=>personId.value,showRebate],()=>{cancelExport();exportIntent=undefined})
watch(()=>identity.account?.id,()=>{imageRequest++;imageController?.abort();imageDialog.value=null;imageLoading.value=false;generation++;readController?.abort();accessController?.abort();lastViewLimit=undefined;loading.value=false;refreshing.value=false;selectedIds.value=[];traceDialog.value=null;actionDialog.value=null;textDialog.value=null;showSalesReport.value=false;page.value=0;query.value='';appliedQuery.value='';scope.value='';appliedScope.value='';autoRefresh.value=readSalesPreference(identity.account?.id,'autoRefresh');load()})
watch(autoRefresh,value=>{writeSalesPreference(identity.account?.id,'autoRefresh',value);if(mounted&&props.compact){value?scheduler.start():scheduler.stop()}if(value)backgroundRefresh()})
watch(()=>JSON.stringify([identity.account?.id,context()]),()=>checkpoint.reset(),{flush:'sync'})
watch(()=>props.intakePaused,value=>{if(!value)backgroundRefresh()})
function cancelVisibleMoney(){clearTimeout(visibleTimer);visibleTimer=undefined;visibleDirty=false;visibleController?.abort();visibleController=undefined}
function queueVisibleMoney(){
 if(disposed||!props.compact||autoRefresh.value||document.hidden||!rows.value.length)return
 visibleDirty=true;if(visibleTimer!==undefined||visibleController)return
 visibleTimer=setTimeout(()=>{visibleTimer=undefined;refreshVisibleMoney()},200)
}
async function refreshVisibleMoney(){
 if(disposed||autoRefresh.value||document.hidden||!rows.value.length||!pageMetadata)return
 if(loading.value||refreshing.value||exporting.value||modalOpen()){visibleDirty=true;return}
 const own=generation,key=checkpointScope(),filter=context(),controller=new AbortController();visibleController=controller;visibleDirty=false
 const active=()=>!disposed&&own===generation&&key===checkpointScope()&&!autoRefresh.value&&!document.hidden&&!loading.value&&!refreshing.value&&!exporting.value&&!modalOpen()&&!controller.signal.aborted
 const timeout=setTimeout(()=>controller.abort(),15000)
 try{
  const start=visibleWorkbenchPage(tableViewport.value,Math.max(1,page.value)),count=Math.min(2,page.value-start+1)
  const pages=await Promise.all(Array.from({length:count},(_,i)=>api.get(`/api/bets/tema?${orderQuery(filter,start+i)}`,{signal:controller.signal})))
  if(!active())return
  const patch=visibleMoneyPatch(rows.value,pages,pageMetadata)
  rows.value=patch.rows;summary.value=patch.summary
  if(error.value===visibleReadError)error.value='';visibleReadError=''
 }catch(e){if(active())error.value=visibleReadError=e.code==='VISIBLE_MONEY_CHANGED'?'单据内容已变化，请完整刷新后核对金额':e.message}
 finally{clearTimeout(timeout);controller.abort();if(visibleController===controller){visibleController=undefined;if(visibleDirty)queueVisibleMoney()}}
}
watch(()=>JSON.stringify([identity.account?.id,context()]),cancelVisibleMoney,{flush:'sync'})
watch(()=>Boolean(loading.value||refreshing.value||exporting.value||modalOpen()),busy=>{if(!busy&&visibleDirty)queueVisibleMoney()})
function hintRefresh(){if(!props.compact)return;if(autoRefresh.value)scheduler.hint();else queueVisibleMoney()}
function visibleRefresh(){if(document.hidden)return;if(props.compact){if(autoRefresh.value)scheduler.hint();else queueVisibleMoney()}else pollAccess()}
onMounted(()=>{mounted=true;loadPeriods();load();if(props.compact&&autoRefresh.value)scheduler.start();refreshTimer=setInterval(()=>{if(!props.compact||!autoRefresh.value)pollAccess()},props.compact?2000:5000);window.addEventListener('dfh:refresh',refresh);stopBusinessRefresh=subscribeBusinessRefresh(hintRefresh);document.addEventListener('visibilitychange',visibleRefresh)})
onUnmounted(()=>{mounted=false;disposed=true;generation++;periodGeneration++;periodController?.abort();cancelVisibleMoney();scheduler.stop();clearInterval(refreshTimer);readController?.abort();imageController?.abort();accessController?.abort();cancelExport();window.removeEventListener('dfh:refresh',refresh);stopBusinessRefresh?.();document.removeEventListener('visibilitychange',visibleRefresh)})
defineExpose({load:refresh})
</script>
<template>
  <section class="table-panel panel order-list" :class="compact?'intake-orders':'statistics-orders'">
    <div class="order-overview">
      <div class="table-heading"><i class="intake-orders-icon" aria-hidden="true">☷</i><div><b>统计明细</b><small v-if="compact">共 {{ total }} 条单据 · {{ intakePaused?'录单中，自动更新已暂停':autoRefresh?'数据自动更新':'自动更新已关闭' }}</small><small v-else>{{ lotteryName }} · {{ statisticsIssue||'读取期次中' }} 期 · 当前筛选共 {{ total }} 条单据</small></div>
        <label v-if="compact" class="intake-auto-refresh"><input v-model="autoRefresh" type="checkbox" role="switch" aria-label="自动刷新单据">自动刷新</label>
        <div v-else class="statistics-heading-actions"><button class="button button-light" title="按今日录入日期汇总全部彩种和期号，与统计期号筛选独立" @click="showSalesReport=true" aria-label="业务员统计">▥ 今日业务员统计</button><button class="button button-light" :disabled="loading||exporting||!rows.length" aria-label="导出表格" @click="exportFiles('TABLE')">↓ 导出表格</button><button class="button button-light" :disabled="loading||exporting||!rows.length" aria-label="导出图片" @click="exportFiles('IMAGE','table')">▧ 导出图片</button></div>
      </div>
      <div class="stat-strip"><div><small>{{ compact?'投注':'总金额' }}</small><b>{{ displayAmount(summary.amount) }}</b><em v-if="!compact">当前筛选范围</em></div><div v-if="showRebate"><small>{{ compact?'退水':'总退水' }}</small><b>{{ displayAmount(summary.rebate) }}</b><em v-if="!compact">累计退水金额</em></div><div><small>{{ compact?'中奖':'中奖金额' }}</small><b>{{ displayAmount(summary.win) }}</b><em v-if="!compact">已结算中奖合计</em></div><div><small>{{ compact?'结算':'结算金额' }}</small><b>{{ displayAmount(summary.settlement) }}</b><em v-if="!compact">最终结算合计</em></div></div>
    </div>
    <div v-if="scopeFilter" class="statistics-period-filter">
      <label for="statistics-period">统计期号</label>
      <select id="statistics-period" v-model="selectedIssue" :disabled="periodLoading||loading||exporting||!!modalOpen()">
        <option value="">当前期 {{ market.issue?.current||'—' }}</option>
        <option v-if="selectedIssue&&!periods.some(p=>p.issueNumber===selectedIssue)" :value="selectedIssue">{{ selectedIssue }} 期（请刷新期号列表）</option>
        <option v-for="period in periods" :key="period.issueNumber" :value="period.issueNumber">{{ period.issueNumber }} 期 · {{ period.businessDate||'' }} · {{ {OPEN:'开盘',CLOSED:'关盘',SETTLED:'已结算'}[period.status]||period.status }} · {{ period.betCount }} 条</option>
      </select>
      <button type="button" class="button button-light" :disabled="periodLoading" @click="loadPeriods">{{ periodLoading?'读取中…':'刷新期号' }}</button>
      <span>{{ historical?'正在查看所选期统计':'默认查看当前投注期，可切换往期查看结算' }}；未结算的中奖及结算金额显示“—”。</span>
      <p v-if="periodError" role="alert">{{ periodError }}</p>
    </div>
    <form class="order-search" @submit.prevent="search">
      <div class="order-search-keyword">
        <input v-model="query" aria-label="搜索原文" placeholder="搜索原文，多个关键词可用空格分隔" maxlength="500" />
        <button type="submit" class="button button-light" aria-label="查找">{{ compact?'搜索':'查找' }}</button><button v-show="!compact||query||appliedQuery" type="button" class="icon-button" aria-label="清除搜索" :disabled="!query&&!appliedQuery" @click="clearSearch">×</button>
      </div>
      <template v-if="scopeFilter"><label for="order-scope">业务员范围</label><select id="order-scope" v-model="scope"><option value="">全部业务员</option><option v-for="p in people" :key="p.id" :value="p.id">{{ p.id==='manager'?'管理员（管理员补货）':p.name }}</option></select><button type="submit" class="button button-light apply-scope" aria-label="应用筛选">⌕ 应用筛选</button></template>
      <template v-if="compact"><button type="button" class="button button-light intake-export first-export" :disabled="loading||exporting||!rows.length" @click="exportFiles('IMAGE','simple')">导出简约图</button><button type="button" class="button button-light intake-export" :disabled="loading||exporting||!rows.length" @click="exportFiles('TABLE')">导出表格</button><button type="button" class="button button-light intake-export" :disabled="loading||exporting||!rows.length" @click="exportFiles('IMAGE','detail')">导出详情图</button></template>
      <button v-if="exporting" type="button" class="button button-light" @click="cancelExport">取消导出</button>
      <label v-if="compact" class="order-error-filter"><input v-model="onlyErrors" type="checkbox">只看错误单</label>
      <button v-if="!historical" type="button" class="button button-light order-delete-button" :disabled="loading||!total||(!compact&&!selectedIds.length)" @click="askDelete()">{{ selectedIds.length?'删除选中 ('+selectedIds.length+')':compact?'删除全部':'删除选中 (0)' }}</button>
    </form>
    <p v-if="error||exportError" class="form-error order-error" role="alert">{{ error||exportError }}</p><p v-if="exportMessage" class="export-progress" role="status">{{ exportMessage }}</p>
    <p v-if="viewRange" class="order-view-limit">当前账号本期最多查看最新 {{ viewRange.limit }} 条，所有业务员共用；当前筛选可查看 {{ viewRange.total }} 条。汇总包含全部记录。</p>
    <div v-show="rows.length" ref="tableViewport" class="table-scroll" @scroll="syncFromTable"><table :style="{zoom:scale/100}">
      <thead><tr><th class="order-select"><input type="checkbox" aria-label="选择当前已加载的全部单据" :checked="allSelected" :disabled="loading||!rows.length" @change="selectAll"></th><th>{{ compact?'序号':'#' }}</th><th>期号</th><th>业务员</th><th>{{ compact?'时间':'处理时间' }}</th><th>原文</th><th v-if="compact">解析</th><th>金额</th><th v-if="showRebate">退水</th><th>中奖</th><th v-if="!compact">结算状态</th><th v-if="!compact">结算金额</th><th>操作</th></tr></thead>
      <tbody><tr v-for="(row,index) in rows" :key="row.id" :data-order-id="row.id" :class="{'parse-error-row':row.status==='ERROR'&&!row.disputed,'parse-disputed-row':row.disputed}">
        <td><input v-model="selectedIds" type="checkbox" :value="row.id" :aria-label="'选择订单 '+row.id" :disabled="loading"></td>
        <td class="order-index">{{ compact&&row.status==='ERROR'&&!row.disputed&&!row.errorCode?.includes('QUICK_IMAGE_')?'错误':total-index }}</td>
        <td class="order-issue"><span v-if="compact" class="issue-market-badge" :class="row.lotteryCode==='MACAU'?'macau':'hongkong'">{{ row.lotteryCode==='MACAU'?'澳':'港' }}</span>{{ row.issueNumber }}</td>
        <td :title="orderValue(row,'salesperson')">{{ orderValue(row,'salesperson') }}</td><td class="order-time" :title="row.createdAt">{{ orderTime(row.createdAt,compact) }}</td>
        <td class="source-cell" :title="row.errorMessage||rawText(row)"><button v-if="row.imageCaseId" class="text-button" aria-label="查看订单原图" :disabled="imageLoading" @click="openImage(row)">▧ 原图</button><button class="source-link" aria-label="查看投注子项" @click="openAction('items',row)"><span v-if="compact&&row.disputed" class="parse-disputed-arrow" role="img" aria-label="争议单" title="争议单"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 19V5m-6 6 6-6 6 6" /></svg></span>{{ rawText(row) }}</button><small v-if="compact&&row.status==='ERROR'&&!row.disputed" class="parse-error-message">{{ row.errorMessage||'内容无法识别，请重新解析' }}</small></td>
        <td v-if="compact"><button class="text-button" aria-label="查看解析过程" title="查看解析过程" @click="traceDialog={row,mode:'process'}">过程</button></td>
        <td class="order-money">{{ rowMoney(orderValue(row,'amount'),compact) }}</td><td v-if="showRebate" class="order-money" :class="{refund:Number(orderValue(row,'rebate'))===0}">{{ rowMoney(orderValue(row,'rebate'),compact) }}</td>
        <td class="order-money" :class="{win:orderStatus(row)==='SETTLED'&&Number(orderValue(row,'win'))>0}">{{ compact?(orderStatus(row)==='PENDING'?'待结算':rowMoney(orderValue(row,'win'),true)):(orderStatus(row)==='SETTLED'&&Number(orderValue(row,'win'))>0?rowMoney(orderValue(row,'win')):'—') }}</td>
        <td v-if="!compact">{{ {PENDING:'待结算',SETTLED:'已结算',ERROR:'解析失败',CANCELLED:'已撤销'}[orderStatus(row)]||orderStatus(row) }}</td><td v-if="!compact" class="order-money">{{ rowMoney(orderValue(row,'settlement')) }}</td>
        <td class="order-row-actions"><button v-if="compact" class="text-button" aria-label="修改原文" @click="textDialog=row">修改原文</button><button v-if="canInsert" class="text-button" aria-label="在此订单下方插入" @click="openAction('insert',row)">插入</button><button v-if="!historical" class="text-button danger" aria-label="删除整条订单" title="删除整条订单" :disabled="loading" @click="askDelete(row)">{{ compact?'删除':'⌫' }}</button><span v-else>历史单据</span></td>
      </tr></tbody>
    </table></div>
    <div v-if="!rows.length" :class="compact?'intake-empty':'statistics-empty'"><i aria-hidden="true">{{ compact?'▤':'✓' }}</i><div><b>{{ loading?'正在读取…':error?'单据读取失败':compact&&!appliedQuery&&!onlyErrors?'当期暂无统计单据':'当前没有匹配的单据' }}</b><small>{{ error?'请检查连接后刷新重试':compact?lotteryName+' '+(market.issue?.current||'')+' · 新订单提交后会自动出现在这里':'可以切换统计期号、彩种、业务员，或调整原文搜索关键词' }}</small><button v-if="error" class="text-button" @click="load()">重新读取</button></div></div>
    <footer v-show="rows.length" class="table-footer"><span>已加载 {{ rows.length }} / {{ total }} 条 · {{ hasMore?'还有更多可查看单据':viewRange?'已展示当前套餐可查看单据':compact?'当期单据已全部展示':'所选期单据已全部展示' }}</span><button class="button button-light" :disabled="loading||!hasMore" @click="load(true)">{{ loading?'加载中…':hasMore?compact?'加载更多':'加载更多（50 条）':viewRange?'已达可查看范围':'已全部加载' }}</button></footer>
    <QuickTraceDialog v-if="traceDialog" :row="traceDialog.row" :mode="traceDialog.mode" @close="traceDialog=null" @recorded="recorded" />
    <QuickImageCaseDialog v-if="imageDialog" :key="imageDialog.id" :item="imageDialog" :can-process="Boolean(identity.account?.permissions?.includes('IMAGE_BET')&&identity.account?.permissions?.includes('AUTO_PROCESS'))" @close="imageDialog=null" @changed="imageDialog=$event" @recorded="recorded" />
    <OrderTextDialog v-if="textDialog" :row="textDialog" :initial-text="rawText(textDialog)" :fallback-lottery-code="market.lotteryCode" @close="textDialog=null" @recorded="recorded" />
    <OrderInsertDialog v-if="actionDialog?.mode==='insert'" :row="actionDialog.row" :initial-text="rawText(actionDialog.row)" @close="actionDialog=null" @recorded="recorded" />
    <OrderItemsDialog v-else-if="actionDialog?.mode==='items'&&compact" :row="actionDialog.row" :initial-text="rawText(actionDialog.row)" @close="actionDialog=null" @recorded="recorded" @delete-order="askDelete(actionDialog.row)" />
    <OrderActionDialog v-else-if="actionDialog" :action="actionDialog" :compact="compact" :read-only="historical" @close="actionDialog=null" @recorded="recorded" />
    <SalesReportDialog v-if="showSalesReport" @close="showSalesReport=false" />
    <Teleport v-if="viewportTarget&&compact&&viewportScrollbar" :to="viewportTarget"><div v-show="viewportBarVisible" ref="viewportBar" class="tema-viewport-scrollbar" :style="{width:viewportWidth+'px',marginLeft:viewportBarOffset+'px'}" tabindex="0" role="region" aria-label="统计明细横向滚动条，可左右滚动" @scroll="syncFromScrollbar"><div :style="{width:contentWidth+'px'}" /></div></Teleport>
  </section>
</template>

<style scoped>
.statistics-period-filter{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:14px 18px;border-bottom:1px solid #e5ebf3;font-size:13px}.statistics-period-filter select{max-width:100%;min-height:36px;border:1px solid #d9e3ef;border-radius:6px;padding:0 8px;background:#fff;color:#263548}.statistics-period-filter>span{font-size:12px;color:#75849a}.statistics-period-filter>p{margin:0;color:#bc3e4c}@media(max-width:600px){.statistics-period-filter select{width:100%}}
.source-link{color:inherit;display:block;border:0;background:none;text-align:left;padding:0;white-space:pre-wrap;overflow-wrap:anywhere;max-width:100%}.source-link:hover{color:#176bc5}.order-select{width:35px}.order-error-filter{display:flex;align-items:center;gap:5px;font-size:12px;white-space:nowrap}.order-delete-button,.order-row-actions .danger{color:#c63852}.order-row-actions{white-space:nowrap}.order-row-actions .text-button{margin-right:7px}
.export-progress{font-size:12px;color:#286194;padding:0 15px;overflow-wrap:anywhere}
.parse-disputed-arrow{color:#a66b00;vertical-align:middle;width:18px;height:18px;margin-right:6px;display:inline-flex}.parse-disputed-arrow svg{stroke:currentColor;stroke-width:2.4px;stroke-linecap:round;stroke-linejoin:round;width:100%;height:100%}
.intake-orders .parse-disputed-row td{background:#fff2c6;border-bottom-color:#eee5bf}.intake-orders .parse-disputed-row td:first-child{box-shadow:inset 3px 0 #dec66d}.intake-orders .parse-disputed-row:hover td{background:#ffe9a3}
.tema-viewport-scrollbar{flex:none;align-self:flex-start;height:18px;min-height:18px;margin-top:-6px;overflow:scroll hidden;background:#edf2f7;scrollbar-color:#8799b0 #edf2f7}.tema-viewport-scrollbar>div{height:1px}.tema-viewport-scrollbar::-webkit-scrollbar{height:16px}.tema-viewport-scrollbar::-webkit-scrollbar-track{background:#edf2f7}.tema-viewport-scrollbar::-webkit-scrollbar-thumb{background:#8799b0;border:3px solid #edf2f7;border-radius:8px}.tema-viewport-scrollbar:focus-visible{outline:2px solid #409eff;outline-offset:-2px}@media(max-width:760px){.tema-viewport-scrollbar{display:none!important}}
</style>
