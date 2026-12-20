<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,nextTick,onBeforeUnmount,onMounted,reactive,ref,watch} from 'vue'
import {api} from '../api'
import {securityBoundedRead} from '../domain/adminSecurity'
import {lotteryCurrent,lotteryList,lotterySettings,lotteryNext,lotteryRow,lotteryTime,lotteryInput,lotteryIso} from '../domain/lotteryManual'
import {sourceListing} from '../domain/lotterySources'
import {collectedDraw} from '../domain/drawAutofill'
import {deletionEntry} from '../domain/issueDeletion'
import '../admin-lottery-manual.css'
import AdminOpeningTimes from './AdminOpeningTimes.vue'
import AdminIssueSettlement from './AdminIssueSettlement.vue'
import AdminIssueDeletion from './AdminIssueDeletion.vue'
import AdminDeletionTasks from './AdminDeletionTasks.vue'
const settlementDialog=ref(null)
const deletionDialog=ref(null)
const deletionTasks=ref(null)
function closeDeletion(job){deletionTasks.value?.close(job);deletionDialog.value=null}
const props=defineProps({sessionKey:String}),emit=defineEmits(['session-expired','busy-change','open-source'])
watch(()=>props.sessionKey,()=>{settlementDialog.value=null;deletionDialog.value=null})
const market=ref('MACAU'),page=ref(1),current=ref(null),listing=ref(null),settings=ref(null),sources=ref(null),loading=ref(false),busy=ref(false),error=ref(''),notice=ref(''),dialog=ref(null),operation=ref(null),target=ref(null),prepared=ref(null),writeError=ref(''),writeState=ref('ready')
const draft=reactive({issueNumber:'',openAt:'',drawAt:'',numbers:Array(7).fill('')}),schedule=reactive({openTime:'',drawTime:''}),name=computed(()=>market.value==='MACAU'?'澳门':'香港'),canManage=computed(()=>settings.value?.canManage),pageCount=computed(()=>Math.max(1,Math.ceil((listing.value?.total||0)/20)))
const fillLoading=ref(false),fillMessage=ref('')
watch(market,()=>{settlementDialog.value=null;deletionDialog.value=null})
const scheduleBaseline=ref(JSON.stringify({openTime:'',drawTime:''})),scheduleRevision=ref(0),scheduleDirty=computed(()=>JSON.stringify(schedule)!==scheduleBaseline.value)
const syncMessage=computed(()=>{const s=settings.value?.syncStatus;if(!settings.value?.autoMode)return '外部同步已停止';if(!s?.workerAlive)return '自动采集进程未运行';return ({RUNNING:'正在读取开奖数据',ERROR:'同步失败，请查看来源记录',WAITING:'等待首次同步',IDLE:'自动同步运行中'})[s.state]||'等待同步'})
function resetSchedule(){if(!settings.value)return;Object.assign(schedule,{openTime:settings.value.openTime,drawTime:settings.value.drawTime});scheduleBaseline.value=JSON.stringify(schedule);scheduleRevision.value=settings.value.revision}
let disposed=false,epoch=0,sequence=0,reader,writer,timer,requestId='',pending=null,baseline=''
let fillReader,fillSequence=0,editGeneration=0
function cancelFill(){fillSequence++;fillReader?.cancel();fillLoading.value=false}
function edited(){editGeneration++;if(fillLoading.value){cancelFill();fillMessage.value='已保留手工输入；需要时可重新读取本期采集结果'}}
const dirty=computed(()=>!!operation.value && JSON.stringify(draft)!==baseline)
const url=(path,query='')=>'/api/admin/lottery/'+path+'?lotteryCode='+market.value+(query?'&'+query:'')
function setBusy(value){busy.value=value;emit('busy-change',value)}
function failure(e){error.value=e.message||'读取失败';if(e.status===401||e.status===403){epoch++;reader?.cancel();writer?.cancel();current.value=null;listing.value=null;settings.value=null;sources.value=null;dialog.value?.close();operation.value=null;if(e.status===401)emit('session-expired')}}
function scheduleRefresh(){clearTimeout(timer);if(!disposed && !operation.value && !document.hidden)timer=setTimeout(refresh,5000)}
async function refresh(){
 if(busy.value)return;reader?.cancel();const own=epoch,id=++sequence,code=market.value,wanted=page.value;loading.value=true;error.value=''
 reader=securityBoundedRead(async signal=>{const data=await Promise.all([api.get(url('current'),{signal}),api.get(url('issues','page='+wanted+'&pageSize=20'),{signal}),api.get('/api/admin/lottery/settings/'+code,{signal}),api.get('/api/admin/lottery/sources?lotteryCode='+code,{signal})]);return [lotteryCurrent(data[0],code),lotteryList(data[1],code),lotterySettings(data[2],code),sourceListing(data[3],code)]},10000)
 try{const values=await reader.promise;if(disposed||own!==epoch||id!==sequence)return;const keepSchedule=scheduleDirty.value;[current.value,listing.value,settings.value,sources.value]=values;if(!keepSchedule)resetSchedule()}
 catch(e){if(!disposed && own===epoch && id===sequence)failure(e)}finally{if(!disposed && own===epoch && id===sequence){loading.value=false;scheduleRefresh()}}
}
function canLeave(){return !busy.value && ((!dirty.value && !scheduleDirty.value)||window.confirm('开奖编辑尚未保存，确定离开？'))}
function close(){if(!canLeave())return;cancelFill();epoch++;writer?.cancel();dialog.value?.close();operation.value=null;pending=null;writeError.value='';writeState.value='ready';scheduleRefresh()}
async function choose(code){if(code===market.value||!canLeave())return;epoch++;reader?.cancel();market.value=code;page.value=1;Object.assign(schedule,{openTime:'',drawTime:''});scheduleBaseline.value=JSON.stringify(schedule);current.value=null;listing.value=null;settings.value=null;sources.value=null;notice.value='';await refresh()}
function setDraft(row){Object.assign(draft,{issueNumber:row?.issueNumber||'',openAt:lotteryInput(row?.openAt),drawAt:lotteryInput(row?.drawAt),numbers:row?.winningNumbers?.length?row.winningNumbers.map(b=>String(b.number)):Array(7).fill('')});baseline=JSON.stringify(draft)}
async function show(kind,row=null){if(busy.value||loading.value||!canManage.value||error.value)return;cancelFill();fillMessage.value='';clearTimeout(timer);reader?.cancel();operation.value=kind;target.value=row;prepared.value=null;writeError.value='';writeState.value='ready';pending=null;requestId=createRequestId();setDraft(row);await nextTick();dialog.value.showModal();if(kind==='next')await prepare();else if(kind==='edit'){if(row.winningNumbers.length===7)fillMessage.value='已填写该期已保存的开奖结果，请核对后保存';else void fillCollected()}}
async function fillCollected(){
 if(busy.value||operation.value!=='edit'||writeState.value!=='ready'||pending)return
 if(draft.numbers.some(value=>String(value).trim())){fillMessage.value='已有号码，已保留当前输入；清空七个号码后可重新读取';return}
 cancelFill();const id=fillSequence,own=epoch,edits=editGeneration,code=market.value,issue=target.value.issueNumber,fingerprint=JSON.stringify(draft),wanted=page.value
 fillLoading.value=true;fillMessage.value='正在读取本期已采集的开奖结果…'
 fillReader=securityBoundedRead(async signal=>{const [list,source]=await Promise.all([api.get('/api/admin/lottery/issues?lotteryCode='+code+'&page='+wanted+'&pageSize=20',{signal}),api.get('/api/admin/lottery/sources?lotteryCode='+code,{signal})]);return {list:lotteryList(list,code),source:sourceListing(source,code)}},10000)
 try{
  const result=await fillReader.promise
  if(disposed||own!==epoch||id!==fillSequence||edits!==editGeneration||operation.value!=='edit'||market.value!==code||target.value?.issueNumber!==issue||JSON.stringify(draft)!==fingerprint)return
  const row=result.list.items.find(value=>value.issueNumber===issue)
  if(!row||row.deletionFenced||row.status==='SETTLED'){fillMessage.value='本期状态已变化，请关闭后重新读取核对';writeState.value='conflict';return}
  const collected=collectedDraw(row,result.source)
  if(!collected){fillMessage.value='尚未采集到本期完整开奖结果；不会使用上一期号码。可稍后重新读取或手工填写';return}
  target.value=row;setDraft(row);draft.numbers=collected.numbers;fillMessage.value='已自动填写 '+issue+' 期 · '+collected.source+'，请核对后保存'
 }catch(e){if(!disposed&&own===epoch&&id===fillSequence){fillMessage.value='本期采集结果读取失败：'+e.message;if(e.status===401||e.status===403){cancelFill();failure(e)}}}
 finally{if(id===fillSequence)fillLoading.value=false}
}
async function prepare(){
 const own=epoch;setBusy(true);writer=securityBoundedRead(signal=>api.get(url('next-opening'),{signal}),10000)
 try{const value=lotteryNext(await writer.promise,market.value);if(disposed||own!==epoch)return;prepared.value=value;Object.assign(draft,{issueNumber:value.issueNumber,drawAt:lotteryInput(value.drawAt)});baseline=JSON.stringify(draft)}catch(e){if(!disposed && own===epoch){writeError.value=e.message;failure(e)}}finally{if(!disposed)setBusy(false)}
}
async function review(){
 if(busy.value)return;cancelFill();fillMessage.value='';const kind=operation.value,issue=target.value?.issueNumber;await refresh();if(error.value)return
 writeError.value='';writeState.value='ready';pending=null;requestId=createRequestId()
 if(kind==='next')await prepare();else {const row=listing.value?.items.find(r=>r.issueNumber===issue);if(!row){writeError.value='该期不在当前页，请关闭后重新查找';writeState.value='conflict';return}target.value=row;setDraft(row)}
}
async function save(){
 if(busy.value||fillLoading.value||writeState.value==='conflict'||(operation.value==='next'&&!prepared.value))return;cancelFill();const own=epoch,kind=operation.value;let submitted=false
 try{
  if(!pending){
   if(kind==='edit'){const numbers=draft.numbers.filter(v=>String(v).trim()!=='');if(![0,7].includes(numbers.length))throw Error('开奖号码请全部填写或全部留空');pending={path:url('issues/'+target.value.issueNumber),method:'put',data:{openAt:lotteryIso(draft.openAt),drawAt:lotteryIso(draft.drawAt),numbers,expectedRevision:target.value.revision,requestId}}}
   else if(kind==='current')pending={path:url('issues/'+target.value.issueNumber+'/current'),method:'put',data:{expectedRevision:target.value.revision,requestId}}
   else pending={path:url('next-opening'),method:'post',data:{issueNumber:draft.issueNumber,drawAt:lotteryIso(draft.drawAt),expectedCurrentIssue:prepared.value.currentIssueNumber,expectedRevision:prepared.value.revision,requestId}}
  }
  setBusy(true);writeError.value='';submitted=true;writer=securityBoundedRead(signal=>api[pending.method](pending.path,pending.data,{signal}),10000);lotteryRow(await writer.promise);if(disposed||own!==epoch)return
  dialog.value.close();operation.value=null;pending=null;writeState.value='ready';notice.value=kind==='next'?'新期已安排，将按账户个人时间开盘':kind==='current'?'已更新本期':'开奖结果与时间已保存';setBusy(false);await refresh()
 }catch(e){if(!disposed && own===epoch){writeError.value=e.message||'保存失败';if(e.status===401||e.status===403)failure(e);writeState.value=e.status===409?'conflict':submitted&&(!e.status||e.status>=500)?'uncertain':'ready';if(writeState.value==='ready')pending=null}}
 finally{if(!disposed)setBusy(false)}
}
async function saveSettings(mode=null){
 if(busy.value||!canManage.value)return;const own=epoch,modeChange=typeof mode==='boolean',value=settings.value
 const payload={autoMode:modeChange?mode:value.autoMode,openTime:modeChange?value.openTime:schedule.openTime,drawTime:modeChange?value.drawTime:schedule.drawTime,expectedRevision:modeChange?value.revision:scheduleRevision.value,requestId:createRequestId()}
 setBusy(true);error.value='';writer=securityBoundedRead(signal=>api.put('/api/admin/lottery/settings/'+market.value,payload,{signal}),10000)
 try{const saved=lotterySettings(await writer.promise,market.value);if(disposed||own!==epoch)return;if(!modeChange){scheduleBaseline.value=JSON.stringify(schedule);scheduleRevision.value=saved.revision}notice.value=modeChange?(saved.autoMode?'自动模式已启用，将恢复外部期号及结果同步':'手动模式已启用，外部同步已停止'):'开盘基准与开奖时间已保存';setBusy(false);await refresh()}catch(e){if(!disposed && own===epoch){failure(e);if(!e.status||e.status>=500)error.value+=' · 保存未确认，请刷新核对'}}finally{if(!disposed)setBusy(false)}
}
function issueState(row){return row.deletionState==='COMPLETED'?'已清理':row.deletionState==='FAILED'?'清理待继续':row.deletionFenced?'清理中':row.status==='OPEN'?'开盘':row.status==='CLOSED'?'关盘':'已结算'}
function flip(delta){if(busy.value||loading.value)return;page.value+=delta;listing.value=null;refresh()}
function visible(){if(!document.hidden&&!operation.value)refresh()}
watch(()=>props.sessionKey,()=>{cancelFill();epoch++;reader?.cancel();writer?.cancel();dialog.value?.close();operation.value=null;setBusy(false);current.value=null;listing.value=null;settings.value=null;sources.value=null;Object.assign(schedule,{openTime:'',drawTime:''});scheduleBaseline.value=JSON.stringify(schedule);refresh()})
onMounted(()=>{refresh();document.addEventListener('visibilitychange',visible)})
onBeforeUnmount(()=>{cancelFill();disposed=true;epoch++;reader?.cancel();writer?.cancel();clearTimeout(timer);dialog.value?.close();emit('busy-change',false);document.removeEventListener('visibilitychange',visible)})
defineExpose({refresh,canLeave})
</script>
<template>
 <div class="dfh-lottery-manual"><section class="admin-lottery" :aria-busy="loading||busy">
  <header class="lottery-workbar"><div class="lottery-tabs" aria-label="切换彩种"><button v-for="[code,label,icon,english] in [['MACAU','澳门','澳','MACAU LOTTERY'],['HONG_KONG','香港','港','HONG KONG LOTTERY']]" :key="code" :class="{active:market===code}" :disabled="busy" :aria-label="label" @click="choose(code)"><i>{{icon}}</i><span><b>{{label}}</b><small>{{english}}</small></span></button></div><div class="workbar-actions"><button v-if="canManage" class="refresh-button" :disabled="busy||loading||!!error" @click="show('next')">开启下一期</button><button class="refresh-button" :disabled="busy||loading" @click="refresh">{{loading?'刷新中…':'↻ 刷新开奖数据'}}</button></div></header>
  <AdminDeletionTasks ref="deletionTasks" :market="market" :session-key="sessionKey" :enabled="!!canManage" :blocked="busy||!!operation||!!settlementDialog||!!deletionDialog" @open="job=>deletionDialog={issue:job.issueNumber,taskId:job.id}" @completed="!deletionDialog&&refresh()" @session-expired="emit('session-expired')" @access-denied="deletionDialog=null" />
  <p v-if="error" class="lottery-notice error" role="alert">{{error}} · 请刷新核对，旧数据仅供参考。</p><p v-if="notice" class="lottery-notice" role="status">{{notice}}</p><p v-if="current&&current.issueNumber===null" class="lottery-notice" role="status">当前期未配置。请明确开启新期，或将目录中的已有期次设为本期；系统不会自动选择历史期收单。</p>
  <p v-if="canManage" class="lottery-notice" role="note">手动开奖：在下方期次目录找到对应期号，点击右侧“录入开奖”填写六个正码和一个特码；已有结果点击“修改开奖”。核对保存后，再点击该期“结算”。手机端可横向滑动表格查看操作按钮。</p>
  <section class="lottery-overview"><button class="overview-card source-overview source-entry" aria-label="管理开奖数据源" :disabled="busy" @click="emit('open-source',market)"><span class="overview-icon">源</span><div><small>数据来源 · 点击管理</small><h3>{{settings?.autoMode?(sources?.active.sourceName||'开奖数据源'):'管理员手动维护'}}</h3><p>{{sources?'已配置 '+sources.sources.length+' 个来源 · 查看备用源与采集记录':'读取来源配置'}}</p></div><em>{{settings?.autoMode?'自动同步':'不访问外部接口'}}</em></button><article class="overview-card issue-overview"><span class="overview-icon">期</span><div><small>当前期号</small><h3>{{current?.issueNumber||'—'}}</h3><p>{{current?.drawDate||'等待读取'}}</p></div><em>当前</em></article><article class="overview-card draw-overview"><div class="draw-heading"><span class="overview-icon">开</span><div><small>最近开奖</small><h3>{{current?.drawnIssueNumber||'—'}}</h3></div></div><div class="source-balls"><span v-for="(ball,i) in current?.winningNumbers||[]" :key="i"><i :class="'ball-'+ball.color">{{ball.number}}</i><small>{{ball.zodiac}}</small></span><em v-if="!current?.winningNumbers.length">暂无开奖结果</em></div></article></section>
  <AdminOpeningTimes v-if="!settings?.continuousIntake" :market="market" :session-key="sessionKey" :auto-mode="settings?.autoMode||false" @busy-change="setBusy" @changed="refresh" @session-expired="emit('session-expired')" />
  <section v-if="settings" class="automation-card"><header><div class="automation-title"><span class="automation-mark">自</span><div><small>{{settings.continuousIntake?'开奖运行方式 · 全天录单，开奖截止自动换期':'开奖运行方式 · 管理期按时间窗开关盘'}}</small><h3>当前为{{settings.autoMode?'自动':'手动'}}模式</h3></div></div><div class="mode-control"><span :class="{active:!settings.autoMode}">手动</span><button class="mode-switch" :class="{active:settings.autoMode}" role="switch" :aria-checked="settings.autoMode" aria-label="切换开奖运行方式" :disabled="busy||loading||!canManage||!!error||(!settings.autoMode&&(!settings.automaticSynchronizationAvailable||!settings.syncStatus?.workerAlive))" :title="settings.automaticSynchronizationAvailable?'切换开奖运行方式':'自动采集未启用'" @click="saveSettings(!settings.autoMode)"><i/></button><span :class="{active:settings.autoMode}">自动</span></div></header><p class="sync-status" role="status">{{syncMessage}}<span v-if="settings.autoMode&&settings.syncStatus?.lastSuccessAt"> · 最近同步 {{lotteryTime(settings.syncStatus.lastSuccessAt)}}</span><span v-if="!settings.automaticSynchronizationAvailable"> · 自动采集未启用</span><span v-else-if="!settings.syncStatus?.workerAlive"> · 自动采集进程未运行</span></p><div class="manual-settings-actions"><label v-if="!settings.continuousIntake">平台基准开盘<input v-model="schedule.openTime" type="time" step="1" :disabled="busy||loading||!canManage" aria-label="平台基准开盘"></label><label>每日开奖<input v-model="schedule.drawTime" type="time" step="1" :disabled="busy||loading||!canManage" aria-label="每日开奖"></label><button v-if="canManage" :disabled="busy||loading||!!error" @click="saveSettings">{{settings.autoMode?'保存时间设置':'保存手动设置'}}</button><button v-if="scheduleDirty" :disabled="busy" @click="resetSchedule">恢复服务器设置</button><span class="manual-note">{{settings.continuousIntake?'北京时间 · 每日开盘设置不再限制录单':'北京时间 · 已有个人开盘设置优先'}}</span></div></section>
  <section class="issue-list-card"><header class="issue-table-heading"><h3>{{name}}期次目录</h3><span>共 {{listing?.total??'—'}} 期</span></header><div class="admin-issue-table"><table><thead><tr><th>彩种</th><th>期号 / 注数</th><th>状态</th><th>开盘 / 开奖时间</th><th v-for="n in 7" :key="n">{{n===7?'特码':'正码'+n}}</th><th>操作</th></tr></thead><tbody><tr v-for="row in listing?.items||[]" :key="row.issueNumber" :data-issue="row.issueNumber" :class="{current:row.current}"><td class="lottery-cell">{{name}}</td><td><b class="issue-number">{{row.issueNumber}}</b><small class="bet-count">{{row.betCount}} 注</small><span v-if="row.current" class="current-mark">本期</span></td><td>{{issueState(row)}}</td><td><small>{{lotteryTime(row.openAt)}}</small><small>{{lotteryTime(row.drawAt)}}</small></td><td v-for="n in 7" :key="n" class="number-cell"><template v-if="row.winningNumbers[n-1]"><i class="result-ball" :class="'ball-'+row.winningNumbers[n-1].color">{{row.winningNumbers[n-1].number}}</i><small>{{row.winningNumbers[n-1].zodiac}}</small></template><span v-else class="empty-ball">—</span></td><td><div class="row-actions"><button v-if="row.current" class="current-button" disabled>已是本期</button><button v-else class="secondary" :disabled="busy||loading||!canManage||row.deletionFenced||!!error" @click="show('current',row)">设为本期</button><button class="secondary" :disabled="busy||loading||!canManage||row.status==='SETTLED'||row.deletionFenced||!!error" @click="show('edit',row)">{{row.winningNumbers.length?'修改开奖':'录入开奖'}}</button><button class="primary" :disabled="busy||loading||!canManage||row.status==='OPEN'||row.deletionFenced||!!error" @click="settlementDialog={issue:row.issueNumber,action:row.status==='SETTLED'?'UNDO':'SETTLE'}">{{row.status==='SETTLED'?'撤销结算':'结算'}}</button><button class="danger" :disabled="busy||loading||!canManage||!!error" @click="deletionDialog={issue:row.issueNumber}">{{deletionEntry(row)}}</button></div></td></tr><tr v-if="!listing?.items.length"><td colspan="12" class="empty">{{loading?'正在读取期次…':'当前没有期次记录'}}</td></tr></tbody></table></div><footer class="lottery-pages"><button :disabled="busy||loading||page<=1" @click="flip(-1)">上一页</button><b>{{page}} / {{pageCount}}</b><button :disabled="busy||loading||page>=pageCount" @click="flip(1)">下一页</button></footer></section>
  <p class="manual-note">开奖维护与自动同步只变更期次及开奖结果，现有订单保留原期号。结算与撤销使用已保存的本地参考策略；整期删除按冻结范围分批清理并保留审计。</p>
  <dialog ref="dialog" class="issue-edit-dialog" :aria-labelledby="'manual-dialog-title'" @cancel.prevent="close" @click.self="close"><form class="issue-modal" :aria-busy="busy||fillLoading" @input="edited" @submit.prevent="save"><header><h3 id="manual-dialog-title">{{name}} · {{operation==='next'?'开启下一期':operation==='current'?'确认设为本期':'修改开奖结果'}}</h3><button type="button" :disabled="busy" aria-label="关闭开奖编辑" @click="close">×</button></header><p v-if="operation==='next'">当前已安排：{{prepared?.currentIssueNumber||'读取中…'}} · 影响 {{prepared?.affectedAccounts??'—'}} 个账户。请明确填写下一期期号与开奖时间。</p><div v-if="operation==='current'" class="confirm-summary">确认将 {{target?.issueNumber}} 期设为本期？{{settings?.continuousIntake?'连续录单以尚未截止的期次为准，历史订单不改期号。':'账户录单仍遵守该期实际开关盘时间，历史订单不改期号。'}}</div><template v-else><label>期号<input v-model="draft.issueNumber" aria-label="期号" required pattern="20[0-9]{5}" :disabled="busy||operation!=='next'||writeState!=='ready'"></label><label v-if="operation==='edit'">开盘时间<input v-model="draft.openAt" aria-label="开盘时间" type="datetime-local" step="1" required :disabled="busy||writeState!=='ready'"></label><label>开奖时间<input v-model="draft.drawAt" aria-label="开奖时间" type="datetime-local" step="1" required :disabled="busy||writeState!=='ready'"></label><div v-if="operation==='edit'" class="draw-fill-controls"><p v-if="fillMessage" role="status">{{fillMessage}}</p><button type="button" class="button button-light" :disabled="busy||fillLoading||writeState!=='ready'" @click="fillCollected">{{fillLoading?'正在读取…':'重新读取本期采集结果'}}</button></div><div v-if="operation==='edit'" class="number-inputs"><label v-for="n in 7" :key="n">{{n===7?'特码':'正码'+n}}<input v-model="draft.numbers[n-1]" :aria-label="n===7?'特码':'正码'+n" inputmode="numeric" maxlength="2" pattern="[0-9]{1,2}" :disabled="busy||writeState!=='ready'"></label></div><p v-if="operation==='edit'">七个开奖号码应互不相同，可全部留空以清除结果。时间均为北京时间。</p></template><p v-if="writeError" class="issue-edit-error" role="alert">{{writeError}}<span v-if="writeState==='uncertain'"> · 保存未确认，可重试同一操作。</span><span v-if="writeState==='conflict'"> · 请重新读取核对当前版本。</span></p><footer><button type="button" :disabled="busy" @click="close">取消</button><button v-if="writeState==='conflict'" type="button" :disabled="busy" @click="review">重新读取核对</button><button type="submit" :disabled="busy||fillLoading||writeState==='conflict'||(operation==='next'&&!prepared)">{{busy?'保存中…':writeState==='uncertain'?'重试保存':operation==='current'?'确认设为本期':operation==='next'?'确认开期':'保存修改'}}</button></footer></form></dialog>
 </section></div>
  <AdminIssueDeletion v-if="deletionDialog" :key="market+deletionDialog.issue+(deletionDialog.taskId||'')" :market="market" :issue="deletionDialog.issue" :task-id="deletionDialog.taskId" @close="closeDeletion" @changed="refresh" @task-state="deletionTasks?.ingest($event)" @access-denied="deletionDialog=null" />
  <AdminIssueSettlement v-if="settlementDialog" :key="market+settlementDialog.issue" :market="market" :issue="settlementDialog.issue" :action="settlementDialog.action" @close="settlementDialog=null" @changed="refresh" />
</template>
