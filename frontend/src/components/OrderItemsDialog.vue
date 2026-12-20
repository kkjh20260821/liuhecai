<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,defineAsyncComponent,nextTick,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {identity} from '../state/account'
import {market} from '../state/market'
import {selectedSalesperson} from '../state/salespeople'
import {playLabel,zodiacs} from '../domain/plays'
import {waveColor} from '../domain/numbers'
import {rowMoney} from '../domain/orderDisplay'
import '../order-items.css'

const props=defineProps({row:{type:Object,required:true},initialText:{type:String,default:''}}),emit=defineEmits(['close','recorded','delete-order'])
const ReferenceSettlementDialog=defineAsyncComponent(()=>import('./ReferenceSettlementDialog.vue'))
const items=ref([]),loading=ref(false),busy=ref(false),readError=ref(''),mutationError=ref(''),confirmItem=ref(null),committed=ref(false),settlementOpen=ref(false),revision=ref(props.row.revision||0)
const dialog=ref(null),closeButton=ref(null),confirmation=ref(null),cancelButton=ref(null)
const scope=()=>JSON.stringify([identity.account?.id,selectedSalesperson.value,market.lotteryCode,market.issue?.current])
const initialScope=scope(),current=()=>!disposed&&scope()===initialScope
let disposed=false,readSequence=0,readController,mutationController,intent,trigger,oldOverflow,deleteTrigger
const parseError=computed(()=>props.row.status==='ERROR'&&!props.row.disputed?(props.row.errorMessage||'内容无法识别，请重新解析'):'')
const money=value=>rowMoney(value,true)
const ballClass=n=>({'#cf5360':'ball-red','#3478cb':'ball-blue','#19a875':'ball-green'}[waveColor(n)])
function zodiac(item){if(item.zodiac)return item.zodiac;const name=props.row.configSnapshot?.zodiacConfig?.yearZodiac||market.issue?.zodiacConfig?.yearZodiac,index=zodiacs.indexOf(name);return index<0?'':zodiacs[(index-(Number(item.betNumber)-1)%12+12)%12]}
function won(item){return item.orderStatus==='SETTLED'&&item.resultStatus==='WON'&&(Object.hasOwn(item,'settlementRead')?item.settlementRead?.status==='SETTLED':Number(item.winAmount)>0)}
function odds(item){const settled=item.orderStatus==='SETTLED';return money(settled?(item.settlementOdds??item.odds):item.odds)+(!settled&&item.oddsB!=null?` / ${money(item.oddsB)}`:'')}
watch(scope,()=>{readSequence++;readController?.abort();mutationController?.abort();emit('close')},{flush:'sync'})
function close(){if(!busy.value&&!settlementOpen.value)emit('close')}
async function load(){
 if(!current())return false
 const own=++readSequence;readController?.abort();const controller=new AbortController();readController=controller
 loading.value=true;readError.value='';const timer=setTimeout(()=>controller.abort(),15000)
 try{
  const rows=await api.get(`/api/bets/tema/${encodeURIComponent(props.row.id)}/items`,{signal:controller.signal})
  if(!current()||own!==readSequence)return false
  if(!Array.isArray(rows)||rows.length>5000||rows.some(item=>!item||typeof item.id!=='string'||!item.id||!Number.isSafeInteger(item.orderRevision)||item.orderRevision<0)||new Set(rows.map(item=>item.id)).size!==rows.length||rows.some(item=>item.orderRevision!==rows[0].orderRevision))throw new Error('明细响应不完整')
  items.value=rows;if(rows.length)revision.value=rows[0].orderRevision
  if(committed.value){committed.value=false;confirmItem.value=null;intent=null;mutationError.value='';if(!rows.length)emit('close');else{await nextTick();if(current())closeButton.value?.focus()}}
  return true
 }catch(e){if(current()&&own===readSequence)readError.value=e.name==='AbortError'?'明细读取超时，请刷新重试':`明细读取失败：${e.message}，请刷新重试`;return false}
 finally{clearTimeout(timer);if(current()&&own===readSequence)loading.value=false}
}
async function ask(item){
 if(busy.value||loading.value||readError.value||committed.value)return
 deleteTrigger=document.activeElement;confirmItem.value=item;intent={requestId:createRequestId(),expectedRevision:String(revision.value)};mutationError.value='';await nextTick();cancelButton.value?.focus()
}
function cancelDelete(){if(busy.value)return;confirmItem.value=null;if(deleteTrigger?.isConnected)deleteTrigger.focus();else closeButton.value?.focus()}
async function remove(){
 if(busy.value||!confirmItem.value||!current())return
 if(committed.value){await load();return}
 const item=confirmItem.value,snapshot=intent,controller=new AbortController();mutationController=controller;busy.value=true;mutationError.value=''
 const timer=setTimeout(()=>controller.abort(),20000)
 try{
  await api.delete(`/api/bets/tema/${encodeURIComponent(props.row.id)}/items/${encodeURIComponent(item.id)}?${new URLSearchParams(snapshot)}`,{signal:controller.signal})
  if(!current()||mutationController!==controller)return
  committed.value=true;emit('recorded');await load()
 }catch(e){if(current()&&mutationController===controller)mutationError.value=!e.status||e.status>=500?'删除子项结果尚未确认；重试使用相同请求。':e.message}
 finally{clearTimeout(timer);if(mutationController===controller){mutationController=undefined;if(current())busy.value=false}}
}
function keys(event){
 if(settlementOpen.value)return
 if(event.key==='Escape'){event.preventDefault();event.stopPropagation();if(confirmItem.value)cancelDelete();else close();return}
 if(event.key!=='Tab')return
 const root=confirmItem.value?confirmation.value:dialog.value,controls=[...root.querySelectorAll('button:not([disabled])')].filter(el=>el.getClientRects().length),first=controls[0],last=controls.at(-1)
 if(confirmItem.value){
  const cancel=cancelButton.value,confirm=controls.at(-1)
  if(event.shiftKey&&document.activeElement===cancel){event.preventDefault();confirm?.focus();return}
  if(!event.shiftKey&&document.activeElement===confirm){event.preventDefault();cancel?.focus();return}
 }
 if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus()}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus()}
}
onMounted(async()=>{trigger=document.activeElement;oldOverflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();closeButton.value?.focus();load()})
onBeforeUnmount(()=>{disposed=true;readSequence++;readController?.abort();mutationController?.abort();document.body.style.overflow=oldOverflow;if(trigger?.isConnected)trigger.focus()})
</script>

<template>
 <Teleport to="body"><div class="order-items-presentation tema-order-modal-mask" @click.self="close" @keydown="keys"><section ref="dialog" class="tema-order-modal bet-detail-modal" role="dialog" aria-modal="true" aria-label="投注子项">
  <header><h3>📋 明细</h3><div class="items-local-actions"><button :disabled="loading||busy" @click="load">刷新明细</button><button :disabled="loading||busy||!items.length||Boolean(readError)||committed" @click="settlementOpen=true">结算试算</button><button ref="closeButton" :disabled="busy" @click="close">关闭</button></div></header>
  <div class="bet-detail-original"><b>原文：</b><span>{{initialText||row.rawText||row.selectionText}}</span></div>
  <p v-if="loading&&!items.length" class="bet-detail-state" role="status">加载中...</p>
  <p v-if="readError" class="items-read-error" role="alert">{{committed?'删除已提交；':''}}{{readError}}</p>
  <table v-if="parseError" class="bet-item-table parse-error-detail-table"><thead><tr><th>玩法</th><th>内容</th><th>倍数</th><th>金额</th><th>返水</th><th>操作</th></tr></thead><tbody><tr><td><span class="parse-error-play">解析错误</span></td><td class="parse-error-content">ERROR: {{parseError}}</td><td>0</td><td>0</td><td>0</td><td><button class="delete-order" title="删除错误订单" aria-label="删除错误订单" :disabled="busy" @click="emit('delete-order')">🗑️</button></td></tr></tbody></table>
  <table v-if="items.length" class="bet-item-table"><thead><tr><th>玩法</th><th>内容</th><th>倍数</th><th>金额</th><th>返水</th><th>操作</th></tr></thead><tbody><tr v-for="item in items" :key="item.id" :data-item-id="item.id" :class="{'bet-item-won':won(item)}" :title="won(item)?'已中奖':undefined"><td>{{playLabel(item.playCode)}}</td><td><template v-if="item.betNumber"><span class="detail-ball" :class="ballClass(item.betNumber)">{{String(item.betNumber).padStart(2,'0')}}</span> {{zodiac(item)}}</template><template v-else>{{item.selectionText??'—'}}</template></td><td>{{odds(item)}}</td><td>{{money(item.amount)}}</td><td>{{money(item.rebateRate)}}</td><td><button class="delete-order" title="删除子订单" aria-label="删除子订单" :disabled="busy||loading||Boolean(readError)||committed" @click="ask(item)">🗑️</button></td></tr></tbody></table>
  <p v-if="!loading&&!readError&&!parseError&&!items.length" class="bet-detail-state">没有可显示的明细</p>
 </section></div>
 <div v-if="confirmItem" class="order-items-presentation order-items-confirm sales-delete-mask" @keydown="keys" @click.self="cancelDelete"><section ref="confirmation" class="sales-delete-dialog" role="alertdialog" aria-label="确认删除"><header><h3>确认删除</h3><button aria-label="关闭确认删除" :disabled="busy" @click="cancelDelete">×</button></header><p>确认删除子订单“{{playLabel(confirmItem.playCode)}}”吗？</p><p v-if="mutationError" role="alert">{{mutationError}}</p><p v-if="committed" role="status">删除已提交，正在核对剩余明细。</p><footer><button ref="cancelButton" :disabled="busy" @click="cancelDelete">取消</button><button class="confirm-delete" :disabled="busy||loading" @click="remove">{{busy?'删除中...':committed?'重新读取明细':'确定'}}</button></footer></section></div>
 </Teleport>
 <ReferenceSettlementDialog v-if="settlementOpen" :row="row" :z-index="3600" @close="settlementOpen=false" />
</template>
