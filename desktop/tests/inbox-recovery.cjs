// Opt-in integration check. All inputs come from the isolated electron-smoke fixture.
const assert = require('node:assert/strict')
const { DatabaseSync } = require('node:sqlite')
const fs = require('node:fs/promises')
const path = require('node:path')
const { setTimeout: sleep } = require('node:timers/promises')
module.exports = async function recovery({client,page,expect,check,callback,callbackKey,callbackPort,sourceFile,stateFile,run}) {
  const rounds=Number(process.env.DFH_TEST_ROUNDS || 12)
  assert(Number.isInteger(rounds) && rounds>=2 && rounds<=120)
  const wx_account='fixture_account'
  const rooms=Array.from('一二三四五六七八九十',(n,i)=>({group_id:`test${i}@chatroom`,group_name:'示例业务员'+n}))
  const status=()=>page.evaluate(()=>window.dafuhaoClient.wechat.status())
  const phase=value=>expect.poll(async()=>(await status()).phase,{timeout:20000}).toBe(value)
  async function send(online,messages=[]) {
    if(callback) {
      const res=await fetch(`http://127.0.0.1:${callbackPort}/wechat/events`,{
        method:'POST',headers:{Authorization:`Bearer ${callbackKey}`,'Content-Type':'application/json'},
        signal:AbortSignal.timeout(8000),body:JSON.stringify({wx_account,online,heartbeat:Math.floor(Date.now()/1000),messages})
      })
      return res.status
    }
    const db=new DatabaseSync(sourceFile)
    try {
      db.exec('PRAGMA busy_timeout=3000; BEGIN IMMEDIATE')
      assert.equal(db.prepare('UPDATE wx_identity SET online=?,heartbeat=unixepoch() WHERE wx_account=?').run(online,wx_account).changes,1)
      const insert=db.prepare('INSERT INTO wx_messages VALUES(NULL,?,?,?,?,?,?,?,?,?,NULL)')
      for (const m of messages) insert.run(wx_account,m.group_id,m.group_name,m.sender_id,'',m.msg_id,m.msg_time,m.msg_type,m.content)
      db.exec('COMMIT')
    } finally { db.close() }
  }
  const expected=new Set()
  function batch(n) {
    return rooms.map(room=>{
      const msg_id=String(5000+n)
      expected.add(room.group_id+'/'+msg_id)
      return {...room,wx_account,sender_id:'recovery_member',msg_id,msg_time:Math.floor(Date.now()/1000),msg_type:1,content:'特码 01 各0.1'}
    })
  }
  async function snapshot(){
    // Windows denies reads during the JSON store's exclusive commit. Retry only the read.
    for(let retry=0;;retry++) {
      try {
        const data=JSON.parse(await fs.readFile(stateFile,'utf8'))
        return {rows:Object.values(data.wechatInbox),orders:data.orders}
      } catch(error) {
        if(error.code!=='EBUSY' || retry>=40) throw error
        await sleep(50)
      }
    }
  }
  const before=await snapshot()
  assert.equal(before.rows.length,21)
  assert.equal(before.orders.length,10)
  const baseline=new Set(before.rows.map(r=>r.id))
  async function verify(){
    await expect.poll(async()=>{
      const {rows,orders}=await snapshot()
      const s=await status()
      return [rows.length,orders.length,rows.filter(r=>r.status==='RECORDED').length,s.deliveryPending,s.deliveryFailed,s.phase]
    },{timeout:45000}).toEqual([21+expected.size,10+expected.size,9+expected.size,0,0,'syncing'])
    const {rows,orders}=await snapshot()
    const added=rows.filter(r=>!baseline.has(r.id))
    assert.equal(added.length,expected.size)
    assert.deepEqual(new Set(added.map(r=>r.group_id+'/'+r.msg_id)),expected)
    const active=new Set(orders.filter(o=>o.status!=='DELETED').map(o=>o.id))
    assert.equal(active.size,9+expected.size)
    assert.equal(new Set(added.map(r=>r.orderIds[0])).size,expected.size)
    assert(added.every(r=>r.orderIds.length===1 && active.has(r.orderIds[0]) && !r.duplicates && r.wx_account===wx_account))
    assert.equal(orders.filter(o=>o.deletedReason==='RECALLED').length,1)
  }
  const backlog=batch(0)
  if(!callback) await send(1,backlog)
  await page.getByLabel('access',{exact:true}).fill('desktop-smoke-gate')
  await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('密码',{exact:true}).fill('Desktop_Test_12345')
  await page.getByRole('button',{name:'登录',exact:true}).click()
  await page.getByRole('navigation',{name:'主导航'}).getByRole('link',{name:'收件审核'}).click()
  await page.getByRole('button',{name:'开始采集',exact:true}).click()
  if(callback) await expect.poll(()=>send(1).catch(()=>0),{timeout:10000}).toBe(204)
  await phase('syncing')
  if(callback) assert.equal(await send(1,backlog),204)
  await verify()
  check('客户端重新登录并启动采集后，十群恢复收件，旧撤回仍生效')
  const ok=callback?204:undefined
  assert.equal(await send(0),ok)
  await phase('retrying')
  const deferred=batch(1)
  if(callback) assert.equal(await send(1,deferred),503)
  else await send(0,deferred)
  assert.equal((await snapshot()).rows.length,31)
  if(!callback) await send(1)
  await phase('syncing')
  if(callback) assert.equal(await send(1,deferred),204)
  await verify()
  check(callback?'离线后回调暂拒，心跳恢复后由发送方重投成功':'离线时写入的十条消息在心跳恢复后自动补收')
  const samples=[]
  const start=performance.now()
  for(let n=2;n<rounds+2;n++) {
    assert.equal(await send(1,batch(n)),ok)
    await verify()
    const rssKiB=await client.evaluate(({app})=>app.getAppMetrics().reduce((total,p)=>total+p.memory.workingSetSize,0))
    samples.push({batch:n,elapsedMs:Math.round(performance.now()-start),added:expected.size,rssKiB})
    await fs.writeFile(path.join(run,'recovery.json'),JSON.stringify(samples,null,2))
    if(n<rounds+1) await sleep(4000)
  }
  await verify()
  await page.getByRole('button',{name:'停止采集',exact:true}).click()
  await phase('idle')
  check(`十群连续 ${rounds} 轮收件，逐群核对回执和订单，待发及异常均为零`)
  return {rounds,added:expected.size,elapsedMs:Math.round(performance.now()-start),samples}
}
