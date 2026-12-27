<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import { waveColor } from '../domain/numbers'
import DirectAmountEntry from '../components/DirectAmountEntry.vue'
import CombinationEntry from '../components/CombinationEntry.vue'
import TailCombinationEntry from '../components/TailCombinationEntry.vue'
import OrderList from '../components/OrderList.vue'
import { publishBusinessRefresh } from '../domain/businessRefresh'
import QuickEntry from '../components/QuickEntry.vue'
import SalesSidebar from '../components/SalesSidebar.vue'
import { salesDirectory, selectedSalesperson, loadSalespeople, selectSalesperson } from '../state/salespeople'
import { zodiacGroups } from '../domain/zodiac'
import { zodiacs, playGroups, playCodes, playRule, selectionValue, combinationCount as countCombinations } from '../domain/plays'
import { configRows, flattenConfig } from '../domain/playConfig'
import { matchConditions, addAmount } from '../domain/quickConditions'
import { market, lotteryName, loadIssue } from '../state/market'
import { useRoute } from 'vue-router'
import { identity } from '../state/account'
import {combinationPreview} from '../domain/manualFlow'
import {useHongKongIntakeWarning} from '../state/useHongKongIntakeWarning'
import CombinationConfirmDialog from '../components/CombinationConfirmDialog.vue'
import HongKongIntakeWarning from '../components/HongKongIntakeWarning.vue'

const tabs=Object.keys(playGroups),activeGroup=ref('特码'),activePlay=ref('特码'),mode=ref('normal')
const amount=ref(''),selected=ref([]),heads=ref([]),tails=ref([]),manualAmounts=ref({}),temaAmounts=ref({})
const route=useRoute()
const {open:hongKongWarningOpen,request:allowHongKong,cancel:cancelHongKong,accept:acceptHongKong,decline:declineHongKong}=useHongKongIntakeWarning()
const salespeople=computed(()=>salesDirectory.items)
const message=ref(''),submitting=ref(false),confirmation=ref(null),orderList=ref(null)
const pickerVisible=ref(true),tableScale=ref(100),quickAmount=ref(''),conditionMode=ref('union'),conditionKeys=ref([]),conditions=ref([]),conditionError=ref('')
const context=ref(null),contextLoading=ref(false),contextError=ref('')
const quickDraft=ref(false)
const recordingStatus=ref({blocked:false,blockedUntil:null,message:'',remainingSeconds:0}),recordingError=ref(''),recordingLoaded=ref(false)
const recordingBlocked=computed(()=>Boolean(recordingStatus.value.blocked))
const recordingPaused=computed(()=>!recordingLoaded.value||recordingBlocked.value)
const intakePaused=computed(()=>recordingPaused.value||quickDraft.value||submitting.value||Boolean(confirmation.value)||Object.values(temaAmounts.value).some(v=>String(v).trim())||Object.values(manualAmounts.value).some(v=>String(v).trim())||conditionKeys.value.length>0||String(quickAmount.value??'').trim()!==''||String(amount.value??'').trim()!==''||selected.value.length>0||heads.value.length>0||tails.value.length>0)
let contextGeneration=0,conditionVersion=null,conditionGeneration=0,recordingGeneration=0,recordingTimer,submissionGeneration=0,disposed=false
const submissionScope=()=>JSON.stringify([identity.account?.id??null,selectedSalesperson.value,market.lotteryCode,market.issue?.current])
const currentSubmission=snapshot=>!disposed&&snapshot.generation===submissionGeneration&&snapshot.scope===submissionScope()
const selectedPerson=computed(()=>salespeople.value.find(x=>x.id===selectedSalesperson.value))
const rule=computed(()=>playRule(activePlay.value)),requiredCount=computed(()=>rule.value.size)
const amounts=computed({get:()=>activeGroup.value==='特码'?temaAmounts.value:manualAmounts.value,set:v=>{if(activeGroup.value==='特码')temaAmounts.value=v;else manualAmounts.value=v}})
const conditionMatch=computed(()=>matchConditions(conditions.value,conditionKeys.value,conditionMode.value))
const numberColumns=Array.from({length:5},(_,col)=>Array.from({length:col===4?9:10},(_,row)=>col*10+row+1))
const orderedAmountEntries=computed(()=>activeGroup.value==='特码'?Object.entries(amounts.value):(rule.value.kind==='zodiac'&&zodiacs.includes(market.issue?.zodiacConfig?.yearZodiac)?zodiacGroups(market.issue.zodiacConfig.yearZodiac).map(row=>row.zodiac):rule.value.options).map(key=>[key,amounts.value[key]]))
const amountItems=computed(()=>orderedAmountEntries.value.filter(([n,v])=>Number(v)>0&&!(activeGroup.value==='特码'&&conditionMatch.value.excluded.includes(Number(n)))).map(([n,v])=>activeGroup.value==='特码'?{number:Number(n),amount:String(v)}:{selection:selectionValue(n,rule.value.kind),amount:String(v)}))
const combinationCount=computed(()=>rule.value.combination?countCombinations(activePlay.value,mode.value,selected.value,heads.value,tails.value):amountItems.value.length)
const total=computed(()=>rule.value.combination?Math.round(Number(amount.value||0)*100)*combinationCount.value/100:amountItems.value.reduce((sum,x)=>sum+Math.round(Number(x.amount)*100),0)/100)
const ready=computed(()=>Boolean(identity.account?.id)&&recordingLoaded.value&&!recordingBlocked.value&&!submitting.value&&!(confirmation.value&&!confirmation.value.combination)&&!contextLoading.value&&context.value?.allowed&&market.issue?.status==='OPEN'&&!market.loading&&combinationCount.value>0&&combinationCount.value<=5000&&total.value>0&&(rule.value.kind!=='zodiac'||zodiacs.includes(market.issue?.zodiacConfig?.yearZodiac)))
const rebateDisplay=computed(()=>context.value?.rebateEnabled===false?'已关闭':context.value?.rebateRateB!=null&&Number(context.value.rebateRateB)!==Number(context.value.rebateRate)?`${context.value.rebateRate??'—'}% / ${context.value.rebateRateB}%`:`${context.value?.rebateRate??'—'}%`)

function resetCombination(){selected.value=[];heads.value=[];tails.value=[];amount.value='';manualAmounts.value={};confirmation.value=null}
function resetTema(){temaAmounts.value={};conditionKeys.value=[];conditionMode.value='union';quickAmount.value=''}
function reset(){if(activeGroup.value==='特码')resetTema();else resetCombination();confirmation.value=null}
function setGroup(name){if(activeGroup.value===name)return;activeGroup.value=name;activePlay.value=playGroups[name][0];mode.value='normal';resetCombination()}
function setPlay(name){if(activePlay.value===name)return;activePlay.value=name;resetCombination()}
function toggleMode(next){if(mode.value===next)return;mode.value=next;resetCombination()}
function moveTo(group,n){
  const target=group==='heads'?heads:tails,other=group==='heads'?tails:heads
  if(target.value.includes(n)){target.value=target.value.filter(x=>x!==n);return}
  if(group==='heads'&&heads.value.length>=requiredCount.value-1){message.value=`胆码最多 ${requiredCount.value-1} 个`;return}
  if(rule.value.single&&!other.value.includes(n)&&heads.value.length+tails.value.length>=requiredCount.value){message.value=`最多选择 ${requiredCount.value} 个号码`;return}
  target.value=[...target.value,n];other.value=other.value.filter(x=>x!==n)
}
function toggleCombination(n){if(!selected.value.includes(n)&&rule.value.single&&selected.value.length>=requiredCount.value){message.value=`最多选择 ${requiredCount.value} 个号码`;return}selected.value=selected.value.includes(n)?selected.value.filter(x=>x!==n):[...selected.value,n].sort((a,b)=>rule.value.options.indexOf(a)-rule.value.options.indexOf(b))}
function toggleTail(n){selected.value=selected.value.includes(n)?selected.value.filter(x=>x!==n):[...selected.value,n].sort((a,b)=>a-b)}
function toggleCondition(key){conditionKeys.value=conditionKeys.value.includes(key)?conditionKeys.value.filter(k=>k!==key):[...conditionKeys.value,key]}
function toggleConditionMode(next){conditionMode.value=conditionMode.value===next?'union':next}
watch(()=>conditionMatch.value.excluded,excluded=>{const next={...temaAmounts.value};excluded.forEach(n=>delete next[n]);temaAmounts.value=next},{flush:'sync'})
function increment(value){try{temaAmounts.value=addAmount(temaAmounts.value,conditionMatch.value.matched,value);quickAmount.value=''}catch(e){message.value=e.message}}
async function loadConditions(){
  const own=++conditionGeneration
  try{const data=await api.get('/api/bets/quick/conditions?lotteryCode='+market.lotteryCode);if(own!==conditionGeneration)return
    if(data.year!==Number(market.issue?.current?.slice(0,4)||2026))throw new Error('当前年份的快捷条件未配置')
    if(conditionVersion&&conditionVersion!==data.ruleSetVersion){conditionKeys.value=[];message.value='快捷条件已更新，请重新确认选码'}
    conditionVersion=data.ruleSetVersion;conditions.value=data.items;conditionKeys.value=conditionKeys.value.filter(k=>data.items.some(x=>x.key===k));conditionError.value=''
  }catch(e){if(own===conditionGeneration){conditions.value=[];conditionKeys.value=[];conditionError.value=e.message}}
}
async function loadContext(){
  const own=++contextGeneration;context.value=null;contextError.value='';contextLoading.value=true
  try{const p=selectedSalesperson.value==='manager'?'':`&salespersonId=${encodeURIComponent(selectedSalesperson.value)}`;const data=await api.get(`/api/bets/play-context?playCode=${playCodes[activePlay.value]}${p}`);if(own===contextGeneration)context.value=data}
  catch(e){if(own===contextGeneration)contextError.value=e.message}finally{if(own===contextGeneration)contextLoading.value=false}
}
function draft(){
  const payload={salespersonId:selectedSalesperson.value==='manager'?null:selectedSalesperson.value,lotteryCode:market.lotteryCode,issueNumber:market.issue?.current,playCode:playCodes[activePlay.value],zodiacRevision:market.issue?.zodiacConfig?.revision}
  if(rule.value.combination)Object.assign(payload,{mode:mode.value==='drag'?'DRAG':'NORMAL',selected:mode.value==='normal'?selected.value.map(n=>selectionValue(n,rule.value.kind)):[],heads:mode.value==='drag'?heads.value.map(n=>selectionValue(n,rule.value.kind)):[],tails:mode.value==='drag'?tails.value.map(n=>selectionValue(n,rule.value.kind)):[],unitAmount:String(amount.value)})
  else payload.items=amountItems.value
  return payload
}
async function beginConfirm(){
  if(!ready.value)return
  const payload=JSON.parse(JSON.stringify(draft()))
  const values=rule.value.combination?[payload.unitAmount]:payload.items.map(x=>x.amount)
  if(values.some(v=>!/^\d{1,7}(?:\.\d{1,2})?$/.test(v)||Number(v)<=0)){message.value='金额须为正数，最多两位小数';return}
  confirmation.value={scope:submissionScope(),generation:submissionGeneration,payload:{...payload,requestId:createRequestId()},fingerprint:JSON.stringify(payload),play:activePlay.value,count:combinationCount.value,total:total.value,person:selectedPerson.value?.name,lottery:lotteryName.value,mode:mode.value,combination:rule.value.combination,preview:rule.value.combination?combinationPreview(activePlay.value,payload,context.value,market.issue?.zodiacConfig?.yearZodiac):null,path:rule.value.combination?'/api/bets/manual/combination':activeGroup.value==='特码'?'/api/bets/tema':'/api/bets/manual'}
  if(!rule.value.combination)await submit()
}
async function submit(){
  if(submitting.value||!confirmation.value)return
  const snapshot=confirmation.value
  if(!currentSubmission(snapshot)){confirmation.value=null;message.value='录单归属或期号已变化，请重新核对';return}
  submitting.value=true;message.value=''
  try{
    if(!await allowHongKong(snapshot.payload.lotteryCode)){if(currentSubmission(snapshot)&&!snapshot.combination)confirmation.value=null;return}
    if(!currentSubmission(snapshot))return
    if(recordingPaused.value){confirmation.value=null;message.value='全平台临时禁录，暂停提交新单';return}
    await api.post(snapshot.path,snapshot.payload,{headers:{'X-DFH-Submission-Intent':'confirmed'}})
    finish(snapshot)
  }catch(e){
    if(!currentSubmission(snapshot))return
    if(!e.status||e.status>=500){try{const receipt=await api.get(`/api/bets/manual/submissions/${snapshot.payload.requestId}`);if(!currentSubmission(snapshot))return;if(receipt.status==='RECORDED'){finish(snapshot);return}}catch(_){}if(currentSubmission(snapshot))message.value='提交结果尚未确认；请使用本次确认重试，避免重复录入'}
    else{message.value=e.message;if(!snapshot.combination||e.payload?.code==='BET_SUBMISSION_REMOVED')confirmation.value=null;if(['ISSUE_CHANGED','ISSUE_CLOSED','ZODIAC_CHANGED'].includes(e.payload?.code)){confirmation.value=null;await loadIssue().catch(()=>{})}if(e.payload?.code==='PLAY_DISABLED')await loadContext()}
  }finally{submitting.value=false}
}
function finish(snapshot){
  if(!currentSubmission(snapshot))return
  if(JSON.stringify(draft())===snapshot.fingerprint)reset()
  if(confirmation.value===snapshot)confirmation.value=null
  message.value=`已记录：${snapshot.person} · ${snapshot.lottery} ${snapshot.payload.issueNumber} · ${snapshot.count} 注 ${snapshot.total.toFixed(2)}`
  orderList.value?.load()
}
function quickRecorded(){publishBusinessRefresh();orderList.value?.load()}
async function loadPeople(){if(await loadSalespeople()){if(typeof route.query.salesperson==='string'&&!selectSalesperson(route.query.salesperson))selectSalesperson('manager')}}
function refresh(){loadContext();loadConditions()}
async function loadRecordingStatus(){
  const own=++recordingGeneration,accountId=identity.account?.id
  const current=()=>!disposed&&own===recordingGeneration&&accountId===identity.account?.id
  try{const data=await api.get('/api/system/recording-status');if(!current())return;if(data&&typeof data.blocked==='boolean'){recordingStatus.value={blocked:data.blocked,blockedUntil:data.blockedUntil||null,message:data.message||'',remainingSeconds:Number(data.remainingSeconds)||0};recordingError.value='';recordingLoaded.value=true}else recordingError.value='录单状态响应无效，已暂停录单'}
  catch(e){if(!current()||e.status===401)return;recordingError.value=e.message||'录单状态暂时无法确认，已暂停录单'}
}
function refreshStatus(){loadConditions();loadRecordingStatus()}
watch(()=>route.query.salesperson,loadPeople)
watch(submissionScope,()=>{submissionGeneration++;cancelHongKong();confirmation.value=null;message.value=''},{flush:'sync'})
watch(()=>identity.account?.id,()=>{resetCombination();resetTema();conditionVersion=null;recordingLoaded.value=false;recordingError.value='';loadConditions();loadRecordingStatus()},{flush:'sync'})
watch([activePlay,selectedSalesperson,()=>identity.account?.id],loadContext,{immediate:true,flush:'sync'})
watch([()=>market.lotteryCode,selectedSalesperson],()=>{resetCombination();resetTema();message.value=''})
watch(()=>market.issue?.current,(next,previous)=>{if(next&&previous&&next!==previous){resetCombination();resetTema();message.value='当前期已变化，录入区已清空'}if(next)loadConditions()})
watch(()=>market.issue?.zodiacConfig?.revision,(next,previous)=>{if(previous!==undefined&&next!==previous){confirmation.value=null;loadConditions();message.value='年度生肖配置已更新，请核对当前选择和金额'}})
onMounted(()=>{loadPeople();loadConditions();loadRecordingStatus();recordingTimer=setInterval(loadRecordingStatus,15000);window.addEventListener('dfh:refresh',refresh);window.addEventListener('focus',refreshStatus);window.addEventListener('online',refreshStatus)})
onUnmounted(()=>{disposed=true;submissionGeneration++;contextGeneration++;conditionGeneration++;recordingGeneration++;clearInterval(recordingTimer);window.removeEventListener('dfh:refresh',refresh);window.removeEventListener('focus',refreshStatus);window.removeEventListener('online',refreshStatus)})
</script>

<template>
  <div class="sales-page intake-workbench" :class="{'tema-workspace':activeGroup==='特码','tail-workspace':activeGroup==='尾数连'}">
    <SalesSidebar />
    <section class="sales-workspace">
      <div class="play-tabs panel" aria-label="选择玩法"><button v-for="tab in tabs" :key="tab" :class="{active:activeGroup===tab}" @click="setGroup(tab)">{{ tab }}</button></div>
      <div v-if="!rule.combination&&playGroups[activeGroup].length>1" class="play-subtabs panel"><button v-for="play in playGroups[activeGroup]" :key="play" :class="{active:activePlay===play}" @click="setPlay(play)">{{ play }}</button></div>
      <section v-if="activeGroup==='特码'" class="params panel"><div class="intake-params-heading"><i aria-hidden="true">⇄</i><div><b>{{ activePlay }}参数</b><small>当前业务员玩法配置</small></div></div><div class="intake-params-metrics"><span><small>赔率</small> <strong>{{ context?.oddsA??'—' }}<template v-if="context?.oddsB!=null"> / {{ context.oddsB }}</template></strong></span><span><small>返水</small> <strong>{{ rebateDisplay }}</strong></span><span><small>占成</small> <strong>{{ context?.shareRate??'—' }}%</strong></span></div><div class="intake-table-zoom"><span>表格缩放</span><button class="icon-button" aria-label="缩小表格" :disabled="tableScale<=80" @click="tableScale-=10">−</button><button class="text-button" aria-label="恢复表格默认比例" @click="tableScale=100">{{ tableScale }}%</button><button class="icon-button" aria-label="放大表格" :disabled="tableScale>=120" @click="tableScale+=10">＋</button></div><button class="button button-light intake-entry-toggle" aria-controls="sales-number-entry" :aria-expanded="pickerVisible" @click="pickerVisible=!pickerVisible">{{ pickerVisible?'⌃ 收起选号区':'⌄ 展开选号区' }}</button></section>
      <p v-if="recordingPaused||recordingError||contextLoading||contextError||context?.allowed===false||market.issue?.status!=='OPEN'" class="inline-notice" role="status">{{ recordingError||(!recordingLoaded?'正在读取全平台录单状态…':recordingBlocked?`${recordingStatus.message||'全平台临时禁录'}${recordingStatus.remainingSeconds>0?`（预计 ${recordingStatus.remainingSeconds} 秒后恢复）`:''}`:contextLoading?'读取玩法配置…':contextError||(context?.allowed===false?'当前业务员不允许录入该玩法':market.issue?'当前期已关盘，暂停录单':'正在读取当前期…')) }}</p>
      <div class="sales-results-scroll" role="region" aria-label="号码金额、快捷条件、快捷统计和统计明细，可上下滚动" tabindex="0">
      <div id="sales-number-entry" v-show="pickerVisible||activeGroup!=='特码'" class="entry-area">
        <div v-if="activeGroup==='特码'" class="number-entry-layout" :class="{'with-conditions':activeGroup==='特码'}">
          <section class="picker-card panel"><header class="card-heading"><b class="heading-icon">#</b><div><b>号码金额</b><small>直接为号码填写下注金额</small></div><span>{{ activeGroup==='特码'&&conditionMode==='complement'?`保留 ${conditionMatch.matched.length} · 杀掉 ${conditionMatch.excluded.length}`:`已填 ${amountItems.length} / 49` }}</span></header><div class="number-amount-columns"><div v-for="(column,i) in numberColumns" :key="i"><label v-for="n in column" :key="n"><span class="pick-circle" :style="{background:waveColor(n)}">{{ String(n).padStart(2,'0') }}</span><input v-model="amounts[n]" :class="{highlighted:activeGroup==='特码'&&conditionMatch.matched.includes(n)}" :disabled="activeGroup==='特码'&&conditionMatch.excluded.includes(n)" type="number" min="0" step="0.01" :aria-label="`号码 ${n} 金额`" /></label></div></div></section>
          <section v-if="activeGroup==='特码'" class="picker-card panel quick-conditions"><header class="card-heading"><div><b>⌁ 快捷条件</b><small>条件可以叠加组合选择</small></div><span>{{ conditionKeys.length }} 项已选</span></header><p v-if="conditionError" role="alert">{{ conditionError }} <button class="text-button" @click="loadConditions">重新加载</button></p><div class="condition-group" aria-label="快捷条件"><button v-for="item in conditions" :key="item.key" :data-quick="item.key" :data-category="item.category" :class="{active:conditionKeys.includes(item.key)}" @click="toggleCondition(item.key)">{{ item.label }}</button></div></section>
        </div>
        <TailCombinationEntry v-else-if="activeGroup==='尾数连'" v-model:amount="amount" :play="activePlay" :plays="playGroups[activeGroup]" :size="requiredCount" :mode="mode" :selected="selected" :heads="heads" :tails="tails" :context="context" :count="combinationCount" :total="total" :ready="Boolean(ready)" :busy="submitting" @play="setPlay" @mode="toggleMode" @toggle="toggleTail" @move="moveTo" @submit="beginConfirm" @reset="reset" />
        <CombinationEntry v-else-if="rule.combination" v-model:amount="amount" :group="activeGroup" :play="activePlay" :plays="playGroups[activeGroup]" :size="requiredCount" :mode="mode" :selected="selected" :heads="heads" :tails="tails" :context="context" :count="combinationCount" :ready="Boolean(ready)&&(rule.kind!=='zodiac'||Boolean(market.issue?.zodiacConfig?.yearZodiac))" :busy="submitting" :year-zodiac="market.issue?.zodiacConfig?.yearZodiac" @play="setPlay" @mode="toggleMode" @toggle="toggleCombination" @move="moveTo" @submit="beginConfirm" @reset="reset" />
        <DirectAmountEntry v-else v-model:amounts="manualAmounts" :play="activePlay" :context="context" :year-zodiac="market.issue?.zodiacConfig?.yearZodiac" :ready="Boolean(ready)" :busy="submitting" @submit="beginConfirm" @reset="reset" />
        <section v-if="activeGroup==='特码'" class="order-toolbar panel"><button class="button button-primary" :disabled="!ready" @click="beginConfirm">下注</button><button class="button button-light" @click="reset">重置</button><template v-if="rule.combination"><small>单注金额：</small><input v-model="amount" aria-label="单注金额" type="number" placeholder="输入金额" min="0" step="0.01" /></template><template v-else-if="activeGroup==='特码'"><small>快选金额：</small><input v-model="quickAmount" aria-label="快选金额" type="number" min="0" step="0.01" @keyup.enter="increment(quickAmount)" /><button v-for="n in [10,50,100,200]" :key="n" class="quick-amount" @click="increment(n)">+{{ n }}</button><button class="quick-action" :class="{active:conditionMode==='intersection'}" title="同类条件取并集，不同类别取交集" @click="toggleConditionMode('intersection')">挑码{{ conditionMode==='intersection'?'✓':'' }}</button><button class="quick-action danger" :class="{active:conditionMode==='complement'}" title="排除命中任意已选条件的号码" @click="toggleConditionMode('complement')">杀码{{ conditionMode==='complement'?`✓ ${conditionMatch.excluded.length}`:'' }}</button></template><small>合计 {{ combinationCount }} 注 · {{ total.toFixed(2) }}</small></section>
      </div>
      <QuickEntry :confirm-hong-kong="allowHongKong" :salesperson-id="selectedSalesperson" :fallback-play-code="playCodes[activePlay]" :fallback-play-name="activePlay" :recording-paused="recordingPaused" @recorded="quickRecorded" @clipboard-started="pickerVisible=false" @draft-change="quickDraft=$event" />
      <p v-if="message" class="inline-notice" role="status">{{ message }}</p>
      <div v-if="confirmation&&!confirmation.combination&&!submitting" class="inline-notice manual-recovery" role="status">原请求：{{confirmation.play}} · {{confirmation.count}} 注 {{confirmation.total.toFixed(2)}} 元。<button class="text-button" @click="submit">重试本次下注</button></div>
      <OrderList ref="orderList" :salesperson-id="selectedSalesperson" :people="salespeople" :scale="tableScale" :intake-paused="Boolean(intakePaused)" :viewport-scrollbar="activeGroup==='特码'" :viewport-scope="activePlay" compact />
      </div>
    </section>
    <CombinationConfirmDialog v-if="confirmation?.combination" :snapshot="confirmation" :busy="submitting" :message="message" @close="confirmation=null" @submit="submit" />
    <HongKongIntakeWarning v-if="hongKongWarningOpen" @accept="acceptHongKong" @cancel="declineHongKong" />

  </div>
</template>

