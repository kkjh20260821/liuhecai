const universe=Array.from({length:49},(_,i)=>i+1)
export function matchConditions(items,keys,mode='union') {
  const selected=items.filter(x=>keys.includes(x.key))
  const groups=new Map(),union=new Set()
  for(const item of selected){
    if(!groups.has(item.category))groups.set(item.category,new Set())
    for(const n of item.numbers)if(universe.includes(n)){union.add(n);groups.get(item.category).add(n)}
  }
  const excluded=mode==='complement'?[...union]:[]
  const matched=mode==='complement'?universe.filter(n=>!union.has(n)):
    mode==='intersection'&&groups.size?universe.filter(n=>[...groups.values()].every(group=>group.has(n))):[...union]
  return {matched:matched.sort((a,b)=>a-b),excluded:excluded.sort((a,b)=>a-b)}
}
export function addAmount(amounts,numbers,delta) {
  const value=Number(delta)
  if(!Number.isFinite(value)||value<=0||value>9999999.99)throw new Error('快捷金额须为正数且不超过 9999999.99')
  if(!/^\d+(?:\.\d{1,2})?$/.test(String(delta)))throw new Error('快捷金额最多两位小数')
  const next={...amounts}
  for(const n of numbers){const old=Number(next[n]);next[n]=((Math.round((Number.isFinite(old)?old:0)*100)+Math.round(value*100))/100).toFixed(2)}
  return next
}
