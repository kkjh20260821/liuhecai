const test = require('node:test')
const assert = require('node:assert/strict')
const { mkdtempSync, rmSync } = require('node:fs')
const { tmpdir } = require('node:os')
const { join } = require('node:path')
const { DatabaseSync } = require('node:sqlite')
const { createHmac } = require('node:crypto')
const { WechatDeliveryQueue } = require('../lib/wechat-delivery-queue.cjs')
const { CallbackSource, PlainSource, sourceConfig, configuredChannel } = require('../lib/wechat-sources.cjs')
const { WechatManager } = require('../lib/wechat-manager.cjs')
const now = () => Math.floor(Date.now()/1000)
const wx = 'wx_self', origin='https://fixture.invalid', key='k'.repeat(32)
const room = n => `group${n}@chatroom`
const row = n => ({ wx_account:wx, group_id:room(n%10), group_name:`业务员${n%10}`, sender_id:'sender', msg_id:String(n+1), msg_type:1, msg_time:now(), content:'测试' })
function temp(t) {
  const dir=mkdtempSync(join(tmpdir(),'dfh-queue-'))
  t.after(()=>rmSync(dir,{recursive:true,force:true}))
  return dir
}
test('10 rooms x 100 messages, ten redeliveries, disk restart and three isolation boundaries', t=>{
  const userDataPath=temp(t), owner=JSON.stringify([origin,'business',wx])
  const rows=Array.from({length:1000},(_,i)=>row(i))
  let q=new WechatDeliveryQueue({source:'sqlite',userDataPath,owner})
  try {
    for(let n=0;n<=10;n++) q.enqueue(rows,'sqlite',1000)
    assert.equal(q.count(),1000)
    q.close(); q=new WechatDeliveryQueue({source:'sqlite',userDataPath,owner})
    assert.equal(q.cursor('sqlite'),1000)
    for(const ids of [['other','business',wx],[origin,'other',wx],[origin,'business','other']]) {
      const other=new WechatDeliveryQueue({source:'sqlite',userDataPath,owner:JSON.stringify(ids)})
      assert.equal(other.count(),0); assert.equal(other.cursor('sqlite'),0); other.close()
    }
    const ids=new Set()
    for(let i=0;i<10;i++) {
      const group=new Set([room(i)])
      for(let j=0;j<2;j++) {
        const batch=q.ready(group); assert.equal(batch.length,50)
        for(const record of batch) {
          assert.equal(record.room,room(i)); ids.add(JSON.parse(record.body).msg_id); q.ack(record.id)
        }
      }
    }
    assert.equal(ids.size,1000); assert.equal(q.count(),0)
  } finally {q.close()}
})
test('overflow or stale cursor rolls back the entire page',t=>{
  const q=new WechatDeliveryQueue({source:'sqlite',userDataPath:temp(t),owner:wx,maxPending:2})
  try {
    q.enqueue([row(0)],'sqlite',5)
    assert.throws(()=>q.enqueue([row(1),row(2)],'sqlite',7),/已满/)
    assert.throws(()=>q.enqueue([row(3)],'sqlite',4),/游标/)
    assert.equal(q.count(),1); assert.equal(q.cursor('sqlite'),5)
  } finally {q.close()}
})
function plain(file) {
  const db=new DatabaseSync(file)
  db.exec(`CREATE TABLE wx_identity(wx_account TEXT PRIMARY KEY,online INTEGER,heartbeat INTEGER);
    CREATE TABLE wx_messages(seq INTEGER PRIMARY KEY,wx_account TEXT,group_id TEXT,group_name TEXT,sender_id TEXT,sender_name TEXT,msg_id TEXT,msg_time INTEGER,msg_type INTEGER,content TEXT);
    BEGIN`)
  db.prepare('INSERT INTO wx_identity VALUES(?,1,?)').run(wx,now())
  const insert=db.prepare("INSERT INTO wx_messages VALUES(?,?,?,?,'sender','',?,?,1,'测试')")
  for(let i=1;i<=204;i++) insert.run(i,i===1?'other':wx,i===2?room(1):room(0),i===2?'业务员1':'业务员0',String(i),now())
  db.exec('COMMIT');db.close()
  return new PlainSource(file,wx)
}
test('read-only SQLite pagination, independent group cursors, account filter and expired heartbeat',t=>{
  const file=join(temp(t),'source.sqlite'), src=plain(file)
  src.start()
  try {
    assert.throws(()=>src.db.exec('DELETE FROM wx_identity'),/readonly/)
    const page=src.sync(wx,0,room(0))
    assert.equal(page.messages.length,200);assert.equal(page.cursor,202)
    assert.equal(src.sync(wx,page.cursor,room(0)).messages.length,2)
    assert.equal(src.sync(wx,0,room(1)).messages[0].msg_id,'2')
    assert.throws(()=>src.sync('other',0,room(0)),/身份/)
    const db=new DatabaseSync(file);db.exec('UPDATE wx_identity SET heartbeat=1');db.close()
    assert.throws(()=>src.identity(),/离线/)
  } finally {src.stop()}
})
function fixture(userDataPath,channel,source) {
  const state={allowed:true,owner:'business',mode:'enabled',outcome:'ok',sent:[],observed:{},start:null,size:2}
  function directory() {
    const items=Array.from({length:state.size},(_,n)=>{
      const group_name=`业务员${n}`
      const ids=Object.keys(state.observed).filter(id=>state.observed[id]===group_name)
      return {wx_account:wx,group_name,salespersonId:String(n),generation:'rev'+n,startedAt:state.start,
        group_id:ids.length===1?ids[0]:null,matchStatus:ids.length===1?'matched':ids.length?'ambiguous':'waiting',mode:n===1?state.mode:'enabled'}
    })
    return {accountId:state.owner,watchVersion:1,observed:state.observed,items}
  }
  const manager=new WechatManager({userDataPath,channel,source,origin,key,boundOrigin:origin,boundAccount:'business',emit:()=>{},fetch:async(url,opt)=>{
    const ok=data=>Response.json({code:0,data})
    if(url.endsWith('/auth/me')) return ok({id:state.owner,permissions:state.allowed?['WECHAT_AUTOMATION']:[]})
    if(url.includes('/groups?')) return ok(directory())
    const digest=createHmac('sha256',key).update([state.owner,channel,opt.headers['X-Wx-Time'],opt.body].join('\n')).digest('hex')
    assert.equal(opt.headers['X-Wx-Signature'],digest)
    const message=JSON.parse(opt.body)
    if(url.endsWith('/groups/discover')) {
      assert.equal(message.wx_account,wx)
      state.start??=message.startedAt
      for(const r of message.rooms) state.observed[r.group_id]=r.group_name
      return ok(directory())
    }
    state.sent.push(message)
    if(state.outcome==='down') throw Error('network offline')
    if(state.outcome==='signature') return Response.json({code:'SOURCE_INVALID'},{status:403})
    if(state.outcome==='conflict') return Response.json({code:'WECHAT_MESSAGE_CONFLICT',message:'ID 冲突'},{status:409})
    if(state.outcome==='bad') message.sender_id='bad'
    return ok({message:{...message,id:'a'.repeat(64)}})
  }})
  manager.schedule=()=>{}
  return {manager,state}
}
test('paused group is caught up after restart and permissions revoke collection',async t=>{
  const dir=temp(t),file=join(dir,'wx.sqlite')
  const a=fixture(dir,'sqlite',plain(file));a.state.mode='paused'
  try {
    await a.manager.start()
    assert.equal(a.manager.queue.cursor('sqlite:initial'),204)
    const db=new DatabaseSync(file)
    db.exec(`INSERT INTO wx_messages SELECT seq+204,wx_account,group_id,group_name,sender_id,sender_name,CAST(seq+204 AS TEXT),unixepoch(),msg_type,content FROM wx_messages`)
    db.close()
    await a.manager.tick()
    assert.equal(a.manager.queue.cursor('sqlite:'+room(0)),406)
    assert.equal(a.manager.queue.cursor('sqlite:'+room(1)),0)
    assert.equal(a.state.sent.length,50)
  } finally {await a.manager.stop()}
  const b=fixture(dir,'sqlite',new PlainSource(file,wx))
  try {
    b.state.start=a.state.start
    await b.manager.start();for(let i=0;i<4;i++) await b.manager.tick()
    assert.equal(b.manager.queue.count(),0)
    assert.equal(new Set([...a.state.sent,...b.state.sent].map(m=>m.msg_id)).size,203)
    assert.ok([...a.state.sent,...b.state.sent].every(m=>Number(m.msg_id)>204))
    assert.equal(b.state.sent.filter(m=>m.group_id===room(1)).length,1)
    b.state.allowed=false;await b.manager.tick()
    assert.equal(b.manager.view.phase,'error');assert.equal(b.manager.view.wxid,'');assert.equal(b.manager.queue,null)
  } finally {await b.manager.stop()}
})
test('callback authenticates, validates identity, acknowledges after commit, and retries network and receipt failures',async t=>{
  const src=new CallbackSource(0,key,wx),{manager:m,state}=fixture(temp(t),'callback',src)
  try {
    await m.start()
    const send=async (patch={},token=key)=>(await fetch(`http://127.0.0.1:${src.server.address().port}/wechat/events`,{method:'POST',headers:{authorization:'Bearer '+token},body:JSON.stringify({wx_account:wx,online:1,heartbeat:now(),...patch})})).status
    assert.equal(await send({messages:[null]}),422)
    assert.equal(await send({online:0,messages:[row(0)]}),422)
    assert.equal(await send({},'no'),403);assert.equal(await send({wx_account:'other'}),409)
    assert.equal(await send({messages:[row(0)]}),503);await m.tick()
    assert.equal(await send({messages:[row(2)]}),204);assert.equal(m.queue.count(),0)
    assert.equal(await send({messages:[row(2),row(0),row(9)]}),204);assert.equal(m.queue.count(),1)
    m.pause(true);assert.equal(await send({messages:[row(1)]}),503);m.pause(false)
    for(const outcome of ['down','bad']) {
      state.outcome=outcome;await m.tick();assert.equal(m.view.phase,'retrying');assert.equal(m.queue.count(),1)
      m.queue.db.exec('UPDATE pending SET retry=0')
    }
    state.outcome='ok';await m.tick();assert.equal(m.queue.count(),0);assert.equal(m.view.delivered,1)
    assert.equal(await send({online:0}),204);await m.tick();assert.equal(m.view.phase,'retrying')
    assert.equal(await send(),204);await m.tick();assert.equal(m.view.phase,'syncing')
    state.owner='other';await m.tick();assert.equal(m.view.phase,'error');assert.equal(m.queue,null)
  } finally {await m.stop()}
})
test('missing configuration and a mismatched business binding cannot start a source',async t=>{
  assert.equal(configuredChannel({}),null);assert.equal(configuredChannel({DFH_WECHAT_PROVIDER:'callback'}),null)
  const {manager}=fixture(temp(t),'callback',new CallbackSource(0,key,wx))
  manager.boundOrigin='https://example.invalid'
  await assert.rejects(manager.start(),/未绑定/);assert.equal(manager.source.server,undefined)
})

test('ten matched owners receive 1000 callback messages, ambiguous room is paused independently',async t=>{
  const src=new CallbackSource(0,key,wx),{manager:m,state}=fixture(temp(t),'callback',src)
  state.size=10
  try {
    await m.start();src.session={wx_account:wx,online:1,heartbeat:now()};await m.tick()
    await src.receive(Array.from({length:1000},(_,n)=>row(n)))
    for(let n=0;n<20;n++) await m.tick()
    assert.equal(state.sent.length,1000)
    for(const msg of state.sent) {
      const n=(Number(msg.msg_id)-1)%10
      assert.equal(msg.group_id,room(n));assert.equal(msg.watchOwner,String(n));assert.equal(msg.watchGeneration,'rev'+n)
    }
    await src.receive([{...row(1000),group_name:'历史群名',msg_time:state.start-3600}])
    assert.equal(state.observed[room(0)],'业务员0');assert.equal(m.queue.count(),0)
    await src.receive([row(1000),{...row(1000),group_id:room(99)},row(1001)])
    assert.equal(m.directory[0].matchStatus,'ambiguous');assert.equal(m.queue.count(),1)
    await m.tick();assert.equal(state.sent.at(-1).group_id,room(1))
    await src.receive([{...row(1000),group_id:room(99),group_name:'改名'},row(1010)])
    assert.equal(m.directory[0].matchStatus,'matched');assert.equal(m.queue.count(),1)
  } finally {await m.stop()}
})


test('migration keeps 0.2.1 pending, retry, errors and cursors isolated by source', t=>{
  const userDataPath=temp(t),owner='legacy', options={userDataPath,owner,maxPending:2}
  const dir=join(userDataPath,'wechat-delivery')
  require('node:fs').mkdirSync(dir)
  const db=new DatabaseSync(join(dir,require('node:crypto').createHash('sha256').update(owner).digest('hex')+'.sqlite'))
  db.exec(`CREATE TABLE pending(id INTEGER PRIMARY KEY AUTOINCREMENT,room TEXT,source TEXT,body TEXT UNIQUE,error TEXT,retry INTEGER DEFAULT 0);
    CREATE TABLE progress(source TEXT PRIMARY KEY,cursor INTEGER NOT NULL);
    INSERT INTO progress VALUES('sqlite:initial',42);`)
  const record=row(0), insert=db.prepare('INSERT INTO pending VALUES(?,?,?,?,?,?)')
  insert.run(1,room(0),'sqlite',JSON.stringify(record),null,0)
  insert.run(2,room(1),'sqlite',JSON.stringify(row(1)),'rejected',0)
  insert.run(3,room(1),'callback',JSON.stringify(row(11)),null,Date.now()+60000)
  db.close()
  const rooms=new Set([room(0),room(1)])
  const sqlite=new WechatDeliveryQueue({...options,source:'sqlite'})
  const callback=new WechatDeliveryQueue({...options,source:'callback'})
  try {
    assert.equal(sqlite.cursor('sqlite:initial'),42)
    assert.equal(sqlite.count(),1);assert.equal(sqlite.errorCount(),1);assert.equal(sqlite.errors()[0].error,'rejected')
    assert.equal(callback.count(),1);assert.equal(callback.errorCount(),0);assert.deepEqual(callback.ready(rooms),[])
    assert.throws(()=>callback.enqueue([record],'sqlite'),/来源/)
    callback.enqueue([record,record],'callback')
    assert.equal(callback.count(),2)
    assert.deepEqual(callback.ready(rooms).map(r=>r.source),['callback'])
    callback.ack(1);callback.defer(1,'foreign')
    assert.deepEqual(sqlite.ready(rooms).map(r=>r.id),[1])
    sqlite.enqueue([row(10)],'sqlite',43)
    assert.equal(sqlite.count(),2)
  } finally {callback.close();sqlite.close()}
})

test('retry blocks only later messages in the same room, including recalls', async t=>{
  const src=new CallbackSource(0,key,wx),{manager:m,state}=fixture(temp(t),'callback',src)
  try {
    await m.start();src.session={wx_account:wx,online:1,heartbeat:now()};await m.tick()
    await src.receive([row(0),{...row(10),msg_type:10000,recall_target:'1'},row(1)])
    state.outcome='down';await m.tick()
    state.outcome='ok';await m.tick()
    assert.deepEqual(state.sent.map(m=>m.msg_id),['1','2'])
    assert.equal(m.view.deliveryPending,2)
    m.queue.db.exec('UPDATE pending SET retry=0');await m.tick()
    assert.deepEqual(state.sent.map(m=>m.msg_id),['1','2','1','11'])
    assert.equal(state.sent.at(-1).recallTarget,'1');assert.equal(m.view.deliveryPending,0)
  } finally {await m.stop()}
})

test('recalls use only exact uint64 strings, with old and extended SQLite schemas',async t=>{
  for(const column of ['recall_target','recallTarget',null]) {
    const dir=temp(t), file=join(dir,'source.sqlite'),src=plain(file), db=new DatabaseSync(file)
    const {manager:m,state}=fixture(dir,'sqlite',src)
    try {
      if(column) db.exec(`ALTER TABLE wx_messages ADD COLUMN ${column} TEXT`)
      await m.start()
      const insert=db.prepare(`INSERT INTO wx_messages VALUES(NULL,?,?,?,?,?,?,unixepoch(),?,?${column?',?':''})`)
      const max='18446744073709551615'
      for (const [id,type,target] of [['901',10000,max],['902',1,'5'],['903',10000,'18446744073709551616'],['904',10000,'01']]) {
        insert.run(wx,room(0),'业务员0','sender','',id,type,'内容',...(column?[target]:[]))
      }
      await m.tick()
      assert.equal(state.sent.length,4)
      assert.deepEqual(state.sent.map(m=>m.recallTarget),[column?max:undefined,undefined,undefined,undefined])
      assert.equal(m.queue.cursor('sqlite:'+room(0)),208)
    } finally { db.close();await m.stop() }
  }
})

test('invalid rows and terminal conflicts are retained outside the active backlog',async t=>{
  const src=new CallbackSource(0,key,wx),{manager:m,state}=fixture(temp(t),'callback',src)
  try {
    await m.start();src.session={wx_account:wx,online:1,heartbeat:now()};await m.tick()
    await src.receive([{...row(0),msg_id:'18446744073709551616'},row(10)])
    state.outcome='conflict';await m.tick()
    assert.equal(m.view.deliveryPending,0);assert.equal(m.view.deliveryFailed,2)
    assert.equal(m.view.errors.length,2);assert.equal(state.sent.length,1)
    state.outcome='ok';await src.receive([row(20)]);await m.tick()
    assert.equal(m.view.delivered,1);assert.equal(m.view.deliveryFailed,2)
  } finally {await m.stop()}
})

test('configuration diagnostics never expose the supplied key or enable unsupported sources',()=>{
  const env={DFH_WECHAT_PROVIDER:'callback',DFH_WECHAT_ACCOUNT:wx,DFH_WECHAT_PORT:'65536',DFH_WECHAT_CALLBACK_KEY:'short-secret'}
  assert.match(sourceConfig(env).error,/PORT/)
  env.DFH_WECHAT_PORT='1234';assert.match(sourceConfig(env).error,/CALLBACK_KEY/)
  assert.ok(!sourceConfig(env).error.includes(env.DFH_WECHAT_CALLBACK_KEY))
  for(const provider of ['unknown']) assert.equal(configuredChannel({...env,DFH_WECHAT_PROVIDER:provider}),null)
  assert.equal(configuredChannel({...env,DFH_WECHAT_PROVIDER:'hook',DFH_WECHAT_ACCOUNT:wx}),'hook')
  assert.equal(configuredChannel({...env,DFH_WECHAT_PROVIDER:'decrypt',DFH_WECHAT_ACCOUNT:wx}),'decrypt')
  assert.equal(configuredChannel({...env,DFH_WECHAT_CALLBACK_KEY:key}),'callback')
  assert.equal(configuredChannel({DFH_WECHAT_PROVIDER:'gwpad'}),'ipad')
  assert.equal(configuredChannel({DFH_WECHAT_PROVIDER:'car'}),'car')
})

test('signature rejection stops the source with a specific diagnostic and keeps pending data',async t=>{
  const dir=temp(t),src=new CallbackSource(0,key,wx),{manager:m,state}=fixture(dir,'callback',src)
  try {
    await m.start();src.session={wx_account:wx,online:1,heartbeat:now()};await m.tick()
    await src.receive([row(0)]);state.outcome='signature';await m.tick()
    assert.equal(m.view.phase,'error');assert.match(m.view.error,/采集签名/);assert.equal(m.queue,null)
    const q=new WechatDeliveryQueue({userDataPath:dir,owner:JSON.stringify([origin,'business',wx]),source:'callback'})
    try {assert.equal(q.count(),1)} finally {q.close()}
  } finally {await m.stop()}
})
