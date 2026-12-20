export function decodeApiResponse(raw, status, ok) {
  let body
  const fail = (message, payload = null) => {
    const error = new Error(message)
    error.status = status
    error.payload = payload
    throw error
  }
  try { body = JSON.parse(raw) }
  catch { fail(`服务返回了无法解析的响应 (${status})`) }
  if (!ok) fail(body?.message || `请求失败 (${status})`, body)
  if (body === null || typeof body !== 'object') fail(`服务响应格式无效 (${status})`)
  if (Object.hasOwn(body, 'code')) {
    if (body.code !== 0 && body.code !== '0') fail(body.message || `请求失败 (${status})`, body)
    if (!Object.hasOwn(body, 'data')) fail(`服务响应缺少数据 (${status})`, body)
    return body.data
  }
  return body
}
