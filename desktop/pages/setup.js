const form = document.querySelector('#setup')
const server = document.querySelector('#server')
const button = document.querySelector('#connect')
const error = document.querySelector('#error')
window.dafuhaoSetup.getSettings().then(settings => {
  server.value = settings.serverUrl || ''
  error.textContent = settings.error || ''
  server.focus()
}).catch(() => { error.textContent = '设置读取失败，请重新启动客户端' })
form.addEventListener('submit', async event => {
  event.preventDefault()
  button.disabled = true
  button.textContent = '正在连接…'
  error.textContent = ''
  try {
    const result = await window.dafuhaoSetup.connect(server.value)
    if (!result.ok) error.textContent = result.message
  } catch { error.textContent = '连接失败，请检查地址后重试' }
  finally { button.disabled = false; button.textContent = '连接并打开' }
})
