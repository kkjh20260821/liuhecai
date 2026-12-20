const fs = require('node:fs')
const path = require('node:path')

const file = process.argv[2] || path.resolve(__dirname, '..', 'backend', '.env')
const text = fs.readFileSync(file, 'utf8')
const env = {}
for (const line of text.split(/\r?\n/)) {
  const match = /^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*)\s*$/.exec(line)
  if (match) env[match[1]] = match[2].replace(/^(['"])(.*)\1$/, '$2')
}
const errors = []
const warnings = []
const required = ['APP_ENV','APP_DEBUG','APP_KEY','APP_ORIGIN','DB_DRIVER','DB_NAME','DB_USER','DB_PASSWORD','COOKIE_SECURE','ALLOW_DEMO_SEED','BILLING_DEMO_MODE']
for (const key of required) if (!(key in env) || env[key] === '') errors.push(`missing ${key}`)
if (env.APP_ENV !== 'production') errors.push(`APP_ENV=${env.APP_ENV || '<empty>'}`)
if (env.APP_DEBUG !== 'false') errors.push('APP_DEBUG must be false')
if (!/^[0-9a-fA-F]{64}$/.test(env.APP_KEY || '')) errors.push('APP_KEY must be 64 hex characters')
if (!/^https:\/\//i.test(env.APP_ORIGIN || '')) errors.push('APP_ORIGIN must use https')
if (env.DB_DRIVER !== 'mysql') errors.push(`DB_DRIVER=${env.DB_DRIVER || '<empty>'}`)
if (env.COOKIE_SECURE !== 'true') errors.push('COOKIE_SECURE must be true')
if (env.ALLOW_DEMO_SEED !== 'false') errors.push('ALLOW_DEMO_SEED must be false')
if (env.BILLING_DEMO_MODE !== 'false') errors.push('BILLING_DEMO_MODE must be false')
if (/REPLACE_|replace-|ChangeMe|ChangeAdmin|demo@example|local-demo/i.test(text)) errors.push('demo or placeholder values remain')
const until = Number(env.RECORDING_BLOCKED_UNTIL || 0)
if (until > Math.floor(Date.now() / 1000)) warnings.push('recording is globally paused by RECORDING_BLOCKED_UNTIL')
if (!env.DFH_WECHAT_INGEST_KEY || env.DFH_WECHAT_INGEST_KEY.length < 32 || /^REPLACE_/i.test(env.DFH_WECHAT_INGEST_KEY)) errors.push('DFH_WECHAT_INGEST_KEY must be a configured secret of at least 32 characters')
if (errors.length) {
  console.error(JSON.stringify({ passed: false, file, errors, warnings }, null, 2))
  process.exitCode = 1
} else {
  console.log(JSON.stringify({ passed: true, file, warnings }, null, 2))
}
