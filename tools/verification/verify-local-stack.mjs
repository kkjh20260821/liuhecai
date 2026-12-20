import assert from 'node:assert/strict'
import { writeFile } from 'node:fs/promises'

// Read-only deployment probe. It never logs in or sends business mutations.
const frontend = process.argv[2] || 'http://127.0.0.1:5180'
const backend = process.argv[3] || 'http://127.0.0.1:8896'
for (const target of [frontend, backend]) {
  const url = new URL(target)
  assert.ok(['127.0.0.1', 'localhost'].includes(url.hostname), `local target required: ${target}`)
}
const evidence = { observedAt: new Date().toISOString(), frontend, backend, scope: 'Local health and unauthenticated read boundary; no login or mutation' }
async function probe(base, path, expected, label) {
  const response = await fetch(base + path, { redirect: 'error', signal: AbortSignal.timeout(10000) })
  assert.equal(response.status, expected, `${label}: ${response.status}`)
  return { status: response.status, contentType: response.headers.get('content-type') || '' }
}
evidence.frontend = {
  root: await probe(frontend, '/', 200, 'frontend root'),
  download: await probe(frontend, '/download', 200, 'frontend download route')
}
evidence.backend = {
  health: await probe(backend, '/health', 200, 'backend health'),
  anonymousSession: await probe(backend, '/api/auth/me', 401, 'anonymous session boundary'),
  anonymousRecordingStatus: await probe(backend, '/api/system/recording-status', 401, 'recording status authentication boundary'),
  anonymousIssueEvents: await probe(backend, '/api/current-issue/events', 401, 'issue event authentication boundary'),
  anonymousBetUpdates: await probe(backend, '/api/bets/updates', 401, 'bet event authentication boundary'),
  anonymousAdminIssueEvents: await probe(backend, '/api/admin/data-center/current-issue/events', 401, 'admin issue event authentication boundary'),
  anonymousIssue: await probe(backend, '/api/current-issue?lotteryCode=MACAU', 401, 'anonymous business boundary')
}
const health = await (await fetch(backend + '/health', { signal: AbortSignal.timeout(10000) })).json()
assert.ok(health.code === 0 || health.code === '0', `unexpected health code: ${health.code}`)
assert.equal(health.data?.status, 'ok')
evidence.storage = health.data?.storage || null
await writeFile('docs/verification/local-stack-health.json', JSON.stringify(evidence, null, 2) + '\n')
console.log(JSON.stringify(evidence, null, 2))
