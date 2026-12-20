<script setup>
import { createRequestId } from '../domain/requestId'
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'

const props = defineProps({ row: { type: Object, required: true }, fallbackLotteryCode: { type: String, required: true }, initialText: { type: String, default: undefined } })
const emit = defineEmits(['close', 'recorded'])
const raw = ref(String(props.initialText ?? props.row.raw ?? props.row.rawText ?? props.row.selectionText ?? ''))
const saving = ref(false), error = ref(''), needsDeletionReview = ref(false), acknowledgeDeletions = ref(false)
const dialog = ref(null), closeButton = ref(null)
const owner = identity.account?.id
let generation = 0, controller, intent = null, candidate = null, disposed = false, trigger, oldOverflow
const signature = () => JSON.stringify([owner, props.row.id, props.row.rawText ?? '', props.row.issueNumber, props.row.salespersonId, props.row.lotteryCode, props.fallbackLotteryCode, raw.value])

function invalidate() {
  generation++; controller?.abort(); controller = null; intent = null; candidate = null
  saving.value = false; error.value = ''; needsDeletionReview.value = false; acknowledgeDeletions.value = false
}
watch(raw, invalidate, { flush: 'sync' })
watch(() => identity.account?.id, () => { invalidate(); emit('close') }, { flush: 'sync' })
watch(() => [props.row.id, props.row.rawText, props.row.revision, props.row.issueNumber, props.row.salespersonId, props.row.lotteryCode, props.fallbackLotteryCode], () => {
  invalidate(); emit('close')
}, { flush: 'sync' })

async function save() {
  if (saving.value || disposed || identity.account?.id !== owner) return
  const current = ++generation, snapshot = signature(), abort = new AbortController()
  controller?.abort(); controller = abort; saving.value = true; error.value = ''
  let phase = 'trace', timedOut = false
  const timeout = setTimeout(() => { timedOut = true; abort.abort() }, 15000)
  const active = () => !disposed && current === generation && identity.account?.id === owner && signature() === snapshot
  try {
    await nextTick()
    if (!active()) return
    dialog.value?.focus()
    // A retry of an uncertain write must use the exact original receipt key and payload.
    if (!intent) {
      if (!candidate || candidate.signature !== snapshot) {
        const data = await api.post('/api/bets/quick/trace', { orderId: props.row.id, rawText: raw.value, annotations: [], wholeSource: true }, { signal: abort.signal })
        if (!active()) return
        if (!data || typeof data.saveable !== 'boolean' || typeof data.traceCheck !== 'string' || !/^[a-f0-9]{64}$/.test(data.traceCheck)) throw new Error('核对结果不完整，请重试')
        if (!data.saveable) {
          candidate = null
          error.value = '原文仍有未识别或待核内容，请修改后保存。'
          return
        }
        candidate = { signature: snapshot, traceCheck: data.traceCheck, sourceHasDeletions: data.sourceHasDeletions === true }
      }
      needsDeletionReview.value = candidate.sourceHasDeletions
      if (candidate.sourceHasDeletions && !acknowledgeDeletions.value) {
        error.value = '该来源有删除记录。保存会按当前原文重新生成全部条目，请确认是否恢复这些内容。'
        return
      }
      intent = { rawText: raw.value, originalRawText: props.row.rawText ?? '', fallbackLotteryCode: props.fallbackLotteryCode,
        annotations: [], traceCheck: candidate.traceCheck, acknowledgeSourceDeletions: candidate.sourceHasDeletions && acknowledgeDeletions.value, requestId: createRequestId() }
    }
    phase = 'save'
    const receipt = await api.put(`/api/bets/tema/${encodeURIComponent(props.row.id)}/save-modification`, intent, { signal: abort.signal })
    if (!active()) return
    if (!receipt || typeof receipt.reviewId !== 'string' || !Array.isArray(receipt.orderIds) || !receipt.orderIds.length) throw new Error('保存回执不完整')
    emit('recorded', receipt); emit('close')
  } catch (failure) {
    if (!active()) return
    if (phase === 'save' && (!failure.status || failure.status >= 500)) {
      error.value = `${timedOut ? '保存请求超时，' : ''}保存结果尚未确认；再次保存会使用相同请求，不会重复修改。`
    } else {
      intent = null; candidate = null
      error.value = timedOut ? '原文核对超时，请重试。' : `${failure.message || '保存失败，请重试'}${phase === 'save' ? '。原单变化时请关闭后重新打开。' : ''}`
    }
  } finally {
    clearTimeout(timeout)
    if (active()) { saving.value = false; controller = null; await nextTick(); if (!dialog.value?.contains(document.activeElement)) closeButton.value?.focus() }
  }
}
function close() { if (!saving.value) emit('close') }
function handleKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); return }
  if (event.key !== 'Tab') return
  const controls = [...dialog.value.querySelectorAll('button:not([disabled]),textarea:not([disabled]),input:not([disabled])')].filter(element => element.getClientRects().length)
  if (!controls.length) { event.preventDefault(); dialog.value.focus(); return }
  if (event.shiftKey && (document.activeElement === controls[0] || document.activeElement === dialog.value)) { event.preventDefault(); controls.at(-1).focus() }
  else if (!event.shiftKey && (document.activeElement === controls.at(-1) || document.activeElement === dialog.value)) { event.preventDefault(); controls[0].focus() }
}
onMounted(async () => {
  trigger = document.activeElement; oldOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden'
  await nextTick(); if (!disposed) closeButton.value?.focus()
})
onBeforeUnmount(() => {
  disposed = true; generation++; controller?.abort(); document.body.style.overflow = oldOverflow
  if (identity.account?.id === owner && trigger?.isConnected) trigger.focus?.()
})
</script>

<template>
  <Teleport to="body">
    <div class="order-text-mask" @click.self="close" @keydown="handleKeys">
      <section ref="dialog" class="order-text-dialog" role="dialog" aria-modal="true" aria-labelledby="order-text-title" :aria-busy="saving" tabindex="-1">
        <header><h3 id="order-text-title">新解析器重解析</h3><button ref="closeButton" type="button" :disabled="saving" @click="close">关闭</button></header>
        <p>单号：{{ row.id }}</p>
        <textarea v-model="raw" :disabled="saving" rows="6" maxlength="20000" aria-label="订单原文" />
        <label v-if="needsDeletionReview" class="order-text-review"><input v-model="acknowledgeDeletions" type="checkbox" :disabled="saving">我已核对，允许按原文重新生成已删除的条目</label>
        <p v-if="error" role="alert">{{ error }}</p>
        <footer><button type="button" :disabled="saving" @click="save">{{ saving ? '保存中…' : '保存修改' }}</button></footer>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.order-text-mask{position:fixed;inset:0;z-index:1200;display:grid;place-items:center;padding:18px;background:#0007}
.order-text-dialog{box-sizing:border-box;width:min(720px,100%);max-height:calc(100dvh - 36px);overflow:auto;padding:16px;border-radius:9px;background:#fff;color:#303133;outline:none}
.order-text-dialog header{display:flex;align-items:center;justify-content:space-between;gap:12px}
.order-text-dialog h3{margin:4px 0 16px;font-size:18px}
.order-text-dialog header button{border:0;background:none;color:#606266;cursor:pointer}
.order-text-dialog p{margin:0 0 8px;color:#909399;font-size:13px;overflow-wrap:anywhere}
.order-text-dialog textarea{box-sizing:border-box;display:block;width:100%;min-height:145px;padding:10px;resize:vertical;border:1px solid #cbdde0;border-radius:8px;background:#fff;color:#29434b;font:13px/1.6 ui-monospace,monospace}
.order-text-dialog footer{display:flex;justify-content:flex-end;margin-top:12px}
.order-text-dialog footer button{padding:8px 22px;border:0;border-radius:5px;background:#168b91;color:#fff;cursor:pointer}
.order-text-dialog button:disabled{opacity:.5;cursor:default}
.order-text-dialog p[role=alert]{margin-top:8px;color:#c0392b;line-height:1.6}
.order-text-review{display:flex;align-items:flex-start;gap:6px;margin:12px 0 8px;color:#945419;font-size:13px;line-height:1.6}
.order-text-review input{margin-top:4px;flex:0 0 auto}
.order-text-dialog :focus-visible{outline:2px solid #168b91;outline-offset:2px}
</style>
