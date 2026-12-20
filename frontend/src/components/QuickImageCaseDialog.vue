<script setup>
import { createRequestId } from '../domain/requestId'
import {computed,nextTick,onBeforeUnmount,onMounted,ref,watch} from 'vue'
import {api} from '../api'
import {identity} from '../state/account'
import '../image-review.css'

const props=defineProps({item:{type:Object,required:true},canProcess:Boolean})
const emit=defineEmits(['close','changed','recorded'])
const labels={RECEIVED:'待核对',OCR_QUEUED:'等待识别',OCR_PROCESSING:'识别中',REVIEW_REQUIRED:'待修复',OCR_FAILED:'识别失败，待修复',RESOLVED:'已入单',ORDER_REMOVED:'关联单据已删除',REVOKED:'已撤回'}
const dialog=ref(null),original=ref(null),zoom=ref(1),rotation=ref(0),photoError=ref('')
const correction=ref(null),mode=ref('ocr'),imageError=ref(''),busy=ref(false),suggesting=ref(false),previewing=ref(false)
const suggestion=ref(null),pendingSuggestion=ref(null),undoText=ref(null),guidance=ref(''),preview=ref(null),acknowledged=ref(false)
const order=ref(null),orderError=ref(''),orderLoading=ref(false)
const processing=computed(()=>['OCR_QUEUED','OCR_PROCESSING'].includes(props.item.status))
const editable=computed(()=>props.canProcess&&['RECEIVED','REVIEW_REQUIRED','OCR_FAILED'].includes(props.item.status))
const owner=identity.account?.id
let disposed=false,generation=0,suggestionSequence=0,previewSequence=0,orderSequence=0,draftVersion=0,intent=null,trigger,overflow,interval
const controllers=new Set()
const money=value=>value==null?'—':Number(value).toFixed(2)
const linkedOrders=computed(()=>order.value?.linkedOrders||[])
const validPreview=computed(()=>preview.value?.text===correction.value?.trim()&&preview.value?.data.saveable)
async function timed(call){
  const controller=new AbortController();controllers.add(controller)
  const timeout=setTimeout(()=>controller.abort(),15000)
  try{return await call(controller.signal)}finally{clearTimeout(timeout);controllers.delete(controller)}
}
function active(current){return !disposed&&current===generation&&owner===identity.account?.id}
function close(){if(!busy.value)emit('close')}
function beginCorrection(){correction.value=props.item.ocrText||'';mode.value='manual';suggestion.value=null;pendingSuggestion.value=null;undoText.value=null;guidance.value='';imageError.value=''}
watch(correction,()=>{draftVersion++;previewSequence++;preview.value=null;previewing.value=false;acknowledged.value=false;imageError.value='';intent=null},{flush:'sync'})
async function suggest(){
  if(!editable.value||suggesting.value||busy.value)return
  if(correction.value===null)beginCorrection()
  const current=generation,sequence=++suggestionSequence,version=draftVersion,text=correction.value
  suggesting.value=true;imageError.value=''
  try{
    const data=await timed(signal=>api.post(`/api/bets/quick/image-cases/${props.item.id}/repair`,{}, {signal}))
    if(!active(current)||sequence!==suggestionSequence)return
    if(typeof data?.text!=='string'||!Array.isArray(data.fragments)||!data.fragments.every(row=>typeof row.original==='string'&&typeof row.text==='string'&&typeof row.needsReview==='boolean'&&Array.isArray(row.alternatives)))throw Error('修复建议不完整，请重试')
    suggestion.value=data
    if(version!==draftVersion||text!==props.item.ocrText){pendingSuggestion.value=data.text;guidance.value='检测到已有手工修改，修复建议已生成。采用建议将替换当前草稿，可撤销。'}
    else{undoText.value=correction.value;correction.value=data.text;guidance.value=data.text===text?'未找到可以确定的文字修正，请对照原图核对。':'修复建议已填入，可继续编辑或撤销。'}
  }catch(e){if(active(current)&&sequence===suggestionSequence)imageError.value=e.name==='AbortError'?'修复建议读取超时，请重试':e.message}
  finally{if(active(current)&&sequence===suggestionSequence)suggesting.value=false}
}
function applySuggestion(){if(pendingSuggestion.value===null)return;undoText.value=correction.value;correction.value=pendingSuggestion.value;pendingSuggestion.value=null;guidance.value='已采用修复建议，可撤销。'}
function undoSuggestion(){if(undoText.value===null)return;correction.value=undoText.value;undoText.value=null;pendingSuggestion.value=null;guidance.value='已恢复修复前的草稿。'}
async function analyze(){
  if(busy.value||previewing.value||!correction.value?.trim())return
  const current=generation,sequence=++previewSequence,text=correction.value.trim();previewing.value=true;imageError.value=''
  try{
    const data=await timed(signal=>api.post('/api/bets/quick/trace',{rawText:text,salespersonId:props.item.salespersonId,defaultLotteryCode:props.item.fallbackLotteryCode,issueNumber:props.item.sourceIssueNumber,annotations:[]},{signal}))
    if(!active(current)||sequence!==previewSequence||text!==correction.value.trim())return
    if(typeof data?.saveable!=='boolean'||typeof data.traceCheck!=='string'||!Number.isFinite(data.executableTotal))throw Error('修正预览不完整，请重试')
    preview.value={text,data};if(!data.saveable)imageError.value='文字仍有未识别或待核内容，请对照原图修改后重新预览。'
  }catch(e){if(active(current)&&sequence===previewSequence)imageError.value=e.name==='AbortError'?'修正预览超时，请重试':e.message}
  finally{if(active(current)&&sequence===previewSequence)previewing.value=false}
}
async function repair(){
  if((!editable.value&&!intent)||busy.value||!validPreview.value||!acknowledged.value)return
  const current=generation,text=correction.value.trim(),id=props.item.id
  intent??={rawText:text,requestId:createRequestId(),traceCheck:preview.value.data.traceCheck}
  busy.value=true;imageError.value=''
  try{
    const row=await timed(signal=>api.post(`/api/bets/quick/image-cases/${id}/repair`,intent,{signal}))
    if(!active(current))return
    correction.value=null;emit('changed',row)
  }catch(e){if(active(current)){imageError.value=e.status&&e.status<500?e.message:'修复接收结果尚未确认，请重试；相同请求不会重复入单';if(e.status&&e.status<500){preview.value=null;acknowledged.value=false;intent=null}}}
  finally{if(active(current))busy.value=false}
}
async function recognize(){
  if(!editable.value||busy.value)return
  const current=generation;busy.value=true;imageError.value=''
  try{const row=await timed(signal=>api.post(`/api/bets/quick/image-cases/${props.item.id}/recognize`,{},{signal}));if(active(current))emit('changed',row)}
  catch(e){if(active(current))imageError.value=e.name==='AbortError'?'识别接收结果尚未确认，请刷新状态后核对':e.message}
  finally{if(active(current))busy.value=false}
}
async function loadOrder(){
  if(!props.item.orderId||orderLoading.value||disposed||document.hidden)return
  const current=generation,sequence=++orderSequence,id=props.item.id
  orderLoading.value=true
  try{
    const row=await timed(signal=>api.get(`/api/bets/quick/image-cases/${id}/order`,{signal}))
    if(!active(current)||sequence!==orderSequence)return
    if(!row?.id||!Array.isArray(row.linkedOrders)||!row.linkedOrders.every(item=>item.id&&Array.isArray(item.items)))throw Error('关联单据回执不完整')
    order.value=row;orderError.value=''
  }catch(e){if(active(current)&&sequence===orderSequence){order.value=null;orderError.value=e.name==='AbortError'?'关联单据读取超时，请重试':e.message}}
  finally{if(active(current)&&sequence===orderSequence)orderLoading.value=false}
}
watch(()=>[props.item.id,props.item.orderId,props.item.status],()=>{orderSequence++;orderLoading.value=false;order.value=null;orderError.value='';if(props.item.orderId)loadOrder()},{immediate:true})
watch(()=>identity.account?.id,()=>emit('close'),{flush:'sync'})
function keys(event){
  if(original.value?.open)return
  if(event.key==='Escape'){event.preventDefault();event.stopPropagation();close();return}
  if(event.key!=='Tab')return
  const controls=[...dialog.value.querySelectorAll('button:not(:disabled),textarea:not(:disabled),input:not(:disabled),summary')].filter(el=>el.getClientRects().length)
  if(!controls.length){event.preventDefault();return}
  if(event.shiftKey&&document.activeElement===controls[0]){event.preventDefault();controls.at(-1).focus()}
  else if(!event.shiftKey&&document.activeElement===controls.at(-1)){event.preventDefault();controls[0].focus()}
}
async function openOriginal(){await nextTick();original.value?.showModal()}
onMounted(async()=>{trigger=document.activeElement;overflow=document.body.style.overflow;document.body.style.overflow='hidden';await nextTick();dialog.value?.querySelector('button[aria-label="关闭图片识别"]')?.focus();interval=setInterval(loadOrder,2000)})
onBeforeUnmount(()=>{disposed=true;generation++;for(const controller of controllers)controller.abort();clearInterval(interval);document.body.style.overflow=overflow;if(owner===identity.account?.id&&trigger?.isConnected)trigger.focus()})
</script>

<template>
  <Teleport to="body">
    <div class="image-case-backdrop" @click.self="close" @keydown="keys">
      <section ref="dialog" class="image-case-dialog" role="dialog" aria-modal="true" aria-label="图片识别">
        <header class="image-case-header"><div class="image-case-title"><span class="image-case-brand" aria-hidden="true">▤</span><div><h2>图片导入</h2><p>{{ item.conversationName||'对照原图完成核对' }}</p></div></div><div class="image-case-header-actions"><span class="image-case-status">{{ labels[item.status]||item.status }}</span><button class="image-case-close" aria-label="关闭图片识别" :disabled="busy" @click="close">×</button></div></header>
        <div class="image-case-columns">
          <section class="image-case-photo-card" aria-label="待核对原图"><div class="image-case-card-heading"><h3>原始图片 <span class="image-case-format">{{ item.contentType?.split('/')[1]?.toUpperCase()||'图片' }}</span></h3><div class="image-case-zoom" aria-label="图片查看"><button aria-label="缩小图片" :disabled="zoom===1||!!photoError" @click="zoom=Math.max(1,zoom-.25)">−</button><button aria-label="图片适应窗口" @click="zoom=1">{{ Math.round(zoom*100) }}%</button><button aria-label="放大图片" :disabled="zoom===3||!!photoError" @click="zoom=Math.min(3,zoom+.25)">＋</button><button aria-label="顺时针旋转图片90度" :disabled="!!photoError" @click="rotation=(rotation+90)%360">↻ 旋转</button></div></div>
            <div class="image-case-photo"><div v-if="item.imageUrl&&!photoError" class="image-case-photo-stage" :style="{width:`${zoom*100}%`,height:`${zoom*100}%`}"><img :src="item.imageUrl" alt="已保存的订单原图" :class="{sideways:rotation%180!==0}" :style="{transform:`rotate(${rotation}deg)`}" @error="photoError='原图读取失败，请关闭后重新打开'" /></div><p v-else class="image-case-error">{{ photoError||'原图不可用' }}</p></div>
            <div class="image-case-photo-footer"><button class="image-case-open-original" :disabled="!!photoError" @click="openOriginal">打开原图</button><span>对照原图核对号码与金额</span></div>
          </section>
          <section class="image-case-review" aria-label="图片文字核对与录入">
            <div class="image-case-review-heading"><h3>图片识别与核对</h3><p>对照原图核对文字，需要调整时可继续修复单据。</p></div>
            <div class="image-case-methods" role="group" aria-label="录入方式"><button class="image-case-method" :class="{active:mode==='manual'}" :aria-pressed="mode==='manual'" @click="mode='manual';if(editable&&correction===null)beginCorrection()">手工录入</button><button class="image-case-method" :class="{active:mode==='ocr'}" :aria-pressed="mode==='ocr'" @click="mode='ocr'">智能识别 <span class="image-case-ocr-dot" :class="{ready:item.ocrText?.trim()}" /></button></div>
            <div v-if="mode==='ocr'" class="image-case-ocr-action" :class="{running:processing,failed:item.status==='OCR_FAILED'}"><div class="image-case-ocr-action-heading"><span class="image-case-scan-icon" aria-hidden="true">▣</span><div role="status"><strong>{{ processing?'正在识别图片':item.ocrText?.trim()?'识别完成':'提取图片文字' }}</strong><p v-if="!item.ocrAvailable">当前环境未配置 OCR，请手工录入文字后核对提交。</p><p v-else-if="processing">图片正在识别并复算，请勿重复手工录单。</p><p v-else-if="item.status==='RESOLVED'">图片已识别并入单，请核对下方订单金额和原图。</p><p v-else>请对照原图核对文字，修改内容会保留在当前页面。</p></div></div><button v-if="editable&&item.ocrAvailable&&['RECEIVED','OCR_FAILED'].includes(item.status)" class="image-case-recognize" :disabled="busy" @click="recognize">重新识别 →</button></div>
            <p v-if="item.errorMessage" class="image-case-error" role="alert">{{ item.errorMessage }}</p><p v-if="imageError" class="image-case-error" role="alert">{{ imageError }}</p>
            <label v-if="item.ocrText" class="image-review-field">识别原文<textarea :value="item.ocrText" readonly aria-label="图片识别文字" rows="3" /></label>
            <button v-if="editable&&correction===null" class="image-case-recognize" @click="beginCorrection">使用文字人工核对</button>
            <div v-if="correction!==null" class="image-review-correction">
              <div class="image-case-editor-label"><strong>修复结果</strong><button class="image-case-open-original" :disabled="suggesting||busy||!item.ocrText?.trim()" @click="suggest">{{ suggesting?'正在生成建议…':'自动复核文字' }}</button></div>
              <p v-if="guidance" class="image-review-guidance" role="status">{{ guidance }}</p>
              <div v-if="pendingSuggestion!==null" class="image-review-pending"><strong>修复建议</strong><pre>{{ pendingSuggestion }}</pre><button class="button button-light" :disabled="busy" @click="applySuggestion">采用建议</button></div>
              <div v-if="suggestion" class="image-review-suggestions"><p>{{ suggestion.note }}</p><details v-if="suggestion.fragments.some(row=>row.needsReview)"><summary>查看改动与疑点</summary><article v-for="(fragment,i) in suggestion.fragments.filter(row=>row.needsReview)" :key="i"><b>当前建议：{{ fragment.text }}</b><span>原识别：{{ fragment.original }}</span><span>请对照原图核对文字、号码和金额。</span></article></details><button class="image-case-open-original" :disabled="undoText===null||busy" @click="undoSuggestion">撤销自动修复</button></div>
              <label class="image-review-field">人工修正文字<textarea v-model="correction" :disabled="busy" aria-label="人工修正图片文字" maxlength="20000" rows="5" /></label>
              <details><summary>查看原文与修改对比</summary><div class="image-review-comparison"><div><b>原识别文字</b><pre>{{ item.ocrText||'未识别到文字' }}</pre></div><div><b>当前草稿</b><pre>{{ correction }}</pre></div></div></details>
              <button class="image-case-recognize" :disabled="busy||previewing||!correction.trim()" @click="analyze">{{ previewing?'正在预览…':'预览修正结果' }}</button>
              <p v-if="preview" class="image-review-preview" role="status">修正预览：{{ preview.data.executableBetCount }} 注 · {{ money(preview.data.executableTotal) }} 元<span v-if="!preview.data.saveable"> · 尚有待核内容</span></p>
              <label class="image-review-ack"><input v-model="acknowledged" type="checkbox" :disabled="busy||!validPreview" />我已对照原图核对文字、号码和金额</label>
              <button class="image-case-recognize" :disabled="busy||!validPreview||!acknowledged" @click="repair">{{ busy?'正在提交…':'确认修复并入单' }}</button>
            </div>
            <section v-if="item.orderId" class="image-review-orders" aria-label="图片关联单据"><h4>关联单据</h4><p v-if="orderLoading&&!order" role="status">正在读取关联单据…</p><p v-if="orderError" class="image-case-error" role="alert">{{ orderError }} <button class="image-case-open-original" @click="loadOrder">重试读取</button></p><article v-for="row in linkedOrders" :key="row.id" :data-linked-order-id="row.id"><header><b>{{ row.playName }} · {{ row.issueNumber }}</b><strong>{{ money(row.amount) }} 元</strong></header><small>单据 #{{ row.id }} · {{ row.status==='PENDING'?'待结算':row.status }}</small><p>{{ row.rawText||row.selectionText }}</p><div v-for="item in row.items" :key="item.id" class="image-review-order-item"><span>{{ item.selectionText }}</span><b>{{ money(item.amount) }}</b></div></article></section>
            <p v-if="item.status==='ORDER_REMOVED'||item.status==='REVOKED'" class="image-review-guidance">{{ labels[item.status] }}，原图仅供核对。</p>
            <footer class="image-review-footer"><small>状态：{{ labels[item.status]||item.status }}<template v-if="item.ocrEngine"> · {{ item.ocrEngine }}</template></small><button class="button button-light" :disabled="busy" @click="close">关闭</button></footer>
          </section>
        </div>
      </section>
      <dialog ref="original" class="image-case-original" aria-label="原图预览" @cancel.stop @click.stop><header><strong>原图预览</strong><button autofocus @click="original.close()">关闭原图 ×</button></header><div class="image-case-original-body"><img :src="item.imageUrl" alt="原始图片完整预览" /></div></dialog>
    </div>
  </Teleport>
</template>
