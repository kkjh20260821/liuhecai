<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { redirectFailedDomainLogin } from '../domain/domainRouting'
import { accessUsername, authenticatedAccount, authEntryRequest } from '../domain/authEntry'
import { showWorkspaceEntryNotice } from '../state/wechatWorkspaceEntry'
import { clearAccount, clearLegacyRememberedLogin, safeLoginRedirect, setAccount } from '../state/account'
import '../login.css'

const route = useRoute()
const router = useRouter()
const stage = ref('gate')
const gateCode = ref('')
const accountBound = ref(false)
const login = ref('')
const password = ref('')
const showPassword = ref(false)
const busy = ref(true)
const restoring = ref(true)
const logoFailed = ref(false)
const logoUrl = '/logo-icon.png'
const error = ref('')
const mobileMode = computed(() => route.query.mobile === '1')
const passwordChanged = computed(() => route.query.message === 'password-changed')
clearLegacyRememberedLogin()
let disposed = false, pending = null
const current = () => !disposed && route.path === '/login'
const credentialErrors = new Set(['ADMIN_DOMAIN_FORBIDDEN', 'AUTH_ACCESS_DENIED', 'AUTH_LOGIN_FAILED', 'AUTH_INVALID'])

async function read(run) {
  pending?.cancel()
  const request = authEntryRequest(run)
  pending = request
  try { return await request.promise }
  finally { if (pending === request) pending = null }
}
async function report(err, { restore = false } = {}) {
  if (!current() || err.cancelled) return
  if (!restore && await redirectFailedDomainLogin(err, { isCurrent: current })) return
  if (!current()) return
  if (err.payload?.code === 'ACCESS_DENIED' && stage.value === 'gate') { error.value = err.message || '入口口令错误'; return }
  if (credentialErrors.has(err.payload?.code)) {
    error.value = ''; password.value = ''
    showWorkspaceEntryNotice('账户密码错误', '登录失败')
  } else if (['GATE_REQUIRED', 'AUTH_ACCESS_REQUIRED'].includes(err.payload?.code)) {
    stage.value = 'gate'; gateCode.value = ''; password.value = ''; showPassword.value = false
    error.value = '入口验证已失效，请重新验证'
  } else error.value = err.timeout ? '请求超时，请检查网络后重试' : err instanceof TypeError ? '网络连接异常，请检查网络后重试' : err.status >= 500 ? '服务暂时不可用，请稍后重试' : err.message || '网络连接异常，请检查网络后重试'
}

async function enterWorkspace(account) {
  if (!current()) return
  setAccount(account)
  password.value = ''; gateCode.value = ''
  restoring.value = true
  await router.replace(safeLoginRedirect(route.query.redirect))
}
onMounted(async () => {
  try {
    if (route.query.new === '1' || passwordChanged.value) { clearAccount(); return }
    const data = await read(signal => api.get('/api/auth/me', { signal }))
    if (current()) await enterWorkspace(authenticatedAccount(data))
  } catch (err) {
    if (!current()) return
    clearAccount()
    if (err.status !== 401) await report(err, { restore: true })
  } finally { if (current()) { busy.value = false; restoring.value = false } }
})
onBeforeUnmount(() => { disposed = true; pending?.cancel(); password.value = ''; gateCode.value = '' })

async function continueLogin() {
  if (busy.value) return
  error.value = ''
  if (stage.value === 'gate' && !gateCode.value.trim()) { error.value = '请输入验证内容'; return }
  if (stage.value === 'account' && !password.value) { error.value = '请输入密码'; return }
  busy.value = true
  try {
    if (stage.value === 'gate') {
      const data = await read(signal => api.post('/api/auth/access', { accessCode: gateCode.value.trim() }, { signal }))
      if (!current()) return
      login.value = accessUsername(data)
      accountBound.value = data.accountBound === true
      gateCode.value = ''
      password.value = ''
      stage.value = 'account'
    } else {
      const data = await read(signal => api.post('/api/auth/login', { username: login.value.trim(), password: password.value, remember: false }, { signal }))
      if (current()) await enterWorkspace(authenticatedAccount(data))
    }
  } catch (err) {
    await report(err)
  }
  finally { if (current()) { busy.value = false; restoring.value = false } }
}
async function resetGate() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    await read(signal => api.post('/api/auth/access/reset', {}, { signal }))
    if (!current()) return
    stage.value = 'gate'; gateCode.value = ''; login.value = ''; password.value = ''; showPassword.value = false
  } catch (err) { await report(err) }
  finally { if (current()) busy.value = false }
}
</script>

<template>
  <main class="auth-page" :class="{ 'mobile-login': mobileMode }" :aria-busy="busy">
    <header v-if="mobileMode" class="mobile-login-brand"><span>大富豪</span><small>业务员移动版</small></header>
    <div class="login-scene" aria-hidden="true"><span class="beam beam-a"></span><span class="beam beam-b"></span><span class="orb orb-a"></span><span class="orb orb-b"></span></div>
    <div v-if="passwordChanged" class="auth-status login-session-message" role="status">密码修改成功，当前账号的所有设备已退出，请重新登录。</div>
    <section class="auth-card" :class="restoring ? 'transition-card' : stage === 'gate' ? 'access-card' : 'credentials-card'">
      <div v-if="restoring" class="login-transition" role="status">
        <div class="logo-shell"><img v-if="!logoFailed" :src="logoUrl" alt="Logo" @error="logoFailed=true" /><span v-else class="brand-mark" aria-label="大富豪">6</span></div>
        <span class="transition-spinner" aria-hidden="true"></span><strong>正在进入工作台</strong><small>正在确认账号与权限，请稍候</small>
      </div>
      <form v-else @submit.prevent="continueLogin">
        <div class="logo-shell"><img v-if="!logoFailed" :src="logoUrl" alt="Logo" @error="logoFailed=true" /><span v-else class="brand-mark" aria-label="大富豪">6</span></div>
        <div v-if="mobileMode" class="mobile-login-intro"><small>{{ stage === 'gate' ? '欢迎回来' : '入口已验证' }}</small><h1>{{ stage === 'gate' ? '开始你的工作' : '登录业务账号' }}</h1><div>{{ stage === 'gate' ? '验证入口后，登录你的业务账号。' : '输入密码，继续处理你的业务。' }}</div></div>
        <template v-if="stage === 'gate'">
          <label v-if="mobileMode" class="mobile-login-label" for="access-code">入口验证</label>
          <input id="access-code" v-model="gateCode" type="password" :aria-label="mobileMode ? '入口验证内容' : 'access'" autocomplete="one-time-code" autofocus :placeholder="mobileMode ? '请输入入口验证内容' : '请输入内容'" :disabled="busy" />
        </template>
        <template v-else>
          <label v-if="mobileMode" class="mobile-login-label" for="login-account">业务账号</label>
          <input id="login-account" v-model="login" aria-label="账号" :readonly="accountBound" autocomplete="username" :disabled="busy" />
          <label v-if="mobileMode" class="mobile-login-label password-label" for="login-password">登录密码</label>
          <div class="password-shell"><input id="login-password" v-model="password" :type="showPassword ? 'text' : 'password'" aria-label="密码" autocomplete="current-password" placeholder="请输入密码" :disabled="busy" /><button type="button" aria-label="显示或隐藏密码" :aria-pressed="showPassword" :disabled="busy" @click="showPassword = !showPassword">◉</button></div>
        </template>
        <p v-if="error" role="alert">{{ error }}</p>
        <button type="submit" :disabled="busy">{{ stage === 'gate' ? (busy ? '验证中...' : '下一步') : (busy ? '登录中...' : '登录') }}</button>
        <button v-if="stage === 'account'" type="button" class="text-btn" :disabled="busy" @click="resetGate">重新验证</button>
      </form>
    </section>
    <footer v-if="mobileMode" class="mobile-login-footer"><span>原文录入 · 完整玩法 · 单据查询</span><small>大富豪 · 移动业务工作台</small></footer>
  </main>
</template>
