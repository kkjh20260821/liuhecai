import { checkedEntryCode } from './memberEntryCode.js'
export const adminMemberFilters = Object.freeze([
  { key: 'all', name: '全部会员' }, { key: 'paid', name: '付费会员' },
  { key: 'trial', name: '试用中' }, { key: 'online', name: '当前在线' },
  { key: 'expired', name: '已过期' }, { key: 'disabled', name: '禁止登录' },
  { key: 'locked', name: '登录锁定' }
])
export const adminMemberActions = Object.freeze(['create', 'displayName', 'status', 'forceLogout', 'unlock', 'password', 'entryCode', 'extendExpiry', 'extendAllExpiry', 'membership', 'accountWalletRecharge', 'accountWalletDebit'])
const object = value => value !== null && typeof value === 'object' && !Array.isArray(value)
const invalid = () => new Error('会员资料格式不完整，请刷新重试')
const string = value => typeof value === 'string' ? value : ''
const identifier = value => (typeof value === 'string' && value.trim()) || (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) ? String(value) : null
const nullableNumber = value => {
  if (typeof value !== 'number' && !(typeof value === 'string' && /^-?\d+(?:\.\d+)?$/.test(value))) return null
  const number = Number(value)
  return Number.isFinite(number) && Math.abs(number) <= Number.MAX_SAFE_INTEGER ? number : null
}
const count = value => { const n = nullableNumber(value); return n !== null && Number.isSafeInteger(n) && n >= 0 ? n : null }
const capabilities = value => Object.fromEntries(adminMemberActions.map(key => [key, object(value) && value[key] === true]))

export function normalizeAdminMemberSession(payload) {
  if (!object(payload) || !identifier(payload.id) || !Array.isArray(payload.roles) || !payload.roles.some(role => role === 'SUPER_ADMIN' || role === 'ADMIN')) throw new Error('管理员身份数据不完整，请重新登录')
  return {
    id: identifier(payload.id), username: string(payload.username), displayName: string(payload.displayName),
    roles: [...payload.roles], permissions: Array.isArray(payload.permissions) ? [...payload.permissions] : [],
    readOnly: payload.readOnly !== false, memberCapabilities: capabilities(payload.memberCapabilities),
    memberScope: { mode: ['ALL', 'EXPLICIT', 'NONE'].includes(payload.memberScope?.mode) ? payload.memberScope.mode : 'NONE', sourceScopeKnown: payload.memberScope?.sourceScopeKnown === true }
  }
}

export function normalizeAdminMembers(payload) {
  if (!Array.isArray(payload)) throw invalid()
  const seen = new Set()
  return payload.map(row => {
    if (!object(row) || !identifier(row.userId) || !string(row.account).trim() || !Number.isSafeInteger(row.revision) || row.revision < 0) throw invalid()
    const userId = identifier(row.userId)
    if (seen.has(userId)) throw invalid()
    seen.add(userId)
    const result = { userId, revision: row.revision, capabilities: capabilities(row.capabilities) }
    for (const key of ['account', 'displayName', 'remark', 'planCode', 'planName', 'membershipStatus', 'accountStatus', 'parentAccount']) result[key] = string(row[key])
    for (const key of ['createdAt', 'expiresAt', 'lastLoginAt', 'lastActiveAt', 'lockedUntil', 'temporaryRankingLimitExpiresAt']) result[key] = typeof row[key] === 'string' && Number.isFinite(Date.parse(row[key])) ? row[key] : null
    for (const key of ['activeSessions', 'failedLoginCount', 'periodRecordedOrders', 'periodExportedOrders', 'totalChildren', 'planRankingLimit', 'effectiveRankingLimit', 'temporaryRankingLimit', 'walletVersion', 'membershipRevision']) result[key] = count(row[key])
    for (const key of ['walletBalance', 'totalRecharge']) result[key] = nullableNumber(row[key])
    result.online = typeof row.online === 'boolean' ? row.online : null
    result.entryCodeConfigured = row.entryCodeConfigured === true
    result.periodUsageComplete = row.periodUsageComplete === true
    return result
  })
}

export function normalizeAdminRelations(payload) {
  if (!Array.isArray(payload)) throw new Error('会员层级资料格式不完整，请刷新重试')
  const seen = new Set()
  return payload.map(row => {
    if (!object(row) || !identifier(row.userId) || seen.has(identifier(row.userId))) throw new Error('会员层级资料格式不完整，请刷新重试')
    const userId = identifier(row.userId); seen.add(userId)
    return { userId, parentUserId: identifier(row.parentUserId), inviteId: identifier(row.inviteId), account: string(row.account), parentAccount: string(row.parentAccount), accountStatus: string(row.accountStatus), rewardRate: nullableNumber(row.rewardRate), parentRewardRate: nullableNumber(row.parentRewardRate) }
  })
}

export function memberLocked(row, now = Date.now()) { return !!row?.lockedUntil && Date.parse(row.lockedUntil) > now }
export function memberInCategory(row, category, now = Date.now()) {
  return category === 'all' || category === 'paid' && row.membershipStatus === 'PAID' || category === 'trial' && row.membershipStatus === 'TRIAL' || category === 'online' && row.online === true || category === 'expired' && row.membershipStatus === 'EXPIRED' || category === 'disabled' && row.accountStatus === 'DISABLED' || category === 'locked' && memberLocked(row, now)
}
export function filterAdminMembers(rows, keyword = '', category = 'all', now = Date.now()) {
  const text = keyword.trim().toLocaleLowerCase()
  return rows.filter(row => memberInCategory(row, category, now) && (!text || ['account', 'displayName', 'parentAccount', 'remark'].some(key => string(row[key]).toLocaleLowerCase().includes(text))))
}

export function adminMemberTree(relations, members, keyword = '', collapsed = new Set()) {
  const byId = new Map(relations.map(row => [row.userId, row])), memberMap = new Map(members.map(row => [row.userId, row])), children = new Map()
  for (const row of relations) { const group = children.get(row.parentUserId) || []; group.push(row); children.set(row.parentUserId, group) }
  const all = [], visited = new Set(), descend = (root, depth) => {
    const pending = [{ row: root, depth }]
    while (pending.length) {
      const next = pending.pop(), row = next.row
      if (visited.has(row.userId)) continue
      visited.add(row.userId); all.push({ ...row, depth: next.depth, member: memberMap.get(row.userId) || null, hasChildren: (children.get(row.userId) || []).some(child => child.userId !== row.userId) })
      const nested = children.get(row.userId) || []
      for (let i = nested.length - 1; i >= 0; i--) pending.push({ row: nested[i], depth: next.depth + 1 })
    }
  }
  for (const row of relations.filter(row => !byId.has(row.parentUserId))) descend(row, 0)
  for (const row of relations) descend(row, 0)
  const wanted = new Set(filterAdminMembers(members, keyword).map(row => row.userId))
  if (keyword.trim()) for (const userId of [...wanted]) {
    let row = byId.get(userId); const parents = new Set([userId])
    while (row && byId.has(row.parentUserId) && !parents.has(row.parentUserId)) { parents.add(row.parentUserId); wanted.add(row.parentUserId); row = byId.get(row.parentUserId) }
  }
  const visible = all.filter(row => {
    if (keyword.trim()) return wanted.has(row.userId)
    let current = byId.get(row.parentUserId); const parents = new Set([row.userId])
    while (current && !parents.has(current.userId)) { if (collapsed.has(current.userId)) return false; parents.add(current.userId); current = byId.get(current.parentUserId) }
    return true
  })
  return { all, visible, parentIds: new Set(all.filter(row => row.hasChildren).map(row => row.userId)), roots: all.filter(row => row.depth === 0).length, online: all.filter(row => row.member?.online === true).length }
}

export function canManageMember(session, row, action) {
  if (!session || session.readOnly || session.memberScope?.mode === 'NONE' || !adminMemberActions.includes(action) || session.memberCapabilities?.[action] !== true) return false
  return ['extendAllExpiry', 'create'].includes(action) ? true : !!row && row.capabilities?.[action] === true
}

export function adminMemberMoney(value) { return value === null || value === undefined || !Number.isFinite(value) ? '—' : new Intl.NumberFormat('zh-CN', { style: 'currency', currency: 'CNY' }).format(value) }
export function adminMemberDate(value) { return !value || !Number.isFinite(Date.parse(value)) ? '—' : new Intl.DateTimeFormat('zh-CN', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date(value)) }
export function adminMemberStatus(value) { return ({ TRIAL: '试用中', PAID: '已付费', EXPIRED: '已过期', ENABLED: '正常', DISABLED: '已停用', DELETED: '已删除', DEMO: '演示账号', LOCKED: '登录锁定' })[value] || '—' }
export function adminMemberUsage(value, complete) { return value === null || value === undefined ? '—' : `${complete ? '' : '≥'}${value}` }

export function createAdminMemberMutation(action, member, draft, requestId) {
  if (!adminMemberActions.includes(action)) throw new Error('不支持的会员操作')
  if (typeof requestId !== 'string' || !/^[A-Za-z0-9_-]{8,100}$/.test(requestId)) throw new Error('操作标识无效，请重新打开表单')
  if (action !== 'extendAllExpiry' && (!member || !identifier(member.userId) || !Number.isSafeInteger(member.revision) || member.revision < 0)) throw new Error('会员版本无效，请刷新资料')
  const body = { ...(action !== 'extendAllExpiry' ? { revision: member.revision } : {}), requestId }
  const suffix = { displayName: 'display-name', status: 'status', forceLogout: 'force-logout', unlock: 'unlock', password: 'password', entryCode: 'entry-code', extendExpiry: 'extend-expiry', extendAllExpiry: 'extend-all-expiry' }[action]
  if (!suffix) throw new Error('该操作请使用专用钱包或套餐请求')
  if (action === 'displayName') {
    const value = string(draft.displayName).trim()
    if (!value || value.length > 64) throw new Error('会员姓名不能为空，且不能超过 64 个字符')
    body.displayName = value
  } else if (action === 'status') {
    if (!['ENABLED', 'DISABLED'].includes(draft.status)) throw new Error('会员状态无效')
    const reason = string(draft.reason).trim()
    if (!reason || reason.length > 200) throw new Error('请填写 1 至 200 字的操作原因')
    body.status = draft.status; body.reason = reason
  } else if (action === 'entryCode') {
    body.restoreShared = draft.restoreShared === true
    if (!body.restoreShared) body.entryCode = checkedEntryCode(draft.entryCode, draft.confirmEntryCode)
  } else if (action === 'password') {
    const value = string(draft.newPassword)
    if ([...value].length < 6 || new TextEncoder().encode(value).length > 72) throw new Error('新密码至少 6 个字符，且不能超过 72 个 UTF-8 字节')
    if (value !== draft.confirmPassword) throw new Error('两次输入的新密码不一致')
    body.newPassword = value
  } else if (action === 'extendExpiry' || action === 'extendAllExpiry') {
    if (typeof draft.days !== 'number' || !Number.isInteger(draft.days) || draft.days < 1 || draft.days > 3650) throw new Error('延长天数必须是 1 至 3650 的整数')
    body.days = draft.days
  }
  return Object.freeze({ action, path: action === 'extendAllExpiry' ? `/api/admin/members/${suffix}` : `/api/admin/members/${encodeURIComponent(member.userId)}/${suffix}`, method: ['displayName', 'status', 'password', 'entryCode'].includes(action) ? 'PUT' : 'POST', body: Object.freeze(body), requestId })
}

/** Build the administrator formal-member creation. No wallet debit; plan bound immediately. */
export function createAdminMemberCreation(draft, requestId, catalogVersion) {
  if (typeof requestId !== 'string' || !/^[A-Za-z0-9_-]{8,100}$/.test(requestId)) throw new Error('操作标识无效，请重新打开表单')
  const account = string(draft.account).trim().toLowerCase()
  if (account.length > 128 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(account)) throw new Error('请输入有效的邮箱账号，最多 128 字符')
  if (typeof catalogVersion !== 'string' || !/^[A-Za-z0-9_-]{1,100}$/.test(catalogVersion)) throw new Error('套餐版本无效，请重新读取')
  const displayName = string(draft.displayName).trim()
  if (!displayName || [...displayName].length > 64) throw new Error('会员姓名须为1至64字')
  const password = string(draft.newPassword)
  if ([...password].length < 6 || new TextEncoder().encode(password).length > 72) throw new Error('密码至少6个字符，且不能超过72个UTF-8字节')
  if (password !== draft.confirmPassword) throw new Error('两次输入的密码不一致')
  const planCode = string(draft.planCode).trim()
  if (!/^[A-Z][A-Z0-9_]{1,39}$/.test(planCode) || planCode === 'TRIAL') throw new Error('请选择有效的正式套餐')
  const rate = string(draft.rewardRate).trim() || '0'
  if (!/^\d{1,3}(?:\.\d{1,2})?$/.test(rate) || Number(rate) > 100) throw new Error('返水比例须为0至100，最多两位小数')
  const parent = string(draft.parentAccountId).trim()
  if (parent && !identifier(parent)) throw new Error('上级会员编号无效，请刷新会员列表')
  const reason = string(draft.reason).trim()
  if (reason.length > 200) throw new Error('创建原因不能超过200字')
  const body = Object.freeze({ account, displayName, password, confirmPassword: password, planCode, catalogVersion, rewardRate: rate, parentAccountId: parent || null, reason, requestId })
  return Object.freeze({ action: 'create', path: '/api/admin/members/create', method: 'POST', body, requestId })
}

/** Build the immutable, replay-safe administrator wallet mutation. */
export function createAdminWalletMutation(action, member, draft, requestId) {
  if (!['accountWalletRecharge', 'accountWalletDebit'].includes(action)) throw new Error('钱包操作无效')
  if (!member || !identifier(member.userId) || !Number.isSafeInteger(member.revision) || member.revision < 0 || !Number.isSafeInteger(member.walletVersion) || member.walletVersion < 0) throw new Error('会员钱包版本无效，请刷新资料')
  if (typeof requestId !== 'string' || !/^[A-Za-z0-9_-]{8,100}$/.test(requestId)) throw new Error('操作标识无效，请重新打开表单')
  const amount = string(draft.amount).trim()
  if (!/^\d+(?:\.\d{1,2})?$/.test(amount) || Number(amount) <= 0 || Number(amount) > 1000000) throw new Error('金额须大于 0 且不超过 1000000 元，最多两位小数')
  const reason = string(draft.reason).trim()
  if (reason.length > 200) throw new Error('备注不能超过 200 个字符')
  const body = Object.freeze({ amount: Number(amount).toFixed(2), reason, revision: member.revision, walletVersion: member.walletVersion, requestId })
  return Object.freeze({ action, path: `/api/admin/members/${encodeURIComponent(member.userId)}/account-wallet/${action === 'accountWalletRecharge' ? 'recharge' : 'debit'}`, method: 'POST', body, requestId })
}

/** Build the full-price administrator membership replacement (no user upgrade credit). */
export function createAdminMembershipMutation(member, draft, requestId) {
  if (!member || !identifier(member.userId) || !Number.isSafeInteger(member.revision) || member.revision < 0 || !Number.isSafeInteger(member.walletVersion) || member.walletVersion < 0 || !Number.isSafeInteger(member.membershipRevision) || member.membershipRevision < 1) throw new Error('会员版本无效，请刷新资料')
  if (typeof requestId !== 'string' || !/^[A-Za-z0-9_-]{8,100}$/.test(requestId)) throw new Error('操作标识无效，请重新打开表单')
  const planCode = string(draft.planCode).trim()
  if (!/^[A-Z][A-Z0-9_]{1,39}$/.test(planCode) || planCode === 'TRIAL') throw new Error('请选择有效的正式套餐')
  const reason = string(draft.reason).trim()
  if (reason.length > 200) throw new Error('调整原因不能超过 200 个字符')
  const body = Object.freeze({ planCode, reason, revision: member.revision, walletVersion: member.walletVersion, membershipRevision: member.membershipRevision, requestId })
  return Object.freeze({ action: 'membership', path: `/api/admin/members/${encodeURIComponent(member.userId)}/membership`, method: 'PUT', body, requestId })
}

export function retainedAdminMemberAttempt(previous, action, member, draft, requestId) {
  if (previous) return previous
  return createAdminMemberMutation(action, member, draft, requestId)
}

export function validateAdminMemberMutationResult(payload, attempt) {
  if (!object(payload) || payload.requestId !== attempt.requestId || !Number.isSafeInteger(payload.affectedMembers) || payload.affectedMembers < 0) throw new Error('尚未确认操作结果，请重试本次操作')
  let member = null
  if (attempt.action !== 'extendAllExpiry') {
    member = normalizeAdminMembers([payload.member])[0]
    if (attempt.action === 'create' ? member.account !== attempt.body.account || member.planCode !== attempt.body.planCode : member.userId !== decodeURIComponent(attempt.path.split('/').at(-2))) throw new Error('操作返回的会员不一致，请重试本次操作')
  }
  return { member, affectedMembers: payload.affectedMembers, skippedMembers: count(payload.skippedMembers) ?? 0, replayed: payload.replayed === true }
}

export function boundedAdminMemberRequest(run, timeoutMs = 15000) {
  const controller = new AbortController()
  let timer, rejectPending
  const stopped = new Promise((_, reject) => {
    rejectPending = reject
    timer = setTimeout(() => { controller.abort(); const cause = new Error('请求超时'); cause.timeout = true; reject(cause) }, timeoutMs)
  })
  const operation = Promise.resolve().then(() => run(controller.signal))
  return {
    promise: Promise.race([operation, stopped]).finally(() => clearTimeout(timer)),
    cancel() { controller.abort(); const cause = new Error('请求已取消'); cause.name = 'AbortError'; rejectPending(cause); clearTimeout(timer) }
  }
}
