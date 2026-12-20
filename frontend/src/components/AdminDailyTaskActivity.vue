<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api } from '../api'

const emit = defineEmits(['back'])
const timezone = 'Asia/Shanghai'
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
const day = ref(today())
const region = ref('ALL')
const interval = ref(60)
const data = ref(null)
const selectedStart = ref(null)
const loading = ref(false)
const error = ref('')
let sequence = 0
let activeController = null

const maxTasks = computed(() => Math.max(1, ...(data.value?.buckets || []).map(bucket => bucket.taskCount || 0)))
const selectedBucket = computed(() => data.value?.buckets?.find(bucket => bucket.start === selectedStart.value) || null)
const successful = computed(() => Number(data.value?.summary?.statusCounts?.SUCCESS || 0))
const failed = computed(() => Number(data.value?.summary?.statusCounts?.FAILED || 0))
const activeTasks = computed(() => ['PENDING', 'PROCESSING', 'PREVIEW'].reduce((sum, key) => sum + Number(data.value?.summary?.statusCounts?.[key] || 0), 0))

function timeAt(minute) {
  const h = Math.floor(minute / 60), m = minute % 60
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`
}
function percentile(value) { return value == null ? '—' : `${(Number(value) / 1000).toFixed(3)} 秒` }
function statusText(key) { return ({ SUCCESS: '任务成功', FAILED: '任务失败', PENDING: '待处理', PROCESSING: '处理中', PREVIEW: '预览阶段', OTHER: '其他状态' })[key] || key }
function count(bucket, key) { return Number(bucket?.statusCounts?.[key] || 0) }

function validResponse(result) {
  return result && result.scope?.source === 'local quick-task records' && result.scope.readOnly === true
    && result.filter?.day === day.value && result.filter?.region === region.value && Number(result.filter?.intervalMinutes) === Number(interval.value)
    && Array.isArray(result.buckets) && Array.isArray(result.hourly) && Array.isArray(result.accounts)
    && result.summary && Number.isInteger(result.summary.taskCount) && typeof result.available === 'boolean' && result.coverage && result.coverage.partial === true
    && result.scope.regionAttribution && ['MACAU', 'HONG_KONG', 'UNKNOWN', 'MIXED'].every(key => Number.isInteger(result.scope.regionAttribution[key]))
}

async function refresh() {
  const requestId = ++sequence
  activeController?.abort()
  const controller = new AbortController()
  activeController = controller
  loading.value = true; error.value = ''; data.value = null; selectedStart.value = null
  const query = new URLSearchParams({ day: day.value, region: region.value, interval: String(interval.value) })
  try {
    const result = await api.get(`/api/admin/order-statistics/local-task-activity?${query}`, { signal: controller.signal })
    if (requestId !== sequence || controller.signal.aborted) return
    if (!validResponse(result)) throw new Error('每日统计响应格式无效，未将其解释为空数据')
    data.value = result
    selectedStart.value = result.buckets?.[0]?.start ?? null
  } catch (e) {
    if (requestId === sequence && !controller.signal.aborted) error.value = e instanceof Error ? e.message : '读取每日任务统计失败'
  } finally {
    if (requestId === sequence) loading.value = false
  }
}

onMounted(refresh)
onBeforeUnmount(() => { sequence++; activeController?.abort() })
</script>

<template>
  <section class="local-daily-activity">
    <header class="daily-hero panel">
      <button class="daily-back" type="button" @click="emit('back')">← 返回订单统计</button>
      <div><small>DAILY ANALYTICS</small><h2>每日统计</h2><p>查看本地快捷录单任务随时间的提交与处理状态。</p></div>
      <span class="local-scope">本地数据 · 不含微信消息</span>
    </header>

    <section class="daily-controls panel" aria-label="每日统计筛选">
      <label>统计日期<input v-model="day" type="date" :max="today()" @change="refresh" /></label>
      <label>彩种<select v-model="region" @change="refresh"><option value="ALL">全部彩种</option><option value="MACAU">澳门</option><option value="HONG_KONG">香港</option></select></label>
      <div class="interval-control"><span>分组间隔</span><div><button v-for="value in [60, 30, 10]" :key="value" type="button" :aria-pressed="interval === value" :class="{ active: interval === value }" @click="interval = value; refresh()">{{ value === 60 ? '每小时' : `每${value}分钟` }}</button></div></div>
      <button class="daily-refresh" type="button" :disabled="loading" @click="refresh">{{ loading ? '正在读取…' : '重新读取' }}</button>
    </section>

    <p v-if="error" class="daily-error" role="alert">{{ error }}</p>
    <div v-else-if="loading" class="daily-state panel" role="status">正在读取本地快捷录单任务…</div>
    <template v-else-if="data">
      <section class="data-boundary panel">
        <b>统计范围：本地快捷录单任务</b>
        <span>{{ data.coverage.from ? `${data.coverage.from} 至 ${data.coverage.to}` : '所选日期没有可展示的本地任务记录' }}</span>
        <small>当前只读留存记录；全天覆盖不完整，不能代表服务器接收消息总量或源站解析表现。</small>
        <small>地区归属（当日全部任务）：澳门 {{ data.scope.regionAttribution.MACAU || 0 }} · 香港 {{ data.scope.regionAttribution.HONG_KONG || 0 }} · 未归类 {{ data.scope.regionAttribution.UNKNOWN || 0 }} · 跨彩种 {{ data.scope.regionAttribution.MIXED || 0 }}</small>
        <small v-if="region !== 'ALL'">地区筛选仅纳入可由关联订单证明的单一彩种任务；未归类及跨彩种任务仅在“全部彩种”范围内展示。</small>
      </section>

      <template v-if="data.available">
        <section class="daily-summary">
          <article class="panel"><span>本地任务</span><strong>{{ data.summary.taskCount }}</strong><small>快捷录单提交数，不按拆分订单计数</small></article>
          <article class="panel"><span>任务成功</span><strong>{{ successful }}</strong><small>本地任务状态为 SUCCESS</small></article>
          <article class="panel"><span>任务失败</span><strong>{{ failed }}</strong><small>只统计已留存的失败回执</small></article>
          <article class="panel"><span>未完成任务</span><strong>{{ activeTasks }}</strong><small>排队、处理中或预览阶段</small></article>
          <article class="panel"><span>解析执行 P95</span><strong>{{ percentile(data.summary.parseDurationP95Ms) }}</strong><small>{{ data.summary.parseDurationSampleCount }} 条本地解析耗时样本；未采集不按零处理</small></article>
        </section>

        <section class="daily-chart panel">
          <header><div><small>LOCAL TASK ACTIVITY</small><h3>任务提交时段</h3><p>每个柱表示该时段内持久化的快捷录单任务数量，不代表消息接收量。</p></div><span>{{ data.filter.day }} · {{ data.filter.region === 'ALL' ? '全部彩种' : data.filter.region === 'MACAU' ? '澳门' : '香港' }}</span></header>
          <div class="bar-chart" role="img" :aria-label="`${data.buckets.length} 个本地任务时段`">
            <button v-for="bucket in data.buckets" :key="bucket.start" type="button" class="bar-column" :class="{ selected: bucket.start === selectedStart }" :title="`${timeAt(bucket.start)}–${timeAt(bucket.end)}：${bucket.taskCount} 个本地任务`" @click="selectedStart = bucket.start">
              <span class="bar-count">{{ bucket.taskCount }}</span><i :style="{ height: `${Math.max(3, bucket.taskCount / maxTasks * 100)}%` }"></i><small>{{ timeAt(bucket.start) }}</small>
            </button>
          </div>
          <p v-if="!data.buckets.length" class="daily-empty">没有可绘制的本地任务时段；这不代表外部消息量为零。</p>
        </section>

        <div class="daily-grid">
          <section class="hourly-panel panel">
            <header><div><small>HOURLY ACTIVITY</small><h3>小时任务分布</h3></div><span>只展示有留存任务的小时</span></header>
            <div class="hour-grid"><button v-for="bucket in data.hourly" :key="bucket.start" type="button" :class="{ selected: Math.floor(selectedStart / 60) === Math.floor(bucket.start / 60) }" :style="{ '--strength': `${Math.min(0.85, 0.12 + bucket.taskCount / maxTasks * 0.7)}` }" :title="`${timeAt(bucket.start)}：${bucket.taskCount} 个任务`" @click="selectedStart = data.buckets.find(row => Math.floor(row.start / 60) === Math.floor(bucket.start / 60))?.start ?? null"><small>{{ timeAt(bucket.start) }}</small><b>{{ bucket.taskCount }}</b></button></div>
            <p class="daily-footnote">未保存原文、聊天内容或图片。空档期不用于推断未接入数据源的消息数量。</p>
          </section>
          <section class="account-panel panel">
            <header><div><small>ACCOUNT BREAKDOWN</small><h3>账户任务量</h3></div><span>{{ data.accounts.length }} 个账户</span></header>
            <div v-if="data.accounts.length" class="account-list"><div v-for="(account, index) in data.accounts" :key="account.ownerId"><span>{{ index + 1 }}</span><b>{{ account.name }}</b><i :style="{ width: `${account.taskCount / Math.max(1, data.accounts[0]?.taskCount || 1) * 100}%` }"></i><strong>{{ account.taskCount }}</strong></div></div>
            <p v-else class="daily-empty">暂无账户汇总</p>
            <p class="daily-footnote">按账户的本地任务数排序；不展示原文或客户聊天内容。</p>
          </section>
        </div>

        <section class="daily-table panel">
          <header><div><small>INTERVAL DETAILS</small><h3>分时明细</h3></div><span>{{ data.buckets.length }} 个时段 · 每段 {{ data.filter.intervalMinutes }} 分钟</span></header>
          <div class="table-scroll"><table><thead><tr><th>时段</th><th>任务总数</th><th>成功</th><th>失败</th><th>待处理</th><th>处理中</th><th>预览阶段</th><th>其他</th><th>解析 P95</th></tr></thead><tbody>
            <tr v-for="bucket in data.buckets" :key="bucket.start" :class="{ selected: bucket.start === selectedStart }" @click="selectedStart = bucket.start"><td><button type="button" @click.stop="selectedStart = bucket.start">{{ timeAt(bucket.start) }}–{{ timeAt(bucket.end) }}</button></td><td>{{ bucket.taskCount }}</td><td>{{ count(bucket, 'SUCCESS') }}</td><td>{{ count(bucket, 'FAILED') }}</td><td>{{ count(bucket, 'PENDING') }}</td><td>{{ count(bucket, 'PROCESSING') }}</td><td>{{ count(bucket, 'PREVIEW') }}</td><td>{{ count(bucket, 'OTHER') }}</td><td>{{ percentile(bucket.parseDurationP95Ms) }}</td></tr>
          </tbody></table></div>
          <aside v-if="selectedBucket" class="selected-period"><b>所选时段 {{ timeAt(selectedBucket.start) }}–{{ timeAt(selectedBucket.end) }} · {{ selectedBucket.taskCount }} 个任务</b><span>P50 / P95 / P99 解析执行耗时：{{ percentile(selectedBucket.parseDurationP50Ms) }} / {{ percentile(selectedBucket.parseDurationP95Ms) }} / {{ percentile(selectedBucket.parseDurationP99Ms) }}（{{ selectedBucket.parseDurationSampleCount }} 个真实本地样本）</span></aside>
        </section>
      </template>
      <section v-else class="daily-state panel"><b>没有匹配的本地快捷录单任务</b><span>这不代表服务器未收到消息，也不代表所选日期整体没有业务活动。</span></section>

      <details class="daily-definitions panel"><summary>统计口径与数据范围</summary><p v-for="note in data.notes" :key="note">{{ note }}</p></details>
    </template>
  </section>
</template>

<style scoped>
.local-daily-activity{display:grid;gap:14px;color:#35475d}.panel{background:#fff;border:1px solid #e2e9f0;border-radius:10px;box-shadow:0 5px 18px #16324d08}.daily-hero{display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:20px;padding:20px 22px}.daily-hero small,.daily-chart header small,.hourly-panel header small,.account-panel header small,.daily-table header small{display:block;color:#8193a7;font-size:10px;letter-spacing:1.5px}.daily-hero h2,.daily-chart h3,.hourly-panel h3,.account-panel h3,.daily-table h3{margin:5px 0;color:#182a40}.daily-hero p,.daily-chart header p{margin:0;color:#78889a;font-size:12px}.daily-back{height:36px;padding:0 12px;background:#fff;border:1px solid #d7e0e9;border-radius:7px;color:#52657a;cursor:pointer}.local-scope{white-space:nowrap;padding:7px 10px;border:1px solid #dce8f3;border-radius:99px;background:#f6faff;color:#4a6888;font-size:11px}.daily-controls{display:flex;align-items:flex-end;gap:12px;flex-wrap:wrap;padding:14px}.daily-controls label,.interval-control{display:flex;flex-direction:column;gap:6px;color:#687a8e;font-size:11px}.daily-controls input,.daily-controls select{height:36px;padding:0 9px;border:1px solid #dbe4ed;border-radius:7px;background:#fff;color:#33465c;font:inherit}.interval-control>div{display:flex;gap:5px}.interval-control button,.daily-refresh{height:36px;padding:0 11px;border:1px solid #d8e2ec;border-radius:7px;background:#fff;color:#546a82;cursor:pointer}.interval-control button[aria-pressed=true]{border-color:#6996c5;background:#f0f6fd;color:#255b8b}.daily-refresh{margin-left:auto;background:#265d93;color:#fff;border-color:#265d93}.daily-refresh:disabled{opacity:.55;cursor:not-allowed}.daily-error,.daily-state{padding:15px 17px;color:#9d4e40;font-size:12px}.daily-state{display:grid;gap:7px;color:#65768b}.daily-state span{color:#8795a3}.data-boundary{display:grid;gap:5px;padding:12px 15px;background:#f5f9fd;color:#52708e;font-size:11px}.data-boundary small{color:#7f8e9d}.daily-summary{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px}.daily-summary article{display:flex;flex-direction:column;gap:5px;padding:14px}.daily-summary span{color:#728398;font-size:11px}.daily-summary strong{color:#203954;font-size:23px}.daily-summary small{color:#8a97a5;font-size:10px;line-height:1.5}.daily-chart,.hourly-panel,.account-panel,.daily-table{overflow:hidden}.daily-chart>header,.hourly-panel>header,.account-panel>header,.daily-table>header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:16px 18px;border-bottom:1px solid #edf1f5}.daily-chart>header>span,.hourly-panel>header>span,.account-panel>header>span,.daily-table>header>span{color:#8392a1;font-size:10px}.bar-chart{display:flex;align-items:stretch;gap:4px;min-height:180px;padding:16px 18px 12px;overflow:auto hidden}.bar-column{position:relative;flex:1 0 30px;min-width:30px;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:5px;padding:0 2px;border:0;background:transparent;color:#78899b;cursor:pointer}.bar-column i{display:block;width:min(20px,80%);min-height:3px;border-radius:4px 4px 0 0;background:linear-gradient(180deg,#558ce0,#88b4ec)}.bar-column small,.bar-count{font-size:9px}.bar-column.selected i{background:linear-gradient(180deg,#1f69b4,#60a2df)}.bar-column.selected small{color:#245d95;font-weight:700}.bar-count{color:#627991}.daily-empty{padding:16px;color:#8794a2;font-size:11px}.daily-grid{display:grid;grid-template-columns:1.2fr 1fr;gap:14px}.hour-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(76px,1fr));gap:7px;padding:14px}.hour-grid button{display:grid;gap:7px;padding:10px;border:1px solid #e1e8f0;border-radius:7px;background:rgba(68,127,201,var(--strength));color:#334d69;text-align:left;cursor:pointer}.hour-grid button.selected{outline:2px solid #3674b7}.hour-grid small{font-size:10px}.hour-grid b{font-size:15px}.account-list{display:grid;gap:9px;padding:15px 17px}.account-list>div{display:grid;grid-template-columns:22px minmax(80px,1fr) minmax(40px,1fr) 32px;align-items:center;gap:9px;font-size:11px}.account-list>div>span{color:#99a5b2}.account-list>div>b{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#4d6279}.account-list>div>i{height:6px;border-radius:9px;background:#6c9bd0}.account-list strong{text-align:right;color:#425d78}.daily-footnote{margin:0;padding:0 16px 14px;color:#8794a2;font-size:10px;line-height:1.5}.table-scroll{overflow:auto}.daily-table table{width:100%;min-width:820px;border-collapse:collapse}.daily-table th,.daily-table td{padding:10px 12px;border-bottom:1px solid #edf1f5;text-align:right;white-space:nowrap;font-size:11px;color:#596d83}.daily-table th{background:#f7f9fb;color:#78889a;font-size:10px}.daily-table th:first-child,.daily-table td:first-child{text-align:left}.daily-table tbody tr{cursor:pointer}.daily-table tbody tr:hover,.daily-table tbody tr.selected{background:#f2f7fc}.daily-table td button{padding:0;border:0;background:transparent;color:#2f5f91;font:inherit;cursor:pointer}.selected-period{display:grid;gap:5px;padding:12px 16px;background:#f8fafc;color:#536b83;font-size:11px}.selected-period span{color:#8794a2}.daily-definitions{padding:12px 15px;color:#6f8093;font-size:11px}.daily-definitions summary{color:#526980;cursor:pointer;font-weight:600}.daily-definitions p{margin:8px 0 0;line-height:1.6}
@media(max-width:850px){.daily-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.daily-grid{grid-template-columns:1fr}.daily-hero{grid-template-columns:1fr;gap:12px}.daily-hero .local-scope{justify-self:start}.daily-refresh{margin-left:0}.daily-controls label{min-width:130px;flex:1}.daily-controls input,.daily-controls select{width:100%}}
</style>
