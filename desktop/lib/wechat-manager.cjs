const { createHmac } = require('node:crypto')
const { wechatAccount } = require('./wechat-access.cjs')
const { WechatDeliveryQueue } = require('./wechat-delivery-queue.cjs')
const { accountPattern } = require('./wechat-sources.cjs')

const idle = channel => ({ service:{channel,state:channel?'stopped':'unconfigured'},phase:'idle',wxid:'',qr:null,messages:[],delivered:0,deliveryPending:0,deliveryFailed:0,error:'',errorCode:'',diagnostics:null,errors:[],lastSync:0 })
const denied = message => Object.assign(Error(message),{fatal:true})
function validMessageId(value) {
  return typeof value==='string' && /^[1-9][0-9]{0,19}$/.test(value) &&
    (value.length<20 || value<='18446744073709551615')
}
function normalize(m, wxid) {
  if (m.wx_account && m.wx_account!==wxid) throw denied('微信账号不一致，请重新连接')
  const time = Number(m.msg_time ?? m.createTime)
  const row = { wx_account:wxid, group_id:m.group_id ?? m.groupId ?? m.fromWxid, group_name:m.group_name ?? m.groupName ?? '',
    sender_id:m.sender_id ?? m.senderId, sender_name:m.sender_name ?? m.senderName ?? '', msg_id:m.msg_id ?? m.id,
    msg_time:time>1e11?Math.floor(time/1000):time, msg_type:Number(m.msg_type ?? m.msgType),content:m.content }
  const target = m.recallTarget ?? m.recall_target
  if (row.msg_type===10000 && validMessageId(target)) row.recallTarget=target
  if (!accountPattern.test(row.sender_id||'') || row.sender_id===row.group_id || !validMessageId(row.msg_id) ||
    !Number.isInteger(row.msg_type)||!Number.isInteger(row.msg_time)||typeof row.content!=='string'||row.content.length>20000) row.invalid='发送人、消息编号、内容或时间无效'
  return row
}
class WechatManager {
  constructor(options) {
    Object.assign(this,options)
    this.view=idle(this.channel)
    this.groups=new Set()
    this.watches=new Map()
    this.serial=Promise.resolve()
    this.names=new Map()
    this.abort=new AbortController()
    this.paused=false
    // Auto-reconnect state for decrypt channel
    this._reconnectTimer=null
    this._reconnectAttempts=0
    // authorize() memory cache: avoids a redundant auth/me round-trip on every
    // start() and auto-reconnect when the token is still fresh (60 s window).
    this._authCache=null
  }
  publish(patch) {
    if(this.abort.signal.aborted) return
    Object.assign(this.view,patch)
    if(this.queue) Object.assign(this.view,{deliveryPending:this.queue.count(),deliveryFailed:this.queue.errorCount(),errors:this.queue.errors()})
    this.emit(this.view)
  }
  async request(path,options={}) {
    const response=await this.fetch(this.origin+'/api/'+path,{...options,bypassCustomProtocolHandlers:true,redirect:'error',
      signal:AbortSignal.any([this.abort.signal,AbortSignal.timeout(9000)])})
    const body=await response.json().catch(()=>null)
    this.abort.signal.throwIfAborted()
    if(response.status===403 && body?.code==='SOURCE_INVALID') throw denied('采集签名校验失败，请核对消息源、业务账号、两端签名密钥和系统时间（允许偏差 90 秒）')
    if([401,403].includes(response.status)) throw denied(body?.message||'登录或权限已失效')
    if(!response.ok||![0,'0'].includes(body?.code)) throw Object.assign(Error(body?.message||`业务接口异常 HTTP ${response.status}`),{status:response.status,code:body?.code})
    return body.data
  }
  async authorize() {
    // Fresh in-memory cache (60 s): a hit skips the auth/me network round-trip
    // entirely while preserving the account-switch guard.
    if(this._authCache && Date.now()<this._authCache.until) {
      if(this.view.accountId && this.view.accountId!==this._authCache.owner) throw denied('业务账号已切换，已停止采集')
      if(!this.view.accountId) this.view.accountId=this._authCache.owner
      return
    }
    const data=await this.request('auth/me')
    let owner
    try { owner=wechatAccount({code:0,data}) } catch(error) { throw denied(error.message) }
    if(this.view.accountId && this.view.accountId!==owner) throw denied('业务账号已切换，已停止采集')
    this.view.accountId=owner
    this._authCache={owner,until:Date.now()+60000}
  }
  async start() {
    await this.authorize()
    // Set authUntil immediately after the first authorize so the first tick()
    // doesn't fire another auth/me request right away (guard fires at -8 s).
    this.authUntil = Date.now() + 30000
    if(!['sqlite','callback','hook','decrypt','ipad','car'].includes(this.channel)) throw Error(this.configurationError || '未配置消息源')
    if(!this.key || this.key.length<32) throw Error('请配置客户端与服务端的采集签名密钥')
    if(['sqlite','callback'].includes(this.channel) && (this.boundOrigin!==this.origin || this.boundAccount!==this.view.accountId)) {
      throw Error('消息源未绑定当前服务器和业务账号，请核对 DFH_WECHAT_BUSINESS_ORIGIN 与 DFH_WECHAT_BUSINESS_ACCOUNT')
    }
    this.startedAt=Math.floor(Date.now()/1000)
    this.publish({phase:'starting'})
    try {
      // For long-running sources (decrypt channel memory scan can take 1–3 min),
      // poll the source's internal phase every 500 ms and push updates so the
      // renderer sees granular progress instead of a static "starting" banner.
      let _phasePoller = null
      if (this.channel === 'decrypt' && typeof this.source?.status === 'function') {
        _phasePoller = setInterval(() => {
          if (this.abort.signal.aborted) { clearInterval(_phasePoller); return }
          const livePhase = this.source.status().phase
          if (livePhase && livePhase !== this.view.phase) this.publish({ phase: livePhase })
        }, 500)
      }
      let service
      try {
        try {
          service = await this.source.start({accountId:this.view.accountId,origin:this.origin})
        } catch (startError) {
          // Bridge process transient crash on first attempt (ECONNRESET/ECONNREFUSED):
          // retry once automatically so the user never sees a raw socket error.
          const transient = startError?.code === 'ECONNRESET' || startError?.code === 'ECONNREFUSED' || startError?.code === 'DECRYPT_TIMEOUT'
          if (!transient || this.abort.signal.aborted) throw startError
          this.publish({phase:'starting'})
          await new Promise(r => setTimeout(r, 2000))
          if (this.abort.signal.aborted) throw startError
          service = await this.source.start({accountId:this.view.accountId,origin:this.origin})
        }
      } finally {
        if (_phasePoller !== null) clearInterval(_phasePoller)
      }
      this.abort.signal.throwIfAborted()
      if (this.channel === 'decrypt' && this.source) {
        this._reconnectAttempts = 0
        this.source.onUnavailable = () => this._scheduleReconnect()
      }
      if(['ipad','car'].includes(this.channel)) {
        const qr=await (this.channel==='car'?this.source.getQrCar({loginType:'car',deviceName:'Dafuhao Desktop'}):this.source.getQr())
        if(!qr?.uuid||qr.success===false) throw Error(qr?.message||'获取二维码失败')
        this.publish({phase:'waiting',qr,service:{...service,channel:this.channel}})
      } else {
        // Snapshot immediately, before the first directory request or timer tick.
        if(this.channel==='sqlite') {
          try { this.openQueue(this.source.identity()) }
          catch(error) { if(error.code!=='WECHAT_OFFLINE') throw error }
        }
        this.publish({phase:'connecting'})
      }
      this.schedule(50)
    } catch(error) {
      // Keep IPC event order authoritative even if the rejected invoke resolves first.
      const sourceState = this.source?.status?.() || {}
      this.publish({...idle(this.channel),phase:'error',error:error.message,
        errorCode:error.code || sourceState.errorCode || '',
        diagnostics:sourceState.diagnostics || null})
      await this.stop()
      throw error
    }
    return this.view
  }
  schedule(delay) {
    clearTimeout(this.timer)
    if(!this.paused&&!this.abort.signal.aborted) this.timer=setTimeout(()=>void this.tick(),delay)
  }
  pause(value) {
    if(this.abort.signal.aborted) return
    this.paused=value
    clearTimeout(this.timer)
    this.publish({phase:value?'paused':'connecting'})
    if(!value&&!this.busy) this.schedule(0)
  }
  serialize(action) {
    const pending=this.serial.then(action)
    this.serial=pending.catch(()=>{})
    return pending
  }
  signed(path,body) {
    const source=this.channel
    const stamp=String(Math.floor(Date.now()/1000))
    const sig=createHmac('sha256',this.key).update([this.view.accountId,source,stamp,body].join('\n')).digest('hex')
    return this.request(path,{method:'POST',headers:{'Content-Type':'application/json','X-Wx-Source':source,'X-Wx-Time':stamp,'X-Wx-Signature':sig},body})
  }
  applyDirectory(data) {
    if(String(data.accountId)!==this.view.accountId) throw denied('业务账号已切换')
    if(data.watchVersion!==1) throw denied('请先升级服务端至 0.2.1')
    this.directory=data.items.filter(g=>g.wx_account===this.view.wxid)
    this.observed=new Map(Object.entries(data.observed||{}))
    this.watches=new Map(this.directory.filter(g=>g.mode==='enabled' && g.matchStatus==='matched' && g.group_id && g.startedAt).map(g=>[g.group_id,g]))
    this.groups=new Set(this.watches.keys())
  }
  async discover(observations,initial=false) {
    const wanted=new Set(this.directory.map(g=>g.group_name))
    const changes=new Map()
    for(const record of observations) {
      const id=record.group_id, name=typeof record.group_name==='string'?record.group_name.trim():''
      if(!name || name.length>128 || !/^[A-Za-z0-9_.@-]{1,64}@chatroom$/.test(id) || /^screen_[a-f0-9]{32}@chatroom$/.test(id)) continue
      if(wanted.has(name)||this.observed.has(id)||changes.has(id)) changes.set(id,name)
    }
    const rooms=[]
    for(const [group_id,group_name] of changes) if(this.observed.get(group_id)!==group_name) rooms.push({group_id,group_name})
    const pending=this.directory.some(g=>g.mode==='enabled'&&!g.startedAt)
    if(!pending && !rooms.length) return
    const startedAt=initial ? this.startedAt : Math.floor(Date.now()/1000)
    const data=await this.signed('wechat/groups/discover',JSON.stringify({wx_account:this.view.wxid,rooms,startedAt}))
    this.applyDirectory(data)
  }
  openQueue(wxid) {
    const queue=new WechatDeliveryQueue({source:this.channel,userDataPath:this.userDataPath,owner:JSON.stringify([this.origin,this.view.accountId,wxid])})
    try {
      if(this.channel==='sqlite' && !queue.db.prepare('SELECT 1 FROM progress WHERE source=?').get('sqlite:initial')) {
        queue.enqueue([],this.channel,this.source.highWater(wxid),'sqlite:initial')
      }
    } catch(error) { queue.close(); throw error }
    this.queue=queue
    this.publish({wxid,qr:null,phase:'connecting'})
  }
  async refreshDirectory(wxid) {
    const data=await this.request('wechat/groups?wx_account='+encodeURIComponent(wxid))
    this.applyDirectory(data)
    let observations=[]
    if(this.channel==='sqlite') {
      const mark=this.source.highWater(wxid)
      for(const room of this.source.rooms(wxid,this.scanned||0)) this.names.set(room.group_id,room)
      this.scanned=mark
      observations=[...this.names.values()]
    } else if(this.channel==='decrypt' && typeof this.source.loadRooms==='function') {
      for(const room of await this.source.loadRooms()) this.names.set(room.group_id,room)
      observations=[...this.names.values()]
    }
    await this.discover(observations,!this.initialized)
    this.initialized=true
  }
  async receive(messages,cursor,progressKey) {
    this.abort.signal.throwIfAborted()
    if(this.paused || !this.authUntil || Date.now()>this.authUntil) throw Error('采集已暂停，请重投')
    const normalized=messages.map(m=>normalize(m,this.view.wxid))
    if(this.channel!=='sqlite' && normalized.length) {
      const eligible=normalized.filter(m=>{
        // Drop replay events (older than the room's watch start): they must never
        // rename an active room or create a false duplicate during discover().
        const active=this.watches.get(m.group_id)
        if(active && m.msg_time<active.startedAt) return false
        const previous=this.observed.get(m.group_id)
        let name=typeof m.group_name==='string'?m.group_name.trim():''
        // If the channel delivers an empty group_name but we have seen this room
        // before, substitute the last known name so discover() can still run and
        // the message is not permanently lost due to a missing display name.
        if(!name && previous) { name=previous; m.group_name=previous }
        if(!name || !m.group_id || !String(m.group_id).endsWith('@chatroom')) return false
        const wanted=this.directory.some(g=>g.group_name===name || g.group_name===previous)
        return wanted || !previous
      })
      await this.discover(eligible)
    }
    if(this.paused || Date.now()>this.authUntil) throw Error('采集已暂停，请重投')
    const rows=[]
    for(const m of normalized) {
      const watch=this.watches.get(m.group_id)
      if(!watch || m.msg_time<watch.startedAt) continue
      // The watch entry carries the authoritative group name from the server
      // directory, so a message with an empty or matching name is accepted as-is;
      // only a conflicting non-empty name is rejected.
      const reported=typeof m.group_name==='string'?m.group_name.trim():''
      if(reported && reported!==watch.group_name) continue
      rows.push({...m,group_name:watch.group_name,watchOwner:watch.salespersonId,watchGeneration:watch.generation})
    }
    try { this.queue.enqueue(rows,this.channel,cursor,progressKey) }
    catch(error) { this.publish({error:error.message,phase:'retrying'}); throw error }
    if(rows.length) this.publish({messages:[...this.view.messages,...rows].slice(-50)})
  }
  async drain() {
    for(const row of this.queue.ready(this.groups)) {
      this.abort.signal.throwIfAborted()
      if(this.paused||Date.now()>this.authUntil) break
      try {
        const result=await this.signed('wechat/ingest',row.body)
        const receipt=result.message, m=JSON.parse(row.body)
        if(!/^[a-f0-9]{64}$/.test(receipt?.id||'')||['wx_account','group_id','msg_id','sender_id'].some(k=>receipt[k]!==m[k])) throw Error('回执与原消息不符，已保留待补推')
        this.queue.ack(row.id)
        this.view.delivered++
      } catch(error) {
        this.abort.signal.throwIfAborted()
        if(error.status===422||['WECHAT_MESSAGE_CONFLICT','GROUP_INACTIVE','WATCH_HISTORY'].includes(error.code)) { this.queue.defer(row.id,error.message); continue }
        this.queue.defer(row.id); throw error
      }
    }
  }
  async tick() {
    if(this.busy||this.paused||this.abort.signal.aborted) return
    this.busy=true
    let delay=1200
    try {
      // Only re-authorize when the token window is within 8 s of expiry (or never set).
      // Previously authorize() was called every tick (~1.2 s), causing a server round-trip
      // on every cycle and triggering exponential backoff on any transient network hiccup.
      if(!this.authUntil || Date.now() > this.authUntil - 8000) await this.authorize()
      let {wxid,qr}=this.view
      if(qr && !wxid) {
        const check=await this.source.checkQr(qr.uuid)
        if(check.success===false) throw denied(check.message||'请重新扫码')
        if(!check.wxid) return
        wxid=check.wxid
      } else if(!wxid) wxid=this.source.identity()
      this.abort.signal.throwIfAborted()
      if(!accountPattern.test(wxid||'')) throw denied('微信账号无效')
      if(!this.queue) this.openQueue(wxid)
      if(this.source.identity && this.source.identity()!==wxid) throw denied('微信身份已改变')
      await this.serialize(()=>this.refreshDirectory(wxid))
      if(this.paused) return
      this.authUntil=Date.now()+30000  // 30 s window; re-auth guard in tick() fires at -8 s
      if(this.channel==='callback') this.source.receive=messages=>this.serialize(async()=>{
        if(this.source.identity()!==wxid) throw denied('微信身份已改变')
        await this.refreshDirectory(wxid)
        await this.receive(messages)
      })
      if(this.queue.count()) await this.drain()
      if(this.paused || this.abort.signal.aborted) return
      if(this.queue.count()>=this.queue.max) throw Error('队列已满，已暂停读取，请处理待补推消息')
      if(this.channel==='sqlite') {
        // A paused room must never advance when a different room catches up.
        const rooms=Array.from(this.groups)
        const offset=(this.nextRoom||0)%(rooms.length||1)
        let remaining=Math.min(200,this.queue.max-this.queue.count())
        for(let i=0;i<rooms.length && remaining;i++) {
          const index=(offset+i)%rooms.length, group=rooms[index]
          const progressKey='sqlite:'+group
          const batch=this.source.sync(wxid,this.queue.cursor(progressKey)||this.queue.cursor('sqlite:initial'),group,remaining)
          if(batch.messages.length) {
            await this.receive(batch.messages,batch.cursor,progressKey)
            remaining-=batch.messages.length
          }
          this.nextRoom=index+1
        }
        if(this.queue.count()) await this.drain()
      } else if(this.channel!=='callback' && this.directory.some(g=>g.mode==='enabled')) {
        const batch=this.pendingBatch || await this.source.sync(wxid,this.queue.cursor(this.channel))
        if(batch.success===false||batch.wxid!==wxid||!Array.isArray(batch.messages)) throw Error(batch.message||'微信离线，请重新连接')
        this.pendingBatch=batch
        await this.receive(batch.messages,batch.cursor)
        this.pendingBatch=null
        if(batch.messages.length) await this.drain()
      }
      if(this.abort.signal.aborted) return
      if(!this.paused) this.publish({phase:this.directory.some(g=>g.mode==='enabled')?'syncing':'ready',error:'',lastSync:Date.now()})
      if(this.queue.count() && this.groups.size) delay=500
      this.failures=0
    } catch(error) {
      if(this.abort.signal.aborted||this.paused) return
      this.authUntil=0
      delay=Math.min(30000,1000*2**(this.failures=(this.failures||0)+1))
      if(error.fatal) {
        this.queue?.close(); this.queue=null
        this.publish({...idle(this.channel),phase:'error',error:error.message})
        await this.stop()
      } else this.publish({phase:'retrying',error:error.message})
    } finally { this.busy=false; this.schedule(delay) }
  }
  /**
   * Backoff-ladder auto-reconnect for the decrypt channel (mirrors dafuhaovip
   * connection.arm/retry). Each attempt restarts the bridge via source.start()
   * which prefers the persisted key cache, then restores the view phases so
   * the renderer sees reconnecting → connecting → syncing instead of a dead
   * error banner until the user clicks start again.
   */
  _scheduleReconnect() {
    if (this.abort.signal.aborted) return
    const delays = [1000, 2000, 4000, 8000, 16000, 30000]
    if (this._reconnectAttempts >= delays.length) {
      this.publish({...idle(this.channel),phase:'error',error:'自动重连失败已达上限，请手动重新启动采集'})
      return
    }
    const delay = delays[this._reconnectAttempts]
    this._reconnectAttempts += 1
    this.publish({phase:'reconnecting',error:''})
    clearTimeout(this._reconnectTimer)
    this._reconnectTimer = setTimeout(async () => {
      if (this.abort.signal.aborted) return
      try {
        await this.source.stop()
        await this.source.start({accountId:this.view.accountId,origin:this.origin})
        this._reconnectAttempts = 0
        this.authUntil = Date.now() + 30000
        this.publish({phase:'connecting',error:''})
        this.schedule(50)
      } catch (error) {
        this.publish({phase:'reconnecting',error:error.message})
        this._scheduleReconnect()
      }
    }, delay)
  }
  _cancelReconnect() {
    clearTimeout(this._reconnectTimer)
    this._reconnectTimer = null
    this._reconnectAttempts = 0
    if (this.source && typeof this.source.onUnavailable === 'function') {
      try { this.source.onUnavailable = null } catch { /* leave as-is */ }
    }
  }
  async stop() {
    this._cancelReconnect()
    if(this.abort.signal.aborted) return
    clearTimeout(this.timer)
    this.abort.abort()
    this.queue?.close(); this.queue=null
    await this.source?.stop()
  }
}
module.exports={ WechatManager, idle }
