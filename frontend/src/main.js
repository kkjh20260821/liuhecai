import { createApp } from 'vue'
import App from './App.vue'
import router from './router'
import { installClientDiagnostics } from './api'
import './styles.css'
import './sales.css'
import './account.css'
import './sales-workbench.css'
import './tail-entry.css'
import './combination-entry.css'
import './direct-entry.css'
installClientDiagnostics()
createApp(App).use(router).mount('#app')
import './state/wechatSync'
window.dafuhaoClient?.wechat?.onOpen?.(() => router.push('/wechat-inbox'))
