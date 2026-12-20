<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { api } from '../api'
import { boundedAdminMemberRequest } from '../domain/adminMembers'
const props = defineProps({ account: { type: String, required: true } })
const emit = defineEmits(['close', 'revoked', 'login', 'expired'])
const modal = ref(null), currentInput = ref(null)
const current = ref(''), password = ref(''), confirmation = ref('')
const busy = ref(false), error = ref(''), changed = ref(false), uncertain = ref(false)
let request, disposed = false
function clear() { current.value = ''; password.value = ''; confirmation.value = '' }
function close() { if (!busy.value && !changed.value) { clear(); emit('close') } }
async function submit() {
  if (busy.value || changed.value) return
  error.value = ''; uncertain.value = false
  if (!current.value) { error.value = '请输入当前密码'; return }
  if (password.value.length < 6 || new TextEncoder().encode(password.value).length > 72 || password.value.includes('\0')) { error.value = '新密码必须不少于 6 位，且不能超过 72 字节'; return }
  if (password.value === current.value) { error.value = '新密码不能与当前密码相同'; return }
  if (password.value !== confirmation.value) { error.value = '两次输入的新密码不一致'; return }
  const body = { currentPassword: current.value, newPassword: password.value }
  busy.value = true
  request = boundedAdminMemberRequest(signal => api.put('/api/admin/auth/password', body, { signal }))
  try {
    const result = await request.promise
    if (disposed) return
    if (result?.changed !== true || result?.reauthenticationRequired !== true) throw new Error('无法确认修改结果')
    clear(); changed.value = true; emit('revoked')
    await nextTick(); modal.value?.querySelector('button')?.focus()
  } catch (e) {
    if (disposed || e.name === 'AbortError') return
    if (e.status === 401) { clear(); emit('expired'); return }
    uncertain.value = !e.status || e.status >= 500
    error.value = uncertain.value ? '暂时无法确认修改结果，请重新登录核对；若已修改成功，请使用新密码。' : e.message || '密码修改失败，请稍后重试'
  } finally { body.currentPassword = ''; body.newPassword = ''; if (!disposed) busy.value = false }
}
onMounted(() => { modal.value.showModal(); currentInput.value?.focus() })
onBeforeUnmount(() => { disposed = true; request?.cancel(); clear(); modal.value?.close() })
</script>

<template>
  <Teleport to="body">
    <dialog ref="modal" class="admin-password-modal" aria-labelledby="admin-password-title" :aria-busy="busy" @cancel.prevent="close" @click="e => { if (e.target === modal) { const r = modal.getBoundingClientRect(); if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) close() } }">
      <template v-if="changed">
        <header><div><small>ACCOUNT SECURITY</small><h3 id="admin-password-title">密码修改成功</h3></div></header>
        <p role="status">密码修改成功，所有设备上的管理员会话已退出，请重新登录。</p>
        <footer><button class="primary" @click="emit('login', true)">重新登录</button></footer>
      </template>
      <form v-else @submit.prevent="submit">
        <header><div><small>ACCOUNT SECURITY</small><h3 id="admin-password-title">修改登录密码</h3></div><button type="button" aria-label="关闭修改密码" :disabled="busy" @click="close">×</button></header>
        <p>正在修改 <b>{{ props.account }}</b> 的后台登录密码。修改成功后，所有设备上的管理员会话都会退出。</p>
        <p v-if="error" class="password-error" role="alert">{{ error }}</p>
        <label><span>当前密码</span><input ref="currentInput" v-model="current" type="password" maxlength="72" autocomplete="current-password" placeholder="请输入当前登录密码" :disabled="busy" required></label>
        <label><span>新密码</span><input v-model="password" type="password" maxlength="72" autocomplete="new-password" placeholder="请输入 6～72 位新密码" :disabled="busy" required></label>
        <label><span>确认新密码</span><input v-model="confirmation" type="password" maxlength="72" autocomplete="new-password" placeholder="请再次输入新密码" :disabled="busy" required></label>
        <div class="password-tip"><b>安全提醒</b><span>请不要与其他网站共用密码，建议同时包含字母、数字和符号。</span></div>
        <footer><button v-if="uncertain" type="button" @click="emit('login', false)">前往登录核对</button><button type="button" :disabled="busy" @click="close">取消</button><button type="submit" class="primary" :disabled="busy">{{ busy ? '正在修改…' : '确认修改' }}</button></footer>
      </form>
    </dialog>
  </Teleport>
</template>

<style scoped>
.admin-password-modal{color:#243147;background:#fff;border:0;border-radius:16px;width:min(430px,calc(100vw - 40px));max-width:none;max-height:calc(100dvh - 40px);overflow-y:auto;overscroll-behavior:contain;padding:24px;box-shadow:0 30px 90px #07152666;margin:auto}.admin-password-modal::backdrop{background:#07132299;backdrop-filter:blur(3px)}header{display:flex;align-items:center;justify-content:space-between}header small{color:#2581d5;letter-spacing:2px;font-size:9px}h3{color:#17263a;margin:5px 0 0;font-size:21px}header button{color:#687b90;background:#fff;border:1px solid #dce3eb;border-radius:9px;width:34px;height:34px;font-size:21px}p{color:#718197;margin:18px 0;font-size:12px;line-height:1.7;overflow-wrap:anywhere}label{display:block;margin-top:14px}label span{color:#53677f;margin-bottom:7px;font-size:11px;font-weight:700;display:block}input{color:#243147;background:#fff;border:1px solid #d7e0ea;border-radius:9px;outline:0;width:100%;height:43px;padding:0 12px;box-sizing:border-box}input:focus{border-color:#2685dc;box-shadow:0 0 0 3px #2685dc18}.password-error{color:#ae3541;background:#fff1f2;border:1px solid #f2c8cc;border-radius:8px;margin:0 0 8px;padding:10px 12px}.password-tip{color:#6e8196;background:#f2f7fb;border-radius:9px;display:grid;gap:4px;margin-top:16px;padding:12px 14px;font-size:10px}.password-tip b{color:#2f638f;font-size:11px}footer{display:flex;justify-content:flex-end;gap:9px;margin-top:22px;flex-wrap:wrap}footer button{color:#52677e;background:#fff;border:1px solid #d5dee8;border-radius:8px;min-height:38px;padding:0 16px;font-weight:700}footer button.primary{color:#fff;background:#1679db;border-color:#1679db}button{cursor:pointer}button:disabled{opacity:.55;cursor:default}@media(max-width:760px){.admin-password-modal{width:100%;margin:auto 0 0;border-radius:16px 16px 0 0;max-height:92dvh}footer button{flex:1}}
</style>
