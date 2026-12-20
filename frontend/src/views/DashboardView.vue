<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import { normalizeSalespeople } from '../domain/salesDirectory'
import { loadIssue, market } from '../state/market'
import {identity} from '../state/account'
import { waveColor } from '../domain/numbers'
import { formatPlan, parseNumbers, planAverage, planMaxLoss } from '../domain/replenishment'
import {persistedMoney,validateDataCenterSettlement} from '../domain/dataCenterSettlement'
import DataCenterTable from '../components/DataCenterTable.vue'
import DataCenterSources from '../components/DataCenterSources.vue'
import '../dashboard.css'

const plays=[['TEMA','特码'],['PINGMA','平码'],['PINGTEWEI','平特尾'],['PINGTEXIAO','平特肖'],['LIANMA','连码'],['BUZHONG','不中'],['XIAOLIAN','生肖连'],['WEILIAN','尾数连']]
const singleCodes={TEMA:'TE_MA',PINGMA:'PING_MA',PINGTEWEI:'PING_TE_WEI',PINGTEXIAO:'PING_TE_XIAO'}
const active=ref('TEMA'),mode=ref('金额'),snapshot=ref(null),displayWindow=ref(null),windowNow=ref(Date.now()),people=ref([]),person=ref(''),search=ref(''),staffOpen=ref(false)
const staffIndex=ref(0)
const loading=ref(false),error=ref(''),notice=ref(''),auto=ref(true),interval=ref(30),remaining=ref(30),odds=ref(''),maxLoss=ref(''),average=ref('')
const sources=ref(null),sourceOpen=ref(false),pickerOpen=ref(false),pickerPanel=ref(null),keepAmount=ref(''),quickNumbers=ref(''),selected=ref([]),pickerError=ref(''),limits=ref({}),plan=ref(null)
const replenishmentRecords=ref([]),replenishmentRecordsError=ref(''),planPreviewOpen=ref(false),pendingSubmission=ref(null),submissionBusy=ref(false),submissionError=ref(''),submissionNeedsRefresh=ref(false)
let generation=0,peopleGeneration=0,scopeGeneration=0,submissionGeneration=0,timer,trigger=null,oldOverflow='',replenishmentRecordScope='',disposed=false,resettingAccount=false
const readControllers=new Set(),peopleControllers=new Set()
const contextKey=()=>JSON.stringify([identity.account?.id,market.lotteryCode,market.issue?.current,active.value,person.value])
const currentRead=(own,key)=>!disposed&&own===generation&&key===contextKey()
function cancelReads(controllers=readControllers){for(const controller of controllers)controller.abort();controllers.clear()}
async function read(path,controllers=readControllers){
 const controller=new AbortController();controllers.add(controller)
 const timeout=setTimeout(()=>controller.abort(),15000)
 try{return await api.get(path,{signal:controller.signal})}
 finally{clearTimeout(timeout);controllers.delete(controller)}
}
const activeName=computed(()=>plays.find(([code])=>code===active.value)?.[1])
const canViewSalespeople=computed(()=>identity.account?.permissions?.includes('SALESPERSON_VIEW')===true)
const canViewFrequency=computed(()=>identity.account?.permissions?.includes('FREQUENCY_RANK')===true&&snapshot.value?.frequencyAvailable===true)
const hasReplenishmentData=computed(()=>Boolean(snapshot.value?.rows?.some(row=>Number(row.amount)>0)))
const staffMatches=computed(()=>people.value.filter(p=>!search.value||p.name.includes(search.value)))
const staffOptions=computed(()=>[null,...staffMatches.value])
const money=value=>value==null?'—':Number(value).toFixed(2)
const windowCountdown=computed(()=>{
  if(!displayWindow.value)return '时段未知'
  const seconds=Math.max(0,Math.ceil((Date.parse(displayWindow.value.endsAt)-windowNow.value)/1000))
  return `距开奖：${String(Math.floor(seconds/3600)).padStart(2,'0')}:${String(Math.floor(seconds%3600/60)).padStart(2,'0')}:${String(seconds%60).padStart(2,'0')}`
})
const sortedRows=computed(()=>[...(snapshot.value?.rows||[])].sort((a,b)=>{
  if(snapshot.value?.layout==='COMBINATION'){
    const left=a.profitLoss==null?Infinity:Number(a.profitLoss),right=b.profitLoss==null?Infinity:Number(b.profitLoss)
    return (left===right?0:left<right?-1:1)||a.selection.localeCompare(b.selection,'zh-CN',{numeric:true})
  }
  return (mode.value==='次数'?b.betCount-a.betCount:Number(b.amount)-Number(a.amount))||(a.number||0)-(b.number||0)||a.selection.localeCompare(b.selection,'zh-CN')
}))
const columns=computed(()=>[0,1,2,3].map(i=>sortedRows.value.slice(i*13,(i+1)*13)))
const combinations=computed(()=>{const out=new Map();for(const row of sortedRows.value){if(!out.has(row.groupName))out.set(row.groupName,{name:row.groupName,rows:[],cents:0});const group=out.get(row.groupName);group.rows.push(row);group.cents+=Math.round(Number(row.amount)*100)}return [...out.values()]})
const zodiacGroups=computed(()=>{const out=new Map();for(const row of [...(snapshot.value?.rows||[])].sort((a,b)=>a.number-b.number)){if(!out.has(row.zodiac))out.set(row.zodiac,{name:row.zodiac,rows:[]});out.get(row.zodiac).rows.push(row)}return [...out.values()]})
function normalizeDisplayWindow(data){
  const start=Date.parse(data?.displayAt),end=Date.parse(data?.endsAt)
  return data?.available===true&&data.lotteryCode===market.lotteryCode&&data.issueNumber===market.issue?.current&&Number.isFinite(start)&&Number.isFinite(end)&&end>start?{displayAt:data.displayAt,endsAt:data.endsAt}:null
}
function closePicker(){pickerOpen.value=false;document.body.style.overflow=oldOverflow;trigger?.focus?.()}
function closeDialogs(){if(sourceOpen.value)sources.value?.close();if(pickerOpen.value)closePicker();planPreviewOpen.value=false;plan.value=null;pendingSubmission.value=null;submissionError.value='';submissionNeedsRefresh.value=false;staffOpen.value=false}
function replenishmentRows(data){
  const rows=Array.isArray(data)?data:Array.isArray(data?.items)?data.items:null
  if(!rows||rows.some(row=>!row||typeof row!=='object'||typeof row.id!=='string'||typeof row.issueNumber!=='string'||!Array.isArray(row.items)||typeof row.totalAmount!=='string'||typeof row.createdAt!=='string'))throw new Error('补货记录响应格式无效，请重试')
  return rows
}
async function loadReplenishmentRecords(own,key,lotteryCode,issueNumber){
  const scope=JSON.stringify([identity.account?.id,lotteryCode,issueNumber])
  if(scope!==replenishmentRecordScope){replenishmentRecordScope=scope;replenishmentRecords.value=[]}
  replenishmentRecordsError.value=''
  try{
    const query=new URLSearchParams({lotteryCode,issueNumber})
    const data=await read('/api/data-center/tema-replenishment-records?'+query)
    if(currentRead(own,key))replenishmentRecords.value=replenishmentRows(data)
  }catch(e){if(currentRead(own,key))replenishmentRecordsError.value=e.name==='AbortError'?'补货记录读取超时，请重试':e.message}
}
async function load(){
  cancelReads();const own=++generation,key=contextKey();loading.value=true;error.value='';notice.value=''
  displayWindow.value=null
  if(disposed||!identity.account?.id||!market.issue?.current){snapshot.value=null;loading.value=false;return}
  const query=new URLSearchParams({lotteryCode:market.lotteryCode,issueNumber:market.issue.current,playCode:active.value,salespersonId:person.value})
  const windowQuery=new URLSearchParams({lotteryCode:market.lotteryCode,issueNumber:market.issue.current})
  const windowRequest=read('/api/data-center/display-window?'+windowQuery).catch(()=>null)
  try{const data=await read('/api/data-center/snapshot?'+query);if(!currentRead(own,key))return;snapshot.value=validateDataCenterSettlement(data);if(odds.value==='')odds.value=String(data.replenishmentOdds??'');remaining.value=Number(interval.value);windowRequest.then(value=>{if(currentRead(own,key))displayWindow.value=normalizeDisplayWindow(value)});if(active.value==='TEMA')loadReplenishmentRecords(own,key,market.lotteryCode,market.issue.current)}
  catch(e){if(currentRead(own,key)){snapshot.value=null;error.value=e.name==='AbortError'?'数据中心读取超时，请重试':e.message;if(e.payload?.code==='ISSUE_CHANGED')await loadIssue().catch(()=>{})}}
  finally{if(currentRead(own,key))loading.value=false}
}
async function loadPeople(){
 const own=++peopleGeneration,owner=identity.account?.id;cancelReads(peopleControllers)
 if(disposed||!owner||!canViewSalespeople.value)return
 try{const data=await read('/api/salespersons',peopleControllers);if(!disposed&&own===peopleGeneration&&owner===identity.account?.id)people.value=normalizeSalespeople(data,{includeManager:true})}
 catch(e){if(!disposed&&own===peopleGeneration&&owner===identity.account?.id)error.value=e.name==='AbortError'?'业务员读取超时，请重试':e.message}
}
function choosePerson(row){person.value=row?.id||'';search.value=row?.name||'';staffOpen.value=false}
function staffKeys(event){
  if(event.key==='Escape'){staffOpen.value=false;return}
  if(event.key==='Enter'&&staffOpen.value){event.preventDefault();choosePerson(staffOptions.value[staffIndex.value]);return}
  if(!['ArrowDown','ArrowUp','Home','End'].includes(event.key))return
  event.preventDefault();staffOpen.value=true
  const last=staffOptions.value.length-1
  staffIndex.value=event.key==='Home'?0:event.key==='End'?last:Math.max(0,Math.min(last,staffIndex.value+(event.key==='ArrowDown'?1:-1)))
  nextTick(()=>document.getElementById(`dc-staff-option-${staffIndex.value}`)?.scrollIntoView({block:'nearest'}))
}
function scopeChanged(){if(resettingAccount||disposed)return;scopeGeneration++;submissionGeneration++;submissionBusy.value=false;closeDialogs();snapshot.value=null;displayWindow.value=null;limits.value={};return load()}
function refresh(){submissionGeneration++;submissionBusy.value=false;closeDialogs();return load()}
function openSource(row){
  if(!snapshot.value||loading.value||!(Number(row.amount)>0))return
  sourceOpen.value=true
  sources.value.open({lotteryCode:snapshot.value.lotteryCode,issueNumber:snapshot.value.issueNumber,salespersonId:person.value,playCode:row.playCode||singleCodes[active.value],selection:row.selection,viewRevision:snapshot.value.viewRevision},`${row.groupName||activeName.value} / ${row.selection}`)
}
async function openPicker(){
  if(!snapshot.value||loading.value||!snapshot.value.replenishmentAvailable||!hasReplenishmentData.value)return
  trigger=document.activeElement;oldOverflow=document.body.style.overflow;document.body.style.overflow='hidden'
  pickerError.value='';pickerOpen.value=true;await nextTick();pickerPanel.value?.focus()
}
function addNumbers(){const parsed=parseNumbers(quickNumbers.value);if(parsed.invalid.length){pickerError.value=`以下号码超出 01–49：${parsed.invalid.join('、')}`;return}selected.value=[...new Set([...selected.value,...parsed.numbers])].sort((a,b)=>a-b);quickNumbers.value='';pickerError.value=''}
function toggleNumber(n){selected.value=selected.value.includes(n)?selected.value.filter(v=>v!==n):[...selected.value,n].sort((a,b)=>a-b)}
function calculate(kind){
  const report=message=>{if(kind==='NUMBERS')pickerError.value=message;else notice.value=message}
  try{
    const value=kind==='MAX_LOSS'?maxLoss.value:kind==='NUMBERS'?keepAmount.value:average.value
    if(!Number.isFinite(Number(value))||Number(value)<=0)throw new Error('请输入有效的保留金额或最大亏损（正数）')
    if(!Number.isFinite(Number(odds.value))||Number(odds.value)<=1)throw new Error('请输入大于 1 的补货赔率')
    if(kind==='NUMBERS'&&!selected.value.length)throw new Error('请至少选择一个 01–49 号码')
    if(!snapshot.value?.replenishmentAvailable||!hasReplenishmentData.value)throw new Error('当前没有可补货数据或补货权限')
    if(kind==='MAX_LOSS'&&!snapshot.value?.riskAvailable)throw new Error('本地没有已核实的预计输赢，不能计算最大亏损方案。')
    const computed=kind==='MAX_LOSS'?planMaxLoss(snapshot.value.rows,value,odds.value):planAverage(snapshot.value.rows,value,odds.value,kind==='NUMBERS'?selected.value:null)
    if(!computed.items.length){plan.value=null;report('所有号码的已录金额均未超过保留金额');return}
    plan.value={...computed,scope:contextKey(),scopeGeneration,calculationBasis:snapshot.value.calculationBasis||'LOCAL_RECORDED_ESTIMATE',viewRevision:snapshot.value.viewRevision,
      viewSalespersonId:person.value||'',lotteryCode:snapshot.value.lotteryCode,issueNumber:snapshot.value.issueNumber}
    if(kind==='NUMBERS')closePicker()
    pendingSubmission.value=null;submissionError.value='';submissionNeedsRefresh.value=false;planPreviewOpen.value=true
    report(`已生成 ${computed.items.length} 行本地试算，请核对后确认。`)
  }catch(e){report(e.message)}
}
function makeRequestId(){
  if(globalThis.crypto?.randomUUID)return globalThis.createRequestId()
  const bytes=Array.from({length:16},()=>Math.floor(Math.random()*256));bytes[6]=(bytes[6]&15)|64;bytes[8]=(bytes[8]&63)|128
  const hex=bytes.map(value=>value.toString(16).padStart(2,'0')).join('')
  return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`
}
function prepareSubmission(){
  if(!plan.value?.items?.length||!snapshot.value?.replenishmentAvailable)return
  if(plan.value.scope!==contextKey()||plan.value.scopeGeneration!==scopeGeneration){closeDialogs();notice.value='补货范围已变化，请重新计算';return}
  if(pendingSubmission.value)return
  pendingSubmission.value={requestId:makeRequestId(),salespersonId:null,lotteryCode:plan.value.lotteryCode==='HONGKONG'?'HONG_KONG':plan.value.lotteryCode,
    issueNumber:plan.value.issueNumber,odds:String(plan.value.odds),replenishmentMode:plan.value.mode,replenishmentValue:String(plan.value.value),
    items:plan.value.items.map(item=>({number:Number(item.number),amount:String(item.amount)})),
    viewSalespersonId:plan.value.viewSalespersonId,viewRevision:plan.value.viewRevision}
}
async function submitPlan(){
  if(submissionBusy.value||!plan.value?.items?.length)return
  prepareSubmission();if(!pendingSubmission.value)return
  const own=++submissionGeneration,key=contextKey(),request=pendingSubmission.value
  const active=()=>!disposed&&own===submissionGeneration&&key===contextKey()
  const current=()=>active()&&pendingSubmission.value===request
  submissionBusy.value=true;submissionError.value=''
  try{
    const result=await api.post('/api/data-center/tema-replenishment',request)
    if(!current())return
    const replayed=Boolean(result.replayed)
    planPreviewOpen.value=false;plan.value=null;pendingSubmission.value=null;submissionNeedsRefresh.value=false
    await load()
    if(active()&&!plan.value)notice.value=replayed?'补货记录已安全回读（相同请求未重复写入）。':'本地补货操作已记录；该记录不代表支付或开奖结果结算。'
  }catch(e){if(current()){submissionError.value=e.message||'提交结果待核对；请使用相同请求安全重试。';submissionNeedsRefresh.value=['DATA_CENTER_CHANGED','ISSUE_CHANGED','DISPLAY_WINDOW_EXPIRED'].includes(e.payload?.code)}}
  finally{if(active())submissionBusy.value=false}
}
async function copyReplenishmentRecord(record){
  const key=contextKey()
  const rows=(record.items||[]).map(item=>`${String(item.number).padStart(2,'0')}\t${Number(item.amount).toLocaleString('zh-CN',{maximumFractionDigits:2})}`)
  const text=[`${record.operationType} ${record.issueNumber}期`,...rows,`总补货\t${Number(record.totalAmount).toFixed(2)}`].join('\n')
  try{await navigator.clipboard.writeText(text);if(!disposed&&key===contextKey())notice.value='补货记录已复制'}catch{if(!disposed&&key===contextKey())notice.value='复制失败；记录仍保存在本地账户账本中'}
}
async function copyPlan(){
  if(!plan.value?.items?.length)return
  const key=contextKey()
  try{await navigator.clipboard.writeText(formatPlan(plan.value.lotteryCode,plan.value.items));if(!disposed&&key===contextKey())notice.value='方案已复制'}catch{if(!disposed&&key===contextKey())notice.value='剪贴板不可用；仍可在下方逐项核对方案'}
}
function refreshAfterStalePlan(){pendingSubmission.value=null;plan.value=null;planPreviewOpen.value=false;submissionError.value='';submissionNeedsRefresh.value=false;refresh()}
function pickerKeys(event){
  if(event.key==='Escape'){event.preventDefault();closePicker();return}if(event.key!=='Tab')return
  const controls=[...pickerPanel.value.querySelectorAll('button:not([disabled]),input:not([disabled])')],first=controls[0],last=controls.at(-1)
  if(event.shiftKey&&(document.activeElement===first||document.activeElement===pickerPanel.value)){event.preventDefault();last?.focus()}
  else if(!event.shiftKey&&(document.activeElement===last||document.activeElement===pickerPanel.value)){event.preventDefault();first?.focus()}
}
watch([active,person,()=>market.lotteryCode,()=>market.issue?.current],scopeChanged,{flush:'sync'})
watch(()=>identity.account?.id,()=>{
 resettingAccount=true;scopeGeneration++;submissionGeneration++;generation++;peopleGeneration++;cancelReads();cancelReads(peopleControllers);closeDialogs()
 snapshot.value=null;displayWindow.value=null;people.value=[];person.value='';search.value='';active.value='TEMA';mode.value='金额';limits.value={}
 odds.value='';maxLoss.value='';average.value='';keepAmount.value='';quickNumbers.value='';selected.value=[];pickerError.value=''
 replenishmentRecords.value=[];replenishmentRecordsError.value='';replenishmentRecordScope='';submissionBusy.value=false;error.value='';notice.value='';loading.value=false
 resettingAccount=false;if(identity.account?.id){load();loadPeople()}
},{flush:'sync'})
watch(interval,value=>remaining.value=Number(value))
watch(search,()=>staffIndex.value=0)
watch(canViewFrequency,allowed=>{if(!allowed)mode.value='金额'},{flush:'sync'})
watch(canViewSalespeople,allowed=>{
 if(disposed||resettingAccount)return
 if(allowed){loadPeople();return}
 peopleGeneration++;cancelReads(peopleControllers);people.value=[];staffOpen.value=false;search.value=''
 if(person.value)person.value=''
},{flush:'sync'})
onMounted(()=>{load();loadPeople();window.addEventListener('dfh:refresh',refresh);timer=setInterval(()=>{windowNow.value=Date.now();if(!identity.account?.id||!auto.value||loading.value||pickerOpen.value||sourceOpen.value||planPreviewOpen.value||submissionBusy.value||document.hidden)return;if(--remaining.value<=0)load()},1000)})
onUnmounted(()=>{disposed=true;generation++;peopleGeneration++;submissionGeneration++;cancelReads();cancelReads(peopleControllers);clearInterval(timer);window.removeEventListener('dfh:refresh',refresh);if(pickerOpen.value)document.body.style.overflow=oldOverflow})
</script>

<template>
  <div class="data-center-view">
    <section class="dc-filter panel"><div class="dc-context"><div><small>数据日期</small><b>{{ snapshot?.businessDate||market.issue?.businessDate||'—' }}</b></div><div><small>当前玩法</small><b>{{ activeName }}</b></div></div>
      <div v-if="canViewSalespeople" class="dc-staff"><input v-model="search" role="combobox" aria-label="搜索业务员" aria-controls="dc-staff-options" aria-autocomplete="list" :aria-activedescendant="staffOpen?`dc-staff-option-${staffIndex}`:undefined" :aria-expanded="staffOpen" placeholder="全部业务员" @focus="staffOpen=true" @input="staffOpen=true" @blur="staffOpen=false" @keydown="staffKeys" /><div v-if="staffOpen" id="dc-staff-options" role="listbox"><button v-for="(p,i) in staffOptions" :id="`dc-staff-option-${i}`" :key="p?.id||'all'" role="option" tabindex="-1" :aria-selected="person===(p?.id||'')" :class="{highlighted:staffIndex===i}" @mousedown.prevent="choosePerson(p)">{{ p?.name||'全部业务员' }}</button><span v-if="!staffMatches.length">无匹配业务员</span></div><button v-if="person" class="dc-clear-staff" aria-label="清除业务员筛选" @click="choosePerson(null)">×</button></div>
      <div class="dc-mode" role="group" aria-label="数据中心视图"><button v-for="item in (canViewFrequency?['金额','次数']:['金额'])" :key="item" :class="{active:mode===item}" :aria-pressed="mode===item" @click="mode=item">{{ item }}</button></div>
      <div class="dc-refresh"><button class="button button-primary" :disabled="loading" @click="refresh">{{ loading?'刷新中':'刷新' }}</button><div class="dc-auto"><label><input v-model="auto" type="checkbox" role="switch" aria-label="自动" />自动</label><label v-for="n in [30,45,60,90]" :key="n"><input v-model="interval" type="radio" name="dc-refresh-interval" :value="n" />{{ n }}s</label><small>下次刷新: {{ remaining }}s</small></div><div class="dc-window" aria-label="开奖展示窗口" :data-known="!!displayWindow">{{ windowCountdown }}</div></div>
    </section>
    <p v-if="error" class="dc-error" role="alert">{{ error }} <button class="button" @click="load">重新加载</button></p>
    <p v-if="!snapshot&&!error" class="dc-loading" role="status">正在核对当前期数据…</p>
    <div v-if="snapshot" class="dc-layout">
      <section class="dc-main panel"><header class="dc-toolbar"><b>{{ activeName }}投注明细</b><template v-if="active==='TEMA'"><label>赔率 <input v-model="odds" aria-label="补货赔率" inputmode="decimal" /></label><label>最大亏损 <input v-model="maxLoss" aria-label="最大亏损" inputmode="decimal" placeholder="请输入数值" /></label><button class="button button-primary" :disabled="loading||!snapshot.riskAvailable||!snapshot.replenishmentAvailable||!hasReplenishmentData" :title="!snapshot.riskAvailable?'预计输赢尚未核实，不能使用最大亏损试算':''" @click="calculate('MAX_LOSS')">计算并刷新</button><button class="button button-primary" :disabled="!snapshot.riskAvailable||!snapshot.replenishmentAvailable||!hasReplenishmentData" @click="plan?.items?.length?(planPreviewOpen=true):calculate('MAX_LOSS')">批量补货</button><label>吃平均数 <input v-model="average" aria-label="吃平均数" inputmode="decimal" placeholder="目标金额" /></label><button class="button button-primary" :disabled="!snapshot.replenishmentAvailable||!hasReplenishmentData" @click="calculate('AVERAGE')">吃平均数</button><button class="button" :disabled="!snapshot.replenishmentAvailable||!hasReplenishmentData" @click="openPicker">吃个数 <small>选择 01–49 号码</small></button></template><small v-else>{{ snapshot.layout==='COMBINATION'?'按子玩法分组；已知输赢由低到高排列':'金额和次数均可切换排序' }}</small></header>
        <p class="dc-boundary">{{ snapshot.notes?.[0] }}</p><p v-if="notice" class="dc-notice" role="status">{{ notice }}</p>
        <div v-if="active==='TEMA'" class="dc-number-columns"><DataCenterTable v-for="(column,i) in columns" :key="i" :rows="column" :mode="mode" layout="NUMBER" @source="openSource" /></div>
        <div v-else-if="snapshot.layout!=='COMBINATION'" class="dc-simple-table"><DataCenterTable :rows="sortedRows" :mode="mode" :layout="snapshot.layout" @source="openSource" /></div>
        <div v-else class="dc-combinations"><section v-for="group in combinations" :key="group.name" class="dc-combination-group"><header><b>{{ group.name }}</b><span>{{ group.rows.length }} 组 · {{ money(group.cents/100) }} 元</span></header><DataCenterTable :rows="group.rows.slice(0,limits[group.name]||50)" :mode="mode" layout="COMBINATION" @source="openSource" /><button v-if="group.rows.length>(limits[group.name]||50)" class="button dc-more" @click="limits[group.name]=(limits[group.name]||50)+50">加载更多（{{ Math.min(limits[group.name]||50,group.rows.length) }}/{{ group.rows.length }}）</button></section><p v-if="!combinations.length" class="dc-empty">当前期暂无{{ activeName }}投注数据</p></div>
        <template v-if="active==='TEMA'"><section class="dc-risk"><div class="dc-eating-records"><header><div><b>吃号记录</b><small>当前期最近 {{ replenishmentRecords.length }} 次本地操作记录 · 不代表结算</small></div><button class="button" :disabled="!replenishmentRecords.length" @click="refresh">刷新</button></header><p v-if="replenishmentRecordsError" class="dc-error" role="alert">记录读取失败：{{ replenishmentRecordsError }}</p><p v-else-if="!replenishmentRecords.length" class="dc-empty">当前期暂无补货操作记录</p><article v-for="record in replenishmentRecords.slice(0,10)" :key="record.id" class="dc-replenishment-record"><div><b>{{ record.operationType==='AVERAGE'?'吃平均数':'吃个数' }} · {{ record.issueNumber }}期</b><small>{{ new Date(record.createdAt).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'}) }} · {{ record.numberCount }}码 · {{ money(record.totalAmount) }}</small></div><button class="button" @click="copyReplenishmentRecord(record)">复制</button><details><summary>查看明细</summary><span v-for="item in record.items" :key="item.number">{{ String(item.number).padStart(2,'0') }}：{{ money(item.amount) }}</span><small>本地操作日志；钱包/开奖结果/结算均未变更。</small></details></article></div><header><div><b>风险提示</b><small>预计输赢未核实</small></div><button class="button" disabled>复制</button></header><p>风险计算需要已核实的占成、赔率、返水及结算口径；当前不显示推测结果。</p></section>
          <section class="dc-zodiacs"><header><b>生肖金额分布</b><small>已录金额与上方号码明细同步</small></header><div class="dc-zodiac-grid"><article v-for="group in zodiacGroups" :key="group.name"><h3>{{ group.name }}</h3><div v-for="row in group.rows" :key="row.number"><b :style="{color:waveColor(row.number)}">{{ String(row.number).padStart(2,'0') }}</b><button v-if="row.betCount" :aria-label="`查看生肖分布 ${row.number} 来源`" @click="openSource(row)">{{ money(row.amount) }}</button><span v-else>{{ money(row.amount) }}</span></div></article></div></section>
        </template>
      </section>
      <aside class="dc-board panel"><header><div><b>汇总看板</b><small>全部玩法实际输赢</small></div><span>{{ ['SETTLED','EMPTY'].includes(snapshot.settlement?.status)?'已结算':snapshot.issueStatus==='SETTLED'?'结算待核对':snapshot.issueStatus==='CLOSED'?'已关盘':'未结算' }}</span></header><button v-for="group in snapshot.groups" :key="group.code" class="dc-summary-row" :class="{selected:active===group.code}" :aria-label="`查看${group.name}汇总`" @click="active=group.code"><div><b>{{ group.name }}</b><small v-if="active===group.code">当前查看</small><span>›</span></div><section><span><small>已录金额</small><strong>{{ money(group.recordedAmount) }}</strong></span><i>−</i><span><small>补货</small><strong>{{ money(group.replenishmentAmount) }}</strong></span><i>=</i><span><small>净额</small><strong>{{ money(group.netAmount) }}</strong></span></section><div v-if="['SETTLED','EMPTY'].includes(group.settlement?.status)" class="dc-settlement-read" :data-status="group.settlement.status"><small>已保存参考结算</small><dl><div><dt>玩家净额</dt><dd>{{persistedMoney(group.settlement.money.playerNet)}}</dd></div><div><dt>收单方净额</dt><dd>{{persistedMoney(group.settlement.money.operatorNet)}}</dd></div><div><dt>占成后净额</dt><dd>{{persistedMoney(group.settlement.money.retained)}}</dd></div></dl></div><p v-else-if="group.settlement?.status==='INCOMPLETE'" class="dc-settlement-incomplete">结算回执不完整，金额待核对</p></button></aside>
    </div>
    <DataCenterSources ref="sources" @closed="sourceOpen=false" @changed="refresh" />
    <Teleport to="body"><div v-if="pickerOpen" class="dc-modal-mask" @click.self="closePicker" @keydown="pickerKeys"><section ref="pickerPanel" class="dc-number-dialog" role="dialog" aria-modal="true" aria-label="吃个数" tabindex="-1"><header><div><small>指定号码补货</small><h2>吃个数</h2></div><button class="icon-button" aria-label="关闭吃个数弹窗" @click="closePicker">×</button></header><div class="dc-picker-body"><label>保留金额<input v-model="keepAmount" inputmode="decimal" placeholder="请输入保留金额" /></label><label>快速输入号码<div><input v-model="quickNumbers" placeholder="例如：01 02 49" @keydown.enter.prevent="addNumbers" /><button class="button" :disabled="!quickNumbers.trim()" @click="addNumbers">加入号码</button></div></label><div class="dc-selected-count">已选择 <b>{{ selected.length }}</b> 个号码<button v-if="selected.length" @click="selected=[]">清空选择</button></div><div class="dc-number-picker" aria-label="选择 01 至 49 号码"><button v-for="row in [...snapshot.rows].sort((a,b)=>a.number-b.number)" :key="row.number" role="checkbox" :aria-checked="selected.includes(row.number)" :class="{selected:selected.includes(row.number)}" :aria-label="String(row.number).padStart(2,'0')" @click="toggleNumber(row.number)"><b>{{ String(row.number).padStart(2,'0') }}</b><small>{{ money(row.amount) }}</small></button></div><p class="dc-boundary">这里显示已录原始金额；可提交的补货方案仍需核实占成和补货账本。</p><p v-if="pickerError" class="dc-error" role="alert">{{ pickerError }}</p></div><footer><span>赔率 {{ Number(odds||0).toFixed(3) }}</span><button class="button" @click="closePicker">取消</button><button class="button button-primary" :disabled="!selected.length||!keepAmount" @click="calculate('NUMBERS')">生成补货方案</button></footer></section></div></Teleport>
    <Teleport to="body"><div v-if="planPreviewOpen&&plan" class="dc-modal-mask" @click.self="planPreviewOpen=false;pendingSubmission=null"><section class="dc-replenishment-dialog" role="dialog" aria-modal="true" aria-labelledby="dc-replenishment-title"><header><div><small>本地试算 · {{ plan.operationType==='MAX_LOSS'?'最大亏损':plan.mode==='NUMBERS'?'吃个数':'吃平均数' }}</small><h2 id="dc-replenishment-title">核对补货方案</h2></div><button class="icon-button" aria-label="关闭补货方案" @click="planPreviewOpen=false;pendingSubmission=null">×</button></header><div class="dc-replenishment-body"><div class="dc-replenishment-summary"><span>彩种/期号 <b>{{ plan.lotteryCode==='MACAU'?'澳门':'香港' }} · {{ plan.issueNumber }}</b></span><span>赔率 <b>{{ Number(plan.odds).toFixed(3) }}</b></span><span>合计 <b>{{ money(plan.total) }}</b></span><span>号码 <b>{{ plan.items.length }}</b></span></div><p class="dc-warning">此试算基于已录金额，不含已核实的占成、返佣、风险赔付与结算规则。确认仅追加一条本地补货操作日志，不扣钱包、不下注、不结算。</p><div class="dc-plan-rows"><div class="dc-plan-header"><b>号码</b><b>试算金额</b></div><div v-for="item in plan.items" :key="item.number"><span>{{ String(item.number).padStart(2,'0') }}</span><b>{{ money(item.amount) }}</b></div></div><p v-if="submissionError" class="dc-error" role="alert">{{ submissionError }}；继续重试会复用同一请求编号。<button v-if="submissionNeedsRefresh" class="button" @click="refreshAfterStalePlan">刷新后重新计算</button></p></div><footer><button class="button" :disabled="submissionBusy" @click="copyPlan">复制方案</button><button class="button" :disabled="submissionBusy" @click="planPreviewOpen=false;pendingSubmission=null">返回修改</button><button class="button button-primary" :disabled="submissionBusy" @click="submitPlan">{{ submissionBusy?'提交中…':'确认记录本地补货' }}</button></footer></section></div></Teleport>
  </div>
</template>
