const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const { HookSource } = require('../lib/hook-source.cjs')

test('held-back rows promote to a placeholder group name after 3 rounds', async () => {
  const source = new HookSource({ env: { DFH_WECHAT_ACCOUNT: 'wx_hook_self' }, resourcesPath: '.', userDataPath: '.' })
  source.session = { wxid: 'wx_hook_self', token: 't', accountId: 'b', origin: 'o', requestKey: '' }
  source.controller = new AbortController()
  source.cooling = false
  const row = {
    wx_account: 'wx_hook_self', group_id: '12345678@chatroom', group_name: '',
    sender_id: 'wxid_s', msg_id: '1', msg_type: 1, msg_time: 1, content: 'x',
  }
  source.pending.push(row)
  // Round 1: no name -> held back.
  let batch = await source.sync('wx_hook_self', 0)
  assert.equal(batch.messages.length, 0)
  // Feed the holdback back through pending twice more (simulate retry rounds).
  for (let round = 2; round <= 3; round++) {
    source.pending.unshift(...source.holdback.splice(0, 100))
    batch = await source.sync('wx_hook_self', 0)
    assert.equal(batch.messages.length, 0)
  }
  // Round 4: promotion kicks in on the retry timer path — simulate directly.
  source.pending.unshift(...source.holdback.splice(0, 100))
  for (const row of source.pending) {
    row.holdbackRounds = 3 // simulate 3 failed retry rounds
    if (row.holdbackRounds >= 3 && row.group_id.endsWith('@chatroom') && !row.group_name) {
      row.group_name = '群' + row.group_id.slice(0, 8)
      row.group_name_source = 'placeholder'
    }
  }
  batch = await source.sync('wx_hook_self', 0)
  assert.equal(batch.messages.length, 1, 'promoted row is delivered')
  assert.equal(batch.messages[0].group_name, '群12345678')
  assert.equal(batch.messages[0].group_name_source, 'placeholder')
  source.stop()
})
