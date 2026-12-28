import fs from 'node:fs'
import path from 'node:path'

/** Admin entry paths from frontend/.env (single source of truth for tests and builds). */
const envPath = path.resolve(import.meta.dirname, '..', '..', '.env')
export function adminPaths() {
  try {
    const raw = fs.readFileSync(envPath, 'utf8')
    const read = name => {
      const match = raw.match(new RegExp(`^${name}=(\\S+)`, 'm'))
      return match && /^\/[A-Za-z0-9][A-Za-z0-9_-]*$/.test(match[1]) ? match[1] : null
    }
    return { admin: read('VITE_ADMIN_PATH') || '/dfh-control-75d3957c717019e8', ledger: read('VITE_LEDGER_PATH') || '/dfh-ledger-4f87c2a91b6d' }
  } catch {
    return { admin: '/dfh-control-75d3957c717019e8', ledger: '/dfh-ledger-4f87c2a91b6d' }
  }
}
