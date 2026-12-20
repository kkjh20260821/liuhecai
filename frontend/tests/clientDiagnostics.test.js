import test from 'node:test'
import assert from 'node:assert/strict'
import { createClientDiagnostics } from '../src/domain/clientDiagnostics.js'

test('client diagnostics batches only failed or slow events and removes acknowledged rows', async () => {
  const account = { id: 'account-1' }
  const sent = []
  const diagnostics = createClientDiagnostics({
    getAccount: () => account,
    now: () => 1700000000000,
    makeTraceId: () => 'trace-0123456789ab',
    fetchImpl: async (_path, options) => {
      const body = JSON.parse(options.body); sent.push(body)
      const event = body.events[0]
      return { ok: true, json: async () => ({ code: 0, data: { accepted: 1, acceptedEventIds: [`${event.traceId}|${event.outcome}|${Date.parse(event.at)}`] } }) }
    }
  })
  diagnostics.record({ path: '/api/orders/123', method: 'GET', status: 500, durationMs: 4, outcome: 'HTTP_ERROR', accountId: account.id })
  assert.equal(diagnostics.pendingCount(), 1)
  await diagnostics.flush()
  assert.equal(sent.length, 1)
  assert.equal(sent[0].events[0].route, '/api/orders/{id}')
  assert.equal(diagnostics.pendingCount(), 0)
  diagnostics.dispose()
})

test('client diagnostics isolates account switches and never throws on telemetry transport failure', async () => {
  let account = { id: 'account-1' }
  const diagnostics = createClientDiagnostics({ getAccount: () => account, fetchImpl: async () => { throw new Error('offline') } })
  diagnostics.record({ path: '/ui', method: 'UI', status: 0, durationMs: 0, outcome: 'RUNTIME_ERROR', accountId: 'account-1' })
  account = { id: 'account-2' }
  await diagnostics.flush()
  assert.equal(diagnostics.pendingCount(), 1)
  diagnostics.record({ path: '/ui', method: 'UI', status: 0, durationMs: 0, outcome: 'RUNTIME_ERROR', accountId: 'account-2' })
  assert.equal(diagnostics.pendingCount(), 2)
  diagnostics.dispose()
})

test('client diagnostics caps queue and rejects diagnostic routes', () => {
  const diagnostics = createClientDiagnostics({ getAccount: () => ({ id: 'a' }) })
  for (let i = 0; i < 60; i++) diagnostics.record({ path: `/api/test/${i}`, method: 'GET', status: 400, durationMs: 1, outcome: 'HTTP_ERROR', accountId: 'a' })
  assert.equal(diagnostics.pendingCount(), 50)
  diagnostics.record({ path: '/api/diagnostics/client', method: 'POST', status: 500, durationMs: 1, outcome: 'HTTP_ERROR', accountId: 'a' })
  assert.equal(diagnostics.pendingCount(), 50)
  diagnostics.dispose()
})

test('client diagnostics persists only recent sanitized events and restores them', () => {
  const store = { value: '', getItem: () => store.value, setItem: (_key, value) => { store.value = value } }
  const account = { id: 'a' }
  const first = createClientDiagnostics({ getAccount: () => account, now: () => 1700000000000, storage: store, makeTraceId: () => 'trace-0123456789ab' })
  first.record({ path: '/api/orders/123', method: 'GET', status: 500, durationMs: 7, outcome: 'HTTP_ERROR', accountId: 'a' })
  first.dispose()
  const restored = createClientDiagnostics({ getAccount: () => account, now: () => 1700000000000, storage: store })
  assert.equal(restored.pendingCount(), 1)
  assert.equal(JSON.parse(store.value)[0].event.route, '/api/orders/{id}')
  restored.dispose()
})

test('client diagnostics prunes stale and future persisted rows before sending', () => {
  const now = 1700000000000
  const recent = new Date(now - 1000).toISOString()
  const stale = new Date(now - 86400000 - 1).toISOString()
  const future = new Date(now + 60001).toISOString()
  const event = (traceId, at) => ({
    accountId: 'a',
    event: { traceId, route: '/api/orders/1', page: '/orders', method: 'GET', status: 500, durationMs: 1, outcome: 'HTTP_ERROR', at, timings: {} }
  })
  const store = {
    value: JSON.stringify([event('trace-recent-01234', recent), event('trace-stale-01234', stale), event('trace-future-01234', future)]),
    getItem: () => store.value,
    setItem: (_key, value) => { store.value = value }
  }
  const diagnostics = createClientDiagnostics({ getAccount: () => ({ id: 'a' }), now: () => now, storage: store, fetchImpl: async () => ({ ok: false, json: async () => ({}) }) })
  assert.equal(diagnostics.pendingCount(), 1)
  diagnostics.dispose()
  const persisted = JSON.parse(store.value)
  assert.equal(persisted.length, 1)
  assert.equal(persisted[0].event.traceId, 'trace-recent-01234')
})
