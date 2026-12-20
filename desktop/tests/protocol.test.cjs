const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs/promises')
const os = require('node:os')
const path = require('node:path')
const { createRendererHandler, resolveRendererPath } = require('../lib/renderer-protocol.cjs')
const { normalizeServerUrl, readSettings, writeSettings } = require('../lib/settings.cjs')

test('server origin validation rejects ambiguous paths and insecure remote hosts', () => {
  assert.equal(normalizeServerUrl(' https://example.test:8443/ '), 'https://example.test:8443')
  assert.equal(normalizeServerUrl('http://127.0.0.1:8787'), 'http://127.0.0.1:8787')
  for (const value of ['http://example.test', 'https://u:p@example.test', 'https://example.test/api', 'https://example.test/?x=1', 'file:///tmp/app', 'https://example.test/#x', '']) {
    assert.throws(() => normalizeServerUrl(value), value)
  }
})

test('settings persist an origin and recover from a corrupt file without reusing an invalid target', async t => {
  const directory = await fs.mkdtemp(path.join(os.tmpdir(), 'dfh-settings-'))
  t.after(() => fs.rm(directory, { recursive: true, force: true }))
  assert.equal((await readSettings(directory)).serverUrl, '')
  await writeSettings(directory, 'https://example.test/')
  assert.equal((await readSettings(directory)).serverUrl, 'https://example.test')
  await fs.writeFile(path.join(directory, 'desktop-settings.json'), '{broken')
  assert.equal((await readSettings(directory)).serverUrl, '')
})

test('local renderer supports history reload, returns missing assets as 404, and denies traversal', async t => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'dfh-renderer-'))
  t.after(() => fs.rm(root, { recursive: true, force: true }))
  await fs.writeFile(path.join(root, 'index.html'), '<h1>local Vue</h1>')
  const handle = createRendererHandler({ origin: 'https://example.test', root, fetchRemote: () => { throw Error('unexpected remote') } })
  assert.equal(await (await handle(new Request('https://example.test/sales/add'))).text(), '<h1>local Vue</h1>')
  assert.equal((await handle(new Request('https://example.test/assets/missing.js'))).status, 404)
  assert.equal((await handle(new Request('https://example.test/anything.png'))).status, 404)
  assert.equal((await handle(new Request('https://example.test/logo.png', { method: 'POST' }))).status, 405)
  assert.equal(resolveRendererPath(root, '/%2e%2e%5cprivate'), null)
  assert.equal(resolveRendererPath(root, '/%00.txt'), null)
})

test('API retains exact request, upload body, cookies and streaming response without buffering', async () => {
  const request = new Request('https://example.test/api/wechat/submit?x=1', { method: 'POST', headers: { Cookie: 'session=fixture' }, body: '原始内容' })
  const response = new Response(new ReadableStream({ start(controller) { controller.enqueue(new TextEncoder().encode('event: ready\n\n')); controller.close() } }), { headers: { 'Content-Type': 'text/event-stream' } })
  const handle = createRendererHandler({ origin: 'https://example.test', root: __dirname, fetchRemote: async forwarded => {
    assert.equal(forwarded, request)
    assert.equal(forwarded.headers.get('cookie'), 'session=fixture')
    assert.equal(await forwarded.text(), '原始内容')
    return response
  } })
  assert.equal(await handle(request), response)
  assert.equal(await response.text(), 'event: ready\n\n')
})
