<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,nextTick,onBeforeUnmount,onMounted,ref} from 'vue'
import {api} from '../api'
import {centsLabel} from '../domain/referenceSettlement'
import AdminSettlementReviews from './AdminSettlementReviews.vue'
const props=defineProps({market:String,issue:String,action:String}),emit=defineEmits(['close','changed'])
const policy=ref(null),mode=ref(''),task=ref(null),error=ref(''),busy=ref(false),reviewPending=ref(false),loading=ref(true),uncertain=ref(false),dialog=ref(null),closeButton=ref(null),started=ref(false),reviewOpen=ref(false),policyOpen=ref(false)
const active=computed(()=>['QUEUED','RUNNING'].includes(task.value?.status)),title=computed(()=>props.action==='UNDO'?'撤销整期结算':'整期结算')
const labels={QUEUED:'排队中',RUNNING:'正在结算',COMPLETED:'已完成',REVIEW_WAIT:'待复核',FAILED:'执行失败',UNDONE:'已撤销'}
const complete=computed(()=>['COMPLETED','UNDONE'].includes(task.value?.status)),hasOperation=computed(()=>!!task.value||started.value)
const progress=computed(()=>complete.value?100:task.value?.total>0?Math.min(99,Math.floor(task.value.completed*100/task.value.total)):undefined)
const operationTitle=computed(()=>busy.value&&started.value?'正在提交任务':task.value?.status==='UNDONE'?'上次结算已撤销':complete.value?props.action==='UNDO'?'撤销完成':'结算完成':task.value?.status==='REVIEW_WAIT'?'等待原单复核':task.value?.status==='FAILED'?'任务已暂停':task.value?props.action==='UNDO'?'正在撤销结算':'正在结算':uncertain.value?'正在核对任务状态':hasOperation.value?'正在提交任务':title.value)
const operationNote=computed(()=>task.value?.status==='UNDONE'?'上次结算已撤销，可重新确认结算。':complete.value?'已按服务器完成状态确认。':task.value?.status==='REVIEW_WAIT'?'原单需要复核，本期尚未提交任何结算。处理复核后可继续结算。':active.value?'进度只统计服务器已提交的处理结果。返回列表后任务仍会继续，可再次查看进度。':uncertain.value?'请重新读取进度，确认提交结果后再操作。':task.value?'当前任务未在运行，可返回列表查看。':'提交将读取已保存七球及原单配置，更新本期各账号订单与业务汇总。')
const canSubmit=computed(()=>!busy.value&&!reviewPending.value&&!loading.value&&!active.value&&!uncertain.value&&!!policy.value?.configured&&task.value?.status!=='COMPLETED')
let controller,timer,disposed=false,sequence=0,trigger,triggerScope,overflow,announced=false
const submissionKey=createRequestId()
const url=path=>`/api/admin/lottery/${path}?lotteryCode=${props.market}`
function validTask(t){
 if(!t||typeof t.id!=='string'||t.lotteryCode!==(props.market==='HONG_KONG'?'HONGKONG':props.market)||t.issueNumber!==props.issue||t.action!==props.action||!Object.hasOwn(labels,t.status)||!Number.isSafeInteger(t.generation)||t.generation<1||!Number.isSafeInteger(t.total)||!Number.isSafeInteger(t.completed)||t.completed<0||t.completed>t.total||t.status==='COMPLETED'&&t.completed!==t.total)throw Error('结算任务回执无效，请重新读取')
 return t
}
async function request(run){controller=new AbortController();const own=controller,timeout=setTimeout(()=>own.abort(),10000);try{return await run(own.signal)}finally{clearTimeout(timeout)}}
function schedule(){clearTimeout(timer);if(!disposed&&active.value)timer=setTimeout(read,1500)}
async function read(){
 const own=++sequence;error.value='';loading.value=!task.value
 try{
  const [p,operations]=await request(signal=>Promise.all([api.get(url('settlement-policy'),{signal}),api.get(url('operations'),{signal})]))
  if(disposed||own!==sequence)return
  if(!p||p.lotteryCode!==(props.market==='HONG_KONG'?'HONGKONG':props.market)||!Number.isSafeInteger(p.revision)||typeof p.configured!=='boolean'||!Array.isArray(operations))throw Error('结算策略回执无效')
  policy.value=p;if(!mode.value)mode.value=p.oddsMode||''
  const issueOperations=operations.filter(t=>t.issueNumber===props.issue),generation=Math.max(0,...issueOperations.map(t=>Number.isSafeInteger(t.generation)?t.generation:0))
  const found=issueOperations.find(t=>t.action===props.action&&t.generation===generation)
  if(found){const detail=await request(signal=>api.get(url('operations/'+encodeURIComponent(found.id)),{signal}));if(disposed||own!==sequence)return;task.value=validTask(detail);if(task.value.status==='COMPLETED'&&!announced){announced=true;emit('changed')}}
  uncertain.value=false
 }catch(e){if(!disposed&&own===sequence){error.value=e.name==='AbortError'?'读取超时，任务可能仍在执行，请重新读取':e.message;uncertain.value=true}}
 finally{if(!disposed&&own===sequence){loading.value=false;schedule()}}
}
async function savePolicy(){
 if(busy.value||!policy.value||!['GROSS','NET'].includes(mode.value))return
 busy.value=true;error.value=''
 try{await request(signal=>api.put(url('settlement-policy'),{expectedRevision:policy.value.revision,modelVersion:policy.value.modelVersion,oddsMode:mode.value},{signal}));if(!disposed)await read()}
 catch(e){if(!disposed){error.value=e.message;uncertain.value=true}}
 finally{if(!disposed)busy.value=false}
}
async function submit(){
 if(!canSubmit.value)return;busy.value=true;started.value=true;reviewOpen.value=false;policyOpen.value=false;error.value=''
 try{const result=await request(signal=>api.post(url(`issues/${props.issue}/${props.action==='UNDO'?'undo-task':'settle-task'}`),{},{signal,headers:{'Idempotency-Key':submissionKey}}));if(disposed)return;task.value=validTask(result);schedule()}
 catch(e){if(!disposed){error.value=e.name==='AbortError'?'提交结果尚未确认，请先重新读取任务状态':e.message;uncertain.value=!e.status||e.status>=500}}
 finally{if(!disposed)busy.value=false}
}
function close(){if(!busy.value)emit('close')}
function keys(e){if(e.key==='Escape'){e.preventDefault();close();return}if(e.key!=='Tab')return;const nodes=[...dialog.value.querySelectorAll('button:not([disabled]),select:not([disabled]),textarea:not([disabled]),input:not([disabled])')].filter(n=>n.getClientRects().length);if(e.shiftKey&&document.activeElement===nodes[0]){e.preventDefault();nodes.at(-1)?.focus()}else if(!e.shiftKey&&document.activeElement===nodes.at(-1)){e.preventDefault();nodes[0]?.focus()}}
onMounted(async()=>{trigger=document.activeElement;triggerScope=trigger?.closest('.dfh-lottery-manual');overflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();dialog.value?.showModal();closeButton.value?.focus();read()})
onBeforeUnmount(()=>{disposed=true;sequence++;clearTimeout(timer);controller?.abort();dialog.value?.close();document.body.style.overflow=overflow;nextTick(()=>{const replacement=[...(triggerScope?.querySelectorAll(`[data-issue="${props.issue}"] button`)||[])].find(button=>!button.disabled&&['结算','撤销结算'].includes(button.textContent.trim()));(trigger?.isConnected&&!trigger.disabled?trigger:replacement)?.focus()})})
</script>
<template>
 <Teleport to="body"><dialog ref="dialog" class="dfh-issue-operation operation-mask issue-settlement-mask" :aria-label="title" @click.self="close" @cancel.prevent="close" @keydown="keys"><section class="operation-panel issue-settlement-dialog" :class="{'is-complete':complete,'is-undo':action==='UNDO'&&!complete,'is-review':reviewOpen}" :aria-busy="busy||active">
 <header class="operation-heading"><span class="operation-icon" aria-hidden="true">{{complete?'✓':'↻'}}</span><div><small>开奖管理 / {{action==='UNDO'?'撤销结算':'结算'}}</small><h2>{{operationTitle}}</h2></div><button ref="closeButton" class="operation-close" :disabled="busy" aria-label="关闭操作进度" @click="close">×</button></header>
 <div class="operation-target"><span class="operation-region">{{market==='MACAU'?'澳':'港'}}</span><div><small>{{market==='MACAU'?'澳门':'香港'}} · 操作期号</small><strong>{{issue}} <span>期</span></strong></div></div>
 <p v-if="loading&&!hasOperation" role="status">正在读取策略与任务…</p>
 <template v-if="policy&&(!hasOperation||policyOpen)"><p class="issue-settlement-note">使用本地参考规则及原单快照，充值钱包不参与。请明确赔率口径后确认。</p><section class="issue-policy"><h3>结算策略</h3><label>本期赔率口径<select v-model="mode" aria-label="整期赔率口径" :disabled="busy||active||action==='UNDO'"><option value="">请选择</option><option value="GROSS">含本金</option><option value="NET">净利润，另返本金</option></select></label><p>返水按有效本金；占成按收单方净额分配。</p><button v-if="action!=='UNDO'" :disabled="busy||active||!mode" @click="savePolicy">保存结算策略</button><small>{{policy.configured?`已保存：${policy.oddsMode==='GROSS'?'含本金':'净利润'} · 版本 ${policy.revision}`:'尚未配置，不能提交结算'}}</small></section></template>
 <section v-if="hasOperation" class="operation-progress issue-operation" :data-status="task?.status||'UNKNOWN'" role="status" aria-live="polite"><strong>{{progress===undefined?'正在确认服务器进度':`${progress}%`}}</strong><progress :value="progress" max="100" :aria-label="action==='UNDO'?'撤销进度':'结算进度'" /><p v-if="task">已处理 {{task.completed.toLocaleString('zh-CN')}} 张原单 · 当前共 {{task.total.toLocaleString('zh-CN')}} 张</p><p v-else>任务是否已提交成功，以服务器返回为准。</p></section>
 <p v-if="task?.status==='REVIEW_WAIT'" class="operation-warning">还有 {{task.reviewCount}} 张原单待复核，整期尚未完成。<button :disabled="busy" @click="reviewOpen=!reviewOpen">{{reviewOpen?'收起待复核单':'查看并处理待复核单 →'}}</button></p>
 <p v-if="task?.error" class="operation-warning">{{task.error}}</p><p v-if="error" role="alert" class="operation-warning">{{error}} <button :disabled="busy||loading" @click="read">重新读取进度</button></p>
 <p class="operation-note">{{operationNote}}</p>
 <p v-if="task&&!active&&!complete&&action!=='UNDO'" class="operation-warning"><button :disabled="busy" @click="policyOpen=!policyOpen">{{policyOpen?'收起策略设置':'调整结算策略'}}</button></p>
 <AdminSettlementReviews v-if="task?.status==='REVIEW_WAIT'&&reviewOpen" :market="market" :issue="issue" @busy="busy=$event" @pending="reviewPending=$event" @changed="read" />
 <details v-if="task?.accountTotals&&Object.keys(task.accountTotals).length" class="operation-totals"><summary>查看账号结算汇总</summary><p>本地参考规则；{{task.policy.oddsMode==='GROSS'?'含本金':'净利润'}}；以下为已保存结果。</p><div class="issue-total-scroll"><table><thead><tr><th>账号</th><th>本金</th><th>派奖</th><th>返水</th><th>玩家净额</th><th>收单方净额</th></tr></thead><tbody><tr v-for="(totals,owner) in task.accountTotals" :key="owner"><td>{{owner}}</td><td>{{centsLabel(totals.stakeCents)}}</td><td>{{centsLabel(totals.payoutCents)}}</td><td>{{centsLabel(totals.rebateCents)}}</td><td>{{centsLabel(totals.playerNetCents)}}</td><td>{{centsLabel(totals.operatorNetCents)}}</td></tr></tbody></table></div></details>
 <p v-if="!hasOperation&&action==='UNDO'" class="operation-description">撤销恢复原单并保留结算记录；结算后内容已变化时拒绝覆盖。</p>
 <footer><button :disabled="busy" @click="close">{{hasOperation?complete?'知道了':'返回列表':'关闭'}}</button><button v-if="(!complete||task?.status==='UNDONE'&&action==='SETTLE')&&!active&&!busy&&!uncertain" class="primary" :disabled="!canSubmit" @click="submit">{{task?.status==='UNDONE'?'确认重新结算':task&&['FAILED','REVIEW_WAIT'].includes(task.status)?action==='UNDO'?'继续撤销':'继续结算':action==='UNDO'?'确认撤销结算':'确认整期结算'}}</button></footer>
 </section></dialog></Teleport>
</template>
<style src="../issue-settlement-progress.generated.css"></style>
<style scoped>
.dfh-issue-operation{font-family:Inter,-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;font-size:12px;line-height:normal}.issue-policy{border:1px solid #dfe7f1;padding:14px;border-radius:10px;margin-bottom:14px}.issue-policy h3{font-size:15px;margin:0 0 10px}.issue-policy label{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.issue-policy select{height:34px;border:1px solid #dbe4f0;border-radius:6px;padding:0 10px;max-width:100%;background:#fff}.issue-policy p,.issue-policy small{font-size:12px;color:#7c899b}.issue-policy button{border:1px solid #dce4f0;border-radius:7px;background:#fff;padding:7px 12px;color:#476689;cursor:pointer}.issue-policy small{display:block;margin-top:10px}.issue-settlement-note{background:#fff8e7;color:#806324;border-radius:8px;padding:12px;line-height:1.7}.operation-panel.is-review{width:min(1000px,100%)}.operation-totals{margin-top:16px;color:#687d94;font-size:12px}.operation-totals summary{cursor:pointer;color:#246fc5}.operation-totals p{line-height:1.7}.issue-total-scroll{overflow:auto}.issue-total-scroll table{width:100%;border-collapse:collapse;white-space:nowrap}.issue-total-scroll td,.issue-total-scroll th{padding:9px;text-align:left;border-bottom:1px solid #e5ebf3}.issue-total-scroll th{font-size:12px;color:#78889c}.operation-progress{font-variant-numeric:tabular-nums}
</style>
