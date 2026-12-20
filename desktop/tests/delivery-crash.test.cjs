// Simulate an abrupt worker exit without touching a running desktop client or its profile.
const test = require('node:test')
const assert = require('node:assert/strict')
const { spawnSync } = require('node:child_process')
const { join, resolve } = require('node:path')
const { mkdtempSync, rmSync, realpathSync } = require('node:fs')
const { tmpdir } = require('node:os')
const { WechatDeliveryQueue } = require('../lib/wechat-delivery-queue.cjs')
const owner = JSON.stringify(['https://fixture.invalid','business_fixture','fixture_account'])
const groups = new Set(Array.from({length:10},(_,i)=>`room${i}@chatroom`))
const messages = Array.from({length:1000},(_,i)=>({
  wx_account:'fixture_account',group_id:`room${i%10}@chatroom`,sender_id:'fixture_sender',
  msg_id:String(10000+i),msg_type:1,content:`fixture-${i}`,msg_time:1797496800
}))
if (process.argv[2]==='--fixture-worker') {
  const [dir,source]=process.argv.slice(3)
  assert(['sqlite','callback'].includes(source))
  assert.equal(resolve(dir),realpathSync(dir))
  assert.equal(require('node:path').dirname(dir),realpathSync(tmpdir()))
  assert.match(require('node:path').basename(dir),/^dfh-crash-[a-zA-Z0-9]{6}$/)
  const q=new WechatDeliveryQueue({userDataPath:dir,source,owner})
  q.enqueue(messages,source,source==='sqlite'?1000:null)
  for(const row of q.ready(groups)) q.ack(row.id)
  assert.equal(q.count(),950)
  // Fail inside the real enqueue transaction after an insert, before cursor commit.
  const unfinished={group_id:'room0@chatroom',msg_id:'11001',toJSON(){process.exit(73)}}
  q.enqueue([{...messages[0],msg_id:'11000'},unfinished],source,source==='sqlite'?1002:null)
  throw Error('fixture exit point was not reached')
} else {
  for (const source of ['sqlite','callback']) test(`${source}: interrupted transaction rolls back, prior commits survive restart`, t=>{
    const dir=realpathSync(mkdtempSync(join(tmpdir(),'dfh-crash-')))
    t.after(()=>{
      assert.equal(realpathSync(dir),dir)
      assert.equal(require('node:path').dirname(dir),realpathSync(tmpdir()))
      assert.match(require('node:path').basename(dir),/^dfh-crash-[a-zA-Z0-9]{6}$/)
      rmSync(dir,{recursive:true,force:true})
    })
    const child=spawnSync(process.execPath,[__filename,'--fixture-worker',dir,source],{timeout:30000,windowsHide:true,encoding:'utf8'})
    assert.ifError(child.error)
    assert.equal(child.status,73,child.stderr)
    const options={userDataPath:dir,source,owner}
    const q=new WechatDeliveryQueue(options)
    try {
      assert.equal(q.db.prepare('PRAGMA integrity_check').get().integrity_check,'ok')
      assert.equal(q.cursor(source),source==='sqlite'?1000:0)
      assert.equal(q.count(),950)
      q.enqueue(messages.slice(50),source,source==='sqlite'?1000:null)
      assert.equal(q.count(),950)
      const received=[]
      for(let n=0;n<19;n++) {
        const page=q.ready(groups)
        assert.equal(page.length,50)
        for(const row of page) {received.push(JSON.parse(row.body));q.ack(row.id)}
      }
      assert.deepEqual(received,messages.slice(50))
      assert.equal(q.count(),0)
      assert.equal(q.errorCount(),0)
    } finally {q.close()}
    const reopened=new WechatDeliveryQueue(options)
    try {assert.equal(reopened.count(),0)} finally {reopened.close()}
  })
}
