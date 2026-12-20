import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readSalesPreference, writeSalesPreference } from '../src/domain/salesPreferences.js'

test('preferences default on and remain separated by account while preserving other flags', () => {
  const stored = new Map()
  globalThis.localStorage = { getItem: key => stored.get(key), setItem: (key, value) => stored.set(key, value) }
  assert.equal(readSalesPreference('a', 'clipboard'), true)
  writeSalesPreference('a', 'clipboard', false); writeSalesPreference('a', 'autoRefresh', false)
  writeSalesPreference('b', 'clipboard', true)
  assert.equal(readSalesPreference('a', 'clipboard'), false); assert.equal(readSalesPreference('a', 'autoRefresh'), false)
  assert.equal(readSalesPreference('b', 'clipboard'), true); assert.equal(readSalesPreference('b', 'autoRefresh'), true)
  writeSalesPreference('', 'clipboard', false); assert.equal(stored.size, 2)
})
test('broken or blocked storage does not prevent interaction', () => {
  globalThis.localStorage = { getItem: () => '{malformed', setItem: () => { throw new Error('blocked') } }
  assert.equal(readSalesPreference('a', 'clipboard'), true); assert.doesNotThrow(() => writeSalesPreference('a', 'clipboard', false))
  globalThis.localStorage = { getItem: () => { throw new Error('blocked') } }
  assert.equal(readSalesPreference('a', 'clipboard'), true)
})
