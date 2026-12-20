<script setup>
import { computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { wechatBridge as bridge, wechatFlow as flow, wechatSync as view } from '../state/wechatSync'

const route = useRoute()
const router = useRouter()
const state = computed(() => view.value.service)
const car = computed(() => state.value.channel === 'car')
const channelLabel = computed(() => ({ car: '车载协议', ipad: 'GWPad Cloud · iPad 通道' })[state.value.channel])
const startLabel = computed(() => car.value ? '启动车载扫码' : '获取微信二维码')
const qrAlt = computed(() => car.value ? '微信车载登录二维码' : '微信登录二维码')
const qr = computed(() => view.value.qr)
const busy = computed(() => ['starting', 'stopping'].includes(view.value.phase))
const error = computed(() => view.value.error)
const messages = computed(() => view.value.messages)
const active = computed(() => ['starting', 'waiting', 'connecting', 'syncing', 'ready', 'paused', 'retrying', 'stopping'].includes(view.value.phase))
const phaseLabel = computed(() => ({ ready:'已连接，请启用监听群', paused:'已暂停', retrying:'等待重连', idle: '未连接', starting: '正在启动', waiting: '等待手机确认', connecting: '正在建立消息连接', syncing: '正在同步消息', stopping: '正在停止', error: '连接失败' }[view.value.phase]))

const qrSource = computed(() => {
  const value = qr.value?.qrBase64 || ''
  if (/^data:image\/(png|jpeg|webp);base64,[a-z0-9+/=\s]+$/i.test(value)) return value
  return /^[a-z0-9+/=\s]+$/i.test(value) ? `data:image/png;base64,${value}` : ''
})

const start = () => flow.start()
const stop = () => flow.stop()
onMounted(() => { if (state.value.state === 'unknown') void flow.refresh() })
let startingFromRoute=false
watch(() => [state.value.channel, route.fullPath], async ([channel]) => {
  if (startingFromRoute || !['car','ipad'].includes(channel) || route.path !== '/wechat-qr' || route.query.start !== '1') return
  const { start: _start, ...query } = route.query
  startingFromRoute=true
  try {
    await router.replace({ path: route.path, query, hash: route.hash })
    if (route.path==='/wechat-qr' && !active.value) await flow.start()
  } finally { startingFromRoute=false }
}, { immediate: true })
</script>

<template>
  <section class="wechat-qr-page">
    <header class="wechat-qr-header"><div><h1>扫码连接微信</h1><p v-if="channelLabel">{{ channelLabel }}</p></div><RouterLink to="/wechat-inbox">微信收件箱</RouterLink><span v-if="channelLabel" class="wechat-qr-state" :data-state="view.phase">{{ phaseLabel }}</span></header>
    <div v-if="!bridge" class="wechat-qr-card warning" role="status"><b>请在 Windows 客户端中打开此页面</b></div>
    <div v-else-if="!channelLabel" class="wechat-qr-card warning" role="status"><b>{{ error || (state.state === 'unknown' ? '正在检查扫码通道…' : '当前未启用扫码通道，请使用微信收件箱') }}</b></div>
    <div v-else class="wechat-qr-grid">
      <article class="wechat-qr-card qr-card"><div v-if="qrSource && view.phase === 'waiting'" class="qr-image-wrap"><img :src="qrSource" :alt="qrAlt" /></div><div v-else class="qr-placeholder"><b>{{ ['syncing','ready'].includes(view.phase) ? '微信已连接' : '请获取微信二维码' }}</b></div><p v-if="qr?.expiredTime && view.phase === 'waiting'" class="qr-expiry">有效期：{{ qr.expiredTime }}</p><p v-if="qr?.message && view.phase === 'waiting'" class="qr-message">{{ qr.message }}</p></article>
      <article class="wechat-qr-card instructions">
        <h2>连接步骤</h2>
        <ol><li>{{ car ? '确认本机存在有效的微信协议授权缓存。' : '确认客户端已配置 GWPad 节点 Access Token。' }}</li><li>获取二维码后，用手机微信扫码并确认。</li></ol>
        <p class="hint">同步期间可返回收件箱查看匹配结果。停止同步、退出客户端或切换账号会断开连接。</p>
        <div class="actions">
          <button class="primary" :disabled="active" @click="start">{{ busy ? '正在处理…' : startLabel }}</button>
          <button class="secondary" :disabled="view.phase === 'idle' || view.phase === 'stopping'" @click="stop">停止同步</button>
        </div>
        <p class="sync-count">最近同步消息：{{ messages.length }} 条（最多保留 50 条）<span v-if="view.deliveryPending"> · 待补推 {{ view.deliveryPending }} 条</span></p>
        <p v-if="view.phase === 'syncing'">收件箱已确认 {{ view.delivered }} 条群消息<span v-if="!view.delivered">，等待有效群消息</span></p>
        <p v-if="messages.length" class="sync-preview">{{ messages[messages.length - 1].content || '收到一条非文本消息' }}</p>
        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <p v-if="state.lastError && state.lastError !== error" class="error" role="alert">{{ state.lastError }}</p>
      </article>
    </div>
  </section>
</template>

<style scoped>
.wechat-qr-page{max-width:1100px;margin:0 auto;padding:34px 28px;color:#18334f}.wechat-qr-header{display:flex;justify-content:space-between;align-items:flex-start;gap:24px}.eyebrow{color:#347fc8;font-size:12px;font-weight:700;letter-spacing:.08em}.wechat-qr-header h1{margin:8px 0;font-size:30px}.wechat-qr-header p{margin:0;color:#718299}.wechat-qr-state{padding:8px 12px;border-radius:999px;background:#edf4fb;color:#55708c;font-size:12px;white-space:nowrap}.wechat-qr-state[data-state=running]{background:#e6f7ee;color:#15834b}.wechat-qr-state[data-state=error]{background:#fff0f0;color:#c43a4a}.wechat-qr-grid{display:grid;grid-template-columns:minmax(300px,470px) minmax(300px,1fr);gap:20px;margin-top:26px}.wechat-qr-card{background:#fff;border:1px solid #dfe8f1;border-radius:16px;box-shadow:0 12px 30px #2844630d}.qr-card{min-height:480px;display:grid;place-items:center;padding:28px;text-align:center}.qr-image-wrap{padding:16px;background:#fff;border:1px solid #edf1f5}.qr-image-wrap img{display:block;width:min(330px,65vw);height:min(330px,65vw);object-fit:contain}.qr-placeholder{display:grid;gap:8px;color:#6b7f94}.qr-placeholder b{font-size:17px;color:#274968}.qr-expiry,.qr-message{font-size:12px;color:#6b7f94}.instructions{padding:30px}.instructions h2{margin:0 0 20px}.instructions ol{margin:0;padding-left:22px;line-height:2;color:#526d87}.hint{padding:14px;border-radius:10px;background:#f4f8fc;color:#6f8195;font-size:12px;line-height:1.7}.actions{display:flex;gap:10px;margin-top:25px}.actions button{border:0;border-radius:8px;padding:11px 16px;font:inherit;cursor:pointer}.actions button:disabled{cursor:not-allowed;opacity:.45}.primary{background:#2478c9;color:#fff}.secondary{background:#edf3f8;color:#305572}.error{color:#c13c4c;font-size:13px;line-height:1.6}.warning{padding:30px;display:grid;gap:8px;color:#6f8195}.warning b{color:#274968}@media(max-width:760px){.wechat-qr-page{padding:24px 14px}.wechat-qr-header{display:block}.wechat-qr-state{display:inline-block;margin-top:14px}.wechat-qr-grid{grid-template-columns:1fr}.qr-card{min-height:360px}}
</style>
