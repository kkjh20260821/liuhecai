// Source pure alert policy helpers; retained release ranges in docs/evidence/admin-resources-static.json.
export const defaultResourcePolicy = { enabled: false, cpu: 85, memory: 90, heap: 85, pool: 90, errors: 1, latency: 1e3, waiting: 1, duration: 30 };

export function validResourcePolicy(e) {
  return typeof e.enabled == `boolean` && [`cpu`, `memory`, `heap`, `pool`, `errors`].every((t) => Number.isFinite(e[t]) && Number(e[t]) > 0 && Number(e[t]) <= 100) && Number.isFinite(e.latency) && e.latency > 0 && e.latency <= 6e4 && Number.isInteger(e.waiting) && e.waiting >= 1 && e.waiting <= 1e5 && Number.isInteger(e.duration) && e.duration >= 5 && e.duration <= 240;
}
;

export function resourceFindingGuide(e) {
  return [`5xx`, `alert-errors`, `alert-latency`].includes(e) ? { area: `requests`, action: `查看接口与排查建议`, steps: [`先查看下方报错接口及响应耗时，确认影响的是哪个功能。`, `按接口、域名和发生时间核对服务器日志；5xx表示请求处理失败，当前统计无法直接确定原因。`, `若集中在事件推送接口，结合连接断开、超时及服务端异常日志核实，不凭响应耗时判断根因。`] } : e.startsWith(`waiting-`) || e.startsWith(`pool-`) || [`alert-pool`, `alert-waiting`].includes(e) ? { area: `database`, action: `查看连接与排查建议`, steps: [`对照触发时的连接占用、上限和等待数，确认是业务池还是监控池。`, `查看当前数据库活动中的长事务和等待事件，再结合慢查询日志排查。`, `暂时没有活动记录不表示之前没有拥堵；不要仅凭连接等待直接调大连接池。`] } : { area: `resources`, action: `查看指标与排查建议`, steps: e === `dropped` ? [`采样丢失意味着请求统计可能不完整，不能把现有数量当作全部。`, `结合流量变化、资源趋势和服务器日志排查采集压力。`] : e === `missing` ? [`“—”表示尚未采集或平台不支持，不代表资源占用为零。`, `刷新后仍缺失时，核对操作系统支持情况和采集日志；其他可用指标可继续查看。`] : [`结合下方趋势确认占用是否持续升高，并对照请求量、连接等待和响应耗时。`, `按触发时间核对服务器进程或PHP日志，再决定是否需要调整资源。`] };
}
;

export function resourceFindings(e, t, n) {
  let r = [];
  for (let [t2, n2] of e.pools.entries()) (n2.waiting ?? 0) > 0 && r.push({ key: `waiting-${t2}`, title: `${n2.purpose}正在排队`, detail: `${n2.waiting} 个线程等待连接`, kind: `observation` }), n2.status !== `AVAILABLE` && r.push({ key: `pool-${t2}`, title: `${n2.purpose}${n2.status === `CLOSED` ? `已关闭` : `指标不可用`}`, detail: `请核对连接池状态；缺失指标不当作零`, kind: `data` });
  if (e.requests.summary.serverErrors > 0 && r.push({ key: `5xx`, title: `最近出现服务端错误`, detail: `最近 ${e.requests.windowSeconds} 秒有 ${e.requests.summary.serverErrors} 个5xx响应`, kind: `observation` }), e.requests.droppedSamples > 0 && r.push({ key: `dropped`, title: `请求统计存在采样丢失`, detail: `累计丢弃 ${e.requests.droppedSamples} 条，统计可能不完整`, kind: `data` }), [e.systemCpu, e.memoryTotal, e.memoryFree, e.heapMax, e.diskTotal, e.diskUsable].some((e2) => e2 === null) && r.push({ key: `missing`, title: `部分资源指标不可用`, detail: `可能尚未采集或平台不支持，请结合其他指标判断`, kind: `data` }), !n.enabled || !validResourcePolicy(n)) return r;
  let i = (r2, i2) => {
    let a2 = null, o = null;
    for (let s = t.length - 1; s >= 0; s--) {
      let c = t[s], l = r2(c), u = Date.parse(c.sampledAt);
      if (c.instanceId !== e.instanceId || l === null || !Number.isFinite(l) || l < i2 || o !== null && (o - u > 15e3 || o <= u)) break;
      if (a2 === null) {
        if (c.sampledAt !== e.sampledAt) break;
        a2 = u;
      }
      if (a2 - u >= n.duration * 1e3) return true;
      o = u;
    }
    return false;
  }, a = [[`cpu`, `系统CPU`, n.cpu, (e2) => e2.systemCpu === null ? null : e2.systemCpu * 100], [`memory`, `系统内存占用`, n.memory, (e2) => e2.memoryTotal && e2.memoryFree !== null ? (1 - e2.memoryFree / e2.memoryTotal) * 100 : null], [`heap`, `PHP内存占用`, n.heap, (e2) => e2.heapMax ? e2.heapUsed / e2.heapMax * 100 : null], [`pool`, `业务连接池占用`, n.pool, (e2) => e2.pools[0]?.maximum && e2.pools[0]?.active !== null ? e2.pools[0].active / e2.pools[0].maximum * 100 : null], [`errors`, `5xx比例`, n.errors, (e2) => e2.requests.summary.requests ? e2.requests.summary.serverErrors / e2.requests.summary.requests * 100 : null], [`latency`, `平均响应耗时`, n.latency, (e2) => e2.requests.summary.averageMs], [`waiting`, `等待连接线程`, n.waiting, (e2) => e2.pools[0]?.waiting ?? null]];
  for (let [e2, t2, o, s] of a) i(s, o) && r.push({ key: `alert-${e2}`, title: `${t2}持续超阈值`, detail: `连续采样≥${n.duration}秒，阈值 ${o}${e2 === `latency` ? `ms` : e2 === `waiting` ? `个` : `%`}`, kind: `alert` });
  return r;
}
;

