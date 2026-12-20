// Current published A/k helpers: one scheduled task and a successful-read checkpoint.
export function createWorkbenchScheduler(run, timers, now = Date.now, random = Math.random) {
  let timer, deadline = 0
  function schedule(delay) {
    deadline = now() + delay
    timer = timers.set(() => { schedule(2000); run() }, delay)
  }
  return {
    start() { if (timer === undefined) schedule(Math.floor(random() * 2000)) },
    hint() {
      if (timer === undefined) return
      const delay = 200 + Math.floor(random() * 600)
      if (now() + delay >= deadline) return
      timers.clear(timer); schedule(delay)
    },
    stop() { if (timer !== undefined) { timers.clear(timer); timer = undefined } }
  }
}

export function createWorkbenchCheckpoint(now = Date.now, interval = 30000) {
  let applied
  return {
    due(scope, stamp, force = false) { return force || !stamp || !applied || applied.scope !== scope || applied.stamp !== stamp || now() - applied.at >= interval },
    applied(scope, stamp) { applied = stamp ? {scope, stamp, at: now()} : undefined },
    reset() { applied = undefined }
  }
}
