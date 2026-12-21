// P1-B: optional Windows Defender exclusion for the decrypted hook-tool dir,
// mirroring the reference client's behaviour. Off by default; the UAC prompt
// only fires once per directory (marker file), and failures are non-fatal.
const { execFileSync } = require('node:child_process')
const fs = require('node:fs')
const path = require('node:path')
const { safeError } = require('./hook-errors.cjs')

/**
 * Add dirPath to the Defender exclusion list when DFH_WECHAT_HOOK_DEFENDER_EXCLUSION=1.
 * Skips silently when: the switch is off, already marked, or on non-Windows.
 * Throws HOOK_DEFENDER_DENIED only on an explicit elevation failure with the
 * switch enabled — callers treat it as a warning, not a start blocker.
 */
function addDefenderExclusion(dirPath, { env = {}, log = () => {}, platform = process.platform, execFile = execFileSync } = {}) {
  if (env.DFH_WECHAT_HOOK_DEFENDER_EXCLUSION !== '1') return { skipped: 'switch-off' }
  if (platform !== 'win32') return { skipped: 'non-windows' }
  const marker = path.join(dirPath, '.defender_excluded')
  if (fs.existsSync(marker)) return { skipped: 'already-excluded' }
  log(`🛡️ 将目录加入 Defender 排除（会弹 UAC 确认）: ${dirPath}`)
  const safePath = dirPath.replace(/'/g, "''")
  const script = path.join(dirPath, '_add_exclusion.ps1')
  fs.writeFileSync(script, `Add-MpPreference -ExclusionPath '${safePath}'\n`)
  try {
    execFile('powershell.exe', [
      '-NoProfile', '-Command',
      `Start-Process powershell -ArgumentList '-ExecutionPolicy Bypass -File "${script.replace(/"/g, '\\"')}"' -Verb RunAs -Wait`,
    ], { timeout: 60000, windowsHide: false })
    fs.writeFileSync(marker, new Date().toISOString())
    log('✅ Defender 排除已添加')
    return { excluded: true }
  } catch (error) {
    log(`⚠️ Defender 排除失败（可能拒绝了 UAC）：${error.message.split('\n')[0]}。工具可能被杀软隔离。`)
    return { excluded: false, error: error.message }
  } finally {
    try { fs.unlinkSync(script) } catch { /* best effort */ }
  }
}

module.exports = { addDefenderExclusion }
