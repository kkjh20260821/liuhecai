<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
const props = defineProps({ data: { type: Object, required: true } })
const emit = defineEmits(['changed'])
const amount = ref('100.00'), busy = ref(false), error = ref(''), operation = ref(null), plan = ref(null), dialog = ref(null)
const owner = computed(() => String(identity.account?.id || ''))
let controller = null, generation = 0, trigger = null
const key = () => `dfh:billing-pending:v1:${encodeURIComponent(owner.value)}`
function persist() { try { if (operation.value) sessionStorage.setItem(key(), JSON.stringify(operation.value)); else sessionStorage.removeItem(key()) } catch (_) {} }
function restore() {
  generation++; controller?.abort(); operation.value = null; plan.value = null; error.value = ''; busy.value = false
  try { const saved = JSON.parse(sessionStorage.getItem(key()) || 'null'); if (saved && ['credit','purchase'].includes(saved.kind) && /^[A-Za-z0-9_-]{8,100}$/.test(saved.id) && saved.payload && typeof saved.payload === 'object') operation.value = saved } catch (_) {}
  if (operation.value?.kind === 'credit') amount.value = operation.value.payload.amount
}
watch(owner, restore, { immediate: true, flush: 'sync' })
function prepare(kind, payload, name) {
  if (operation.value) return operation.value.kind === kind
  operation.value = { kind, payload, name, id: createRequestId().replaceAll('-', '') }; persist(); return true
}
async function openPlan(value) {
  if (busy.value || (operation.value && operation.value.kind !== 'purchase')) return
  trigger = document.activeElement; plan.value = value; error.value = ''; await nextTick(); dialog.value?.querySelector('[data-cancel]')?.focus()
}
function cancel() { if (!busy.value) { plan.value = null; trigger?.focus() } }
function keyboard(event) {
  if (event.key === 'Escape') { event.preventDefault(); cancel() }
  if (event.key !== 'Tab') return
  const items = [...dialog.value.querySelectorAll('button:not(:disabled)')]
  if (!items.length) { event.preventDefault(); return }
  if (event.shiftKey && document.activeElement === items[0]) { event.preventDefault(); items.at(-1).focus() }
  else if (!event.shiftKey && document.activeElement === items.at(-1)) { event.preventDefault(); items[0].focus() }
}
async function submit(kind) {
  if (busy.value || !props.data.demoMode) return
  const payload = kind === 'credit' ? { amount: amount.value } : { planCode: plan.value?.code }
  if (!prepare(kind, payload, kind === 'purchase' ? plan.value?.name : '模拟入账')) return
  const ticket = operation.value, account = owner.value, run = ++generation
  busy.value = true; error.value = ''; const abort = new AbortController(); controller = abort
  const timeout = setTimeout(() => abort.abort(), 15000)
  try {
    await api.post(kind === 'credit' ? '/api/account/wallet/demo-credit' : '/api/account/subscriptions', ticket.payload, { signal: abort.signal, headers: { 'Idempotency-Key': ticket.id } })
    if (account !== owner.value || run !== generation) return
    operation.value = null; persist(); plan.value = null
    emit('changed', kind === 'credit' ? '测试金额已加入本地演示钱包，不代表真实充值。' : '本地演示续费已完成，未连接真实支付渠道。')
  } catch (failure) {
    if (account !== owner.value || run !== generation) return
    if (failure.status && failure.status < 500) { operation.value = null; persist(); error.value = failure.message }
    else error.value = '处理结果尚未确认，请使用同一请求重试；不会重复入账或续费。'
  } finally { clearTimeout(timeout); if (run === generation) busy.value = false }
}
function retry() { if (operation.value?.kind === 'purchase') openPlan({ code: operation.value.payload.planCode, name: operation.value.name }); else submit('credit') }
onUnmounted(() => { generation++; controller?.abort() })
</script>

<template>
  <details class="billing-demo-tools">
    <summary>本地演示工具</summary>
    <p>仅用于验证钱包与续费流程，金额和套餐来自本地配置，不连接支付渠道。</p>
    <p v-if="error" role="alert" class="form-error">{{ error }}</p>
    <p v-if="operation && !busy" class="billing-pending" role="status">有待确认的{{ operation.kind==='credit'?'模拟入账':'演示续费' }}请求。<button class="text-button" @click="retry">重试待确认请求</button></p>
    <div class="billing-demo-wallet"><strong>钱包余额 ¥{{ data.walletAmount }}</strong><form @submit.prevent="submit('credit')"><label>测试金额<input v-model="amount" inputmode="decimal" required :disabled="busy || !!operation" /></label><button class="button" :disabled="busy || !!operation">模拟入账</button></form></div>
    <p v-if="!data.plans?.length">暂无已配置的演示套餐</p>
    <article v-for="item in data.plans || []" :key="item.code" class="billing-demo-plan"><div><b>{{ item.name }}</b><small>{{ item.serviceDays }} 天 · 本地演示</small></div><strong>¥{{ item.price }}</strong><button class="button button-primary" :disabled="busy || !!operation || Number(data.walletAmount)<Number(item.price)" @click="openPlan(item)">续费</button></article>
    <Teleport to="body"><div v-if="plan" class="modal-backdrop" @click.self="cancel"><section ref="dialog" class="dialog account-dialog" role="dialog" aria-modal="true" aria-labelledby="purchase-plan-title" @keydown="keyboard"><header><h2 id="purchase-plan-title">确认演示续费</h2><button class="icon-button" :disabled="busy" aria-label="关闭续费确认" @click="cancel">×</button></header><p>{{ plan.name }}<template v-if="plan.price"> · {{ plan.serviceDays }} 天 · ¥{{ plan.price }}</template></p><p>将从本地演示钱包扣款，不会调用支付渠道。</p><p v-if="error" class="form-error" role="alert">{{ error }}</p><footer><button class="button button-light" data-cancel :disabled="busy" @click="cancel">取消</button><button class="button button-primary" :disabled="busy" @click="submit('purchase')">{{ busy?'处理中…':operation?'重试确认续费':'确认续费' }}</button></footer></section></div></Teleport>
  </details>
</template>

<style scoped>
.billing-demo-tools{margin-top:22px;border:1px dashed #d6dfe9;border-radius:12px;padding:16px 20px;background:#fff;color:#748494;font-size:12px}.billing-demo-tools>summary{cursor:pointer;font-weight:600;color:#48617b}.billing-demo-tools>p{line-height:1.7}.billing-demo-wallet{display:flex;align-items:center;gap:18px;flex-wrap:wrap}.billing-demo-wallet>strong{color:#234b73;font-size:18px}.billing-demo-wallet form{margin-left:auto;display:flex;gap:12px;align-items:end}.billing-demo-wallet label{display:flex;flex-direction:column;gap:5px}.billing-demo-wallet input{width:130px;min-height:34px;padding:5px 8px;border:1px solid #d9e3ed;border-radius:6px}.billing-demo-plan{display:flex;gap:15px;align-items:center;padding:15px 0;border-top:1px solid #e8edf3;margin-top:15px}.billing-demo-plan>div{flex:1;display:flex;flex-direction:column;gap:6px;min-width:0}.billing-demo-plan>strong{white-space:nowrap;color:#365f89}.billing-demo-plan .button{white-space:nowrap}.billing-pending{color:#9c6b27}@media(max-width:680px){.billing-demo-tools{padding:15px}.billing-demo-wallet form{margin-left:0;max-width:100%}.billing-demo-wallet input{max-width:130px}.billing-demo-plan{gap:8px;flex-wrap:wrap}.billing-demo-plan>div{flex-basis:100%}.billing-demo-plan>strong{margin-left:auto}}
</style>
