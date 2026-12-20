<script setup>
import { createRequestId } from '../domain/requestId'
import {nextTick,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {identity} from '../state/account'
import {market} from '../state/market'
import {selectedSalesperson} from '../state/salespeople'
import '../order-insert.css'

const props=defineProps({row:{type:Object,required:true},initialText:{type:String,default:''}})
const emit=defineEmits(['close','recorded'])
const raw=ref(''),busy=ref(false),error=ref(''),editor=ref(null),dialog=ref(null)
const scope=()=>JSON.stringify([identity.account?.id,selectedSalesperson.value,market.lotteryCode,market.issue?.current])
const initialScope=scope()
let intent,controller,disposed=false,trigger,oldOverflow
const current=()=>!disposed&&scope()===initialScope
watch(scope,()=>{controller?.abort();emit('close')},{flush:'sync'})
function close(){if(!busy.value)emit('close')}
async function submit(){
 if(busy.value||!raw.value.trim()||!current())return
 if(raw.value.length>2000){error.value='插入原文最多2000字符';return}
 if(!intent||intent.rawText!==raw.value)intent={requestId:createRequestId(),rawText:raw.value,expectedRevision:props.row.revision||0}
 const snapshot=intent,ownController=new AbortController();controller=ownController
 busy.value=true;error.value=''
 const timer=setTimeout(()=>ownController.abort(),20000)
 try{
  await api.post(`/api/bets/quick/${encodeURIComponent(props.row.id)}/insert-after`,snapshot,{signal:ownController.signal})
  if(!current()||controller!==ownController)return
  emit('recorded');emit('close')
 }catch(e){
  if(!current()||controller!==ownController)return
  error.value=!e.status||e.status>=500?'插入结果尚未确认，请刷新后核对；原文重试使用相同请求。':e.message||'插入失败，请重试'
 }finally{
  clearTimeout(timer)
  if(controller===ownController){controller=undefined;if(current())busy.value=false}
 }
}
function keys(event){
 if(event.key==='Escape'){event.preventDefault();event.stopPropagation();close();return}
 if(event.key!=='Tab')return
 const controls=[...dialog.value.querySelectorAll('button:not([disabled]),textarea:not([disabled])')].filter(el=>el.getClientRects().length),first=controls[0],last=controls.at(-1)
 if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus()}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus()}
}
onMounted(async()=>{trigger=document.activeElement;oldOverflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();if(current())editor.value?.focus()})
onBeforeUnmount(()=>{disposed=true;controller?.abort();document.body.style.overflow=oldOverflow;if(trigger?.isConnected)trigger.focus()})
</script>

<template>
 <Teleport to="body"><div class="order-insert-presentation insert-order-mask" @click.self="close"><section ref="dialog" class="insert-order-dialog" role="dialog" aria-modal="true" aria-labelledby="insert-order-title" @keydown="keys">
  <header><h3 id="insert-order-title">在此订单下方插入</h3><button type="button" :disabled="busy" @click="close">关闭</button></header>
  <p>{{row.salespersonName||row.salesperson}} · {{row.lotteryCode==='MACAU'?'澳门':'香港'}} {{row.issueNumber||row.issue}} · 目标单号 {{row.id}}</p>
  <blockquote>{{initialText||row.rawText||row.selectionText}}</blockquote>
  <textarea ref="editor" v-model="raw" :disabled="busy" rows="6" maxlength="2000" aria-label="插入订单原文" placeholder="请输入要插入的订单原文" />
  <p v-if="error" role="alert">{{error}}</p>
  <footer><button type="button" :disabled="busy||!raw.trim()" @click="submit">{{busy?'插入中…':'插入并入账'}}</button></footer>
 </section></div></Teleport>
</template>
