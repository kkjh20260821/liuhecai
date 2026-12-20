const fs = require('node:fs/promises')
const path = require('node:path')

const types = {
  '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg', '.webp': 'image/webp', '.gif': 'image/gif',
  '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2', '.txt': 'text/plain; charset=utf-8'
}
const csp = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:; object-src 'none'; frame-src 'none'; base-uri 'self'; form-action 'self'"

function resolveRendererPath(root, pathname) {
  let decoded
  try { decoded = decodeURIComponent(pathname) } catch { return null }
  if (decoded.includes('\\') || decoded.includes('\0') || decoded.split('/').includes('..')) return null
  const relative = decoded.replace(/^\/+/, '')
  const candidate = path.resolve(root, relative)
  if (candidate !== path.resolve(root) && !candidate.startsWith(path.resolve(root) + path.sep)) return null
  return candidate
}

function createRendererHandler({ origin, root, fetchRemote }) {
  return async function handle(request) {
    const url = new URL(request.url)
    // API traffic keeps its real origin, cookies, body and streaming response.
    // bypassCustomProtocolHandlers in main prevents recursion into this handler.
    if (url.origin !== origin || url.pathname === '/api' || url.pathname.startsWith('/api/') || url.pathname === '/health') {
      try { return await fetchRemote(request) }
      catch { return Response.json({ code: 'DESKTOP_NETWORK_ERROR', message: '无法连接服务器，请检查网络或服务器地址' }, { status: 502 }) }
    }
    if (!['GET', 'HEAD'].includes(request.method)) return new Response('Method not allowed', { status: 405 })
    let file = resolveRendererPath(root, url.pathname)
    if (!file) return new Response('Forbidden', { status: 403 })
    let data
    try {
      if (!(await fs.stat(file)).isFile()) throw Object.assign(new Error('not a file'), { code: 'ENOENT' })
      data = await fs.readFile(file)
    } catch {
      // Missing assets must stay 404; Vue history routes receive index.html.
      if (url.pathname.startsWith('/assets/') || path.extname(url.pathname)) return new Response('Not found', { status: 404 })
      file = path.join(root, 'index.html')
      try { data = await fs.readFile(file) }
      catch { return new Response('Vue build missing. Run npm run build:renderer.', { status: 503 }) }
    }
    return new Response(request.method === 'HEAD' ? null : data, {
      headers: {
        'Content-Type': types[path.extname(file).toLowerCase()] || 'application/octet-stream',
        'Content-Security-Policy': csp,
        'X-Content-Type-Options': 'nosniff',
        'Cache-Control': 'no-store'
      }
    })
  }
}

module.exports = { createRendererHandler, resolveRendererPath }
