const { DatabaseSync } = require('node:sqlite')
const { createServer } = require('node:http')
const { timingSafeEqual } = require('node:crypto')
const { once } = require('node:events')
const accountPattern = /^[A-Za-z0-9_.@-]{1,64}$/
function online(row) {
  if (!row || !accountPattern.test(row.wx_account || '') || row.online !== 1 || !Number.isInteger(row.heartbeat) || Math.abs(Date.now()/1000-row.heartbeat)>60) throw Object.assign(Error('微信离线或心跳过期，请重新连接'),{code:'WECHAT_OFFLINE'})
  return row.wx_account
}
class PlainSource {
  constructor(file, wxid) { this.file=file; this.wxid=wxid }
  start() {
    this.db = new DatabaseSync(this.file, { readOnly:true })
    this.db.exec('PRAGMA query_only=ON; PRAGMA trusted_schema=OFF; PRAGMA busy_timeout=500')
    const columns = new Set(this.db.prepare('PRAGMA table_info(wx_messages)').all().map(c=>c.name))
    const required = ['seq','wx_account','group_id','group_name','sender_id','sender_name','msg_id','msg_time','msg_type','content']
    const missing = required.filter(field=>!columns.has(field))
    if (missing.length) throw Error('明文消息表 wx_messages 缺少字段：'+missing.join('、'))
    // Numeric columns can silently round 64-bit ids.
    const target = columns.has('recall_target') ? 'recall_target' : columns.has('recallTarget') ? 'recallTarget' : null
    this.recallColumn = target ? `CASE WHEN typeof(${target})='text' THEN ${target} END AS recallTarget` : 'NULL AS recallTarget'
  }
  identity() { return online(this.db.prepare('SELECT * FROM wx_identity WHERE wx_account=?').get(this.wxid)) }
  highWater(wxid) {
    if (this.identity()!==wxid) throw Error('微信身份已变更')
    return this.db.prepare('SELECT COALESCE(MAX(seq),0) AS seq FROM wx_messages WHERE wx_account=?').get(wxid).seq
  }
  rooms(wxid, after=0) {
    if (this.identity()!==wxid) throw Error('微信身份已变更')
    // Discover from metadata only. Never import old message bodies to find room names.
    return this.db.prepare(`SELECT m.seq,m.group_id,m.group_name FROM wx_messages m
      JOIN (SELECT group_id,MAX(seq) AS seq FROM wx_messages WHERE wx_account=? AND seq>?
        AND group_name IS NOT NULL AND trim(group_name)<>'' GROUP BY group_id) x ON m.seq=x.seq
      WHERE m.wx_account=? ORDER BY m.seq`).all(wxid,after,wxid)
  }
  sync(wxid, cursor, group, limit=200) {
    this.db.exec('BEGIN')
    try {
      if (this.identity()!==wxid) throw Error('微信身份已变更')
      const messages = this.db.prepare(`SELECT seq,wx_account,group_id,group_name,sender_id,sender_name,msg_id,msg_time,msg_type,content,${this.recallColumn}
          FROM wx_messages WHERE wx_account=? AND group_id=? AND seq>? ORDER BY seq LIMIT ?`).all(wxid,group,cursor,limit)
      return { wxid, messages, cursor: messages.at(-1)?.seq ?? cursor }
    } finally { this.db.exec('ROLLBACK') }
  }
  stop() { this.db?.close(); this.db=null }
}
class CallbackSource {
  constructor(port, key, wxid) { this.port=port; this.key=key; this.wxid=wxid }
  async start() {
    this.server = createServer({requestTimeout:10000}, async (req,res) => {
      const done = code => { res.writeHead(code); res.end() }
      const auth = Buffer.from(req.headers.authorization || ''), expected = Buffer.from('Bearer '+this.key)
      if (req.method!=='POST'||req.url!=='/wechat/events'||req.headers.origin||auth.length!==expected.length||!timingSafeEqual(auth,expected)) return done(403)
      try {
        let bytes=0; const parts=[]
        for await (const chunk of req) { bytes+=chunk.length; if(bytes>2097152) return done(413); parts.push(chunk) }
        const data=JSON.parse(Buffer.concat(parts).toString('utf8'))
        if(data.wx_account!==this.wxid) return done(409)
        if(data.online===0) { if(data.messages?.length) return done(422); this.session=null; return done(204) }
        online(data)
        const messages=data.messages??[]
        if(!Array.isArray(messages)||messages.length>1000||messages.some(m=>!m || m.wx_account!==this.wxid)) return done(422)
        this.session={wx_account:data.wx_account,online:1,heartbeat:data.heartbeat}
        if(messages.length) {
          if(!this.receive) return done(503)
          try { await this.receive(messages) } catch { return done(503) }
        }
        done(204)
      } catch { done(400) }
    })
    this.server.listen(this.port,'127.0.0.1')
    await once(this.server,'listening')
  }
  identity() { return online(this.session) }
  sync() { return {wxid:this.identity(),messages:[]} }
  stop() { this.receive=null; this.session=null; this.server?.close(); this.server?.closeAllConnections() }
}
function sourceConfig(env) {
  const name=env.DFH_WECHAT_PROVIDER?.trim().toLowerCase()
  const fail=error=>({channel:null,error})
  if(!name) return fail('未配置消息源，请设置 DFH_WECHAT_PROVIDER 后从托盘退出并重启')
  if(name==='car'||name==='gwpad') return {channel:name==='car'?'car':'ipad'}
  if(!['callback','sqlite','hook','decrypt'].includes(name)) return fail('当前版本支持 sqlite、callback、hook、decrypt、gwpad 和 car，请修改 DFH_WECHAT_PROVIDER 后重启')
  if(name!=='decrypt' && !accountPattern.test(env.DFH_WECHAT_ACCOUNT||'')) return fail('请配置有效的 DFH_WECHAT_ACCOUNT')
  if(name==='hook' && !env.DFH_WECHAT_ACCOUNT?.trim()) return fail('Hook 来源需要配置 DFH_WECHAT_ACCOUNT')
  if(name==='decrypt' && env.DFH_WECHAT_ACCOUNT && !accountPattern.test(env.DFH_WECHAT_ACCOUNT)) return fail('DFH_WECHAT_ACCOUNT 格式无效')
  if(name==='sqlite' && !env.DFH_WECHAT_DB?.trim()) return fail('请配置授权明文库路径 DFH_WECHAT_DB')
  if(name==='callback') {
    if(!/^[1-9]\d{0,4}$/.test(env.DFH_WECHAT_PORT||'') || Number(env.DFH_WECHAT_PORT)>65535) return fail('DFH_WECHAT_PORT 应在 1 至 65535 之间')
    if(!(env.DFH_WECHAT_CALLBACK_KEY?.length>=32)) return fail('DFH_WECHAT_CALLBACK_KEY 至少需要 32 个字符')
  }
  return {channel:name}
}
function configuredChannel(env) { return sourceConfig(env).channel }
module.exports={ PlainSource, CallbackSource, configuredChannel, sourceConfig, accountPattern }
