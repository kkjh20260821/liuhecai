<!-- 全自动工作台面板：本机监听（方案3）核心控制面板 -->
<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { api } from '../api'
import { identity } from '../state/account'
import { wechatBridge, wechatFlow, wechatSync } from '../state/wechatSync'
import WxAccountSelectDialog from './WxAccountSelectDialog.vue'

// ——— 状态 ———
const phase = computed(() => wechatSync.value.phase)
const channel = computed(() => wechatSync.value.service?.channel)
const wxid = computed(() => wechatSync.value.wxid)
const running = computed(() => !['idle', 'error'].includes(phase.value))
const busy = ref(false)
const error = ref('')
const message = ref('')

// 账号选择弹框
const accountDialog = ref(false)
const availableAccounts = ref([])
const accountsLoading = ref(false)
const accountsError = ref('')

// 分组列表
const groups = ref([])
const today = ref({})
const groupsLoading = ref(false)

// 解密密钥 / 数据目录（decrypt 通道枚举账号时用，可选）
const decryptKey = ref('')
const decryptDataDir = ref('')

// Hook 注入日志（可折叠调试面板）
const hookLogs = ref([])
const showLogs = ref(false)
let hookLogUnsubscribe = null

// 状态文案：hook 通道与 decrypt 通道区分展示
const statusLabel = computed(() => {
  const c = channel.value
  const labels = {
    idle: '未连接',
    starting: c === 'hook' ? '正在启动注入组件...' : '正在启动监听组件...',
    acquiring_keys: '正在扫描微信内存密钥（约1–3分钟）',
    decrypting: '正在解密数据库',
    waiting: '等待手机确认',
    connecting: c === 'hook' ? '正在注入微信进程...' : '正在确认身份',
    ready: c === 'hook' ? '已注入，等待消息' : '已连接，等待开启监听',
    syncing: c === 'hook' ? '本机监听中' : '正在采集',
    paused: '已暂停',
    retrying: '等待重连',
    error: '连接失败',
  }
  return labels[phase.value] ?? phase.value
})

// ——— 账号列表（桌面端 IPC） ———
async function loadAccounts() {
  accountsLoading.value = true
  accountsError.value = ''
  availableAccounts.value = []
  try {
    // 通过 IPC 读取 bridge /accounts 列表
    if (typeof window.dafuhaoClient?.wechat?.listAccounts === 'function') {
      const result = await window.dafuhaoClient.wechat.listAccounts()
      availableAccounts.value = Array.isArray(result) ? result : []
    } else {
      accountsError.value = '当前客户端版本不支持账号枚举，将使用自动选择'
    }
  } catch (err) {
    accountsError.value = err.message || '获取账号失败'
  } finally {
    accountsLoading.value = false
  }
}

// ——— 启动流程 ———
async function startLocalMonitor(selectedAccount) {
  if (running.value) return
  error.value = ''
  message.value = ''
  // 全自动方案3：强制走 hook 注入通道（injector.exe + 127.0.0.1:5002 回调），
  // 对标 3.0.83 的本机监听机制。
  const payload = { mode: 'hook' }
  if (selectedAccount?.wxid) payload.wxid = selectedAccount.wxid
  else if (selectedAccount?.id) payload.wxid = selectedAccount.id
  // 保留 key / dataDir（decrypt 枚举账号时用，hook 本身不需要但透传无害）
  const key = decryptKey.value.trim().toLowerCase()
  const dataDir = decryptDataDir.value.trim()
  if (key) payload.key = key
  if (dataDir) payload.dataDir = dataDir

  // 订阅注入日志（IPC desktop:wechat:hook-log → preload onHookLog）
  if (typeof window.dafuhaoClient?.wechat?.onHookLog === 'function' && !hookLogUnsubscribe) {
    hookLogUnsubscribe = window.dafuhaoClient.wechat.onHookLog(msg => {
      hookLogs.value.unshift(String(msg))
      if (hookLogs.value.length > 100) hookLogs.value.length = 100
    })
  }

  try {
    await wechatFlow.start(payload)
  } catch (err) {
    error.value = err.message
  }
}

async function handleStart() {
  if (running.value) return
  error.value = ''
  hookLogs.value = []
  // 拉账号列表，多个弹选择框，单个直接启动
  await loadAccounts()
  if (availableAccounts.value.length > 1) {
    accountDialog.value = true
  } else {
    await startLocalMonitor(availableAccounts.value[0] || null)
  }
}

async function onAccountSelected(account) {
  accountDialog.value = false
  await startLocalMonitor(account)
}

// ——— 分组数据 ———
async function loadGroups() {
  if (!wxid.value) return
  groupsLoading.value = true
  try {
    const result = await api.get('/api/wechat/groups?wx_account=' + encodeURIComponent(wxid.value))
    groups.value = result.items || []
    today.value = result.today || {}
  } catch { /* silent */ } finally {
    groupsLoading.value = false
  }
}

async function toggleAutoSubmit(all, group, enable) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const target = all ? { all: true } : { salespersonId: group.salespersonId, group_id: group.group_id, generation: group.generation }
    const result = await api.put('/api/wechat/groups', { wx_account: wxid.value, ...target, autoSubmit: enable })
    groups.value = result.items || []
    today.value = result.today || {}
    const opened = (result.items || []).filter(g => g.autoSubmit).length
    message.value = all
       ? (enable ? (opened ? `已为 ${opened} 个群开启整群自动录单（未选择彩种的群默认澳门）` : '没有可开启自动录单的群，请先刷新群列表') : '已关闭全部自动录单')
      : (enable ? `${group.group_name} 已开启自动录单` : `${group.group_name} 已关闭自动录单`)
  } catch (err) {
    error.value = err.message
  } finally {
    busy.value = false
  }
}

// ——— 轮询：采集到新消息时刷新分组统计 ———
watch(() => wechatSync.value.delivered, (count, prev) => { if (count > prev) loadGroups() })
watch(wxid, (id) => { if (id) loadGroups() })
onMounted(() => { if (wxid.value) loadGroups() })

let statsTimer = null
onMounted(() => { statsTimer = setInterval(() => { if (wxid.value && !document.hidden) loadGroups() }, 8000) })
onBeforeUnmount(() => {
  clearInterval(statsTimer)
  hookLogUnsubscribe?.()
  hookLogUnsubscribe = null
})
</script>

<template>
  <div class="wxbot-panel">
    <!-- 状态条 -->
    <div class="wxbot-status-bar" :class="'wxbot-status--' + phase">
      <div class="wxbot-status-info">
        <span class="wxbot-status-dot"></span>
        <span class="wxbot-status-text">{{ statusLabel }}</span>
        <span v-if="wxid" class="wxbot-status-wxid">· {{ wxid }}</span>
      </div>
      <div class="wxbot-status-actions">
        <button v-if="!running" class="wxbot-btn wxbot-btn-primary" @click="handleStart">开始本机监听</button>
        <button v-if="running && phase !== 'paused'" class="wxbot-btn wxbot-btn-ghost" @click="wechatFlow.pause()">暂停</button>
        <button v-if="running && phase === 'paused'" class="wxbot-btn wxbot-btn-primary" @click="wechatFlow.resume()">恢复</button>
        <button v-if="running" class="wxbot-btn wxbot-btn-danger" @click="wechatFlow.stop()">停止</button>
      </div>
    </div>

    <!-- 密钥 / 数据目录（decrypt 通道） -->
    <div v-if="channel === 'decrypt' && !running" class="wxbot-decrypt-opts">
      <label>数据库密钥（可选）
        <input v-model="decryptKey" type="password" autocomplete="off" spellcheck="false"
          maxlength="64" placeholder="内存未命中时在此填入 64 位十六进制密钥" />
      </label>
      <label>微信数据目录（自动定位失败时填写）
        <input v-model="decryptDataDir" type="text" autocomplete="off" spellcheck="false"
          placeholder="如 C:\Users\你\Documents\xwechat_files" />
      </label>
    </div>

    <!-- 错误 / 消息 -->
    <p v-if="wechatSync.error" class="wxbot-error" role="alert">
      {{ wechatSync.error }}<small v-if="wechatSync.errorCode"> （{{ wechatSync.errorCode }}）</small>
    </p>
    <p v-else-if="error" class="wxbot-error" role="alert">{{ error }}</p>
    <p v-if="message" class="wxbot-msg" role="status">{{ message }}</p>

    <!-- 今日统计条 -->
    <div v-if="wxid" class="wxbot-stats-row">
      <span>今日收件 <b>{{ today.received || 0 }}</b></span>
      <span>自动录单 <b>{{ today.recorded || 0 }}</b></span>
      <span>失败 <b>{{ today.failed || 0 }}</b></span>
      <span>待核对 <b>{{ wechatSync.deliveryFailed || 0 }}</b></span>
    </div>

    <!-- 分组列表 -->
    <div v-if="wxid" class="wxbot-groups">
      <div class="wxbot-groups-header">
        <span>监听群列表（{{ groups.filter(g => g.autoSubmit).length }} / {{ groups.length }} 开启自动录单）</span>
        <div class="wxbot-groups-actions">
          <button class="wxbot-btn wxbot-btn-sm wxbot-btn-ghost" :disabled="busy" @click="toggleAutoSubmit(true, null, true)">一键开启</button>
          <button class="wxbot-btn wxbot-btn-sm wxbot-btn-ghost" :disabled="busy" @click="toggleAutoSubmit(true, null, false)">一键关闭</button>
          <button class="wxbot-btn wxbot-btn-sm wxbot-btn-ghost" :disabled="groupsLoading" @click="loadGroups">刷新</button>
        </div>
      </div>
      <div v-if="groupsLoading && !groups.length" class="wxbot-groups-empty">正在加载…</div>
      <div v-else-if="!groups.length" class="wxbot-groups-empty">暂无匹配的群，开始采集后自动发现</div>
      <div v-else class="wxbot-groups-list">
        <div v-for="g in groups" :key="g.salespersonId" class="wxbot-group-row">
          <span class="wxbot-group-match" :data-match="g.matchStatus">
            {{ g.matchStatus === 'matched' ? '✓' : g.matchStatus === 'ambiguous' ? '⚠' : '…' }}
          </span>
          <span class="wxbot-group-name" :title="g.group_id">{{ g.group_name }}</span>
          <span class="wxbot-group-stats">收 {{ g.received || 0 }} / 录 {{ g.recorded || 0 }}</span>
          <button
            role="switch" class="wxbot-toggle"
            :class="{ 'wxbot-toggle--on': g.autoSubmit }"
            :aria-checked="!!g.autoSubmit"
             :disabled="busy || !g.group_id"
             :title="!g.lotteryCode ? '未选择彩种时默认澳门' : ''"
            @click="toggleAutoSubmit(false, g, !g.autoSubmit)"
           >{{ g.autoSubmit ? '自动开启' : '自动关闭' }}</button>
        </div>
      </div>
    </div>

    <!-- 账号选择弹框 -->
    <WxAccountSelectDialog
      v-model="accountDialog"
      :accounts="availableAccounts"
      :loading="accountsLoading"
      :error="accountsError"
      @select="onAccountSelected"
      @close="accountDialog = false"
      @refresh="loadAccounts"
    />

    <!-- 注入日志（可折叠，调试用） -->
    <div v-if="hookLogs.length" class="wxbot-logs">
      <button class="wxbot-logs-toggle" @click="showLogs = !showLogs">
        {{ showLogs ? '▾' : '▸' }} 注入日志 ({{ hookLogs.length }})
      </button>
      <div v-if="showLogs" class="wxbot-logs-body">
        <div v-for="(log, i) in hookLogs" :key="i" class="wxbot-log-line">{{ log }}</div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.wxbot-panel { display: flex; flex-direction: column; gap: 14px; padding: 0; }

/* 状态条 */
.wxbot-status-bar {
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
  padding: 14px 18px; border-radius: 10px; background: #f4f7fb; border: 1px solid #e3eaf2;
}
.wxbot-status--syncing { background: #edfaf4; border-color: #a8e6cb; }
.wxbot-status--error { background: #fff4f4; border-color: #fcc; }
.wxbot-status--paused { background: #fffbf0; border-color: #fde68a; }
.wxbot-status-info { display: flex; align-items: center; gap: 8px; }
.wxbot-status-dot {
  width: 8px; height: 8px; border-radius: 50%; background: #aaa; flex-shrink: 0;
}
.wxbot-status--syncing .wxbot-status-dot { background: #22c55e; animation: wxpulse 1.4s infinite; }
.wxbot-status--error .wxbot-status-dot { background: #ef4444; }
.wxbot-status--paused .wxbot-status-dot { background: #f59e0b; }
@keyframes wxpulse { 0%,100% { opacity:1 } 50% { opacity:.4 } }
.wxbot-status-text { font-weight: 600; font-size: 14px; color: #1a2535; }
.wxbot-status-wxid { font-size: 13px; color: #5a6a7a; }
.wxbot-status-actions { display: flex; gap: 8px; }

/* 按钮 */
.wxbot-btn {
  padding: 0 14px; height: 34px; border-radius: 7px; font-size: 13px;
  font-weight: 700; cursor: pointer; border: 1.5px solid transparent; transition: .15s;
}
.wxbot-btn-sm { height: 28px; padding: 0 10px; font-size: 12px; }
.wxbot-btn-primary { background: #1d75d5; color: #fff; border-color: #1d75d5; }
.wxbot-btn-primary:hover:not(:disabled) { background: #1259ad; }
.wxbot-btn-ghost { background: #fff; color: #354152; border-color: #d1dbe8; }
.wxbot-btn-ghost:hover:not(:disabled) { background: #f1f4f9; }
.wxbot-btn-danger { background: #ef4444; color: #fff; border-color: #ef4444; }
.wxbot-btn-danger:hover:not(:disabled) { background: #dc2626; }
.wxbot-btn:disabled { opacity: .45; cursor: not-allowed; }

/* 解密选项 */
.wxbot-decrypt-opts { display: flex; flex-direction: column; gap: 8px; }
.wxbot-decrypt-opts label { display: flex; flex-direction: column; gap: 4px; font-size: 13px; color: #5a6a7a; }
.wxbot-decrypt-opts input {
  border: 1px solid #d1dbe8; border-radius: 7px; padding: 7px 10px;
  font-size: 13px; outline: none;
}
.wxbot-decrypt-opts input:focus { border-color: #1d75d5; }

/* 错误 / 消息 */
.wxbot-error { margin: 0; padding: 10px 14px; background: #fff4f4; border-radius: 8px; color: #c0392b; font-size: 13px; }
.wxbot-msg { margin: 0; padding: 10px 14px; background: #edfaf4; border-radius: 8px; color: #166534; font-size: 13px; }

/* 统计条 */
.wxbot-stats-row {
  display: flex; gap: 20px; padding: 10px 16px;
  background: #f8fafc; border-radius: 8px; font-size: 13px; color: #5a6a7a;
}
.wxbot-stats-row b { color: #1a2535; }

/* 分组列表 */
.wxbot-groups { display: flex; flex-direction: column; gap: 8px; }
.wxbot-groups-header {
  display: flex; align-items: center; justify-content: space-between;
  font-size: 13px; font-weight: 700; color: #354152;
}
.wxbot-groups-actions { display: flex; gap: 6px; }
.wxbot-groups-empty { text-align: center; color: #aaa; padding: 20px; font-size: 13px; }
.wxbot-groups-list { display: flex; flex-direction: column; gap: 4px; max-height: 320px; overflow-y: auto; }
.wxbot-group-row {
  display: flex; align-items: center; gap: 10px;
  padding: 9px 12px; border-radius: 8px; background: #f8fafc; border: 1px solid #eef2f8;
}
.wxbot-group-match {
  width: 20px; text-align: center; font-size: 13px; flex-shrink: 0;
  color: #aaa;
}
.wxbot-group-match[data-match="matched"] { color: #22c55e; }
.wxbot-group-match[data-match="ambiguous"] { color: #f59e0b; }
.wxbot-group-name { flex: 1; font-size: 13px; font-weight: 600; color: #1a2535; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wxbot-group-stats { font-size: 12px; color: #7a8898; flex-shrink: 0; }
.wxbot-toggle {
  flex-shrink: 0; padding: 0 10px; height: 26px; border-radius: 6px; font-size: 12px;
  font-weight: 700; cursor: pointer; border: 1.5px solid #d1dbe8; background: #fff; color: #7a8898; transition: .15s;
}
.wxbot-toggle:not(:disabled):hover { border-color: #1d75d5; color: #1d75d5; }
.wxbot-toggle--on { background: #edf5ff; border-color: #1d75d5; color: #1d75d5; }
.wxbot-toggle:disabled { opacity: .5; cursor: not-allowed; }

/* 注入日志 */
.wxbot-logs { border: 1px solid #e3eaf2; border-radius: 8px; background: #f8fafc; }
.wxbot-logs-toggle {
  width: 100%; padding: 8px 12px; border: 0; background: none; cursor: pointer;
  font-size: 12px; font-weight: 700; color: #5a6a7a; text-align: left;
}
.wxbot-logs-body {
  max-height: 180px; overflow-y: auto; padding: 4px 12px 10px;
  font-family: Consolas, Menlo, monospace; font-size: 11px;
}
.wxbot-log-line { padding: 1px 0; color: #47566a; word-break: break-all; }
</style>
