<script setup>
import {computed,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {createDeletionTaskInbox,deletionTaskActive} from '../domain/deletionTasks'
import {deletionPresentation} from '../domain/issueDeletion'
import '../deletion-task-strip.css'
const props=defineProps({market:String,sessionKey:String,enabled:Boolean,blocked:Boolean}),emit=defineEmits(['open','completed','session-expired','access-denied'])
const inbox=createDeletionTaskInbox(),version=ref(0),error=ref(''),loading=ref(false),rows=computed(()=>{version.value;return inbox.visible(props.market)})
let disposed=false,epoch=0,controller,timer
function present(){if(disposed||!props.enabled||props.blocked||document.hidden)return;const job=inbox.next(props.market);if(job)open(job)}
function open(job){if(props.blocked||!props.enabled)return;inbox.open(job.id);emit('open',job)}
function ingest(job){if(!job||!props.enabled)return;inbox.ingest([job],props.market);inbox.open(job.id);version.value++;if(!controller)schedule()}
function close(job){inbox.close(job);version.value++;if(!controller)schedule()}
function schedule(){clearTimeout(timer);if(!disposed&&props.enabled&&!document.hidden)timer=setTimeout(read,rows.value.some(deletionTaskActive)?1500:5000)}
async function read(){
 if(disposed||!props.enabled||document.hidden||controller)return
 const own=epoch,market=props.market,c=new AbortController();controller=c;loading.value=true;clearTimeout(timer);const timeout=setTimeout(()=>c.abort(),10000)
 try{
  const value=await api.get('/api/admin/lottery/deletions?lotteryCode='+market,{signal:c.signal})
  if(disposed||own!==epoch||market!==props.market||!props.enabled)return
  const completed=inbox.ingest(value,market);version.value++;error.value='';if(completed.length)emit('completed');present()
 }catch(e){if(!disposed&&own===epoch){if(e.status===401||e.status===403){inbox.reset();version.value++;emit('access-denied');if(e.status===401)emit('session-expired')}error.value=e.name==='AbortError'?'连接超时，任务可能仍在执行，请重新连接':e.message||'暂时无法获取进度，任务可能仍在执行。恢复连接后会继续显示真实进度。'}}
 finally{clearTimeout(timeout);if(controller===c){controller=undefined;loading.value=false}if(!disposed&&own===epoch)schedule()}
}
function reset(clear=true){epoch++;controller?.abort();controller=undefined;clearTimeout(timer);if(clear)inbox.reset();version.value++;error.value='';loading.value=false;read()}
function visible(){if(!document.hidden){read();present()}else{clearTimeout(timer);epoch++;controller?.abort();controller=undefined;loading.value=false}}
watch(()=>[props.sessionKey,props.enabled],()=>reset())
watch(()=>props.market,()=>reset(false))
watch(()=>props.blocked,blocked=>{if(!blocked)present()},{flush:'post'})
onMounted(()=>{read();document.addEventListener('visibilitychange',visible)})
onBeforeUnmount(()=>{disposed=true;epoch++;clearTimeout(timer);controller?.abort();document.removeEventListener('visibilitychange',visible)})
defineExpose({ingest,close,read})
</script>
<template>
 <div v-if="enabled&&(rows.length||error)" class="deletion-task-strip" aria-label="整期删除任务">
 <button v-for="job in rows" :key="job.id" :disabled="blocked" :data-deletion-task="job.id" @click="open(job)"><i :class="{failed:job.status==='FAILED'}" aria-hidden="true" />{{job.issueNumber}} 期 · {{deletionPresentation(job).stage}}<span>{{job.prepared?`${job.completed.toLocaleString('zh-CN')} / ${job.total.toLocaleString('zh-CN')} 条 · `:''}}查看进度 →</span></button>
 <p v-if="error" role="alert">{{error}} <button :disabled="loading" @click="read">重新连接</button></p>
 </div>
</template>
