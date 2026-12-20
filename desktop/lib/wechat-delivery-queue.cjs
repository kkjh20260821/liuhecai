const { DatabaseSync } = require('node:sqlite')
const { mkdirSync } = require('node:fs')
const { join } = require('node:path')
const { createHash } = require('node:crypto')

// One file per origin, business account and confirmed WeChat ID. Progress is
// source-specific. Accepting a page and advancing its cursor are one commit.
class WechatDeliveryQueue {
  constructor({ userDataPath, owner, source, maxPending = 20000 }) {
    if (!owner) throw Error('缺少收件账号')
    if (!source) throw Error('缺少队列来源')
    this.source = source
    const dir = join(userDataPath, 'wechat-delivery')
    mkdirSync(dir, { recursive: true })
    this.max = maxPending
    this.db = new DatabaseSync(join(dir, createHash('sha256').update(owner).digest('hex') + '.sqlite'))
    try {
      this.db.exec(`PRAGMA busy_timeout=1500; PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL;
        BEGIN IMMEDIATE;
        CREATE TABLE IF NOT EXISTS progress(source TEXT PRIMARY KEY, cursor INTEGER NOT NULL);`)
      const version = this.db.prepare('PRAGMA user_version').get().user_version
      if (version === 0) {
        // 0.2.1 used UNIQUE(body) across sources. Preserve row ids, errors,
        // retry windows and all cursors atomically during the first open.
        this.db.exec(`CREATE TABLE pending_v2(id INTEGER PRIMARY KEY AUTOINCREMENT, room TEXT, source TEXT NOT NULL,
          body TEXT NOT NULL, error TEXT, retry INTEGER DEFAULT 0, UNIQUE(source,body))`)
        if (this.db.prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pending'").get()) {
          this.db.exec(`INSERT INTO pending_v2 SELECT id,room,source,body,error,retry FROM pending; DROP TABLE pending`)
        }
        this.db.exec(`ALTER TABLE pending_v2 RENAME TO pending;
          CREATE INDEX pending_active ON pending(source,id) WHERE error IS NULL;
          CREATE INDEX pending_errors ON pending(source,id) WHERE error IS NOT NULL;
          PRAGMA user_version=2`)
      } else if (version !== 2) throw Error('本地队列版本不兼容，请升级客户端')
      this.db.exec('COMMIT')
    } catch (error) { this.db.close(); throw error }
  }
  cursor(source) { return this.db.prepare('SELECT cursor FROM progress WHERE source=?').get(source)?.cursor ?? 0 }
  count() { return this.db.prepare('SELECT count(*) n FROM pending WHERE source=? AND error IS NULL').get(this.source).n }
  errorCount() { return this.db.prepare('SELECT count(*) n FROM pending WHERE source=? AND error IS NOT NULL').get(this.source).n }
  enqueue(rows, source, cursor, progressKey=source) {
    if (source !== this.source) throw Error('队列来源不一致')
    this.db.exec('BEGIN IMMEDIATE')
    try {
      const insert = this.db.prepare('INSERT INTO pending(room,source,body,error) VALUES(?,?,?,?) ON CONFLICT(source,body) DO NOTHING')
      for (const row of rows) insert.run(row.group_id || '', source, JSON.stringify(row), row.invalid || null)
      if (this.count() > this.max) throw Error('本地队列已满，暂停采集，待补推后重试')
      if (cursor != null) {
        if (!Number.isSafeInteger(cursor) || cursor < this.cursor(progressKey)) throw Error('同步游标无效')
        this.db.prepare('INSERT OR REPLACE INTO progress VALUES(?,?)').run(progressKey,cursor)
      }
      this.db.exec('COMMIT')
    } catch (error) { this.db.exec('ROLLBACK'); throw error }
  }
  ready(groups) {
    const list = []
    // Prevent a recall from overtaking its original during retry backoff.
    const blocked = new Set(), now = Date.now()
    for (const row of this.db.prepare('SELECT * FROM pending WHERE source=? AND error IS NULL ORDER BY id').iterate(this.source)) {
      if (!groups.has(row.room) || blocked.has(row.room)) continue
      if (row.retry > now) { blocked.add(row.room); continue }
      list.push(row)
      if (list.length === 50) break
    }
    return list
  }
  errors() { return this.db.prepare('SELECT room,error FROM pending WHERE source=? AND error IS NOT NULL ORDER BY id DESC LIMIT 10').all(this.source) }
  ack(id) { this.db.prepare('DELETE FROM pending WHERE id=? AND source=?').run(id,this.source) }
  defer(id, error = null) { this.db.prepare('UPDATE pending SET retry=?,error=? WHERE id=? AND source=?').run(Date.now()+5000,error,id,this.source) }
  close() { this.db.close() }
}
module.exports = { WechatDeliveryQueue }
