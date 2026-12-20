import assert from 'node:assert/strict'
import { readFile, writeFile } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
import { isDeepStrictEqual } from 'node:util'
import { validateZodiac } from '../../frontend/src/domain/zodiac.js'

const base = process.argv[2] || 'http://127.0.0.1:5180'
const backup = process.argv[3]
if (!['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) throw Error('Local preview only')
if (!backup) throw Error('Pass the locked pre-restart backup path as the third argument')
const before = JSON.parse(await readFile(backup, 'utf8'))
const cookies = new Map()
const evidence = { observedAt: new Date().toISOString(), base, scope: 'Local login, read-only annual mapping checks and logout; no configuration or order writes' }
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
let admin = false, business = false
const year = new Date().getFullYear(), endpoint = '/api/admin/zodiac-configs/' + year
try {
  evidence.health = await call('/health')
  await call(endpoint, undefined, 401); evidence.anonymousDenied = true
  await call('/api/admin/auth/login', { username: process.env.DEMO_ADMIN_LOGIN || 'admin@example.test', password: process.env.DEMO_ADMIN_PASSWORD || 'ChangeAdmin_12345' }); admin = true
  const config = validateZodiac(await call(endpoint), year)
  evidence.adminConfig = { year, yearZodiac: config.yearZodiac, revision: config.revision, persisted: config.persisted, groupCount: config.groups.length }
  await call('/api/auth/access', { accessCode: process.env.DEMO_ACCESS_CODE || 'local-demo-gate' })
  await call('/api/auth/login', { username: process.env.DEMO_LOGIN || 'demo@example.test', password: process.env.DEMO_PASSWORD || 'ChangeMe_12345' }); business = true
  evidence.markets = []
  for (const lotteryCode of ['MACAU', 'HONGKONG']) {
    const query = '?lotteryCode=' + lotteryCode
    const current = await call('/api/current-issue' + query)
    const issueYear = Number(current.current.slice(0, 4))
    const effective = validateZodiac(await call('/api/zodiac-configs/' + issueYear), issueYear)
    const conditions = await call('/api/bets/quick/conditions' + query)
    const center = await call('/api/data-center/snapshot' + query)
    const version = { year: issueYear, yearZodiac: effective.yearZodiac, revision: effective.revision }
    assert.deepEqual(current.zodiacConfig, version)
    assert.deepEqual(center.zodiacConfig, version)
    assert.deepEqual(conditions.zodiacConfig, effective)
    for (const group of effective.groups) {
      assert.deepEqual(conditions.items.find(row => row.key === group.zodiac)?.numbers, group.numbers)
      for (const number of group.numbers) assert.equal(center.rows.find(row => row.number === number)?.zodiac, group.zodiac)
    }
    assert.ok(Array.isArray(current.winningNumbers))
    assert.equal(current.winningNumbers.length, current.numbers.length ? 7 : 0)
    evidence.markets.push({ lotteryCode, issue: current.current, config: version, verifiedNumbers: 49, previousWinningNumbers: current.winningNumbers.length })
  }
  evidence.served = []
  for (const [path, marker] of [['/src/components/AdminZodiac.vue', '保存当前配置'], ['/src/views/AdminView.vue', 'AdminZodiac']]) {
    const response = await fetch(base + path, { redirect: 'error', signal: AbortSignal.timeout(15000) })
    assert.equal(response.status, 200); assert.ok((await response.text()).includes(marker)); evidence.served.push(path)
  }
} finally {
  try { if (business) await call('/api/auth/logout', {}) }
  finally { if (admin) await call('/api/admin/auth/logout', {}) }
}
await call(endpoint, undefined, 401); evidence.loggedOut = true
const php = '$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after = JSON.parse(execFileSync('php', ['-r', php, resolve('backend/runtime/preview-final-20261125.json')], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, windowsHide: true }))
// Login rotates sessions and updates activity; every other root bucket must be unchanged.
const authentication = new Set(['sessions', 'gateSessions', 'rememberedSessions', 'authAttempts', 'adminSessions', 'adminAuthAttempts', 'identity'])
const keys = [...new Set([...Object.keys(before), ...Object.keys(after), 'issueCatalog', 'zodiacConfigs'])].filter(key => !authentication.has(key)).sort()
for (const key of keys) assert.ok(isDeepStrictEqual(after[key], before[key]), `Preserve ${key}`)
const identityWithoutActivity = value => Object.fromEntries(Object.entries(value || {}).filter(([key]) => !['lastLoginAt', 'lastActiveAt'].includes(key)))
assert.ok(isDeepStrictEqual(identityWithoutActivity(after.identity), identityWithoutActivity(before.identity)), 'Preserve identity except login activity')
evidence.preserved = { orders: after.orders.length, salespersons: after.salespersons.length, feedback: after.feedback.length, equalContentKeys: keys, identityExceptActivity: true, backup }
await writeFile('docs/verification/zodiac-preview-http.json', JSON.stringify(evidence, null, 2) + '\n')
console.log(JSON.stringify(evidence, null, 2))
