import test from 'node:test'
import assert from 'node:assert/strict'
import {
  adminPlanPermissions, requiredAdminPlanPermissions, adminPlanPrice, normalizeAdminPlanSession,
  normalizeAdminPlan, normalizeAdminPlanCatalog, adminPlanCanWrite, adminPlanCard, newAdminPlanCard,
  reconcileAdminPlanCards, acknowledgeAdminPlanReview, createAdminPlanAttempt,
  validateAdminPlanSave, applyAdminPlanSaved, boundedAdminPlanRequest
} from '../src/domain/adminPlans.js'

const rights = { read: true, write: true, trialRankingLimit: true }
const features = adminPlanPermissions.map(item => item.code)
const plan = (code = 'BASIC', overrides = {}) => ({ planCode: code, planName: code === 'TRIAL' ? '试用套餐' : '基础版', price: code === 'TRIAL' ? '0.00' : '399.00', durationDays: code === 'TRIAL' ? 3 : 31, active: true, sortOrder: code === 'TRIAL' ? 0 : 10, rankingLimit: 399, permissions: [...features], revision: 1, catalogVersion: 'reference_v1', capabilities: { ...rights }, ...overrides })
const session = (overrides = {}) => normalizeAdminPlanSession({ id: 'admin', roles: ['SUPER_ADMIN'], readOnly: false, planCapabilities: rights, ...overrides })
const catalog = () => normalizeAdminPlanCatalog([plan('TRIAL'), plan()])
const card = () => adminPlanCard(normalizeAdminPlan(plan()))
const requestId = 'plan-request-123456'

test('catalog validates exact DTO and fails closed for missing, mixed-version or malformed data', () => {
  assert.equal(catalog().length, 2)
  for (const value of [null, [], { items: [] }, [plan()], [plan('TRIAL'), plan('TRIAL')], [plan('TRIAL'), plan('BASIC', { catalogVersion: 'different' })], [plan('TRIAL'), plan('BASIC', { revision: 0 })], [plan('TRIAL', { active: false })]]) assert.throws(() => normalizeAdminPlanCatalog(value))
  assert.throws(() => normalizeAdminPlan(plan('BASIC', { capabilities: {} , permissions: ['UNKNOWN'] })))
  assert.throws(() => normalizeAdminPlan(plan('BASIC', { permissions: [...features, features[0]] })))
  assert.throws(() => normalizeAdminPlan(plan('BASIC', { permissions: ['AUTO_PROCESS'] })))
  assert.throws(() => normalizeAdminPlan(plan('TRIAL', { permissions: requiredAdminPlanPermissions })))
})

test('unknown features are never silently removed and required features are never invented from invalid DTOs', () => {
  const input = plan('BASIC', { permissions: [...requiredAdminPlanPermissions, 'ADMIN_ROLES'] })
  assert.throws(() => normalizeAdminPlan(input), /未知权限/)
  assert.deepEqual(input.permissions, [...requiredAdminPlanPermissions, 'ADMIN_ROLES'])
  const valid = normalizeAdminPlan(plan()); valid.permissions.pop(); assert.equal(plan().permissions.length, 7)
})

test('session and row capability gates keep trial edits restricted independently of visible roles', () => {
  const regular = card(), trial = adminPlanCard(normalizeAdminPlan(plan('TRIAL')))
  assert.equal(adminPlanCanWrite(session(), regular), true)
  assert.equal(adminPlanCanWrite(session({ planCapabilities: { ...rights, trialRankingLimit: false } }), trial), false)
  assert.equal(adminPlanCanWrite(session({ readOnly: true }), regular), false)
  assert.equal(adminPlanCanWrite(session({ planCapabilities: {} }), regular), false)
  assert.equal(adminPlanCanWrite(session(), { ...regular, server: { ...regular.server, capabilities: { read: true, write: false } } }), false)
  assert.throws(() => normalizeAdminPlanSession({ account: { login: 'finance' } }))
  assert.throws(() => normalizeAdminPlanSession({ id: 'business', roles: ['BOSS'] }))
})

test('price parsing is exact decimal text with no coercion, exponent, whitespace or rounding', () => {
  assert.equal(adminPlanPrice(0), '0.00'); assert.equal(adminPlanPrice('12.3'), '12.30')
  assert.equal(adminPlanPrice('99999999.99'), '99999999.99')
  for (const value of [null, '', ' ', false, [], '1e2', '01', '-1', '0.001', '100000000', Infinity, NaN]) assert.throws(() => adminPlanPrice(value))
})

test('new cards use the first noncolliding LEVEL_N and remain separate from persisted plans', () => {
  const current = [adminPlanCard(normalizeAdminPlan(plan('TRIAL'))), adminPlanCard(normalizeAdminPlan(plan('LEVEL_3')))]
  const fresh = newAdminPlanCard(current, 'reference_v1', 'draft-1')
  assert.equal(fresh.draft.planCode, 'LEVEL_4'); assert.equal(fresh.draft.planName, '会员级别 4')
  assert.equal(fresh.draft.price, '0.00'); assert.equal(fresh.draft.durationDays, 31); assert.equal(fresh.draft.rankingLimit, 10)
  assert.deepEqual(fresh.draft.permissions, requiredAdminPlanPermissions); assert.equal(fresh.isNew, true)
  assert.equal(fresh.server, null); assert.equal(current.length, 2)
})

test('save validates local integer, Unicode length, code and duplicate boundaries', () => {
  const current = card(); current.draft.planName = '😀'.repeat(64)
  assert.equal(createAdminPlanAttempt(current, requestId).body.planName, '😀'.repeat(64))
  const checks = [['planName', '😀'.repeat(65)], ['durationDays', 0], ['durationDays', 1.5], ['durationDays', 367], ['rankingLimit', 0], ['rankingLimit', 2147483648], ['sortOrder', 1000001], ['active', 'true']]
  for (const [field, value] of checks) { const target = card(); target.draft[field] = value; assert.throws(() => createAdminPlanAttempt(target, requestId)) }
  const fresh = newAdminPlanCard([current], 'reference_v1', 'draft-1'); fresh.draft.planCode = 'basic'
  assert.throws(() => createAdminPlanAttempt(fresh, requestId, [current, fresh]), /编码已存在/)
  fresh.draft.planCode = 'trial'; assert.throws(() => createAdminPlanAttempt(fresh, requestId), /固定试用/)
  fresh.draft.planCode = 'A'; assert.throws(() => createAdminPlanAttempt(fresh, requestId), /套餐编码/)
  current.draft.planCode = 'OTHER'; assert.throws(() => createAdminPlanAttempt(current, requestId), /不能修改/)
})

test('trial requests preserve all fixed fields and only permit ranking changes', () => {
  const current = adminPlanCard(normalizeAdminPlan(plan('TRIAL'))); current.draft.rankingLimit = 1000
  const request = createAdminPlanAttempt(current, requestId)
  assert.deepEqual(request.body.permissions, features); assert.equal(request.body.price, '0.00'); assert.equal(request.body.durationDays, 3)
  assert.equal(request.body.rankingLimit, 1000); assert.equal(request.body.revision, 1)
  current.draft.durationDays = 7; assert.throws(() => createAdminPlanAttempt(current, requestId), /仅允许/)
})

test('refresh updates clean cards and preserves dirty values with both-version review', () => {
  const current = catalog().map(adminPlanCard); current[1].dirty = true; current[1].draft.price = '888.00'
  const incoming = normalizeAdminPlanCatalog([plan('TRIAL', { catalogVersion: 'local_v2', rankingLimit: 800 }), plan('BASIC', { catalogVersion: 'local_v2', revision: 2, price: '500.00' })])
  const result = reconcileAdminPlanCards(current, incoming)
  assert.equal(result[0].draft.rankingLimit, 800); assert.equal(result[0].server.catalogVersion, 'local_v2')
  assert.equal(result[1].draft.price, '888.00'); assert.equal(result[1].server.revision, 1)
  assert.equal(result[1].conflict, true); assert.equal(result[1].review.row.price, '500.00')
  const reviewed = acknowledgeAdminPlanReview(result[1])
  assert.equal(reviewed.server.revision, 2); assert.equal(reviewed.server.catalogVersion, 'local_v2'); assert.equal(reviewed.draft.price, '888.00'); assert.equal(reviewed.dirty, true)
  assert.equal(createAdminPlanAttempt(reviewed, requestId).body.revision, 2)
})

test('new-code collision requires a different new code; absent persisted plans cannot be recreated implicitly', () => {
  const rows = catalog(), current = rows.map(adminPlanCard), fresh = newAdminPlanCard(current, 'reference_v1', 'draft')
  const incoming = normalizeAdminPlanCatalog([...rows.map(row => ({ ...row, catalogVersion: 'local_v2' })), plan(fresh.draft.planCode, { catalogVersion: 'local_v2' })])
  const merged = reconcileAdminPlanCards([...current, fresh], incoming), collision = merged.find(item => item.clientId === 'draft')
  assert.equal(collision.conflict, true); assert.throws(() => acknowledgeAdminPlanReview(collision), /编码已存在/)
  current[1].dirty = true
  const missing = reconcileAdminPlanCards(current, normalizeAdminPlanCatalog([plan('TRIAL', { catalogVersion: 'local_v2' })]))[1]
  assert.throws(() => acknowledgeAdminPlanReview(missing), /不在目录/)
})

test('saving one card preserves other drafts; fresh GET is required before accepting their new versions', () => {
  const current = [adminPlanCard(normalizeAdminPlan(plan('TRIAL'))), card(), adminPlanCard(normalizeAdminPlan(plan('PRO')))]
  current[2].dirty = true; current[2].draft.planName = '未保存的专业版'; current[2].draft.price = '100.00'
  const saved = normalizeAdminPlan(plan('BASIC', { revision: 2, catalogVersion: 'local_v2', price: '500.00' }))
  const next = applyAdminPlanSaved(current, current[1].clientId, saved)
  const other = next.find(item => item.server.planCode === 'PRO')
  assert.equal(other.draft.planName, '未保存的专业版'); assert.equal(other.draft.price, '100.00')
  assert.equal(other.conflict, true); assert.equal(other.needsRefresh, true); assert.throws(() => acknowledgeAdminPlanReview(other))
  const refreshed = reconcileAdminPlanCards(next, normalizeAdminPlanCatalog([plan('TRIAL', { catalogVersion: 'local_v3' }), plan('BASIC', { catalogVersion: 'local_v3', revision: 2, price: '500.00' }), plan('PRO', { catalogVersion: 'local_v3' })]))
  assert.equal(refreshed.find(item => item.server.planCode === 'TRIAL').server.catalogVersion, 'local_v3')
  assert.equal(refreshed.find(item => item.server.planCode === 'PRO').draft.planName, '未保存的专业版')
})

test('ambiguous retry returns the same frozen body and key regardless of draft changes', () => {
  const current = card(); current.dirty = true; const request = createAdminPlanAttempt(current, requestId)
  current.attempt = request; current.draft.price = '500.00'; current.server.catalogVersion = 'changed'
  assert.equal(createAdminPlanAttempt(current, 'new-request-987654'), request)
  assert.equal(request.body.price, '399.00'); assert.equal(request.body.catalogVersion, 'reference_v1')
  assert(Object.isFrozen(request.body)); assert(Object.isFrozen(request.body.permissions))
  assert.deepEqual(Object.keys(request.body).sort(), ['planName', 'price', 'durationDays', 'active', 'sortOrder', 'rankingLimit', 'permissions', 'revision', 'catalogVersion', 'requestId'].sort())
})

test('success requires matching target, revision and all seven frozen field values', () => {
  const request = createAdminPlanAttempt(card(), requestId)
  const response = { ...plan('BASIC', { catalogVersion: 'local_v2', revision: 2 }), requestId }
  assert.equal(validateAdminPlanSave(response, request).price, '399.00')
  assert.equal(validateAdminPlanSave({ ...response, permissions: [...features].reverse() }, request).permissions.length, 7)
  for (const patch of [{ planCode: 'OTHER' }, { revision: 1 }, { catalogVersion: 'reference_v1' }, { requestId: 'wrong' }, { price: '400.00' }, { rankingLimit: 500 }, { active: false }, { permissions: requiredAdminPlanPermissions }]) assert.throws(() => validateAdminPlanSave({ ...response, ...patch }, request))
})

test('bounded requests abort and settle on timeout even if a transport ignores cancellation', async () => {
  let signal, resolveTransport
  const request = boundedAdminPlanRequest(value => { signal = value; return new Promise(resolve => { resolveTransport = resolve }) }, 5)
  await assert.rejects(request.promise, error => error.timeout === true); assert.equal(signal.aborted, true)
  resolveTransport({ late: true }); await assert.rejects(request.promise, error => error.timeout === true)
  const cancelled = boundedAdminPlanRequest(() => new Promise(() => {}), 1000)
  cancelled.cancel(); await assert.rejects(cancelled.promise, { name: 'AbortError' })
  assert.deepEqual(await boundedAdminPlanRequest(async () => ({ good: true }), 1000).promise, { good: true })
})
