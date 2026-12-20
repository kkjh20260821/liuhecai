import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { readFile, writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import { createHash } from 'node:crypto'

// Read-only check of the existing local preview. No session, clipboard, or order writes.
const base = process.argv[2] || 'http://127.0.0.1:5180'
if (!['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) throw new Error('Local preview only')
const evidence = { observedAt: new Date().toISOString(), base, scope: 'Health and actively served frontend; locked comparison of business data; no login or mutation' }
async function get(path) {
  const response = await fetch(base + path, { redirect: 'error', signal: AbortSignal.timeout(15000) })
  assert.equal(response.status, 200, path)
  return response.text()
}
evidence.health = JSON.parse(await get('/health'))
const probes = [
  ['/src/main.js', 'sales-workbench.css'],
  ['/src/sales-workbench.css', '.intake-workbench.tema-workspace .sales-results-scroll'],
  ['/src/components/QuickEntry.vue', 'createClipboardMonitor'],
  ['/src/components/OrderList.vue', 'backgroundRefresh']
]
evidence.served = []
for (const [path, marker] of probes) {
  const body = await get(path)
  assert.ok(body.includes(marker), path)
  evidence.served.push({ path, markerPresent: true, sha256: createHash('sha256').update(body).digest('hex') })
}
const baseline = JSON.parse(await readFile('backend/runtime/preview-before-scopes-20261125.json', 'utf8'))
const php = '$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const current = JSON.parse(execFileSync('php', ['-r', php, resolve('backend/runtime/preview-final-20261125.json')], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, windowsHide: true }))
const keys = ['orders', 'salespersons', 'feedback', 'accountBusiness', 'quickTasks', 'orderRevisions', 'orderActions', 'payments', 'walletReceipts']
for (const key of keys) assert.deepEqual(current[key], baseline[key], `Preserve ${key}`)
evidence.preserved = { orders: current.orders.length, salespersons: current.salespersons.length, feedback: current.feedback.length, equalContentKeys: keys }
await writeFile('docs/verification/workbench-preview-http.json', JSON.stringify(evidence, null, 2) + '\n')
console.log(JSON.stringify(evidence, null, 2))
