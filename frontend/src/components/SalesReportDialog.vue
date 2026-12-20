<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
import { salesReportColumns, shanghaiReportDate, validateSalesReport, sortSalesReportRows, formatSalesReportMoney, salesReportSettlementTone } from '../domain/salesReport'

const emit = defineEmits(['close'])
const report = ref(null), loading = ref(false), error = ref(''), closed = ref(false)
const sortKey = ref(null), sortDirection = ref('desc'), dialog = ref(null), closeButton = ref(null)
const requestedDate = shanghaiReportDate(), owner = identity.account?.id
let generation = 0, disposed = false, controller, requestTimer, trigger, previousOverflow, locked = false
const orderedRows = computed(() => sortSalesReportRows(report.value?.rows || [], sortKey.value, sortDirection.value))
const cards = computed(() => [
  { key: 'amount', label: '总投注', icon: '▣', tone: 'blue' },
  { key: 'rebate', label: '总退水', icon: '▤', tone: 'gray' },
  { key: 'win', label: '总中奖', icon: '♕', tone: 'red' },
  { key: 'settlement', label: '总结算', icon: '▧', tone: salesReportSettlementTone(report.value?.summary.settlement) }
])
const money = formatSalesReportMoney
const current = run => !disposed && !closed.value && run === generation && identity.account?.id === owner

function cancelRead() {
  generation++; controller?.abort(); controller = undefined
  clearTimeout(requestTimer); requestTimer = undefined; loading.value = false
}
function restorePage() {
  if (!locked) return
  locked = false; document.body.style.overflow = previousOverflow
  if (identity.account?.id === owner && trigger?.isConnected) trigger.focus?.()
}
function close() {
  if (closed.value) return
  closed.value = true; cancelRead(); report.value = null; error.value = ''
  restorePage(); emit('close')
}
async function load() {
  if (disposed || closed.value || loading.value) return
  if (!owner || identity.account?.id !== owner) { close(); return }
  const run = ++generation, pending = new AbortController()
  controller = pending; loading.value = true; error.value = ''
  const timeout = setTimeout(() => {
    if (!current(run)) return
    generation++; pending.abort(); controller = undefined; loading.value = false
    error.value = '读取超时，请刷新重试'
  }, 15000)
  requestTimer = timeout
  try {
    const payload = await api.get(`/api/bets/tema/salesperson-report?date=${encodeURIComponent(requestedDate)}`, { signal: pending.signal })
    if (!current(run)) return
    report.value = validateSalesReport(payload, requestedDate)
  } catch (cause) {
    if (current(run)) error.value = cause?.message || '业务员数据加载失败，请刷新重试'
  } finally {
    clearTimeout(timeout)
    if (requestTimer === timeout) requestTimer = undefined
    if (current(run)) { loading.value = false; if (controller === pending) controller = undefined }
  }
}
function sortBy(key) {
  if (sortKey.value === key) sortDirection.value = sortDirection.value === 'desc' ? 'asc' : 'desc'
  else { sortKey.value = key; sortDirection.value = 'desc' }
}
const arrow = key => sortKey.value === key ? sortDirection.value === 'desc' ? '↓' : '↑' : '↕'
const sortState = key => sortKey.value === key ? sortDirection.value === 'desc' ? 'descending' : 'ascending' : 'none'
function controls() {
  return [...dialog.value?.querySelectorAll('button:not([disabled]),[tabindex="0"]') || []].filter(element => element.getClientRects().length)
}
function keydown(event) {
  if (closed.value || disposed) return
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); return }
  if (event.key !== 'Tab') return
  const available = controls(), first = available[0], last = available.at(-1)
  if (!available.length) { event.preventDefault(); dialog.value?.focus(); return }
  if (!dialog.value?.contains(document.activeElement)) { event.preventDefault(); first.focus(); return }
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}
function keepFocus(event) {
  if (!closed.value && !disposed && dialog.value && !dialog.value.contains(event.target)) closeButton.value?.focus()
}
watch(() => identity.account?.id, value => { if (value !== owner) close() }, { flush: 'sync' })
onMounted(async () => {
  trigger = document.activeElement; previousOverflow = document.body.style.overflow
  document.body.style.overflow = 'hidden'; locked = true
  document.addEventListener('keydown', keydown, true); document.addEventListener('focusin', keepFocus)
  await nextTick()
  if (disposed || closed.value) return
  closeButton.value?.focus(); load()
})
onBeforeUnmount(() => {
  disposed = true; cancelRead()
  document.removeEventListener('keydown', keydown, true); document.removeEventListener('focusin', keepFocus)
  restorePage()
})
</script>

<template>
  <Teleport to="body">
    <div v-if="!closed" class="sales-performance-mask" @click.self="close">
      <section ref="dialog" class="sales-performance-dialog" role="dialog" aria-modal="true" aria-labelledby="sales-performance-title" :aria-busy="loading" tabindex="-1">
        <header><h2 id="sales-performance-title">业务员业绩统计</h2><button ref="closeButton" type="button" aria-label="关闭业务员统计" @click="close">×</button></header>
        <div class="sales-performance-summary" aria-label="业务员业绩汇总">
          <article v-for="card in cards" :key="card.key"><i aria-hidden="true">{{ card.icon }}</i><span>{{ card.label }}<strong :class="card.tone" :title="money(report?.summary[card.key])">{{ money(report?.summary[card.key]) }}</strong></span></article>
        </div>
        <div class="sales-performance-date"><span>{{ report?.date || requestedDate }}</span><button type="button" :disabled="loading" @click="load">↻ {{ loading ? '加载中' : '刷新数据' }}</button></div>
        <div class="sales-performance-table-wrap" role="region" aria-label="业务员业绩明细，可左右滚动" tabindex="0">
          <table>
            <thead><tr><th scope="col">业务员</th><th v-for="column in salesReportColumns" :key="column.key" scope="col" :aria-sort="sortState(column.key)"><button type="button" @click="sortBy(column.key)">{{ column.label }} <span aria-hidden="true">{{ arrow(column.key) }}</span></button></th></tr></thead>
            <tbody>
              <tr v-if="loading && !report"><td colspan="5" class="report-state" role="status">正在加载业务员数据…</td></tr>
              <tr v-else-if="error"><td colspan="5" class="report-state report-error" role="alert">{{ error }}</td></tr>
              <tr v-else-if="report && !orderedRows.length"><td colspan="5" class="report-state">暂无业务员</td></tr>
              <tr v-for="row in !error && report ? orderedRows : []" :key="row.salespersonId ?? 'manager'" :data-salesperson-id="row.salespersonId ?? 'manager'">
                <td><i aria-hidden="true">{{ Array.from(row.salesperson)[0] }}</i><b>{{ row.salesperson }}</b></td>
                <td>{{ money(row.amount) }}</td><td>{{ money(row.rebate) }}</td><td class="win-amount">{{ money(row.win) }}</td><td :class="salesReportSettlementTone(row.settlement)">{{ money(row.settlement) }}</td>
              </tr>
            </tbody>
            <tfoot v-if="report"><tr><td>合计</td><td>{{ money(report.summary.amount) }}</td><td>{{ money(report.summary.rebate) }}</td><td class="win-amount">{{ money(report.summary.win) }}</td><td :class="salesReportSettlementTone(report.summary.settlement)">{{ money(report.summary.settlement) }}</td></tr></tfoot>
          </table>
        </div>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.sales-performance-mask{position:fixed;inset:0;z-index:3200;display:flex;align-items:flex-start;justify-content:center;padding:20px;overflow:auto;overscroll-behavior:contain;background:#27344580;backdrop-filter:blur(3px)}
.sales-performance-dialog{flex:none;box-sizing:border-box;background:#fff;border-radius:4px;width:750px;max-width:100%;min-height:960px;padding:16px;color:#303133;outline:none}
.sales-performance-dialog>header{display:flex;justify-content:space-between;align-items:flex-start;height:40px;padding:0 0 16px}
.sales-performance-dialog h2{margin:0;font-size:18px;font-weight:400;line-height:24px}
.sales-performance-dialog>header button{color:#909399;background:none;border:0;font-size:22px;line-height:24px;padding:0 5px;position:relative;top:-2px}
.sales-performance-summary{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px}
.sales-performance-summary article{display:flex;align-items:center;border:1px solid #e4e7ed;border-radius:8px;height:72px;padding:12px;min-width:0}
.sales-performance-summary i{display:grid;place-items:center;flex:none;width:40px;height:40px;margin-right:12px;border-radius:6px;background:#ecf5ff;color:#409eff;font-style:normal}
.sales-performance-summary article:nth-child(2) i{color:#909399;background:#f4f4f5}
.sales-performance-summary article:nth-child(3) i{color:#e6a23c;background:#fdf6ec}
.sales-performance-summary article:nth-child(4) i{color:#f56c6c;background:#fef0f0}
.sales-performance-summary span{display:flex;flex-direction:column;color:#909399;font-size:13px;min-width:0}
.sales-performance-summary strong{margin-top:4px;font-family:monospace;font-size:20px;line-height:24px;overflow-wrap:anywhere}
.sales-performance-dialog .blue{color:#409eff}.sales-performance-dialog .gray,.sales-performance-dialog .unknown{color:#909399}.sales-performance-dialog .red,.sales-performance-dialog .positive{color:#f56c6c}.sales-performance-dialog .negative{color:#67c23a}
.sales-performance-date{display:flex;justify-content:space-between;align-items:center;height:36px;flex:none}
.sales-performance-date>span{color:#909399;background:#f4f4f5;padding:3px 6px;font-size:12px}
.sales-performance-date button{color:#fff;background:#409eff;border:1px solid #409eff;border-radius:3px;height:24px;padding:0 10px;font-size:12px}
.sales-performance-date button:disabled{opacity:.65;cursor:wait}
.sales-performance-table-wrap{border-bottom:1px solid #ebeef5;max-height:670px;overflow:auto;overscroll-behavior:contain}
.sales-performance-dialog table{width:100%;border-collapse:collapse;table-layout:fixed;border:1px solid #ebeef5;border-bottom:0;font-family:monospace;font-size:12px}
.sales-performance-dialog th,.sales-performance-dialog td{text-align:right;border-bottom:1px solid #ebeef5;border-right:1px solid #ebeef5;height:32px;padding:0 8px}
.sales-performance-dialog th{color:#606266;background:#f8f9fa;height:40px;font-family:inherit;position:sticky;top:0;z-index:2}
.sales-performance-dialog th:first-child,.sales-performance-dialog td:first-child{text-align:left;width:145px;overflow-wrap:anywhere}
.sales-performance-dialog th button{display:flex;align-items:center;justify-content:flex-end;gap:5px;width:100%;color:inherit;font:inherit;background:none;border:0;padding:0;white-space:nowrap}
.sales-performance-dialog th button span{color:#a8abb2;width:12px}
.sales-performance-dialog tbody tr:nth-child(2n){background:#fafafa}
.sales-performance-dialog td i{display:inline-flex;justify-content:center;align-items:center;color:#fff;background:#409eff;border-radius:50%;width:22px;height:22px;margin-right:4px;font-family:sans-serif;font-style:normal}
.sales-performance-dialog tbody tr:nth-child(3n+2) td i{background:#67c23a}
.sales-performance-dialog tbody tr:nth-child(3n) td i{background:#e6a23c}
.sales-performance-dialog .win-amount{color:#d93f49;font-weight:800}
.sales-performance-dialog tfoot td{background:#f5f7fa;height:32px;position:sticky;bottom:0;z-index:2}
.sales-performance-dialog .report-state{text-align:center;height:90px;color:#909399;white-space:normal;line-height:1.6}
.sales-performance-dialog .report-error{color:#d93f49}
.sales-performance-dialog button:focus-visible,.sales-performance-table-wrap:focus-visible{outline:2px solid #409eff;outline-offset:2px}
@media(max-width:760px){
  .sales-performance-mask{padding:18px;max-width:100vw;max-height:100dvh;overflow:hidden}
  .sales-performance-dialog{display:flex;flex-direction:column;border-radius:12px;width:100%;height:calc(100dvh - 36px);min-height:0;max-height:calc(100dvh - 36px);padding:13px;overflow:hidden}
  .sales-performance-dialog>header{flex:none}
  .sales-performance-summary{flex:none;gap:7px;margin-bottom:10px}
  .sales-performance-summary article{height:60px;padding:8px}
  .sales-performance-summary i{width:31px;height:31px;margin-right:7px}
  .sales-performance-summary strong{font-size:15px;white-space:nowrap;text-overflow:ellipsis;overflow:hidden}
  .sales-performance-table-wrap{flex:1;min-height:0;max-height:none;overflow:auto}
  .sales-performance-dialog table{min-width:620px}
}
</style>
