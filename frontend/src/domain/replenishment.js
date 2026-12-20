// Published client evidence: HomeView-9y-hh3Ar.js, SHA-256
// 8c062aa9e7a12ae205888735bbf427f056672fd3d054ca933e637dee9da38c32.
// je@2966, Me@3235, Ne@3311, Fe@4528 (UTF-16 offsets).
// See docs/evidence/dashboard-contract-audit.json. These are proposal formulas;
// projectedProfitLoss is supplied by the backend, never derived or defaulted here.

function numeric(value, label, { minimum = -Number.MAX_SAFE_INTEGER, exclusive = false } = {}) {
  if ((typeof value !== 'number' && typeof value !== 'string') || (typeof value === 'string' && value.trim() === '')) {
    throw new Error(`${label}缺失或格式无效`)
  }
  const result = Number(value)
  if (!Number.isFinite(result) || Math.abs(result) > Number.MAX_SAFE_INTEGER || (exclusive ? result <= minimum : result < minimum)) {
    throw new Error(`${label}数值无效或超出可精确计算范围`)
  }
  return result
}

function numberValue(value) {
  const number = numeric(value, '号码', { minimum: 1 })
  if (!Number.isInteger(number) || number > 49) throw new Error('号码只支持 01–49 的整数')
  return number
}

function normalizeRows(rows, requireProfitLoss = false) {
  if (!Array.isArray(rows) || !rows.length) throw new Error('没有可计算的号码数据')
  const seen = new Set()
  const normalized = rows.map(row => {
    if (!row || typeof row !== 'object') throw new Error('号码数据格式无效')
    const number = numberValue(row.number)
    if (seen.has(number)) throw new Error('号码数据重复，请刷新后重新计算')
    seen.add(number)
    const result = {
      number,
      amount: numeric(row.amount, '金额', { minimum: 0 }),
      replenishmentAmount: numeric(row.replenishmentAmount, '已补货金额', { minimum: 0 })
    }
    if (requireProfitLoss) result.projectedProfitLoss = numeric(row.projectedProfitLoss, '预计输赢')
    return result
  }).sort((left, right) => left.number - right.number)
  if (requireProfitLoss && normalized.length !== 49) throw new Error('最大亏损计算需要完整的 49 个号码数据')
  return normalized
}

function requestParameters(value, odds, label) {
  return {
    value: numeric(value, label, { minimum: 0, exclusive: true }),
    odds: numeric(odds, '补货赔率', { minimum: 1, exclusive: true })
  }
}

function finishPlan(rows, amounts, parameters, mode) {
  let total = 0
  const items = []
  amounts.forEach((amount, index) => {
    if (!Number.isSafeInteger(amount) || amount < 0) throw new Error('补货金额超出可精确计算范围')
    if (!amount) return
    total += amount
    if (!Number.isSafeInteger(total)) throw new Error('补货总金额超出可精确计算范围')
    items.push({ number: rows[index].number, amount })
  })
  return { items, total, odds: parameters.odds, mode, value: parameters.value }
}

export function parseNumbers(text) {
  if (typeof text !== 'string') throw new Error('号码文本格式无效')
  // Matches the source picker: extract digit tokens; punctuation is a separator.
  // This is deliberately distinct from validating a numeric amount or row number.
  const tokens = text.match(/\d+/g) || []
  const invalid = [...new Set(tokens.filter(token => {
    const value = Number(token)
    return !Number.isInteger(value) || value < 1 || value > 49
  }))]
  const invalidSet = new Set(invalid)
  const numbers = [...new Set(tokens.filter(token => !invalidSet.has(token)).map(Number))].sort((a, b) => a - b)
  return { numbers, invalid }
}

export function netHolding(amount, replenishment) {
  return Math.max(0, numeric(amount, '金额', { minimum: 0 }) - numeric(replenishment, '已补货金额', { minimum: 0 }))
}

export function planAverage(rows, target, odds, selectedNumbers = null) {
  const normalized = normalizeRows(rows)
  const parameters = requestParameters(target, odds, '保留金额')
  let selection = null
  if (selectedNumbers !== null) {
    if (!Array.isArray(selectedNumbers) || !selectedNumbers.length) throw new Error('请至少选择一个 01–49 号码')
    selection = new Set(selectedNumbers.map(numberValue))
    if (selection.size !== selectedNumbers.length) throw new Error('选择的号码不能重复')
    const available = new Set(normalized.map(row => row.number))
    if ([...selection].some(number => !available.has(number))) throw new Error('所选号码的数据缺失，请刷新后重新计算')
  }
  const amounts = normalized.map(row => selection && !selection.has(row.number)
    ? 0
    : Math.max(0, Math.round(netHolding(row.amount, row.replenishmentAmount) - parameters.value)))
  return finishPlan(normalized, amounts, parameters, selection ? 'NUMBERS' : 'AVERAGE')
}

export function planMaxLoss(rows, maxLoss, odds) {
  const normalized = normalizeRows(rows, true)
  const parameters = requestParameters(maxLoss, odds, '最大亏损')
  const profits = normalized.map(row => row.projectedProfitLoss)
  let total = 0
  // Source Ne solves all outcomes together: every proposed hedge increases total
  // cost, so computing each number once would understate the required hedge.
  for (let iteration = 0; iteration < 10000; iteration++) {
    const amounts = profits.map(profit => Math.max(0, Math.ceil((total - parameters.value - profit - 1e-8) / parameters.odds)))
    const nextTotal = amounts.reduce((sum, amount) => sum + amount, 0)
    if (!Number.isSafeInteger(nextTotal)) throw new Error('补货金额超出可精确计算范围')
    if (nextTotal === total) return finishPlan(normalized, amounts, parameters, 'MAX_LOSS')
    const active = profits.filter(profit => total - parameters.value - profit > 1e-8)
    if (active.length >= parameters.odds && active.reduce((sum, profit) => sum + total - parameters.value - profit, 0) > total * parameters.odds + 1e-8) {
      throw new Error('当前赔率无法让全部号码达到最大亏损目标，请调整目标')
    }
    total = nextTotal
  }
  throw new Error('补货计算未收敛，请调整最大亏损或赔率后重试')
}

export function formatPlan(lotteryCode, items) {
  const lottery = lotteryCode === 'MACAU' ? '澳门' : ['HONGKONG', 'HONG_KONG'].includes(lotteryCode) ? '香港' : null
  if (!lottery) throw new Error('彩种无效')
  if (!Array.isArray(items)) throw new Error('补货方案格式无效')
  const seen = new Set()
  return items.map(item => {
    if (!item || typeof item !== 'object') throw new Error('补货方案格式无效')
    const number = numberValue(item.number)
    if (seen.has(number)) throw new Error('补货号码不能重复')
    seen.add(number)
    const amount = numeric(item.amount, '补货金额', { minimum: 0, exclusive: true })
      .toLocaleString('zh-CN', { useGrouping: false, maximumFractionDigits: 2 })
    return `${lottery}\t${String(number).padStart(2, '0')}\t${amount}${amount.includes('.') ? '元' : ''}`
  }).join('\n')
}
