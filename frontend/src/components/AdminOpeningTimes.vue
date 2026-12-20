<script setup>
import {nextTick,onBeforeUnmount,ref,watch} from 'vue'
import {api} from '../api'
import {securityBoundedRead} from '../domain/adminSecurity'
import {openingCurrent,openingPreview,openingApplied,openingEffect} from '../domain/openingTimes'
import '../admin-opening-times.css'
const props=defineProps({market:String,sessionKey:String,autoMode:Boolean}),emit=defineEmits(['busy-change','changed','session-expired'])
const current=ref(null),time=ref(''),loading=ref(false),busy=ref(false),error=ref(''),notice=ref(''),preview=ref(null),heading=ref(null)
let epoch=0,disposed=false,reader,writer,baseline=''
const path=()=>'/api/admin/lottery/opening-times/'+props.market
function setBusy(value){busy.value=value;emit('busy-change',value)}
function failure(e){error.value=e.message||'操作失败，请重新读取';if(e.status===401||e.status===403){epoch++;reader?.cancel();writer?.cancel();preview.value=null;current.value=null;time.value='';if(e.status===401)emit('session-expired')}}
async function load(){const own=epoch,code=props.market;reader?.cancel();loading.value=true;error.value='';reader=securityBoundedRead(signal=>api.get(path(),{signal}),10000)
 try{const value=openingCurrent(await reader.promise,code);if(disposed||own!==epoch)return;const dirty=time.value!==baseline;current.value=value;if(!dirty){time.value=value.openTime;baseline=value.openTime}}
 catch(e){if(!disposed&&own===epoch)failure(e)}finally{if(!disposed&&own===epoch)loading.value=false}}
async function prepare(){if(busy.value||loading.value||!current.value)return;const own=epoch,code=props.market;setBusy(true);error.value='';notice.value='';writer=securityBoundedRead(signal=>api.get(path()+'/preview?openTime='+encodeURIComponent(time.value),{signal}),10000)
 try{const value=openingPreview(await writer.promise,code);if(disposed||own!==epoch)return;preview.value=value;await nextTick();heading.value?.focus()}
 catch(e){if(!disposed&&own===epoch)failure(e)}finally{if(!disposed&&own===epoch)setBusy(false)}}
async function confirm(){if(busy.value||!preview.value)return;const own=epoch,code=props.market,body={openTime:preview.value.openTime,previewToken:preview.value.previewToken};setBusy(true);error.value='';writer=securityBoundedRead(signal=>api.put(path(),body,{signal}),10000)
 try{const result=openingApplied(await writer.promise,code);if(disposed||own!==epoch)return;preview.value=null;time.value=result.openTime;baseline=result.openTime;notice.value='已统一 '+result.affectedAccounts+' 个账户，'+openingEffect(result);setBusy(false);emit('changed');await load()}
 catch(e){if(!disposed&&own===epoch){preview.value=null;failure(e);error.value+=' · 请重新预览并核对账号时间'}}finally{if(!disposed&&own===epoch)setBusy(false)}}
function close(){if(!busy.value)preview.value=null}
function canLeave(){return !busy.value&&!preview.value&&(time.value===baseline||window.confirm('统一开盘时间尚未保存，确定离开？'))}
watch(()=>[props.market,props.sessionKey],()=>{epoch++;reader?.cancel();writer?.cancel();setBusy(false);preview.value=null;current.value=null;time.value='';baseline='';notice.value='';load()},{immediate:true})
onBeforeUnmount(()=>{disposed=true;epoch++;reader?.cancel();writer?.cancel();emit('busy-change',false)})
defineExpose({canLeave,refresh:load})
</script>
<template>
 <section class="admin-opening-times">
  <form class="uniform-opening" @submit.prevent="prepare"><div><h3>统一账户开盘时间</h3><p>顶级管理员统一全部账户，其他管理员统一自己及全部下级；下级之后仍可自行修改。北京时间。{{autoMode?'自动模式：已开盘期保留原安排。':'手动模式：未开奖的本期可反复修改，未到新开盘时间将恢复关盘。'}}</p></div><label>每日开盘<input v-model="time" type="time" step="1" required aria-label="统一每日开盘时间" :disabled="busy||loading||!current"></label><button type="submit" :disabled="busy||loading||!current">{{loading?'读取中…':'预览影响范围'}}</button></form>
  <p v-if="error" class="opening-error" role="alert">{{error}} <button :disabled="busy" @click="load">重新读取</button></p><p v-if="notice" class="opening-notice" role="status">{{notice}}</p>
  <div v-if="preview" class="uniform-opening-mask" @click.self="close" @keydown.esc.prevent="close"><section class="uniform-opening-modal issue-modal" role="dialog" aria-modal="true" aria-labelledby="uniform-title" :aria-busy="busy"><h3 id="uniform-title" ref="heading" tabindex="-1">确认统一{{market==='MACAU'?'澳门':'香港'}}开盘时间</h3><p>影响{{preview.allAccounts?'全平台账户':'自己及全部下级'}}，共 <b>{{preview.affectedAccounts}}</b> 个账户。</p><p>每日 <b>{{preview.openTime}}</b> 开盘，{{openingEffect(preview)}}。</p><p v-if="!preview.autoMode">未开奖本期按新时间重新判断当前期及新记录归期，已有订单保留原期号。</p><p>将覆盖这些账户的个人设置；用户之后仍可单独修改。新加入范围的账户继承适用的上级设置。</p><footer><button :disabled="busy" @click="close">取消</button><button :disabled="busy" @click="confirm">{{busy?'保存中…':'确认统一'}}</button></footer></section></div>
 </section>
</template>
