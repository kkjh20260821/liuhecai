import {playRule,selectionValue,combinationCount} from './plays.js'
import {zodiacGroups} from './zodiac.js'

const shanghaiDate=value=>{
 const date=new Date(value)
 if(!Number.isFinite(date.getTime()))return ''
 const parts=new Intl.DateTimeFormat('en',{timeZone:'Asia/Shanghai',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(date)
 return ['year','month','day'].map(type=>parts.find(part=>part.type===type)?.value).join('-')
}

// A complete calendar must bracket today and contain no draw today.
// Unknown/inconsistent calendars do not establish that the market is resting.
export async function hongKongRestDay(now,readPage){
 const today=shanghaiDate(now);if(!today)return false
 try{
  const seen=new Set();let total,past=false,future=false
  for(let page=1;;page++){
   const data=await readPage(page,100)
   if(!Number.isSafeInteger(data?.total)||data.total<0||!Array.isArray(data.items))return false
   if(total===undefined)total=data.total
   if(total!==data.total||(!data.items.length&&seen.size<total))return false
   for(const row of data.items){
    if(row.lotteryCode!=='HONG_KONG'||seen.has(row.issueNumber))return false
    seen.add(row.issueNumber)
    const date=row.drawAt?shanghaiDate(row.drawAt):''
    if(!date||date===today)return false
    past ||= date<today;future ||= date>today
   }
   if(seen.size>=total)return seen.size===total&&past&&future
  }
 }catch{return false}
}

export function combinationPreview(play,payload,config={},yearZodiac){
 const rule=playRule(play),mode=payload.mode==='DRAG'?'drag':'normal'
 const canonical=value=>rule.kind==='tail'&&String(value).endsWith('尾')?String(value):selectionValue(value,rule.kind)
 const options=(rule.kind==='zodiac'&&yearZodiac?zodiacGroups(yearZodiac).map(row=>row.zodiac):rule.options).map(canonical),sort=values=>[...new Set(values.map(canonical))].sort((a,b)=>options.indexOf(a)-options.indexOf(b))
 const selected=sort(payload.selected||[]),heads=sort(payload.heads||[]),tails=sort(payload.tails||[])
 const count=combinationCount(play,mode,selected,heads,tails)
 if(!rule.combination||!count||count>5000)return {count,rows:[],heads,tails}
 const rows=[],ordered=values=>[...values].sort((a,b)=>options.indexOf(a)-options.indexOf(b))
 const formatOdds=value=>value==null||!Number.isFinite(Number(value))?'—':String(Number(Number(value).toFixed(3)))
 function append(values){
  const picks=ordered(values),variant=(rule.kind==='zodiac'&&picks.includes(yearZodiac))||(rule.kind==='tail'&&picks.includes('0尾'))?'B':'A'
  rows.push({selections:picks,label:picks.map(value=>/^\d+$/.test(value)?value.padStart(2,'0'):value).join('、'),oddsLabel:['三中二','二中特'].includes(play)?'A/B 开奖判定':`${variant} · ${formatOdds(variant==='B'?config.oddsB:config.oddsA)}`})
 }
 function choose(values,size,index=0,picked=[]){
  if(rows.length>=100)return
  if(picked.length===size){append(mode==='drag'?[...heads,...picked]:picked);return}
  for(let i=index;i<=values.length-(size-picked.length)&&rows.length<100;i++)choose(values,size,i+1,[...picked,values[i]])
 }
 if(rule.single)append(mode==='drag'?[...heads,...tails]:selected)
 else choose(mode==='drag'?tails:selected,mode==='drag'?rule.size-heads.length:rule.size)
 return {count,rows,heads,tails}
}
