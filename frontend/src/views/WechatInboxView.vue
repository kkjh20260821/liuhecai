<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import { identity } from '../state/account'
import { playGroups, playCodes, playLabel } from '../domain/plays'
import { market } from '../state/market'
import { wechatBridge, wechatFlow, wechatSync } from '../state/wechatSync'
import WxAccountSelectDialog from '../components/WxAccountSelectDialog.vue'

const statusNames = { PENDING: '等待审核', IGNORED: '已忽略或未匹配', QUEUED: '等待录单', RECORDED: '录单成功', FAILED: '录单失败',
  RECALLED: '已撤回', RECALL_PENDING: '撤回待人工确认', RECALL_UNMATCHED: '撤回未匹配到原单' }
const router = useRouter()
const rows = ref([])
const cursor = ref(null)
const nextCursor = ref(null)
const history = ref([])
const people = ref([])
const selected = ref(null)
const review = ref(null)
const groups = ref([])
const today = ref({})
const selectedPerson = ref('')
const search = ref('')
const filter = ref('')
const exceptions = ref(false)
// A saved account scopes server-side settings only. It never changes the desktop connection.
const savedAccounts = ref([])
const managedAccount = ref('')
const wx = computed(() => wechatSync.value.wxid || managedAccount.value)
const marketLabels = { MACAU:'澳门', HONGKONG:'香港', MIXED:'港澳混合' }
const channel = computed(() => wechatSync.value.service.channel)
const qrChannel = computed(() => ['car','ipad'].includes(channel.value))
const phase = computed(() => wechatSync.value.phase)
const matchNames = { waiting:'待发现', matched:'已匹配', ambiguous:'重名待核对' }
const monitored = computed(() => groups.value.filter(g=>g.mode==='enabled' && g.matchStatus==='matched').length)
const visibleGroups = computed(() => groups.value.filter(g =>
  `${g.group_name} ${g.group_id || ''}`.toLowerCase().includes(search.value.trim().toLowerCase()) &&
  (!filter.value || filter.value===g.matchStatus)))
const raw = ref('')
const decryptKey = ref('')
const decryptDataDir = ref('')
const dataDirSaving = ref(false)
const dataDirMessage = ref('')
const lotteryCode = ref(market.lotteryCode === 'HONGKONG' ? 'HONGKONG' : 'MACAU')
const fallbackPlayCode = ref('')
const selectedWatch = computed(() => groups.value.find(g => g.group_id === selected.value?.group_id && g.salespersonId === selected.value?.salespersonId))
const busy = ref(false)
const silentRefreshing = ref(false)
const error = ref('')
const message = ref('')
const canReview = computed(() => identity.account?.permissions?.includes('AUTO_PROCESS'))
const running = computed(() => !['idle','error'].includes(phase.value))
const status = computed(() => ({
  idle:'',
  starting:'正在启动监听组件...',
  acquiring_keys:'正在扫描微信内存密钥（可能需要1-3分钟）',
  decrypting:'正在解密数据库',
  waiting:'等待手机确认',
  connecting:'正在确认身份',
  ready:'已连接，等待开启监听',
  syncing:'正在采集',
  paused:'已暂停',
  retrying:'等待重连',
  reconnecting:'正在重连中...',
  error:''
})[phase.value] ?? phase.value)
// 账号选择弹框
const accountDialog = ref(false)
const availableAccounts = ref([])
const accountsLoading = ref(false)
const accountsError = ref('')
// 最近活跃的账号 wxid，用于在弹框中标记"当前登录"
const detectedWxid = computed(() => {
  if (wechatSync.value.wxid) return wechatSync.value.wxid
  if (!availableAccounts.value.length) return ''
  const sorted = [...availableAccounts.value].sort((a, b) => (b.lastActive || 0) - (a.lastActive || 0))
  return sorted[0]?.wxid || sorted[0]?.id || ''
})

async function loadAccounts() {
  accountsLoading.value = true
  accountsError.value = ''
  availableAccounts.value = []
  try {
    if (typeof window.dafuhaoClient?.wechat?.listAccounts === 'function') {
      const result = await window.dafuhaoClient.wechat.listAccounts()
      availableAccounts.value = Array.isArray(result) ? result : []
    }
  } catch (err) {
    accountsError.value = err.message || '获取账号失败'
  } finally {
    accountsLoading.value = false
  }
}

function buildStartPayload(selectedAccount) {
  const key = decryptKey.value.trim().toLowerCase()
  const dataDir = decryptDataDir.value.trim()
  const payload = {}
  if (selectedAccount?.wxid) payload.wxid = selectedAccount.wxid
  else if (selectedAccount?.id) payload.wxid = selectedAccount.id
  if (key) payload.key = key
  if (dataDir) payload.dataDir = dataDir
  return Object.keys(payload).length ? payload : undefined
}

async function startCollect(selectedAccount) {
  return wechatFlow.start(buildStartPayload(selectedAccount))
}

async function handleStart() {
  if (running.value) return
  if (channel.value !== 'decrypt') {
    return startCollect(null)
  }
  await loadAccounts()
  if (availableAccounts.value.length > 1) {
    accountDialog.value = true
  } else {
    return startCollect(availableAccounts.value[0] || null)
  }
}

async function onAccountSelected(account) {
  accountDialog.value = false
  return startCollect(account)
}
async function saveDataDir() {
  const dir = decryptDataDir.value.trim()
  if (!window.dafuhaoClient?.wechat?.saveDir) return
  dataDirSaving.value = true
  dataDirMessage.value = ''
  try {
    await window.dafuhaoClient.wechat.saveDir(dir)
    dataDirMessage.value = dir ? '已保存，重启采集后生效' : '已清除'
  } catch (err) {
    dataDirMessage.value = '保存失败：' + err.message
  } finally {
    dataDirSaving.value = false
  }
}
let requests = new AbortController()
let silentRequests = new AbortController()
let poll
let refreshPending = false

const diagnosticText = computed(() => {
  const value = wechatSync.value.diagnostics
  if (!value) return ''
  try { return JSON.stringify(value, null, 2) } catch { return String(value) }
})

const personName = id => people.value.find(person => person.id === id)?.name || id
function formatTime(seconds) {
  return new Date(seconds * 1000).toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
}

async function run(action, quiet=false) {
  if (busy.value) return
  // A user-initiated action cancels any in-flight silent refresh so its results
  // cannot overwrite the fresh state this action is about to produce.
  silentRequests.abort(); silentRequests = new AbortController(); silentRefreshing.value = false
  busy.value = true
  if (!quiet) { error.value = ''; message.value = '' }
  const { signal } = requests
  try { await action({ signal }) }
  catch (err) { if (!signal.aborted) error.value = err.message }
  finally {
    if (!signal.aborted) {
      busy.value = false
      if (refreshPending) void refreshReceipts()
    }
  }
}

// Silent refreshes keep the page live without flipping `busy`, so buttons stay
// clickable while the periodic 5-second poll or delivery notification reloads.
async function runSilent(action) {
  if (busy.value || silentRefreshing.value) return
  silentRefreshing.value = true
  const { signal } = silentRequests
  try { await action({ signal }) }
  catch { /* background refresh failures surface on the next cycle or a manual reload */ }
  finally {
    if (!signal.aborted) {
      silentRefreshing.value = false
      if (refreshPending) void refreshReceipts()
    }
  }
}

async function loadPage(before, options) {
  const query = new URLSearchParams()
  if (before) query.set('before',before)
  if (wx.value) query.set('wx_account',wx.value)
  if (selectedPerson.value) query.set('salespersonId',selectedPerson.value)
  if (exceptions.value) query.set('exceptions','1')
  const page = await api.get(`/api/wechat/inbox?${query}`,options)
  if (options.signal.aborted) return
  rows.value = page.items
  if (!wx.value) savedAccounts.value = [...new Set([...savedAccounts.value, ...page.items.map(row=>row.wx_account).filter(Boolean)])]
  nextCursor.value = page.nextCursor
  cursor.value = before
}

async function loadDirectory(options) {
  if (wx.value) {
    const result = await api.get('/api/wechat/groups?wx_account='+encodeURIComponent(wx.value),options)
    if (options.signal.aborted) return
    groups.value=result.items
    today.value=result.today
    people.value=result.items.map(g=>({id:g.salespersonId,name:g.group_name}))
  } else {
    const data=await api.get('/api/wechat/bindings',options)
    if (options.signal.aborted) return
    savedAccounts.value = [...new Set([...(data.wechatAccounts || []), ...savedAccounts.value])]
    people.value=data.salespersons
    groups.value=people.value.map(p=>({salespersonId:p.id,group_name:p.name,matchStatus:'waiting'}))
  }
}

function reload() {
  history.value = []
  return run(async options => {
    await Promise.all([loadPage(null, options), loadDirectory(options)])
    if (selected.value && !options.signal.aborted) {
      const row = await api.get(`/api/wechat/inbox/${selected.value.id}`, options)
      if (!options.signal.aborted) selectRow(row)
    }
  })
}

function refreshReceipts() {
  refreshPending = false
  return runSilent(async options => {
    if (!cursor.value) await loadPage(null, options)
    await loadDirectory(options)
  })
}

function turnPage(forward) {
  return run(async options => {
    const previous = cursor.value
    const before = forward ? nextCursor.value : history.value.at(-1)
    await loadPage(before, options)
    if (options.signal.aborted) return
    if (forward) history.value.push(previous)
    else history.value.pop()
  })
}

function stopPoll() { clearTimeout(poll); poll = null }

function pollReceipt(row) {
  stopPoll()
  if (row?.status !== 'QUEUED') return
  const { signal } = requests
  poll = setTimeout(async () => {
    poll = null
    if (selected.value?.id !== row.id || signal.aborted) return
    try {
      const latest = await api.get(`/api/wechat/inbox/${row.id}`, { signal })
      if (selected.value?.id !== row.id || signal.aborted) return
      updateReceipt(latest)
    } catch (err) {
      if (!signal.aborted && selected.value?.id === row.id) error.value = `读取录单状态失败。${err.message}`
    }
  }, 2000)
}

function selectRow(row) {
  selected.value = row
  review.value = null
  pollReceipt(row)
}

function updateReceipt(row) {
  selected.value = row
  rows.value = rows.value.map(item => item.id === row.id ? row : item)
  pollReceipt(row)
}

function importMessage() {
  return run(async options => {
    let payload
    try { payload = JSON.parse(raw.value) }
    catch { throw new Error('请粘贴有效的消息 JSON') }
    if (typeof payload?.msg_id !== 'string') throw new Error('msg_id 必须用双引号包裹，以保留 64 位精度')
    const result = await api.post('/api/wechat/ingest', payload, options)
    if (options.signal.aborted) return
    raw.value = ''
    selectRow(result.message)
    message.value = result.duplicate ? '这条消息已收件，已打开原记录。' : '消息已收件。'
    history.value = []
    await Promise.all([loadPage(null, options), loadDirectory(options)])
  })
}

function reviewContext() {
  return { lotteryCode: lotteryCode.value, fallbackPlayCode: fallbackPlayCode.value || null }
}
function preview() {
  return run(async options => {
    review.value = null
    const result = await api.post(`/api/wechat/inbox/${selected.value.id}/preview`, reviewContext(), options)
    if (!options.signal.aborted) review.value = result
  })
}

function approve() {
  return run(async options => {
    const { reviewCheck } = review.value
    review.value = null
    const row = await api.post(`/api/wechat/inbox/${selected.value.id}/approve`, { ...reviewContext(), reviewCheck }, options)
    if (!options.signal.aborted) updateReceipt(row)
  })
}

function ignore() {
  return run(async options => {
    const row = await api.post(`/api/wechat/inbox/${selected.value.id}/ignore`, {}, options)
    if (!options.signal.aborted) { review.value = null; updateReceipt(row); message.value = '已忽略这条消息。' }
  })
}

function recall() {
  return run(async options => {
    const result = await api.post(`/api/wechat/inbox/${selected.value.id}/recall`, {}, options)
    if (options.signal.aborted) return
    review.value = null
    updateReceipt(result.message)
    const target = result.targetReceiptId ? rows.value.find(item => item.id === result.targetReceiptId) : null
    if (target) updateReceipt(target)
    message.value = result.status === 'RECALLED'
      ? `已撤销 ${result.orderIds.length} 张原单。`
      : (result.status === 'RECALL_UNMATCHED' ? '未找到原消息收件记录。' : (result.message?.errorMessage || '需要人工核对。'))
  })
}

function chooseMarket(group, select) {
  const next = select.value
  // Keep showing the last saved value until the server confirms the new binding.
  select.value = group.lotteryCode || 'MACAU'
  return setGroup(group, {lotteryCode: next})
}
function setGroup(group,patch) {
  return run(async options => {
    const target=group ? {salespersonId:group.salespersonId,group_id:group.group_id,generation:group.generation} : {all:true}
    const result=await api.put('/api/wechat/groups',{wx_account:wx.value,...target,...patch},options)
    if(options.signal.aborted) return
    groups.value=result.items
    today.value=result.today
    review.value=null
    if (group && 'lotteryCode' in patch) {
      const saved = result.items.find(g=>g.group_id===group.group_id && g.salespersonId===group.salespersonId)
      if (!saved || (saved.lotteryCode || '') !== patch.lotteryCode) throw new Error('彩种未保存，请刷新匹配后重试')
      message.value = saved.lotteryCode
        ? `${saved.group_name} 已保存为${marketLabels[saved.lotteryCode]}，请重新开启整群自动录单。`
        : `${saved.group_name} 已清除彩种，整群自动录单已关闭。`
    } else if (!group && 'autoSubmit' in patch) {
      const opened = result.items.filter(g=>g.autoSubmit).length
      message.value = patch.autoSubmit
        ? (opened ? `已为 ${opened} 个群开启整群自动录单（未选择彩种的群默认澳门）。` : '没有可开启自动录单的群，请先刷新群列表。')
        : '已关闭全部整群自动录单。'
    }
  })
}
// Refreshing the group list every five seconds must not reset an operator's choice.
watch([() => selected.value?.id, () => selectedWatch.value?.generation], () => {
  const group=selectedWatch.value
  lotteryCode.value = group?.lotteryCode || (market.lotteryCode === 'HONGKONG' ? 'HONGKONG' : 'MACAU')
  fallbackPlayCode.value = group?.fallbackPlayCode || ''
  review.value = null
})
watch(() => wechatSync.value.wxid, id => { if (id) managedAccount.value='' })
watch(wx,()=>{selectedPerson.value=''; message.value=error.value=''})
watch([wx,exceptions,selectedPerson],()=>{
  requests.abort(); requests=new AbortController(); busy.value=refreshPending=false
  silentRequests.abort(); silentRequests=new AbortController(); silentRefreshing.value=false
  selectRow(null); rows.value=[]; history.value=[]; groups.value=[]; today.value={}
  void reload()
})
watch(() => wechatSync.value.delivered, (count, previous) => {
  if (count <= previous) return
  if (busy.value || silentRefreshing.value) refreshPending = true
  else void refreshReceipts()
})
watch([lotteryCode, fallbackPlayCode], () => { review.value = null })
watch(() => identity.account?.id, account => {
  requests.abort()
  requests = new AbortController()
  silentRequests.abort()
  silentRequests = new AbortController()
  stopPoll()
  busy.value = refreshPending = silentRefreshing.value = false
  managedAccount.value=''
  savedAccounts.value=[]
  rows.value = groups.value = people.value = history.value = []
  today.value={}
  selectedPerson.value=''
  cursor.value = nextCursor.value = null
  raw.value = message.value = error.value = ''
  selectRow(null)
  if (account) { void reload(); void wechatFlow.refresh() }
})
onMounted(() => {
  void reload(); void wechatFlow.refresh()
  // Restore the persisted custom WeChat data directory (decrypt channel only).
  try { window.dafuhaoClient?.getInfo?.().then(info => { if (typeof info?.wechatDataDir === 'string') decryptDataDir.value = info.wechatDataDir }).catch(() => {}) } catch { /* non-desktop browsers have no client bridge */ }
})
const statsTimer = setInterval(() => { if (!busy.value && !document.hidden) void refreshReceipts() },5000)
onBeforeUnmount(() => { clearInterval(statsTimer); requests.abort(); silentRequests.abort(); stopPoll() })
</script>

<template>
  <section class="wechat-inbox">
    <header class="inbox-heading">
      <div><h1>微信收件箱</h1><p>按业务员全名监听同名微信群。开启整群自动录单后，群内所有成员的合格文本均归该业务员。</p></div>
    </header>

    <section class="inbox-panel source-status" aria-label="微信同步状态">
      <div><strong>微信自动采集</strong>{{ ({sqlite:'本机明文库',callback:'本机事件回调',decrypt:'本机数据库自动监听',hook:'微信进程监听',car:'车载扫码',ipad:'iPad 扫码'})[channel] || '未配置消息源' }}</div>
      <div>{{ wechatSync.wxid || '未确认微信身份' }}{{ status ? ' · ' + status : '' }}</div>
      <div class="panel-actions">
        <RouterLink v-if="qrChannel && running" to="/wechat-qr">查看扫码同步</RouterLink>
        <button v-if="channel && !running" class="button button-light" @click="qrChannel ? router.push('/wechat-qr?start=1') : handleStart()">{{ qrChannel ? '扫码连接' : '开始采集' }}</button>
        <button v-if="running" class="button button-light" @click="phase==='paused'?wechatFlow.resume():wechatFlow.pause()">{{ phase==='paused'?'恢复采集':'暂停采集' }}</button>
        <button v-if="running" class="button button-light" @click="wechatFlow.stop()">停止采集</button>
      </div>
      <p class="source-note">今日收件 {{ today.received || 0 }} · 自动录单 {{ today.recorded || 0 }} · 失败 {{ today.failed || 0 }} · 待补推 {{ wechatSync.deliveryPending }} · 待核对 {{ wechatSync.deliveryFailed || 0 }} · 最后同步 {{ wechatSync.lastSync ? formatTime(wechatSync.lastSync/1000) : '暂无' }}</p>
      <p v-if="channel && channel!=='sqlite'" class="source-note">当前来源不保证断线补收，离线或暂停期间可能缺失消息。</p>
      <p v-if="wechatSync.configurationError && !wechatSync.error" class="source-note">{{ wechatSync.configurationError }}</p>
      <p v-if="wechatSync.deliveryFailed > 10" class="source-note">下方仅显示当前来源最近 10 条异常。</p>
      <p v-if="wechatSync.error" class="source-error" role="status">{{ wechatSync.error }}<small v-if="wechatSync.errorCode">（{{ wechatSync.errorCode }}）</small></p>
      <label v-if="channel==='decrypt'" class="source-note">数据库密钥（64 位十六进制，可选）
        <input v-model="decryptKey" type="password" autocomplete="off" spellcheck="false" maxlength="64" placeholder="内存未命中时在此填入已校验密钥后再点开始采集" />
      </label>
      <div v-if="channel==='decrypt'" class="source-note decrypt-dir-row">
        <label class="decrypt-dir-label">微信数据目录（自动定位失败时手工填写）
          <input v-model="decryptDataDir" type="text" autocomplete="off" spellcheck="false" placeholder="例如 C:\Users\你的用户名\Documents\xwechat_files 或 D:\xwechat_files" />
        </label>
        <button class="button button-light" :disabled="dataDirSaving" @click="saveDataDir">{{ dataDirSaving ? '保存中…' : '保存目录' }}</button>
        <span v-if="dataDirMessage" class="decrypt-dir-message">{{ dataDirMessage }}</span>
      </div>
       <details v-if="diagnosticText" class="source-diagnostics"><summary>查看本机诊断</summary><pre>{{ diagnosticText }}</pre></details>
      <p v-for="(e,i) in wechatSync.errors" :key="i" class="source-error">待核对 {{ e.room }} · {{ e.error }}</p>
    </section>
    <section class="inbox-panel binding-panel" aria-label="监听群管理">
      <div class="panel-heading">
        <h2>业务员与微信群 · 监听 {{ monitored }} / {{ groups.length }}</h2>
        <div class="panel-actions">
          <label v-if="!wechatSync.wxid && savedAccounts.length">管理微信账号
            <select v-model="managedAccount" :disabled="busy" aria-label="管理微信账号">
              <option value="">全部收件（选择账号设置群）</option>
              <option v-for="id in savedAccounts" :key="id" :value="id">{{ id }}</option>
            </select>
          </label>
          <input v-model="search" type="search" placeholder="搜索业务员或群 ID" aria-label="搜索业务员或群 ID" />
          <select v-model="filter" aria-label="匹配状态"><option value="">全部状态</option><option v-for="(name,key) in matchNames" :key="key" :value="key">{{ name }}</option></select>
          <button class="button button-light" :disabled="!wx || busy" @click="setGroup(null,{mode:'enabled'})">全部开启监听</button>
          <button class="button button-light" :disabled="!wx || busy" @click="setGroup(null,{mode:'paused'})">全部暂停监听</button>
          <button v-if="canReview" class="button button-light" :disabled="!wx || busy" @click="setGroup(null,{autoSubmit:true})">一键开启自动录单</button>
          <button v-if="canReview" class="button button-light" :disabled="!wx || busy" @click="setGroup(null,{autoSubmit:false})">一键关闭自动录单</button>
          <button class="button button-light" :disabled="busy" @click="reload">刷新匹配</button>
        </div>
      </div>
      <p v-if="!wx" class="source-note">{{ savedAccounts.length ? '选择上方管理微信账号，设置已匹配群的彩种。这里只修改服务器设置，不代表微信在线。' : '还没有已发现的群，请在桌面端开始采集并匹配群名，再刷新匹配。' }}</p>
      <p v-else class="source-note">未选择彩种的群默认按澳门处理；香港或港澳混合群请在「彩种归属」中明确选择。混合群每个片段都要注明地区。</p>
      <p class="source-note">原文写明玩法时优先用原文。未写时使用群默认玩法；选择“仅按原文”时，缺少玩法的消息留待审核。修改默认玩法后需重新开启自动录单。</p>
      <div class="watch-scroll">
        <table class="watch-table">
          <thead><tr><th>业务员 / 微信群</th><th>匹配状态</th><th>彩种归属</th><th>默认玩法</th><th>监听</th><th>整群自动录单</th><th>收件</th><th>成功</th><th>失败</th></tr></thead>
          <tbody><tr v-for="g in visibleGroups" :key="g.salespersonId" :class="{chosen:selectedPerson===g.salespersonId}">
            <td><button class="person-link" :title="g.group_id || '点击筛选收件'" :aria-pressed="selectedPerson===g.salespersonId" @click="selectedPerson=selectedPerson===g.salespersonId?'':g.salespersonId">{{ g.group_name }}</button></td>
            <td><span class="match" :data-match="g.matchStatus">{{ matchNames[g.matchStatus] }}</span></td>
            <td><label class="market-binding"><select :value="g.lotteryCode || 'MACAU'" :aria-label="`${g.group_name} 彩种归属`" :disabled="busy || !wx || !g.group_id" @change="chooseMarket(g,$event.target)"><option value="">请选择彩种</option><option value="MACAU">澳门</option><option value="HONGKONG">香港</option><option value="MIXED">港澳混合（逐条注明）</option></select></label></td>
            <td><label class="market-binding"><select :value="g.fallbackPlayCode || ''" :aria-label="`${g.group_name} 默认玩法`" :disabled="busy || !wx || !g.group_id || !canReview" @change="setGroup(g,{fallbackPlayCode:$event.target.value || null})">
              <option value="">仅按原文</option>
              <optgroup v-for="(names,group) in playGroups" :key="group" :label="group"><option v-for="name in names" :key="name" :value="playCodes[name]">{{ name }}</option></optgroup>
            </select></label></td>
            <td><button role="switch" class="toggle" :aria-label="`${g.group_name} 监听`" :aria-checked="g.mode==='enabled'" :disabled="busy || !wx" @click="setGroup(g,{mode:g.mode==='enabled'?'paused':'enabled'})">{{ g.mode==='enabled'?'开启':'关闭' }}</button></td>
            <td><button role="switch" class="toggle" :aria-label="`${g.group_name} 整群自动录单`" :aria-checked="!!g.autoSubmit" :disabled="busy || !wx || !g.group_id || (!g.autoSubmit && !canReview)" @click="setGroup(g,{autoSubmit:!g.autoSubmit})">{{ g.autoSubmit?'开启':'关闭' }}</button></td>
            <td>{{ g.received || 0 }}</td><td>{{ g.recorded || 0 }}</td><td>{{ g.failed || 0 }}</td>
          </tr></tbody>
        </table>
      </div>
      <p v-if="!visibleGroups.length">{{ groups.length?'没有符合筛选条件的业务员':'请先在业务员列表添加业务员。' }}</p>
      <p v-if="groups.some(g=>g.matchStatus==='ambiguous')" class="source-error">已暂停重名项，请将业务员和微信群改为唯一的同名组合。</p>
      <p v-if="selectedPerson" class="source-note">正在查看 {{ personName(selectedPerson) }} 的收件和关联订单 <button class="person-link" @click="selectedPerson=''">显示全部</button></p>
    </section>
    <p v-if="error" class="inbox-error" role="alert">{{ error }}</p>
    <p v-if="message" class="inbox-message" role="status">{{ message }}</p>
    <div class="inbox-columns">
      <section class="inbox-panel">
        <div class="panel-heading"><h2>实时收件</h2><label><input v-model="exceptions" type="checkbox"/>仅显示异常和重复</label><button type="button" class="button button-light" :disabled="busy" @click="reload">刷新</button></div>
        <p v-if="!rows.length">{{ busy ? '正在读取…' : '暂无收件记录' }}</p>
        <ul v-else class="receipt-list">
          <li v-for="row in rows" :key="row.id">
            <button type="button" :aria-pressed="selected?.id === row.id" :disabled="busy" @click="selectRow(row)">
              <span><strong>{{ row.group_name || row.group_id }}</strong><span>{{ row.sender_name || row.sender_id }}<template v-if="row.salespersonId"> · 业务员 {{ personName(row.salespersonId) }}</template></span></span>
              <span class="receipt-status" :data-state="row.status">{{ statusNames[row.status] }}<small v-if="row.duplicates"> · 重复 {{row.duplicates}}</small></span>
              <small>{{ formatTime(row.msg_time) }}</small>
              <span class="receipt-excerpt">{{ row.content || '非文本消息' }}</span>
            </button>
          </li>
        </ul>
        <div v-if="history.length || nextCursor" class="panel-actions">
          <button type="button" class="button button-light" :disabled="busy || !history.length" @click="turnPage(false)">上一页</button>
          <button type="button" class="button button-light" :disabled="busy || !nextCursor" @click="turnPage(true)">下一页</button>
        </div>
        <details class="inbox-import">
          <summary>导入单条消息</summary>
          <form @submit.prevent="importMessage">
            <label>消息 JSON<textarea v-model="raw" required rows="5" maxlength="262144" :disabled="busy" spellcheck="false" /></label>
            <p>使用来源提供的微信账号、群 ID、发送人 ID 和消息 ID。<code>msg_id</code> 需保留为字符串。</p>
            <button class="button button-light" :disabled="busy">导入</button>
          </form>
        </details>
      </section>
      <section class="inbox-panel">
        <div class="panel-heading"><h2>消息审核</h2><span v-if="selected" class="receipt-status" :data-state="selected.status">{{ statusNames[selected.status] }}</span></div>
        <p v-if="!selected">选择一条收件记录，查看原文和录单状态。</p>
        <template v-else>
          <dl class="receipt-metadata">
            <dt>微信账号</dt><dd>{{ selected.wx_account }}</dd>
            <dt>群 ID</dt><dd>{{ selected.group_id }}</dd>
            <dt>发送人 ID</dt><dd>{{ selected.sender_id }}</dd>
            <dt>消息 ID</dt><dd>{{ selected.msg_id }}</dd>
            <dt>发送时间</dt><dd>{{ formatTime(selected.msg_time) }}</dd>
            <dt>业务员</dt><dd>{{ personName(selected.salespersonId) || '未绑定有效业务员' }}</dd>
            <dt>匹配方式</dt><dd>{{ ['GROUP_NAME','EXACT_GROUP_NAME'].includes(selected.bindingMode) ? '按群名精确匹配' : selected.salespersonId ? '已配置绑定' : '未匹配' }}</dd>
          </dl>
          <pre>{{ selected.content || '无文本正文' }}</pre>
          <p v-if="selected.errorMessage">{{ selected.errorMessage }}</p>
          <p v-if="selected.msg_type === 10000 && selected.recallTarget">撤回目标消息 {{ selected.recallTarget }}</p>
          <p v-if="selected.recalledAt">原单已于 {{ selected.recalledAt }} 撤销。</p>
          <p v-if="selected.orderIds.length">关联订单 {{ selected.orderIds.join('、') }}</p>
          <div class="panel-actions">
            <label v-if="selected.reviewable && canReview">{{ selectedWatch?.lotteryCode ? '群彩种设置' : '本次审核彩种' }}
              <select v-model="lotteryCode" :disabled="busy || !!selectedWatch?.lotteryCode"><option value="MACAU">澳门</option><option value="HONGKONG">香港</option><option value="MIXED">港澳混合</option></select>
            </label>
            <label v-if="selected.reviewable && canReview">本次默认玩法
              <select v-model="fallbackPlayCode" :disabled="busy">
                <option value="">仅按原文</option>
                <optgroup v-for="(names,group) in playGroups" :key="group" :label="group"><option v-for="name in names" :key="name" :value="playCodes[name]">{{ name }}</option></optgroup>
              </select>
            </label>
            <button v-if="selected.reviewable && canReview" type="button" class="button button-light" :disabled="busy" @click="preview">预览录单</button>
            <button v-if="selected.reviewable" type="button" class="button button-light" :disabled="busy" @click="ignore">忽略</button>
            <button v-if="selected.msg_type === 10000 && ['PENDING','RECALL_PENDING'].includes(selected.status)" type="button" class="button button-light" :disabled="busy" @click="recall">撤销原单</button>
          </div>
          <p v-if="selected.reviewable && !canReview">当前账号没有自动处理权限。</p>
          <p v-if="selected.reviewable && lotteryCode==='MIXED'">港澳混合要求每个下注片段都明确写“澳门”或“香港”，未标明时不会录单。</p>
          <div v-if="review" class="review-summary">
            <h3>录单预览</h3>
            <p>{{ review.preview.playName }} · {{ review.preview.betCount }} 注 · 合计 {{ review.preview.totalAmount }} 元</p>
            <p v-if="review.preview.bookingIssues">期次 {{ Object.entries(review.preview.bookingIssues).map(([key, value]) => `${key === 'MACAU' ? '澳门' : '香港'} ${value}`).join(' / ') }}</p>
            <p v-else>{{ review.preview.lotteryCode === 'MACAU' ? '澳门' : '香港' }}第 {{ review.preview.issueNumber }} 期</p>
            <ul class="review-selections"><li v-for="(item, index) in review.preview.selections" :key="index">{{ playLabel(review.preview.selectionPlayCodes?.[index] || review.preview.playCode) }} · {{ item }} · {{ review.preview.selectionAmounts[index] }} 元 · 赔率 {{ review.preview.selectionOdds[index] }}</li></ul>
            <button type="button" class="button button-primary" :disabled="busy" @click="approve">确认录单</button>
          </div>
        </template>
      </section>
    </div>

    <WxAccountSelectDialog
      v-model="accountDialog"
      :accounts="availableAccounts"
      :loading="accountsLoading"
      :error="accountsError"
      :current-wxid="detectedWxid"
      @select="onAccountSelected"
      @close="accountDialog = false"
      @refresh="loadAccounts"
    />
  </section>
</template>

<style scoped>
.wechat-inbox{max-width:1160px;margin:0 auto;padding:28px 24px;color:#18334f}
.inbox-heading,.panel-heading,.source-status,.panel-actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.inbox-heading h1{margin:0;font-size:27px}.inbox-heading p{margin:6px 0 0}.inbox-heading a{color:#1769a8}.sync-start{display:inline-flex;align-items:center;padding:9px 14px;border-radius:8px;background:#2478c9;color:#fff!important;text-decoration:none;font-weight:600}
.inbox-panel{min-width:0;padding:18px;background:#fff;border:1px solid #dfe8f1;border-radius:12px}
.source-status,.inbox-columns,.binding-panel{margin-top:16px}.source-status strong{margin-right:8px}.source-actions{flex-basis:100%;justify-content:flex-start}.source-error{flex-basis:100%;margin:0;color:#a12c32}.source-error small{font-size:11px;margin-left:5px}.source-diagnostics{flex-basis:100%;color:#536a7f;font-size:12px}.source-diagnostics summary{cursor:pointer}.source-diagnostics pre{max-height:220px;overflow:auto;margin:8px 0 0;padding:9px;background:#f5f8fb;border-radius:6px;font:11px/1.45 ui-monospace,Consolas,monospace;white-space:pre-wrap;overflow-wrap:anywhere}.source-note{flex-basis:100%;margin:0;color:#536a7f;font-size:13px}
.decrypt-dir-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px}.decrypt-dir-label{flex:1 1 300px;display:grid;gap:4px}.decrypt-dir-label input{font:inherit;border:1px solid #becdde;border-radius:6px;padding:7px;background:#fff;color:inherit;min-width:0;width:100%;box-sizing:border-box}.decrypt-dir-message{font-size:12px;color:#186443}
.inbox-columns{display:grid;grid-template-columns:minmax(265px,.85fr) minmax(0,1.15fr);gap:16px;align-items:start}
h2{margin:0;font-size:17px}h3{margin:0;font-size:15px}p{color:#536a7f;overflow-wrap:anywhere}
.receipt-list,.review-selections{list-style:none;padding:0;margin:12px 0}.receipt-list button{width:100%;display:grid;grid-template-columns:minmax(0,1fr) auto;text-align:left;gap:5px 8px;padding:10px;border:1px solid #dfe8f1;border-radius:8px;background:#fff;color:inherit;font:inherit;cursor:pointer}.receipt-list li+li{margin-top:7px}.receipt-list button[aria-pressed=true]{border-color:#4388c6;background:#edf6ff}.receipt-list button span{min-width:0;overflow-wrap:anywhere}.receipt-list strong{display:block}.receipt-excerpt{grid-column:1/-1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#536a7f}
.receipt-status{align-self:start;padding:4px 8px;border-radius:6px;background:#edf3f8;color:#39536a;font-size:12px;white-space:nowrap}.receipt-status[data-state=PENDING]{background:#fff2d7;color:#754800}.receipt-status[data-state=RECORDED]{background:#e9f7ee;color:#186443}.receipt-status[data-state=FAILED]{background:#fff0f0;color:#a12c32}.receipt-status[data-state=RECALLED]{background:#e9f7ee;color:#186443}.receipt-status[data-state=RECALL_PENDING]{background:#fff2d7;color:#754800}.receipt-status[data-state=RECALL_UNMATCHED]{background:#fff2d7;color:#754800}
.receipt-metadata{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 12px;font-size:13px}.receipt-metadata dt{color:#536a7f}.receipt-metadata dd{margin:0;overflow-wrap:anywhere}pre,.review-summary{max-height:24rem;overflow:auto;background:#f4f8fc;border-radius:8px;padding:12px;white-space:pre-wrap;overflow-wrap:anywhere;color:#28455f}pre{font:inherit}.review-summary{margin-top:12px;max-height:none}.review-selections{max-height:160px;overflow:auto}.review-selections li{padding:3px 0}
.inbox-import{border-top:1px solid #dfe8f1;margin-top:16px;padding-top:12px}.inbox-import summary{cursor:pointer;font-weight:600}.inbox-import form{margin-top:12px}.inbox-import label{display:grid;gap:5px}.inbox-import textarea,.panel-actions input,.panel-actions select{font:inherit;border:1px solid #becdde;border-radius:6px;padding:7px;background:#fff;color:inherit}.inbox-import textarea{width:100%;box-sizing:border-box;resize:vertical}
.watch-scroll{overflow:auto;max-height:345px;margin:14px 0 0}.watch-table{width:100%;min-width:960px;border-collapse:separate;border-spacing:0;font-size:14px;font-variant-numeric:tabular-nums}
.watch-table th,.watch-table td{padding:8px 12px;text-align:center;border-bottom:1px solid #e9eff5}.watch-table th{position:sticky;top:0;background:#f3f7fb;font-weight:600;color:#536a7f}.market-binding select{max-width:185px;font:inherit;border:1px solid #becdde;border-radius:6px;padding:6px;background:#fff;color:inherit}.watch-table :is(th,td):first-child{text-align:left;overflow-wrap:anywhere;max-width:240px}
.watch-table tr.chosen,.watch-table tbody tr:hover{background:#eff7ff}.person-link,.toggle{border:0;cursor:pointer;font:inherit;font-weight:600}.person-link{padding:3px 0;background:none;color:#1769a8}.person-link:hover{text-decoration:underline}.toggle,.match{padding:4px 11px;border-radius:14px;background:#eef2f6;color:#56697c;font-size:12px}.toggle[aria-checked=true]{background:#1769a8;color:white}.toggle:disabled{cursor:default;opacity:.6}.match[data-match=matched]{background:#e9f7ee;color:#186443}.match[data-match=ambiguous]{background:#fff2d7;color:#754800}
.inbox-error,.inbox-message{padding:10px 12px;border-radius:7px;background:#fff0f0;color:#a12c32}.inbox-message{background:#e9f7ee;color:#186443}
@media(max-width:720px){.wechat-inbox{padding:18px 12px}.inbox-columns{grid-template-columns:1fr}}
</style>
