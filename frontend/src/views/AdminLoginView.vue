<script setup>
import { computed, ref } from 'vue'
import { ADMIN_PATH, LEDGER_PATH } from '../domain/adminPaths'
import { useRouter, useRoute } from 'vue-router'
import { api } from '../api'
import { redirectFailedDomainLogin } from '../domain/domainRouting'
const props = defineProps({ mode: { type: String, default: 'admin' } })
const router = useRouter(), route = useRoute()
const accessCode = ref(''), login = ref(''), password = ref(''), busy = ref(false), tab = ref('code')
const error = ref(route.query.expired === '1' ? (props.mode === 'ledger' ? '查账授权已失效，请重新登录' : '管理员会话已失效，请重新登录') : '')
const passwordChanged = computed(() => route.query.passwordChanged === '1')
async function submit() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    if (props.mode === 'ledger' && tab.value === 'code') {
      await api.post('/api/accounting-access/public/login', { accessCode: accessCode.value })
      router.push(`${LEDGER_PATH}/view`)
    } else {
      await api.post('/api/admin/auth/login', { login: login.value, password: password.value })
      password.value = ''
      router.push(props.mode === 'ledger' ? LEDGER_PATH : ADMIN_PATH)
    }
  } catch (e) { error.value = e.message; await redirectFailedDomainLogin(e) }
  finally { busy.value = false }
}
</script>

<template>
  <main class="standalone-page admin-login-page"><section class="admin-login-card panel">
    <div class="admin-lock">⌁</div><small>{{ mode === 'ledger' ? '财务查账入口' : '平台管理入口' }}</small>
    <h1>{{ mode === 'ledger' && tab === 'code' ? '授权码登录' : '管理员登录' }}</h1>
    <p v-if="passwordChanged" class="password-changed-notice" role="status">密码修改成功，请使用新密码登录。</p>
    <div v-if="mode === 'ledger'" class="tab-row compact"><button :class="{ active: tab === 'code' }" @click="tab = 'code'">授权码</button><button :class="{ active: tab === 'admin' }" @click="tab = 'admin'">管理员</button></div>
    <form @submit.prevent="submit">
      <label v-if="mode === 'ledger' && tab === 'code'" class="field-label">授权码<input v-model="accessCode" maxlength="19" @input="accessCode = accessCode.toUpperCase().replace(/[^A-Z0-9-]/g, '').slice(0, 19)" placeholder="输入授权码"></label>
      <template v-else><label class="field-label">账号<input v-model="login" autocomplete="username"></label><label class="field-label">密码<input v-model="password" type="password" autocomplete="current-password"></label></template>
      <p v-if="error" class="form-error" role="alert">{{ error }}</p>
      <button class="button button-primary" :disabled="busy">{{ busy ? '验证中…' : '进入系统' }}</button>
    </form>
    <RouterLink to="/login" class="text-button">返回业务登录</RouterLink>
  </section></main>
</template>
<style scoped>
.password-changed-notice{font-size:12px;line-height:1.6;color:#18724e;background:#e9f8f1;border-radius:8px;padding:10px 12px}
</style>
