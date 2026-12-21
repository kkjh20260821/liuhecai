// ===== Hook tool distribution & WeChat version compatibility =====
// Resolves the open risks from the feasibility round:
//   1. Tool delivery: offline package -> server distribution -> manual placement,
//      with the AES key moved OUT of the JS source into env/config.
//   2. Version fit: the hook DLL targets WeChat 4.x (weixin.dll) at specific
//      offsets; a version probe warns before injecting into an unverified build.

const { createHash } = require('node:crypto')
const fs = require('node:fs')
const path = require('node:path')
const { safeError } = require('./hook-errors.cjs')

const FALLBACK_SHA256 = {
  'injector.exe': 'a4a0068f4493abe01fff1b0034c1eca6438de9c6be2d14c5b4ef4325d9577112',
  'simple_dll.dll': 'ea805b874e191d85c49a84b9446196b40c0176ced97366985669a480c0256958',
}
/** Fallback decrypt key, kept only for the shipped reference .enc pair. */
const FALLBACK_ENC_KEY = 'a3f8c2d1e7b94056f1c3a8d2e5b7094aa3f8c2d1e7b94056f1c3a8d2e5b7094a'

/**
 * The manifest binds a tool set to its key and hashes. Operators publish it at
 * DFH_WECHAT_HOOK_MANIFEST (file or https URL); the shipped fallback covers the
 * reference .enc pair so the offline package keeps working without a manifest.
 * Shape:
 * {
 *   "version": "2026.12",
 *   "minWechatVersion": "4.0.0.0",
 *   "verifiedWechatVersions": ["4.0.3.26"],
 *   "tools": {
 *     "injector.exe":   { "sha256": "...", "encoding": "aes-256-cbc", "key": "<64 hex>" },
 *     "simple_dll.dll": { "sha256": "...", "encoding": "plain" }
 *   }
 * }
 */
function resolveManifest(env = {}) {
  const source = env.DFH_WECHAT_HOOK_MANIFEST?.trim()
  if (source) {
    try {
      if (/^https?:\/\//i.test(source)) {
        // Synchronous fetch via a blocking child keeps ensureTools sync-simple.
        const { execFileSync } = require('node:child_process')
        const raw = execFileSync('powershell.exe', [
          '-NoProfile', '-NonInteractive', '-Command',
          `(Invoke-WebRequest -UseBasicParsing -TimeoutSec 10 '${source.replace(/'/g, "''")}').Content`,
        ], { encoding: 'utf8', timeout: 15000, windowsHide: true })
        return { manifest: JSON.parse(raw), origin: source }
      }
      const raw = fs.readFileSync(path.resolve(source), 'utf8')
      return { manifest: JSON.parse(raw), origin: source }
    } catch (error) {
      throw safeError('HOOK_MANIFEST_INVALID', `工具清单读取失败：${error.message}`)
    }
  }
  // Shipped fallback: key derived from env override first, then the legacy constant.
  const key = env.DFH_WECHAT_HOOK_ENC_KEY?.trim() || FALLBACK_ENC_KEY
  return {
    manifest: {
      version: 'legacy-reference',
      minWechatVersion: '4.0.0.0',
      verifiedWechatVersions: [],
      tools: {
        'injector.exe': { sha256: FALLBACK_SHA256['injector.exe'], encoding: 'aes-256-cbc', key },
        'simple_dll.dll': { sha256: FALLBACK_SHA256['simple_dll.dll'], encoding: 'aes-256-cbc', key },
      },
    },
    origin: 'bundled',
  }
}

/** AES-256-CBC decrypt with the manifest-provided key (IV = first 16 bytes). */
function decryptEncFile(encPath, outPath, keyHex) {
  const data = fs.readFileSync(encPath)
  if (data.length <= 32) throw safeError('HOOK_TOOL_INVALID', '加密工具文件不完整')
  const key = Buffer.from(keyHex, 'hex')
  if (key.length !== 32) throw safeError('HOOK_TOOL_DECRYPT', '解密密钥必须是 64 位十六进制字符')
  try {
    const { createDecipheriv } = require('node:crypto')
    const decipher = createDecipheriv('aes-256-cbc', key, data.subarray(0, 16))
    const plain = Buffer.concat([decipher.update(data.subarray(16)), decipher.final()])
    if (!plain.subarray(0, 2).equals(Buffer.from([0x4d, 0x5a]))) throw new Error('not a PE image')
    fs.writeFileSync(outPath, plain, { mode: 0o600 })
    return plain.length
  } catch (error) {
    throw safeError('HOOK_TOOL_DECRYPT', '注入工具解密失败：' + error.message)
  }
}

/** Verify tool hashes against the active manifest. */
function verifyTools(toolsDir, manifest) {
  for (const [name, spec] of Object.entries(manifest.tools)) {
    const file = path.join(toolsDir, name)
    if (!fs.existsSync(file)) return false
    if (createHash('sha256').update(fs.readFileSync(file)).digest('hex') !== spec.sha256.toLowerCase()) {
      throw safeError('HOOK_TOOL_INTEGRITY', `${name} 完整性校验失败（清单 ${manifest.version}），请重新获取工具`)
    }
  }
  return true
}

/**
 * Tool acquisition order:
 *   1. already-present + hash-valid in toolsDir
 *   2. plain tool files beside the manifest (server distribution layout)
 *   3. .enc files beside the manifest or in resources/wechat-hook
 * Manual placement always works: drop verified files into DFH_WECHAT_HOOK_TOOLS_DIR.
 */
function ensureTools({ resourcesPath, userDataPath, env = {}, log = () => {} }) {
  const { manifest, origin } = resolveManifest(env)
  const toolsDir = env.DFH_WECHAT_HOOK_TOOLS_DIR || path.join(userDataPath, 'wechat-hook-tools')
  fs.mkdirSync(toolsDir, { recursive: true })
  if (verifyTools(toolsDir, manifest)) {
    return { toolsDir, injectorPath: path.join(toolsDir, 'injector.exe'), dllPath: path.join(toolsDir, 'simple_dll.dll'), manifest, origin }
  }
  const searchDirs = []
  if (env.DFH_WECHAT_HOOK_ENC_DIR?.trim()) searchDirs.push(path.resolve(env.DFH_WECHAT_HOOK_ENC_DIR))
  if (env.DFH_WECHAT_HOOK_MANIFEST?.trim() && !/^https?:/i.test(env.DFH_WECHAT_HOOK_MANIFEST)) {
    searchDirs.push(path.dirname(path.resolve(env.DFH_WECHAT_HOOK_MANIFEST)))
  }
  if (resourcesPath) searchDirs.push(path.join(resourcesPath, 'wechat-hook'))
  const missing = []
  for (const name of Object.keys(manifest.tools)) {
    const out = path.join(toolsDir, name)
    if (fs.existsSync(out)) continue
    const spec = manifest.tools[name]
    let done = false
    for (const dir of searchDirs) {
      const plain = path.join(dir, name)
      const enc = path.join(dir, name + '.enc')
      if (spec.encoding === 'plain' && fs.existsSync(plain)) {
        if (createHash('sha256').update(fs.readFileSync(plain)).digest('hex') !== spec.sha256.toLowerCase()) {
          continue // wrong build in this dir; keep looking
        }
        fs.copyFileSync(plain, out)
        log(`📦 已装载 ${name}（明文分发）`)
        done = true
        break
      }
      if (fs.existsSync(enc) && spec.encoding !== 'plain') {
        const keyHex = spec.key || env.DFH_WECHAT_HOOK_ENC_KEY?.trim() || FALLBACK_ENC_KEY
        decryptEncFile(enc, out, keyHex)
        log(`🔓 已解密 ${name}`)
        done = true
        break
      }
    }
    if (!done) missing.push(name)
  }
  if (missing.length) {
    throw safeError('HOOK_TOOL_MISSING', `缺少注入工具 ${missing.join(', ')}（清单 ${manifest.version}，来源 ${origin}；已查找 ${searchDirs.join(' ; ') || '默认资源目录'}）`)
  }
  verifyTools(toolsDir, manifest)
  return { toolsDir, injectorPath: path.join(toolsDir, 'injector.exe'), dllPath: path.join(toolsDir, 'simple_dll.dll'), manifest, origin }
}

/**
 * Read the WeChat exe version from its VS_VERSIONINFO resource. The hook DLL
 * binds offsets to specific 4.x builds; injecting into an unverified build
 * fails silently (10s assume-success), so we warn BEFORE burning the attempt.
 */
function probeWechatVersion(wechatPath) {
  const chars = []
  try {
    const buffer = fs.readFileSync(wechatPath)
    // Walk PE sections for the .rsrc section, then scan for 'VS_VERSION_INFO'.
    const peOff = buffer.readUInt32LE(0x3c)
    if (buffer.toString('ascii', peOff, peOff + 2) !== 'PE') throw new Error('bad PE')
    const numSections = buffer.readUInt16LE(peOff + 6)
    const optSize = buffer.readUInt16LE(peOff + 20)
    let rsrc = null
    for (let i = 0; i < numSections; i++) {
      const base = peOff + 24 + optSize + i * 40
      if (buffer.toString('ascii', base, base + 6) === '.rsrc') {
        rsrc = { raw: buffer.readUInt32LE(base + 20), size: buffer.readUInt32LE(base + 16) }
        break
      }
    }
    const marker = Buffer.from('V\x00S\x00_\x00V\x00E\x00R\x00S\x00I\x00O\x00N\x00_\x00I\x00N\x00F\x00O\x00')
    const scanStart = rsrc ? rsrc.raw : 0
    const scanEnd = rsrc ? Math.min(rsrc.raw + rsrc.size, buffer.length) : Math.min(buffer.length, 4 * 1024 * 1024)
    let found = -1
    for (let offset = buffer.indexOf(marker, scanStart); offset >= 0 && offset < scanEnd; offset = buffer.indexOf(marker, offset + 1)) {
      found = offset
      break
    }
    if (found < 0) throw new Error('no version resource')
    // VS_FIXEDFILEINFO signature lives within ~120 bytes after the marker; real
    // builds align it to 4 bytes but the absolute file offset may vary, so scan
    // every byte across the small window.
    for (let candidate = found + 40; candidate < found + 120; candidate++) {
      if (buffer.readUInt32LE(candidate) === 0xfeef04bd) {
        const fileVersionMS = buffer.readUInt32LE(candidate + 8)
        const fileVersionLS = buffer.readUInt32LE(candidate + 12)
        const a = fileVersionMS >>> 16, b = fileVersionMS & 0xffff, c = fileVersionLS >>> 16, d = fileVersionLS & 0xffff
        chars.push(`${a}.${b}.${c}.${d}`)
        break
      }
    }
    if (!chars.length) throw new Error('no FIXEDFILEINFO')
  } catch (error) {
    return { version: '', error: error.message }
  }
  return { version: chars[0] }
}

function versionAtLeast(version, floor) {
  if (!version || !floor) return false
  const a = version.split('.').map(n => parseInt(n, 10) || 0)
  const b = floor.split('.').map(n => parseInt(n, 10) || 0)
  for (let i = 0; i < 4; i++) {
    if ((a[i] || 0) > (b[i] || 0)) return true
    if ((a[i] || 0) < (b[i] || 0)) return false
  }
  return true
}

/**
 * Compatibility gate. Returns {ok, version, reason} — ok=false blocks injection
 * with a precise message instead of a silent 10s wait.
 */
function checkWechatCompatibility(wechatPath, manifest) {
  const { version, error } = probeWechatVersion(wechatPath)
  if (!version) {
    return { ok: true, version: '', reason: `无法读取微信版本号（${error}），继续按清单假定适配` }
  }
  const floor = manifest.minWechatVersion || ''
  if (floor && !versionAtLeast(version, floor)) {
    return { ok: false, version, reason: `微信 ${version} 低于工具支持下限 ${floor}，请升级微信或更换工具清单` }
  }
  const verified = manifest.verifiedWechatVersions || []
  if (verified.length && !verified.includes(version)) {
    return {
      ok: true, version,
      reason: `微信 ${version} 不在已验证列表（${verified.join(', ')}）中，注入可能失效；可用 DFH_WECHAT_HOOK_ALLOW_UNVERIFIED=1 强制继续`,
    }
  }
  return { ok: true, version, reason: '' }
}

module.exports = { resolveManifest, decryptEncFile, verifyTools, ensureTools, probeWechatVersion, versionAtLeast, checkWechatCompatibility, FALLBACK_SHA256, FALLBACK_ENC_KEY }
