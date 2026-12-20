import test from 'node:test'
import assert from 'node:assert/strict'
import {webcrypto} from 'node:crypto'
import {createRequestId} from '../src/domain/requestId.js'

test('request IDs preserve the browser native crypto receiver when available', () => {
  const native = {randomUUID() { assert.equal(this, native); return 'native-request-id' }}
  assert.equal(createRequestId(native), 'native-request-id')
})

test('HTTP fallback fills all random bytes and applies RFC UUID version and variant bits', () => {
  const crypto = {getRandomValues(bytes) { assert.equal(this, crypto); assert.equal(bytes.length, 16); bytes.fill(255); return bytes }}
  assert.equal(createRequestId(crypto), 'ffffffff-ffff-4fff-bfff-ffffffffffff')
})

test('HTTP fallback creates distinct valid IDs with the browser random provider', () => {
  const crypto = {getRandomValues: bytes => webcrypto.getRandomValues(bytes)}
  const ids = Array.from({length: 1000}, () => createRequestId(crypto))
  assert.equal(new Set(ids).size, ids.length)
  for (const id of ids) assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
})

test('unsupported browsers fail explicitly without generating a weak operation identity', () => {
  assert.throws(() => createRequestId({}), /浏览器不支持安全随机数/)
})
