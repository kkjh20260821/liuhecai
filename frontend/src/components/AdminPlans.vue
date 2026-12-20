<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { api } from '../api'
import {
  adminPlanPermissions, requiredAdminPlanPermissions, normalizeAdminPlanSession, normalizeAdminPlanCatalog,
  adminPlanCanWrite, newAdminPlanCard, reconcileAdminPlanCards, acknowledgeAdminPlanReview,
  createAdminPlanAttempt, validateAdminPlanSave, applyAdminPlanSaved, boundedAdminPlanRequest
} from '../domain/adminPlans'

const props = defineProps({ sessionKey: { type: [String, Number], default: '' } })
const emit = defineEmits(['session-expired', 'busy-change'])
const session = ref(null), cards = ref([]), catalogVersion = ref(''), loading = ref(false), loaded = ref(false)
const error = ref(''), notice = ref(''), root = ref(null)
const busy = computed(() => cards.value.some(card => card.saving || card.uncertain))
const dirty = computed(() => cards.value.some(card => card.dirty || card.isNew))
const enabled = computed(() => cards.value.filter(card => card.draft.active).length)
const canCreate = computed(() => !!session.value && !session.value.readOnly && session.value.planCapabilities.read && session.value.planCapabilities.write && !!catalogVersion.value)
let epoch = 0, readSequence = 0, writeSequence = 0, readRequest, writeRequest, disposed = false, reportedExpiry = false, leavePermit = false
const trial = card => !card.isNew && card.server?.planCode === 'TRIAL'
const canWrite = card => adminPlanCanWrite(session.value, card)
const readonlyField = (card, field) => busy.value || !canWrite(card) || trial(card) && field !== 'rankingLimit'
const currentRead = (sequence, version) => !disposed && sequence === readSequence && version === epoch
const currentWrite = (sequence, version, card) => !disposed && sequence === writeSequence && version === epoch && cards.value.includes(card)

function clearContext() {
  epoch++; readSequence++; writeSequence++; readRequest?.cancel(); writeRequest?.cancel()
  readRequest = undefined; writeRequest = undefined; session.value = null; cards.value = []; catalogVersion.value = ''
  loading.value = false; loaded.value = false; error.value = ''; notice.value = ''; leavePermit = false
}
function expireSession() {
  clearContext(); error.value = '管理员会话已失效，请重新登录'
  if (!reportedExpiry) { reportedExpiry = true; emit('session-expired') }
}
function changeSession() { clearContext(); error.value = '管理员账号已变更，旧套餐草稿已清空，请刷新' }
function abortError() { const cause = new Error('请求已取消'); cause.name = 'AbortError'; return cause }

async function refresh(options = {}) {
  if (disposed || busy.value) return false
  readRequest?.cancel()
  const sequence = ++readSequence, version = epoch, owner = session.value?.id
  loading.value = true; error.value = ''
  const request = boundedAdminPlanRequest(async signal => {
    const identity = normalizeAdminPlanSession(await api.get('/api/admin/auth/me', { signal }))
    if (!currentRead(sequence, version) || signal.aborted) throw abortError()
    if (owner && identity.id !== owner) return { changed: true }
    if (!identity.planCapabilities.read || identity.readOnly) return { identity, denied: true }
    const plans = normalizeAdminPlanCatalog(await api.get('/api/admin/plans', { signal }))
    return { identity, plans }
  })
  readRequest = request
  try {
    const result = await request.promise
    if (!currentRead(sequence, version)) return false
    if (result.changed) { changeSession(); return false }
    session.value = result.identity; reportedExpiry = false
    if (result.denied) { cards.value = []; catalogVersion.value = ''; error.value = '当前管理员没有套餐目录管理权限'; loaded.value = true; return false }
    const preserved = cards.value.some(card => card.dirty || card.isNew)
    cards.value = reconcileAdminPlanCards(cards.value, result.plans)
    catalogVersion.value = result.plans[0].catalogVersion; loaded.value = true
    if (!options.afterSave && preserved) notice.value = '目录已刷新，未保存的修改已保留。版本变化的套餐请核对后再保存。'
    return true
  } catch (cause) {
    if (!currentRead(sequence, version) || cause.name === 'AbortError') return false
    if (cause.status === 401) { expireSession(); return false }
    if (cause.status === 403) { clearContext(); error.value = cause.message || '当前管理员无权读取套餐目录'; return false }
    error.value = cause.timeout ? '读取套餐目录超时，请刷新重试' : cause.message || '套餐目录加载失败，请刷新重试'
    return false
  } finally { if (currentRead(sequence, version)) { loading.value = false; if (readRequest === request) readRequest = undefined } }
}

function markDirty(card) {
  if (busy.value) return
  card.dirty = true; card.saved = false; card.attempt = null; card.error = ''; leavePermit = false
  if (card.isNew && card.review) card.review.collision = cards.value.some(other => other.clientId !== card.clientId && other.server?.planCode === card.draft.planCode.trim().toUpperCase())
}
function togglePermission(card, code) {
  if (readonlyField(card, 'permissions') || requiredAdminPlanPermissions.includes(code)) return
  card.draft.permissions = card.draft.permissions.includes(code) ? card.draft.permissions.filter(value => value !== code) : [...card.draft.permissions, code]
  markDirty(card)
}
async function addPlan() {
  if (busy.value || loading.value || !canCreate.value) return
  try {
    const card = newAdminPlanCard(cards.value, catalogVersion.value, `new-${createRequestId()}`)
    cards.value.push(card); notice.value = ''; error.value = ''; leavePermit = false
    await nextTick()
    const article = [...root.value.querySelectorAll('[data-plan-key]')].find(element => element.dataset.planKey === card.clientId)
    article?.scrollIntoView({ block: 'center', behavior: 'smooth' }); article?.querySelector('input')?.focus()
  } catch (cause) { error.value = cause.message }
}
function acknowledge(card) {
  if (busy.value || loading.value) return
  try {
    const replacement = acknowledgeAdminPlanReview(card)
    if (!adminPlanCanWrite(session.value, replacement)) throw new Error('当前管理员已无权修改此套餐')
    cards.value = cards.value.map(item => item === card ? replacement : item)
    notice.value = '已保留草稿并更新版本，请再次确认保存'
  } catch (cause) { card.error = cause.message }
}

async function save(card) {
  if (card.saving || loading.value || busy.value && !card.uncertain || card.conflict || !canWrite(card) || !card.dirty) return
  card.error = ''; notice.value = ''; error.value = ''; leavePermit = false
  try { card.attempt = createAdminPlanAttempt(card, createRequestId(), cards.value) }
  catch (cause) { card.error = cause.message; return }
  const attempt = card.attempt, owner = session.value?.id, sequence = ++writeSequence, version = epoch
  readSequence++; readRequest?.cancel(); readRequest = undefined; loading.value = false; card.saving = true
  const request = boundedAdminPlanRequest(async signal => {
    const identity = normalizeAdminPlanSession(await api.get('/api/admin/auth/me', { signal }))
    if (!currentWrite(sequence, version, card) || signal.aborted) throw abortError()
    if (identity.id !== owner) return { changed: true }
    session.value = identity
    if (!adminPlanCanWrite(identity, card)) { const cause = new Error('当前管理员无权保存此套餐'); cause.status = 403; throw cause }
    const payload = await api.put(attempt.path, attempt.body, { signal, headers: { 'Idempotency-Key': attempt.requestId } })
    return { row: validateAdminPlanSave(payload, attempt) }
  })
  writeRequest = request
  try {
    const result = await request.promise
    if (!currentWrite(sequence, version, card)) return
    if (result.changed) { changeSession(); return }
    const isTrial = result.row.planCode === 'TRIAL'
    card.saving = false; card.uncertain = false; writeRequest = undefined
    cards.value = applyAdminPlanSaved(cards.value, card.clientId, result.row)
    notice.value = isTrial ? `试用套餐可查看条数已调整为 ${result.row.rankingLimit} 条` : `${result.row.planName} 已保存，邀请目录和续费报价已更新`
    await refresh({ afterSave: true })
  } catch (cause) {
    if (!currentWrite(sequence, version, card) || cause.name === 'AbortError') return
    if (cause.status === 401) { expireSession(); return }
    const uncertain = !cause.status || cause.status >= 500 || cause.status === 408
    card.uncertain = uncertain
    if (uncertain) card.error = `${cause.timeout ? '请求超时，' : ''}保存结果尚未确认。草稿已冻结，请重试本次保存以确认结果。`
    else {
      card.attempt = null
      card.conflict = cause.status === 409
      card.needsRefresh = card.conflict; card.review = null
      card.error = cause.message || '保存失败，请核对后重试'
    }
  } finally { if (currentWrite(sequence, version, card)) { card.saving = false; if (writeRequest === request) writeRequest = undefined } }
}

function canLeave() {
  if (busy.value) return false
  if (leavePermit) return true
  if (dirty.value && !window.confirm('有未保存的套餐修改，离开后将丢失这些草稿。确认离开？')) return false
  leavePermit = true
  return true
}
function beforeUnload(event) { if (busy.value || dirty.value) { event.preventDefault(); event.returnValue = '' } }
onBeforeRouteLeave(() => { const allowed = canLeave(); if (allowed) leavePermit = false; return allowed })
watch(busy, value => emit('busy-change', value), { immediate: true, flush: 'sync' })
watch(() => props.sessionKey, () => { clearContext(); reportedExpiry = false; refresh() }, { flush: 'sync' })
onMounted(() => { refresh(); window.addEventListener('beforeunload', beforeUnload) })
onBeforeUnmount(() => { disposed = true; clearContext(); window.removeEventListener('beforeunload', beforeUnload); emit('busy-change', false) })
defineExpose({ refresh, canLeave })
</script>

<template>
  <section ref="root" class="ap-plans" :aria-busy="loading">
    <header class="ap-heading"><div><small>MEMBERSHIP LEVELS</small><h2>会员级别与权益</h2><p>统一配置邀请注册和续费可选的会员级别、价格与功能权限</p><p class="ap-scope-note">已保存配置用于套餐展示与报价，现有会员权益保持原设置。</p></div><button v-if="canCreate" type="button" :disabled="busy || loading" @click="addPlan">＋ 新增会员级别</button></header>
    <p v-if="notice" class="ap-notice success" role="status">{{ notice }}</p>
    <p v-if="error" class="ap-notice error" role="alert">{{ error }} <button type="button" :disabled="busy || loading" @click="refresh()">刷新重试</button></p>
    <p v-if="loading && !loaded" class="ap-loading" role="status">正在读取套餐目录…</p>
    <div class="ap-summary" aria-label="套餐摘要"><article><span>套餐总数</span><strong>{{ cards.length }}</strong></article><article><span>已启用</span><strong>{{ enabled }}</strong></article><article><span>已停用</span><strong>{{ cards.length - enabled }}</strong></article></div>
    <div class="ap-grid">
      <article v-for="(card, index) in cards" :key="card.clientId" class="ap-card" :class="{ disabled: !card.draft.active, trial: trial(card), pending: card.uncertain }" :data-plan-code="card.draft.planCode.trim().toUpperCase()" :data-plan-key="card.clientId" :aria-label="`${card.draft.planName || '未命名套餐'}套餐配置`" :aria-busy="card.saving">
        <header><div><b>{{ trial(card) ? '试' : String(index + 1).padStart(2, '0') }}</b><span><strong>{{ card.draft.planName || '未命名套餐' }}</strong><small>{{ card.draft.planCode || '待填写编码' }}</small></span></div><span v-if="trial(card)" class="ap-fixed-badge">系统固定 · 全权限</span><label v-else class="ap-status-switch"><input v-model="card.draft.active" type="checkbox" :aria-label="`${card.draft.planCode} 套餐启用状态`" :disabled="readonlyField(card, 'active')" @change="markDirty(card)" /><i aria-hidden="true"></i><span>{{ card.draft.active ? '已启用' : '已停用' }}</span></label></header>
        <div class="ap-fields">
          <label><span>套餐编码</span><input v-model.trim="card.draft.planCode" aria-label="套餐编码" :disabled="!card.isNew || busy || !session?.planCapabilities.write" maxlength="16" placeholder="例如 VIP_PLUS" autocomplete="off" @input="markDirty(card)" /></label>
          <label><span>会员级别名称</span><input v-model.trim="card.draft.planName" aria-label="会员级别名称" :disabled="readonlyField(card, 'planName')" placeholder="请输入套餐名称" @input="markDirty(card)" /></label>
          <label><span>套餐价格</span><div class="ap-number-input"><b>¥</b><input v-model="card.draft.price" aria-label="套餐价格" type="text" inputmode="decimal" :disabled="readonlyField(card, 'price')" placeholder="0.00" @input="markDirty(card)" /></div></label>
          <label><span>有效天数</span><div class="ap-number-input"><input v-model.number="card.draft.durationDays" aria-label="有效天数" type="number" min="1" max="366" step="1" :disabled="readonlyField(card, 'durationDays')" @input="markDirty(card)" /><b>天</b></div></label>
        </div>
        <section class="ap-permissions"><header><strong>包含功能</strong><em>{{ card.draft.permissions.length }}/{{ adminPlanPermissions.length }}</em></header><div class="ap-permission-grid"><button v-for="permission in adminPlanPermissions" :key="permission.code" type="button" :class="{ selected: card.draft.permissions.includes(permission.code), required: trial(card) || requiredAdminPlanPermissions.includes(permission.code) }" :aria-pressed="card.draft.permissions.includes(permission.code)" :disabled="readonlyField(card, 'permissions') || requiredAdminPlanPermissions.includes(permission.code)" @click="togglePermission(card, permission.code)">{{ permission.name }}<small v-if="trial(card)">已开放</small><small v-else-if="requiredAdminPlanPermissions.includes(permission.code)">必选</small></button></div><label><span>可查看条数</span><input v-model.number="card.draft.rankingLimit" aria-label="可查看条数" type="number" min="1" max="2147483647" step="1" :disabled="readonlyField(card, 'rankingLimit')" @input="markDirty(card)" /><b>条</b></label><p v-if="trial(card)" class="ap-trial-note">试用期固定 {{ card.draft.durationDays }} 天并开放全部功能；{{ canWrite(card) ? '你可以调整试用账号的可查看条数。' : '只有超级管理员可以调整可查看条数。' }}</p></section>
        <p v-if="card.error" class="ap-card-error" role="alert">{{ card.error }}</p>
        <section v-if="card.conflict" class="ap-review" aria-label="套餐版本核对"><b>目录版本已变化，草稿已保留</b><template v-if="card.review && !card.needsRefresh"><p v-if="card.review.missing">原套餐已不在目录中，无法覆盖保存。</p><p v-else-if="card.isNew && card.review.collision">该编码已有套餐，请为新增草稿修改编码。</p><p v-else-if="card.review.row">最新已保存：{{ card.review.row.planName }} · ¥{{ card.review.row.price }} · {{ card.review.row.durationDays }} 天 · {{ card.review.row.rankingLimit }} 条 · {{ card.review.row.active ? '已启用' : '已停用' }}。当前输入仍为你的草稿。</p><p v-else>目录已重新读取，新增草稿仍未保存。请核对编码和配置。</p><button type="button" :disabled="busy || loading || card.review.missing || card.isNew && card.review.collision" @click="acknowledge(card)">核对后使用新版本</button></template><button v-else type="button" :disabled="busy || loading" @click="refresh()">{{ loading ? '正在刷新…' : '刷新目录并保留草稿' }}</button></section>
        <footer><span :class="{ saved: card.saved }">{{ card.uncertain ? '保存结果待确认' : card.saved ? '✓ 已保存' : card.dirty ? '有未保存修改' : trial(card) ? '固定配置已同步' : '配置已同步' }}</span><button v-if="canWrite(card) || card.uncertain" type="button" :disabled="card.saving || loading || !card.dirty || card.conflict || busy && !card.uncertain || !canWrite(card)" @click="save(card)">{{ card.saving ? '保存中…' : card.uncertain ? '重试本次保存' : trial(card) ? '保存试用条数' : '保存套餐' }}</button><em v-else class="ap-super-lock">{{ trial(card) ? '仅超级管理员可修改' : '当前仅可查看' }}</em></footer>
      </article>
    </div>
  </section>
</template>

<style scoped>
.ap-plans{min-height:620px;color:#354a61;min-width:0}.ap-plans button,.ap-plans input{font:inherit}.ap-plans button{cursor:pointer}.ap-heading{position:relative;display:flex;align-items:center;justify-content:space-between;gap:20px;padding:22px 24px;background:#fff;border:1px solid #e1e8f0;border-radius:14px;box-shadow:0 5px 20px #172c4710}.ap-heading:before{content:"";position:absolute;left:0;top:22px;bottom:22px;width:4px;border-radius:0 3px 3px 0;background:linear-gradient(#299cf4,#1764d5)}.ap-heading small{color:#2875c9;letter-spacing:2px;font-size:9px;font-weight:700}.ap-heading h2{color:#18283e;margin:5px 0 4px;font-size:21px;font-weight:700}.ap-heading p{color:#8191a3;margin:0;font-size:11px;line-height:1.6}.ap-heading .ap-scope-note{margin-top:5px;color:#687e93}.ap-heading>button{color:#fff;background:#2173cf;border:0;border-radius:8px;height:37px;padding:0 15px;font-size:11px;font-weight:700;white-space:nowrap}.ap-summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:15px 0}.ap-summary article{display:flex;justify-content:space-between;align-items:center;gap:12px;background:#fff;border:1px solid #e1e8f0;border-radius:11px;padding:17px 20px}.ap-summary span{color:#8292a4;font-size:11px}.ap-summary strong{color:#236ab9;font-size:23px}.ap-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}.ap-card{min-width:0;background:#fff;border:1px solid #e0e7ef;border-radius:13px;padding:20px;transition:border-color .15s,box-shadow .15s;box-shadow:0 5px 18px #263f5b0b}.ap-card:hover{border-color:#bdd2e7;box-shadow:0 10px 24px #263f5b14}.ap-card.disabled{opacity:.72;background:#f8fafc}.ap-card>header{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:17px}.ap-card>header>div{display:flex;align-items:center;gap:10px;min-width:0}.ap-card>header>div>b{display:grid;place-items:center;flex:none;color:#2670c8;background:#eaf3fc;border-radius:9px;width:35px;height:35px;font-size:12px}.ap-card>header>div>span{display:grid;gap:3px;min-width:0}.ap-card>header strong{color:#26374c;font-size:13px;overflow-wrap:anywhere}.ap-card>header small{color:#8a99aa;font-size:9px;overflow-wrap:anywhere}.ap-status-switch{display:flex;align-items:center;gap:7px;flex:none;position:relative;color:#687a8e;font-size:10px;cursor:pointer}.ap-status-switch input{position:absolute;left:0;top:0;width:32px;height:18px;margin:0;opacity:0;cursor:pointer}.ap-status-switch i{background:#c8d1dc;border-radius:10px;width:32px;height:18px;position:relative;pointer-events:none}.ap-status-switch i:after{content:"";background:#fff;border-radius:50%;width:14px;height:14px;transition:transform .18s;position:absolute;top:2px;left:2px}.ap-status-switch input:checked+i{background:#2674cf}.ap-status-switch input:checked+i:after{transform:translateX(14px)}.ap-status-switch input:focus-visible+i{outline:2px solid #2685dc;outline-offset:3px}.ap-status-switch input:disabled+i{opacity:.55}.ap-fields{display:grid;grid-template-columns:1fr 1fr;gap:11px}.ap-fields>label,.ap-permissions>label{display:grid;gap:5px;min-width:0}.ap-fields label>span,.ap-permissions label>span{color:#7f8fa1;font-size:9px}.ap-fields input{box-sizing:border-box;width:100%;height:35px;min-width:0;color:#354a61;background:#fff;border:1px solid #d6e0ea;border-radius:7px;outline:0;padding:0 10px;font-size:11px}.ap-fields input:focus{border-color:#80b6e9;box-shadow:0 0 0 3px #2382dc12}.ap-fields input:disabled{color:#8795a4;background:#f3f5f7}.ap-number-input{display:flex;align-items:center;background:#fff;border:1px solid #d6e0ea;border-radius:7px;overflow:hidden}.ap-number-input input{border:0;min-width:0}.ap-number-input b{color:#718398;padding:0 9px;font-size:10px;font-weight:500}.ap-permissions{background:#f7f9fc;border-radius:9px;margin-top:15px;padding:14px}.ap-permissions>header{display:flex;justify-content:space-between;margin-bottom:10px}.ap-permissions>header strong{color:#40556d;font-size:11px}.ap-permissions>header em{color:#2872c7;font-size:10px;font-style:normal}.ap-permission-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:7px}.ap-permission-grid button{min-width:0;color:#75869a;background:#fff;border:1px solid #dce4ec;border-radius:6px;min-height:31px;padding:4px 3px;font-size:9px;line-height:1.4}.ap-permission-grid button.selected{color:#226dc3;background:#edf7ff;border-color:#9bc4e9}.ap-permission-grid button.required{cursor:default}.ap-permission-grid button small{color:#8a72ba;margin-left:3px;font-size:7px}.ap-permission-grid button:disabled{cursor:default}.ap-permission-grid button.required:disabled{opacity:1}.ap-permissions>label{grid-template-columns:auto 70px auto;align-items:center;margin-top:10px}.ap-permissions>label input{box-sizing:border-box;text-align:center;border:1px solid #cedbe8;border-radius:6px;width:70px;height:29px;padding:0 7px;color:#26374c;font-size:11px;background:#fff}.ap-permissions>label input:disabled{color:#8795a4;background:#f3f5f7}.ap-permissions>label b{color:#748498;font-size:9px;font-weight:500}.ap-card footer{display:flex;justify-content:flex-end;align-items:center;gap:12px;margin-top:17px}.ap-card footer>span{color:#8b99a8;margin-right:auto;font-size:10px}.ap-card footer>span.saved{color:#168467}.ap-card footer button{color:#fff;background:#256fca;border:0;border-radius:7px;height:34px;padding:0 14px;font-size:10px;font-weight:700}.ap-heading>button:disabled,.ap-card footer button:disabled{cursor:not-allowed;opacity:.55}.ap-card.trial{background:linear-gradient(145deg,#f2f9ff,#fff);border-color:#8fc8ee;box-shadow:0 10px 28px #1777bd18}.ap-card.trial>header>div>b{color:#fff;background:linear-gradient(135deg,#1778d4,#21a2d5)}.ap-fixed-badge{flex:none;color:#176eb7;background:#eaf6ff;border:1px solid #9bcbed;border-radius:15px;padding:6px 10px;font-size:9px;font-weight:800;white-space:nowrap}.ap-trial-note{color:#53738d;background:#edf8ff;border:1px solid #c9e3f5;border-radius:7px;margin:11px 0 0;padding:9px 11px;font-size:9px;line-height:1.55}.ap-super-lock{color:#7a8da1;font-size:9px;font-style:normal}.ap-card.trial input:disabled{color:#597188;background:#edf2f6}.ap-notice{border-radius:9px;padding:12px 17px;margin:15px 0;font-size:12px;line-height:1.6;overflow-wrap:anywhere}.ap-notice.success{color:#08785f;background:#dcf8ef}.ap-notice.error,.ap-card-error{color:#a32934;background:#ffecef}.ap-notice button,.ap-review button{color:#286eb4;background:#fff;border:1px solid #b6d1eb;border-radius:6px;padding:6px 9px;font-size:11px}.ap-notice button{margin-left:9px}.ap-notice button:disabled,.ap-review button:disabled{opacity:.5;cursor:not-allowed}.ap-card-error{font-size:11px;line-height:1.6;border-radius:7px;padding:10px 12px;margin:12px 0 0;overflow-wrap:anywhere}.ap-review{background:#fff8eb;border:1px solid #ebd4ac;border-radius:8px;padding:12px;margin-top:12px;color:#8c672b;font-size:11px;line-height:1.6}.ap-review>p{margin:7px 0;overflow-wrap:anywhere}.ap-review>button{margin-top:8px}.ap-loading{color:#7c8fa5;font-size:12px;text-align:center;padding:16px}.ap-card.pending{border-color:#e0b16b}.ap-plans button:focus-visible,.ap-plans input:focus-visible{outline:2px solid #2685dc;outline-offset:2px}
@media(max-width:1050px){.ap-grid{grid-template-columns:1fr}}
@media(max-width:700px){.ap-heading{flex-direction:column;align-items:flex-start;gap:14px}.ap-heading>button{width:100%}.ap-summary,.ap-fields{grid-template-columns:1fr}.ap-permission-grid{grid-template-columns:1fr 1fr}}
@media(max-width:400px){.ap-card{padding:18px}.ap-fixed-badge{font-size:8px;padding:5px 8px}.ap-card>header{gap:7px}.ap-heading{padding:22px}.ap-card footer{flex-wrap:wrap}}
</style>
