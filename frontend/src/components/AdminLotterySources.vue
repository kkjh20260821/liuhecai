<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,nextTick,onBeforeUnmount,reactive,ref,watch} from 'vue'
import {api} from '../api'
import {securityBoundedRead} from '../domain/adminSecurity'
import {sourceListing,sourceConfiguration,sourceTestResult,sourceFields,sourceStatus,sourceTime} from '../domain/lotterySources'
import '../admin-lottery-sources.css'
const props=defineProps({sessionKey:String,embedded:Boolean}),emit=defineEmits(['session-expired','busy-change'])
const dialog=ref(null),opened=ref(false),market=ref('MACAU'),data=ref(null),loading=ref(false),busy=ref(false),error=ref(''),notice=ref(''),editing=ref(false),editingId=ref(null),result=ref(null),testing=ref(null),uncertain=ref(false),conflict=ref(false)
const empty=()=>({name:'',endpoint:'',format:'UNITE49',priority:20,enabled:false,revision:0})
const draft=reactive(empty()),marketName=computed(()=>market.value==='MACAU'?'澳门':'香港'),primary=computed(()=>data.value?.sources.find(row=>row.enabled)?.id)
const example=computed(()=>JSON.stringify({lotteryCode:market.value,drawnIssueNumber:'2026269',drawDate:'2026-09-26',numbers:['19','40','36','05','38','16','22'],nextIssueNumber:'2026270',nextDrawDate:'2026-09-27'},null,2))
let disposed=false,epoch=0,readSequence=0,request,writeRequest,draftBaseline='',requestId='',pendingPayload=null
const dirty=computed(()=>editing.value && JSON.stringify(sourceFields(draft))!==draftBaseline)
const path=(suffix='')=>'/api/admin/lottery/sources'+suffix+'?lotteryCode='+market.value
function setBusy(value){busy.value=value;emit('busy-change',value)}
function failed(e){error.value=e.message||'读取失败';if(e.status===401||e.status===403){epoch++;request?.cancel();data.value=null;result.value=null;editing.value=false;Object.assign(draft,empty());dialog.value?.close();opened.value=false;if(e.status===401)emit('session-expired')}}
async function load(){
 const own=epoch,sequence=++readSequence;request?.cancel();loading.value=true;error.value=''
 request=securityBoundedRead(signal=>api.get(path(),{signal}),10000)
 try{const value=sourceListing(await request.promise,market.value);if(!disposed && own===epoch && sequence===readSequence)data.value=value}
 catch(e){if(!disposed && own===epoch && sequence===readSequence)failed(e)}
 finally{if(!disposed && own===epoch && sequence===readSequence)loading.value=false}
}
async function open(code){if(busy.value)return;epoch++;request?.cancel();market.value=code;data.value=null;error.value='';notice.value='';result.value=null;editing.value=false;opened.value=true;await nextTick();dialog.value.showModal();await load()}
function canLeave(){return !busy.value && (!dirty.value||window.confirm('数据源编辑尚未保存，确定离开？'))}
function close(){if(!canLeave())return;epoch++;request?.cancel();dialog.value?.close();opened.value=false;loading.value=false;editing.value=false;pendingPayload=null}
function edit(row=null){if(busy.value)return;Object.assign(draft,row?sourceFields(row):empty());editingId.value=row?.id??null;editing.value=true;draftBaseline=JSON.stringify(sourceFields(draft));requestId=createRequestId();pendingPayload=null;uncertain.value=false;conflict.value=false;error.value='';notice.value=''}
function preset(kind){Object.assign(draft,{name:kind==='181649'?'181649 备用源':'自定义数据源',format:kind==='181649'?'UNITE49':'STANDARD_JSON',endpoint:kind==='181649'?`https://181649.com/49api/lottery-last?lotteryType=${market.value==='MACAU'?2:1}`:''})}
async function commit(row=null){
 if(busy.value||conflict.value)return
 const id=row?.id??editingId.value,payload=row?{...sourceFields(row),enabled:!row.enabled,requestId:createRequestId()}:pendingPayload||{...sourceFields(draft),requestId}
 if(!row)pendingPayload=payload
 const own=epoch;setBusy(true);error.value='';notice.value='';writeRequest=securityBoundedRead(signal=>id?api.put(path('/'+id),payload,{signal}):api.post(path(),payload,{signal}),10000)
 try{sourceConfiguration(await writeRequest.promise);if(disposed||own!==epoch)return;editing.value=false;uncertain.value=false;pendingPayload=null;notice.value='配置已保存';await load()}
 catch(e){if(!disposed && own===epoch){failed(e);if(!row){uncertain.value=!e.status||e.status>=500;conflict.value=e.status===409;if(uncertain.value)error.value+=' · 保存未确认，可重试原请求';if(conflict.value)error.value+=' · 请重新读取列表，再点击“编辑”核对当前配置'}else if(!e.status||e.status>=500)error.value+=' · 启停结果未确认，请刷新记录核对当前状态'}}
 finally{if(!disposed && own===epoch)setBusy(false);else if(!disposed)setBusy(false)}
}
async function test(row){
 if(busy.value)return;const own=epoch;setBusy(true);testing.value=row.id;result.value=null;error.value='';notice.value='';writeRequest=securityBoundedRead(signal=>api.post(path('/'+row.id+'/test'),{},{signal}),10000)
 try{const value=sourceTestResult(await writeRequest.promise);if(disposed||own!==epoch)return;result.value=value;await load()}
 catch(e){if(!disposed && own===epoch)failed(e)}
 finally{if(!disposed){setBusy(false);testing.value=null}}
}
function json(value){try{return JSON.stringify(JSON.parse(value),null,2)}catch{return value}}
function cancelEdit(){if(busy.value||!canLeave())return;editing.value=false;pendingPayload=null;uncertain.value=false;conflict.value=false}
watch(()=>props.sessionKey,()=>{epoch++;request?.cancel();writeRequest?.cancel();setBusy(false);dialog.value?.close();opened.value=false;data.value=null;result.value=null;editing.value=false;Object.assign(draft,empty())})
onBeforeUnmount(()=>{disposed=true;epoch++;request?.cancel();writeRequest?.cancel();dialog.value?.close();emit('busy-change',false)})
defineExpose({open,canLeave,refresh:()=>opened.value?load():undefined})
</script>
<template>
 <div class="dfh-lottery-sources">
  <section v-if="!embedded" class="source-launch"><div><h3>开奖数据源</h3><p>管理来源、优先级与读取记录</p></div><button @click="open('MACAU')">澳门数据源</button><button @click="open('HONG_KONG')">香港数据源</button></section>
  <dialog ref="dialog" class="source-dialog" aria-labelledby="source-title" @cancel.prevent="close" @click.self="close">
   <section class="source-panel" :aria-busy="busy||loading">
    <header class="source-header"><div><small>{{marketName}} · 开奖管理</small><h2 id="source-title">开奖数据源</h2><p>按优先级管理主源和备用源，测试读取完整开奖数据。</p></div><button type="button" aria-label="关闭数据源管理" :disabled="busy" @click="close">×</button></header>
    <div class="source-toolbar"><span>{{data?.active.sourceName?'最近采用：'+data.active.sourceName:'尚无多源同步记录'}}<small v-if="data?.active.adoptedAt">{{sourceTime(data.active.adoptedAt)}}</small></span><button v-if="data?.canManage" :disabled="busy" @click="edit()">＋ 添加数据源</button></div>
    <p v-if="error" class="source-error" role="alert">{{error}}</p><p v-if="notice" class="source-notice" role="status">{{notice}}</p><p v-if="loading" role="status">正在读取数据源…</p>
    <p v-if="data" class="source-note">{{data.note}}</p><p v-if="data && !data.canManage" class="source-note">配置影响全平台，仅总管理员可以修改和测试。</p>
    <div v-if="data" class="source-list"><article v-for="row in data.sources" :key="row.id" class="source-row" :class="{disabled:!row.enabled}"><div class="source-row-title"><span class="source-rank">{{row.priority}}</span><div><h3>{{row.name}} <small>{{row.enabled?(primary===row.id?'主源':'备用源'):'已停用'}}</small></h3><p>{{row.endpoint}}</p></div></div><div class="source-meta"><span>{{row.format==='UNITE49'?'49 图库兼容格式':'标准 JSON'}}</span><span>开奖结果 · 下一期期号 · 下期开奖日期</span></div><div v-if="data.canManage" class="source-actions"><button :disabled="busy||!data.testingAvailable" @click="test(row)">{{testing===row.id?'读取中…':'测试读取'}}</button><button :disabled="busy" @click="edit(row)">编辑</button><button :disabled="busy||conflict" @click="commit(row)">{{row.enabled?'停用':'启用'}}</button></div></article><p v-if="!data.sources.length" class="source-note">暂无来源，添加后可测试读取。</p></div>
    <form v-if="editing" class="source-editor" @submit.prevent="commit()"><h3>{{editingId?'编辑数据源':'添加数据源'}}</h3><div v-if="!editingId" class="source-presets"><span>快速填写</span><button type="button" :disabled="busy||uncertain" @click="preset('181649')">181649 备用源</button><button type="button" :disabled="busy||uncertain" @click="preset('standard')">标准 JSON</button></div><div class="source-fields"><label>名称<input v-model.trim="draft.name" required maxlength="80" :disabled="busy||uncertain||conflict" placeholder="例如：181649 备用源"></label><label>读取格式<select v-model="draft.format" :disabled="busy||uncertain||conflict"><option value="UNITE49">49 图库兼容格式</option><option value="STANDARD_JSON">标准 JSON</option></select></label><label class="source-url">接口地址<input v-model.trim="draft.endpoint" aria-label="接口地址" required type="url" :disabled="busy||uncertain||conflict" placeholder="https://网站/接口路径"><small>填写返回 JSON 的完整接口地址。</small></label><label>优先级<input v-model.number="draft.priority" aria-label="优先级" required type="number" min="0" max="1000000" step="1" :disabled="busy||uncertain||conflict"><small>数字越小越优先；相同优先级按添加顺序。</small></label><label class="source-enabled"><input v-model="draft.enabled" type="checkbox" :disabled="busy||uncertain||conflict">启用来源</label></div><details v-if="draft.format==='STANDARD_JSON'"><summary>查看标准 JSON 格式</summary><pre>{{example}}</pre></details><p class="source-note">新增来源默认停用。测试只读取并记录结果，不修改业务期号、开奖结果或触发结算。</p><footer><button type="button" :disabled="busy" @click="cancelEdit">取消编辑</button><button type="submit" :disabled="busy||conflict">{{busy?'处理中…':uncertain?'重试保存':'保存配置'}}</button></footer></form>
    <section v-if="result" class="source-result"><h3>{{result.sourceName}} · {{sourceStatus(result.status)}}</h3><p>{{result.message}}</p><template v-if="result.snapshot"><div class="source-result-grid"><span>已开奖期号<b>{{result.snapshot.drawnIssueNumber}}</b></span><span>下一期期号<b>{{result.snapshot.issueNumber}}</b></span><span>下期开奖日期<b>{{result.snapshot.nextDrawDate}}</b></span></div><div class="source-test-balls"><i v-for="(ball,i) in result.snapshot.winningNumbers" :key="i" :class="'ball-'+ball.color">{{ball.number}}</i></div></template></section>
    <section class="source-history"><header><h3>最近 30 条记录</h3><button :disabled="busy||loading" @click="load">刷新记录</button></header><div class="source-history-scroll"><table><thead><tr><th>时间 / 来源</th><th>操作</th><th>状态 / 说明</th></tr></thead><tbody><tr v-for="row in data?.logs||[]" :key="row.id"><td>{{sourceTime(row.createdAt)}}<small>{{row.sourceName}} · 配置 v{{row.revision}}</small></td><td>{{row.purpose==='TEST'?'测试读取':row.purpose==='CONFIG'?'配置修改':'自动同步'}}</td><td><b class="source-log-state" :class="row.status.toLowerCase()">{{sourceStatus(row.status)}}</b><small>{{row.message}}</small><details v-if="row.snapshot"><summary>查看采集数据</summary><pre>{{json(row.snapshot)}}</pre></details></td></tr></tbody></table><p v-if="data && !data.logs.length" class="source-note">暂无记录</p></div></section>
   </section>
  </dialog>
 </div>
</template>
