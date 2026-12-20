export const adminPlanPermissions = Object.freeze([
  { code: 'AUTO_PROCESS', name: '快捷解析' }, { code: 'WECHAT_AUTOMATION', name: '全自动化' },
  { code: 'IMAGE_BET', name: '图片投注' }, { code: 'SALESPERSON_VIEW', name: '按业务员查看' },
  { code: 'FREQUENCY_RANK', name: '次数排行' }, { code: 'ADMIN_REPLENISHMENT', name: '管理员补货' },
  { code: 'ORDER_REVIEW', name: '订单核对' }
])
export const requiredAdminPlanPermissions = Object.freeze(['IMAGE_BET', 'FREQUENCY_RANK', 'ADMIN_REPLENISHMENT'])
const featureCodes = new Set(adminPlanPermissions.map(item => item.code))
const object = value => value !== null && typeof value === 'object' && !Array.isArray(value)
const validCode = value => typeof value === 'string' && /^[A-Z][A-Z0-9_]{1,15}$/.test(value)
const validVersion = value => typeof value === 'string' && /^[A-Za-z0-9_-]{1,100}$/.test(value)
const capabilities = value => Object.fromEntries(['read', 'write', 'trialRankingLimit'].map(key => [key, object(value) && value[key] === true]))
const badData = () => new Error('套餐目录数据不完整，请刷新重试')
const integer = (value, min, max) => typeof value === 'number' && Number.isSafeInteger(value) && value >= min && value <= max

export function adminPlanPrice(value) {
  const raw = typeof value === 'number' && Number.isFinite(value) ? String(value) : typeof value === 'string' ? value : ''
  if (!/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/.test(raw)) throw new Error('套餐价格须为 0 至 99,999,999.99 元，最多两位小数')
  const [whole, fraction = ''] = raw.split('.')
  return `${whole}.${fraction.padEnd(2, '0')}`
}

function planFields(row) {
  if (!object(row)) throw badData()
  if (typeof row.planName !== 'string' || !row.planName.trim() || [...row.planName.trim()].length > 64) throw new Error('会员级别名称须为 1 至 64 个字符')
  if (!integer(row.durationDays, 1, 366)) throw new Error('有效天数必须是 1 至 366 的整数')
  if (!integer(row.rankingLimit, 1, 2147483647)) throw new Error('可查看条数必须是 1 至 2,147,483,647 的整数')
  if (!integer(row.sortOrder, 0, 1000000)) throw new Error('套餐排序值无效，请刷新目录')
  if (typeof row.active !== 'boolean') throw new Error('套餐启用状态无效')
  if (!Array.isArray(row.permissions) || row.permissions.some(code => !featureCodes.has(code)) || new Set(row.permissions).size !== row.permissions.length || requiredAdminPlanPermissions.some(code => !row.permissions.includes(code))) throw new Error('套餐功能配置不完整或包含未知权限，请刷新核对')
  return { planName: row.planName.trim(), price: adminPlanPrice(row.price), durationDays: row.durationDays, active: row.active, sortOrder: row.sortOrder, rankingLimit: row.rankingLimit, permissions: [...row.permissions] }
}

export function normalizeAdminPlanSession(payload) {
  if (!object(payload) || !['string', 'number'].includes(typeof payload.id) || !String(payload.id) || !Array.isArray(payload.roles) || !payload.roles.some(role => role === 'SUPER_ADMIN' || role === 'ADMIN')) throw new Error('管理员身份数据不完整，请重新登录')
  return { id: String(payload.id), readOnly: payload.readOnly !== false, planCapabilities: capabilities(payload.planCapabilities) }
}

export function normalizeAdminPlan(row) {
  if (!object(row) || !validCode(row.planCode) || !integer(row.revision, 1, Number.MAX_SAFE_INTEGER) || !validVersion(row.catalogVersion)) throw badData()
  const fields = planFields(row)
  if (row.planCode === 'TRIAL' && (fields.price !== '0.00' || !fields.active || fields.permissions.length !== adminPlanPermissions.length)) throw new Error('试用套餐固定配置不完整，请刷新核对')
  return { planCode: row.planCode, ...fields, revision: row.revision, catalogVersion: row.catalogVersion, capabilities: capabilities(row.capabilities) }
}

export function normalizeAdminPlanCatalog(payload) {
  if (!Array.isArray(payload) || !payload.length) throw badData()
  const rows = payload.map(normalizeAdminPlan), seen = new Set(), version = rows[0].catalogVersion
  for (const row of rows) { if (seen.has(row.planCode) || row.catalogVersion !== version) throw badData(); seen.add(row.planCode) }
  if (!seen.has('TRIAL')) throw new Error('套餐目录缺少固定试用套餐，请刷新核对')
  return rows
}

export function adminPlanCanWrite(session, card) {
  if (!session || session.readOnly || !session.planCapabilities.read || !session.planCapabilities.write) return false
  if (card.isNew) return card.draft.planCode.trim().toUpperCase() !== 'TRIAL'
  if (!card.server?.capabilities.write) return false
  return card.server.planCode !== 'TRIAL' || session.planCapabilities.trialRankingLimit && card.server.capabilities.trialRankingLimit
}

function draftFrom(row) { return { planCode: row.planCode, planName: row.planName, price: row.price, durationDays: row.durationDays, active: row.active, sortOrder: row.sortOrder, rankingLimit: row.rankingLimit, permissions: [...row.permissions] } }
export function adminPlanCard(row) {
  return { clientId: `plan-${row.planCode}`, server: row, draft: draftFrom(row), isNew: false, dirty: false, saving: false, saved: false, error: '', conflict: false, review: null, needsRefresh: false, uncertain: false, attempt: null }
}
export function newAdminPlanCard(cards, catalogVersion, clientId) {
  if (!validVersion(catalogVersion)) throw new Error('请先读取有效套餐目录')
  const used = new Set(cards.flatMap(card => [card.server?.planCode, card.draft.planCode.trim().toUpperCase()]).filter(Boolean))
  let n = cards.length + 1
  while (used.has(`LEVEL_${n}`)) n++
  if (!validCode(`LEVEL_${n}`) || n * 10 > 1000000) throw new Error('无法生成新套餐编码，请核对目录')
  return { clientId, server: null, draft: { planCode: `LEVEL_${n}`, planName: `会员级别 ${n}`, price: '0.00', durationDays: 31, active: true, sortOrder: n * 10, rankingLimit: 10, permissions: [...requiredAdminPlanPermissions] }, catalogVersion, isNew: true, dirty: true, saving: false, saved: false, error: '', conflict: false, review: null, needsRefresh: false, uncertain: false, attempt: null }
}

export function reconcileAdminPlanCards(cards, rows) {
  const incoming = new Map(rows.map(row => [row.planCode, row])), handled = new Set(), version = rows[0].catalogVersion
  const merged = cards.map(card => {
    if (card.isNew) {
      const collision = incoming.has(card.draft.planCode.trim().toUpperCase())
      return { ...card, review: { row: null, catalogVersion: version, collision, missing: false }, conflict: card.conflict || collision || card.catalogVersion !== version, needsRefresh: false }
    }
    const row = incoming.get(card.server.planCode); handled.add(card.server.planCode)
    if (!card.dirty && !card.uncertain) return row ? { ...adminPlanCard(row), clientId: card.clientId, saved: card.saved } : { ...card, conflict: true, needsRefresh: false, review: { row: null, missing: true, catalogVersion: version } }
    const changed = !row || row.revision !== card.server.revision || row.catalogVersion !== card.server.catalogVersion
    return { ...card, review: changed || card.conflict ? { row: row || null, missing: !row, catalogVersion: version } : null, conflict: card.conflict || changed, needsRefresh: false }
  })
  for (const row of rows) if (!handled.has(row.planCode)) merged.push(adminPlanCard(row))
  return merged
}

export function acknowledgeAdminPlanReview(card) {
  if (!card.review || card.needsRefresh || card.uncertain) throw new Error('请先刷新目录并核对草稿')
  if (card.review.missing) throw new Error('原套餐已不在目录中，无法覆盖保存')
  if (card.isNew && card.review.collision) throw new Error('该套餐编码已存在，请更换新套餐编码')
  let draft = { ...card.draft, permissions: [...card.draft.permissions] }
  const row = card.review.row
  if (row?.planCode === 'TRIAL') draft = { ...draftFrom(row), rankingLimit: card.draft.rankingLimit }
  else if (row) draft.sortOrder = row.sortOrder
  return { ...card, server: row || card.server, catalogVersion: card.review.catalogVersion, draft, review: null, conflict: false, needsRefresh: false, attempt: null, error: '', saved: false }
}

export function createAdminPlanAttempt(card, requestId, allCards = []) {
  if (card.attempt) return card.attempt
  if (card.conflict) throw new Error('套餐目录已变化，请先刷新并核对草稿')
  if (typeof requestId !== 'string' || !/^[A-Za-z0-9_-]{8,100}$/.test(requestId)) throw new Error('保存请求标识无效')
  const code = card.draft.planCode.trim().toUpperCase()
  if (!validCode(code)) throw new Error('套餐编码须为 2 至 16 位大写字母、数字或下划线，以字母开头')
  if (card.isNew && code === 'TRIAL') throw new Error('不能新增或覆盖固定试用套餐')
  if (!card.isNew && code !== card.server.planCode) throw new Error('已保存的套餐编码不能修改')
  if (card.isNew && allCards.some(other => other.clientId !== card.clientId && (other.server?.planCode === code || other.draft.planCode.trim().toUpperCase() === code))) throw new Error('套餐编码已存在，请使用其他编码')
  const fields = planFields(card.draft)
  if (code === 'TRIAL') for (const key of ['planName', 'price', 'durationDays', 'active', 'sortOrder', 'permissions']) {
    if (JSON.stringify(fields[key]) !== JSON.stringify(card.server[key])) throw new Error('试用套餐仅允许修改可查看条数')
  }
  const catalogVersion = card.isNew ? card.catalogVersion : card.server.catalogVersion
  if (!validVersion(catalogVersion)) throw new Error('目录版本无效，请刷新')
  const body = Object.freeze({ ...fields, permissions: Object.freeze(fields.permissions), revision: card.isNew ? 0 : card.server.revision, catalogVersion, requestId })
  return Object.freeze({ code, path: `/api/admin/plans/${encodeURIComponent(code)}`, requestId, body })
}

export function validateAdminPlanSave(payload, attempt) {
  const row = normalizeAdminPlan(payload)
  if (row.planCode !== attempt.code || row.revision !== attempt.body.revision + 1 || row.catalogVersion === attempt.body.catalogVersion || payload.requestId !== undefined && payload.requestId !== attempt.requestId) throw new Error('尚未确认保存结果，请重试本次保存')
  for (const key of ['planName', 'price', 'durationDays', 'active', 'sortOrder', 'rankingLimit']) if (row[key] !== attempt.body[key]) throw new Error('保存返回的套餐内容不一致，请重试本次保存')
  if (JSON.stringify([...row.permissions].sort()) !== JSON.stringify([...attempt.body.permissions].sort())) throw new Error('保存返回的功能权限不一致，请重试本次保存')
  return row
}

export function applyAdminPlanSaved(cards, clientId, row) {
  return cards.map(card => {
    if (card.clientId === clientId) return { ...adminPlanCard(row), clientId, saved: true }
    if (card.dirty || card.isNew) return { ...card, conflict: true, needsRefresh: true, review: null }
    return card
  }).sort((a, b) => a.draft.sortOrder - b.draft.sortOrder || Number(a.draft.price) - Number(b.draft.price))
}

export function boundedAdminPlanRequest(run, timeoutMs = 15000) {
  const controller = new AbortController()
  let timer, rejectPending
  const stopped = new Promise((_, reject) => {
    rejectPending = reject
    timer = setTimeout(() => { controller.abort(); const error = new Error('请求超时'); error.timeout = true; reject(error) }, timeoutMs)
  })
  return {
    promise: Promise.race([Promise.resolve().then(() => run(controller.signal)), stopped]).finally(() => clearTimeout(timer)),
    cancel() { controller.abort(); clearTimeout(timer); const error = new Error('请求已取消'); error.name = 'AbortError'; rejectPending(error) }
  }
}
