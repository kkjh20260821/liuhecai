<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'

const route = useRoute()
const router = useRouter()
const loading = ref(true)
const approving = ref(false)
const error = ref('')
const pairing = ref(null)
const activeToken = ref('')
const pairingId = computed(() => String(route.query.pairingId || '').trim())
const storageKey = computed(() => `dfh-pairing-token:${pairingId.value}`)
const stateLabel = computed(() => ({ PENDING: '等待确认', APPROVED: '已确认', CONSUMED: '已完成', EXPIRED: '已过期' }[pairing.value?.state] || '不可用'))
const invalid = computed(() => !pairingId.value || !activeToken.value)

function readToken() {
  const hash = String(route.hash || '').replace(/^#/, '').trim()
  activeToken.value = hash || String(route.query.token || '').trim() || sessionStorage.getItem(storageKey.value) || ''
  if (activeToken.value) sessionStorage.setItem(storageKey.value, activeToken.value)
  if (hash) router.replace({ path: route.path, query: route.query, hash: '' })
}
function clearToken() { sessionStorage.removeItem(storageKey.value) }
async function load() {
  loading.value = true; error.value = ''; pairing.value = null; readToken()
  if (invalid.value) { loading.value = false; return }
  try {
    pairing.value = await api.post(`/api/wechat-pairing/sessions/${encodeURIComponent(pairingId.value)}/details`, { token: activeToken.value })
  } catch (err) {
    error.value = err.message
    if (err.payload?.code === 'PAIRING_EXPIRED') { pairing.value = { state: 'EXPIRED' }; clearToken() }
    if (err.payload?.code === 'PAIRING_CONSUMED') { pairing.value = { state: 'CONSUMED' }; clearToken() }
    if (err.payload?.code === 'PAIRING_INVALID' || err.payload?.code === 'PAIRING_NOT_FOUND') clearToken()
  } finally { loading.value = false }
}
async function approve() {
  if (approving.value || !pairing.value || pairing.value.state !== 'PENDING') return
  approving.value = true; error.value = ''
  try {
    pairing.value = await api.post(`/api/wechat-pairing/sessions/${encodeURIComponent(pairingId.value)}/approve`, { token: activeToken.value })
    clearToken()
  } catch (err) {
    error.value = err.message
    if (err.payload?.code === 'PAIRING_EXPIRED' || err.payload?.code === 'PAIRING_CONSUMED') await load()
  } finally { approving.value = false }
}
onMounted(load)
</script>

<template>
  <main class="bind-page">
    <section class="bind-card" aria-live="polite">
      <div class="bind-logo">微</div>
      <small>DAFUHAO DEVICE AUTHORIZATION</small>
      <h1>确认 Windows 登录</h1>
      <template v-if="loading">
        <div class="bind-state"><i class="bind-spinner" aria-hidden="true"></i><p>正在验证二维码...</p></div>
      </template>
      <template v-else-if="pairing && pairing.state === 'PENDING' && !error">
        <div class="device-card">
          <span aria-hidden="true">Win</span>
          <div><b>{{ pairing.deviceName || pairing.device?.label || 'Windows 电脑' }}</b><small>大富豪客户端 {{ pairing.clientVersion || pairing.device?.platform || 'Windows' }}</small></div>
        </div>
        <p class="bind-explanation">确认后，这台电脑将以你当前的大富豪业务账号登录。请只批准你本人正在操作的电脑。</p>
        <button class="approve-button" type="button" :disabled="approving" @click="approve">{{ approving ? '确认中...' : '确认登录这台电脑' }}</button>
        <p v-if="error" class="bind-error" role="alert">{{ error }}</p>
      </template>
      <template v-else-if="pairing && (pairing.state === 'APPROVED' || pairing.state === 'CONSUMED') && !error">
        <div class="bind-result success"><i aria-hidden="true">✓</i><h2>已确认登录</h2><p>Windows 客户端正在完成登录，你可以关闭此页面。</p></div>
      </template>
      <template v-else>
        <div class="bind-result expired"><i aria-hidden="true">!</i><h2>二维码已失效</h2><p>{{ error || (pairing?.state === 'EXPIRED' ? '二维码已超过五分钟有效期。' : '二维码内容不完整，请重新扫描。') }}</p></div>
      </template>
      <footer>此操作不会读取微信密码、历史聊天记录或通讯录。</footer>
    </section>
  </main>
</template>

<style scoped>
.bind-page{box-sizing:border-box;background:radial-gradient(circle at top,#effaff,#dceeff 65%,#d4e8fb);place-items:center;min-height:100dvh;padding:20px;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,PingFang SC,sans-serif;display:grid}.bind-card{box-sizing:border-box;text-align:center;background:#fffffff2;border:1px solid #ffffffc7;border-radius:25px;width:min(430px,100%);padding:32px 27px;box-shadow:0 28px 85px #17476e2b}.bind-logo{color:#fff;background:linear-gradient(145deg,#18a477,#087b5c);border-radius:18px;place-items:center;width:62px;height:62px;margin:0 auto 14px;font-size:22px;font-weight:900;display:grid;box-shadow:0 12px 28px #12826336}.bind-card>small{color:#1687ff;letter-spacing:1px;font-size:9px;font-weight:850}.bind-card h1{color:#18344f;margin:7px 0 24px;font-size:25px}.device-card{text-align:left;background:#f8fbfe;border:1px solid #dce9f5;border-radius:15px;align-items:center;gap:13px;padding:15px;display:flex}.device-card>span{color:#fff;background:#1687ff;border-radius:12px;flex:none;place-items:center;width:48px;height:48px;font-size:11px;font-weight:900;display:grid}.device-card>div{gap:5px;display:grid}.device-card b{color:#29445e;font-size:15px}.device-card small{color:#8291a0;font-size:11px}.bind-explanation{color:#65798b;text-align:left;margin:18px 3px;font-size:13px;line-height:1.7}.approve-button{color:#fff;background:linear-gradient(135deg,#0871dc,#1b9cff);border:0;border-radius:14px;width:100%;height:50px;font-size:15px;font-weight:750;box-shadow:0 13px 30px #1687ff43}.approve-button:disabled{opacity:.65}.bind-error{color:#c84747;margin:12px 0 0;font-size:12px}.bind-state,.bind-result{align-content:center;justify-items:center;min-height:230px;display:grid}.bind-spinner{border:4px solid #dceeff;border-top-color:#1687ff;border-radius:50%;width:38px;height:38px;animation:.8s linear infinite spin}.bind-state p,.bind-result p{color:#7a8997;font-size:13px;line-height:1.6}.bind-result i{color:#fff;border-radius:50%;place-items:center;width:64px;height:64px;font-size:30px;font-style:normal;display:grid}.bind-result.success i{background:#19a878}.bind-result.expired i{color:#a66a0b;background:#ffedbd}.bind-result h2{color:#29445e;margin:16px 0 2px;font-size:21px}.bind-card footer{color:#9aa6b1;border-top:1px solid #e7edf2;margin-top:22px;padding-top:15px;font-size:10px;line-height:1.55}@keyframes spin{to{transform:rotate(360deg)}}
</style>
