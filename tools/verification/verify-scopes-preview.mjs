import assert from 'node:assert/strict'
import { readFile, writeFile } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'

// Uses a separate local session, previews only, and verifies existing business data after logout.
const base = process.argv[2] || 'http://127.0.0.1:5180'
if (!['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) throw new Error('Local preview only')
const statePath = resolve('backend/runtime/preview-final-20261125.json')
const before = JSON.parse(await readFile('backend/runtime/preview-before-scopes-20261125.json', 'utf8'))
const cookies = new Map()
async function request(path, body) {
  const response = await fetch(base + path, { method: body ? 'POST' : 'GET', redirect: 'error', signal: AbortSignal.timeout(15000),
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Origin: base, Cookie: [...cookies].map(([k, v]) => `${k}=${v}`).join('; ') },
    body: body ? JSON.stringify(body) : undefined })
  for (const cookie of response.headers.getSetCookie()) { const pair = cookie.split(';')[0], at = pair.indexOf('='); cookies.set(pair.slice(0, at), pair.slice(at + 1)) }
  const result = await response.json()
  assert.equal(response.status, 200, `${path} HTTP`)
  if ('code' in result) assert.equal(result.code, 0, `${path} code`)
  return result.data ?? result
}
let loggedIn = false
const evidence = { observedAt: new Date().toISOString(), base, scope: 'Local authenticated preview/trace; no queue/order submission' }
try {
  evidence.health = await request('/health')
  await request('/api/auth/access', { accessCode: process.env.DEMO_ACCESS_CODE || 'local-demo-gate' })
  await request('/api/auth/login', { username: process.env.DEMO_LOGIN || 'demo@example.test', password: process.env.DEMO_PASSWORD || 'ChangeMe_12345', remember: false })
  loggedIn = true
  const rawText = '特码 01 每注10 02 每注20'
  const preview = await request('/api/bets/quick/preview', { rawText })
  assert.deepEqual(preview.selectionAmounts, [10, 20]); assert.equal(preview.totalAmount, 30)
  const trace = await request('/api/bets/quick/trace', { rawText })
  assert.deepEqual(trace.parseResult.clauses.map(c => c.totalAmount), [10, 20])
  assert.equal(trace.ruleSetVersion, 'local-trace-20261125-v4')
  const ambiguous = await request('/api/bets/quick/trace', { rawText: '三中三 01 02 03 04 每组10' })
  assert.equal(ambiguous.parseResult.status, 'AMBIGUOUS'); assert.equal(ambiguous.saveable, false)
  assert.equal(ambiguous.executableTotal, 40); assert.equal(ambiguous.parseResult.recognizedAmount, 0)
  const mixed = await request('/api/bets/quick/preview', { rawText: '平特肖 鼠 各肖10 牛 各肖20' })
  assert.equal(mixed.playCode, 'MIXED'); assert.deepEqual(mixed.selectionAmounts, [10, 5, 5, 5, 5])
  evidence.preview = preview
  evidence.trace = { version: trace.ruleSetVersion, amounts: trace.parseResult.clauses.map(c => c.totalAmount), canonicalCommands: trace.canonicalCommands }
  evidence.ambiguous = { status: ambiguous.parseResult.status, saveable: ambiguous.saveable, total: ambiguous.executableTotal, recognized: ambiguous.parseResult.recognizedAmount }
  evidence.mixed = { betCount: mixed.betCount, totalAmount: mixed.totalAmount, amounts: mixed.selectionAmounts }
} finally {
  if (loggedIn) { await request('/api/auth/logout', {}); evidence.loggedOut = true }
}
// Read in the same shared-lock discipline as JsonStore, without running a constructor/migration.
const php = '$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after = JSON.parse(execFileSync('php', ['-r', php, statePath], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, windowsHide: true }))
for (const key of ['orders', 'salespersons', 'feedback', 'accountBusiness', 'quickTasks', 'orderRevisions', 'orderActions', 'payments', 'walletReceipts']) assert.deepEqual(after[key], before[key], `Preserve ${key}`)
evidence.preserved = { orders: after.orders.length, salespersons: after.salespersons.length, feedback: after.feedback.length, businessBucketsEqual: true }
await writeFile('docs/verification/scopes-preview-http.json', JSON.stringify(evidence, null, 2))
console.log(JSON.stringify({ health: evidence.health, version: evidence.trace.version, preserved: evidence.preserved, loggedOut: evidence.loggedOut }))
