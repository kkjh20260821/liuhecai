<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,nextTick,onBeforeUnmount,onMounted,ref} from 'vue'
import {api} from '../api'
import IssueDeletionTask from './IssueDeletionTask.vue'
import {validateDeletionJob,validateDeletionSummary} from '../domain/issueDeletion'
const props=defineProps({market:String,issue:String,taskId:String}),emit=defineEmits(['close','changed','task-state','access-denied'])
const summary=ref(null),job=ref(null),phase=ref(props.taskId?'task':'confirm'),busy=ref(false),loading=ref(true),error=ref(''),connectionError=ref(''),uncertain=ref(false),dialog=ref(null),cancelButton=ref(null)
const market=computed(()=>props.market==='HONG_KONG'?'HONGKONG':props.market),name=computed(()=>market.value==='MACAU'?'澳门':'香港'),active=computed(()=>['QUEUED','RUNNING'].includes(job.value?.status))
const observed=computed(()=>summary.value?new Intl.DateTimeFormat('zh-CN',{timeZone:'Asia/Shanghai',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}).format(new Date(summary.value.observedAt)):'')
const key=createRequestId();let disposed=false,controller,timer,sequence=0,trigger,overflow,announced=false
const url=(suffix='',withIssue=false)=>`/api/admin/lottery/deletions${suffix?'/'+suffix:''}?lotteryCode=${props.market}${withIssue?'&issueNumber='+props.issue:''}`
async function request(run){controller=new AbortController();const own=controller,timeout=setTimeout(()=>own.abort(),10000);try{return await run(own.signal)}finally{clearTimeout(timeout)}}
function accept(value){const next=validateDeletionJob(value,market.value,props.issue);if(props.taskId&&next.id!==props.taskId)throw Error('删除任务编号不一致，请重新读取');if(job.value&&(next.generation<job.value.generation||next.generation===job.value.generation&&next.revision<job.value.revision))return false;const changed=!job.value||next.generation>job.value.generation||next.revision>job.value.revision||next.status!==job.value.status;job.value=next;phase.value='task';if(changed||next.status==='COMPLETED'||next.status==='CANCELLED')error.value='';emit('task-state',next);if(next.status==='COMPLETED'&&!announced){announced=true;emit('changed')}return true}
function schedule(){clearTimeout(timer);if(!disposed&&active.value)timer=setTimeout(read,1500)}
async function read(){const own=++sequence;loading.value=true;connectionError.value=''
 try{const jobs=await request(signal=>api.get(url(),{signal}));if(disposed||own!==sequence)return;if(!Array.isArray(jobs))throw Error('删除任务列表无效');const found=props.taskId?jobs.find(j=>j.id===props.taskId):jobs.filter(j=>j.issueNumber===props.issue).sort((a,b)=>b.generation-a.generation)[0]
  if(props.taskId&&!found)throw Error('暂未查到该删除任务，请重新读取；不会创建新任务')
  if(found&&(found.status!=='CANCELLED'||phase.value==='task'||job.value?.id===found.id))accept(found)
  else if(uncertain.value){uncertain.value=false;phase.value='confirm';error.value='暂未查到执行任务，可用原请求重新提交'}
  if(phase.value==='confirm'){const stats=await request(signal=>api.get(url('summary',true),{signal}));if(disposed||own!==sequence)return;summary.value=validateDeletionSummary(stats,market.value,props.issue)}
  uncertain.value=false
 }catch(e){if(!disposed&&own===sequence){connectionError.value=e.name==='AbortError'?'连接超时，任务可能仍在后台执行':e.message;if(e.status===401||e.status===403){job.value=null;summary.value=null;emit('access-denied')}}}
 finally{if(!disposed&&own===sequence){loading.value=false;schedule()}}
}
async function submit(){if(busy.value||loading.value||uncertain.value)return;busy.value=true;error.value='';clearTimeout(timer);sequence++
 try{const result=await request(signal=>api.post(url('',true),{},{signal,headers:{'Idempotency-Key':key}}));if(disposed)return;accept(result);schedule()}
 catch(e){if(!disposed){error.value=e.name==='AbortError'?'提交结果待确认，请查询任务状态':e.message;if(!e.status||e.status>=500){uncertain.value=true;phase.value='task'}}}
 finally{if(!disposed){busy.value=false;if(uncertain.value)read();else schedule()}}
}
async function action(kind){if(busy.value||!job.value)return;busy.value=true;error.value='';clearTimeout(timer);sequence++
 try{const result=await request(signal=>api.post(`/api/admin/lottery/deletions/${job.value.id}/${kind}`,{},{signal}));if(disposed)return;accept(result);schedule()}
 catch(e){if(!disposed){error.value=e.message;uncertain.value=!e.status||e.status>=500}}
 finally{if(!disposed){busy.value=false;if(uncertain.value)read();else schedule()}}
}
function close(){if(!busy.value)emit('close',job.value)}
function keys(event){if(event.key==='Escape'){event.preventDefault();close();return}if(event.key!=='Tab')return;const buttons=[...dialog.value.querySelectorAll('button:not([disabled])')].filter(b=>b.getClientRects().length);if(event.shiftKey&&document.activeElement===buttons[0]){event.preventDefault();buttons.at(-1)?.focus()}else if(!event.shiftKey&&document.activeElement===buttons.at(-1)){event.preventDefault();buttons[0]?.focus()}}
onMounted(async()=>{trigger=document.activeElement;overflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();cancelButton.value?.focus();read()})
onBeforeUnmount(()=>{disposed=true;sequence++;clearTimeout(timer);controller?.abort();document.body.style.overflow=overflow;if(trigger?.isConnected)trigger.focus()})
</script>
<template>
 <Teleport to="body"><div v-if="phase==='confirm'" class="issue-deletion-mask" @keydown="keys" @click.self="close"><section ref="dialog" class="issue-deletion-dialog issue-deletion-confirm" role="dialog" aria-modal="true" aria-label="确认删除本期数据">
 <header><small>开奖管理 / 数据清理</small><button aria-label="关闭删除任务" :disabled="busy" @click="close">×</button><h2>确认删除本期数据？</h2><p>{{name}} · {{issue}} 期 · 所有账户</p></header>
 <div class="issue-deletion-body"><p>请核对期号与删除范围，确认后将创建后台删除任务。</p><div class="deletion-scope-grid"><article><b>01</b><h3>本期单据</h3><p>所有账户归属本期的单据及关联记录。</p><p v-if="summary" class="deletion-stats"><strong>{{summary.orderCount}}</strong> 条订单记录 · <strong>{{summary.accountCount}}</strong> 个账户</p><small v-if="summary">其中已取消 {{summary.cancelledCount}} 条，已计入总数</small><p v-else>{{loading?'正在读取本期统计…':'统计暂未读取成功'}}</p></article><article><b>02</b><h3>微信工作台记录</h3><p>各账户该期开盘至下一期开盘前的已保存图片和处理记录，最晚截止任务准备时刻。</p></article></div><small v-if="summary">统计于 {{observed}} · 删除数量以任务实际处理为准</small><aside><strong>开始删除后不可撤回</strong><p>本期期号和开奖号码也会删除。数据按批次清理，暂停时可以继续原任务。</p><p>删除当前期后需由管理员明确开期；私有审计保留，不提供撤销清理入口。</p></aside>
 <p v-if="error" role="alert" class="deletion-error">{{error}}</p><p v-if="connectionError" role="alert" class="deletion-error">{{connectionError}} <button :disabled="busy||loading" @click="read">重新连接</button></p><p v-if="loading" role="status">正在读取服务器状态…</p></div>
 <footer><button ref="cancelButton" :disabled="busy" @click="close">暂不删除</button><button class="danger" :disabled="busy||loading||uncertain" @click="submit">确认删除本期 →</button></footer>
 </section></div><IssueDeletionTask v-else :job="job" :market="market" :issue="issue" :busy="busy" :loading="loading" :error="error" :connection-error="connectionError" :uncertain="uncertain" @close="close" @retry="action('retry')" @cancel="action('cancel')" @reconnect="read" /></Teleport>
</template>
<style scoped>
.issue-deletion-mask{position:fixed;inset:0;z-index:1370;background:#13233b70;display:grid;place-items:center;padding:20px}.issue-deletion-confirm{width:min(680px,100%);max-height:calc(100dvh - 40px);background:#fff;border-radius:16px;overflow:hidden;display:flex;flex-direction:column;color:#29394f;font-size:13px}.issue-deletion-confirm>header{position:relative;padding:22px 24px;background:linear-gradient(120deg,#f6f8fc,#fff1f1);border-bottom:1px solid #e5eaf1}.issue-deletion-confirm header small{font-size:11px;color:#8592a2}.issue-deletion-confirm header button{position:absolute;right:17px;top:15px;border:0;background:transparent;font-size:24px;color:#7b8a9a}.issue-deletion-confirm h2{font-size:23px;margin:14px 0 8px}.issue-deletion-confirm header p{margin:0;color:#7e8a9b}.issue-deletion-body{padding:20px 24px;overflow:auto;line-height:1.7}.deletion-scope-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:18px 0}.deletion-scope-grid article{border:1px solid #e1e6ef;border-radius:11px;padding:14px}.deletion-scope-grid article>b{font-size:12px;color:#d55962}.deletion-scope-grid h3{font-size:15px;margin:5px 0}.deletion-scope-grid p{font-size:12px;color:#7b8797}.deletion-scope-grid .deletion-stats{color:#596d85}.deletion-stats strong{font-size:22px;color:#253b59}.deletion-scope-grid small{font-size:11px;color:#8b96a6}.issue-deletion-body aside{background:#fff2f2;color:#b34551;border:1px solid #f4d5d8;border-radius:9px;padding:12px}.issue-deletion-body aside p{font-size:12px;margin-bottom:0}.deletion-progress{border:1px solid #e1e7ef;border-radius:10px;padding:16px;margin:20px 0}.deletion-progress>div{display:flex;justify-content:space-between;gap:12px}.deletion-progress progress{display:block;width:100%;height:12px;accent-color:#d95c66;margin:16px 0}.deletion-progress p{color:#8692a3;font-size:12px}.deletion-error{color:#bb4655;overflow-wrap:anywhere}.issue-deletion-confirm>footer{padding:16px 24px;border-top:1px solid #e4eaf1;display:flex;flex-wrap:wrap;justify-content:flex-end;gap:9px}.issue-deletion-confirm button:not(header button){border:1px solid #dbe3ee;border-radius:8px;padding:9px 14px;background:#fff;color:#5c6f85;cursor:pointer}.issue-deletion-confirm button.danger{background:#d95361;border-color:#d95361;color:#fff}.issue-deletion-confirm button:disabled{opacity:.5;cursor:default}@media(max-width:600px){.issue-deletion-mask{padding:10px}.issue-deletion-confirm{max-height:calc(100dvh - 20px)}.issue-deletion-confirm h2{font-size:20px}.issue-deletion-body{padding:16px}.deletion-scope-grid{grid-template-columns:1fr}}
</style>
