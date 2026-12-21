const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const os = require('node:os')
const { mapRecallMessage, DecryptSource } = require('../lib/decrypt-source.cjs')

const wx = 'wx_self_account'

test('mapRecallMessage builds a display row with the revoke target', () => {
  const row = mapRecallMessage({
    type: 'recall', username: '123@chatroom', chat_profile: '早盘群',
    target_server_id: '9223372036854775807', timestamp: 1700000123, msg_id: '777', local_id: 9,
  }, wx)
  assert.equal(row.wx_account, wx)
  assert.equal(row.group_id, '123@chatroom')
  assert.equal(row.group_name, '早盘群')
  assert.equal(row.msg_type, 10000)
  assert.equal(row.sender_id, wx) // normalize() requires a valid sender id
  assert.match(row.content, /9223372036854775807/)
  assert.match(row.msg_id, /^[1-9]\d{0,19}$/)
})

test('mapRecallMessage without a resolvable target still produces a review row', () => {
  const row = mapRecallMessage({ type: 'recall', username: 'wxid_peer', timestamp: 1700000000 }, wx)
  assert.equal(row.group_id, 'private:wxid_peer')
  assert.match(row.content, /撤回/)
})

test('DecryptSource forwards recall SSE events as pending rows', () => {
  const source = new DecryptSource({ env: {}, resourcesPath: os.tmpdir(), userDataPath: os.tmpdir() })
  source.wxid = wx
  source.state = 'monitoring'
  source.feedSse('id: 5\nevent: message\ndata: {"type":"recall","username":"123@chatroom","chat_profile":"G","target_server_id":"42","timestamp":1700000000,"msg_id":"777"}\n\n')
  assert.equal(source.pending.length, 1)
  assert.equal(source.pending[0].msg_type, 10000)
  assert.match(source.pending[0].content, /42/)
})
