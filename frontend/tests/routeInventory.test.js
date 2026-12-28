import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

const root = path.resolve(import.meta.dirname, '..', '..')
const routes = JSON.parse(fs.readFileSync(path.join(root, 'docs/evidence/routes-static-2026-11-27.json'), 'utf8'))
const liveRoutes = JSON.parse(fs.readFileSync(path.join(root, 'docs/evidence/live-route-runtime-2026-11-27.json'), 'utf8'))
const localRoutes = JSON.parse(fs.readFileSync(path.join(root, 'docs/evidence/local-route-runtime-2026-11-27.json'), 'utf8'))
const routerSource = fs.readFileSync(path.join(import.meta.dirname, '..', 'src/router.js'), 'utf8')
const workspaceSource = fs.readFileSync(path.join(import.meta.dirname, '..', 'src/domain/wechatWorkspaceEntry.js'), 'utf8')
const localSource = `${routerSource}\n${workspaceSource}`

const viteConfig = fs.readFileSync(path.join(import.meta.dirname, '..', 'vite.config.js'), 'utf8')
const adminDefault = name => viteConfig.match(new RegExp(`${name === 'ADMIN_PATH' ? 'adminPath' : 'ledgerPath'} = valid\\([^)]*\\) \\|\\| '([^']+)'`))?.[1]

function routeLiteral(pathname) {
  if ([adminDefault('ADMIN_PATH'), adminDefault('LEDGER_PATH')].some(base => base && (pathname === base || pathname.startsWith(`${base}/`)))) {
    const constant = pathname === adminDefault('ADMIN_PATH') || pathname.startsWith(`${adminDefault('ADMIN_PATH')}/`) ? 'ADMIN_PATH' : 'LEDGER_PATH'
    const suffix = pathname.slice(adminDefault(constant).length)
    const tokens = suffix === '' ? [`path: ${constant}`, `path: \`${constant}\``] : [`path: \`\${${constant}}${suffix}\``]
    return tokens.some(token => routerSource.includes(token)) && routerSource.includes(`from './domain/adminPaths'`)
  }
  return [`path: '${pathname}'`, `path: "${pathname}"`, `path: \`${pathname}\``].some(token => routerSource.includes(token))
}

test('every discovered static source route is mounted or intentionally redirected locally', () => {
  assert.equal(routes.length, 25)
  const missing = routes.map(row => row.path).filter(pathname => {
    if (pathname === '/wechat-auto-prototype') return !workspaceSource.includes(`WECHAT_WORKSPACE_PATH = '${pathname}'`) || !routerSource.includes('path: WECHAT_WORKSPACE_PATH')
    return !routeLiteral(pathname)
  })
  assert.deepEqual(missing, [])
})

test('source catch-all routes retain local redirect coverage', () => {
  for (const pathname of ['/banks/add', '/zodiac-config/:pathMatch(.*)*', '/admin/:pathMatch(.*)*', '/:pathMatch(.*)*']) {
    assert.equal(routeLiteral(pathname), true, pathname)
  }
})

test('live route evidence covers each concrete route without successful mutation requests', () => {
  const concreteRoutes = routes.map(row => row.path).filter((value, index, all) => all.indexOf(value) === index && !value.includes(':pathMatch'))
  assert.equal(liveRoutes.routeCount, concreteRoutes.length)
  assert.equal(liveRoutes.routes.length, concreteRoutes.length)
  assert.deepEqual(liveRoutes.pageErrors, [])
  for (const row of liveRoutes.routes) {
    assert.equal(row.navigationStatus, 200, row.requestedPath)
    assert.equal(row.navigationError, null, row.requestedPath)
    for (const request of row.apiResponses) assert.ok(['GET', 'HEAD', 'OPTIONS'].includes(request.method), `${row.requestedPath}: ${request.method} ${request.path}`)
  }
  assert.ok(liveRoutes.blockedMutations.length > 0)
  assert.ok(liveRoutes.blockedMutations.every(request => !['GET', 'HEAD', 'OPTIONS'].includes(request.method)))

  assert.equal(localRoutes.routeCount, concreteRoutes.length)
  assert.equal(localRoutes.routes.length, concreteRoutes.length)
  assert.deepEqual(localRoutes.pageErrors, [])
  for (const row of localRoutes.routes) {
    assert.equal(row.navigationStatus, 200, row.requestedPath)
    assert.equal(row.navigationError, null, row.requestedPath)
    for (const request of row.apiResponses) assert.ok(['GET', 'HEAD', 'OPTIONS'].includes(request.method), `${row.requestedPath}: ${request.method} ${request.path}`)
  }
  assert.ok(localRoutes.blockedMutations.length > 0)
  assert.ok(localRoutes.blockedMutations.every(request => !['GET', 'HEAD', 'OPTIONS'].includes(request.method)))
})
