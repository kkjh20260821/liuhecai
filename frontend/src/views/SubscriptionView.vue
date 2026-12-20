<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
import AccountPageHeader from '../components/AccountPageHeader.vue'
import BillingDemoTools from '../components/BillingDemoTools.vue'
import { accountDateTime, accountExpiry, accountNumber, accountMoney, subscriptionStatus, paymentStatus } from '../domain/accountDisplay'

const data = ref(null), payments = ref([]), loading = ref(false), error = ref(''), message = ref('')
let generation = 0, controller = null, disposed = false
const remaining = computed(() => data.value?.remainingDays)
const hasDays = computed(() => typeof remaining.value === 'number' && Number.isFinite(remaining.value))
const progress = computed(() => hasDays.value ? Math.max(8, Math.min(100, remaining.value / 90 * 100)) : 0)
const scopeName = computed(() => ({ MACAU: '澳门', HONGKONG: '香港', HONG_KONG: '香港' })[data.value?.exportScope?.lotteryCode] || '')
const extraPeriods = computed(() => (data.value?.exportPeriods || []).filter(period => period.lotteryCode !== data.value?.exportScope?.lotteryCode))
function paymentLabel(row) {
  if (row.origin === 'LOCAL_WALLET_PURCHASE') return row.status === 'SUCCESS' ? '本地扣款成功' : paymentStatus(row)
  return paymentStatus(row)
}
function paymentAmount(row) {
  if (row.origin === 'LOCAL_WALLET_PURCHASE' && row.paymentAmount !== null && row.paymentAmount !== undefined) return `¥ ${accountMoney(row.paymentAmount)}`
  return row.amount === null || row.amount === undefined ? '—' : `¥ ${accountMoney(row.amount)}`
}
async function load() {
  if (!identity.account?.id || disposed) return
  const current = ++generation, owner = identity.account.id
  controller?.abort(); const abort = new AbortController(); controller = abort
  const timeout = setTimeout(() => abort.abort(), 15000)
  loading.value = true; error.value = ''
  try {
    const [membership, history] = await Promise.all([
      api.get('/api/account/membership', { signal: abort.signal }),
      api.get('/api/account/payments', { signal: abort.signal })
    ])
    if (current !== generation || owner !== identity.account?.id || disposed) return
    if (!membership || typeof membership !== 'object' || Array.isArray(membership) || !['status','expiresAt','remainingDays','todayOrders','rankingLimit'].every(field => Object.hasOwn(membership, field)) || !Array.isArray(history) || history.some(row => !row || typeof row.orderNo !== 'string' || typeof row.status !== 'string')) throw new Error('订阅信息格式不完整，请稍后重试')
    data.value = membership; payments.value = history
  } catch (failure) {
    if (current === generation && !disposed) error.value = failure.name === 'AbortError' ? '订阅信息读取超时，请重试' : failure.message
  } finally {
    clearTimeout(timeout)
    if (current === generation && !disposed) loading.value = false
  }
}
function refresh() { if (!loading.value) return load() }
function demoChanged(text) { message.value = text; load() }
watch(() => identity.account?.id, () => {
  generation++; controller?.abort(); data.value = null; payments.value = []; message.value = ''; error.value = ''; loading.value = false
  load()
}, { immediate: true, flush: 'sync' })
onMounted(() => { window.addEventListener('dfh:refresh', refresh); window.addEventListener('dfh:export-recorded', refresh); window.addEventListener('dfh:membership-purchased', refresh) })
onUnmounted(() => { disposed = true; generation++; controller?.abort(); window.removeEventListener('dfh:refresh', refresh); window.removeEventListener('dfh:export-recorded', refresh); window.removeEventListener('dfh:membership-purchased', refresh) })
</script>

<template>
  <section class="account-center-page subscription-page">
    <AccountPageHeader title="订阅管理" description="查看当前套餐状态、有效期和历史充值记录" :loading="loading" @refresh="refresh" />
    <p v-if="error" class="account-error-panel" role="alert">{{ error }}<button class="text-button" :disabled="loading" @click="refresh">重试</button></p>
    <p v-if="message" class="login-session-message" role="status">{{ message }}</p>
    <div v-if="loading && !data" class="account-center-loading" role="status"><strong>正在读取套餐信息</strong><small>请稍候，正在同步最新账户状态</small></div>
    <div v-if="data" :aria-busy="loading">
      <section class="subscription-overview" aria-label="订阅概览">
        <article class="subscription-primary"><small>当前订阅</small><h2>{{ data.planName || '未开通套餐' }} <span class="subscription-badge" :class="String(data.status).toLowerCase()">{{ subscriptionStatus(data.status) }}</span></h2><p>套餐：{{ data.planName || '—' }} · 服务有效期至 {{ accountDateTime(data.expiresAt) }}</p><div class="subscription-progress" aria-hidden="true"><span :style="{width:progress+'%'}"></span></div><small class="subscription-progress-caption">{{ hasDays ? `剩余 ${Math.max(0, remaining)} 天` : '有效期未配置' }}</small></article>
        <article class="subscription-stat"><small>本期导出</small><strong>{{ accountNumber(data.todayOrders) }}</strong><p>{{ scopeName }}本期累计导出订单</p><div class="subscription-quota"><span>当前套餐本期额度</span><b>{{ accountNumber(data.rankingLimit) }} 条</b></div><details v-if="extraPeriods.length" class="subscription-extra-quota"><summary>分彩种额度</summary><div v-for="period in data.exportPeriods" :key="period.lotteryCode">{{ period.lotteryCode==='MACAU'?'澳门':'香港' }} · {{ period.issueNumber }} 期<br />累计 {{ accountNumber(period.used) }} 条 / 额度 {{ accountNumber(period.limit) }} 条</div></details></article>
        <article class="subscription-stat subscription-expiry"><small>到期日期</small><strong>{{ accountExpiry(data.expiresAt) }}</strong><p>{{ data.status==='DEMO'?'本地演示套餐':hasDays?(remaining>0?'订阅服务正常':'请及时续费'):'尚无有效期信息' }}</p></article>
      </section>
      <section class="subscription-history" aria-label="充值记录">
        <header><div><h2>充值记录</h2><p>查看套餐开通、续费和退款状态</p></div><span>{{ payments.length }} 条记录</span></header>
        <div class="history-scroll" tabindex="0" aria-label="充值记录表格，可横向滚动"><table><thead><tr><th>订单号</th><th>套餐</th><th>金额</th><th>状态</th><th>完成时间</th></tr></thead><tbody><tr v-for="row in payments" :key="row.id || row.orderNo"><td>{{ row.orderNo || '—' }}<span v-if="row.simulated" class="history-simulated">演示</span><span v-else-if="row.origin==='LOCAL_WALLET_PURCHASE'" class="history-wallet-purchase">本地钱包</span></td><td>{{ row.planName || '—' }}<small v-if="row.action" class="history-action">{{ ({SUBSCRIPTION:'开通',RENEWAL:'续费',UPGRADE:'升级'})[row.action]||row.action }}</small></td><td class="history-amount">{{ paymentAmount(row) }}<small v-if="row.origin==='LOCAL_WALLET_PURCHASE'&&row.amount!==undefined&&String(row.amount)!==String(row.paymentAmount)" class="history-plan-price">套餐价 ¥{{ accountMoney(row.amount) }}</small></td><td><span class="subscription-payment-status" :class="String(row.status).toLowerCase()">{{ paymentLabel(row) }}</span></td><td>{{ accountDateTime(row.completedAt) }}</td></tr><tr v-if="!payments.length"><td colspan="5" class="history-empty">暂无充值记录</td></tr></tbody></table></div>
      </section>
      <BillingDemoTools v-if="data.demoMode" :data="data" @changed="demoChanged" />
    </div>
  </section>
</template>
