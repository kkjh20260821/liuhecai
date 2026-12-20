<script setup>
import {computed,nextTick,onBeforeUnmount,onMounted,ref} from 'vue'
import {deletionDuration,deletionPresentation,deletionProgress} from '../domain/issueDeletion'
import '../issue-deletion-task.css'
const props=defineProps({job:Object,market:String,issue:String,busy:Boolean,loading:Boolean,error:String,connectionError:String,uncertain:Boolean})
const emit=defineEmits(['close','retry','cancel','reconnect']),dialog=ref(null)
const view=computed(()=>deletionPresentation(props.job,props.error)),progress=computed(()=>deletionProgress(props.job)),steps=['确认范围','分批清理','校验结果']
const canCancel=computed(()=>props.job&&!props.job.prepared&&!props.job.fenced&&['QUEUED','FAILED'].includes(props.job.status))
const formatter=new Intl.DateTimeFormat('zh-CN',{timeZone:'Asia/Shanghai',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false})
onMounted(async()=>{await nextTick();dialog.value?.showModal()})
onBeforeUnmount(()=>dialog.value?.close())
</script>
<template>
 <dialog ref="dialog" class="issue-deletion-dialog purge-dialog" aria-labelledby="purge-title" aria-describedby="purge-description" @cancel.prevent>
 <section class="purge-panel" :class="{complete:view.complete,failed:view.failed}">
 <div class="purge-eyebrow">开奖管理 <span> / </span> 数据清理</div>
 <div class="purge-heading"><div class="purge-symbol" aria-hidden="true"><svg v-if="view.complete" viewBox="0 0 24 24"><path d="m5 12 4 4L19 6" /></svg><span v-else-if="view.failed">!</span><span v-else-if="view.cancelled">−</span><i v-else /></div><div><h2 id="purge-title">{{view.title}}</h2><p>{{market==='MACAU'?'澳门':'香港'}} · {{issue}} 期</p></div><span class="purge-badge">{{view.complete?'已完成':view.failed?'待处理':view.cancelled?'已取消':'后台任务'}}</span></div>
 <p id="purge-description" class="purge-description">{{view.description}}</p>
 <ol v-if="job&&!view.cancelled" class="purge-steps" aria-label="删除步骤"><li v-for="(step,i) in steps" :key="step" :class="{passed:i<view.step}" :aria-current="i===view.step?'step':undefined">{{step}}</li></ol>
 <div class="purge-progress-card deletion-progress" :data-status="job?.status||'UNKNOWN'"><div class="purge-progress-label"><span role="status">{{view.stage}}</span><strong v-if="progress!==null">{{progress}}%</strong></div><progress v-if="progress!==null" :value="progress" max="100" aria-label="实际删除进度" /><div class="purge-count"><template v-if="job?.prepared">已处理 <b>{{job.completed.toLocaleString('zh-CN')}}</b> / {{job.total.toLocaleString('zh-CN')}} 条记录</template><template v-else>{{view.cancelled?'未开始删除数据':'确认删除范围后显示实际数量'}}</template></div></div>
 <dl v-if="job" class="purge-details"><div><dt>{{view.complete?'总耗时':'已记录耗时'}}</dt><dd>{{deletionDuration(job)}}</dd></div><div><dt>最后更新 · 北京时间</dt><dd>{{formatter.format(new Date(job.updatedAt))}}</dd></div></dl>
 <p v-if="connectionError&&!view.complete&&!view.cancelled" class="purge-alert" role="alert">{{connectionError}} <button :disabled="busy||loading" @click="emit('reconnect')">重新连接</button></p>
 <p v-if="error||job?.error" class="purge-alert" role="alert">{{error||job.error}}</p>
 <footer class="purge-footer"><span>{{view.complete?'清理结果已保存':view.cancelled?'本次任务已取消':'进度以服务器已完成的记录为准'}}</span><div><button v-if="view.complete||view.cancelled" class="purge-primary" :disabled="busy" @click="emit('close')">确定</button><template v-else><button class="purge-secondary" :disabled="busy" @click="emit('close')">{{view.failed||!job?'返回列表':'后台运行'}}</button><button v-if="job?.status==='FAILED'" class="purge-primary" :disabled="busy||uncertain" @click="emit('retry')">{{busy?'提交中…':'继续删除'}}</button><button v-if="canCancel" class="purge-secondary" :disabled="busy||uncertain" @click="emit('cancel')">{{job.status==='FAILED'?'取消任务':'取消等待'}}</button><button v-if="!job&&error||uncertain" class="purge-primary" :disabled="busy||loading" @click="emit('reconnect')">查询任务状态</button></template></div></footer>
 </section></dialog>
</template>
