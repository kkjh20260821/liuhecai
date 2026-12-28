export function checkedEntryCode(value, confirmation) {
  if (typeof value !== 'string' || [...value].length < 6 || new TextEncoder().encode(value).length > 72 || value !== value.trim() || /\p{Cc}/u.test(value)) {
    throw new Error('入口口令至少 6 个字符，最多 72 个 UTF-8 字节，首尾不得有空白')
  }
  if (value !== confirmation) throw new Error('两次输入的入口口令不一致')
  return value
}
