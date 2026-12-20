<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
import AccountPageHeader from '../components/AccountPageHeader.vue'
import HelpIcon from '../components/HelpIcon.vue'
import '../devices.css'

const devices = ref([]), loading = ref(false), loaded = ref(false), error = ref(''), message = ref('')
const pendingRemove = ref(null), removing = ref(false), removeError = ref(''), unconfirmedId = ref(null)
const cancelButton = ref(null), dialog = ref(null), page = ref(null)
const controllers = new Set()
let mounted = false, disposed = false, epoch = 0, readGeneration = 0, readController = null, removeTrigger = null, previousOverflow
const accountKey = () => String(identity.account?.id ?? identity.account?.username ?? identity.account?.login ?? '')
const scope = () => ({ epoch, account: accountKey() })
const current = own => !disposed && own.epoch === epoch && own.account === accountKey()
const dateFormat = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Shanghai' })

function dateTime(value) {
  if (value === null || value === undefined || value === '') return '—'
  const date = new Date(typeof value === 'number' && value < 1e12 ? value * 1000 : value)
  return Number.isNaN(date.getTime()) ? '—' : dateFormat.format(date)
}
function isMobile(device) { return /iPhone|iPad|Android/i.test(device.userAgent || '') }
function deviceName(device) {
  const ua = device.userAgent || ''
  if (!ua) return '未知设备'
  const system = /iPhone/i.test(ua) ? 'iPhone' : /iPad/i.test(ua) ? 'iPad' : /Android/i.test(ua) ? 'Android' : /Windows/i.test(ua) ? 'Windows' : /Macintosh|Mac OS X/i.test(ua) ? 'macOS' : /Linux/i.test(ua) ? 'Linux' : '其他设备'
  const browser = /Edg(?:e|A|iOS)?\//i.test(ua) ? 'Edge' : /Firefox|FxiOS/i.test(ua) ? 'Firefox' : /Chrome|CriOS/i.test(ua) ? 'Chrome' : /Safari/i.test(ua) ? 'Safari' : '浏览器'
  return `${system} · ${browser}`
}
function rowsFrom(response) {
  const rows = Array.isArray(response) ? response : response?.items
  const seen = new Set()
  if (!Array.isArray(rows)) throw new Error('登录设备响应不完整，请重新读取。')
  return rows.map(row => {
    if (!row || typeof row !== 'object' || !['string', 'number'].includes(typeof row.sessionId) || String(row.sessionId) === '' || typeof row.current !== 'boolean' || seen.has(String(row.sessionId))) {
      throw new Error('登录设备响应不完整，请重新读取。')
    }
    seen.add(String(row.sessionId))
    return { ...row, sessionId: String(row.sessionId) }
  })
}
async function boundedRequest(run, onStart) {
  const controller = new AbortController()
  let timedOut = false
  controllers.add(controller)
  onStart?.(controller)
  const timer = setTimeout(() => { timedOut = true; controller.abort() }, 15000)
  try { return await run(controller.signal) }
  catch (cause) {
    if (timedOut) { const failure = new Error('请求超时，请重试。'); failure.name = 'TimeoutError'; throw failure }
    throw cause
  } finally { clearTimeout(timer); controllers.delete(controller) }
}
function getDevices(onStart) {
  return boundedRequest(signal => api.get('/api/account/devices', { signal, cache: 'no-store' }).then(rowsFrom), onStart)
}
function restoreFocus() {
  nextTick(() => {
    if (disposed) return
    if (removeTrigger?.isConnected) removeTrigger.focus()
    else page.value?.querySelector('.account-center-refresh')?.focus()
    removeTrigger = null
  })
}
function finishRemoval() {
  pendingRemove.value = null; unconfirmedId.value = null; removeError.value = ''
  message.value = '该设备的登录会话已移除。'
  restoreFocus()
}
async function load() {
  const own = scope(), generation = ++readGeneration
  readController?.abort()
  loading.value = true; error.value = ''
  try {
    const rows = await getDevices(controller => { readController = controller })
    if (!current(own) || generation !== readGeneration) return
    devices.value = rows; loaded.value = true
    if (unconfirmedId.value) {
      if (!rows.some(device => device.sessionId === unconfirmedId.value)) finishRemoval()
      else unconfirmedId.value = null
    }
  } catch (failure) {
    if (current(own) && generation === readGeneration) error.value = failure.message || '登录设备读取失败，请重试。'
  } finally {
    if (current(own) && generation === readGeneration) { loading.value = false; readController = null }
  }
}
function refresh() {
  if (loading.value || removing.value || !accountKey()) return
  message.value = ''
  return load()
}
async function confirmRemove(device) {
  const latest = devices.value.find(row => row.sessionId === device.sessionId)
  if (!latest || latest.current || removing.value || loading.value || !accountKey()) return
  removeTrigger = document.activeElement
  removeError.value = unconfirmedId.value === latest.sessionId ? '上次请求的结果尚未确认，请先重新核对设备列表。' : ''
  pendingRemove.value = latest
  await nextTick()
  cancelButton.value?.focus()
}
function cancelRemove() {
  if (removing.value) return
  pendingRemove.value = null; removeError.value = ''
  restoreFocus()
}
async function remove() {
  if (!pendingRemove.value || removing.value || loading.value || !accountKey()) return
  const own = scope(), id = pendingRemove.value.sessionId
  const latest = devices.value.find(row => row.sessionId === id)
  if (!latest) { pendingRemove.value = null; message.value = '该设备已不在有效会话列表中。'; restoreFocus(); return }
  if (latest.current) { removeError.value = '当前设备不能移除。'; return }
  const verifyOnly = unconfirmedId.value === id
  removing.value = true; removeError.value = ''; message.value = ''; error.value = ''
  let deletionFailure = null
  try {
    if (!verifyOnly) {
      unconfirmedId.value = id
      try { await boundedRequest(signal => api.delete(`/api/account/devices/${encodeURIComponent(id)}`, { signal })) }
      catch (failure) {
        if (!current(own)) return
        // Network failures and missing sessions need an authoritative read before any retry.
        if (failure.status && failure.status < 500 && failure.status !== 404) {
          unconfirmedId.value = null; removeError.value = failure.message || '设备移除失败，请重试。'; return
        }
        deletionFailure = failure
      }
    }
    if (!current(own)) return
    try {
      const rows = await getDevices()
      if (!current(own)) return
      devices.value = rows; loaded.value = true
      const remaining = rows.find(device => device.sessionId === id)
      if (!remaining) { finishRemoval(); return }
      unconfirmedId.value = null
      removeError.value = remaining.current ? '当前设备不能移除。' : deletionFailure
        ? `${deletionFailure.message || '移除请求失败。'}已重新读取列表，该设备仍有有效会话。`
        : '已重新读取列表，该设备仍有有效会话，尚未确认移除。'
    } catch (_) {
      if (current(own)) removeError.value = '移除请求结果尚未确认，设备列表暂时无法读取。请重新核对后再操作。'
    }
  } finally { if (current(own)) removing.value = false }
}
function dialogKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); cancelRemove(); return }
  if (event.key !== 'Tab') return
  const controls = [...event.currentTarget.querySelectorAll('button:not([disabled])')]
  const first = controls[0], last = controls.at(-1)
  if (!first) { event.preventDefault(); dialog.value?.focus(); return }
  if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog.value)) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}
function unlockScroll() {
  if (previousOverflow !== undefined) { document.body.style.overflow = previousOverflow; previousOverflow = undefined }
}
watch(pendingRemove, value => {
  if (value && previousOverflow === undefined) { previousOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden' }
  else if (!value) unlockScroll()
}, { flush: 'sync' })
function resetAccount() {
  epoch++; readGeneration++
  controllers.forEach(controller => controller.abort()); readController = null
  devices.value = []; loaded.value = false; loading.value = false; removing.value = false
  pendingRemove.value = null; unconfirmedId.value = null; removeTrigger = null
  error.value = ''; message.value = ''; removeError.value = ''
  if (mounted && accountKey()) load()
}
watch(accountKey, resetAccount, { flush: 'sync' })
onMounted(() => {
  mounted = true; resetAccount()
  window.addEventListener('dfh:refresh', refresh)
  window.addEventListener('dfh:account-session-changed', resetAccount)
})
onBeforeUnmount(() => {
  disposed = true; epoch++; readGeneration++
  controllers.forEach(controller => controller.abort()); unlockScroll()
  window.removeEventListener('dfh:refresh', refresh)
  window.removeEventListener('dfh:account-session-changed', resetAccount)
})
</script>

<template>
  <section ref="page" class="account-center-page devices-page">
    <AccountPageHeader title="登录设备" description="检查有效登录会话，及时移除不再使用的设备" icon="shield" :loading="loading || removing" @refresh="refresh" />
    <div v-if="error" class="devices-error" role="alert"><span>{{ error }}<small v-if="loaded">当前保留上次读取的设备列表。</small></span><button type="button" :disabled="loading || removing" @click="refresh">重试</button></div>
    <p v-if="message" class="devices-message" role="status">{{ message }}</p>
    <section class="devices-content" :aria-busy="loading || removing" aria-label="有效登录设备">
      <div class="devices-summary">
        <span class="devices-summary-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z" /><path d="m8 12 3 3 5-6" /></svg></span>
        <div><b>{{ loaded ? devices.length : '—' }} 个有效会话</b><small>只有已登录且未过期的设备会显示在这里</small></div>
        <em v-if="loaded && !error">安全状态正常</em>
      </div>
      <div v-if="!loaded" class="devices-empty" role="status"><span v-if="loading" class="devices-spinner" aria-hidden="true" /><HelpIcon v-else name="screen" /><b>{{ loading ? '正在读取登录设备' : error ? '登录设备读取失败' : '等待登录状态' }}</b><small>{{ loading ? '请稍候，正在核验有效会话' : error ? '请重新读取后查看' : '登录后可查看有效设备会话' }}</small></div>
      <div v-else-if="!devices.length" class="devices-empty"><HelpIcon name="screen" /><b>暂无有效设备记录</b><small>成功登录后的设备会显示在这里</small></div>
      <div v-else class="devices-list">
        <article v-for="device in devices" :key="device.sessionId" class="devices-card" :data-current="device.current ? 'true' : 'false'">
          <span class="devices-type" aria-hidden="true"><svg v-if="isMobile(device)" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="6" y="2" width="12" height="20" rx="2.5" /><path d="M10 5h4m-3 14h2" /></svg><HelpIcon v-else name="screen" /></span>
          <div class="devices-main"><div class="devices-title"><h3>{{ deviceName(device) }}</h3><span v-if="device.current" class="devices-current"><i />当前设备</span></div><p class="devices-activity"><span>{{ device.ipAddress || '未知 IP' }}</span><span>最后活跃 {{ dateTime(device.lastActiveAt) }}</span></p><small>登录于 {{ dateTime(device.loginAt) }} · 会话到期 {{ dateTime(device.expiresAt) }}</small></div>
          <button v-if="!device.current" class="devices-remove" type="button" :disabled="loading || removing" @click="confirmRemove(device)">移除设备</button>
        </article>
      </div>
      <p class="devices-security-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z" /><path d="m8 12 3 3 5-6" /></svg><span>移除设备后，该设备需要重新输入账号和密码才能访问系统。</span></p>
    </section>
    <Teleport to="body">
      <div v-if="pendingRemove" class="devices-dialog-mask" @click.self="cancelRemove" @keydown="dialogKeys">
        <section ref="dialog" class="devices-dialog" role="dialog" aria-modal="true" aria-labelledby="remove-device-title" aria-describedby="remove-device-description" :aria-busy="removing" tabindex="-1">
          <span class="devices-dialog-icon" aria-hidden="true"><HelpIcon name="screen" /></span>
          <h2 id="remove-device-title">移除这台设备？</h2>
          <p id="remove-device-description">{{ deviceName(pendingRemove) }}（{{ pendingRemove.ipAddress || '未知 IP' }}）将立即退出登录。</p>
          <p v-if="removeError" class="devices-dialog-error" role="alert">{{ removeError }}</p>
          <footer><button ref="cancelButton" type="button" :disabled="removing" @click="cancelRemove">取消</button><button class="devices-confirm" type="button" :disabled="removing" @click="remove">{{ removing ? '处理中…' : unconfirmedId === pendingRemove.sessionId ? '重新核对' : '确认移除' }}</button></footer>
        </section>
      </div>
    </Teleport>
  </section>
</template>
