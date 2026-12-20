import test from 'node:test'
import assert from 'node:assert/strict'
import {
  normalizeAdminMemberSession, normalizeAdminMembers, normalizeAdminRelations, memberLocked,
  memberInCategory, filterAdminMembers, adminMemberTree, canManageMember, adminMemberMoney,
  adminMemberUsage, createAdminMemberMutation, retainedAdminMemberAttempt,
  validateAdminMemberMutationResult, boundedAdminMemberRequest, createAdminWalletMutation, createAdminMembershipMutation
} from '../src/domain/adminMembers.js'

const capability = { displayName: true, status: true, forceLogout: true, unlock: true, password: true, extendExpiry: true, extendAllExpiry: true }
const session = () => normalizeAdminMemberSession({ id: 'admin-1', roles: ['ADMIN'], permissions: ['ADMIN_MEMBERS'], readOnly: false, memberCapabilities: capability, memberScope: { mode: 'EXPLICIT' } })
const person = (userId = 'member-1', overrides = {}) => ({ userId, account: `${userId}@example.test`, displayName: '会员甲', revision: 3, accountStatus: 'ENABLED', membershipStatus: 'PAID', online: true, capabilities: capability, ...overrides })
const relation = (userId, parentUserId = null) => ({ userId, parentUserId, account: `${userId}@example.test`, inviteId: `invite-${userId}`, rewardRate: null, parentRewardRate: null })
const key = 'test-operation-12345'

test('only a real admin DTO can authorize; missing capabilities and readonly fail closed', () => {
  assert.throws(() => normalizeAdminMemberSession({ items: [{ id: 'finance-member' }] }))
  assert.throws(() => normalizeAdminMemberSession({ id: 'business', roles: ['BOSS'] }))
  const row = normalizeAdminMembers([person()])[0]
  assert.equal(canManageMember(session(), row, 'password'), true)
  assert.equal(canManageMember({ ...session(), readOnly: true }, row, 'password'), false)
  assert.equal(canManageMember({ ...session(), memberScope: { mode: 'NONE' } }, row, 'password'), false)
  assert.equal(canManageMember(session(), { ...row, capabilities: {} }, 'password'), false)
  assert.equal(canManageMember({ ...session(), memberCapabilities: {} }, row, 'password'), false)
  assert.equal(canManageMember(session(), row, 'wallet'), false)
  assert.equal(canManageMember(session(), null, 'extendAllExpiry'), true)
  assert.equal(normalizeAdminMemberSession({ id: 'a', roles: ['SUPER_ADMIN'] }).readOnly, true)
  assert.equal(normalizeAdminMemberSession({ id: 'a', roles: ['ADMIN'], memberScope: { mode: 'NONE' } }).memberScope.mode, 'NONE')
})

test('new real-account wallet and full-price membership actions require explicit scoped capabilities', () => {
  const row = normalizeAdminMembers([person('a', { walletVersion: 4, membershipRevision: 7, capabilities: { ...capability, membership: true, accountWalletRecharge: true, accountWalletDebit: true } })])[0]
  const actor = normalizeAdminMemberSession({ id: 'admin', roles: ['ADMIN'], permissions: ['ADMIN_MEMBERS'], readOnly: false, memberCapabilities: { ...capability, membership: true, accountWalletRecharge: true, accountWalletDebit: true }, memberScope: { mode: 'EXPLICIT' } })
  assert.equal(row.walletVersion, 4); assert.equal(row.membershipRevision, 7)
  assert.equal(canManageMember(actor, row, 'membership'), true)
  assert.equal(canManageMember(actor, row, 'accountWalletRecharge'), true)
  assert.equal(canManageMember(actor, row, 'accountWalletDebit'), true)
  assert.equal(canManageMember({ ...actor, memberCapabilities: { ...actor.memberCapabilities, membership: false } }, row, 'membership'), false)
  const debit = createAdminWalletMutation('accountWalletDebit', row, { amount: '12.5', reason: ' 账务调整 ' }, key)
  assert.equal(debit.path, '/api/admin/members/a/account-wallet/debit')
  assert.deepEqual(debit.body, { amount: '12.50', reason: '账务调整', revision: 3, walletVersion: 4, requestId: key })
  const plan = createAdminMembershipMutation(row, { planCode: 'ENTERPRISE', reason: ' 手动调整 ' }, key)
  assert.equal(plan.path, '/api/admin/members/a/membership')
  assert.deepEqual(plan.body, { planCode: 'ENTERPRISE', reason: '手动调整', revision: 3, walletVersion: 4, membershipRevision: 7, requestId: key })
  assert(Object.isFrozen(debit) && Object.isFrozen(debit.body) && Object.isFrozen(plan.body))
  for (const amount of ['0', '-1', '1.239', '1000001', 'NaN']) assert.throws(() => createAdminWalletMutation('accountWalletRecharge', row, { amount, reason: '' }, key))
  assert.throws(() => createAdminMembershipMutation(row, { planCode: 'TRIAL', reason: '' }, key))
  assert.throws(() => createAdminWalletMutation('accountWalletDebit', person(), { amount: '1', reason: '' }, key))
})

test('member DTO retains unknown values, reads real numeric strings and drops non-DTO fields', () => {
  const row = normalizeAdminMembers([person('a', { walletBalance: '1200.50', totalRecharge: null, periodRecordedOrders: null, periodExportedOrders: 0, passwordHash: 'never-display', periodUsageComplete: false, activeSessions: 2 })])[0]
  assert.equal(row.walletBalance, 1200.5); assert.equal(row.totalRecharge, null)
  assert.equal(row.periodRecordedOrders, null); assert.equal(row.periodExportedOrders, 0)
  assert.equal(row.passwordHash, undefined); assert.equal(row.activeSessions, 2)
  for (const value of ['', ' ', false, [], {}, Infinity, 'NaN', '1e9']) assert.equal(normalizeAdminMembers([person('a', { walletBalance: value })])[0].walletBalance, null)
  assert.equal(adminMemberMoney(null), '—'); assert.equal(adminMemberMoney(0), '¥0.00')
  assert.equal(adminMemberUsage(null, false), '—'); assert.equal(adminMemberUsage(0, false), '≥0')
})

test('invalid array shapes, duplicate ids and missing revision are not silently treated as empty data', () => {
  for (const value of [{ items: [] }, null, [person('a', { revision: undefined })], [person('a'), person('a')], [person('a', { account: '' })]]) assert.throws(() => normalizeAdminMembers(value))
  assert.deepEqual(normalizeAdminMembers([]), [])
  assert.throws(() => normalizeAdminRelations([relation('a'), relation('a')]))
  const rows = normalizeAdminRelations([relation('a')]); assert.equal(rows[0].parentUserId, null); assert.equal(rows[0].rewardRate, null)
})

test('keyword and status filters preserve API order and handle lock time boundaries', () => {
  const now = Date.parse('2026-11-25T12:00:00Z')
  const rows = normalizeAdminMembers([person('a', { remark: '推荐 Alpha', lockedUntil: '2026-11-25T12:00:01Z' }), person('b', { parentAccount: 'ALPHA@example.test', membershipStatus: 'TRIAL', online: false }), person('c', { accountStatus: 'DISABLED' })])
  assert.deepEqual(filterAdminMembers(rows, ' alpha ', 'all', now).map(row => row.userId), ['a', 'b'])
  assert.deepEqual(filterAdminMembers(rows, 'alpha', 'paid', now).map(row => row.userId), ['a'])
  assert.equal(memberInCategory(rows[1], 'online', now), false)
  assert.equal(memberInCategory(rows[2], 'disabled', now), true)
  assert.equal(memberLocked(rows[0], now), true); assert.equal(memberLocked(rows[0], now + 1000), false)
  assert.deepEqual(rows.map(row => row.userId), ['a', 'b', 'c'])
})

test('tree preserves parents for matching children, supports collapse and terminates cyclic input', () => {
  const relations = normalizeAdminRelations([relation('a'), relation('b', 'a'), relation('c', 'b'), relation('x', 'y'), relation('y', 'x')])
  const members = normalizeAdminMembers(['a', 'b', 'c', 'x', 'y'].map(id => person(id, { displayName: id === 'c' ? '独有匹配' : '其他' })))
  const all = adminMemberTree(relations, members)
  assert.equal(all.all.length, 5); assert.equal(new Set(all.all.map(row => row.userId)).size, 5)
  assert.deepEqual(all.all.slice(0, 3).map(row => row.depth), [0, 1, 2])
  assert.deepEqual(adminMemberTree(relations, members, '', new Set(['a'])).visible.slice(0, 1).map(row => row.userId), ['a'])
  assert.deepEqual(adminMemberTree(relations, members, '独有匹配', new Set(['a'])).visible.map(row => row.userId), ['a', 'b', 'c'])
})

test('single operations preserve revision, exact paths and explicit confirmation fields', () => {
  const row = normalizeAdminMembers([person('a/b')])[0]
  const change = createAdminMemberMutation('status', row, { status: 'DISABLED', reason: ' 核对后停用 ' }, key)
  assert.equal(change.path, '/api/admin/members/a%2Fb/status'); assert.equal(change.method, 'PUT')
  assert.deepEqual(change.body, { revision: 3, requestId: key, status: 'DISABLED', reason: '核对后停用' })
  assert(Object.isFrozen(change)); assert(Object.isFrozen(change.body))
  assert.throws(() => createAdminMemberMutation('status', row, { status: 'DISABLED', reason: ' ' }, key))
  assert.throws(() => createAdminMemberMutation('displayName', row, { displayName: ' ' }, key))
  assert.equal(createAdminMemberMutation('forceLogout', row, {}, key).path, '/api/admin/members/a%2Fb/force-logout')
  assert.equal(createAdminMemberMutation('unlock', row, {}, key).method, 'POST')
})

test('expiry accepts integer days only and bulk never sends the current search or a member revision', () => {
  for (const days of [0, -1, 1.5, 3651, '12', '', null]) assert.throws(() => createAdminMemberMutation('extendAllExpiry', null, { days }, key))
  const attempt = createAdminMemberMutation('extendAllExpiry', null, { days: 3650, keyword: 'ignored' }, key)
  assert.deepEqual(attempt.body, { requestId: key, days: 3650 })
  assert.equal(attempt.path, '/api/admin/members/extend-all-expiry')
  assert.equal(createAdminMemberMutation('extendExpiry', person(), { days: 1 }, key).body.revision, 3)
})

test('password validation matches local Unicode character count and bcrypt byte boundary', () => {
  const row = person(), request = value => createAdminMemberMutation('password', row, { newPassword: value, confirmPassword: value }, key)
  assert.throws(() => request('😀😀😀'))
  assert.equal(request('中文密码六个').body.newPassword, '中文密码六个')
  assert.equal(request('a'.repeat(72)).body.newPassword.length, 72)
  assert.throws(() => request('中'.repeat(25)))
  assert.throws(() => createAdminMemberMutation('password', row, { newPassword: 'abcdef', confirmPassword: 'abcdeg' }, key))
})

test('ambiguous writes retain the same immutable body and key even if a draft or latest revision changes', () => {
  const first = retainedAdminMemberAttempt(null, 'extendExpiry', person(), { days: 10 }, key)
  const retry = retainedAdminMemberAttempt(first, 'extendExpiry', person('member-1', { revision: 9 }), { days: 20 }, 'different-operation-12345')
  assert.equal(retry, first); assert.equal(retry.body.days, 10); assert.equal(retry.body.revision, 3); assert.equal(retry.requestId, key)
  assert.notEqual(retainedAdminMemberAttempt(null, 'extendExpiry', person(), { days: 20 }, 'different-operation-12345').requestId, key)
})

test('only a matching receipt and target DTO confirm success', () => {
  const attempt = createAdminMemberMutation('displayName', person(), { displayName: '新姓名' }, key)
  const payload = { requestId: key, affectedMembers: 1, skippedMembers: 0, member: person('member-1', { revision: 4 }) }
  assert.equal(validateAdminMemberMutationResult(payload, attempt).member.revision, 4)
  assert.throws(() => validateAdminMemberMutationResult({ ...payload, requestId: 'wrong' }, attempt))
  assert.throws(() => validateAdminMemberMutationResult({ ...payload, member: person('another') }, attempt))
  assert.throws(() => validateAdminMemberMutationResult({ ...payload, affectedMembers: undefined }, attempt))
  const bulk = createAdminMemberMutation('extendAllExpiry', null, { days: 1 }, key)
  assert.equal(validateAdminMemberMutationResult({ requestId: key, affectedMembers: 0, skippedMembers: 2 }, bulk).skippedMembers, 2)
})

test('timeout settles and aborts even when the transport ignores AbortSignal; late result cannot replace it', async () => {
  let resolveTransport, signal
  const request = boundedAdminMemberRequest(s => { signal = s; return new Promise(resolve => { resolveTransport = resolve }) }, 5)
  await assert.rejects(request.promise, error => error.timeout === true)
  assert.equal(signal.aborted, true)
  resolveTransport({ late: true })
  await assert.rejects(request.promise, error => error.timeout === true)
})

test('explicit cancellation settles pending requests, while successful responses remain intact', async () => {
  let signal
  const pending = boundedAdminMemberRequest(s => { signal = s; return new Promise(() => {}) }, 1000)
  await Promise.resolve(); pending.cancel()
  await assert.rejects(pending.promise, { name: 'AbortError' }); assert.equal(signal.aborted, true)
  const successful = boundedAdminMemberRequest(async () => ({ ok: true }), 1000)
  assert.deepEqual(await successful.promise, { ok: true })
})
