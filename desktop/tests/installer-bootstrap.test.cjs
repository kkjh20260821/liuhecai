const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const { createHash } = require('node:crypto')
const { installerPayload } = require('../scripts/wrap-installer.cjs')
const bootstrapSource = fs.readFileSync(path.join(__dirname, '../scripts/installer-bootstrap.cs'), 'utf8')

function wrappedInstaller() {
  const payload = Buffer.from('MZ installer fixture')
  const trailer = Buffer.alloc(56)
  trailer.writeBigUInt64LE(BigInt(payload.length))
  createHash('sha256').update(payload).digest().copy(trailer, 8)
  trailer.write('DFH_NSIS_BOOT_V1', 40, 'ascii')
  return { payload, data: Buffer.concat([Buffer.from('MZ bootstrap fixture'), payload, trailer]) }
}

test('installer bootstrap recognizes an original NSIS artifact', () => {
  assert.equal(installerPayload(Buffer.from('MZ original installer')), null)
})

test('installer bootstrap extracts the original installer bytes', () => {
  const { data, payload } = wrappedInstaller()
  assert.deepEqual(installerPayload(data), payload)
})

test('installer bootstrap rejects a modified embedded installer', () => {
  const { data } = wrappedInstaller()
  data[data.length - 57] ^= 1
  assert.throws(() => installerPayload(data), /checksum mismatch/)
})

test('installer bootstrap rejects invalid and truncated payload lengths', () => {
  for (const length of [0n, 0xffffffffffffffffn]) {
    const { data } = wrappedInstaller()
    data.writeBigUInt64LE(length, data.length - 56)
    assert.throws(() => installerPayload(data), /payload length/)
  }
  assert.throws(() => installerPayload(Buffer.from('DFH_NSIS_BOOT_V1')), /Truncated/)
})

test('installer bootstrap feeds NSIS a short ASCII temp directory', () => {
  assert.match(bootstrapSource, /GetShortPathName/)
  assert.match(bootstrapSource, /GetTempFileName\(tempPath, "nst"/)
  assert.match(bootstrapSource, /asciiOnly/)
  assert.match(bootstrapSource, /Users\\Public\\Temp/)
  assert.match(bootstrapSource, /"dfh" \+ id/)
  assert.match(bootstrapSource, /set \\"TEMP=" \+ nsisTemp/)
  assert.match(bootstrapSource, /set \\"TMP=" \+ nsisTemp/)
  assert.match(bootstrapSource, /new ProcessStartInfo\("cmd\.exe"/)
  assert.doesNotMatch(bootstrapSource, /EnvironmentVariables\[/)
  assert.match(bootstrapSource, /WithNcrc/)
  assert.match(bootstrapSource, /setup\.exe/)
  assert.doesNotMatch(bootstrapSource, /DafuhaoInstaller/)
  assert.doesNotMatch(bootstrapSource, /Dafuhao-setup\.exe/)
})
