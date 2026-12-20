<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,ref,onBeforeUnmount,watch,nextTick} from 'vue'
import {api} from '../api'
import {boundedAdminMemberRequest} from '../domain/adminMembers'
import {auditRange,auditTime} from '../domain/adminAudit'
import {inviteFeatures,validateInvite,validateInvites,validateInviteHistory} from '../domain/adminInvites'
const props=defineProps({sessionKey:String}),emit=defineEmits(['busy-change','session-expired'])
const data=ref(null),reliable=ref(false),keyword=ref(''),listError=ref(''),error=ref(''),notice=ref(''),busy=ref(false),uncertain=ref(false),conflict=ref(false),deleting=ref(null)
const generatedAccount=ref(''),deleteDialog=ref(null);let deleteOpener=null
const draft=ref({accountBody:'',name:'',password:'',confirmPassword:'',rewardRate:null}),remarks=ref({}),savedRemark=ref(null)
const history=ref({items:[],total:0,page:1,pageSize:20}),historyError=ref(''),historyPage=ref(1),pageSize=ref(20),preset=ref('30d')
const blankFilters=()=>({...auditRange('30d'),actionCode:'',operatorKeyword:'',targetKeyword:'',detailsKeyword:'',ipAddress:''})
const filters=ref(blankFilters()),applied=ref({...filters.value}),reading=ref({})
const requests=new Map(),versions=new Map();let generation=0,disposed=false,pending=null
const locked=computed(()=>busy.value||uncertain.value||conflict.value),formDisabled=computed(()=>locked.value||!reliable.value||reading.value.summary)
const dirty=computed(()=>!!(draft.value.accountBody&&draft.value.accountBody!==generatedAccount.value||draft.value.name||draft.value.password||draft.value.confirmPassword||draft.value.rewardRate!==null&&Number(draft.value.rewardRate)!==0||uncertain.value||deleting.value||(data.value?.invites||[]).some(r=>(remarks.value[r.id]??r.remark)!==r.remark)))
const pages=computed(()=>Math.max(1,Math.ceil(history.value.total/history.value.pageSize)))
const date=v=>v?auditTime(v).join(' '):'未记录',status=v=>({TRIAL:'试用中',PAID:'已付费',EXPIRED:'已过期'}[v]||v)
function failure(e,target){target.value=e.message;if(e.status===401)emit('session-expired')}
async function read(key,run,apply,target){
 requests.get(key)?.cancel();const seq=(versions.get(key)||0)+1;versions.set(key,seq);const identity=generation;reading.value={...reading.value,[key]:true};target.value=''
 const request=boundedAdminMemberRequest(run);requests.set(key,request)
 try{const result=await request.promise;if(disposed||identity!==generation||versions.get(key)!==seq)return false;apply(result);return true}
 catch(e){if(!disposed&&identity===generation&&versions.get(key)===seq)failure(e,target);return false}
 finally{if(!disposed&&identity===generation&&versions.get(key)===seq){reading.value={...reading.value,[key]:false};requests.delete(key)}}
}
async function loadSummary(){
 if(busy.value)return false;reliable.value=false
 const loaded=await read('summary',signal=>api.get('/api/admin/invites?'+new URLSearchParams({keyword:keyword.value}),{signal}),value=>{const next=validateInvites(value);for(const row of next.invites)if(!(row.id in remarks.value)||remarks.value[row.id]===data.value?.invites.find(r=>r.id===row.id)?.remark)remarks.value[row.id]=row.remark;data.value=next;reliable.value=true;if(!next.currentRewardRate)draft.value.rewardRate=0},listError)
 if(loaded&&!draft.value.accountBody&&data.value.canCreateTrialAccount&&data.value.remainingInviteCount>0)await generate()
 return loaded
}
function loadHistory(){return read('history',signal=>api.get('/api/admin/invites/operations?'+new URLSearchParams({...applied.value,page:historyPage.value,pageSize:pageSize.value}),{signal}),value=>{history.value=validateInviteHistory(value);historyPage.value=history.value.page},historyError)}
async function refresh(){if(busy.value)return;await Promise.all([loadSummary(),loadHistory()])}
async function generate(){if(locked.value||!reliable.value)return;const old=draft.value.accountBody;await read('generate',signal=>api.get('/api/admin/invites/generated-account',{signal}),value=>{if(typeof value?.account!=='string'||!/^cc\d{3,20}@qq\.com$/.test(value.account))throw Error('生成账号响应无效');if(draft.value.accountBody===old){draft.value.accountBody=value.account.slice(2,-7);generatedAccount.value=draft.value.accountBody}},error)}
async function perform(action){
 if(busy.value||!reliable.value||conflict.value)return;if(!uncertain.value)pending=action;if(!pending)return
 const operation=pending,identity=generation;busy.value=true;emit('busy-change',true);error.value='';notice.value=''
 const request=boundedAdminMemberRequest(signal=>api.request(operation.path,{method:operation.method,body:JSON.stringify(operation.body),headers:{'Idempotency-Key':operation.key},signal}));requests.set('write',request);let success=false
 try{
  validateInvite(await request.promise);if(disposed||identity!==generation)return
  if(operation.kind==='create')draft.value={accountBody:'',name:'',password:'',confirmPassword:'',rewardRate:data.value.currentRewardRate?null:0}
  else if(operation.kind==='remark'){remarks.value[operation.id]=operation.body.remark;savedRemark.value=operation.id}
  else deleting.value=null
  notice.value=operation.kind==='create'?'临时代理创建成功，已绑定试用套餐。':operation.kind==='delete'?'临时代理已删除，试用名额已恢复。':'内部备注已保存。';pending=null;uncertain.value=false;success=true
 }catch(e){if(disposed||identity!==generation)return;conflict.value=['ACCOUNT_CHANGED','CATALOG_CHANGED'].includes(e.payload?.code);uncertain.value=!e.status||e.status>=500;error.value=uncertain.value?'操作结果尚未确认，请重试本次操作。':e.message;if(!uncertain.value&&!conflict.value)pending=null;if(e.status===401)emit('session-expired')}
 finally{if(!disposed&&identity===generation){busy.value=false;emit('busy-change',false);requests.delete('write')}}
 if(success)await refresh()
}
function create(){
 if(locked.value||!data.value?.trialPlan)return
 const f=draft.value,rate=data.value.currentRewardRate?Number(f.rewardRate):0;error.value=''
 if(!/^\d{3,20}$/.test(f.accountBody)){error.value='账号主体必须是3至20位数字';return}
 if(!f.name.trim()||Array.from(f.name.trim()).length>64){error.value='请输入不超过64位的代理名称';return}
 if(Array.from(f.password).length<8||new TextEncoder().encode(f.password).length>72){error.value='密码至少8位且不超过72字节';return}
 if(f.password!==f.confirmPassword){error.value='两次密码不一致';return}
 if(data.value.currentRewardRate&&f.rewardRate===null||!Number.isFinite(rate)||rate<0||rate>data.value.currentRewardRate){error.value='返利比例超出可分配范围';return}
 return perform({kind:'create',path:'/api/admin/invites',method:'POST',key:createRequestId(),body:{account:'cc'+f.accountBody+'@qq.com',name:f.name.trim(),password:f.password,confirmPassword:f.confirmPassword,rewardRate:rate,planCode:'TRIAL',catalogVersion:data.value.catalogVersion,planRevision:data.value.trialPlan.revision}})
}
function saveRemark(row){const remark=(remarks.value[row.id]??row.remark).trim();if(formDisabled.value||remark===row.remark)return;return perform({kind:'remark',id:row.id,path:'/api/admin/invites/'+row.id+'/remark',method:'PUT',key:createRequestId(),body:{remark,expectedRevision:row.revision}})}
function remove(){const row=deleting.value;if(!row||locked.value)return;return perform({kind:'delete',id:row.id,path:'/api/admin/invites/'+row.id,method:'DELETE',key:createRequestId(),body:{expectedRevision:row.revision}})}
async function reloadConflict(){if(busy.value||!window.confirm('重新读取最新配置；备注草稿将被替换，创建表单内容保留。是否继续？'))return;const id=pending?.id,kind=pending?.kind;if(!await loadSummary())return;if(id){const row=data.value.invites.find(r=>r.id===id);if(row)remarks.value[id]=row.remark;if(kind==='delete')deleting.value=row||null}pending=null;conflict.value=false;uncertain.value=false;error.value=''}
function queryHistory(){if(filters.value.startDate&&filters.value.endDate&&filters.value.startDate>filters.value.endDate){historyError.value='结束日期不能早于开始日期';return}applied.value={...filters.value};historyPage.value=1;return loadHistory()}
function selectRange(key){preset.value=key;Object.assign(filters.value,auditRange(key));queryHistory()}
function resetFilters(){filters.value=blankFilters();preset.value='30d';queryHistory()}
function nextPage(change){historyPage.value+=change;loadHistory()}
function canLeave(){return !busy.value&&(!dirty.value||window.confirm('当前有未关闭或未保存的编辑，确认离开？'))}
function dialogKeys(e){
 if(e.key==='Escape'){e.preventDefault();if(!locked.value)deleting.value=null;return}
 if(e.key!=='Tab')return
 const buttons=[...(deleteDialog.value?.querySelectorAll('button:not(:disabled)')||[])];if(!buttons.length){e.preventDefault();return}
 const first=buttons[0],last=buttons.at(-1);if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus()}else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus()}
}
watch(deleting,async(value,previous)=>{if(value&&!previous){deleteOpener=document.activeElement;await nextTick();deleteDialog.value?.querySelector('button:not(:disabled)')?.focus()}else if(!value&&previous){await nextTick();if(deleteOpener?.isConnected)deleteOpener.focus();deleteOpener=null}})
function unload(e){if(dirty.value||busy.value){e.preventDefault();e.returnValue=''}}
function reset(){generation++;for(const r of requests.values())r.cancel();requests.clear();versions.clear();reading.value={};data.value=null;reliable.value=false;remarks.value={};savedRemark.value=null;deleting.value=null;pending=null;busy.value=false;uncertain.value=false;conflict.value=false;error.value='';notice.value='';keyword.value='';generatedAccount.value='';history.value={items:[],total:0,page:1,pageSize:20};historyError.value='';historyPage.value=1;pageSize.value=20;preset.value='30d';filters.value=blankFilters();applied.value={...filters.value};draft.value={accountBody:'',name:'',password:'',confirmPassword:'',rewardRate:null};emit('busy-change',false);refresh()}
watch(()=>props.sessionKey,reset,{immediate:true});window.addEventListener('beforeunload',unload)
onBeforeUnmount(()=>{disposed=true;generation++;for(const r of requests.values())r.cancel();pending=null;emit('busy-change',false);window.removeEventListener('beforeunload',unload)})
defineExpose({refresh,canLeave})
</script>

<template>
 <section class="admin-invite-page" :aria-busy="busy||reading.summary">
  <header class="invite-head"><div><small>AGENT WORKSPACE</small><h2>代理账户与名额</h2><p>创建新的代理账号并绑定套餐权限</p></div><button :disabled="busy||reading.summary" @click="refresh">{{reading.summary?'刷新中…':'↻ 刷新数据'}}</button></header>
  <p v-if="listError" class="local-error" role="alert">{{listError}} <button :disabled="busy" @click="refresh">重新读取</button></p>
  <p v-if="notice" class="local-notice" role="status">{{notice}}</p>
  <p v-if="error" class="local-error" role="alert">{{error}} <button v-if="uncertain" :disabled="busy" @click="perform(pending)">重试本次操作</button><button v-if="conflict" :disabled="busy" @click="reloadConflict">重新读取配置</button></p>
  <template v-if="data">
  <div class="invite-metrics"><article><span>已邀请代理</span><strong>{{data.invitedCount}}</strong><small>当前管理员直属下级</small></article><article><span>试用中</span><strong>{{data.trialCount}}</strong><small>默认享有 {{data.trialPlan?.durationDays??'—'}} 天试用期</small></article><article class="capacity"><span>剩余试用名额</span><strong>{{data.remainingInviteCount}}</strong><small>最多同时保留 {{data.inviteLimit}} 个试用代理</small></article><article><span>可分配返利</span><strong>{{data.currentRewardRate.toFixed(2)}}%</strong><small>下级比例不能超过此上限</small></article></div>
  <div class="invite-workspace">
   <form v-if="data.canCreateTrialAccount" class="invite-form" autocomplete="off" @submit.prevent="create">
    <header><div><small>CREATE ACCOUNT</small><h3>邀请注册</h3><p>新账户自动开通固定临时套餐，试用期为 {{data.trialPlan.durationDays}} 天</p></div><b>01</b></header>
    <div class="quota-box" :class="{full:data.remainingInviteCount<=0}"><i>{{data.remainingInviteCount>0?'+':'!'}}</i><div><b>{{data.remainingInviteCount>0?`还可以创建 ${data.remainingInviteCount} 个试用代理`:'当前试用名额已用满'}}</b><span>当前已占用 {{data.usedInviteCount}} / {{data.inviteLimit}} 个试用名额，代理转正或删除后立即恢复</span></div></div>
    <fieldset class="draft-fields" :disabled="formDisabled">
     <label><span>登录账号</span><div class="account-field"><b>cc</b><input v-model.trim="draft.accountBody" aria-label="账号主体" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="账号主体" required><em>@qq.com</em><button type="button" :disabled="reading.generate" @click="generate">生成</button></div><small>账号前缀及邮箱后缀固定，只填写中间数字</small></label>
     <label><span>代理名称</span><input v-model.trim="draft.name" class="name-field" aria-label="代理名称" aria-describedby="invite-name-help" maxlength="64" autocomplete="off" placeholder="请输入代理名称" required><small id="invite-name-help">用于会员列表和组织结构中识别该账号</small></label>
     <div class="password-grid"><label><span>登录密码</span><input v-model="draft.password" type="password" autocomplete="new-password" minlength="8" maxlength="72" placeholder="8～72 字节" required></label><label><span>确认密码</span><input v-model="draft.confirmPassword" type="password" autocomplete="new-password" minlength="8" maxlength="72" placeholder="再次输入密码" required></label></div>
     <label v-if="data.currentRewardRate>0"><span>下级返利比例</span><div class="rate-field"><input v-model.number="draft.rewardRate" aria-label="下级返利比例" type="number" min="0" :max="data.currentRewardRate" step="0.01" placeholder="请输入返利比例" required><b>%</b></div><small>允许范围：0%～{{data.currentRewardRate.toFixed(2)}}%</small></label>
     <div class="trial-label"><span>临时套餐</span><small>系统自动绑定，不产生套餐费用</small></div>
     <div class="plan-summary trial-plan"><header><div><b>{{data.trialPlan.planName}}</b><span>固定 {{data.trialPlan.durationDays}} 天 · 可查看 {{data.trialPlan.rankingLimit}} 条</span></div><em>全部功能</em></header><div><em v-for="code in data.trialPlan.permissions" :key="code">{{inviteFeatures[code]}}</em></div></div>
     <button class="create-button" :disabled="data.remainingInviteCount<=0||!data.trialPlan">{{busy?'正在创建…':data.remainingInviteCount<=0?'试用名额已用满':'创建临时代理账号'}}</button>
    </fieldset>
   </form>
   <section v-else class="invite-form level-locked-card"><header><div><small>ACCOUNT RESTRICTION</small><h3>暂不支持创建试用账户</h3><p>当前账号未开放此项功能</p></div><b>!</b></header><div class="level-lock-content"><i>🔒</i><strong>创建功能暂不可用</strong><p>你仍可查看和管理已有直属代理；如需创建新的试用账户，请联系上级或平台管理员。</p></div></section>
   <div class="invite-data-column">
    <section class="invite-list"><header><div><small>DIRECT AGENTS</small><h3>已邀请代理</h3><p>查看当前管理员直接邀请的代理账号</p></div><form @submit.prevent="loadSummary"><input v-model.trim="keyword" :disabled="busy" placeholder="搜索账号或备注" maxlength="120"><button :disabled="busy||reading.summary">搜索</button></form></header>
     <div class="agent-rows"><article v-for="row in data.invites" :key="row.id"><div class="agent-main"><b>{{row.displayName||row.account}}</b><small>{{row.account}} · 邀请于 {{date(row.invitedAt)}}</small></div><div><span>套餐</span><b>{{row.planName||row.version}}</b><small>{{row.version}}</small></div><div><span>返利</span><b>{{row.rewardRate.toFixed(2)}}%</b></div><div><span>状态</span><em :class="row.status.toLowerCase()">{{status(row.status)}}</em><small>到期 {{date(row.expiresAt)}}</small></div><label class="remark"><span>内部备注</span><input v-model="remarks[row.id]" :aria-label="`${row.account} 内部备注`" :disabled="formDisabled" maxlength="500" placeholder="添加备注" @change="saveRemark(row)"><small v-if="savedRemark===row.id">✓ 已保存</small></label><button v-if="row.version==='TRIAL'" class="delete-agent" :disabled="formDisabled" @click="deleting={...row}">删除</button><span v-else class="paid-lock">正式账户</span></article><p v-if="!data.invites.length&&!reading.summary&&!listError" class="empty">暂无符合条件的邀请代理</p><p v-if="reading.summary" class="empty">正在读取代理…</p></div>
    </section>
    <section class="operation-history"><header class="history-head"><div><small>INVITATION AUDIT</small><h3>邀请操作记录</h3><p>查询管理员邀请代理、删除临时代理等历史操作，长期留存便于追溯</p></div><span>共 <b>{{history.total}}</b> 条记录</span></header>
     <form class="history-filters" @submit.prevent="queryHistory"><label><span>开始日期</span><input v-model="filters.startDate" type="date"></label><label><span>结束日期</span><input v-model="filters.endDate" type="date"></label><label><span>操作类型</span><select v-model="filters.actionCode"><option value="">全部操作</option><option value="MEMBER_INVITED">邀请代理</option><option value="TEMPORARY_MEMBER_DELETED">删除临时代理</option></select></label><label><span>操作管理员</span><input v-model.trim="filters.operatorKeyword" placeholder="管理员账号或姓名" maxlength="200"></label><label><span>代理账户</span><input v-model.trim="filters.targetKeyword" placeholder="代理账号或名称" maxlength="200"></label><label><span>操作详情</span><input v-model.trim="filters.detailsKeyword" placeholder="套餐、返利或操作内容" maxlength="200"></label><label><span>来源 IP</span><input v-model.trim="filters.ipAddress" placeholder="例如 127.0.0.1" maxlength="45"></label><div class="history-filter-actions"><button type="button" @click="resetFilters">重置</button><button :disabled="reading.history">{{reading.history?'查询中…':'查询记录'}}</button></div></form>
     <div class="history-presets"><span>快捷时间：</span><button v-for="[key,label] in [['7d','近 7 天'],['30d','近 30 天'],['90d','近 90 天'],['year','今年'],['all','全部时间']]" :key="key" :class="{active:preset===key}" @click="selectRange(key)">{{label}}</button><em>仅显示当前管理员权限范围内的数据</em></div>
     <p v-if="historyError" role="alert" class="local-error">{{historyError}} <button @click="loadHistory">重试查询</button></p>
     <div class="history-table-wrap"><table><thead><tr><th>操作时间</th><th>操作管理员</th><th>操作类型</th><th>代理账户</th><th>详细记录</th><th>来源 IP</th><th>结果</th></tr></thead><tbody><tr v-for="row in history.items" :key="row.id"><td><b>{{date(row.createdAt)}}</b><small>编号 #{{row.id}}</small></td><td><div class="history-person"><i>管</i><span><b>{{row.operatorDisplayName||row.operatorAccount}}</b><small>{{row.operatorAccount}}</small></span></div></td><td><em class="operation-kind" :class="row.actionCode==='MEMBER_INVITED'?'create':'delete'">{{row.actionCode==='MEMBER_INVITED'?'邀请代理':'删除临时代理'}}</em></td><td><div class="history-target"><b>{{row.targetDisplayName||row.targetAccount}}</b><small>{{row.targetAccount}}</small></div></td><td><p>{{row.summary}}</p></td><td><code>{{row.ipAddress||'未记录'}}</code></td><td><span class="operation-success"><i>✓</i>成功</span></td></tr></tbody></table><p v-if="reading.history" class="history-empty">正在查询操作记录…</p><p v-else-if="!history.items.length&&!historyError" class="history-empty">当前查询条件下没有邀请或删除记录</p></div>
     <footer class="history-pagination"><label>每页<select v-model.number="pageSize" @change="historyPage=1;loadHistory()"><option :value="20">20 条</option><option :value="50">50 条</option><option :value="100">100 条</option></select></label><span>第 {{history.page}} / {{pages}} 页</span><div><button :disabled="reading.history||history.page<=1" @click="nextPage(-1)">上一页</button><button :disabled="reading.history||history.page>=pages" @click="nextPage(1)">下一页</button></div></footer>
    </section>
   </div>
  </div>
  </template>
  <p v-else-if="reading.summary" role="status">正在读取邀请配置…</p>
  <div v-if="deleting" class="dialog-mask" @click.self="!locked&&(deleting=null)"><section ref="deleteDialog" class="delete-dialog" @keydown="dialogKeys" role="dialog" aria-modal="true" aria-label="删除临时代理"><i>!</i><h3>删除临时代理？</h3><p>将停用 <b>{{deleting.displayName||deleting.account}}</b>。删除成功后立即恢复1个试用名额，正式套餐账户不会受到影响。</p><p v-if="error" role="alert" class="local-error">{{error}}</p><footer><button :disabled="locked" @click="deleting=null">取消</button><button v-if="uncertain" :disabled="busy" @click="perform(pending)">重试本次操作</button><button v-else-if="conflict" :disabled="busy" @click="reloadConflict">重新读取配置</button><button v-else :disabled="busy||!reliable" @click="remove">{{busy?'删除中…':'确认删除'}}</button></footer></section></div>
 </section>
</template>
<style scoped src="../admin-invites.css"></style>
