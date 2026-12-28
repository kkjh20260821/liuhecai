export const auditActions = Object.freeze({
  MEMBER_CREATED_BY_ADMIN: '管理员添加会员', MEMBER_INVITED: '邀请代理', MEMBER_DISPLAY_NAME_CHANGED: '修改会员姓名', MEMBER_WALLET_RECHARGED: '会员上分',
  MEMBER_WALLET_DEBITED: '会员下分', MEMBER_MEMBERSHIP_CHANGED: '调整会员套餐', MEMBER_EXPIRY_EXTENDED: '延长会员有效期',
  MEMBER_STATUS_CHANGED: '会员状态修改', MEMBER_PARENT_CHANGED: '调整上级', MEMBER_FORCE_LOGOUT: '强制下线',
  MEMBER_LOGIN_UNLOCKED: '解除登录锁定', MEMBER_PASSWORD_RESET: '重置会员密码', MEMBER_ENTRY_CODE_CHANGED: '修改会员入口口令',
  MEMBER_RANKING_LIMIT_TEMPORARILY_CHANGED: '临时调整会员权益', MEMBER_RANKING_LIMIT_TEMPORARY_CLEARED: '恢复套餐权益',
  ADMIN_CREATED: '创建管理员', ADMIN_PERMISSION_CHANGED: '修改管理员权限', ADMIN_PASSWORD_RESET: '重置管理员密码', ADMIN_PASSWORD_CHANGED: '修改本人登录密码',
  ADMIN_DOMAIN_BOUND: '绑定管理员域名', ADMIN_DOMAIN_VERIFIED: '验证管理员域名', ADMIN_DOMAIN_UNBOUND: '解除管理员域名',
  LOTTERY_SOURCE_SAVED: '保存开奖数据源', LOTTERY_SOURCE_TESTED: '测试读取开奖数据源',
  LOTTERY_SETTINGS: '修改手动开奖设置', LOTTERY_EDIT: '修改期次及开奖结果', LOTTERY_CURRENT: '设定当前期', LOTTERY_NEXT: '安排下一期',
  ACCOUNTING_ACCESS_GRANTED: '创建临时查账授权', ACCOUNTING_ACCESS_REVOKED: '撤销临时查账授权',
  ZODIAC_CONFIG_UPDATED: '生肖配置修改', ORDER_CLEANUP_SETTING_CHANGED: '单据清理配置修改', ORDER_DATA_CLEANED: '代理单据自动清理',
  WALLET_RECHARGE: '财务账本上分', WALLET_DEBIT: '财务账本下分', PLAN_CREATED: '新增套餐', PLAN_UPDATED: '修改套餐',
  MEMBER_OPERATION_COMPLETED: '会员操作批次回执'
})
export const auditPresets = Object.freeze([
  ['7d', '近7天'], ['30d', '近30天'], ['90d', '近90天'], ['year', '今年'], ['all', '全部时间']
])
const dayMs = 86400000
export function auditRange(preset, now = Date.now()) {
  if (preset === 'all') return { startDate: '', endDate: '' }
  const current = new Date(Number(now) + 8 * 3600000)
  if (!Number.isFinite(current.getTime())) throw new Error('日期无效')
  const endDate = current.toISOString().slice(0, 10)
  if (preset === 'year') return { startDate: endDate.slice(0, 4) + '-01-01', endDate }
  const days = { '7d': 7, '30d': 30, '90d': 90 }[preset]
  if (!days) throw new Error('日期范围无效')
  return { startDate: new Date(current.getTime() - (days - 1) * dayMs).toISOString().slice(0, 10), endDate }
}
export function auditTime(value) {
  const time = Date.parse(value)
  if (!Number.isFinite(time)) return ['未记录', '—']
  const stamp = new Date(time + 8 * 3600000).toISOString()
  return [stamp.slice(0, 10).replaceAll('-', '/'), stamp.slice(11, 19)]
}
export function auditActionTone(code) {
  if (/PASSWORD|LOGOUT|STATUS/.test(code)) return 'danger'
  if (/WALLET|MEMBERSHIP/.test(code)) return 'money'
  return /INVITED|PARENT/.test(code) ? 'relation' : 'normal'
}
export function normalizeAudit(payload) {
  const integer = (n, min = 0) => Number.isSafeInteger(n) && n >= min
  if (!payload || !Array.isArray(payload.items) || !integer(payload.total) || !integer(payload.page, 1) ||
    !integer(payload.pageSize, 1) || payload.pageSize > 100 || payload.readOnly !== true || payload.timezone !== 'Asia/Shanghai' ||
    payload.items.length > payload.pageSize || payload.items.length > payload.total || !integer(payload.omittedCount)) throw new Error('审计记录响应不完整，请重试')
  const ids = new Set()
  for (const row of payload.items) {
    if (!row || typeof row.id !== 'string' || typeof row.source !== 'string' || typeof row.actionCode !== 'string' ||
      typeof row.operatorAccount !== 'string' || !Number.isFinite(Date.parse(row.createdAt)) || !Array.isArray(row.details) ||
      !row.details.every(line => typeof line === 'string') || ids.has(`${row.source}:${row.id}`)) throw new Error('审计记录格式无效，请重试')
    ids.add(`${row.source}:${row.id}`)
  }
  return payload
}
