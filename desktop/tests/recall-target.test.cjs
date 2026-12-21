const test = require('node:test')
const { strict: assert } = require('node:assert')
const os = require('node:os')
const { mapRecallMessage } = require('../lib/decrypt-source.cjs')
const { WechatManager } = require('../lib/wechat-manager.cjs')

const wx = 'wx_self_account'

test('mapRecallMessage carries the withdrawn message id to the server', () => {
  const row = mapRecallMessage({
    type: 'recall', username: '123@chatroom', chat_profile: '早盘群',
    target_server_id: '9223372036854775807', timestamp: 1700000123, msg_id: '777', local_id: 9,
  }, wx)
  // The server joins the recall to the withdrawn order on this exact id and
  // revokes inside the ingest transaction; without it nothing can be revoked.
  assert.equal(row.recallTarget, '9223372036854775807')
  assert.equal(row.msg_type, 10000)
})

test('mapRecallMessage without a target still forwards a recall row', () => {
  const row = mapRecallMessage({ type: 'recall', username: 'wxid_peer', timestamp: 1700000000 }, wx)
  assert.equal(row.recallTarget, '')
  assert.equal(row.msg_type, 10000)
  assert.match(row.content, /撤回/)
})

test('manager normalization keeps recallTarget for system rows only', () => {
  const manager = new WechatManager({ channel: 'sqlite', source: {}, userDataPath: os.tmpdir(), origin: 'https://fixture.invalid' })
  manager.view.wxid = wx
  manager.view.accountId = 'acct'
  manager.directory = []
  manager.observed = new Map()
  const now = Math.floor(Date.now() / 1000)
  manager.watches = new Map([['123@chatroom', { group_id: '123@chatroom', group_name: '早盘群',
    salespersonId: '1', generation: 'g', startedAt: now - 60, mode: 'enabled', matchStatus: 'matched' }]])
  manager.groups = new Set(['123@chatroom'])
  manager.paused = false
  manager.authUntil = Date.now() + 60000
  manager.queue = { enqueue(rows) { this.rows = rows }, count: () => 0, errorCount: () => 0, errors: () => [] }
  manager.emit = () => {}
  const messages = [{ wx_account: wx, group_id: '123@chatroom', group_name: '早盘群', sender_id: wx, msg_id: '9001',
    msg_type: 10000, msg_time: now, content: '[撤回] 目标消息 42', recallTarget: '42' }]
  return manager.receive(messages, 1).then(() => {
    assert.equal(manager.queue.rows.length, 1)
    assert.equal(manager.queue.rows[0].recallTarget, '42')
    assert.equal(manager.queue.rows[0].msg_type, 10000)
  })
})
