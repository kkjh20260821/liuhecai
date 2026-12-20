import test from 'node:test'
import assert from 'node:assert/strict'
import { normalizeSalespeople } from '../src/domain/salesDirectory.js'

test('source bare array numeric IDs normalize for strict selection and synthesize manager once', () => {
  const source = [{ id: 12, name: '业务员甲', status: 'ENABLED', rebateEnabled: false }]
  const rows = normalizeSalespeople(source, { includeManager: true })
  assert.deepEqual(rows.map(row => row.id), ['manager', '12'])
  assert.equal(rows.find(row => row.id === '12').rebateEnabled, false)
  assert.equal(source[0].id, 12)
  assert.equal(normalizeSalespeople(rows, { includeManager: true }).length, 2)
  assert.deepEqual(normalizeSalespeople([]), [])
  assert.deepEqual(normalizeSalespeople({ items: source, total: 1 }), [{ ...source[0], id: '12' }])
})
test('malformed lists fail rather than appearing as an empty directory', () => {
  for (const payload of [null, {}, { items: {} }, [null], [{ id: {}, name: '甲' }], [{ id: 1, name: '' }], [{ id: ' ', name: '甲' }], [{ id: 1, name: '甲' }, { id: '1', name: '乙' }]]) {
    assert.throws(() => normalizeSalespeople(payload))
  }
})
