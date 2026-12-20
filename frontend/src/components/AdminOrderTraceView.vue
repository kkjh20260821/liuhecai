<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api } from '../api'

const emit = defineEmits(['back'])
const owners = ref([])
const salespeople = ref([])
const ownerUserId = ref('')
const salespersonId = ref('')
const rawText = ref('')
const results = ref([])
const selected = ref(null)
const loadingOwners = ref(false)
const loadingSalespeople = ref(false)
const searching = ref(false)
const loadingDetail = ref(false)
const searched = ref(false)
const error = ref('')
let ownerSeq = 0, personSeq = 0, searchSeq = 0, detailSeq = 0

const canSearch = computed(() => !!ownerUserId.value && !!salespersonId.value && rawText.value.trim().length >= 2 && !searching.value)
const timezone = 'Asia/Shanghai'
function time(value) {
  if (!value) return '未记录'
  const date = new Date(value)
  if (!Number.isFinite(date.getTime())) return '未记录'
  return new Intl.DateTimeFormat('zh-CN', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(date)
}
function money(value) {
  if (value == null || value === '') return '—'
  const amount = Number(value)
  return Number.isFinite(amount) ? amount.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—'
}
function market(code) { return code === 'MACAU' ? '澳门' : code === 'HONG_KONG' ? '香港' : code || '未知彩种' }
function statusLabel(status) {
  return ({ RECORDED: '本地已保存', SETTLED: '本地记录已结算', ERROR: '本地错误单', DELETED: '已删除', PENDING: '待结算', CANCELLED: '已撤回' })[status] || status || '未知'
}
function normalizedError(value, fallback) { return value instanceof Error ? value.message : fallback }

async function loadOwners() {
  const sequence = ++ownerSeq
  loadingOwners.value = true; error.value = ''
  try {
    const rows = await api.get('/api/admin/data-center/owners')
    if (sequence !== ownerSeq) return
    owners.value = Array.isArray(rows) ? rows : []
    if (!owners.value.some(row => String(row.userId) === String(ownerUserId.value))) ownerUserId.value = ''
  } catch (e) { if (sequence === ownerSeq) error.value = normalizedError(e, '账户列表加载失败') }
  finally { if (sequence === ownerSeq) loadingOwners.value = false }
}
async function loadSalespeople() {
  const sequence = ++personSeq
  salespeople.value = []; salespersonId.value = ''; resetResults(); loadingSalespeople.value = false
  if (!ownerUserId.value) return
  loadingSalespeople.value = true; error.value = ''
  try {
    const rows = await api.get(`/api/admin/order-statistics/trace/salespeople?ownerUserId=${encodeURIComponent(ownerUserId.value)}`)
    if (sequence === personSeq) salespeople.value = Array.isArray(rows) ? rows : []
  } catch (e) { if (sequence === personSeq) error.value = normalizedError(e, '业务员列表加载失败') }
  finally { if (sequence === personSeq) loadingSalespeople.value = false }
}
function resetResults() {
  searchSeq++; detailSeq++; searched.value = false; results.value = []; selected.value = null; searching.value = false; loadingDetail.value = false; error.value = ''
}
async function search() {
  if (!canSearch.value) return
  const sequence = ++searchSeq
  detailSeq++; selected.value = null; searching.value = true; searched.value = false; results.value = []; error.value = ''
  try {
    const rows = await api.post('/api/admin/order-statistics/trace/search', {
      ownerUserId: ownerUserId.value, salespersonId: salespersonId.value, rawText: rawText.value
    })
    if (sequence !== searchSeq) return
    results.value = Array.isArray(rows) ? rows : []; searched.value = true
  } catch (e) { if (sequence === searchSeq) error.value = normalizedError(e, '查找单据失败') }
  finally { if (sequence === searchSeq) searching.value = false }
}
async function openDetail(row) {
  const sequence = ++detailSeq
  loadingDetail.value = true; selected.value = null; error.value = ''
  try {
    const query = new URLSearchParams({ ownerUserId: ownerUserId.value, salespersonId: salespersonId.value })
    const result = await api.get(`/api/admin/order-statistics/trace/${encodeURIComponent(row.orderId)}?${query}`)
    if (sequence === detailSeq) selected.value = result
  } catch (e) { if (sequence === detailSeq) error.value = normalizedError(e, '读取单据链路失败') }
  finally { if (sequence === detailSeq) loadingDetail.value = false }
}
function onRawInput() { resetResults() }
onMounted(loadOwners)
onBeforeUnmount(() => { ownerSeq++; personSeq++; searchSeq++; detailSeq++ })
</script>

<template>
  <section class="local-order-trace">
    <header class="trace-hero panel">
      <button class="trace-back" type="button" @click="emit('back')">← 返回订单统计</button>
      <div><small>ORDER TRACE</small><h2>单据全链路追踪</h2><p>按账户、业务员和订单原文定位最近三期的本地在库单据，查看实际留存的来源与处理记录。</p></div>
      <span class="scope-pill">本地只读 · 最多 30 条</span>
    </header>

    <form class="trace-search panel" @submit.prevent="search">
      <div class="trace-selects">
        <label>账户
          <select v-model="ownerUserId" required :disabled="loadingOwners" @change="loadSalespeople">
            <option value="">{{ loadingOwners ? '正在读取账户…' : '请选择账户' }}</option>
            <option v-for="owner in owners" :key="owner.userId" :value="String(owner.userId)">{{ owner.account }} · {{ owner.displayName || owner.account }}</option>
          </select>
        </label>
        <label>业务员
          <select v-model="salespersonId" required :disabled="!ownerUserId || loadingSalespeople" @change="resetResults">
            <option value="">{{ loadingSalespeople ? '正在读取业务员…' : '请选择业务员' }}</option>
            <option v-for="person in salespeople" :key="person.id" :value="String(person.id)">{{ person.name }} · {{ person.account }}</option>
          </select>
        </label>
      </div>
      <label class="trace-raw">订单原文
        <textarea v-model="rawText" maxlength="4000" rows="4" placeholder="粘贴完整订单原文，也可以输入其中连续的一段文字；空格和换行不影响匹配" @input="onRawInput" />
      </label>
      <div class="trace-actions"><span>只搜索最近三期仍保留的本地订单，不会重新解析或入账。</span><div><button type="button" class="trace-secondary" :disabled="searching" @click="rawText=''; resetResults()">重置</button><button type="submit" :disabled="!canSearch">{{ searching ? '查找中…' : '查找单据' }}</button></div></div>
    </form>

    <p v-if="error" class="trace-error" role="alert">{{ error }}</p>

    <section v-if="searched" class="trace-matches panel">
      <header><div><small>MATCHED ORDERS</small><h3>匹配单据</h3><p>同一段原文可能拆成多张订单；请按金额、期号和时间确认目标。</p></div><b>{{ results.length }} 条</b></header>
      <div v-if="results.length" class="match-grid">
        <button v-for="row in results" :key="row.orderId" type="button" class="match-card" :class="{ active: selected?.order?.orderId === row.orderId }" @click="openDetail(row)">
          <span><b>#{{ row.orderId }}</b><em>{{ market(row.lotteryCode) }} · {{ row.issueNumber }}</em><small>{{ time(row.createdAt) }}</small></span>
          <span class="match-raw">{{ row.rawText }}</span>
          <span class="match-status"><b>{{ row.amount == null ? '金额未知' : `¥${money(row.amount)}` }}</b><small>{{ statusLabel(row.status) }}</small></span>
        </button>
      </div>
      <p v-else class="trace-empty">最近三期未找到匹配的本地在库单据。已删除数据及未形成订单记录的失败任务不在此页重建。</p>
    </section>

    <p v-if="loadingDetail" class="trace-loading panel" role="status">正在读取本地订单来源与记录…</p>

    <template v-if="selected">
      <section class="trace-overview panel">
        <header><div><small>TRACE OVERVIEW · 本地记录</small><h3>订单 #{{ selected.order.orderId }}</h3><p>批次 {{ selected.order.sourceBatchId || '未记录' }} · 同批次 {{ selected.relatedOrders }} 条保留订单</p></div><span class="scope-pill">{{ statusLabel(selected.order.status) }}</span></header>
        <div class="trace-flow">
          <article><i>01</i><small>原始来源</small><b>{{ selected.sourceDescription }}</b><span>{{ selected.evidenceAvailability.sender ? selected.sender : '发送者未采集' }}</span></article>
          <article><i>02</i><small>接收与处理</small><b>{{ selected.tasks?.length ? '本地快捷解析任务' : '无独立处理记录' }}</b><span>微信消息 {{ selected.evidenceAvailability.wechatMessages ? selected.wechatMessages.length : '未采集' }} · 图片 {{ selected.evidenceAvailability.images ? selected.images.length : '未采集' }} · 快捷任务 {{ selected.tasks?.length ?? 0 }}</span></article>
          <article><i>03</i><small>本地保存</small><b>{{ selected.order.amount == null ? '金额未知' : `¥${money(selected.order.amount)}` }}</b><span>{{ time(selected.order.createdAt) }}</span></article>
          <article><i>04</i><small>当前结果</small><b>{{ statusLabel(selected.order.status) }}</b><span>{{ selected.order.settledAt ? `本地状态时间 ${time(selected.order.settledAt)}` : '结算/源平台结果未核验' }}</span></article>
        </div>
        <dl class="trace-fields">
          <div><dt>账户 / 业务员</dt><dd>{{ selected.order.ownerAccount }} / {{ selected.order.salespersonName || '未记录' }}</dd></div>
          <div><dt>原始发送者</dt><dd>{{ selected.evidenceAvailability.sender ? selected.sender : '未采集' }}</dd></div>
          <div><dt>实际创建人</dt><dd>{{ selected.evidenceAvailability.creator ? `${selected.order.creatorName}（${selected.order.creatorAccount}）` : '未采集' }}</dd></div>
          <div><dt>彩种 / 期号</dt><dd>{{ market(selected.order.lotteryCode) }} / {{ selected.order.issueNumber || '未记录' }}</dd></div>
          <div><dt>解析规则版本</dt><dd>{{ selected.evidenceAvailability.ruleSetVersion ? selected.order.ruleSetVersion : '未采集' }}</dd></div>
          <div><dt>明细核对</dt><dd>{{ selected.order.itemCount }} 条 · {{ selected.order.itemAmount == null ? '明细金额未知' : `¥${money(selected.order.itemAmount)}` }} <em v-if="selected.order.itemAmount != null && selected.order.amount != null && Number(selected.order.itemAmount) !== Number(selected.order.amount)">与订单金额不同</em></dd></div>
        </dl>
        <div class="trace-raw-record"><b>数据库保存的订单原文</b><pre>{{ selected.order.rawText || '未记录' }}</pre></div>
      </section>
      <section class="trace-timeline panel">
        <header><div><small>EVIDENCE TIMELINE</small><h3>证据时间线</h3><p>每个节点来自实际留存的本地记录；当前状态没有独立时间时排在最后。</p></div><b>{{ selected.stages.length }} 个节点</b></header>
        <ol><li v-for="(stage, index) in selected.stages" :key="`${stage.code}-${index}`"><span>{{ String(index + 1).padStart(2, '0') }}</span><div><div><strong>{{ stage.title }}</strong><time>{{ stage.occurredAt ? time(stage.occurredAt) : '当前状态 · 时间未记录' }}</time></div><p>{{ stage.detail }}</p><small>依据：{{ stage.evidence }}</small></div></li></ol>
        <p class="trace-boundary">未采集到的来源节点不代表该步骤一定未发生。微信消息、图片识别及已清理订单未接入本地数据源，本页不会重建其历史。</p>
      </section>
    </template>
  </section>
</template>

<style scoped>
.local-order-trace{display:grid;gap:14px;color:#34465d}.panel{background:#fff;border:1px solid #e2e9f0;border-radius:10px;box-shadow:0 5px 18px #16324d08}.trace-hero{display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:20px;padding:20px 22px}.trace-hero small,.trace-matches header small,.trace-overview header small,.trace-timeline header small{display:block;color:#8193a7;font-size:10px;letter-spacing:1.6px}.trace-hero h2,.trace-matches h3,.trace-overview h3,.trace-timeline h3{margin:5px 0;color:#182a40}.trace-hero p,.trace-matches header p,.trace-overview header p,.trace-timeline header p{margin:0;color:#78889a;font-size:12px}.trace-back,.trace-secondary{height:36px;padding:0 12px;background:#fff;border:1px solid #d7e0e9;border-radius:7px;color:#52657a;cursor:pointer}.scope-pill{white-space:nowrap;padding:7px 10px;border:1px solid #dce8f3;border-radius:99px;background:#f6faff;color:#4a6888;font-size:11px}.trace-search{padding:18px;display:grid;gap:14px}.trace-selects{display:grid;grid-template-columns:repeat(2,minmax(180px,1fr));gap:14px}.trace-search label{display:grid;gap:6px;color:#65768a;font-size:12px}.trace-search select,.trace-search textarea{width:100%;border:1px solid #dbe4ed;border-radius:7px;background:#fff;color:#2b3c50;font:inherit}.trace-search select{height:38px;padding:0 10px}.trace-search textarea{padding:10px;resize:vertical;min-height:90px}.trace-search textarea::placeholder{color:#9ba8b6}.trace-actions{display:flex;justify-content:space-between;align-items:center;gap:12px;color:#8593a1;font-size:11px}.trace-actions>div{display:flex;gap:8px}.trace-actions button[type=submit]{height:36px;padding:0 17px;border:0;border-radius:7px;background:#245d95;color:white;cursor:pointer}.trace-actions button:disabled{opacity:.55;cursor:not-allowed}.trace-error{padding:11px 14px;border:1px solid #f0cac5;border-radius:7px;background:#fff7f6;color:#a53e36;font-size:12px}.trace-empty,.trace-loading{padding:16px;color:#74859a;font-size:12px}.trace-matches,.trace-overview,.trace-timeline{overflow:hidden}.trace-matches>header,.trace-overview>header,.trace-timeline>header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;padding:17px 19px;border-bottom:1px solid #edf1f5}.trace-matches>header>b,.trace-timeline>header>b{color:#61758c;font-size:12px}.match-grid{display:grid}.match-card{width:100%;display:grid;grid-template-columns:minmax(190px,1fr) minmax(240px,2.5fr) minmax(120px,.7fr);align-items:center;gap:15px;padding:12px 18px;border:0;border-bottom:1px solid #edf1f5;background:#fff;text-align:left;color:#40536a;cursor:pointer}.match-card:hover,.match-card.active{background:#f3f8fe}.match-card>span:first-child{display:grid;gap:4px}.match-card b{font-size:12px}.match-card em,.match-card small{color:#78899d;font-size:11px;font-style:normal}.match-raw{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:12px}.match-status{text-align:right;display:grid;gap:4px}.trace-flow{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;padding:16px 18px}.trace-flow article{display:flex;flex-direction:column;gap:7px;padding:13px;border:1px solid #edf1f5;border-radius:8px;background:#fafbfd;min-width:0}.trace-flow i{color:#6a88a5;font-size:11px;font-style:normal}.trace-flow small,.trace-fields dt{color:#8391a0;font-size:11px}.trace-flow b{font-size:12px;color:#374b62}.trace-flow span{color:#8190a0;font-size:11px;line-height:1.5}.trace-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:0;margin:0 18px 14px;border:1px solid #edf1f5;border-radius:8px}.trace-fields div{padding:12px;border-bottom:1px solid #edf1f5}.trace-fields dt{margin-bottom:5px}.trace-fields dd{margin:0;color:#40536a;font-size:12px;word-break:break-word}.trace-fields em{color:#a24b34;font-style:normal}.trace-raw-record{padding:0 18px 17px}.trace-raw-record>b{font-size:12px;color:#66798e}.trace-raw-record pre{white-space:pre-wrap;overflow-wrap:anywhere;margin:8px 0 0;padding:12px;border-radius:7px;background:#f6f8fa;color:#33465c;font:12px/1.7 ui-monospace,Consolas,monospace}.trace-timeline ol{list-style:none;margin:0;padding:18px 22px}.trace-timeline li{display:grid;grid-template-columns:34px 1fr;gap:12px;padding-bottom:18px;position:relative}.trace-timeline li:not(:last-child):after{content:'';position:absolute;left:15px;top:29px;bottom:0;border-left:1px solid #dce5ed}.trace-timeline li>span{width:30px;height:30px;display:grid;place-items:center;border:1px solid #dbe6ef;border-radius:50%;background:#f7faff;color:#47739a;font-size:10px;z-index:1}.trace-timeline li>div>div{display:flex;justify-content:space-between;gap:10px;align-items:center}.trace-timeline li strong{font-size:12px}.trace-timeline time,.trace-timeline li small{color:#8493a2;font-size:10px}.trace-timeline li p{margin:6px 0;color:#566b81;font-size:11px}.trace-boundary{margin:0 19px 18px;padding:11px 13px;background:#f6f8fb;border-radius:7px;color:#7b8999;font-size:11px;line-height:1.6}
@media(max-width:760px){.trace-hero{grid-template-columns:1fr;gap:12px;padding:16px}.trace-hero .scope-pill{justify-self:start}.trace-selects{grid-template-columns:1fr}.trace-actions{align-items:flex-start;flex-direction:column}.trace-actions>div{width:100%;justify-content:flex-end}.match-card{grid-template-columns:1fr auto;gap:7px}.match-raw{grid-column:1/-1;grid-row:2;white-space:normal;line-height:1.5}.match-status{grid-column:2;grid-row:1}.trace-flow{grid-template-columns:1fr 1fr;padding:12px}.trace-fields{grid-template-columns:1fr 1fr;margin:0 12px 12px}.trace-fields div{padding:9px}.trace-timeline>header,.trace-overview>header{padding:14px}.trace-timeline ol{padding:14px}.trace-timeline li>div>div{align-items:flex-start;flex-direction:column;gap:4px}}
</style>
