import defaults from './playDefaults.json'
import { playCodes, playGroups } from './plays'

export const configGroups = [
  { name: '不中组', plays: playGroups['不中'] },
  { name: '尾数连组', plays: playGroups['尾数连'] },
  { name: '连码', plays: ['二中特','二全中','特串','三中三','三中二'] },
  { name: '连肖组', plays: playGroups['生肖连'] },
  { name: '其他玩法', plays: ['平特尾','平特肖','平码','特码'] }
]
export const sharedRebate = code => ['SAN_ZHONG_ER','ER_ZHONG_TE'].includes(code)
export function configRows(rows = defaults) {
  const byKey = new Map(rows.map(row => [`${row.playCode}:${row.variantCode}`, row]))
  return Object.fromEntries(Object.entries(playCodes).map(([name,code]) => {
    const variants = defaults.filter(row => row.playCode === code).map(row => ({...row,...byKey.get(`${code}:${row.variantCode}`)}))
    return [name, { code, allowed: variants[0].allowed, variants }]
  }))
}
export function flattenConfig(rows) {
  return Object.values(rows).flatMap(row => row.variants.map(variant => {
    const rebate = sharedRebate(row.code) ? row.variants[0].rebateRate : variant.rebateRate
    return { playCode: row.code, variantCode: variant.variantCode, allowed: row.allowed,
      odds: variant.odds === '' || variant.odds == null ? null : variant.odds,
      rebateRate: rebate === '' || rebate == null ? null : rebate }
  }))
}
