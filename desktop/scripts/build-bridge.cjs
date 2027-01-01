#!/usr/bin/env node
/**
 * scripts/build-bridge.cjs
 *
 * 用 Nuitka 把 bridge_server.py 编译为 bridge_server.exe，
 * 替换 resources/wechat-decrypt/bridge_server.exe，
 * 并更新 resources/wechat-decrypt/bridge-manifest.json 中的 sha256。
 *
 * 用法：
 *   node scripts/build-bridge.cjs
 *   node scripts/build-bridge.cjs --python python3.12
 *   node scripts/build-bridge.cjs --out D:\custom\out
 *
 * 依赖：
 *   - Nuitka 已安装（pip install nuitka）
 *   - Python 3.10+（与 Nuitka 版本匹配）
 *   - pycryptodome 已安装（pip install pycryptodome）
 */

'use strict'

const { spawnSync } = require('node:child_process')
const fs = require('node:fs')
const path = require('node:path')
const { createHash } = require('node:crypto')

// ---------------------------------------------------------------------------
// 参数解析
// ---------------------------------------------------------------------------
const argv = process.argv.slice(2)
function getArg(flag) {
  const i = argv.indexOf(flag)
  return i !== -1 && argv[i + 1] ? argv[i + 1] : null
}

const ROOT         = path.resolve(__dirname, '..')
const SRC_PY       = path.join(ROOT, 'resources', 'wechat-decrypt-bridge', 'bridge_server.py')
const DEST_DIR     = path.join(ROOT, 'resources', 'wechat-decrypt')
const DEST_EXE     = path.join(DEST_DIR, 'bridge_server.exe')
const MANIFEST     = path.join(DEST_DIR, 'bridge-manifest.json')
const OUT_DIR      = getArg('--out') || path.join(ROOT, 'build', 'bridge-nuitka')
const PYTHON       = getArg('--python') || 'python'

// ---------------------------------------------------------------------------
// 工具函数
// ---------------------------------------------------------------------------
function run(cmd, args, opts = {}) {
  console.log(`\n▶ ${cmd} ${args.join(' ')}`)
  const r = spawnSync(cmd, args, { stdio: 'inherit', shell: false, ...opts })
  if (r.error) throw r.error
  if (r.status !== 0) {
    throw new Error(`命令退出码 ${r.status}: ${cmd} ${args[0]}`)
  }
}

function sha256File(filePath) {
  const data = fs.readFileSync(filePath)
  return createHash('sha256').update(data).digest('hex')
}

function getPythonVersion() {
  const r = spawnSync(PYTHON, ['--version'], { encoding: 'utf8', shell: false })
  if (r.error || r.status !== 0) throw new Error(`Python 不可用: ${PYTHON}`)
  return (r.stdout || r.stderr || '').trim()
}

// ---------------------------------------------------------------------------
// 主流程
// ---------------------------------------------------------------------------
;(function main() {
  console.log('=== build-bridge: Nuitka 编译 bridge_server.py ===')

  // 检查源文件
  if (!fs.existsSync(SRC_PY)) {
    console.error(`✗ 找不到源文件: ${SRC_PY}`)
    process.exit(1)
  }

  // 检查 Python 和 Nuitka
  const pyVer = getPythonVersion()
  console.log(`Python: ${pyVer}`)
  const nuitkaCheck = spawnSync(PYTHON, ['-m', 'nuitka', '--version'], { encoding: 'utf8', shell: false })
  if (nuitkaCheck.error || nuitkaCheck.status !== 0) {
    console.error('✗ Nuitka 未安装，请运行: pip install nuitka')
    process.exit(1)
  }
  console.log(`Nuitka: ${(nuitkaCheck.stdout || '').split('\n')[0].trim()}`)

  // 创建输出目录
  fs.mkdirSync(OUT_DIR, { recursive: true })

  // Nuitka 编译参数
  const nuitkaArgs = [
    '-m', 'nuitka',
    '--standalone',
    '--onefile',
    `--output-dir=${OUT_DIR}`,
    '--output-filename=bridge_server.exe',
    '--windows-console-mode=attach',
    '--assume-yes-for-downloads',
    '--include-package=Crypto',
    '--nofollow-import-to=tkinter',
    '--nofollow-import-to=unittest',
    '--python-flag=no_site',
    SRC_PY,
  ]

  console.log('\n编译中（首次可能需要 3-10 分钟）...')
  run(PYTHON, nuitkaArgs, { cwd: OUT_DIR })

  // 找到编译产物
  const builtExe = path.join(OUT_DIR, 'bridge_server.exe')
  if (!fs.existsSync(builtExe)) {
    console.error(`✗ 编译完成但找不到产物: ${builtExe}`)
    console.error('  请检查 Nuitka 输出日志')
    process.exit(1)
  }

  // 计算 sha256
  const hash = sha256File(builtExe)
  console.log(`\nSHA256: ${hash}`)

  // 替换 exe
  fs.mkdirSync(DEST_DIR, { recursive: true })
  fs.copyFileSync(builtExe, DEST_EXE)
  console.log(`✓ 已替换: ${DEST_EXE}`)

  // 更新 manifest
  let manifest = {}
  try { manifest = JSON.parse(fs.readFileSync(MANIFEST, 'utf8')) } catch { /* 不存在则新建 */ }
  manifest.version = require('../package.json').version
  manifest.python = pyVer.replace(/^Python\s*/i, '')
  manifest.sha256 = { 'bridge_server.exe': hash }
  manifest.entry = { cmd: 'bridge_server.exe', args: ['--port', '0'] }
  manifest.built_at = new Date().toISOString()
  fs.writeFileSync(MANIFEST, JSON.stringify(manifest, null, 2) + '\n', 'utf8')
  console.log(`✓ 已更新: ${MANIFEST}`)

  console.log('\n✅ build-bridge 完成。现在可以运行 npm run dist 打包新安装包。')
})()

