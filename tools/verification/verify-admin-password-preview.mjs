import assert from 'node:assert/strict'
import { readFile, writeFile } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
import { normalizeAudit } from '../../frontend/src/domain/adminAudit.js'

const base = process.argv[2] || 'http://127.0.0.1:5180'
if (!['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) throw Error('Local preview only')
const cookies = new Map()
const evidence = { observedAt: new Date().toISOString(), base, scope: 'Local persisted administrator login and read-only checks; never change preview password' }
async function call(path, body, expected = 200) {
  const response = await fetch(base + path, {
    method: body ? 'POST' : 'GET', redirect: 'error', signal: AbortSignal.timeout(15000),
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Origin: base, Cookie: [...cookies].map(([k, v]) => `${k}=${v}`).join('; ') },
    body: body ? JSON.stringify(body) : undefined
  })
  for (const value of response.headers.getSetCookie()) {
    const pair = value.split(';')[0], i = pair.indexOf('='); cookies.set(pair.slice(0, i), pair.slice(i + 1))
  }
  assert.equal(response.status, expected, path)
  const result = await response.json()
  if (expected === 200 && 'code' in result) assert.equal(result.code, 0, path)
  return result.data ?? result
}
let loggedIn = false
try {
  evidence.health = await call('/health')
  await call('/api/admin/audit-logs', undefined, 401); evidence.anonymousDenied = true
  await call('/api/admin/auth/login', { username: process.env.DEMO_ADMIN_LOGIN || 'admin@example.test', password: process.env.DEMO_ADMIN_PASSWORD || 'ChangeAdmin_12345' })
  loggedIn = true
  const audit = normalizeAudit(await call('/api/admin/audit-logs'))
  assert.equal(audit.pageSize, 50)
  evidence.audit = { total: audit.total, readOnly: audit.readOnly, timezone: audit.timezone, pageSize: audit.pageSize, omittedCount: audit.omittedCount }
  const legacy = normalizeAudit(await call('/api/admin/audit'))
  assert.equal(legacy.total, audit.total); assert.equal(legacy.pageSize, 20)
  await call('/api/admin/audit-logs?page=0', undefined, 422); evidence.invalidPageDenied = true
  const source = await fetch(base + '/src/components/AdminPasswordDialog.vue')
  assert.equal(source.status, 200); assert.ok((await source.text()).includes('修改登录密码'))
  evidence.servedNewComponent = true
} finally {
  if (loggedIn) await call('/api/admin/auth/logout', {})
}
await call('/api/admin/audit-logs', undefined, 401); evidence.loggedOut = true
const backup = 'backend/runtime/preview-before-admin-password-restart-20261125.json'
const before = JSON.parse(await readFile(backup, 'utf8'))
const php = '$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after = JSON.parse(execFileSync('php', ['-r', php, resolve('backend/runtime/preview-final-20261125.json')], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, windowsHide: true }))
const keys = ['orders', 'salespersons', 'feedback', 'accountBusiness', 'quickTasks', 'orderRevisions', 'orderActions', 'payments', 'walletReceipts', 'members', 'walletBalances', 'walletLedger', 'membershipCatalog', 'membershipCatalogReceipts', 'membershipCatalogAudit', 'adminAudit', 'adminMemberAudit']
for (const key of keys) assert.deepEqual(after[key], before[key], `Preserve ${key}`)
const credentialKeys = Object.keys(after.adminCredentials || {})
assert.ok(credentialKeys.length > 0)
assert.ok(credentialKeys.every(key =>
  typeof after.adminCredentials[key].passwordHash === 'string' &&
  after.adminCredentials[key].passwordHash.startsWith('$2y$')
))
if (before.adminCredentials) assert.deepEqual(after.adminCredentials, before.adminCredentials)
evidence.savedCredentials = { count: credentialKeys.length, hashOnly: true, passwordChanged: false }
evidence.preserved = { orders: after.orders.length, salespersons: after.salespersons.length, feedback: after.feedback.length, equalContentKeys: keys, backup }
await writeFile('docs/verification/admin-password-preview-http.json', JSON.stringify(evidence, null, 2) + '\n')
console.log(JSON.stringify(evidence, null, 2))
