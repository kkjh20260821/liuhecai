import { zodiacs } from './plays.js'

export const zodiacChoices = ['马','蛇','龙','兔','虎','牛','鼠','猪','狗','鸡','猴','羊']
export const zodiacColors = ['#64748b','#b7791f','#e46d2a','#d45f8f','#7c5bd6','#1f9d73','#d94f4f','#2d87c8','#93633e','#c69122','#3f70b5','#a95d87']
export function zodiacGroups(yearZodiac) {
  const offset = zodiacs.indexOf(yearZodiac)
  if (offset < 0) throw new Error('生肖配置无效')
  return Array.from({length:12}, (_,i) => ({ groupNo:i+1, zodiac:zodiacs[(offset-i+12)%12], numbers:Array.from({length:5}, (_,j)=>i+1+j*12).filter(n=>n<=49) }))
}
export function validateZodiac(payload, year) {
  if (!payload || payload.year !== year || typeof payload.persisted !== 'boolean' || !Number.isSafeInteger(payload.revision) || payload.revision < 0 || payload.persisted !== (payload.revision > 0)) throw new Error('年度生肖配置信息不完整，请重新读取')
  const expected = zodiacGroups(payload.yearZodiac)
  if (!Array.isArray(payload.groups) || payload.groups.length !== 12 || expected.some((row,i) => {
    const got = payload.groups[i]
    return !got || got.groupNo !== row.groupNo || got.zodiac !== row.zodiac || JSON.stringify(got.numbers) !== JSON.stringify(row.numbers)
  })) throw new Error('年度号码映射不完整，请重新读取')
  return payload
}
