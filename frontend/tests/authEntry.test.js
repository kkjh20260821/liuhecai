import { test } from 'node:test'
import assert from 'node:assert/strict'
import { accessUsername, authenticatedAccount, authEntryRequest } from '../src/domain/authEntry.js'

test('entry and identity responses cannot advance login with incomplete or conflicting data', () => {
  assert.equal(accessUsername({ username: ' demo@example.test ', accepted: true }), 'demo@example.test')
  for (const payload of [null, [], {}, { username: '' }, { username: 'x', accepted: false }]) assert.throws(() => accessUsername(payload))
  const account = { id: 'account-1', login: 'demo@example.test', username: 'demo@example.test', roles: ['BOSS'], permissions: [], trialExpired: false }
  assert.equal(authenticatedAccount({ account }), account)
  for (const patch of [{ id: '' }, { id: null }, { username: 'other' }, { roles: null }, { roles: [] }, { permissions: null }, { roles: [''] }, { trialExpired: undefined }]) assert.throws(() => authenticatedAccount({ account: { ...account, ...patch } }))
  assert.throws(() => authenticatedAccount({ account: 'invalid' }))
})

test('auth timeout settles even when transport ignores abort and its late success is discarded', async () => {
  let resolve, signal
  const request = authEntryRequest(s => { signal = s; return new Promise(r => { resolve = r }) }, 15)
  await assert.rejects(request.promise, error => error.timeout === true && /超时/.test(error.message))
  assert.equal(signal.aborted, true)
  resolve({ late: true })
  await Promise.resolve()
})

test('leaving login settles cancellation without converting it to a timeout or losing successful data', async () => {
  let resolve, signal
  const request = authEntryRequest(s => { signal = s; return new Promise(r => { resolve = r }) })
  await Promise.resolve()
  request.cancel()
  await assert.rejects(request.promise, error => error.cancelled === true && error.timeout === false)
  assert.equal(signal.aborted, true)
  resolve({ late: true })
  const success = authEntryRequest(async () => ({ success: true }))
  assert.deepEqual(await success.promise, { success: true })
  success.cancel()
})
