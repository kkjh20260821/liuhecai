<script setup>
import { createRequestId } from '../domain/requestId'
import {onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {playLabel} from '../domain/plays'
const props=defineProps({market:String,issue:String}),emit=defineEmits(['changed','busy','pending'])
const rows=ref([]),total=ref(0),page=ref(1),operationId=ref(''),loading=ref(false),busy=ref(false),error=ref(''),selected=ref([]),editor=ref(null),raw=ref(''),trace=ref(null),annotations=ref([]),ack=ref(false),deleteReason=ref(''),deleting=ref(false),pending=ref(null)
let disposed=false,controller,seq=0
watch(pending,value=>emit('pending',!!value),{flush:'sync'})
const url=suffix=>`/api/admin/lottery/issues/${props.issue}/reviews${suffix?'/'+suffix:''}?lotteryCode=${props.market}`
function lock(value){busy.value=value;emit('busy',value)}
async function request(run){const own=new AbortController();controller=own;const timeout=setTimeout(()=>own.abort(),10000);try{return await run(own.signal)}finally{clearTimeout(timeout)}}
async function load(){
 const own=++seq;loading.value=true;error.value=''
 try{const result=await request(signal=>api.get(url('')+'&page='+page.value,{signal}));if(disposed||own!==seq)return
  if(!result||!Array.isArray(result.rows)||!Number.isSafeInteger(result.total)||result.total<0||result.pageSize!==20||result.rows.some(r=>typeof r.id!=='string'||typeof r.rawText!=='string'||typeof r.amount!=='string'||typeof r.reviewCheck!=='string'))throw Error('待复核列表回执无效')
  rows.value=result.rows;total.value=result.total;operationId.value=result.operationId;selected.value=[]
 }catch(e){if(!disposed&&own===seq)error.value=e.message}finally{if(!disposed&&own===seq)loading.value=false}
}
function edit(row){if(busy.value||pending.value)return;editor.value=row;raw.value=row.rawText;trace.value=null;annotations.value=[];ack.value=false;error.value='';deleting.value=false}
function invalidate(){trace.value=null;ack.value=false;annotations.value=[]}
async function analyze(){
 if(!editor.value||busy.value||pending.value)return;lock(true);error.value='';trace.value=null;ack.value=false
 try{const r=await request(signal=>api.post(url(editor.value.id+'/trace'),{operationId:operationId.value,reviewCheck:editor.value.reviewCheck,rawText:raw.value,annotations:annotations.value,issueNumber:props.issue,defaultLotteryCode:props.market},{signal}));if(disposed)return
  if(!r||typeof r.traceCheck!=='string'||!Array.isArray(r.replacementConfigs)||!Array.isArray(r.canonicalCommands)||!Array.isArray(r.parseResult?.warnings)||!Array.isArray(r.parseResult?.unresolvedBlocks)||!Array.isArray(r.annotations)||!Number.isSafeInteger(r.executableBetCount)||!Number.isFinite(r.executableTotal)||typeof r.saveable!=='boolean')throw Error('解析结果回执无效');trace.value=r
 }catch(e){if(!disposed)error.value=e.message}finally{if(!disposed)lock(false)}
}
function annotation(block,checked){const span=block.sourceSpan;annotations.value=annotations.value.filter(a=>a.start!==span.start||a.end!==span.end);if(checked)annotations.value.push({...span});trace.value=null;ack.value=false}
async function transmit(){
 if(!pending.value||busy.value)return;lock(true);error.value=''
 try{const p=pending.value;const result=await request(signal=>p.method==='PUT'?api.put(url(p.id),p.body,{signal}):api.post(url('batch-delete'),p.body,{signal}));if(disposed)return
  if(!result||result.operationId!==operationId.value||result.status!=='REVIEW_WAIT'||!Number.isSafeInteger(result.reviewCount))throw Error('处理回执无效，请用相同请求重新确认')
  pending.value=null;editor.value=null;trace.value=null;deleting.value=false;deleteReason.value='';await load();emit('changed')
 }catch(e){if(!disposed){error.value=e.name==='AbortError'?'结果尚未确认，请重试同一请求':e.message;if(e.status&&e.status<500)pending.value=null}}
 finally{if(!disposed)lock(false)}
}
function save(){
 if(!trace.value?.saveable||!ack.value||busy.value||pending.value)return
 pending.value={method:'PUT',id:editor.value.id,body:{operationId:operationId.value,reviewCheck:editor.value.reviewCheck,requestId:createRequestId(),rawText:raw.value,originalRawText:editor.value.rawText,annotations:trace.value.annotations,issueNumber:props.issue,defaultLotteryCode:props.market,traceCheck:trace.value.traceCheck,ruleSetVersion:trace.value.ruleSetVersion,totalAmount:trace.value.executableTotal,betCount:trace.value.executableBetCount,acknowledgeCurrentConfig:true}};transmit()
}
function deleteSelected(){
 if(!deleteReason.value.trim()||!selected.value.length||busy.value||pending.value)return
 pending.value={method:'POST',body:{operationId:operationId.value,requestId:createRequestId(),reason:deleteReason.value.trim(),items:rows.value.filter(r=>selected.value.includes(r.id)).map(r=>({id:r.id,originalRawText:r.rawText,amount:r.amount,reviewCheck:r.reviewCheck}))}};transmit()
}
function turn(delta){if(busy.value||pending.value)return;page.value+=delta;editor.value=null;deleting.value=false;load()}
onMounted(load)
onBeforeUnmount(()=>{disposed=true;seq++;controller?.abort()})
</script>
<template>
 <section class="settlement-reviews" aria-label="结算待复核单" :aria-busy="busy||loading">
 <h3>待复核单 · {{total}} 单</h3><p>逐单处理原文；重新解析会采用当前业务员配置，并保留修正前记录。处理后请手动重试结算。</p>
 <p v-if="loading" role="status">正在读取待复核单…</p><p v-if="error" role="alert" class="review-error">{{error}}</p>
 <div v-if="pending" class="review-confirm"><p>上次处理结果尚未确认，重试会复用相同请求，不会重复修改。</p><button :disabled="busy" @click="transmit">重试同一复核请求</button></div>
 <div class="review-list"><article v-for="row in rows" :key="row.id" :data-review-order="row.orderId">
 <label><input v-model="selected" type="checkbox" :value="row.id" :disabled="busy||!!pending" :aria-label="`选择复核单 ${row.orderId}`">{{row.salesperson}} · 暂记 {{row.amount}} 元</label><small>{{row.ownerAccount}} · {{row.orderId}}</small><p class="review-error">{{row.reason}}</p><pre>{{row.rawText||'此单没有保存原文，请补填确认'}}</pre><button :disabled="busy||!!pending" @click="edit(row)">修改原文并复核</button>
 </article></div>
 <nav aria-label="待复核分页"><button :disabled="page<=1||busy||!!pending" @click="turn(-1)">上一页</button><span>第 {{page}} 页</span><button :disabled="page*20>=total||busy||!!pending" @click="turn(1)">下一页</button><button :disabled="busy||!!pending" @click="editor=null;load()">刷新待复核单</button></nav>
 <section v-if="editor" class="review-editor"><h4>修正 {{editor.orderId}}</h4><label>待复核原文<textarea v-model="raw" aria-label="待复核原文" rows="5" :disabled="busy||!!pending" @input="invalidate" /></label><button :disabled="busy||!!pending||!raw.trim()" @click="analyze">重新解析并核对</button>
 <template v-if="trace"><p>解析结果：{{trace.executableBetCount}} 注，共 {{trace.executableTotal.toFixed(2)}} 元</p><pre>{{trace.canonicalCommands.join('\n')}}</pre>
 <p v-for="(w,i) in trace.parseResult.warnings" :key="i" class="review-error">{{w.message}}</p>
 <label v-for="block in trace.parseResult.unresolvedBlocks.filter(b=>b.reason==='UNCLASSIFIED_BOUNDARY_TEXT')" :key="block.sourceSpan.start" class="review-check"><input type="checkbox" :disabled="busy||!!pending" @change="annotation(block,$event.target.checked)">将“{{block.sourceSpan.text}}”确认为附言后，重新解析</label>
 <h4>采用当前配置</h4><p>原单配置：赔率 {{trace.originalConfig?.oddsA??'缺失'}} / {{trace.originalConfig?.oddsB??'—'}}；返水 {{trace.originalConfig?.rebateRate??'缺失'}}%；占成 {{trace.originalConfig?.shareRate??'缺失'}}%。</p><div class="review-config"><table><thead><tr><th>玩法</th><th>赔率 A / B</th><th>返水 A / B (%)</th><th>占成 (%)</th></tr></thead><tbody><tr v-for="c in trace.replacementConfigs" :key="c.playCode"><td>{{playLabel(c.playCode)}}</td><td>{{c.configSnapshot.oddsA}} / {{c.configSnapshot.oddsB??'—'}}</td><td>{{c.configSnapshot.rebateRate}} / {{c.configSnapshot.rebateRateB??'—'}}</td><td>{{c.configSnapshot.shareRate}}</td></tr></tbody></table></div>
 <label class="review-check"><input v-model="ack" type="checkbox" :disabled="busy||!!pending||!trace.saveable">我已核对注数、金额及当前配置，确认替换此单</label><button :disabled="busy||!!pending||!trace.saveable||!ack" @click="save">确认保存复核</button></template></section>
 <section v-if="selected.length" class="review-delete"><button :disabled="busy||!!pending" @click="deleting=!deleting">删除所选无效单（{{selected.length}}）</button><template v-if="deleting"><p>将所选原单标记删除并保留审计记录，结算时不再计入这些单据。</p><label>删除原因<textarea v-model="deleteReason" aria-label="复核删除原因" maxlength="500" :disabled="busy||!!pending" /></label><button :disabled="busy||!!pending||!deleteReason.trim()" @click="deleteSelected">确认删除所选复核单</button></template></section>
 </section>
</template>
<style scoped>
.settlement-reviews{margin-top:14px;border:1px solid #dfe7f1;border-radius:10px;padding:14px}.settlement-reviews p{line-height:1.7}.review-list article{padding:12px 0;border-bottom:1px solid #e3eaf3}.review-list small{display:block;color:#78889c;margin-top:7px;overflow-wrap:anywhere}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#f5f8fc;border-radius:6px;padding:10px;font-family:inherit}.review-error{color:#b83c4a}.settlement-reviews nav{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:12px 0}.review-editor,.review-delete,.review-confirm{border-top:1px solid #e1e7ef;padding-top:12px;margin-top:12px}textarea{display:block;width:100%;box-sizing:border-box;border:1px solid #ced9e7;border-radius:7px;padding:10px;resize:vertical;margin:8px 0;font:inherit;min-height:70px}.review-check{display:flex;align-items:flex-start;gap:7px;margin:12px 0;line-height:1.7}input[type=checkbox]{accent-color:#2678dd}.review-config{overflow:auto}.review-config table{width:100%;white-space:nowrap;border-collapse:collapse}.review-config th,.review-config td{padding:8px;text-align:left;border-bottom:1px solid #e5ebf3}button{border:1px solid #dce4f0;border-radius:7px;background:#fff;padding:7px 12px;color:#476689;cursor:pointer}button:disabled{opacity:.5;cursor:default}
</style>
