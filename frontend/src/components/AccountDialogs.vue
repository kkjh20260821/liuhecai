<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { clearAccount, identity } from '../state/account'

const route = useRoute(), router = useRouter()
const mode = ref(''), busy = ref(false), error = ref(''), forget = ref(false), showCurrent = ref(false)
const currentInput = ref(null), cancelButton = ref(null)
const fields = reactive({ currentPassword: '', newPassword: '', confirmPassword: '' })
const errors = reactive({})
const accountName = computed(() => identity.account?.login || identity.account?.username || '当前账号')
let trigger = null

function resetPasswords() {
  Object.assign(fields, { currentPassword: '', newPassword: '', confirmPassword: '' })
  Object.keys(errors).forEach(key => delete errors[key])
  showCurrent.value = false
}
async function open(next) {
  if (busy.value) return
  trigger = document.activeElement
  resetPasswords(); error.value = ''; forget.value = false; mode.value = next
  await nextTick()
  ;(next === 'password' ? currentInput.value : cancelButton.value)?.focus()
}
function close() {
  if (busy.value) return
  mode.value = ''; error.value = ''; resetPasswords()
  trigger?.focus?.()
}
function clearError(field) { delete errors[field]; error.value = '' }
function validate() {
  Object.keys(errors).forEach(key => delete errors[key])
  if (!fields.currentPassword) errors.currentPassword = '请输入旧密码'
  if (!fields.newPassword) errors.newPassword = '请输入新密码'
  else if (fields.newPassword.length < 6 || fields.newPassword.length > 72) errors.newPassword = '新密码长度必须为 6–72 位字符'
  else if (new TextEncoder().encode(fields.newPassword).length > 72) errors.newPassword = '新密码长度超出限制，请减少字符'
  else if (fields.newPassword === fields.currentPassword) errors.newPassword = '新密码不能与旧密码相同'
  if (!fields.confirmPassword) errors.confirmPassword = '请再次输入新密码'
  else if (fields.confirmPassword !== fields.newPassword) errors.confirmPassword = '两次输入的新密码不一致'
  return Object.keys(errors).length === 0
}
async function submitPassword() {
  if (busy.value || !validate()) return
  busy.value = true; error.value = ''
  try {
    await api.put('/api/auth/password', { currentPassword: fields.currentPassword, newPassword: fields.newPassword })
    resetPasswords(); clearAccount(); mode.value = ''
    await router.replace({ path: '/login', query: { ...(route.query.mobile === '1' ? { mobile: '1' } : {}), message: 'password-changed' } })
  } catch (e) { error.value = e.message }
  finally { busy.value = false }
}
async function submitLogout() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try {
    await api.post(`/api/auth/logout${forget.value ? '?forget=true' : ''}`, {})
    clearAccount(forget.value); mode.value = ''
    await router.replace({ path: '/login', query: route.query.mobile === '1' ? { mobile: '1' } : {} })
  } catch (e) { error.value = e.message }
  finally { busy.value = false }
}
function handleKeys(event) {
  if (event.key === 'Escape') { event.preventDefault(); close(); return }
  if (event.key !== 'Tab') return
  const controls = [...event.currentTarget.querySelectorAll('button:not([disabled]),input:not([disabled]),[tabindex="0"]')]
  const first = controls[0], last = controls.at(-1)
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus() }
}
onBeforeUnmount(resetPasswords)
defineExpose({ openPassword: () => open('password'), openLogout: () => open('logout') })
</script>

<template>
  <div v-if="mode" class="modal-backdrop" @click.self="close" @keydown="handleKeys">
    <section class="dialog account-dialog" role="dialog" aria-modal="true" :aria-labelledby="mode === 'password' ? 'password-dialog-title' : 'logout-dialog-title'">
      <template v-if="mode === 'password'">
        <header><div><small>账户安全</small><h2 id="password-dialog-title">修改密码</h2></div><button class="icon-button" aria-label="关闭修改密码" :disabled="busy" @click="close">×</button></header>
        <p class="account-dialog-account">当前账号 <b>{{ accountName }}</b></p>
        <form @submit.prevent="submitPassword" novalidate>
          <label class="field-label">旧密码 <span class="password-field"><input ref="currentInput" v-model="fields.currentPassword" :type="showCurrent ? 'text' : 'password'" maxlength="128" autocomplete="current-password" placeholder="请输入当前密码" :aria-invalid="Boolean(errors.currentPassword)" :disabled="busy" @input="clearError('currentPassword')" /><button type="button" class="icon-button" :aria-label="showCurrent ? '隐藏旧密码' : '显示旧密码'" :disabled="busy" @click="showCurrent=!showCurrent">{{ showCurrent?'◉':'◎' }}</button></span><small v-if="errors.currentPassword" class="form-error">{{ errors.currentPassword }}</small></label>
          <label class="field-label">新密码 <input v-model="fields.newPassword" type="password" maxlength="72" autocomplete="new-password" placeholder="请输入新密码" :aria-invalid="Boolean(errors.newPassword)" :disabled="busy" @input="clearError('newPassword')" /><small v-if="errors.newPassword" class="form-error">{{ errors.newPassword }}</small></label>
          <label class="field-label">确认新密码 <input v-model="fields.confirmPassword" type="password" maxlength="72" autocomplete="new-password" placeholder="再次输入新密码" :aria-invalid="Boolean(errors.confirmPassword)" :disabled="busy" @input="clearError('confirmPassword')" /><small v-if="errors.confirmPassword" class="form-error">{{ errors.confirmPassword }}</small></label>
          <p class="muted password-session-note">密码修改成功后，当前账号的所有设备将退出登录。</p>
          <p v-if="error" class="form-error" role="alert">{{ error }}</p>
          <footer><button type="button" class="button button-light" :disabled="busy" @click="close">取消</button><button type="submit" class="button button-primary" :disabled="busy">{{ busy ? '保存中…' : '保存新密码' }}</button></footer>
        </form>
      </template>
      <template v-else>
        <header><h2 id="logout-dialog-title">确认退出</h2><button class="icon-button" aria-label="关闭退出确认" :disabled="busy" @click="close">×</button></header>
        <p>确定要退出当前登录吗？</p>
        <label class="logout-forget"><input v-model="forget" type="checkbox" :disabled="busy" />同时忘记此账号，下次需要输入密码</label>
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <footer><button ref="cancelButton" class="button button-light" :disabled="busy" @click="close">取消</button><button class="button button-danger" :disabled="busy" @click="submitLogout">{{ busy ? '退出中…' : '退出' }}</button></footer>
      </template>
    </section>
  </div>
</template>
