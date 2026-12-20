import test from 'node:test'
import assert from 'node:assert/strict'
import { auditRange, auditTime, normalizeAudit } from '../src/domain/adminAudit.js'

test('audit presets count inclusive Shanghai days across month, year and leap boundaries', () => {
  assert.deepEqual(auditRange('7d', Date.parse('2026-12-31T16:00:00Z')), { startDate: '2026-12-26', endDate: '2027-01-01' })
  assert.deepEqual(auditRange('year', Date.parse('2026-12-31T16:00:00Z')), { startDate: '2027-01-01', endDate: '2027-01-01' })
  assert.deepEqual(auditRange('30d', Date.parse('2024-02-29T16:00:00Z')), { startDate: '2024-02-01', endDate: '2024-03-01' })
  assert.deepEqual(auditRange('all'), { startDate: '', endDate: '' })
  assert.deepEqual(auditTime('2026-11-24T16:00:00Z'), ['2026/11/25', '00:00:00'])
})
test('audit response validation rejects corrupt lists and incomplete pagination instead of inventing an empty result', () => {
  const row = { id: 'one', source: 'MEMBER', actionCode: 'MEMBER_DISPLAY_NAME_CHANGED', operatorAccount: 'operator', createdAt: '2026-11-24T16:00:00Z', details: ['姓名已变更'] }
  const payload = { items: [row], total: 2, page: 1, pageSize: 20, readOnly: true, timezone: 'Asia/Shanghai', omittedCount: 0 }
  assert.equal(normalizeAudit(payload), payload)
  for (const change of [{ items: null }, { total: 0 }, { page: 0 }, { pageSize: 101 }, { items: [row, row] }, { timezone: null }, { omittedCount: undefined }, { items: [{ ...row, details: [null] }] }]) {
    assert.throws(() => normalizeAudit({ ...payload, ...change }))
  }
})
