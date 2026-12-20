<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../api'
import QuickTraceResult from './QuickTraceResult.vue'
import { traceMoney } from '../domain/quickTraceDisplay'
import '../quick-trace.css'

const props = defineProps({ row: { type: Object, required: true }, mode: { type: String, default: 'process' } })
const emit = defineEmits(['close', 'recorded'])
const raw = ref(props.row.rawText || ''), result = ref(null), error = ref(''), busy = ref(false), saving = ref(false)
const annotations = ref([]), candidates = ref([]), savedReviews = ref([]), closeButton = ref(null), dialog = ref(null)
const modifying = computed(() => props.mode === 'modify')
const title = computed(() => modifying.value ? '新解析器重解析' : '解析过程')
const regionName = value => ({ MACAU: '澳门', HONG_KONG: '香港', HONGKONG: '香港', DEFAULT: props.row.lotteryCode === 'MACAU' ? '澳门' : '香港' })[value] || value
const signature = () => JSON.stringify([raw.value, annotations.value, props.row.id, props.row.rawText, props.row.issueNumber, props.row.salespersonId, props.row.lotteryCode, modifying.value])
const canSave = computed(() => modifying.value && result.value?.saveable && result.value.signature === signature() && !busy.value && !saving.value)
let generation = 0, controller, intent, oldOverflow, trigger
function invalidate() { generation++; controller?.abort(); busy.value = false; result.value = null; error.value = ''; intent = null }
watch(raw, () => { invalidate(); annotations.value = []; candidates.value = [] }, { flush: 'sync' })
function annotationChanged() {
  // Keep the source/result and remaining checkboxes visible until re-analysis.
  // The changed signature still invalidates any previous save confirmation.
  generation++; controller?.abort(); busy.value = false; error.value = ''; intent = null
}
async function analyze() {
  if (busy.value || saving.value || !raw.value.trim()) return
  const current = ++generation, snapshot = signature()
  controller?.abort(); controller = new AbortController(); busy.value = true; error.value = ''; result.value = null
  try {
    const data = await api.post('/api/bets/quick/trace', { orderId: props.row.id, rawText: raw.value, annotations: annotations.value, wholeSource: true }, { signal: controller.signal })
    if (current !== generation || signature() !== snapshot) return
    result.value = { ...data, signature: snapshot }
    if (!annotations.value.length) candidates.value = data.parseResult.unresolvedBlocks.filter(block => block.reason === 'UNCLASSIFIED_BOUNDARY_TEXT').map(block => block.sourceSpan)
  } catch (e) { if (current === generation && e.name !== 'AbortError') error.value = e.message }
  finally { if (current === generation) busy.value = false }
}
async function save() {
  if (!canSave.value) return
  saving.value = true; error.value = ''
  if (!intent) intent = { rawText: raw.value, originalRawText: props.row.rawText, fallbackLotteryCode: props.row.lotteryCode,
    annotations: [], traceCheck: result.value.traceCheck, acknowledgeSourceDeletions: result.value.sourceHasDeletions === true, requestId: createRequestId() }
  try {
    const receipt = await api.put(`/api/bets/tema/${encodeURIComponent(props.row.id)}/save-modification`, intent)
    emit('recorded', receipt); emit('close')
  } catch (e) {
    if (!e.status || e.status >= 500) error.value = '保存结果尚未确认；再次保存会使用相同请求，不会重复修改。'
    else { result.value = null; intent = null; error.value = `${e.message}。请重新试算，原单变化时请关闭后重新打开。` }
  } finally { saving.value = false }
}
function close() { if (!saving.value) emit('close') }
async function loadInterpretation(text) { if (busy.value || saving.value) return; raw.value = text; await nextTick(); analyze() }
function handleKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); close(); return }
  if (event.key !== 'Tab') return
  const controls = [...dialog.value.querySelectorAll('button:not([disabled]),textarea:not([disabled]),input:not([disabled]),summary')].filter(el => el.getClientRects().length)
  const first = controls[0], last = controls.at(-1)
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus() }
}
onMounted(async () => {
  trigger = document.activeElement; oldOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden'
  await nextTick(); closeButton.value?.focus()
  try {
    const rows = await api.get(`/api/bets/quick/text-review/${encodeURIComponent(props.row.id)}`)
    savedReviews.value = rows.filter(row => row.originalText === raw.value)
    if (!modifying.value) {
      annotations.value = savedReviews.value.map(row => ({ start: row.rangeStart, end: row.rangeEnd, text: row.annotationText }))
      candidates.value = annotations.value.map(row => ({ ...row }))
    }
  } catch (e) { error.value = e.message; return }
  if (generation === 0) analyze()
})
onBeforeUnmount(() => { generation++; controller?.abort(); document.body.style.overflow = oldOverflow; trigger?.focus?.() })
</script>

<template>
  <Teleport to="body">
    <div class="trace-modal-mask quick-trace-presentation" @click.self="close" @keydown="handleKeys">
      <section ref="dialog" class="trace-modal" :class="{ modifying }" role="dialog" aria-modal="true" :aria-label="title">
        <header class="trace-modal-header"><div class="trace-modal-title"><span class="trace-icon">🔎</span><div><h2>{{ title }}</h2><small>订单 #{{ row.id }} · 当前规则核对</small></div></div><div class="trace-order-meta"><span class="market" :class="row.lotteryCode==='MACAU'?'macau':'hong-kong'">{{regionName(row.lotteryCode)}}</span><span>期号 <b>{{row.issueNumber}}</b></span><span>业务员 <b>{{row.salespersonName}}</b></span><span>原金额 <b>¥ {{traceMoney(row.totalAmount)}}</b></span><span class="status" :class="({RECORDED:'pending',PENDING:'pending',SETTLED:'settled',CANCELLED:'cancelled',ERROR:'error'})[row.status]">{{({RECORDED:'待开奖',PENDING:'待开奖',SETTLED:'已结算',CANCELLED:'已取消',ERROR:'解析错误'})[row.status]||row.status}}</span></div><button ref="closeButton" class="trace-close" type="button" aria-label="关闭解析过程" :disabled="saving" @click="close"><i/><i/></button></header>
        <div v-if="row.status==='ERROR'&&row.errorMessage" class="stored-error"><b>原订单错误</b><span>{{row.errorMessage}}</span></div>
        <div class="trace-modal-scroll">
          <section class="trace-page embedded">
            <section class="trace-input-card">
              <div class="section-heading"><div><small>第 1 步</small><h2>读取原文</h2></div><span class="safe-badge">{{ modifying ? '试算后可确认入库' : '可修改后重算 · 不入库' }}</span></div>
              <div class="raw-editor"><textarea v-model="raw" aria-label="解析原文" rows="4" placeholder="粘贴业务原文" maxlength="20000" :disabled="saving" @keydown.ctrl.enter.prevent="analyze" @keydown.meta.enter.prevent="analyze"/><small>{{ raw.length }} 字</small></div>
              <div class="input-actions"><span>{{ modifying ? '按当前文字试算，确认后替换原订单。' : '完整保留订单原文，并按管理员已发布规则重新计算。' }}</span><div><button :disabled="busy||saving" @click="raw=row.rawText;analyze()">恢复订单原文</button><button class="analyze" :disabled="busy||saving||!raw.trim()" @click="analyze">{{ busy?'解析中…':result?'重新解析':'开始解析' }}</button></div></div>
              <p v-if="error" role="alert" class="trace-error">{{ error }}</p>
            </section>
            <p v-if="modifying && result?.sourceHasDeletions" class="trace-error">该来源有删除记录。保存将按当前原文重新生成全部条目，请核对是否需要恢复这些内容。</p>
            <QuickTraceResult v-if="result" :result="result" :region-name="regionName" :busy="busy||saving" @interpretation="loadInterpretation">
              <section v-if="!modifying && candidates.length" class="annotation-review"><h3>{{savedReviews.length?'本单确认记录':'核对附言'}}</h3><p>原文始终保留。只有勾选的片段作为本单附言，不会新增全局噪音规则。</p><label v-for="candidate in candidates" :key="candidate.start"><input v-model="annotations" type="checkbox" :value="{start:candidate.start,end:candidate.end,text:candidate.text}" :disabled="busy||savedReviews.length>0" @change="annotationChanged"><span>“{{candidate.text}}”仅作为本单附言</span></label><button v-if="!savedReviews.length" :disabled="busy||!annotations.length" @click="analyze">预览确认后的完整账单</button></section>
            </QuickTraceResult>
            <section v-if="!result" class="trace-empty"><i>⌁</i><h2>等待解析</h2><p>解析后会直接显示投注内容和金额结果。</p></section>
          </section>
        </div>
        <footer class="trace-modal-footer"><span>{{ modifying ? '试算成功后可确认替换原订单' : '本页只读核对' }}</span><button :disabled="saving" @click="close">{{ modifying?'取消':'完成查看' }}</button><button v-if="modifying" :disabled="!canSave" @click="save">{{ saving?'保存中…':'保存入库' }}</button></footer>
      </section>
    </div>
  </Teleport>
</template>
