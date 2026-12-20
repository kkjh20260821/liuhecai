// Wave-color mapping visible in source evidence 02-sales.jpg.
const red = new Set([1,2,7,8,12,13,18,19,23,24,29,30,34,35,40,45,46])
const blue = new Set([3,4,9,10,14,15,20,25,26,31,36,37,41,42,47,48])
export function waveColor(value) {
  const number=Number(value)
  return red.has(number)?'#cf5360':blue.has(number)?'#3478cb':'#19a875'
}
export function numberZodiac(number,year) {
  const names=['鼠','牛','虎','兔','龙','蛇','马','羊','猴','鸡','狗','猪']
  const index=((Number(year)-4-(Number(number)-1))%12+12)%12
  return Number.isFinite(index)?names[index]:''
}
