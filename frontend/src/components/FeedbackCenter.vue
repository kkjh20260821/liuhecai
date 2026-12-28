<script setup>
import { createRequestId } from '../domain/requestId'
import { ADMIN_PATH } from '../domain/adminPaths'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import { connectFeedbackStream } from '../domain/feedbackStream'

const props = defineProps({ mode: { type: String, default: 'user' } })
const router = useRouter()
const admin = computed(() => props.mode === 'admin')
const prefix = computed(() => admin.value ? '/api/admin/feedback' : '/api/feedback')
const statuses = [
  { code: 'OPEN', key: 'open', label: '待处理', hint: '已送达，等待管理员接收', color: '#b17a2f' },
  { code: 'PROCESSING', key: 'processing', label: '处理中', hint: '保持沟通，推进处理', color: '#347bcf' },
  { code: 'CONFIRM', key: 'confirm', label: '待我确认', hint: '查看结果，确认是否解决', color: '#2b8d79' },
  { code: 'CLOSED', key: 'closed', label: '已解决', hint: '用户已确认处理结果', color: '#2b8d79' },
  { code: 'ADMIN_CLOSED', key: 'adminClosed', label: '已关闭', hint: '管理员主动结束工单', color: '#7a8798' }
]
const categories = [
  { code: 'PROBLEM', label: '问题反馈', icon: '!', hint: '异常或使用问题' },
  { code: 'SUGGESTION', label: '功能建议', icon: '✧', hint: '分享你的好想法' },
  { code: 'OTHER', label: '其他问题', icon: '…', hint: '其他需要帮助的事' }
]
const eventLabels = { START: '开始处理', RESOLVE: '确认解决', REOPEN: '重新打开', ADMIN_CLOSE: '管理员关闭', ADMIN_REOPEN: '管理员重新打开' }
const overview = ref(null)
const list = ref({ items: [], total: 0 })
const filters = reactive({ status: '', query: '', unreadOnly: false, archived: false, category: '', year: '', page: 1, pageSize: 20 })
const searchText = ref('')
const selectedId = ref('')
const detail = ref(null)
const creating = ref(false)
const createDraft = reactive({ title: '', body: '', category: 'PROBLEM', attachments: [] })
const replyDrafts = reactive({})
const currentDraft = computed(() => selectedId.value ? (replyDrafts[selectedId.value] ||= { body: '', attachments: [], markProcessed: false }) : { body: '', attachments: [], markProcessed: false })
const loading = ref(false)
const detailLoading = ref(false)
const busy = ref(false)
const uploading = ref(false)
const error = ref('')
const notice = ref('')
const updatesWaiting = ref(false)
const updateError = ref('')
const selection = ref([])
const confirmation = ref(null)
const closeReason = ref('')
const deleteConfirmed = ref(false)
const preview = ref(null)
const previewLoading = ref(false)
const workspace = ref(null)
const conversationEnd = ref(null)
const totalActive = computed(() => Object.values(overview.value?.counts || {}).reduce((sum, count) => sum + Number(count || 0), 0))
const pageCount = computed(() => Math.max(1, Math.ceil(list.value.total / filters.pageSize)))
const thread = computed(() => detail.value?.thread)
const canReply = computed(() => thread.value && !['CLOSED', 'ADMIN_CLOSED'].includes(thread.value.status))
const recipient = computed(() => overview.value?.recipient?.displayName || overview.value?.recipient?.username || '管理员')
const selectedRows = computed(() => list.value.items.filter(row => selection.value.some(item => item.id === row.id)))
const selectableRows = computed(() => list.value.items.filter(selectable))
const allSelected = computed(() => selectableRows.value.length > 0 && selectedRows.value.length === selectableRows.value.length)
const canArchive = computed(() => selectedRows.value.length > 0 && selectedRows.value.every(row => !row.archivedAt && ['CLOSED', 'ADMIN_CLOSED'].includes(row.status)))
const hasDraft = computed(() => creating.value || Boolean(currentDraft.value.body || currentDraft.value.attachments.length) || Boolean(confirmation.value))
const progressSteps = ['已提交', '处理中', '待确认', '已解决']
const progressIndex = computed(() => ({ OPEN: 0, PROCESSING: 1, CONFIRM: 2, CLOSED: 3, ADMIN_CLOSED: -1 })[thread.value?.status] ?? 0)
const progressHints = { OPEN: '反馈已送达，等待管理员开始处理。', PROCESSING: '管理员正在跟进，你可以继续补充情况。', CONFIRM: '管理员已处理，请查看回复并确认是否解决。', CLOSED: '你已确认解决，沟通记录会继续保留。' }
const quickReplies = [{ label: '补充截图', body: '为便于定位问题，请补充操作页面截图和具体操作步骤。' }, { label: '正在核查', body: '已收到你的反馈，我们正在核查，有进展会在这里回复。' }, { label: '请确认结果', body: '问题已处理，请重新操作确认。如仍有异常，请补充具体情况。' }]
let sequence = 0
let detailSequence = 0
let stopStream
let updateTimer
let pendingUpdate = false
let disposed = false
const readRequests = new Set()
const intents = new Map()

function statusLabel(code) { return statuses.find(item => item.code === code)?.label || code }
function categoryLabel(code) { return categories.find(item => item.code === code)?.label || code }
function dateLabel(value) { if (!value) return '—'; const date = new Date(value); return Number.isNaN(date.getTime()) ? value : date.toLocaleString('zh-CN', { hour12: false }) }
function attachmentUrl(id) { return `${import.meta.env.VITE_API_BASE || ''}${prefix.value}/attachments/${encodeURIComponent(id)}` }
function draftImage(item) { return `data:${item.contentType};base64,${item.data}` }
function requestPayload(key, payload, content = payload) {
  const signature = JSON.stringify(content), previous = intents.get(key)
  if (previous?.signature === signature) return previous.payload
  const snapshot = JSON.parse(JSON.stringify({ requestId: createRequestId(), ...payload }))
  intents.set(key, { signature, payload: snapshot }); return snapshot
}
function clearReplyIntent() { intents.delete(`reply:${selectedId.value}`) }
function clearDraftIntent(target) { if (target === createDraft) intents.delete('create'); else clearReplyIntent() }
function query() {
  const result = new URLSearchParams()
  for (const [key, value] of Object.entries(filters)) if (value !== '' && value !== false && (key !== 'archived' || admin.value)) result.set(key, String(value))
  return result.toString()
}
function fail(e) {
  error.value = e.message || '暂时无法完成操作，请重试'
  if (e.status === 401) {
    list.value = { items: [], total: 0 }; detail.value = null; overview.value = null; stopStream?.()
    router.replace(admin.value ? `${ADMIN_PATH}/login` : '/login')
  }
}
async function loadSummary() {
  const current = ++sequence
  const results = await Promise.all([api.get(`${prefix.value}/overview`), api.get(`${prefix.value}?${query()}`)])
  if (disposed || current !== sequence) return
  overview.value = results[0]; list.value = results[1]
  selection.value = selection.value.filter(item => list.value.items.some(row => row.id === item.id && selectable(row) && row.version === item.version && row.organizationVersion === item.organizationVersion))
  if (filters.page > pageCount.value) { filters.page = pageCount.value; await loadSummary() }
}
async function markRead() {
  if (!thread.value?.unread || hasDraft.value || busy.value || document.visibilityState !== 'visible') return
  const row = thread.value, key = `${row.id}:${row.version}`
  if (readRequests.has(key)) return
  readRequests.add(key)
  try {
    await api.post(`${prefix.value}/${encodeURIComponent(row.id)}/read`, { version: row.version })
    if (thread.value?.id === row.id && thread.value?.version === row.version) detail.value.thread.unread = false
    await loadSummary()
  } catch (e) { readRequests.delete(key); fail(e) }
}
async function loadDetail(id = selectedId.value, { mark = true } = {}) {
  if (!id) return
  const current = ++detailSequence
  detailLoading.value = true
  try {
    const result = await api.get(`${prefix.value}/${encodeURIComponent(id)}`)
    if (disposed || current !== detailSequence || id !== selectedId.value) return
    detail.value = result; updatesWaiting.value = false
    if (mark) await markRead()
  } catch (e) { if (current === detailSequence) { if (e.status === 404) detail.value = null; throw e } }
  finally { if (current === detailSequence) detailLoading.value = false }
}
async function refresh() {
  if (busy.value) return
  loading.value = true; error.value = ''
  try {
    await loadSummary()
    if (!selectedId.value && !creating.value && list.value.items.length) selectedId.value = list.value.items[0].id
    if (selectedId.value && !creating.value) await loadDetail()
  }
  catch (e) { fail(e) }
  finally { loading.value = false }
}
function clearSelected() { selectedId.value = ''; detail.value = null; ++detailSequence }
async function applyFilters() { filters.page = 1; selection.value = []; clearSelected(); await refresh() }
async function search() { filters.query = searchText.value.trim(); await applyFilters() }
async function setTab(tab) { filters.archived = tab === 'archived'; filters.unreadOnly = tab === 'unread'; filters.status = ''; await applyFilters() }
async function setStatus(code) { filters.status = filters.status === code ? '' : code; filters.archived = false; await applyFilters() }
async function setPage(page) { filters.page = page; selection.value = []; clearSelected(); await refresh() }
async function selectTicket(id) {
  if (busy.value || uploading.value) return
  creating.value = false; selectedId.value = id; detail.value = null; error.value = ''; notice.value = ''; confirmation.value = null
  try { await loadDetail(); await scrollToWorkspace() } catch (e) { fail(e) }
}
async function scrollToWorkspace() { await nextTick(); if (window.innerWidth <= 760) workspace.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }) }
async function beginCreate() { creating.value = true; error.value = ''; notice.value = ''; confirmation.value = null; await scrollToWorkspace() }
function cancelCreate() { creating.value = false; if (selectedId.value) loadDetail().catch(fail) }
async function sendCreate() {
  if (busy.value || uploading.value) return
  const payload = { title: createDraft.title.trim(), category: createDraft.category, body: createDraft.body.trim(), attachments: createDraft.attachments }
  if (!payload.title || !payload.body) { error.value = '请填写标题和详细描述'; return }
  const intent = requestPayload('create', payload)
  busy.value = true; error.value = ''; notice.value = ''
  try {
    const result = await api.post(prefix.value, intent)
    ++detailSequence; detail.value = result; selectedId.value = result.thread.id; creating.value = false
    Object.assign(createDraft, { title: '', category: 'PROBLEM', body: '', attachments: [] }); intents.delete('create')
    Object.assign(filters, { page: 1, status: '', query: '', unreadOnly: false, archived: false, category: '', year: '' }); searchText.value = ''
    notice.value = '反馈已发送，可以在这里查看后续处理记录'; await loadSummary()
  } catch (e) { fail(e) }
  finally { busy.value = false }
}
async function conflict(e) {
  fail(e)
  if (e.status === 409 && selectedId.value) {
    try { await loadDetail(selectedId.value, { mark: false }); await loadSummary(); error.value = `${e.message}。已更新处理记录，输入内容已保留，请核对后重试。` }
    catch (nextError) { fail(nextError) }
  }
}
async function sendReply() {
  if (!canReply.value || busy.value || uploading.value) return
  const row = thread.value, draft = currentDraft.value
  const payload = { version: row.version, body: draft.body.trim(), markProcessed: admin.value && draft.markProcessed, attachments: draft.attachments }
  if (!payload.body) { error.value = '请填写回复内容'; return }
  const key = `reply:${row.id}`, intent = requestPayload(key, payload, { body: payload.body, attachments: payload.attachments, markProcessed: payload.markProcessed })
  busy.value = true; error.value = ''; notice.value = ''
  try {
    const result = await api.post(`${prefix.value}/${encodeURIComponent(row.id)}/replies`, intent)
    ++detailSequence; detail.value = result; replyDrafts[row.id] = { body: '', attachments: [], markProcessed: false }; intents.delete(key)
    notice.value = payload.markProcessed ? '处理结果已发送，等待用户确认' : '回复已发送'; await loadSummary()
  } catch (e) { if (e.status === 409 || e.status === 404) intents.delete(key); await conflict(e) }
  finally { busy.value = false }
}
function prepareAction(action) { closeReason.value = ''; confirmation.value = { type: 'action', action, row: { ...thread.value } } }
function selectable(row) { return filters.archived ? Boolean(row.archivedAt) : !row.archivedAt && ['CLOSED', 'ADMIN_CLOSED'].includes(row.status) }
function rowSnapshot({ id, version, organizationVersion }) { return { id, version, organizationVersion } }
function toggleRow(id) {
  if (selection.value.some(item => item.id === id)) selection.value = selection.value.filter(item => item.id !== id)
  else { const row = list.value.items.find(item => item.id === id); if (row && selectable(row)) selection.value.push(rowSnapshot(row)) }
}
function toggleAll() { selection.value = allSelected.value ? [] : selectableRows.value.map(rowSnapshot) }
function prepareOrganize(action, row = null) { deleteConfirmed.value = false; confirmation.value = { type: 'organize', action, rows: row ? [rowSnapshot(row)] : selection.value.map(item => ({ ...item })) } }
const confirmationTitle = computed(() => confirmation.value ? ({ ARCHIVE: '归档所选反馈', UNARCHIVE: '还原所选反馈', DELETE: '删除所选反馈', ...eventLabels })[confirmation.value.action] : '')
function organizeLabel(action) { return ({ ARCHIVE: '归档', UNARCHIVE: '还原', DELETE: '删除' })[action] }
async function confirmAction() {
  const intent = confirmation.value
  if (!intent || busy.value) return
  const action = intent.action
  if (action === 'DELETE' && !deleteConfirmed.value) return
  if (action === 'ADMIN_CLOSE' && !closeReason.value.trim()) { error.value = '请填写关闭原因'; return }
  const payload = intent.type === 'organize' ? { action, items: intent.rows } : { version: intent.row.version, action, ...(action === 'ADMIN_CLOSE' ? { reason: closeReason.value.trim() } : {}) }
  const scope = intent.type === 'organize' ? 'organize' : `action:${intent.row.id}:${action}`
  const path = intent.type === 'organize' ? `${prefix.value}/organize` : `${prefix.value}/${encodeURIComponent(intent.row.id)}/actions`
  const submitted = requestPayload(scope, payload, intent.type === 'organize' ? payload : { action, reason: payload.reason })
  busy.value = true; error.value = ''; notice.value = ''
  try {
    const result = await api.post(path, submitted)
    intents.delete(scope); confirmation.value = null
    if (intent.type === 'organize') {
      notice.value = `${organizeLabel(action)}完成，共 ${result.affected ?? intent.rows.length} 条`; selection.value = []; clearSelected()
    } else { ++detailSequence; detail.value = result; notice.value = `${eventLabels[action]}成功` }
    await loadSummary()
  } catch (e) {
    if (e.status && e.status < 500) confirmation.value = null
    if (e.status === 409 || e.status === 404) { intents.delete(scope); selection.value = [] }
    await conflict(e)
  }
  finally { busy.value = false }
}
function readFile(file) { return new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(String(reader.result).split(',')[1]); reader.onerror = () => reject(new Error('截图读取失败，请重新选择')); reader.readAsDataURL(file) }) }
async function addFiles(event, target) {
  const files = [...(event.target.files || [])]; event.target.value = ''
  if (!files.length) return
  error.value = ''; uploading.value = true
  try {
    if (target.attachments.length + files.length > 3) throw new Error('最多添加 3 张截图')
    for (const file of files) {
      if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) throw new Error('截图仅支持 PNG、JPEG 或 WebP')
      if (!file.size || file.size > 5 * 1024 * 1024) throw new Error('每张截图需大于 0 且不超过 5 MB')
      if (file.name.length > 160) throw new Error('截图文件名不能超过 160 字')
    }
    const additions = await Promise.all(files.map(async file => ({ name: file.name, contentType: file.type, data: await readFile(file) })))
    target.attachments.push(...additions); clearDraftIntent(target)
  } catch (e) { fail(e) } finally { uploading.value = false }
}
async function openAttachment(item) {
  if (previewLoading.value) return
  previewLoading.value = true; error.value = ''
  try {
    const response = await fetch(attachmentUrl(item.id), { credentials: 'include' })
    if (!response.ok) { const body = await response.json().catch(() => null); const e = new Error(body?.message || '截图暂时无法读取'); e.status = response.status; throw e }
    const blob = await response.blob()
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(blob.type)) throw new Error('截图格式无效')
    closePreview(); preview.value = { name: item.name, url: URL.createObjectURL(blob) }
  } catch (e) { fail(e) } finally { previewLoading.value = false }
}
function closePreview() { if (preview.value) URL.revokeObjectURL(preview.value.url); preview.value = null }
function removeAttachment(target, index) { target.attachments.splice(index, 1); clearDraftIntent(target) }
function useQuickReply(item) { currentDraft.value.body = `${currentDraft.value.body}${currentDraft.value.body ? '\n' : ''}${item.body}`.slice(0, 1200); clearReplyIntent() }
function jumpToLatest() { conversationEnd.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }) }
async function applyPendingUpdate() {
  if (disposed || !pendingUpdate || busy.value || loading.value || document.visibilityState !== 'visible') return
  pendingUpdate = false
  try {
    if (hasDraft.value) { updatesWaiting.value = true; await loadSummary() } else await refresh()
  } catch (e) { if (e.status === 401) fail(e); else updateError.value = '自动更新暂不可用，可点击刷新重试' }
}
function queueUpdate() { pendingUpdate = true; clearTimeout(updateTimer); updateTimer = setTimeout(applyPendingUpdate, 150) }
function onVisibility() { if (document.visibilityState === 'visible') queueUpdate() }
watch([busy, loading], () => { if (pendingUpdate && !busy.value && !loading.value) queueUpdate() })
function onEscape(event) { if (event.key === 'Escape' && !busy.value) { closePreview(); confirmation.value = null } }
onMounted(async () => {
  window.addEventListener('dfh:refresh', refresh); window.addEventListener('keydown', onEscape)
  document.addEventListener('visibilitychange', onVisibility)
  await refresh()
  if (!disposed) stopStream = connectFeedbackStream(`${import.meta.env.VITE_API_BASE || ''}${prefix.value}/events`, {
    onChange: queueUpdate,
    onState: state => { updateError.value = state === 'connected' ? '' : state === 'connecting' ? '正在连接实时更新' : '正在重连，仍可手动刷新' },
    onAuthError: fail
  })
})
onBeforeUnmount(() => { disposed = true; ++sequence; ++detailSequence; stopStream?.(); clearTimeout(updateTimer); closePreview(); window.removeEventListener('dfh:refresh', refresh); window.removeEventListener('keydown', onEscape); document.removeEventListener('visibilitychange', onVisibility) })
defineExpose({ refresh })
</script>

<template>
  <section class="fc-center" :class="{ 'fc-admin': admin, 'fc-user': !admin }">
    <header class="fc-hero">
      <div class="fc-hero-copy"><div class="fc-eyebrow">FEEDBACK CENTER</div><h1>意见反馈 <span>{{ admin ? '持续跟进每一个问题' : '一起让体验更好' }}</span></h1><p>{{ admin ? '集中查看用户反馈，记录每一次沟通与处理进度。' : '你的每一个问题与建议，都在这里持续跟进。' }}</p><small class="fc-private"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M12 3 4 6v6c0 4 4 7 8 9 4-2 8-5 8-9V6Z"/><path d="m8 12 3 3 5-6"/></svg>私密沟通 · {{ admin ? '仅反馈用户和接收管理员可见' : '仅你和接收管理员可见' }}</small></div>
      <div class="fc-hero-actions"><small :class="{ 'fc-update-error': updateError }"><i />{{ updateError ? '等待更新' : '实时更新' }}</small><button class="fc-button" :disabled="loading || busy" @click="refresh">{{ loading ? '读取中…' : '刷新' }}</button><button v-if="!admin" class="fc-button fc-primary" :disabled="busy || uploading || !overview?.recipient" @click="beginCreate">＋ 发布反馈</button></div>
    </header>
    <p v-if="overview?.unavailableReason" class="fc-alert" role="status">{{ overview.unavailableReason }}</p>
    <section class="fc-stats" aria-label="反馈状态统计"><button v-for="status in statuses" :key="status.code" :class="{ active: filters.status === status.code }" :aria-pressed="filters.status === status.code" :style="{ '--status-color': status.color }" :disabled="busy" @click="setStatus(status.code)"><span><i aria-hidden="true" />{{ status.code === 'CONFIRM' && admin ? '待用户确认' : status.label }}<em aria-hidden="true">↗</em></span><strong>{{ overview?.counts?.[status.key] ?? '—' }}</strong><small>{{ status.hint }}</small></button></section>
    <form class="fc-filters" role="search" @submit.prevent="search">
      <div class="fc-tabs"><button type="button" :class="{ active: !filters.unreadOnly && !filters.archived }" :disabled="busy" @click="setTab('all')">全部反馈 <span>{{ totalActive }}</span></button><button type="button" :class="{ active: filters.unreadOnly }" :disabled="busy" @click="setTab('unread')">未读消息 <span>{{ overview?.unread ?? 0 }}</span></button><button v-if="admin" type="button" :class="{ active: filters.archived }" :disabled="busy" @click="setTab('archived')">已归档 <span>{{ overview?.archived ?? 0 }}</span></button></div>
      <div class="fc-search"><label class="fc-sr-only" for="fc-search">{{ admin ? '搜索用户反馈' : '搜索我的反馈' }}</label><input id="fc-search" v-model="searchText" type="search" maxlength="100" placeholder="搜索反馈标题或沟通内容…" :disabled="busy"><button class="fc-button" :disabled="busy || loading">搜索</button></div>
      <div v-if="admin" class="fc-extra-filters"><label>反馈类型<select v-model="filters.category" :disabled="busy" @change="applyFilters"><option value="">全部类型</option><option v-for="category in categories" :key="category.code" :value="category.code">{{ category.label }}</option></select></label><label>年份<select v-model="filters.year" :disabled="busy" @change="applyFilters"><option value="">全部年份</option><option v-for="year in overview?.years || []" :key="year" :value="year">{{ year }}</option></select></label><label>每页<select v-model.number="filters.pageSize" :disabled="busy" @change="applyFilters"><option :value="20">20 条</option><option :value="50">50 条</option><option :value="100">100 条</option></select></label></div>
    </form>
    <div v-if="error" class="fc-alert fc-error" role="alert">{{ error }}</div>
    <div v-if="notice" class="fc-alert fc-success" role="status">{{ notice }}</div>
    <div v-if="updatesWaiting || updateError" class="fc-alert" role="status">{{ updatesWaiting ? '有新的处理记录，当前输入已保留。' : updateError }} <button class="fc-link" :disabled="busy" @click="refresh">刷新查看</button></div>
    <div class="fc-layout">
      <aside class="fc-sidebar">
        <section class="fc-list-panel">
          <header><h2>{{ admin ? '反馈工单' : '我的反馈' }}</h2><small>{{ list.total }} 条 · {{ filters.archived ? '最近归档' : '最近更新' }}</small></header>
          <div v-if="admin && list.items.length" class="fc-batch"><label><input type="checkbox" :checked="allSelected" :disabled="busy || !selectableRows.length" @change="toggleAll">本页全选</label><small>已选 {{ selection.length }} 条</small><button v-if="!filters.archived" class="fc-link" :disabled="!canArchive || busy" @click="prepareOrganize('ARCHIVE')">归档</button><template v-else><button class="fc-link" :disabled="!selection.length || busy" @click="prepareOrganize('UNARCHIVE')">还原</button><button class="fc-link fc-danger" :disabled="!selection.length || busy" @click="prepareOrganize('DELETE')">删除</button></template></div>
          <div class="fc-list-scroll">
          <div v-if="!list.items.length" class="fc-list-empty"><span class="fc-empty-icon">✉</span><h3>{{ loading ? '正在读取反馈' : (filters.query || filters.status || filters.unreadOnly || filters.archived) ? '暂无符合条件的反馈' : '还没有反馈' }}</h3><p>{{ admin ? '收到的用户反馈会显示在这里。' : '有问题或建议，可以直接告诉所属管理员。' }}</p></div>
          <div v-else class="fc-ticket-rows"><div v-for="item in list.items" :key="item.id" class="fc-ticket-wrap" :class="{ selected: selectedId === item.id && !creating }"><label v-if="admin" class="fc-select-ticket"><input type="checkbox" :aria-label="`选择反馈：${item.title}`" :checked="selection.some(row => row.id === item.id)" :disabled="busy || !selectable(item)" @change="toggleRow(item.id)"></label><button class="fc-ticket" :disabled="busy || uploading" @click="selectTicket(item.id)"><span class="fc-ticket-title"><b>{{ item.title }}</b><i v-if="item.unread" class="fc-unread" aria-label="未读" /></span><span class="fc-ticket-meta"><em :data-status="item.status">{{ statusLabel(item.status) }}</em><small>{{ categoryLabel(item.category) }}</small></span><p>{{ item.latestSide === 'ADMIN' && !item.latestMessage?.startsWith('管理员') ? '管理员：' : '' }}{{ item.latestMessage || '暂无回复' }}</p><small>{{ admin ? `${item.ownerName || item.ownerUsername || '用户'} · ` : '' }}{{ dateLabel(item.updatedAt) }}</small></button></div></div>
          </div>
          <footer v-if="list.total > filters.pageSize" class="fc-pagination"><button class="fc-button" :disabled="filters.page <= 1 || busy || loading" @click="setPage(filters.page - 1)">上一页</button><span>{{ filters.page }} / {{ pageCount }}</span><button class="fc-button" :disabled="filters.page >= pageCount || busy || loading" @click="setPage(filters.page + 1)">下一页</button></footer>
        </section>
        <section class="fc-guide"><h3>怎样反馈，更容易解决？<span>?</span></h3><p>描述操作步骤和遇到的情况，附上页面截图，帮助管理员更快定位问题。</p><div><span>所在页面</span><span>操作步骤</span><span>问题截图</span></div></section><p class="fc-privacy-note">帖子及截图仅{{ admin ? '反馈用户和接收管理员' : '你和接收管理员' }}可见。</p>
      </aside>
      <section ref="workspace" class="fc-workspace" :aria-busy="detailLoading">
        <form v-if="creating" class="fc-create" @submit.prevent="sendCreate">
          <header><h2>发布新反馈</h2><button type="button" class="fc-button" :disabled="busy || uploading" @click="cancelCreate">取消</button></header>
          <p class="fc-recipient">发送给 <strong>{{ recipient }}</strong> · 所属管理员</p>
          <fieldset class="fc-categories" :disabled="busy"><legend>反馈类型</legend><div><button v-for="category in categories" :key="category.code" type="button" :aria-pressed="createDraft.category === category.code" :class="{ active: createDraft.category === category.code }" @click="createDraft.category = category.code; intents.delete('create')"><span>{{ category.icon }}</span><b>{{ category.label }}</b><small>{{ category.hint }}</small></button></div></fieldset>
          <label class="fc-field"><span>标题 * <small>{{ createDraft.title.length }}/60</small></span><input v-model="createDraft.title" @input="intents.delete('create')" aria-label="标题" required maxlength="60" placeholder="用一句话描述问题或建议" :disabled="busy"></label>
          <label class="fc-field"><span>详细描述 * <small>{{ createDraft.body.length }}/1200</small></span><textarea v-model="createDraft.body" @input="intents.delete('create')" aria-label="详细描述" required maxlength="1200" rows="6" placeholder="在哪个页面、做了什么操作、遇到了什么问题？也可以告诉我们，你希望怎样改进。" :disabled="busy" /></label>
          <label class="fc-upload"><span>补充截图 <small>选填 · 最多 3 张，每张不超过 5 MB</small></span><input type="file" aria-label="补充截图" accept="image/png,image/jpeg,image/webp" multiple :disabled="busy || uploading || createDraft.attachments.length >= 3" @change="addFiles($event, createDraft)"></label>
          <div v-if="createDraft.attachments.length" class="fc-draft-images"><figure v-for="(item, index) in createDraft.attachments" :key="index"><img :src="draftImage(item)" :alt="item.name"><figcaption>{{ item.name }}</figcaption><button type="button" :aria-label="`移除截图 ${item.name}`" :disabled="busy" @click="removeAttachment(createDraft, index)">×</button></figure></div>
          <footer><small>仅你和所属管理员可见</small><button class="fc-button fc-primary" :disabled="busy || uploading || !createDraft.title.trim() || !createDraft.body.trim() || !overview?.recipient">{{ busy ? '发送中…' : uploading ? '读取截图…' : '发送反馈' }}</button></footer>
        </form>
        <template v-else-if="thread">
          <header class="fc-detail-header"><div><small>{{ categoryLabel(thread.category) }} · {{ admin && thread.archivedAt ? '已归档' : '反馈工单' }}</small><h2>{{ thread.title }}</h2><p>{{ admin ? thread.ownerName || thread.ownerUsername : thread.adminName || '管理员' }} · {{ dateLabel(thread.createdAt) }}</p></div><span class="fc-status" :data-status="thread.status">{{ statusLabel(thread.status) }}</span></header>
          <dl class="fc-thread-info"><div><dt>发起人</dt><dd>{{ thread.ownerName || '用户' }}<small>{{ thread.ownerUsername }}</small></dd></div><div><dt>接收管理员</dt><dd>{{ thread.adminName || '管理员' }}</dd></div><div><dt>提交时间</dt><dd>{{ dateLabel(thread.createdAt) }}</dd></div><div><dt>最近更新</dt><dd>{{ dateLabel(thread.updatedAt) }}</dd></div></dl><div v-if="admin && thread.archivedAt" class="fc-archive-info"><span>▣ 已于 {{ dateLabel(thread.archivedAt) }} 归档</span><button class="fc-link" :disabled="busy || detailLoading" @click="prepareOrganize('UNARCHIVE', thread)">移出归档</button><button class="fc-link fc-danger" :disabled="busy || detailLoading" @click="prepareOrganize('DELETE', thread)">删除工单</button></div><div class="fc-ticket-actions"><button v-if="admin && !thread.archivedAt && ['CLOSED', 'ADMIN_CLOSED'].includes(thread.status)" class="fc-button" :disabled="busy || detailLoading" @click="prepareOrganize('ARCHIVE', thread)">归档工单</button><button v-if="admin && thread.status === 'OPEN'" class="fc-button fc-primary" :disabled="busy || detailLoading" @click="prepareAction('START')">开始处理</button><button v-if="!admin && thread.status === 'CONFIRM'" class="fc-button fc-primary" :disabled="busy || detailLoading" @click="prepareAction('RESOLVE')">确认解决</button><button v-if="!admin && thread.status === 'CLOSED'" class="fc-button" :disabled="busy || detailLoading" @click="prepareAction('REOPEN')">重新打开</button><button v-if="admin && thread.status !== 'ADMIN_CLOSED'" class="fc-button fc-danger" :disabled="busy || detailLoading" @click="prepareAction('ADMIN_CLOSE')">关闭工单</button><button v-if="admin && thread.status === 'ADMIN_CLOSED'" class="fc-button" :disabled="busy || detailLoading" @click="prepareAction('ADMIN_REOPEN')">重新打开工单</button></div>
          <div v-if="!admin" class="fc-progress" :class="{ closed: thread.status === 'ADMIN_CLOSED' }" aria-label="当前处理进度"><template v-if="thread.status === 'ADMIN_CLOSED'"><strong>工单已关闭</strong><p>请在沟通记录中查看管理员的关闭原因。</p></template><template v-else><ol><li v-for="(step, index) in progressSteps" :key="step" :class="{ reached: index <= progressIndex, current: index === progressIndex }" :aria-current="index === progressIndex ? 'step' : undefined"><span>{{ index < progressIndex ? '✓' : index + 1 }}</span>{{ step }}</li></ol><p>{{ progressHints[thread.status] }}</p></template></div><div class="fc-conversation-heading"><h3>沟通与处理记录 <span>{{ thread.messageCount ?? detail.messages.length }}</span></h3><button class="fc-link" @click="jumpToLatest">跳到最新 ↓</button></div><div class="fc-conversation"><article v-for="message in detail.messages || []" :key="message.id" class="fc-message" :class="{ 'fc-event': eventLabels[message.kind], 'fc-admin-message': message.side === 'ADMIN' }"><template v-if="eventLabels[message.kind]"><span class="fc-event-symbol">◇</span><div><b>{{ eventLabels[message.kind] }}</b><p v-if="message.body">{{ message.body }}</p><small>{{ message.actorName }} · {{ dateLabel(message.createdAt) }}</small></div></template><template v-else><header><span class="fc-message-avatar">{{ message.side === 'ADMIN' ? '管' : '用' }}</span><b>{{ message.actorName || (message.side === 'ADMIN' ? '管理员' : '用户') }}</b><span v-if="message.side === 'ADMIN'" class="fc-role">管理员</span><time>{{ dateLabel(message.createdAt) }}</time></header><div class="fc-message-content"><p v-if="message.body">{{ message.body }}</p><div v-if="message.attachments?.length" class="fc-saved-images"><button v-for="attachment in message.attachments" :key="attachment.id" :disabled="previewLoading" :aria-label="`查看截图 ${attachment.name}`" @click="openAttachment(attachment)"><img :src="attachmentUrl(attachment.id)" :alt="attachment.name" loading="lazy"><span>{{ attachment.name }}</span></button></div><small v-if="message.kind === 'PROCESSED'" class="fc-processed">已标记处理完，等待用户确认</small></div></template></article><div ref="conversationEnd" /></div>
          <form v-if="canReply" class="fc-reply" @submit.prevent="sendReply"><div v-if="admin" class="fc-quick-replies"><span>快速回复</span><button v-for="item in quickReplies" :key="item.label" type="button" class="fc-button" :disabled="busy" @click="useQuickReply(item)">{{ item.label }}</button></div><label class="fc-field"><span>继续沟通 <small>{{ currentDraft.body.length }}/1200</small></span><textarea v-model="currentDraft.body" @input="clearReplyIntent" aria-label="回复内容" required maxlength="1200" rows="4" placeholder="补充问题或回复处理结果…" :disabled="busy" /></label><label class="fc-upload fc-reply-upload"><span>补充截图 <small>最多 3 张，每张不超过 5 MB</small></span><input type="file" aria-label="回复截图" accept="image/png,image/jpeg,image/webp" multiple :disabled="busy || uploading || currentDraft.attachments.length >= 3" @change="addFiles($event, currentDraft)"></label><div v-if="currentDraft.attachments.length" class="fc-draft-images"><figure v-for="(item, index) in currentDraft.attachments" :key="index"><img :src="draftImage(item)" :alt="item.name"><figcaption>{{ item.name }}</figcaption><button type="button" :aria-label="`移除截图 ${item.name}`" :disabled="busy" @click="removeAttachment(currentDraft, index)">×</button></figure></div><footer><label v-if="admin" class="fc-checkbox"><input v-model="currentDraft.markProcessed" @change="clearReplyIntent" type="checkbox" :disabled="busy">标记已处理，等待用户确认</label><small v-else>仅你和接收管理员可见</small><button class="fc-button fc-primary" :disabled="busy || uploading || detailLoading || !currentDraft.body.trim()">{{ busy ? '发送中…' : '发送回复' }}</button></footer></form>
          <p v-else class="fc-closed-note">{{ thread.status === 'CLOSED' ? '用户已确认问题解决。如需继续沟通，用户可以重新打开工单。' : '管理员已关闭工单。' }}</p>
        </template>
        <div v-else class="fc-detail-empty"><span class="fc-empty-icon">☷</span><h2>{{ detailLoading ? '正在读取处理记录' : '每一条反馈，都有处理记录' }}</h2><p>选择左侧工单，查看完整沟通与处理进度。</p></div>
      </section>
    </div>
    <div v-if="confirmation" class="fc-overlay" @click.self="!busy && (confirmation = null)"><section class="fc-confirm" role="dialog" aria-modal="true" :aria-label="confirmationTitle"><header><h2>{{ confirmationTitle }}</h2><button class="fc-link" :disabled="busy" aria-label="关闭确认" @click="confirmation = null">×</button></header><p v-if="confirmation.type === 'organize'">确认{{ organizeLabel(confirmation.action) }}所选的 {{ confirmation.rows.length }} 条反馈？{{ confirmation.action === 'DELETE' ? '删除后将不再显示，截图也将无法访问。' : confirmation.action === 'UNARCHIVE' ? '还原保留工单原有处理状态。' : '归档保留用户端记录，可随时还原。' }}</p><p v-else>确认{{ eventLabels[confirmation.action] }}「{{ confirmation.row.title }}」？</p><label v-if="confirmation.action === 'ADMIN_CLOSE'" class="fc-field"><span>关闭原因 <small>{{ closeReason.length }}/300</small></span><textarea v-model="closeReason" aria-label="关闭原因" maxlength="300" rows="4" :disabled="busy" placeholder="请说明关闭原因，用户可以查看" /></label><label v-if="confirmation.action === 'DELETE'" class="fc-delete-confirm"><input v-model="deleteConfirmed" type="checkbox" :disabled="busy">我确认删除这些反馈、全部回复及截图</label><p v-if="error" class="fc-error fc-dialog-error" role="alert">{{ error }}</p><footer><button class="fc-button" :disabled="busy" @click="confirmation = null">取消</button><button class="fc-button fc-primary" :disabled="busy || (confirmation.action === 'ADMIN_CLOSE' && !closeReason.trim()) || (confirmation.action === 'DELETE' && !deleteConfirmed)" @click="confirmAction">{{ busy ? '提交中…' : '确认' }}</button></footer></section></div>
    <div v-if="preview" class="fc-overlay fc-preview-overlay" @click.self="closePreview"><section class="fc-preview" role="dialog" aria-modal="true" aria-label="截图预览"><header><b>{{ preview.name }}</b><a :href="preview.url" :download="preview.name" class="fc-button">下载截图</a><button class="fc-button" @click="closePreview">关闭预览</button></header><img :src="preview.url" :alt="preview.name"></section></div>
  </section>
</template>

<style scoped src="../feedback.css"></style>
