export const zodiacs = ['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪']
const chinese = { 2:'二',3:'三',4:'四',5:'五',6:'六',7:'七',8:'八',9:'九',10:'十',11:'十一',12:'十二',13:'十三',14:'十四',15:'十五' }
export const playGroups = {
  '特码':['特码'], '平码':['平码'], '平特尾':['平特尾'], '平特肖':['平特肖'],
  '连码':['三中三','三中二','二全中','特串','二中特'],
  '不中':Array.from({length:12},(_,i)=>`${chinese[i+4]}不中`),
  '生肖连':[2,3,4,5].map(n=>`${chinese[n]}肖连`),
  '尾数连':[2,3,4,5].map(n=>`${chinese[n]}尾连`)
}
export const playCodes = { '特码':'TE_MA','平码':'PING_MA','平特尾':'PING_TE_WEI','平特肖':'PING_TE_XIAO','三中三':'SAN_ZHONG_SAN','三中二':'SAN_ZHONG_ER','二全中':'ER_ZHONG_ER','特串':'TE_CHUAN','二中特':'ER_ZHONG_TE' }
for(const [n,label] of Object.entries(chinese)) {
  if(Number(n)>=4)playCodes[`${label}不中`]=`BU_ZHONG_${n}`
  if(Number(n)<=5){playCodes[`${label}肖连`]=`XIAO_LIAN_${n}`;playCodes[`${label}尾连`]=`WEI_LIAN_${n}`}
}
export const playLabel = code => Object.keys(playCodes).find(p=>playCodes[p]===code)||code
export const selectionValue = (value,kind) => kind==='tail'?`${value}尾`:String(value)
export function playRule(play) {
  const group = Object.keys(playGroups).find(g=>playGroups[g].includes(play))
  const prefix = Object.entries(chinese).find(([,name])=>play === `${name}不中` || play === `${name}肖连` || play === `${name}尾连`)
  const size = ({'三中三':3,'三中二':3,'二全中':2,'特串':2,'二中特':2})[play] || Number(prefix?.[0] || 1)
  const kind = ['生肖连','平特肖'].includes(group) ? 'zodiac' : ['尾数连','平特尾'].includes(group) ? 'tail' : 'normal'
  const options = kind === 'zodiac' ? zodiacs : Array.from({length:kind==='tail'?10:49},(_,i)=>kind==='tail'?i:i+1)
  return { group, size, kind, options, single:group==='不中', combination:['连码','不中','生肖连','尾数连'].includes(group) }
}
export function choose(n,k) { if(k<1||n<k)return 0;let r=1;for(let i=1;i<=k;i++)r=r*(n-i+1)/i;return Math.round(r) }
export function combinationCount(play,mode,selected=[],heads=[],tails=[]) {
  const r=playRule(play)
  if(mode==='drag' && (!heads.length || heads.length>=r.size || heads.some(v=>tails.includes(v))))return 0
  const count=mode==='drag'?heads.length+tails.length:selected.length
  if(r.single)return count===r.size?1:0
  return mode==='drag'?choose(tails.length,r.size-heads.length):choose(selected.length,r.size)
}
