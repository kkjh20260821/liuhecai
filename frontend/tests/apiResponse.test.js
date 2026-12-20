import test from 'node:test'
import assert from 'node:assert/strict'
import { decodeApiResponse } from '../src/domain/apiResponse.js'
import { normalizeAuthMe } from '../src/domain/authEntry.js'

test('API accepts numeric and string success codes and preserves explicit null', () => {
  for (const code of [0, '0']) {
    assert.deepEqual(decodeApiResponse(JSON.stringify({ code, data: [1] }), 200, true), [1])
    assert.equal(decodeApiResponse(JSON.stringify({ code, data: null }), 200, true), null)
  }
  assert.deepEqual(decodeApiResponse('[]', 200, true), [])
  assert.deepEqual(decodeApiResponse('{"items":[]}', 200, true), { items: [] })
})
test('API rejects non-JSON, incomplete envelopes and non-success codes', () => {
  for (const raw of ['<html>bad gateway</html>', '', 'null', '0', '"ok"', '{"code":0}', '{"code":false,"data":[]}']) {
    assert.throws(() => decodeApiResponse(raw, 200, true), error => error.status === 200)
  }
  for (const code of [401, 'MEMBERSHIP_EXPIRED', '00']) {
    assert.throws(() => decodeApiResponse(JSON.stringify({ code, message: '拒绝' }), 200, true), error => error.message === '拒绝' && error.payload.code === code)
  }
  assert.throws(() => decodeApiResponse('{"code":0,"data":[]}', 503, false), error => error.status === 503)
})

test('auth me accepts the source-shaped account DTO and legacy wrapper', () => {
  const account = { id: 'account-1', username: 'member@example.test', roles: ['BOSS'] }
  assert.deepEqual(normalizeAuthMe('/api/auth/me', account), { account })
  assert.deepEqual(normalizeAuthMe('/api/auth/me', { account }), { account })
  assert.deepEqual(normalizeAuthMe('/api/account/membership', account), account)
})
