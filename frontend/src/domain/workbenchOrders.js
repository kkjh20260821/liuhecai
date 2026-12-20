import { orderValue } from './orderDisplay.js'

const fields = ['disputedRowIds', 'disputedRecognizedAmounts', 'disputedRecognizedRebates']
const fail = () => { throw new Error('争议单显示数据不完整，请刷新后重试') }
const dictionary = value => value !== null && typeof value === 'object' && !Array.isArray(value)
function moneyOverride(map, id, fallback) {
  if (!Object.hasOwn(map, String(id)) || map[String(id)] == null) return fallback
  const value = map[String(id)]
  if (!['string', 'number'].includes(typeof value) || !/^\d{1,12}(?:\.\d{1,2})?$/.test(String(value))) fail()
  return value
}

/** Published workbench display metadata never replaces persisted financial fields. */
export function workbenchOrders(page) {
  return workbenchRows(page?.items, page)
}

export function workbenchRows(rows, metadata = {}) {
  if (!Array.isArray(rows)) fail()
  if (!fields.some(field => Object.hasOwn(metadata, field))) return rows
  const ids = metadata.disputedRowIds ?? [], amounts = metadata.disputedRecognizedAmounts ?? {}, rebates = metadata.disputedRecognizedRebates ?? {}
  if (!Array.isArray(ids) || ids.some(id => !['string', 'number'].includes(typeof id)) || !dictionary(amounts) || !dictionary(rebates)) fail()
  return rows.map(row => ({ ...row,
    accountedAmount: orderValue(row, 'amount'),
    accountedRebate: orderValue(row, 'rebate'),
    amount: moneyOverride(amounts, row.id, orderValue(row, 'amount')),
    rebate: moneyOverride(rebates, row.id, orderValue(row, 'rebate')),
    disputed: ids.includes(row.id)
  }))
}
