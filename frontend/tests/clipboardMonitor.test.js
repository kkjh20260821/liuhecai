import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createClipboardMonitor } from '../src/domain/clipboardMonitor.js'

const deferred = () => { let resolve, reject; const promise = new Promise((yes, no) => { resolve = yes; reject = no }); return { promise, resolve, reject } }
function fixture() {
  const f = { text: 'existing clipboard', reads: 0, owner: 'A', ready: true, accepted: [], statuses: [] }
  f.read = async () => f.text
  f.monitor = createClipboardMonitor({ readText: () => { f.reads++; return f.read() }, context: () => f.owner, ready: () => f.ready,
    accept: async (text, valid) => { f.accepted.push({ text, valid }) }, state: status => f.statuses.push(status) })
  return f
}
test('baseline never submits; identical consecutive content is suppressed; new and returning content submit once', async () => {
  const f = fixture(); assert.equal(await f.monitor.start(), true)
  await f.monitor.poll(); assert.equal(f.accepted.length, 0)
  f.text = '特码 01 各10'; await f.monitor.poll(); await f.monitor.poll()
  assert.deepEqual(f.accepted.map(x => x.text), ['特码 01 各10'])
  f.text = '特码 02 各10'; await f.monitor.poll(); f.text = '特码 01 各10'; await f.monitor.poll()
  assert.equal(f.accepted.length, 3)
})
test('busy periods skip reads and overlapping polls remain serial', async () => {
  const f = fixture(); await f.monitor.start(); f.ready = false
  await f.monitor.poll(); assert.equal(f.reads, 1)
  f.ready = true; const pending = deferred(); f.read = () => pending.promise
  const first = f.monitor.poll(); await f.monitor.poll(); assert.equal(f.reads, 2)
  pending.resolve('next'); await first; assert.equal(f.accepted.length, 1)
})
test('stop invalidates a pending read and pending baseline', async () => {
  const f = fixture(); await f.monitor.start(); const pending = deferred(); f.read = () => pending.promise
  const poll = f.monitor.poll(); f.monitor.stop(); pending.resolve('late'); await poll
  assert.equal(f.accepted.length, 0); assert.equal(f.monitor.enabled, false)
  const baseline = deferred(); f.read = () => baseline.promise
  const starting = f.monitor.start(); f.monitor.stop(); baseline.resolve('late baseline')
  assert.equal(await starting, false); assert.equal(f.monitor.enabled, false)
})
test('context changes during a read discard text and rebaseline it for the new owner', async () => {
  const f = fixture(); await f.monitor.start(); const pending = deferred(); f.read = () => pending.promise
  const poll = f.monitor.poll(); f.owner = 'B'; pending.resolve('old owner input'); await poll
  f.read = async () => 'old owner input'; await f.monitor.poll(); assert.equal(f.accepted.length, 0)
  f.read = async () => 'new owner input'; await f.monitor.poll(); assert.equal(f.accepted.length, 1)
})
test('submission validity expires on stop, restart, or intake context version changes', async () => {
  const f = fixture(); await f.monitor.start(); f.text = 'one'; await f.monitor.poll()
  assert.equal(f.accepted[0].valid(), true); f.owner = 'A:v2'; assert.equal(f.accepted[0].valid(), false)
  f.text = 'two'; await f.monitor.poll(); f.monitor.stop(); assert.equal(f.accepted[1].valid(), false)
  await f.monitor.start(); assert.equal(f.accepted[1].valid(), false)
})
test('permission rejection and unsupported browser leave the monitor disabled; retry can recover', async () => {
  const f = fixture(); f.read = async () => { throw new Error('denied') }
  assert.equal(await f.monitor.start(), false); assert.equal(f.monitor.enabled, false)
  assert.match(f.statuses.at(-1).message, /权限/)
  f.read = async () => { throw { code: 'CLIPBOARD_UNAVAILABLE' } }
  assert.equal(await f.monitor.start(), false); assert.match(f.statuses.at(-1).message, /不支持/)
  f.read = async () => 'recovered'; assert.equal(await f.monitor.start(), true); assert.equal(f.accepted.length, 0)
})
test('a newer baseline wins over an older unresolved start', async () => {
  const f = fixture(), pending = deferred(); f.read = () => pending.promise
  const old = f.monitor.start(); f.read = async () => 'new baseline'; await f.monitor.start()
  pending.resolve('old baseline'); assert.equal(await old, false)
  await f.monitor.poll(); assert.equal(f.accepted.length, 0)
})
test('becoming busy during a read defers the new text until ready again', async () => {
  const f = fixture(); await f.monitor.start(); const pending = deferred(); f.read = () => pending.promise
  const poll = f.monitor.poll(); f.ready = false; pending.resolve('deferred text'); await poll
  assert.equal(f.accepted.length, 0); f.ready = true; await f.monitor.poll(); assert.equal(f.accepted.length, 1)
})
