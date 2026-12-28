<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { api } from '../api'
import { createAdminMemberCreation } from '../domain/adminMembers'
import { normalizeAdminPlanCatalog } from '../domain/adminPlans'
import {
  adminMemberFilters, normalizeAdminMemberSession, normalizeAdminMembers, normalizeAdminRelations,
  memberLocked, memberInCategory, filterAdminMembers, adminMemberTree, canManageMember,
  adminMemberMoney, adminMemberDate, adminMemberStatus, adminMemberUsage,
  retainedAdminMemberAttempt, validateAdminMemberMutationResult, boundedAdminMemberRequest,
  createAdminWalletMutation, createAdminMembershipMutation
} from '../domain/adminMembers'

const props = defineProps({ sessionKey: { type: [String, Number], default: '' } })
const emit = defineEmits(['session-expired', 'busy-change'])
const session = ref(null), members = ref([]), relations = ref([]), loading = ref(false), saving = ref(false)
const error = ref(''), notice = ref(''), keyword = ref(''), appliedKeyword = ref(''), category = ref('all'), mode = ref('list')
const collapsed = ref(new Set()), selected = ref(null), modal = ref(null), drawerElement = ref(null), modalElement = ref(null)
const now = ref(Date.now()), hasLoaded = ref(false)
let disposed = false, epoch = 0, readSequence = 0, writeSequence = 0, readRequest, writeRequest, refreshTimer
let drawerTrigger, modalTrigger, previousOverflow = '', bodyLocked = false, expiryReported = false
const busy = computed(() => saving.value || modal.value?.uncertain === true)
const rows = computed(() => filterAdminMembers(members.value, appliedKeyword.value, category.value, now.value))
const membershipPlans = ref([]), planLoading = ref(false), planError = ref('')
const selectedAdminPlan = computed(() => membershipPlans.value.find(plan => plan.planCode === modal.value?.draft.planCode) || null)
const tree = computed(() => adminMemberTree(relations.value, members.value, appliedKeyword.value, collapsed.value))
const relationMap = computed(() => new Map(relations.value.map(row => [row.userId, row])))
const scopeLabel = computed(() => session.value?.memberScope.mode === 'ALL' ? '平台全部会员' : '您管理范围内的全部会员')
const money = adminMemberMoney, date = adminMemberDate, status = adminMemberStatus, usage = adminMemberUsage
const allowed = (row, action) => canManageMember(session.value, row, action)
const locked = row => memberLocked(row, now.value)
const countText = value => value === null || value === undefined ? '—' : String(value)
const rate = row => row?.rewardRate === null || row?.rewardRate === undefined ? '—' : `${row.rewardRate.toFixed(2)}%`
const presence = row => row?.online === true ? '在线' : row?.online === false ? '离线' : '—'
const badge = value => ['TRIAL', 'PAID', 'EXPIRED', 'ENABLED', 'DISABLED', 'DELETED', 'DEMO', 'LOCKED'].includes(value) ? value.toLowerCase() : 'unknown'
const title = computed(() => ({ create: '添加会员', displayName: '修改会员姓名', status: modal.value?.draft.status === 'DISABLED' ? '禁止登录' : '恢复登录', forceLogout: '强制全部下线', unlock: '解除登录锁定', password: '重置会员密码', entryCode: '设置会员入口口令', extendExpiry: '延长会员有效期', extendAllExpiry: '延长全部会员有效期', membership: '调整会员套餐', accountWalletRecharge: '会员钱包上分', accountWalletDebit: '会员钱包下分' })[modal.value?.action] || '')
const confirmText = computed(() => ({ create: '创建会员', displayName: '确认修改', status: modal.value?.draft.status === 'DISABLED' ? '确认停用' : '确认启用', forceLogout: '确认强制下线', unlock: '确认解除锁定', password: '确认重置', entryCode: modal.value?.draft.restoreShared ? '确认恢复公共口令' : '保存入口口令', extendExpiry: '确认延期', extendAllExpiry: '确认全部延期', membership: '确认全价调整', accountWalletRecharge: '确认上分', accountWalletDebit: '确认下分' })[modal.value?.action] || '确认')
const isExpiry = computed(() => ['extendExpiry', 'extendAllExpiry'].includes(modal.value?.action))
const isWalletAction = computed(() => ['accountWalletRecharge', 'accountWalletDebit'].includes(modal.value?.action))
const editable = computed(() => !saving.value && !modal.value?.uncertain)

const activeRead = (sequence, version) => !disposed && sequence === readSequence && version === epoch
const activeWrite = (sequence, version, target) => !disposed && sequence === writeSequence && version === epoch && modal.value === target

function clearContext() {
  epoch++; readSequence++; writeSequence++; readRequest?.cancel(); writeRequest?.cancel()
  readRequest = undefined; writeRequest = undefined; loading.value = false; saving.value = false
  members.value = []; relations.value = []; session.value = null; selected.value = null; modal.value = null
  membershipPlans.value = []; planLoading.value = false; planError.value = ''
  keyword.value = ''; appliedKeyword.value = ''; collapsed.value = new Set(); category.value = 'all'; mode.value = 'list'
  hasLoaded.value = false; error.value = ''; notice.value = ''; drawerTrigger = undefined; modalTrigger = undefined
}
function sessionExpired() {
  clearContext(); error.value = '管理员会话已失效，请重新登录'
  if (!expiryReported) { expiryReported = true; emit('session-expired') }
}
function changedSession() { clearContext(); error.value = '管理员账号已变更，旧资料已清空，请刷新' }

async function refresh(options = {}) {
  if (disposed || busy.value) return false
  if (options.quiet && (loading.value || document.hidden || selected.value || modal.value || document.activeElement?.matches('input,textarea,select,[contenteditable="true"]'))) return false
  readRequest?.cancel()
  const sequence = ++readSequence, version = epoch, expectedOwner = session.value?.id
  loading.value = true
  if (!options.quiet) error.value = ''
  const request = boundedAdminMemberRequest(async signal => {
    const identity = normalizeAdminMemberSession(await api.get('/api/admin/auth/me', { signal }))
    if (expectedOwner && identity.id !== expectedOwner) return { changed: true }
    if (identity.memberScope.mode === 'NONE') return { identity, people: [], relationships: [] }
    const query = new URLSearchParams({ keyword: appliedKeyword.value, _: String(Date.now()) })
    const [people, relationships] = await Promise.all([
      api.get(`/api/admin/members?${query}`, { signal }), api.get('/api/admin/relations', { signal })
    ])
    return { identity, people: normalizeAdminMembers(people), relationships: normalizeAdminRelations(relationships) }
  })
  readRequest = request
  try {
    const result = await request.promise
    if (!activeRead(sequence, version)) return false
    if (result.changed) { changedSession(); return false }
    session.value = result.identity; members.value = result.people; relations.value = result.relationships
    expiryReported = false; hasLoaded.value = true; now.value = Date.now()
    if (selected.value) selected.value = result.people.find(row => row.userId === selected.value.userId) || null
    error.value = ''
    return true
  } catch (cause) {
    if (!activeRead(sequence, version) || cause.name === 'AbortError') return false
    if (cause.status === 401) { sessionExpired(); return false }
    if (cause.status === 403) { clearContext(); error.value = cause.message || '当前管理员无权读取会员资料'; return false }
    if (!options.quiet || !hasLoaded.value) error.value = cause.timeout ? '读取会员资料超时，请刷新重试' : cause.message || '会员资料加载失败，请刷新重试'
    return false
  } finally {
    if (activeRead(sequence, version)) { loading.value = false; if (readRequest === request) readRequest = undefined }
  }
}
async function search() {
  if (busy.value) return
  appliedKeyword.value = keyword.value.trim(); await refresh()
}
function switchMode(value) { if (!busy.value) { mode.value = value; if (value === 'relation') category.value = 'all' } }
function toggleTree(userId) { const next = new Set(collapsed.value); next.has(userId) ? next.delete(userId) : next.add(userId); collapsed.value = next }
function openDrawer(row) {
  if (busy.value) return
  drawerTrigger = document.activeElement; selected.value = row
  nextTick(() => drawerElement.value?.querySelector('button')?.focus())
}
function closeDrawer() {
  if (busy.value || modal.value) return
  selected.value = null
  nextTick(() => { if (drawerTrigger?.isConnected) drawerTrigger.focus() })
}
function openCreate() {
  if (busy.value || !session.value?.memberCapabilities?.create || session.value.memberScope?.mode === 'NONE') return
  modalTrigger = document.activeElement
  const draft = { account: '', displayName: '', newPassword: '', confirmPassword: '', planCode: '', rewardRate: '0', parentAccountId: '', reason: '' }
  modal.value = { action: 'create', member: null, draft, attempt: null, error: '', uncertain: false, conflict: false }
  nextTick(() => focusModal())
  void loadCreatePlans()
}
function openAction(action, member = null) {
  if (busy.value || !allowed(member, action)) return
  modalTrigger = document.activeElement
  const draft = { displayName: member?.displayName && member.displayName !== member.account ? member.displayName : '', reason: '', status: member?.accountStatus === 'ENABLED' ? 'DISABLED' : 'ENABLED', newPassword: '', confirmPassword: '', entryCode: '', confirmEntryCode: '', restoreShared: false, days: '', amount: '', planCode: member?.planCode || '' }
  modal.value = { action, member: member ? { ...member } : null, draft, attempt: null, error: '', uncertain: false, conflict: false }
  nextTick(() => focusModal())
  if (action === 'membership') void loadMembershipPlans()
}
let createPlans = ref([]), createPlanLoading = ref(false), createPlanError = ref(''), createCatalogVersion = ref('')
async function loadCreatePlans() {
  const target = modal.value
  if (!target || target.action !== 'create') return
  createPlans.value = []; createPlanLoading.value = true; createPlanError.value = ''
  try {
    const rows = normalizeAdminPlanCatalog(await api.get('/api/admin/plans'))
    if (modal.value !== target) return
    const paid = rows.filter(p => p.planCode !== 'TRIAL' && p.active)
    if (!paid.length) throw new Error('当前没有可分配的正式套餐')
    createPlans.value = paid.map(p => ({ planCode: p.planCode, planName: p.planName, price: p.price, durationDays: p.durationDays }))
    createCatalogVersion.value = rows[0].catalogVersion
    if (!createPlans.value.some(p => p.planCode === target.draft.planCode)) target.draft.planCode = createPlans.value[0].planCode
  } catch (cause) { if (modal.value === target) createPlanError.value = cause.message || '套餐目录读取失败' }
  finally { if (modal.value === target) createPlanLoading.value = false }
}
async function loadMembershipPlans() {
  const target = modal.value
  if (!target || target.action !== 'membership') return
  membershipPlans.value = []
  planLoading.value = true; planError.value = ''
  try {
    const result = await api.get(`/api/admin/members/${encodeURIComponent(target.member.userId)}/membership-options`)
    if (modal.value !== target) return
    if (!result || result.accountId !== target.member.userId || result.membershipRevision !== target.member.membershipRevision || result.walletVersion !== target.member.walletVersion || !Array.isArray(result.plans)) throw new Error('会员或钱包版本已变化，请刷新会员资料后重试')
    membershipPlans.value = result.plans.filter(row => row && typeof row.planCode === 'string' && row.planCode !== 'TRIAL' && typeof row.planName === 'string' && typeof row.price === 'string' && /^\d+\.\d{2}$/.test(row.price) && Number.isSafeInteger(row.durationDays) && row.durationDays > 0 && (row.active === true || row.planCode === target.member?.planCode))
    if (!membershipPlans.value.length) throw new Error('当前没有可供会员调整的正式套餐')
    if (!membershipPlans.value.some(row => row.planCode === target.draft.planCode)) target.draft.planCode = membershipPlans.value[0].planCode
  } catch (cause) { if (modal.value === target) planError.value = cause.message || '套餐目录读取失败' }
  finally { if (modal.value === target) planLoading.value = false }
}
function closeAction() {
  if (busy.value) return
  modal.value = null
  nextTick(() => { if (modalTrigger?.isConnected) modalTrigger.focus(); else drawerElement.value?.querySelector('button')?.focus() })
}
function focusModal() { (modalElement.value?.querySelector('input:not([disabled]),textarea:not([disabled])') || modalElement.value?.querySelector('button:not([disabled])') || modalElement.value)?.focus() }

async function refreshDraft() {
  const target = modal.value
  if (!target || busy.value) return
  if (!(await refresh())) return
  if (modal.value !== target) return
  const latest = target.member && members.value.find(row => row.userId === target.member.userId)
  if (target.member && !latest) { target.error = '该会员已不在当前管理范围内'; return }
  if (!allowed(latest, target.action)) { target.error = '当前管理员无法执行此操作'; return }
  target.member = latest ? { ...latest } : null; target.attempt = null; target.conflict = false
  target.error = ''; notice.value = '已更新会员版本，表单内容已保留，请核对后再次确认'
  if (target.action === 'membership') await loadMembershipPlans()
  if (target.action === 'create') await loadCreatePlans()
}

async function submit() {
  const target = modal.value
  if (!target || saving.value || target.conflict) return
  if (!allowed(target.member, target.action)) { target.error = '当前管理员无法执行此操作'; return }
  target.error = ''
  try {
    if (!target.attempt) {
      const key = createRequestId()
      target.attempt = target.action === 'create' ? createAdminMemberCreation(target.draft, key, createCatalogVersion.value)
        : target.action === 'membership' ? createAdminMembershipMutation(target.member, target.draft, key)
        : isWalletAction.value ? createAdminWalletMutation(target.action, target.member, target.draft, key)
          : retainedAdminMemberAttempt(null, target.action, target.member, target.draft, key)
    }
  } catch (cause) { target.error = cause.message; return }
  const attempt = target.attempt, owner = session.value?.id, sequence = ++writeSequence, version = epoch
  saving.value = true; readSequence++; readRequest?.cancel(); readRequest = undefined; loading.value = false
  const request = boundedAdminMemberRequest(async signal => {
    const identity = normalizeAdminMemberSession(await api.get('/api/admin/auth/me', { signal }))
    if (identity.id !== owner) return { changed: true }
    if (activeWrite(sequence, version, target)) session.value = identity
    if (!canManageMember(identity, target.member, target.action)) { const cause = new Error('当前管理员无法执行此操作'); cause.status = 403; throw cause }
    const payload = await api.request(attempt.path, { method: attempt.method, body: JSON.stringify(attempt.body), headers: { 'Idempotency-Key': attempt.requestId }, signal })
    if (attempt.action === 'accountWalletRecharge' || attempt.action === 'accountWalletDebit') {
      const expectedAction = attempt.action === 'accountWalletRecharge' ? 'recharge' : 'debit'
      if (!payload || payload.requestId !== attempt.requestId || payload.accountId !== target.member.userId || payload.action !== expectedAction || payload.amount !== attempt.body.amount || !Number.isSafeInteger(payload.walletVersion) || payload.walletVersion < target.member.walletVersion || typeof payload.walletAmount !== 'string' || !/^\d+\.\d{2}$/.test(payload.walletAmount)) throw new Error('钱包回执不完整，请使用原请求重试核对')
      if (!payload.member) throw new Error('钱包回执缺少最新会员资料，请使用原请求重试核对')
      return { wallet: payload, member: normalizeAdminMembers([payload.member])[0] }
    }
    if (attempt.action === 'membership') {
      if (!payload || payload.requestId !== attempt.requestId || !payload.member || !Number.isSafeInteger(payload.affectedMembers) || payload.affectedMembers !== 1) throw new Error('套餐调整回执不完整，请使用原请求重试核对')
    }
    if (attempt.action === 'create') {
      if (!payload || payload.requestId !== attempt.requestId || !payload.member || payload.operation !== 'create') throw new Error('创建回执不完整，请使用原请求重试核对')
    }
    return validateAdminMemberMutationResult(payload, attempt)
  })
  writeRequest = request
  try {
    const result = await request.promise
    if (!activeWrite(sequence, version, target)) return
    if (result.changed) { changedSession(); return }
    if (result.wallet) {
      const current = members.value.find(row => row.userId === target.member.userId)
      if (current) {
        const next = { ...current, walletBalance: Number(result.wallet.walletAmount), walletVersion: result.wallet.walletVersion }
        members.value = members.value.map(row => row.userId === next.userId ? next : row)
        if (selected.value?.userId === next.userId) selected.value = next
      }
    }
    if (result.member) {
      if (!members.value.some(row => row.userId === result.member.userId)) members.value = [result.member, ...members.value]
      else members.value = members.value.map(row => row.userId === result.member.userId ? result.member : row)
      if (selected.value?.userId === result.member.userId) selected.value = result.member
    }
    const messages = { create: '会员创建成功，可用所设账号密码登录', displayName: '会员姓名已更新', status: '会员状态已更新，原会话已失效', forceLogout: '会员已强制下线', unlock: '该会员可定位的登录锁定已解除', password: '会员密码已重置，全部设备已下线', entryCode: attempt.body.restoreShared ? '已恢复公共入口口令' : '会员入口口令已更新', membership: '已按所选正式套餐价格调整会员套餐', accountWalletRecharge: '已完成会员钱包本地上分', accountWalletDebit: '已完成会员钱包本地下分' }
    notice.value = isExpiry.value ? `已为 ${result.affectedMembers} 位会员延长 ${attempt.body.days} 天${result.skippedMembers ? `；另有 ${result.skippedMembers} 位会员不适用延期，已跳过` : ''}` : messages[target.action]
    target.uncertain = false; saving.value = false; writeRequest = undefined; closeAction()
    await refresh({ quiet: true })
  } catch (cause) {
    if (!activeWrite(sequence, version, target) || cause.name === 'AbortError') return
    if (cause.status === 401) { sessionExpired(); return }
    const unknown = !cause.status || cause.status >= 500 || cause.status === 408
    target.uncertain = unknown
    target.conflict = cause.status === 409
    target.error = unknown ? `${cause.timeout ? '请求超时，' : ''}结果尚未确认，请重试本次操作。原表单已保留，同一操作不会重复执行。` : cause.message || '操作失败，请核对后重试'
    if (!unknown) target.attempt = null
  } finally {
    if (activeWrite(sequence, version, target)) { saving.value = false; if (writeRequest === request) writeRequest = undefined }
  }
}

function focusables() {
  const panel = modal.value ? modalElement.value : selected.value ? drawerElement.value : null
  return { panel, controls: panel ? [...panel.querySelectorAll('button:not([disabled]),input:not([disabled]),textarea:not([disabled]),select:not([disabled]),[tabindex="0"]')].filter(element => element.getClientRects().length && !element.closest('[inert]')) : [] }
}
function trapKey(event) {
  if (!selected.value && !modal.value) return
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); modal.value ? closeAction() : closeDrawer(); return }
  if (event.key !== 'Tab') return
  const { panel, controls } = focusables(), first = controls[0], last = controls.at(-1)
  if (!first) { event.preventDefault(); panel?.focus(); return }
  if (!panel.contains(document.activeElement)) { event.preventDefault(); first.focus() }
  else if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}
function keepFocus(event) { const { panel, controls } = focusables(); if (panel && !panel.contains(event.target)) (controls[0] || panel).focus() }
function beforeUnload(event) { if (busy.value) { event.preventDefault(); event.returnValue = '' } }
function visibilityChanged() { if (document.visibilityState === 'visible') refresh({ quiet: true }) }
function setBodyLock(value) {
  if (value && !bodyLocked) { previousOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden'; bodyLocked = true }
  if (!value && bodyLocked) { document.body.style.overflow = previousOverflow; bodyLocked = false }
}
watch(busy, value => emit('busy-change', !!value), { immediate: true, flush: 'sync' })
watch(() => !!selected.value || !!modal.value, setBodyLock, { flush: 'post' })
watch(() => props.sessionKey, () => { clearContext(); expiryReported = false; refresh() }, { flush: 'sync' })
watch(keyword, value => { if (!value.trim() && appliedKeyword.value && !busy.value) search() })
onBeforeRouteLeave(() => !busy.value)
onMounted(() => {
  refresh(); refreshTimer = setInterval(() => { now.value = Date.now(); refresh({ quiet: true }) }, 10000)
  document.addEventListener('keydown', trapKey, true); document.addEventListener('focusin', keepFocus)
  document.addEventListener('visibilitychange', visibilityChanged); window.addEventListener('beforeunload', beforeUnload)
})
onBeforeUnmount(() => {
  disposed = true; clearContext(); clearInterval(refreshTimer); setBodyLock(false)
  document.removeEventListener('keydown', trapKey, true); document.removeEventListener('focusin', keepFocus)
  document.removeEventListener('visibilitychange', visibilityChanged); window.removeEventListener('beforeunload', beforeUnload)
  emit('busy-change', false)
})
defineExpose({ refresh })
</script>

<template>
  <section class="am-panel" :aria-busy="loading">
    <header class="am-heading">
      <div><h2>{{ session?.readOnly ? '会员资料查询' : '会员资料与账号管控' }}</h2><p>会员资料、套餐状态、返佣比例与账号管控集中管理</p></div>
      <div class="am-head-actions">
        <div class="am-mode-switch" aria-label="会员展示方式">
          <button type="button" :class="{ active: mode === 'list' }" :aria-pressed="mode === 'list'" :disabled="busy" @click="switchMode('list')"><i>☷</i><span><b>会员列表</b><small>账号与套餐管控</small></span></button>
          <button type="button" :class="{ active: mode === 'relation' }" :aria-pressed="mode === 'relation'" :disabled="busy" @click="switchMode('relation')"><i>层</i><span><b>层级图</b><small>查看上下级关系</small></span></button>
        </div>
        <button v-if="mode === 'list' && allowed(null, 'extendAllExpiry')" type="button" class="am-manage" :disabled="busy" @click="openAction('extendAllExpiry')">延长全部会员有效期</button>
        <button v-if="mode === 'list' && allowed(null, 'create')" type="button" class="am-manage am-add-member" :disabled="busy" @click="openCreate">+ 添加会员</button>
        <form class="am-search" @submit.prevent="search"><input v-model.trim="keyword" aria-label="搜索会员账号或姓名" :placeholder="mode === 'relation' ? '搜索层级内的账号或姓名' : '搜索会员账号或姓名'" maxlength="120" :disabled="busy" /><button type="submit" :disabled="loading || busy">{{ loading ? '搜索中…' : '搜索' }}</button></form>
      </div>
    </header>
    <p v-if="session?.readOnly" class="am-scope">当前为只读查询，不提供任何修改操作。</p>
    <p v-else-if="session?.memberScope.mode === 'NONE'" class="am-scope">当前管理员尚未获授会员管理范围。</p>
    <p v-else-if="session?.memberScope.mode === 'EXPLICIT'" class="am-scope">仅显示当前管理员被明确授予的会员管理范围。</p>
    <p v-if="notice" class="am-notice" role="status">{{ notice }}</p>
    <p v-if="error" class="am-error" role="alert">{{ error }} <button type="button" :disabled="loading || busy" @click="refresh()">重试读取</button></p>
    <div v-if="mode === 'list'" class="am-filters" aria-label="会员分类"><button v-for="filter in adminMemberFilters" :key="filter.key" type="button" :class="{ active: category === filter.key }" :aria-pressed="category === filter.key" :disabled="busy" @click="category = filter.key"><span>{{ filter.name }}</span><b>{{ members.filter(row => memberInCategory(row, filter.key, now)).length }}</b></button></div>
    <div v-if="mode === 'list'" class="am-table-scroll" role="region" aria-label="会员列表，可左右滚动" tabindex="0">
      <table class="am-table"><thead><tr><th>会员</th><th title="本期累计录入原单，删除不扣减">已录</th><th title="本期已导出原单，图片与表格去重累计">已导</th><th>当前套餐</th><th>会员状态</th><th>账号状态</th><th>在线</th><th class="am-rate-column">返佣比例</th><th>累计充值</th><th class="am-wallet-column">钱包余额</th><th class="am-date-column">注册时间</th><th class="am-date-column">到期时间</th><th>操作</th></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.userId" :data-member-id="row.userId">
          <td><div class="am-account"><b>{{ row.account }}</b><button v-if="allowed(row, 'displayName')" type="button" class="am-name" :class="{ missing: !row.displayName || row.displayName === row.account }" :title="`修改 ${row.account} 的会员姓名`" :disabled="busy" @click="openAction('displayName', row)">{{ row.displayName && row.displayName !== row.account ? row.displayName : '未设置姓名' }} <i>✎</i></button><span v-else class="am-name-label">{{ row.displayName && row.displayName !== row.account ? row.displayName : '未设置姓名' }}</span></div><small>{{ row.remark || '无备注' }}</small></td>
          <td :title="row.periodUsageComplete ? '本期累计录入原单，删除不扣减' : '本期统计可能不完整；未知数量显示 —'">{{ usage(row.periodRecordedOrders, row.periodUsageComplete) }}</td>
          <td :title="row.periodUsageComplete ? '本期图片与表格导出合并去重' : '本期统计可能不完整；未知数量显示 —'">{{ usage(row.periodExportedOrders, row.periodUsageComplete) }}</td>
          <td><b>{{ row.planName || '—' }}</b></td><td><em class="am-badge" :class="badge(row.membershipStatus)">{{ status(row.membershipStatus) }}</em></td><td><em class="am-badge" :class="badge(locked(row) ? 'LOCKED' : row.accountStatus)">{{ locked(row) ? '登录锁定' : status(row.accountStatus) }}</em></td>
          <td><span class="am-presence"><i :class="{ online: row.online === true }"></i>{{ presence(row) }}</span><small>{{ countText(row.activeSessions) }} 个有效会话</small></td>
          <td class="am-rate">{{ rate(relationMap.get(row.userId)) }}</td><td><b>{{ money(row.totalRecharge) }}</b></td><td><b class="am-wallet-balance">{{ money(row.walletBalance) }}</b></td><td>{{ date(row.createdAt) }}</td><td>{{ date(row.expiresAt) }}</td><td><button type="button" class="am-manage" :disabled="busy" @click="openDrawer(row)">{{ session?.readOnly ? '查看会员' : '管理会员' }}</button></td>
        </tr></tbody>
      </table>
      <p v-if="loading && !hasLoaded" class="am-empty" role="status">正在加载会员…</p><p v-else-if="!rows.length && !error" class="am-empty">没有找到符合条件的会员</p>
    </div>
    <div v-else class="am-relation-scroll" role="region" aria-label="代理层级关系，可左右滚动" tabindex="0">
      <div class="am-relation">
        <section class="am-relation-overview"><div><small>代理层级关系</small><h3>{{ session?.displayName || session?.username || '管理员' }} 的代理关系图</h3><p>这里只展示当前管理员权限范围内的代理关系。</p></div><div class="am-relation-metrics"><span>全部下级<b>{{ relations.length }}</b></span><span>直属代理<b>{{ tree.roots }}</b></span><span>当前在线<b>{{ tree.online }}</b></span></div></section>
        <div class="am-relation-guide"><div><b>会员代理层级图</b><small>不同颜色代表不同代理级别，支持展开和收起下级</small></div><div class="am-legend"><span v-for="level in 5" :key="level" :class="`am-level-${level}`">L{{ level }}{{ level === 5 ? '+' : '' }}</span></div><div class="am-tree-actions"><button type="button" @click="collapsed = new Set()">全部展开</button><button type="button" @click="collapsed = new Set(tree.parentIds)">全部收起</button></div></div>
        <div v-for="row in tree.visible" :key="row.userId" class="am-tree-row" :class="`am-level-${Math.min(row.depth + 1, 5)}`" :style="{ paddingLeft: `${18 + row.depth * 34}px` }" :data-relation-id="row.userId">
          <button v-if="row.hasChildren" type="button" class="am-tree-toggle" :aria-label="collapsed.has(row.userId) ? '展开下级' : '收起下级'" :aria-expanded="!collapsed.has(row.userId)" @click="toggleTree(row.userId)">{{ collapsed.has(row.userId) ? '›' : '⌄' }}</button><span v-else class="am-tree-spacer">└</span>
          <span class="am-level-badge"><b>L{{ row.depth + 1 }}</b><small>{{ row.depth + 1 }}级代理</small></span><div class="am-tree-identity"><b>{{ row.account }} <em>{{ row.member?.displayName && row.member.displayName !== row.account ? row.member.displayName : '未设置姓名' }}</em></b><small><strong>会员级别：{{ row.member?.planName || '—' }}</strong><span>上级：{{ row.parentAccount || '无上级会员' }}</span></small></div>
          <span class="am-presence"><i :class="{ online: row.member?.online === true }"></i>{{ presence(row.member) }}</span><em class="am-badge" :class="badge(row.accountStatus)">{{ status(row.accountStatus) }}</em><div class="am-tree-rate"><small>返佣比例</small><b>{{ rate(row) }}</b></div><button type="button" class="am-manage" :disabled="!row.member || busy" @click="openDrawer(row.member)">管理会员</button>
        </div><p v-if="!tree.visible.length" class="am-empty">{{ loading && !hasLoaded ? '正在加载会员…' : '没有找到符合条件的代理关系' }}</p>
      </div>
    </div>
  </section>

  <Teleport to="body">
    <div v-if="selected" class="am-drawer-mask" @click.self="closeDrawer">
      <aside ref="drawerElement" class="am-drawer" role="dialog" :aria-modal="!modal" aria-labelledby="am-drawer-title" :aria-hidden="modal ? true : undefined" :inert="modal ? true : undefined" tabindex="-1">
        <header><div><small>{{ session?.readOnly ? 'READ ONLY' : 'MEMBER CONTROL' }}</small><h2 id="am-drawer-title">{{ session?.readOnly ? '会员详情' : '会员管控' }}</h2></div><button type="button" aria-label="关闭会员管控" :disabled="busy" @click="closeDrawer">×</button></header>
        <section class="am-member-identity"><i>{{ Array.from(selected.account)[0]?.toUpperCase() }}</i><div><b>{{ selected.account }}</b><span>{{ selected.planCode || '—' }} · 上级 {{ selected.parentAccount || '无上级会员' }}</span></div><em class="am-badge" :class="badge(selected.accountStatus)">{{ status(selected.accountStatus) }}</em></section>
        <section class="am-control-stats"><div><span>当前状态</span><b>{{ presence(selected) }}</b></div><div><span>有效会话</span><b>{{ countText(selected.activeSessions) }}</b></div><div><span>最后登录</span><b>{{ date(selected.lastLoginAt) }}</b></div><div><span>最后活跃</span><b>{{ date(selected.lastActiveAt) }}</b></div></section>
        <section class="am-wallet-overview"><i>¥</i><div><span>会员钱包余额</span><strong>{{ money(selected.walletBalance) }}</strong><small>累计上分 {{ money(selected.totalRecharge) }} · 钱包版本 {{ selected.walletVersion ?? '—' }}</small></div></section>
        <section v-if="!session?.readOnly && (allowed(selected, 'accountWalletRecharge') || allowed(selected, 'accountWalletDebit') || allowed(selected, 'membership'))" class="am-control-zone">
          <h3>钱包与套餐操作</h3>
          <article v-if="allowed(selected, 'accountWalletRecharge')"><div><b>会员钱包上分</b><span>本地人工记账，不代表第三方充值</span></div><button type="button" @click="openAction('accountWalletRecharge', selected)">上分</button></article>
          <article v-if="allowed(selected, 'accountWalletDebit')" class="danger"><div><b>会员钱包下分</b><span>余额不足或版本变化时拒绝执行</span></div><button type="button" @click="openAction('accountWalletDebit', selected)">下分</button></article>
          <article v-if="allowed(selected, 'membership')"><div><b>调整会员套餐</b><span>按正式套餐全价扣除会员钱包，套餐权益立即生效</span></div><button type="button" @click="openAction('membership', selected)">调整套餐</button></article>
        </section>
        <section v-if="locked(selected)" class="am-lock-warning"><b>账号已被安全锁定</b><span>连续失败 {{ countText(selected.failedLoginCount) }} 次，锁定至 {{ date(selected.lockedUntil) }}</span><button v-if="allowed(selected, 'unlock')" type="button" @click="openAction('unlock', selected)">解除登录锁定</button></section>
        <section v-if="!session?.readOnly" class="am-control-zone"><h3>登录与会员控制</h3>
          <article v-if="allowed(selected, 'status')" :class="{ danger: selected.accountStatus === 'ENABLED' }"><div><b>{{ selected.accountStatus === 'ENABLED' ? '禁止登录' : '恢复登录' }}</b><span>{{ selected.accountStatus === 'ENABLED' ? '立即撤销全部会话，之后无法再次登录' : '重新允许该会员使用账号密码登录，原会话不会恢复' }}</span></div><button type="button" @click="openAction('status', selected)">{{ selected.accountStatus === 'ENABLED' ? '禁止登录' : '恢复登录' }}</button></article>
          <article v-if="allowed(selected, 'forceLogout')"><div><b>强制全部下线</b><span>撤销该会员所有设备的登录会话，不改变登录权限</span></div><button type="button" :disabled="selected.activeSessions === 0" @click="openAction('forceLogout', selected)">强制下线</button></article>
          <article v-if="allowed(selected, 'entryCode')"><div><b>入口口令</b><span>{{ selected.entryCodeConfigured ? '已设独立口令' : '使用公共口令' }} · 不改变登录密码</span></div><button type="button" @click="openAction('entryCode', selected)">设置入口口令</button></article>
          <article v-if="allowed(selected, 'password')"><div><b>重置登录密码</b><span>设置新密码后，该会员所有设备会立即退出登录</span></div><button type="button" @click="openAction('password', selected)">重置密码</button></article>
          <article v-if="allowed(selected, 'extendExpiry')"><div><b>延长会员有效期</b><span>当前到期时间 {{ date(selected.expiresAt) }}</span></div><button type="button" @click="openAction('extendExpiry', selected)">延长有效期</button></article>
        </section><section v-else class="am-readonly-note"><b>只读查询</b><span>此处仅展示会员资料，不能执行账号控制。</span></section>
        <section class="am-benefits"><h3>会员套餐与权益</h3><p><span>当前套餐</span><b>{{ selected.planName || '—' }}</b></p><p><span>套餐可查看条数</span><b>{{ countText(selected.planRankingLimit) }}</b></p><p><span>当前可查看条数</span><b>{{ countText(selected.effectiveRankingLimit) }}</b></p><p v-if="selected.temporaryRankingLimit !== null"><span>临时额度有效至</span><b>{{ date(selected.temporaryRankingLimitExpiresAt) }}</b></p></section>
        <section class="am-account-meta"><h3>账号信息</h3><p><span>注册时间</span><b>{{ date(selected.createdAt) }}</b></p><p><span>到期时间</span><b>{{ date(selected.expiresAt) }}</b></p><p><span>全部下级</span><b>{{ countText(selected.totalChildren) }} 人</b></p><p><span>累计充值</span><b>{{ money(selected.totalRecharge) }}</b></p></section>
      </aside>
    </div>
    <div v-if="modal" class="am-modal-mask" @click.self="closeAction">
      <form ref="modalElement" class="am-modal" role="dialog" aria-modal="true" aria-labelledby="am-modal-title" :aria-busy="saving" tabindex="-1" @submit.prevent="submit">
        <header><div><small>{{ isExpiry ? 'MEMBERSHIP EXPIRY' : isWalletAction ? 'ACCOUNT WALLET' : modal.action === 'membership' ? 'MEMBERSHIP PLAN' : modal.action === 'password' ? 'RESET PASSWORD' : 'MEMBER CONTROL' }}</small><h3 id="am-modal-title">{{ title }}</h3></div><button type="button" aria-label="关闭操作弹窗" :disabled="busy" @click="closeAction">×</button></header>
        <p v-if="modal.action === 'extendAllExpiry'">将为 <b>{{ scopeLabel }}</b> 延期，包括试用、已到期和停用登录的会员。当前搜索和筛选条件不限制操作范围。</p>
        <p v-else-if="modal.member">会员 <b>{{ modal.member.account }}</b><template v-if="isExpiry">，当前到期时间 {{ date(modal.member.expiresAt) }}</template>。</p>
        <template v-if="modal.action === 'create'">
          <label><span>登录账号</span><input v-model.trim="modal.draft.account" aria-label="登录账号" :disabled="!editable" maxlength="128" autocomplete="off" required placeholder="例如 member01@example.com" /></label>
          <label><span>会员姓名</span><input v-model.trim="modal.draft.displayName" aria-label="会员姓名" :disabled="!editable" maxlength="64" autocomplete="off" required placeholder="1至64字" /></label>
          <div class="password-grid"><label><span>登录密码</span><input v-model="modal.draft.newPassword" aria-label="登录密码" type="password" :disabled="!editable" autocomplete="new-password" minlength="6" maxlength="72" required placeholder="至少6个字符" /></label><label><span>确认密码</span><input v-model="modal.draft.confirmPassword" aria-label="确认密码" type="password" :disabled="!editable" autocomplete="new-password" minlength="6" maxlength="72" required /></label></div>
          <p v-if="createPlanLoading" role="status">正在读取套餐目录…</p>
          <p v-else-if="createPlanError" class="am-form-error" role="alert">{{ createPlanError }} <button type="button" :disabled="!editable" @click="loadCreatePlans">重试</button></p>
          <label v-else><span>正式套餐</span><select v-model="modal.draft.planCode" aria-label="正式套餐" :disabled="!editable || !createPlans.length" required><option v-for="p in createPlans" :key="p.planCode" :value="p.planCode">{{ p.planName }} · {{ p.durationDays }} 天</option></select></label>
          <label><span>返利比例（%）</span><input v-model="modal.draft.rewardRate" aria-label="返利比例" inputmode="decimal" :disabled="!editable" maxlength="8" placeholder="0至100，最多两位小数" /></label>
          <label><span>上级会员（可选）</span><select v-model="modal.draft.parentAccountId" aria-label="上级会员" :disabled="!editable"><option value="">平台主账号</option><option v-for="m in members.filter(row => row.accountStatus === 'ENABLED')" :key="m.userId" :value="m.userId">{{ m.account }} · {{ m.displayName }}</option></select></label>
          <label><span>创建原因（可选）</span><textarea v-model.trim="modal.draft.reason" aria-label="创建原因" :disabled="!editable" maxlength="200" placeholder="最多200字"></textarea></label>
          <p>直接开通所选套餐，不扣钱包余额。新会员首次登录使用公共入口口令，再输入此处设置的账号和密码。</p>
        </template>
        <template v-else-if="modal.action === 'displayName'"><label><span>会员姓名</span><input v-model.trim="modal.draft.displayName" aria-label="会员姓名" :disabled="!editable" maxlength="64" autocomplete="off" required placeholder="请输入会员姓名" /></label><div class="am-form-note"><b>仅修改展示姓名</b><span>会员登录邮箱、上下级关系和已有业务数据均不会改变。</span></div></template>
        <template v-else-if="modal.action === 'status'"><label><span>请输入{{ modal.draft.status === 'DISABLED' ? '停用' : '启用' }}原因</span><textarea v-model.trim="modal.draft.reason" aria-label="操作原因" :disabled="!editable" maxlength="200" required placeholder="请填写本次操作原因"></textarea></label><div class="am-form-note" :class="{ danger: modal.draft.status === 'DISABLED' }"><b>确认{{ modal.draft.status === 'DISABLED' ? '停用' : '启用' }}该会员？</b><span>{{ modal.draft.status === 'DISABLED' ? '停用后全部设备立即下线，之后无法再次登录。' : '恢复后会员需要重新登录，原会话不会恢复。' }}</span></div></template>
        <template v-else-if="modal.action === 'entryCode'">
          <label v-if="modal.member.entryCodeConfigured"><span>入口方式</span><select v-model="modal.draft.restoreShared" :disabled="!editable"><option :value="false">更换独立口令</option><option :value="true">恢复公共口令</option></select></label>
          <template v-if="!modal.draft.restoreShared">
            <label><span>新入口口令</span><input v-model="modal.draft.entryCode" aria-label="新入口口令" type="password" :disabled="!editable" autocomplete="new-password" maxlength="72" required placeholder="至少 6 个字符，最多 72 个 UTF-8 字节" /></label>
            <label><span>确认入口口令</span><input v-model="modal.draft.confirmEntryCode" aria-label="确认入口口令" type="password" :disabled="!editable" autocomplete="new-password" maxlength="72" required /></label>
          </template>
          <p>{{ modal.draft.restoreShared ? '该会员的独立入口口令将失效，下次登录使用公共口令。' : '专属入口口令仅匹配此会员，下次登录仍需输入登录密码。' }}</p>
        </template>
        <template v-else-if="modal.action === 'password'"><p>成功后会强制注销该会员的全部设备。</p><label><span>新密码</span><input v-model="modal.draft.newPassword" aria-label="新密码" type="password" :disabled="!editable" autocomplete="new-password" minlength="6" maxlength="72" required placeholder="至少 6 个字符" /></label><label><span>确认新密码</span><input v-model="modal.draft.confirmPassword" aria-label="确认新密码" type="password" :disabled="!editable" autocomplete="new-password" minlength="6" maxlength="72" required placeholder="请再次输入新密码" /></label><small class="am-input-hint">密码最多 72 个 UTF-8 字节；中文等字符会占多个字节。</small></template>
        <template v-else-if="isWalletAction"><p>{{ modal.action === 'accountWalletRecharge' ? '上分只写入本地会员钱包和审计流水，不表示外部支付已到账。' : '下分不能超过当前会员钱包余额；操作会校验会员版本和钱包版本。' }}</p><label><span>金额（元）</span><input v-model="modal.draft.amount" aria-label="金额" inputmode="decimal" :disabled="!editable" maxlength="20" required placeholder="例如 100.00" /></label><label><span>备注（可选）</span><textarea v-model="modal.draft.reason" aria-label="备注" :disabled="!editable" maxlength="200" placeholder="最多 200 个字符"></textarea></label></template>
        <template v-else-if="modal.action === 'membership'"><p>本地管理员套餐调整按所选正式套餐全价扣款，不使用用户升级抵扣或返利；购买后权益立即生效。</p><p v-if="planLoading" role="status">正在读取套餐目录…</p><p v-else-if="planError" class="am-form-error" role="alert">{{ planError }} <button type="button" :disabled="!editable" @click="loadMembershipPlans">重试</button></p><label v-else><span>正式套餐</span><select v-model="modal.draft.planCode" aria-label="正式套餐" :disabled="!editable || !membershipPlans.length" required><option v-for="plan in membershipPlans" :key="plan.planCode" :value="plan.planCode">{{ plan.planName }} · ¥{{ plan.price }} / {{ plan.durationDays }}天</option></select></label><div v-if="selectedAdminPlan" class="am-form-note" :class="{danger: Number(modal.member.walletBalance || 0) < Number(selectedAdminPlan.price)}"><b>应扣全价 ¥{{ selectedAdminPlan.price }} · 会员钱包 ¥{{ modal.member.walletBalance === null ? '未知' : Number(modal.member.walletBalance).toFixed(2) }}</b><span>{{ Number(modal.member.walletBalance || 0) < Number(selectedAdminPlan.price) ? '当前余额不足；服务器仍会在同一事务中重新核验。' : '下单时服务器会重新核验该套餐版本、会员版本和钱包余额。' }}</span></div><label><span>调整原因（可选）</span><textarea v-model="modal.draft.reason" aria-label="操作原因" :disabled="!editable" maxlength="200" placeholder="最多 200 个字符"></textarea></label><div class="am-form-note"><b>套餐权益立即生效</b><span>已完成订单绑定不可被后续目录改价重算；本地套餐调整不提供升级抵扣或返利。</span></div></template>
        <template v-else-if="isExpiry"><p>未到期从原到期时间起算，已到期从当前时间起算。延期免费，每天按 24 小时计算。</p><label><span>延长天数（1 至 3650 天）</span><input v-model.number="modal.draft.days" aria-label="延长天数" type="number" min="1" max="3650" step="1" :disabled="!editable" required /></label><div class="am-form-note"><b>当前管理范围内执行</b><span>无到期时间的演示账号不创建新的收费期限，将跳过并报告数量。</span></div></template>
        <div v-else-if="modal.action === 'forceLogout'" class="am-form-note"><b>确认强制下线 {{ modal.member.account }} 的全部设备？</b><span>此操作撤销当前登录与记忆登录会话，不改变登录权限。</span></div>
        <div v-else-if="modal.action === 'unlock'" class="am-form-note"><b>确认解除 {{ modal.member.account }} 的登录锁定？</b><span>只清除此会员可定位的失败记录；共享入口和 IP 限制仍按原期限生效。</span></div>
        <p v-if="modal.error" class="am-form-error" role="alert">{{ modal.error }}</p>
        <button v-if="modal.conflict" type="button" class="am-conflict-refresh" :disabled="loading" @click="refreshDraft">{{ loading ? '正在刷新…' : '刷新会员版本并保留表单' }}</button>
        <footer><button type="button" :disabled="busy" @click="closeAction">取消</button><button type="submit" class="am-primary" :disabled="saving || modal.conflict || !allowed(modal.member, modal.action) || (modal.action === 'membership' && (planLoading || !!planError || !membershipPlans.length)) || (modal.action === 'create' && (createPlanLoading || !!createPlanError || !createPlans.length))">{{ saving ? '正在提交…' : modal.uncertain ? '重试本次操作' : confirmText }}</button></footer>
      </form>
    </div>
  </Teleport>
</template>

<style scoped>
.am-heading h2{line-height:1.2}.am-heading p{line-height:1.5!important}.am-drawer>header small{display:block;line-height:1.2}.am-drawer h2{line-height:1.25}
.am-panel{background:#fff;border:1px solid #e0e8f1;border-radius:16px;min-width:0;overflow:hidden;color:#506078;box-shadow:0 8px 24px #182b4510}.am-panel button,.am-drawer button,.am-modal button{font:inherit;cursor:pointer}.am-panel button:disabled,.am-drawer button:disabled,.am-modal button:disabled{opacity:.5;cursor:not-allowed}.am-heading{display:flex;justify-content:space-between;align-items:center;gap:20px;padding:22px;border-bottom:1px solid #edf1f5}.am-heading h2{font-size:17px;color:#13263c;margin:0 0 5px;font-weight:700}.am-heading p{font-size:11px;color:#8292a7;margin:0;line-height:1.7}.am-head-actions{display:flex;align-items:center;gap:12px}.am-mode-switch{display:flex;background:#f1f5f9;border:1px solid #dce5ef;border-radius:12px;gap:4px;padding:4px;flex:none}.am-mode-switch button{background:transparent;border:1px solid transparent;border-radius:9px;display:flex;align-items:center;text-align:left;gap:8px;padding:0 10px;height:39px;color:#61758f}.am-mode-switch button.active{background:white;border-color:#c7ddf3;color:#1679db;box-shadow:0 3px 10px #1a62af12}.am-mode-switch i{display:grid;place-items:center;width:27px;height:27px;border-radius:8px;background:#e5ebf1;font-style:normal;font-weight:800}.am-mode-switch .active i{background:linear-gradient(135deg,#197cdb,#5b64d8);color:#fff}.am-mode-switch span{display:grid;gap:2px}.am-mode-switch b{font-size:11px}.am-mode-switch small{font-size:8px;color:#8a9aae}.am-search{display:flex;gap:8px;min-width:0}.am-search input{width:220px;min-width:0;border:1px solid #d7e0eb;border-radius:8px;height:37px;padding:0 12px;font-size:12px;color:#344a62}.am-search button{border:0;border-radius:8px;height:37px;padding:0 16px;background:#1679db;color:#fff;font-size:12px;white-space:nowrap}.am-panel .am-manage,.am-drawer .am-manage{color:#1472c8;background:#eef8ff;border:1px solid #9bc7ee;border-radius:7px;height:30px;padding:0 12px;font-size:11px;font-weight:700;white-space:nowrap}.am-head-actions>.am-manage{height:37px;background:#fff}.am-filters{background:#fbfcfe;border-bottom:1px solid #edf1f5;display:flex;gap:9px;padding:15px 20px;overflow:auto}.am-filters button{display:flex;align-items:center;gap:9px;flex:none;height:35px;padding:0 12px;color:#63758a;background:#fff;border:1px solid #dce4ed;border-radius:8px;font-size:12px;white-space:nowrap}.am-filters b{display:grid;place-items:center;min-width:20px;height:20px;padding:0 5px;border-radius:10px;background:#edf2f7;color:#7d8fa2;font-size:10px}.am-filters button.active{color:#126dcc;background:#edf7ff;border-color:#98c8f4}.am-filters .active b{color:#fff;background:#197bd5}.am-table-scroll,.am-relation-scroll{max-width:100%;overflow:auto;overscroll-behavior-x:contain;scrollbar-width:thin;scrollbar-color:#b6c5d5 #eef2f6}.am-table{border-collapse:collapse;width:100%;min-width:1350px;white-space:nowrap}.am-table th{text-align:left;color:#7f90a3;background:#f8fafc;padding:12px 14px;font-size:11px;font-weight:600}.am-table td{text-align:left;color:#506078;border-top:1px solid #edf1f5;padding:14px;font-size:12px}.am-table th:first-child{min-width:230px}.am-table .am-date-column{min-width:155px}.am-table .am-rate-column{min-width:205px}.am-table .am-wallet-column{min-width:112px}.am-table td>b{color:#1d2d43;display:block}.am-table td>small{display:block;color:#93a0af;margin-top:5px;font-size:10px}.am-account{display:flex;align-items:center;gap:9px}.am-account>b{color:#1d2d43}.am-table .am-name,.am-name-label{color:#126dcc;background:#e5f2ff;border:0;border-radius:12px;padding:4px 10px;font-weight:700;max-width:220px;overflow:hidden;text-overflow:ellipsis}.am-table .am-name i{font-style:normal}.am-table .am-name.missing{color:#9a7e5a;background:#fff6e7}.am-name-label{font-size:11px}.am-badge{display:inline-flex;font-size:10px;line-height:1.5;font-style:normal;border-radius:6px;padding:2px 7px;color:#718298;background:#edf1f5;white-space:nowrap}.am-badge.paid,.am-badge.enabled{color:#0d897a;background:#dcf6ef}.am-badge.trial,.am-badge.demo{color:#266eb6;background:#e9f2ff}.am-badge.expired,.am-badge.disabled,.am-badge.deleted{color:#bc4e58;background:#fdebee}.am-badge.locked{color:#a85c11;background:#fff0d8}.am-presence{display:flex;align-items:center;gap:7px;font-size:12px;white-space:nowrap}.am-presence i{width:7px;height:7px;background:#b6c1ce;border-radius:50%;display:inline-block}.am-presence i.online{background:#17b59b;box-shadow:0 0 0 4px #17b59b16}.am-table .am-wallet-balance{display:inline-block;color:#0b71d7;background:#f4faff;border:1px solid #b5d9fc;border-radius:8px;padding:6px 10px}.am-rate{font-variant-numeric:tabular-nums}.am-empty{padding:24px;margin:0;color:#8d9aab;text-align:center;font-size:12px}.am-notice,.am-error,.am-scope{margin:0;padding:12px 20px;font-size:12px;line-height:1.6}.am-notice{background:#eef9f3;color:#2e8257}.am-error{background:#fff0f0;color:#b4404c}.am-error button{background:#fff;border:1px solid #edbdc2;color:inherit;border-radius:5px;margin-left:8px;padding:3px 8px}.am-scope{background:#f4f8fd;color:#627c98}.am-relation{min-width:980px}.am-relation-overview{display:flex;align-items:center;justify-content:space-between;gap:28px;color:#fff;background:linear-gradient(125deg,#126fc8,#415dcc 52%,#6d55c3);padding:22px 24px}.am-relation-overview h3{margin:9px 0;font-size:22px}.am-relation-overview p{margin:0;font-size:11px;opacity:.8}.am-relation-overview small{font-size:9px;letter-spacing:1px}.am-relation-metrics{display:flex;gap:28px}.am-relation-metrics span{display:grid;gap:7px;font-size:11px}.am-relation-metrics b{font-size:26px}.am-relation-guide{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:18px 22px;border-bottom:1px solid #e7edf3}.am-relation-guide>div:first-child{display:grid;gap:5px}.am-relation-guide b{font-size:13px;color:#2c4260}.am-relation-guide small{font-size:10px;color:#8294aa}.am-legend{display:flex;gap:8px}.am-legend span{color:var(--am-level);background:var(--am-tint);border-radius:5px;padding:5px 8px;font-size:10px}.am-tree-actions{display:flex;gap:7px}.am-tree-actions button{border:1px solid #d8e2ee;background:#fff;border-radius:6px;color:#657c98;padding:6px 9px;font-size:10px}.am-tree-row{display:flex;align-items:center;gap:12px;min-height:72px;border-bottom:1px solid #e7edf3;border-left:4px solid var(--am-level);background:linear-gradient(90deg,var(--am-tint),#fff 35%);padding-right:20px;white-space:nowrap}.am-level-1{--am-level:#1978d4;--am-tint:#edf6ff}.am-level-2{--am-level:#17a28d;--am-tint:#eaf8f4}.am-level-3{--am-level:#8b5dcc;--am-tint:#f4edff}.am-level-4{--am-level:#d38a28;--am-tint:#fff6e8}.am-level-5{--am-level:#cf5c88;--am-tint:#fff0f6}.am-tree-toggle,.am-tree-spacer{display:grid;place-items:center;width:24px;height:24px;flex:none;color:var(--am-level);font-size:18px}.am-tree-toggle{border:1px solid #d5e2f0;background:#fff;border-radius:6px}.am-level-badge{display:grid;place-items:center;gap:3px;flex:none;color:var(--am-level);background:#fff;border:1px solid var(--am-level);border-radius:9px;padding:6px 9px}.am-level-badge b{font-size:16px}.am-level-badge small{font-size:8px}.am-tree-identity{flex:1;min-width:180px}.am-tree-identity>b{display:block;color:#273d58;font-size:13px}.am-tree-identity em{font-style:normal;color:#71839a;font-size:10px;margin-left:8px}.am-tree-identity>small{display:flex;gap:14px;margin-top:7px;color:#8a9aaf;font-size:10px}.am-tree-identity strong{font-weight:500;color:var(--am-level)}.am-tree-rate{display:grid;gap:5px;text-align:right;min-width:100px;margin-right:12px}.am-tree-rate small{font-size:9px;color:#8798ad}.am-tree-rate b{font-size:14px;color:#354f70}
.am-drawer-mask,.am-modal-mask{position:fixed;inset:0;overscroll-behavior:contain}.am-drawer-mask{z-index:2200;background:#07132280;backdrop-filter:blur(2px)}.am-drawer{position:absolute;top:0;bottom:0;right:0;width:min(510px,100vw);box-sizing:border-box;padding:0 26px 38px;background:#f7f9fc;overflow:auto;color:#243147;box-shadow:-24px 0 70px #07152642;outline:none}.am-drawer>header{display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #e1e7ee;padding:25px 0 19px}.am-drawer header small,.am-modal header small{color:#2581d5;letter-spacing:2px;font-size:9px}.am-drawer h2{margin:5px 0 0;font-size:23px}.am-drawer>header button,.am-modal>header button{background:#fff;color:#687b90;border:1px solid #dce3eb;border-radius:9px;width:35px;height:35px;font-size:22px;flex:none}.am-member-identity{display:flex;align-items:center;gap:12px;padding:24px 0}.am-member-identity>i{background:linear-gradient(135deg,#2281da,#6963d3);color:#fff;display:grid;place-items:center;width:44px;height:44px;border-radius:13px;font-size:20px;font-style:normal;flex:none}.am-member-identity>div{flex:1;min-width:0}.am-member-identity b{display:block;font-size:14px;overflow-wrap:anywhere}.am-member-identity span{display:block;color:#8391a4;font-size:10px;margin-top:6px;overflow-wrap:anywhere}.am-control-stats{display:grid;grid-template-columns:1fr 1fr;gap:10px}.am-control-stats>div{display:grid;gap:6px;background:#fff;border:1px solid #e1e7ef;border-radius:10px;padding:13px}.am-control-stats span{color:#8b9aae;font-size:10px}.am-control-stats b{font-size:12px;color:#405975}.am-wallet-overview{display:flex;align-items:center;gap:14px;border-radius:13px;border:1px solid #b9d8f4;background:linear-gradient(135deg,#edf7ff,#f8fbff);padding:18px;margin:18px 0}.am-wallet-overview>i{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:#197cdb;color:#fff;font-size:24px;font-style:normal}.am-wallet-overview span,.am-wallet-overview small{display:block;color:#7790aa;font-size:10px}.am-wallet-overview strong{display:block;color:#176fc5;font-size:25px;margin:5px 0}.am-lock-warning{display:grid;gap:9px;background:#fff4e7;border:1px solid #f0d7b6;color:#9f671e;border-radius:10px;padding:15px;margin:18px 0;font-size:12px}.am-lock-warning span{font-size:10px}.am-lock-warning button{justify-self:start;border:1px solid #ddb477;background:#fff;color:#a56b21;border-radius:6px;padding:6px 10px;font-size:11px}.am-control-zone h3,.am-account-meta h3,.am-benefits h3{color:#31465f;font-size:13px;margin:20px 0 12px}.am-control-zone article{display:flex;justify-content:space-between;align-items:center;gap:16px;padding:15px 0;border-bottom:1px solid #e1e7ee}.am-control-zone article>div{min-width:0}.am-control-zone article b{display:block;font-size:12px;color:#3c506a}.am-control-zone article span{display:block;font-size:10px;color:#8a98aa;margin-top:5px;line-height:1.6}.am-control-zone article button{flex:none;color:#2675be;background:#fff;border:1px solid #bfd8ef;border-radius:7px;padding:7px 10px;font-size:11px}.am-control-zone article.danger button{color:#b74853;border-color:#e9bbc0;background:#fff8f8}.am-account-meta,.am-benefits{margin-top:20px}.am-account-meta p,.am-benefits p{display:flex;justify-content:space-between;gap:12px;font-size:11px;margin:13px 0}.am-account-meta p span,.am-benefits p span{color:#8a98aa}.am-account-meta p b,.am-benefits p b{color:#526881;font-weight:500;overflow-wrap:anywhere;text-align:right}.am-readonly-note{display:grid;gap:8px;background:#edf5ff;border:1px solid #c7dcef;border-radius:10px;padding:15px;color:#617d9c;font-size:12px}.am-readonly-note span{font-size:10px}
.am-modal-mask{z-index:2250;display:grid;place-items:center;background:#07132299;backdrop-filter:blur(3px);padding:20px;overflow:auto}.am-modal{box-sizing:border-box;color:#344a62;background:#fff;border-radius:16px;width:min(430px,100%);padding:24px;box-shadow:0 30px 90px #07152666;max-height:calc(100dvh - 40px);overflow-y:auto;overscroll-behavior:contain;outline:none}.am-modal>header{display:flex;justify-content:space-between;align-items:center;gap:14px}.am-modal h3{color:#17263a;margin:5px 0 0;font-size:21px}.am-modal>p{color:#718197;margin:18px 0;font-size:12px;line-height:1.7;overflow-wrap:anywhere}.am-modal>p b{color:#2c496a}.am-modal label{display:grid;gap:8px;margin-top:16px;font-size:12px;color:#4c6078}.am-modal input,.am-modal textarea{box-sizing:border-box;width:100%;color:#344a62;background:#fff;border:1px solid #d7e0ea;border-radius:9px;outline:none;padding:11px 12px;font:inherit;min-height:43px}.am-modal textarea{min-height:84px;resize:vertical}.am-modal input:disabled,.am-modal textarea:disabled{background:#f3f6fa;color:#8593a5}.am-form-note{display:grid;gap:6px;margin-top:16px;padding:13px;border-radius:9px;border:1px solid #bed9f2;background:#eff8ff;font-size:11px;color:#4073a0}.am-form-note span{font-size:10px;line-height:1.7;color:#718da6}.am-form-note.danger{background:#fff2f3;border-color:#edc5c9;color:#b44853}.am-input-hint{display:block;color:#8b99aa;font-size:10px;line-height:1.6;margin-top:8px}.am-modal .am-form-error{color:#ae3541;background:#fff1f2;border:1px solid #f2c8cc;border-radius:8px;padding:10px 12px;margin:16px 0 0;font-size:12px}.am-modal footer{display:flex;justify-content:flex-end;gap:9px;margin-top:22px}.am-modal footer button{border:1px solid #d6e0eb;border-radius:8px;color:#61748c;background:#fff;padding:9px 13px;font-size:12px}.am-modal footer .am-primary{color:#fff;background:#1679db;border-color:#1679db}.am-modal .am-conflict-refresh{margin-top:10px;border:1px solid #b9d7f2;background:#f1f8ff;color:#2872b8;padding:8px 10px;border-radius:7px;font-size:11px}.am-panel button:focus-visible,.am-panel input:focus-visible,.am-panel [tabindex]:focus-visible,.am-drawer button:focus-visible,.am-modal button:focus-visible,.am-modal input:focus-visible,.am-modal textarea:focus-visible{outline:2px solid #2685dc;outline-offset:2px}
.am-member-identity{background:#fff;border:1px solid #dce5ef;border-radius:14px;margin:20px 0;padding:18px}.am-control-zone article{background:#fff;border:1px solid #dce5ef;border-radius:12px;padding:16px;margin-bottom:9px}.am-control-zone article.danger{background:#fff9fa;border-color:#f2c4ca}
.am-modal select{box-sizing:border-box;width:100%;min-height:43px;padding:11px 12px;color:#344a62;background:#fff;border:1px solid #d7e0ea;border-radius:9px;font:inherit;outline:none}.am-modal select:disabled{background:#f3f6fa;color:#8593a5}
@media(max-width:1280px){.am-heading{align-items:flex-start}.am-head-actions{flex-wrap:wrap;justify-content:flex-end}.am-search input{width:200px}}
@media(max-width:900px){.am-heading{flex-direction:column;gap:12px}.am-head-actions{justify-content:flex-start;width:100%}.am-search{flex:1}.am-search input{flex:1;width:auto}}
@media(max-width:760px){.am-heading{padding:18px}.am-head-actions{align-items:stretch}.am-search{flex-basis:100%}.am-drawer{padding:0 18px 30px}.am-filters{padding:12px}.am-account{gap:7px}}
.am-add-member{color:#0f8a5f;background:#eafaf2;border-color:#9bdcbf}
.am-modal .password-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
@media(max-width:480px){.am-panel{border-radius:13px}.am-heading{padding:16px}.am-head-actions{flex-direction:column}.am-mode-switch{align-self:flex-start}.am-head-actions>.am-manage{align-self:flex-start}.am-control-stats{grid-template-columns:1fr}.am-control-zone article{align-items:flex-start}.am-modal-mask{align-items:end;padding:0}.am-modal{border-radius:16px 16px 0 0;width:100%;max-height:calc(100dvh - 20px);padding:22px}.am-member-identity{flex-wrap:wrap}.am-member-identity>div{min-width:160px}}
@media(max-width:480px){.am-mode-switch{align-self:stretch}.am-mode-switch button{flex:1;justify-content:center}.am-head-actions>.am-manage{align-self:stretch;width:100%}}
</style>
