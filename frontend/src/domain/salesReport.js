export const salesReportColumns = Object.freeze([
  { key: 'amount', label: '投注金额' },
  { key: 'rebate', label: '退水金额' },
  { key: 'win', label: '中奖金额' },
  { key: 'settlement', label: '结算盈亏' }
])
const metrics = salesReportColumns.map(column => column.key)
const invalidReport = () => new Error('业务员统计数据不完整，请刷新重试')
const object = value => value !== null && typeof value === 'object' && !Array.isArray(value)
const own = (value, key) => Object.prototype.hasOwnProperty.call(value, key)

export function shanghaiReportDate(now = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Shanghai', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now)
  const value = type => parts.find(part => part.type === type).value
  return `${value('year')}-${value('month')}-${value('day')}`
}

function validDate(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false
  const date = new Date(`${value}T00:00:00.000Z`)
  return Number.isFinite(date.valueOf()) && date.toISOString().slice(0, 10) === value
}

function readMoney(value) {
  if (value === null) return null
  if (typeof value !== 'number' && !(typeof value === 'string' && /^-?\d+(?:\.\d+)?$/.test(value))) throw invalidReport()
  const number = Number(value)
  if (!Number.isFinite(number) || Math.abs(number) > Number.MAX_SAFE_INTEGER) throw invalidReport()
  return number
}

function readMetrics(row) {
  if (!object(row) || metrics.some(key => !own(row, key))) throw invalidReport()
  return Object.fromEntries(metrics.map(key => [key, readMoney(row[key])]))
}

export function validateSalesReport(payload, requestedDate) {
  if (!object(payload) || !validDate(payload.date) || !Array.isArray(payload.rows) || !object(payload.summary)) throw invalidReport()
  if (requestedDate && payload.date !== requestedDate) throw new Error('统计日期不一致，请刷新重试')
  const seen = new Set()
  const rows = payload.rows.map(row => {
    if (!object(row) || !own(row, 'salespersonId') || typeof row.salesperson !== 'string' || !row.salesperson.trim()) throw invalidReport()
    const id = row.salespersonId
    if (id !== null && !(typeof id === 'string' && id.trim()) && !(typeof id === 'number' && Number.isSafeInteger(id) && id >= 0)) throw invalidReport()
    const key = id === null ? 'manager' : String(id).trim()
    if (seen.has(key)) throw invalidReport()
    seen.add(key)
    return { salespersonId: id, salesperson: row.salesperson, ...readMetrics(row) }
  })
  return { date: payload.date, summary: readMetrics(payload.summary), rows }
}

export function sortSalesReportRows(rows, key = null, direction = 'desc') {
  if (!key) return [...rows]
  if (!metrics.includes(key) || !['asc', 'desc'].includes(direction)) throw new Error('无效的统计排序')
  const multiplier = direction === 'desc' ? -1 : 1
  return rows.map((row, index) => ({ row, index })).sort((a, b) => {
    const left = a.row[key], right = b.row[key]
    if (left === null) return right === null ? a.index - b.index : 1
    if (right === null) return -1
    return (left - right) * multiplier || a.index - b.index
  }).map(item => item.row)
}

export function formatSalesReportMoney(value) {
  if (value === null || value === undefined || !Number.isFinite(value)) return '—'
  return value.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

export function salesReportSettlementTone(value) {
  return value === null || value === undefined ? 'unknown' : value >= 0 ? 'positive' : 'negative'
}
