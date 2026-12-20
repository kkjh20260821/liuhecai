<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { api } from '../api'
import { playLabel } from '../domain/plays'

const props = defineProps({ action: { type: Object, required: true }, compact: Boolean, readOnly: Boolean })
const ReferenceSettlementDialog=defineAsyncComponent(()=>import('./ReferenceSettlementDialog.vue'))
const settlementOpen=ref(false)
const emit = defineEmits(['close', 'recorded'])
const busy = ref(false), loading = ref(false), error = ref(''), items = ref([]), confirmItem = ref(null)
const dialog = ref(null), closeButton = ref(null), itemRevision = ref(props.action.row?.revision || 0)
const money = value => value == null ? '—' : Number(value).toFixed(2)
const mode = props.action.mode
const title = computed(() => mode === 'items' ? '投注子项' : props.compact ? '确认' : props.action.rows.length === 1 ? '删除这条订单？' : `删除选中的 ${props.action.rows.length} 条订单？`)
const deleteLabel = computed(() => props.compact ? '确定' : props.action.rows.length === 1 ? '确认删除' : '全部删除')
let requestId = createRequestId(), itemIntent, controller, disposed = false, trigger, overflow
function close() { if (!busy.value) emit('close') }
async function timed(call) {
  controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), 20000)
  try { return await call(controller.signal) }
  finally { clearTimeout(timer) }
}
function failure(e, operation) {
  error.value = !e.status || e.status >= 500 ? `${operation}结果尚未确认，请刷新后核对；重试将使用相同请求。` : e.message
}
async function loadItems() {
  loading.value = true
  try {
    const rows = await api.get(`/api/bets/tema/${encodeURIComponent(props.action.row.id)}/items`)
    if (disposed) return false
    items.value = rows
    if (rows.length) itemRevision.value = rows[0].orderRevision
    return true
  } catch (e) { error.value = `明细读取失败：${e.message}，请刷新重试`; return false }
  finally { loading.value = false }
}
async function submit() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    if (mode === 'delete-current') {
      const query = new URLSearchParams({ lotteryCode: props.action.context.lotteryCode, issueNumber: props.action.context.issueNumber,
        salespersonId: props.action.context.salespersonId || '', expectedViewRevision: props.action.viewRevision, requestId })
      await timed(signal => api.delete(`/api/bets/tema/current?${query}`, { signal }))
    } else if (!props.compact && props.action.rows.length === 1) {
      const row = props.action.rows[0], query = new URLSearchParams({ requestId, expectedRevision: String(row.revision || 0) })
      await timed(signal => api.delete(`/api/bets/tema/${encodeURIComponent(row.id)}?${query}`, { signal }))
    } else {
      await timed(signal => api.post('/api/bets/tema/batch-delete', { requestId, orderIds: props.action.rows.map(row => row.id), expectedRevisions: Object.fromEntries(props.action.rows.map(row => [row.id, row.revision || 0])) }, { signal }))
    }
    emit('recorded'); emit('close')
  } catch (e) { failure(e, '删除') }
  finally { busy.value = false }
}
function askItem(item) { confirmItem.value = item; itemIntent = { requestId: createRequestId(), expectedRevision: String(itemRevision.value) }; error.value = '' }
async function deleteItem() {
  if (busy.value || !confirmItem.value) return
  busy.value = true; error.value = ''
  try {
    const query = new URLSearchParams(itemIntent)
    await timed(signal => api.delete(`/api/bets/tema/${encodeURIComponent(props.action.row.id)}/items/${encodeURIComponent(confirmItem.value.id)}?${query}`, { signal }))
    emit('recorded')
    if (await loadItems()) { confirmItem.value = null; itemIntent = null; if (!items.value.length) emit('close') }
    else error.value = `删除已提交；${error.value}`
  } catch (e) { failure(e, '删除子项') }
  finally { busy.value = false }
}
function handleKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); close(); return }
  if (event.key !== 'Tab') return
  const controls = [...dialog.value.querySelectorAll('button:not([disabled]),textarea:not([disabled])')].filter(el => el.getClientRects().length)
  const first = controls[0], last = controls.at(-1)
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus() }
}
onMounted(async () => { trigger = document.activeElement; overflow = document.body.style.overflow; document.body.style.overflow = 'hidden'; await nextTick(); closeButton.value?.focus(); if (mode === 'items') await loadItems() })
onBeforeUnmount(() => { disposed = true; controller?.abort(); document.body.style.overflow = overflow; trigger?.focus?.() })
</script>

<template>
  <Teleport to="body"><div class="order-action-mask" @click.self="close" @keydown="handleKeys"><section ref="dialog" class="order-action-dialog" :class="{wide:mode==='items'}" role="dialog" aria-modal="true" :aria-label="title">
    <header><h2>{{ title }}</h2><button ref="closeButton" class="icon-button" aria-label="关闭订单操作" :disabled="busy" @click="close">×</button></header>
    <div class="order-action-content">

      <template v-if="mode==='items'"><p>查看该订单解析后的下注内容、金额和赔率。</p><button class="text-button" :disabled="loading||busy" @click="error='';loadItems()">刷新明细</button><button v-if="!readOnly" class="text-button" :disabled="loading||busy||!items.length" @click="settlementOpen=true">结算试算</button><div class="item-table-scroll"><table><thead><tr><th v-if="compact">玩法</th><th>下注内容</th><th>金额</th><th>赔率</th><th v-if="compact">返水</th><th v-if="compact">操作</th></tr></thead><tbody><tr v-for="item in items" :key="item.id" :data-item-id="item.id"><td v-if="compact">{{ playLabel(item.playCode) }}</td><td>{{ item.betNumber==null?item.selectionText:String(item.betNumber).padStart(2,'0') }}</td><td>{{ money(item.amount) }}</td><td>{{ (item.orderStatus==='SETTLED'?(item.settlementOdds??item.odds):item.odds) ?? '—' }}<template v-if="compact && item.oddsB!=null && item.orderStatus!=='SETTLED'"> / {{ item.oddsB }}</template></td><td v-if="compact">{{ item.rebateRate==null?'—':`${item.rebateRate}%` }}</td><td v-if="compact"><button class="text-button danger" aria-label="删除子订单" :disabled="busy||loading" @click="askItem(item)">删除</button></td></tr><tr v-if="!items.length"><td :colspan="compact?6:3">{{ loading?'正在读取…':error?'明细读取失败':'没有投注子项' }}</td></tr></tbody></table></div><div v-if="confirmItem" class="item-confirm" role="alertdialog" aria-label="确认删除"><h3>确认删除</h3><p>确认删除子订单“{{ playLabel(confirmItem.playCode) }}”吗？</p><div><button class="button button-light" :disabled="busy" @click="confirmItem=null">取消</button><button class="button button-danger" :disabled="busy" @click="deleteItem">{{ busy?'删除中...':'确定' }}</button></div></div></template>
      <template v-else><p v-if="mode==='delete-current'">确定删除当前业务员范围、当前彩种和期号下的全部 {{ action.count }} 条记录吗？</p><p v-else-if="compact">确定删除选中的 {{ action.rows.length }} 条记录吗？</p><p v-else>选中订单及其全部投注子项将从当前统计移除。</p><p v-if="mode==='delete-current'" class="scope-note">{{ action.context.lotteryCode==='MACAU'?'澳门':'香港' }} · {{ action.context.issueNumber }} 期 · 包含尚未加载的单据</p></template>
      <p v-if="error" role="alert" class="form-error">{{ error }}</p>
    </div>
    <footer><button class="button button-light" :disabled="busy" @click="close">{{ mode==='items'?'关闭':'取消' }}</button><button v-if="mode!=='items'" class="button button-danger" :disabled="busy" @click="submit">{{ busy?'删除中...':deleteLabel }}</button></footer>
  </section></div></Teleport>
  <ReferenceSettlementDialog v-if="settlementOpen" :row="action.row" @close="settlementOpen=false" />
</template>

<style scoped>
.order-action-mask{position:fixed;inset:0;z-index:1250;background:#02102373;display:grid;place-items:center;padding:16px}.order-action-dialog{background:#fff;width:min(560px,100%);max-height:90dvh;border-radius:10px;box-shadow:0 18px 48px #02102340;display:flex;flex-direction:column;color:#26384d}.order-action-dialog.wide{width:min(860px,100%)}header{display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e9f2;padding:14px 18px}h2{font-size:17px;margin:0}.order-action-content{padding:16px 18px;overflow:auto;min-height:0;font-size:13px}.order-action-content>p{margin:0 0 12px}.order-action-content small{display:block;color:#718095;font-size:11px;overflow-wrap:anywhere}.order-action-content label{display:block;font-weight:600;margin:12px 0 7px}blockquote{margin:12px 0;padding:10px 12px;border-left:3px solid #a2c6ef;background:#f5f8fc;white-space:pre-wrap;overflow-wrap:anywhere;max-height:120px;overflow:auto}textarea{box-sizing:border-box;width:100%;border:1px solid #cfd9e6;border-radius:6px;padding:10px;resize:vertical;font:14px/1.7 ui-monospace,monospace}footer{display:flex;gap:9px;justify-content:flex-end;padding:12px 18px;border-top:1px solid #e2e9f2}.button-danger{background:#cf465c;border-color:#cf465c;color:#fff}.item-table-scroll{overflow:auto;margin-top:10px}.item-table-scroll table{width:100%;border-collapse:collapse;white-space:nowrap}.item-table-scroll td,.item-table-scroll th{border-bottom:1px solid #e5eaf2;padding:10px 12px;text-align:left}.item-table-scroll th{background:#f4f8fc;color:#718095;font-size:12px}.danger{color:#c63852}.item-confirm{border:1px solid #ebbdc7;background:#fff5f7;padding:12px;margin-top:14px;border-radius:6px}.item-confirm h3{font-size:14px;margin:0}.item-confirm>div{display:flex;justify-content:flex-end;gap:8px}.scope-note{color:#718095;font-size:12px}.form-error{margin-top:10px!important}@media(max-width:600px){.order-action-mask{padding:10px}.order-action-content{padding:12px}.item-table-scroll td,.item-table-scroll th{padding:8px}.order-action-dialog{max-height:94dvh}}
</style>
