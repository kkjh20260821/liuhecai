const { spawnSync } = require('node:child_process')
const path = require('node:path')
const fs = require('node:fs')

const frontend = path.resolve(__dirname, '../../frontend')
const vite = path.join(frontend, 'node_modules/vite/bin/vite.js')
if (!fs.existsSync(vite)) throw new Error('先在 frontend 目录执行 npm ci')
const result = spawnSync(process.execPath, [vite, 'build', '--outDir', '../desktop/renderer', '--emptyOutDir', '--base', '/'], {
  cwd: frontend,
  stdio: 'inherit',
  env: { ...process.env, VITE_API_BASE: '' }
})
process.exit(result.status ?? 1)
