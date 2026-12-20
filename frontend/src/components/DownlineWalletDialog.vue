<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'

const emit = defineEmits(['transferred'])
const visible = ref(false), loading = ref(false), busy = ref(false), error = ref('')
const accounts = ref([]), wallet = ref('0.00'), demo = ref(false), target = ref(''), amount = ref(''), remark = ref('')
const pending = ref(null), dialog = ref(null), failedLoad = ref(false), storageFailure = ref(false)
let trigger = null, generation = 0, owner = '', previousOverflow = ''
const storageKey = () => `dfh.pending-downline-transfer.${owner}`
function cents(value) {
  if (!/^(0|[1-9]\d{0,9})(?:\.\d{1,2})?$/.test(String(value))) return null
  const [whole, fraction = ''] = String(value).split('.')
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
}
const money = value => ((value || 0) / 100).toFixed(2)
const amountCents = computed(() => cents(amount.value))
const walletCents = computed(() => cents(wallet.value) || 0)
const selected = computed(() => accounts.value.find(row => row.id === target.value))
const insufficient = computed(() => amountCents.value > walletCents.value)
const valid = computed(() => selected.value && amountCents.value > 0 && amountCents.value <= 1000000000 && !insufficient.value)
const canSubmit = computed(() => !busy.value && !loading.value && !failedLoad.value && !storageFailure.value && demo.value && (pending.value || valid.value))
const frozen = computed(() => busy.value || Boolean(pending.value))

async function load() {
  const run = ++generation
  loading.value = true; failedLoad.value = false
  try {
    const [organization, membership] = await Promise.all([api.get('/api/invites/wallet-recipients'), api.get('/api/account/membership')])
    if (run !== generation) return
    accounts.value = organization.items.filter(row => row.parentId === organization.self.id && row.status === 'ACTIVE' && row.membershipStatus !== 'EXPIRED' && (!row.expiresAt || Date.parse(row.expiresAt) > Date.now()))
    wallet.value = membership.walletAmount; demo.value = membership.demoMode === true
    if (!pending.value && !accounts.value.some(row => row.id === target.value)) target.value = ''
  } catch (e) { if (run === generation) { error.value = e.message; failedLoad.value = true } }
  finally { if (run === generation) loading.value = false }
}
async function open(row = null) {
  if (busy.value || visible.value) return
  owner = identity.account?.id || identity.account?.login
  trigger = document.activeElement; error.value = ''; pending.value = null; failedLoad.value = false; storageFailure.value = false
  accounts.value = []; wallet.value = '0.00'; demo.value = false
  target.value = row?.id || ''; amount.value = ''; remark.value = ''
  try {
    const stored = sessionStorage.getItem(storageKey())
    if (stored) {
      const request = JSON.parse(stored)
      if (!request.key || !request.childId || !request.payload || cents(request.payload.amount) === null) throw new Error('invalid')
      pending.value = request; target.value = request.childId; amount.value = request.payload.amount; remark.value = request.payload.remark
    }
  } catch { error.value = '无法读取待确认充值记录，请保持当前页面并检查浏览器存储。'; storageFailure.value = true }
  previousOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden'; visible.value = true
  await nextTick(); dialog.value?.focus()
  if (!failedLoad.value) await load()
}
function close() {
  if (busy.value) return
  generation++; visible.value = false; document.body.style.overflow = previousOverflow
  trigger?.focus?.()
}
function shortcut(value) { if (!frozen.value) amount.value = value === 'all' ? wallet.value : String(value) }
async function submit() {
  if (!canSubmit.value) return
  busy.value = true; error.value = ''
  const recovering = Boolean(pending.value)
  try {
    if (!pending.value) {
      const request = { key: createRequestId(), childId: target.value, childName: selected.value.displayName, payload: { amount: money(amountCents.value), remark: remark.value.trim() } }
      // Persist before sending: close, navigation and reload must reuse this request.
      sessionStorage.setItem(storageKey(), JSON.stringify(request)); pending.value = request
    }
    const request = pending.value
    const result = await api.post(`/api/invites/${encodeURIComponent(request.childId)}/wallet-transfer`, request.payload, { headers: { 'Idempotency-Key': request.key } })
    if (!result?.referenceId || !result?.debit?.amount || result.simulated !== true) throw new Error('服务返回的充值回执不完整')
    sessionStorage.removeItem(storageKey()); pending.value = null
    busy.value = false; close()
    emit('transferred', { ...result, childName: request.childName })
    window.dispatchEvent(new Event('dfh:refresh'))
  } catch (e) {
    // Only an explicit first-attempt rejection proves that this request did not commit.
    if (!recovering && e.status >= 400 && e.status < 500 && ['INSUFFICIENT_FUNDS', 'INVITE_NOT_FOUND', 'MEMBERSHIP_EXPIRED', 'INVALID_ARGUMENT'].includes(e.payload?.code)) {
      try { sessionStorage.removeItem(storageKey()); pending.value = null } catch { storageFailure.value = true }
    }
    error.value = pending.value ? `充值结果尚未确认：${e.message}。请使用“重试确认”，不会重复扣款。` : e.message
  } finally { busy.value = false }
}
function keys(event) {
  if (event.key === 'Escape') { event.preventDefault(); close(); return }
  if (event.key !== 'Tab') return
  const controls = [...dialog.value.querySelectorAll('button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled])')]
  const first = controls[0], last = controls.at(-1)
  if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog.value)) { event.preventDefault(); last?.focus() }
  else if (!event.shiftKey && (document.activeElement === last || document.activeElement === dialog.value)) { event.preventDefault(); first?.focus() }
}
onBeforeUnmount(() => { generation++; if (visible.value) document.body.style.overflow = previousOverflow })
defineExpose({ open })
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="downline-overlay" @click.self="close" @keydown="keys">
      <form ref="dialog" class="downline-dialog" role="dialog" aria-modal="true" aria-label="给下级充值" tabindex="-1" @submit.prevent="submit">
        <header class="downline-heading"><span class="downline-symbol">¥</span><div><small>DOWNLINE WALLET</small><h2>给下级钱包充值</h2><p>将当前账户奖励余额转入直属下级钱包</p></div><button type="button" class="icon-button" aria-label="关闭充值" :disabled="busy" @click="close">×</button></header>
        <div class="downline-body">
          <p v-if="loading" role="status">正在读取余额与直属下级…</p>
          <section class="downline-balance"><div><span>当前可用余额</span><strong>¥ {{ wallet }}</strong><small>充值成功后将从这里扣除</small></div><span class="downline-wallet-tag">钱包</span></section>
          <label class="downline-field" for="downline-account"><b><i>1</i> 选择直属下级</b></label>
          <select id="downline-account" v-model="target" :disabled="loading||frozen||!accounts.length" aria-label="选择直属下级"><option value="" disabled>{{ accounts.length?'请选择直属下级':'当前没有可充值的直属下级' }}</option><option v-if="pending&&!selected" :value="pending.childId">{{ pending.childName }}（待确认）</option><option v-for="row in accounts" :key="row.id" :value="row.id">{{ row.displayName }} · {{ row.login }}</option></select>
          <label class="downline-field" for="downline-amount"><b><i>2</i> 充值金额</b></label>
          <div class="downline-amount"><span>¥</span><input id="downline-amount" v-model="amount" inputmode="decimal" placeholder="请输入充值金额" :disabled="frozen||loading" /><small>元</small></div>
          <div class="downline-shortcuts"><button v-for="value in [100,500,1000,2000]" :key="value" type="button" :disabled="frozen||loading" @click="shortcut(value)">+{{ value }}</button><button type="button" :disabled="frozen||loading" @click="shortcut('all')">全部余额</button></div>
          <label class="downline-field" for="downline-remark"><b><i>3</i> 充值备注 <small>选填</small></b></label>
          <input id="downline-remark" v-model="remark" placeholder="例如：给下级续费使用" maxlength="200" :disabled="frozen||loading" />
          <dl class="downline-summary"><div><dt>充值账户</dt><dd>{{ selected?.displayName||pending?.childName||'尚未选择' }}</dd></div><div><dt>本次充值</dt><dd class="downline-total">¥ {{ money(amountCents) }}</dd></div><div><dt>充值后余额</dt><dd>¥ {{ money(Math.max(0,walletCents-(amountCents||0))) }}</dd></div></dl>
          <div class="downline-note"><b>✓ 充值资金只能用于系统内业务</b><p>下级到账后，可使用钱包余额为自己的直属下级开通或续费套餐。</p></div>
          <p class="downline-demo">{{ demo?'本地演示：仅变更演示钱包，不涉及真实资金。':'当前未启用演示钱包，充值暂不可用。' }}</p>
          <p v-if="pending" class="downline-pending" role="status">有一笔充值等待确认，金额和收款账号已锁定。关闭后再次打开仍可重试确认。</p>
          <p v-else-if="insufficient" class="downline-error">可用余额不足，当前最多可充值 {{ wallet }} 元。</p>
          <p v-else-if="amount&&(amountCents===null||amountCents<1||amountCents>1000000000)" class="downline-error">请输入 0.01 至 10000000.00 元，最多两位小数。</p>
          <p v-if="error" class="downline-error" role="alert">{{ error }} <button v-if="failedLoad" type="button" @click="load">重新加载</button></p>
        </div>
        <footer><button type="button" class="button" :disabled="busy" @click="close">{{ pending?'暂时关闭':'取消' }}</button><button class="button button-primary" :disabled="!canSubmit">{{ busy?'正在确认…':pending?'重试确认':'确认演示充值' }}</button></footer>
      </form>
    </div>
  </Teleport>
</template>

<style scoped>
.downline-overlay{position:fixed;inset:0;z-index:1100;display:grid;grid-template-columns:minmax(0,1fr);place-items:center;padding:16px;background:#17233280;backdrop-filter:blur(3px)}
.downline-dialog{width:620px;max-width:100%;min-width:0;max-height:calc(100dvh - 32px);display:flex;flex-direction:column;background:#fff;border-radius:20px;box-shadow:0 25px 70px #10233e40;outline:none;overflow:hidden;color:#233143}
.downline-heading{display:flex;align-items:center;gap:14px;padding:22px 24px;border-bottom:1px solid #e9edf3}.downline-symbol{display:grid;place-items:center;width:50px;height:50px;background:linear-gradient(135deg,#edf6ff,#f3f1ff);color:#2870df;border-radius:14px;font-size:30px;font-weight:800;flex:none}.downline-heading small{font-size:10px;letter-spacing:1.8px;color:#8190a3}.downline-heading h2{margin:2px 0;font-size:22px;line-height:1.3;color:#102032}.downline-heading p{margin:0;font-size:12px;color:#8190a3}.downline-heading .icon-button{margin-left:auto;flex:none;background:#f4f6f9;border-radius:50%;color:#738298}
.downline-body{overflow-y:auto;overscroll-behavior:contain;padding:20px 24px;min-height:0}.downline-balance{display:flex;align-items:center;justify-content:space-between;padding:18px 20px;background:linear-gradient(120deg,#f7faff,#f7f8fd);border:1px solid #e3e8ef;border-radius:14px}.downline-balance div{display:grid;gap:3px}.downline-balance span,.downline-balance small{font-size:12px;color:#8190a3}.downline-balance strong{font-size:28px;color:#2364b0;line-height:1.3}.downline-wallet-tag{padding:7px 12px;background:white;border-radius:10px;box-shadow:0 5px 14px #274d7610;color:#4588c8!important}.downline-field{display:block;margin:20px 0 8px;font-size:13px}.downline-field b{display:flex;align-items:center;gap:7px}.downline-field i{font-style:normal;border-radius:6px;background:linear-gradient(145deg,#309bdf,#4279d7);color:white;display:grid;place-items:center;width:21px;height:22px;font-size:12px}.downline-field small{font-size:11px;color:#8893a4;font-weight:400}
.downline-body>select,.downline-body>input{display:block;width:100%;height:44px;border:1px solid #dce0e6;border-radius:10px;background:#fff;padding:10px 12px;font-size:13px;color:#273647}.downline-amount{display:flex;align-items:center;gap:10px;height:50px;border:1px solid #dce0e6;border-radius:10px;padding:0 14px}.downline-amount span{font-size:22px;font-weight:700;color:#4081c0}.downline-amount input{border:0;outline:0;width:100%;min-width:0;font-size:24px;font-weight:700;background:transparent}.downline-amount input::placeholder{font-size:16px;font-weight:400}.downline-amount small{color:#8190a3}.downline-shortcuts{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}.downline-shortcuts button{background:#f5f9ff;border:1px solid #dce3ed;border-radius:5px;padding:5px 11px;font-size:12px;color:#497aa7}.downline-shortcuts button:hover{border-color:#89b8f0}.downline-summary{display:grid;grid-template-columns:1.3fr 1fr 1fr;background:#fafbfd;border:1px solid #e1e7ee;border-radius:12px;overflow:hidden;margin:20px 0 14px}.downline-summary div{padding:14px;min-width:0}.downline-summary div+div{border-left:1px solid #e9edf3}.downline-summary dt{font-size:11px;color:#8590a0}.downline-summary dd{margin:4px 0 0;font-size:13px;font-weight:600;overflow-wrap:anywhere}.downline-summary .downline-total{color:#dd6e42;font-size:17px}.downline-note{background:#f2faf7;border:1px solid #dbeee3;border-radius:10px;padding:12px;color:#388267;font-size:12px}.downline-note p{margin:5px 0 0;font-size:11px;color:#728c83}.downline-demo{color:#7d8797;font-size:12px;margin-bottom:0}.downline-error{color:#be4e41;font-size:12px}.downline-pending{font-size:12px;color:#93631a;background:#fff8e8;padding:10px;border-radius:8px}.downline-dialog footer{display:flex;justify-content:flex-end;gap:12px;padding:14px 24px;border-top:1px solid #e8edf4;background:#fcfdff;flex-shrink:0}.downline-dialog footer .button{height:42px;min-width:115px;border-radius:10px}.downline-dialog footer .button-primary{min-width:170px}.downline-dialog input:focus,.downline-dialog select:focus,.downline-dialog button:focus-visible{outline:2px solid #80b6f6;outline-offset:2px}
@media(max-width:640px){.downline-overlay{padding:8px}.downline-dialog{max-height:calc(100dvh - 16px)}.downline-heading{padding:22px 19px;gap:12px}.downline-heading h2{font-size:20px}.downline-heading p{font-size:11px}.downline-body{padding:16px 19px}.downline-summary{grid-template-columns:1fr}.downline-summary div+div{border-left:0;border-top:1px solid #e9edf3}.downline-dialog footer{padding:13px 19px}.downline-dialog footer .button{flex:1;min-width:0}.downline-dialog footer .button-primary{flex:1.65;min-width:0}}
</style>
