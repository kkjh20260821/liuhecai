<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
import AnnouncementImage from './AnnouncementImage.vue'
const props=defineProps({admin:Boolean})
const item=ref(null),images=ref([]),history=ref(false),list=ref({items:[],total:0,page:1}),pending=ref(false),busy=ref(false),error=ref(''),dialog=ref(null)
const prefix=computed(()=>props.admin?'/api/admin/announcement-inbox':'/api/announcements')
const names={NORMAL:'普通通知',IMPORTANT:'重要通知',MAINTENANCE:'维护通知'}
const format=value=>value?new Date(value).toLocaleString('zh-CN',{hour12:false}):'—'
let timer,generation=0,disposed=false,polling=false,retry,returnFocus=null
function valid(own){return !disposed&&own===generation}
async function focus(){await nextTick();dialog.value?.querySelector('header button')?.focus()}
function close(){if(busy.value)return;item.value=null;images.value=[];history.value=false;error.value='';returnFocus?.focus?.()}
async function loadHistory(page=1){
  const own=generation;busy.value=true;error.value='';retry=()=>loadHistory(page)
  try{const data=await api.get(`${prefix.value}?page=${page}`,{cache:'no-store'});if(!valid(own))return;const max=Math.max(1,Math.ceil(data.total/20));if(page>max){await loadHistory(max);return}list.value=data}
  catch(e){if(valid(own))error.value=e.message}finally{if(valid(own))busy.value=false}
}
async function openHistory(){returnFocus=document.activeElement;history.value=true;item.value=null;images.value=[];await loadHistory();await focus()}
async function openItem(id){
  const own=generation;busy.value=true;error.value='';retry=()=>openItem(id)
  try{
    const data=await api.get(`${prefix.value}/${id}`,{cache:'no-store'});if(!valid(own))return
    item.value=data.item;images.value=data.images||[];await focus()
    if(data.item.active&&document.visibilityState==='visible')await api.post(`${prefix.value}/${id}/shown`,{})
  }catch(e){if(valid(own)){error.value=e.message;if(e.status===404){item.value=null;images.value=[]}}}
  finally{if(valid(own))busy.value=false}
}
async function poll(auto=false){
  if(disposed||polling||busy.value||document.visibilityState==='hidden')return
  const own=generation;polling=true
  try{
    const data=await api.get(`${prefix.value}?page=1&pending=true`,{cache:'no-store'});if(!valid(own))return;pending.value=data.total>0
    if(item.value){
      const id=item.value.id
      try{const detail=await api.get(`${prefix.value}/${id}`,{cache:'no-store'});if(!valid(own)||item.value?.id!==id)return;item.value=detail.item;images.value=detail.images||[]}
      catch(e){if(valid(own)&&item.value?.id===id){item.value=null;images.value=[];history.value=true;error.value=e.message;retry=()=>loadHistory(list.value.page)}}
    }
    if(auto&&!item.value&&!history.value&&data.items.length){returnFocus=document.activeElement;await openItem(data.items[0].id)}
  }catch(e){if(valid(own)&&e.status===401){item.value=null;images.value=[];history.value=false;pending.value=false}}
  finally{polling=false}
}
async function read(){
  if(!item.value||busy.value)return;const own=generation,id=item.value.id;busy.value=true;error.value='';retry=read
  try{await api.post(`${prefix.value}/${id}/read`,{});if(!valid(own))return;item.value=null;images.value=[];busy.value=false;if(history.value)await loadHistory(list.value.page);await poll(!history.value)}
  catch(e){if(valid(own))error.value=e.message}finally{if(valid(own))busy.value=false}
}
function keyboard(event){
  if(!item.value&&!history.value)return
  if(event.key==='Escape'){event.preventDefault();close()}
  if(event.key==='Tab'){
    const elements=[...(dialog.value?.querySelectorAll('button:not(:disabled),a,input,select,textarea')||[])].filter(el=>el.getClientRects().length)
    if(!elements.length)return
    if(event.shiftKey&&document.activeElement===elements[0]){event.preventDefault();elements.at(-1).focus()}
    else if(!event.shiftKey&&document.activeElement===elements.at(-1)){event.preventDefault();elements[0].focus()}
  }
}
function refresh(){poll(false)}
function reset(){generation++;item.value=null;images.value=[];history.value=false;pending.value=false;error.value='';busy.value=false;polling=false;if(props.admin||identity.account)poll(true)}
watch(()=>[props.admin,identity.account?.id],reset)
onMounted(()=>{reset();timer=setInterval(refresh,60000);window.addEventListener('online',refresh);window.addEventListener('dfh:refresh',refresh);window.addEventListener('dfh:account-session-changed',reset);document.addEventListener('visibilitychange',refresh);document.addEventListener('keydown',keyboard)})
onUnmounted(()=>{disposed=true;generation++;clearInterval(timer);window.removeEventListener('online',refresh);window.removeEventListener('dfh:refresh',refresh);window.removeEventListener('dfh:account-session-changed',reset);document.removeEventListener('visibilitychange',refresh);document.removeEventListener('keydown',keyboard)})
defineExpose({open:openHistory,refresh})
</script>
<template>
  <button class="announcement-entry" :class="{pending}" aria-label="公告" :title="pending?'有待阅读公告':'公告中心'" @click="openHistory">公告 <span v-if="pending" class="announcement-dot" aria-label="有待阅读公告"></span></button>
  <Teleport to="body"><div v-if="item||history" class="announcement-mask"><section ref="dialog" class="announcement-dialog" role="dialog" aria-modal="true" aria-labelledby="announcement-heading">
    <header><h2 id="announcement-heading">{{ item?item.title:'公告中心' }}</h2><button :disabled="busy" aria-label="关闭公告" @click="close">×</button></header>
    <p v-if="error" class="announcement-error" role="alert">{{ error }} <button :disabled="busy" @click="retry?.()">重试</button></p>
    <template v-if="item"><article class="announcement-body"><div v-if="item.body">{{ item.body }}</div><AnnouncementImage v-for="image in images" :key="image.id" :image="image" :announcement-id="item.id" :admin="admin" /></article><footer><button v-if="item.active" :disabled="busy" class="announcement-primary" @click="read">{{ busy?'提交中…':'我已阅读' }}</button><button v-else @click="close">关闭</button></footer></template>
    <template v-else><div class="announcement-history"><button v-for="row in list.items" :key="row.id" class="announcement-row" :disabled="busy" @click="openItem(row.id)"><div><span class="announcement-label">{{ names[row.kind] }}</span><b>{{ row.title }}</b><i v-if="!row.readAt&&row.active">未读</i></div><small>{{ format(row.publishedAt) }} · {{ row.active?'生效中':'已结束' }}</small></button><p v-if="!list.items.length">{{ busy?'加载中…':'暂无公告' }}</p></div><footer><span>共 {{ list.total }} 条</span><button :disabled="busy||list.page<=1" @click="loadHistory(list.page-1)">上一页</button><button :disabled="busy||list.page*20>=list.total" @click="loadHistory(list.page+1)">下一页</button></footer></template>
  </section></div></Teleport>
</template>
<style scoped>
.announcement-entry{z-index:210;color:#426484;cursor:pointer;background:#fff;border:1px solid #d3dfed;border-radius:22px;align-items:center;gap:7px;padding:10px 16px;font-size:12px;display:flex;position:fixed;bottom:82px;right:22px;box-shadow:0 4px 18px #183c6020}.announcement-entry.pending{color:#1674d5;border-color:#9bc3f0}.announcement-dot{background:#e3515f;border-radius:50%;width:7px;height:7px}.announcement-mask{z-index:1100;background:#10213975;justify-content:center;align-items:center;padding:24px;display:flex;position:fixed;inset:0}.announcement-dialog{color:#263951;background:#fff;border-radius:18px;flex-direction:column;width:min(620px,100%);max-height:85dvh;font-family:Inter,-apple-system,BlinkMacSystemFont,"PingFang SC",sans-serif;display:flex;overflow:hidden;box-shadow:0 28px 90px #00152e45}.announcement-dialog header{border-bottom:1px solid #edf1f6;justify-content:space-between;align-items:flex-start;gap:20px;padding:26px 28px 18px;display:flex}.announcement-dialog h2{overflow-wrap:anywhere;margin:9px 0 0;font-size:21px;line-height:1.5}.announcement-dialog button{color:#43617f;cursor:pointer;background:#fff;border:1px solid #d5dfeb;border-radius:8px;padding:9px 14px}.announcement-dialog button:disabled{opacity:.5;cursor:default}.announcement-dialog header>button{color:#8092a6;border:0;padding:0 3px;font-size:25px}.announcement-body{white-space:pre-wrap;overflow-wrap:anywhere;min-height:100px;padding:24px 28px;font-size:14px;line-height:1.9;overflow:auto}.announcement-dialog footer{border-top:1px solid #edf1f6;justify-content:flex-end;align-items:center;gap:10px;padding:18px 28px;display:flex}.announcement-dialog footer span{color:#8a99aa;margin-right:auto;font-size:11px}.announcement-dialog .announcement-primary{color:#fff;background:#1678dd;border-color:#1678dd;padding:10px 26px}.announcement-history{min-height:130px;padding:8px 24px;overflow:auto}.announcement-history>p{text-align:center;color:#899aac;padding:40px}.announcement-history .announcement-row{text-align:left;border:0;border-bottom:1px solid #edf1f6;border-radius:0;width:100%;padding:19px 0;display:block}.announcement-row>div{align-items:center;gap:9px;display:flex}.announcement-row b{flex:1;line-height:1.6;overflow-wrap:anywhere}.announcement-label{color:#277bd4;white-space:nowrap;background:#edf5fe;border-radius:5px;padding:4px 6px;font-size:10px}.announcement-row i{color:#dc5863;font-size:10px;font-style:normal}.announcement-row small{color:#8b9bad;margin-top:9px;font-size:11px;display:block}.announcement-error{color:#a93645;background:#fff0f1;border-radius:8px;margin:12px 24px;padding:10px;font-size:12px}@media(max-width:600px){.announcement-mask{padding:14px}.announcement-dialog header,.announcement-body{padding:20px}.announcement-dialog h2{font-size:19px}.announcement-entry{bottom:74px;right:14px}.announcement-dialog footer{padding:16px 20px}}
</style>
