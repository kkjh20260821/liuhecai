<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { LEDGER_PATH } from '../domain/adminPaths'
import { api } from '../api'

const options = [['OVERVIEW', '数据总览'], ['MEMBERS', '会员管理'], ['PAYMENTS', '充值汇总']]
const summary = ref({ availableAdmins: [], outgoing: [], incoming: [] })
const scopes = ref(options.map(([key]) => key))
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const accessCode = ref('')
const freshGrantId = ref('')
const revokeTarget = ref(null)
const revoking = ref(false)
const now = ref(Date.now())
const codeInput = ref(null)
let timer
let readSequence = 0

function localValue(date) { return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16) }
const startsAt = ref(localValue(new Date()))
const expiresAt = ref(localValue(new Date(Date.now() + 86400000)))
function preset(value) {
  const end = new Date(startsAt.value || Date.now())
  if (!Number.isFinite(end.getTime())) return
  if (value === '1d') end.setDate(end.getDate() + 1)
  if (value === '7d') end.setDate(end.getDate() + 7)
  if (value === '1m') end.setMonth(end.getMonth() + 1)
  if (value === '1y') end.setFullYear(end.getFullYear() + 1)
  expiresAt.value = localValue(end)
}
const validation = computed(() => {
  if (!scopes.value.length) return '至少选择一项查账范围'
  const start = new Date(startsAt.value).getTime(), end = new Date(expiresAt.value).getTime()
  if (!Number.isFinite(start) || !Number.isFinite(end)) return '请选择生效和截止时间'
  if (end <= start || end <= now.value) return '截止时间必须晚于生效时间和当前时间'
  return ''
})
function status(row) {
  if (row.revokedAt) return ['REVOKED', '已撤销']
  if (new Date(row.expiresAt).getTime() <= now.value) return ['EXPIRED', '已到期']
  if (new Date(row.startsAt).getTime() > now.value) return ['SCHEDULED', '待生效']
  return ['ACTIVE', '生效中']
}
function displayTime(value) { return value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—' }
function scopeNames(values) { return options.filter(([key]) => values.includes(key)).map(([, label]) => label).join(' / ') }

async function load() {
  if (saving.value || revoking.value) return
  const sequence = ++readSequence
  loading.value = true; error.value = ''
  try {
    const result = await api.get('/api/admin/accounting-access')
    if (sequence === readSequence) summary.value = result
  } catch (e) { if (sequence === readSequence) error.value = e.message }
  finally { if (sequence === readSequence) loading.value = false }
}
async function create() {
  if (saving.value || validation.value) return
  ++readSequence
  loading.value = false; saving.value = true; error.value = ''; notice.value = ''
  accessCode.value = ''; freshGrantId.value = ''
  try {
    const result = await api.post('/api/admin/accounting-access', { scopes: scopes.value, startsAt: new Date(startsAt.value).toISOString(), expiresAt: new Date(expiresAt.value).toISOString() })
    summary.value = result.summary; accessCode.value = result.accessCode; freshGrantId.value = result.grant.id
    notice.value = '授权已创建'
  } catch (e) { error.value = e.message }
  finally { saving.value = false }
}
async function revoke() {
  if (!revokeTarget.value || revoking.value) return
  ++readSequence
  loading.value = false; revoking.value = true; error.value = ''; notice.value = ''
  const id = revokeTarget.value.id
  try {
    summary.value = await api.delete(`/api/admin/accounting-access/${encodeURIComponent(id)}`)
    if (id === freshGrantId.value) { accessCode.value = ''; freshGrantId.value = '' }
    notice.value = '授权已撤销，已有查账会话已失效'; revokeTarget.value = null
  } catch (e) { error.value = e.message }
  finally { revoking.value = false }
}
async function copyCode() {
  try { await navigator.clipboard.writeText(accessCode.value); notice.value = '授权码已复制' }
  catch (_) { codeInput.value?.focus(); codeInput.value?.select(); notice.value = '请复制选中的授权码' }
}
onMounted(() => { load(); timer = setInterval(() => { now.value = Date.now() }, 1000) })
onUnmounted(() => { clearInterval(timer); ++readSequence })
defineExpose({ refresh: load })
</script>

<template>
  <div class="accounting-grants">
    <div v-if="error" class="form-error" role="alert">{{ error }}</div>
    <p v-if="notice" class="grant-success" role="status">{{ notice }}</p>
    <section class="panel grant-create">
      <header><h2>创建临时查账授权</h2><p>选择可查看的数据和有效时间。持有授权码的人仅能读取所选范围。</p></header>
      <form @submit.prevent="create">
        <fieldset :disabled="saving || revoking"><legend>授权范围</legend><label v-for="[key, name] in options" :key="key"><input v-model="scopes" type="checkbox" :value="key">{{ name }}</label></fieldset>
        <div class="grant-dates">
          <label class="field-label">生效时间<input v-model="startsAt" type="datetime-local" required :disabled="saving || revoking"></label>
          <label class="field-label">截止时间<input v-model="expiresAt" type="datetime-local" required :disabled="saving || revoking"></label>
        </div>
        <div class="grant-presets"><span>有效时长</span><button v-for="[key, name] in [['1d','1 天'],['7d','7 天'],['1m','1 个月'],['1y','1 年']]" :key="key" type="button" class="button" :disabled="saving || revoking" @click="preset(key)">{{ name }}</button></div>
        <footer><small>{{ validation || '授权仅提供查账权限，不包含会员修改或充值操作。' }}</small><button class="button button-primary" :disabled="!!validation || saving || revoking">{{ saving ? '创建中…' : '生成授权码' }}</button></footer>
      </form>
    </section>
    <section v-if="accessCode" class="panel grant-code" aria-label="新授权码">
      <div><h2>授权码已生成</h2><p>完整授权码仅本次显示，请妥善保存。可在下方随时撤销。</p></div>
      <label class="field-label">授权码<input ref="codeInput" :value="accessCode" readonly autocomplete="off" spellcheck="false"></label>
      <button class="button button-primary" @click="copyCode">复制授权码</button>
      <RouterLink class="text-button" :to="`${LEDGER_PATH}/login`">前往财务查账入口</RouterLink>
    </section>
    <section class="panel grant-list">
      <header><div><h2>我发出的授权</h2><small>共 {{ summary.outgoing.length }} 条</small></div><button class="button" :disabled="loading || saving || revoking" @click="load">{{ loading ? '加载中…' : '刷新授权' }}</button></header>
      <div class="grant-table-scroll"><table><thead><tr><th>授权码</th><th>允许范围</th><th>有效时间</th><th>状态</th><th>操作</th></tr></thead><tbody>
        <tr v-for="row in summary.outgoing" :key="row.id" :data-grant-id="row.id">
          <td><b>{{ row.codeHint }}</b><small>创建于 {{ displayTime(row.createdAt) }}</small></td><td>{{ scopeNames(row.scopes) }}</td>
          <td>{{ displayTime(row.startsAt) }}<small>至 {{ displayTime(row.expiresAt) }}</small></td>
          <td><span class="status-pill" :class="`grant-${status(row)[0].toLowerCase()}`">{{ status(row)[1] }}</span></td>
          <td><button v-if="!row.revokedAt && status(row)[0] !== 'EXPIRED'" class="text-button danger-text" :disabled="revoking || saving" @click="revokeTarget = row">撤销授权</button><span v-else>—</span></td>
        </tr>
        <tr v-if="!summary.outgoing.length"><td colspan="5" class="empty-cell">{{ loading ? '正在读取' : '暂无发出的授权' }}</td></tr>
      </tbody></table></div>
    </section>
    <section v-if="revokeTarget" class="panel grant-revoke" role="dialog" aria-label="撤销查账授权" aria-modal="false">
      <h2>确认撤销查账授权</h2><p>撤销 {{ revokeTarget.codeHint }} 后，持有此授权码的访客及已登录的查账会话都会失去访问权限。</p>
      <button class="button" :disabled="revoking" @click="revokeTarget = null">取消</button><button class="button button-danger" :disabled="revoking" @click="revoke">{{ revoking ? '撤销中…' : '确认撤销' }}</button>
    </section>
  </div>
</template>

<style scoped>
.accounting-grants{display:grid;gap:16px;min-width:0}.grant-create,.grant-code,.grant-revoke{padding:20px}.accounting-grants h2{font-size:17px;margin:0 0 6px}.accounting-grants p{margin:0 0 16px;color:#748194}.grant-create fieldset{display:flex;gap:24px;flex-wrap:wrap;border:1px solid #e1e8f1;border-radius:8px;padding:12px 14px;margin:16px 0}.grant-create legend{padding:0 5px;color:#53667b}.grant-create fieldset label{display:flex;align-items:center;gap:6px}.grant-create input[type=checkbox]{accent-color:var(--blue);width:16px;height:16px}.grant-dates{display:grid;grid-template-columns:1fr 1fr;gap:16px}.grant-presets{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:14px}.grant-presets>span{color:#748194;font-size:12px}.grant-create footer{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:20px}.grant-code{background:#f2f8ff;border-color:#bcdbfc;display:flex;align-items:end;gap:12px;flex-wrap:wrap}.grant-code>div{width:100%}.grant-code p{margin-bottom:0}.grant-code input{font:700 18px ui-monospace,monospace;letter-spacing:1px;min-width:285px}.grant-list{min-width:0;overflow:hidden}.grant-list>header{padding:16px;display:flex;align-items:center;justify-content:space-between}.grant-table-scroll{overflow:auto}.grant-list table{width:100%;min-width:840px;border-collapse:collapse}.grant-list th,.grant-list td{padding:12px 14px;text-align:left;border-top:1px solid #edf1f5;white-space:nowrap}.grant-list th{background:#f7f9fc;font-size:12px;color:#718094}.grant-list td small{display:block;margin-top:5px;font-size:11px;color:#8b98a6}.grant-active{color:#16845d;background:#e7f7ef}.grant-scheduled{color:#a77618;background:#fff4dc}.grant-revoked,.grant-expired{background:#f0f2f5;color:#85909c}.grant-success{background:#e9f8f1;border-radius:8px;padding:12px;color:#18724e!important;margin:0!important}.grant-revoke{border-color:#e9bac0}.grant-revoke .button{margin-right:8px}@media(max-width:760px){.grant-create,.grant-code,.grant-revoke{padding:15px}.grant-dates{grid-template-columns:1fr}.grant-create fieldset{gap:12px}.grant-create footer{align-items:stretch;flex-direction:column}.grant-code input{min-width:0;width:100%;font-size:16px}.grant-code label{width:100%}.grant-presets .button{padding:0 9px}}
</style>
