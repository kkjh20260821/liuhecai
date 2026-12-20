// Display aliases do not change the persisted ledger status or unknown money.
export function orderStatus(row) { return row.displayStatus || (row.status === 'RECORDED' ? 'PENDING' : row.status) }
export function orderValue(row, field) {
  if (Object.hasOwn(row, field)) return row[field]
  return row[({ amount: 'totalAmount', salesperson: 'salespersonName', rebate: 'rebateAmount', win: 'winAmount', settlement: 'settlementAmount' })[field]] ?? null
}
export function rowMoney(value, compact = false) {
  if (value == null || value === '' || !Number.isFinite(Number(value))) return '—'
  return compact ? String(Number(Number(value).toFixed(2))) : Number(value).toLocaleString('zh-CN', { maximumFractionDigits: 2 })
}
export function summaryMoney(value) { return value == null || value === '' || !Number.isFinite(Number(value)) ? '—' : Number(value).toFixed(2) }
export function orderTime(value, compact = false) {
  if (!value) return '—'
  // Local ledger legacy timestamps are Shanghai wall time. Explicit offsets remain authoritative.
  const text = String(value), date = new Date(/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d$/.test(text) ? text.replace(' ', 'T') + '+08:00' : text)
  if (!Number.isFinite(date.getTime())) return '—'
  return date.toLocaleTimeString('zh-CN', { hour12: false, ...(compact ? {} : { timeZone: 'Asia/Shanghai' }) })
}
export function salesRaw(row) {
  const raw = row.rawText ?? row.selectionText ?? '', names = { special: '特码', normal: '平码', tail: '平特尾', zhengxiao: '平特肖' }
  const matches = [...raw.matchAll(/#\d+\.\s*(special|normal|tail|zhengxiao)\s+([^\s]+)\s+([0-9]+(?:\.[0-9]{1,2})?)元/gi)]
  if (matches.length) return '手动投注： ' + matches.map((m,index) => {
    const type = m[1].toLowerCase(), selection = ['special', 'normal'].includes(type) ? m[2].padStart(2, '0') : m[2]
    return `#${index+1} ${names[type]} ${selection}，${m[3]}元`
  }).join('； ')
  return raw.replace(/\b(special|normal|tail|zhengxiao)\b/gi, word => names[word.toLowerCase()])
}
