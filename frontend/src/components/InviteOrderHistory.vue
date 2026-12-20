<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
import { accountDateTime, accountNumber } from '../domain/accountDisplay'

const props = defineProps({
  account: { type: Object, required: true },
  refreshKey: { type: [Number, String], default: 0 }
})
const snapshot = ref(null), loading = ref(false), error = ref('')
const accountName = computed(() => props.account.displayName || props.account.login)
const mountedOwner = identity.account?.id
const dayMilliseconds = 86400000
const intervalFormat = new Intl.DateTimeFormat('en-CA', {
  timeZone: 'Asia/Shanghai', month: '2-digit', day: '2-digit',
  hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
})
let disposed = false, generation = 0, request = null

function dateMilliseconds(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return NaN
  const milliseconds = Date.parse(value + 'T00:00:00Z')
  return Number.isFinite(milliseconds) && new Date(milliseconds).toISOString().slice(0, 10) === value ? milliseconds : NaN
}
function instantMilliseconds(value) {
  return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/.test(value) ? Date.parse(value) : NaN
}
function validate(result, accountId) {
  const invalid = () => { throw new Error('订单统计信息不完整，请重试') }
  if (!result || typeof result !== 'object' || Array.isArray(result)) invalid()
  if (!result.account || result.account.id !== accountId ||
    typeof result.account.login !== 'string' || typeof result.account.displayName !== 'string') invalid()
  const scope = result.scope, asOf = instantMilliseconds(result.asOf)
  if (!scope || scope.timeZone !== 'Asia/Shanghai' || scope.anchorTimeZone !== 'UTC' ||
    scope.days !== 30 || scope.dayEnd !== '17:00' || scope.counted !== 'ACTIVE_ORDER_RECORDS' ||
    scope.sourceCountVerified !== false || !Number.isFinite(asOf)) invalid()
  const anchor = dateMilliseconds(scope.anchorDate)
  if (!Number.isFinite(anchor) || new Date(asOf).toISOString().slice(0, 10) !== scope.anchorDate ||
    !Array.isArray(result.items) || result.items.length !== 30 ||
    !Number.isSafeInteger(result.totalCount) || result.totalCount < 0) invalid()
  let total = 0
  for (const [index, item] of result.items.entries()) {
    const expectedDate = new Date(anchor - index * dayMilliseconds).toISOString().slice(0, 10)
    const expectedEnd = Date.parse(expectedDate + 'T17:00:00+08:00')
    if (!item || item.businessDate !== expectedDate || !Number.isSafeInteger(item.orderCount) || item.orderCount < 0 ||
      instantMilliseconds(item.endsAt) !== expectedEnd || instantMilliseconds(item.startsAt) !== expectedEnd - dayMilliseconds) invalid()
    total += item.orderCount
    if (!Number.isSafeInteger(total)) invalid()
  }
  if (total !== result.totalCount) invalid()
  return result
}
function interval(value) {
  const parts = Object.fromEntries(intervalFormat.formatToParts(new Date(value)).map(part => [part.type, part.value]))
  return `${parts.month}-${parts.day} ${parts.hour}:${parts.minute}`
}
function cancel() {
  generation++
  if (request) { clearTimeout(request.timeout); request.controller.abort(); request = null }
}
function current(candidate) {
  return !disposed && request === candidate && generation === candidate.generation &&
    identity.account?.id === candidate.owner && props.account.id === candidate.accountId
}
async function load() {
  cancel()
  const owner = identity.account?.id, accountId = props.account.id
  if (!owner || owner !== mountedOwner || !accountId || disposed) { loading.value = false; return }
  const candidate = { owner, accountId, generation, controller: new AbortController(), timedOut: false }
  request = candidate
  candidate.timeout = setTimeout(() => { candidate.timedOut = true; candidate.controller.abort() }, 15000)
  loading.value = true; error.value = ''
  try {
    const result = await api.get(`/api/invites/${encodeURIComponent(accountId)}/orders`, { signal: candidate.controller.signal })
    if (!current(candidate)) return
    if (candidate.timedOut) throw new Error('订单统计读取超时，请重试')
    snapshot.value = validate(result, accountId)
  } catch (failure) {
    if (current(candidate)) error.value = candidate.timedOut || failure?.name === 'AbortError'
      ? '订单统计读取超时，请重试'
      : failure instanceof Error ? failure.message : '订单统计读取失败，请重试'
  } finally {
    clearTimeout(candidate.timeout)
    if (current(candidate)) { loading.value = false; request = null }
  }
}
watch([() => identity.account?.id, () => props.account.id, () => props.refreshKey], (values, previous) => {
  if (!previous || values[0] !== previous[0] || values[1] !== previous[1]) {
    snapshot.value = null; error.value = ''
  }
  void load()
}, { immediate: true, flush: 'sync' })
onBeforeUnmount(() => { disposed = true; cancel() })
</script>

<template>
  <section class="invite-order-history" role="region" :aria-label="`${accountName}的近30个业务日订单`" :aria-busy="loading">
    <div class="invite-orders-panel">
      <header class="invite-orders-heading">
        <div>
          <h3>近 30 个业务日订单</h3>
          <p>按每日 17:00 至次日 17:00 统计订单数量</p>
          <small class="invite-orders-account">{{ accountName }} · {{ account.login }}</small>
        </div>
        <div class="invite-orders-total"><span>累计订单</span><b>{{ snapshot ? accountNumber(snapshot.totalCount) : '—' }}<em>笔</em></b></div>
      </header>
      <p class="invite-orders-scope">按现存订单统计，含错误单，不含已删除订单</p>
      <p v-if="error" class="invite-orders-error" role="alert">{{ error }}<span v-if="snapshot">，已有记录已保留。</span><button type="button" :disabled="loading" @click="load">重试</button></p>
      <p v-if="loading" class="invite-orders-loading" role="status">{{ snapshot ? '正在更新订单统计…' : '正在读取订单统计…' }}</p>
      <template v-if="snapshot">
        <div class="invite-orders-scroll" tabindex="0" role="group" aria-label="订单统计表格，可横向和纵向滚动">
          <table class="invite-orders-table" aria-label="近30个业务日订单">
            <colgroup><col class="invite-orders-date-column" /><col class="invite-orders-period-column" /><col class="invite-orders-count-column" /></colgroup>
            <thead><tr><th scope="col">业务日</th><th scope="col">统计时段</th><th scope="col">订单</th></tr></thead>
            <tbody><tr v-for="item in snapshot.items" :key="item.businessDate" :data-business-date="item.businessDate"><th scope="row">{{ item.businessDate }}</th><td>{{ interval(item.startsAt) }} → {{ interval(item.endsAt) }}</td><td><b>{{ accountNumber(item.orderCount) }}</b></td></tr></tbody>
          </table>
        </div>
        <p class="invite-orders-updated">更新于 {{ accountDateTime(snapshot.asOf) }}</p>
      </template>
    </div>
  </section>
</template>
