const dateFormat = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Shanghai' })
const expiryFormat = new Intl.DateTimeFormat('zh-CN', { month: '2-digit', day: '2-digit', timeZone: 'Asia/Shanghai' })
function date(value) {
  if (value === null || value === undefined || value === '') return null
  const result = new Date(typeof value === 'number' && value < 1e12 ? value * 1000 : value)
  return Number.isNaN(result.getTime()) ? null : result
}
export const accountDateTime = value => date(value) ? dateFormat.format(date(value)) : '—'
export const accountExpiry = value => date(value) ? expiryFormat.format(date(value)) : '—'
export function accountNumber(value) { return value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)) ? Number(value).toLocaleString('zh-CN') : '—' }
export function accountMoney(value) { return value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value)) ? Number(value).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—' }
export const subscriptionStatus = value => ({ PAID: '生效中', TRIAL: '试用中', EXPIRED: '已过期', DEMO: '本地演示' })[value] || '未开通'
export const paymentStatus = row => row.simulated && row.status === 'SUCCESS' ? '演示成功' : ({ SUCCESS: '支付成功', PENDING: '处理中', FAILED: '支付失败', CANCELLED: '已取消', REFUNDED: '已退款' })[row.status] || '待核对'
