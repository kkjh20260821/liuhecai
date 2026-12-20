<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api'
import AnnouncementHost from '../components/AnnouncementHost.vue'
const route = useRoute()
const home = computed(() => ({ path:'/', query:route.query.mobile === '1' ? { mobile:'1' } : {} }))
const releases = ref([]), loading = ref(true), error = ref('')
const downloading = ref('')
const release = id => releases.value.find(row => row.id === id)
const href = id => `${import.meta.env.VITE_API_BASE || ''}${release(id)?.url || ''}`
const setup = computed(() => release('windows/setup')?.available)
const portable = computed(() => release('windows/portable')?.available)
const platforms = [
  { name:'Windows', icon:'▦', detail:'64 位安装版与免安装版', id:'windows/setup', fallback:'windows/portable' },
  { name:'macOS', icon:'●', detail:'苹果电脑客户端' },
  { name:'Android', icon:'◆', detail:'支持 Android 7.0 及以上', id:'android/apk' },
  { name:'iOS', icon:'●', detail:'苹果手机与平板' }
]
function platformRelease(platform) { return release(platform.id)?.available ? platform.id : release(platform.fallback)?.available ? platform.fallback : null }
const features = [
  ['◫','独立桌面窗口','无需在多个浏览器标签中寻找页面，打开客户端即可开始工作。'],
  ['↻','数据实时同步','与网页版共用账号和数据库，切换电脑后业务数据保持一致。'],
  ['▣','快捷解析增强','支持剪贴板读取与多账号窗口，处理大量文本更加顺手。'],
  ['◇','安全权限一致','继续使用现有角色和页面权限，不会因为安装客户端而越权。']
]
async function load() {
  loading.value=true;error.value=''
  try {
    const payload = await api.get('/api/client-downloads')
    // Keep the page usable when an older backend returns a partial manifest.
    releases.value = Array.isArray(payload?.releases) ? payload.releases : []
    if (!Array.isArray(payload?.releases)) error.value = '版本信息响应不完整，请稍后重试'
  }
  catch(e) { releases.value=[];error.value=e.message }
  finally { loading.value=false }
}
async function downloadRelease(id, event) {
  if (event) event.preventDefault()
  if (downloading.value) return
  downloading.value=id; error.value=''
  try {
    if (id.startsWith('windows/')) await api.get('/api/client-downloads/windows')
    window.location.assign(href(id))
  } catch (e) {
    error.value=e?.message || '客户端发行文件暂不可用，请稍后重试'
  } finally { downloading.value='' }
}
onMounted(load)
</script>
<template>
  <div class="client-download">
    <header class="client-header"><RouterLink :to="home"><img src="/logo-icon.png" alt="大富豪"/><b>大富豪</b></RouterLink><RouterLink :to="home">返回业务系统</RouterLink></header>
    <main>
      <section class="client-hero">
        <span class="client-ready">{{ loading ? '正在获取客户端版本' : setup || portable ? 'Windows 客户端现已开放' : 'Windows 客户端暂未提供' }}</span>
        <h1>把大富豪装进电脑<br/><em>操作更专注，使用更顺手</em></h1>
        <p>{{ setup || portable ? '登录、数据、权限与网页版实时同步，下载安装后即可使用。' : '客户端安装包暂未提供，你可以继续使用网页版。' }}</p>
        <div class="client-actions">
          <a v-if="setup" class="client-primary" :class="{ busy:downloading==='windows/setup' }" :href="href('windows/setup')" download @click="downloadRelease('windows/setup',$event)">{{ downloading==='windows/setup' ? '正在检查…' : '下载安装版' }}</a><button v-else class="client-primary" disabled>下载安装版</button>
          <a v-if="portable" class="client-secondary" :class="{ busy:downloading==='windows/portable' }" :href="href('windows/portable')" download @click="downloadRelease('windows/portable',$event)">{{ downloading==='windows/portable' ? '正在检查…' : '下载免安装版' }}</a><button v-else class="client-secondary" disabled>下载免安装版</button>
        </div>
        <small>适用于 64 位 Windows 10 / Windows 11<span v-if="setup"> · 安装版 {{ release('windows/setup').version }}</span></small>
        <div v-if="error" class="client-error" role="alert">版本信息加载失败：{{ error }} <button @click="load">重试</button></div>
      </section>
      <section class="client-platforms" aria-label="选择客户端平台">
        <article v-for="platform in platforms" :key="platform.name" :class="{ ready:platformRelease(platform) }">
          <i aria-hidden="true">{{ platform.icon }}</i><div><b>{{ platform.name }}</b><span>{{ platform.detail }}</span></div>
          <a v-if="platformRelease(platform)" :href="href(platformRelease(platform))" download @click="platform.name==='Windows' ? downloadRelease(platformRelease(platform),$event) : null" :aria-label="`下载 ${platform.name} 客户端`">立即下载</a>
          <button v-else disabled>{{ platform.id ? loading ? '加载中…' : '暂未提供' : '敬请期待' }}</button>
        </article>
      </section>
      <section class="client-features"><h2>桌面端，工作起来更顺手</h2><p>客户端功能介绍，具体能力以发行版本为准</p><div class="client-feature-grid"><article v-for="feature in features" :key="feature[1]"><i aria-hidden="true">{{ feature[0] }}</i><h3>{{ feature[1] }}</h3><p>{{ feature[2] }}</p></article></div></section>
      <section class="client-help" aria-label="安装步骤"><div><span>1</span><b>下载安装包</b><p>推荐选择安装版，按安装向导创建桌面快捷方式。</p></div><div><span>2</span><b>完成安装</b><p>核对发行版本与发布者信息，按安装提示完成安装。</p></div><div><span>3</span><b>登录使用</b><p>使用现有业务账号登录，进入你的业务工作台。</p></div></section>
    </main>
    <footer><div><img src="/logo-icon.png" alt=""/><b>大富豪</b></div><p>大富豪客户端与网页版使用同一套业务账户。</p><small>© {{ new Date().getFullYear() }} 大富豪</small></footer>
    <AnnouncementHost />
  </div>
</template>
<style scoped>
.client-download{min-height:100vh;background:#fff;color:#202938;font:14px Inter,-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif}.client-header{height:72px;border-bottom:1px solid #e4e7ed;padding:0 max(15px,6vw);display:flex;align-items:center;justify-content:space-between}.client-header>a:first-child{display:flex;gap:10px;align-items:center}.client-header img{width:34px;height:34px;border-radius:9px}.client-header b{font-weight:600}.client-hero{text-align:center;padding:82px 20px 62px;background:radial-gradient(circle at 50% 5%,#e8f1ff,transparent 48%),linear-gradient(#f7faff,#fff)}.client-ready{display:inline-block;border:1px solid #cbdcf3;background:#eff6ff;color:#2869c4;border-radius:20px;padding:7px 14px;font-size:13px;font-weight:700}.client-hero h1{font-size:50px;line-height:1.23;letter-spacing:-1.5px;margin:20px 0 0}.client-hero em{font-style:normal;color:#3478d9}.client-hero p{font-size:17px;color:#748196;margin:18px 0}.client-actions{display:flex;gap:12px;justify-content:center;margin:27px 0 12px}.client-actions a,.client-actions button{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 25px;border-radius:10px;font-weight:700;font-size:13px}.client-primary{background:linear-gradient(120deg,#286bd0,#338bef);color:#fff;box-shadow:0 8px 20px #286bd022;border:1px solid transparent}.client-secondary{background:#fff;border:1px solid #d1d9e2;color:#345674}.client-actions button:disabled{opacity:.55}.client-hero>small{font-size:12px;color:#8c96a5}.client-error{display:block;color:#b53643;margin:18px auto 0;font-size:13px}.client-error button{background:#fff;color:#2868c7;border:1px solid #cbdcf3;border-radius:5px;padding:5px 12px}.client-platforms{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;max-width:1120px;margin:auto;padding:32px 20px 55px}.client-platforms article{display:grid;grid-template-columns:42px minmax(0,1fr);gap:10px 14px;align-items:center;border:1px solid #e1e4e9;border-radius:16px;padding:18px;box-shadow:0 8px 24px #193d6209}.client-platforms article.ready{border-color:#c9d9ea;background:linear-gradient(130deg,#fff,#f1f7ff);box-shadow:0 10px 25px #357acc12}.client-platforms i{font-style:normal;display:grid;place-items:center;width:42px;height:42px;border-radius:11px;background:#eaf2ff;color:#2c81d6;font-size:17px}.client-platforms b{font-size:15px}.client-platforms div span{display:block;color:#487cbf;font-size:11px;margin-top:5px}.client-platforms a,.client-platforms button{grid-column:1/-1;text-align:center;padding:9px 4px;border-radius:7px;font-size:12px;background:#2d79d8;color:#fff;font-weight:600}.client-platforms button:disabled{background:#f1f4f7;color:#9ba4af;opacity:1}.client-features{padding:70px 8vw;background:#f5f8fc;text-align:center}.client-features>h2{font-size:34px;margin:0 0 15px;line-height:1.2}.client-features>p{color:#8490a0;margin:0;font-size:13px}.client-feature-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px;max-width:1150px;margin:35px auto}.client-feature-grid article{text-align:left;background:#fff;border:1px solid #e2e6ed;border-radius:16px;padding:26px;box-shadow:0 10px 26px #253b5a0c}.client-feature-grid i{display:grid;place-items:center;width:38px;height:38px;border-radius:10px;background:#eff5ff;color:#346fae;font-style:normal;font-size:16px}.client-feature-grid h3{font-size:16px;margin:18px 0 8px}.client-feature-grid p{color:#8490a0;font-size:13px;line-height:1.8;margin:0}.client-help{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:24px;max-width:980px;margin:auto;padding:70px 20px}.client-help>div{position:relative;padding-left:52px}.client-help span{position:absolute;left:0;top:0;display:grid;place-items:center;width:36px;height:36px;border-radius:50%;background:#317edc;color:#fff;font-weight:700}.client-help b{font-size:16px;line-height:28px}.client-help p{font-size:13px;color:#8590a0;line-height:1.8;margin:7px 0 0}.client-download>footer{border-top:1px solid #e2e5ea;text-align:center;color:#718096;padding:38px}.client-download>footer>div{display:flex;justify-content:center;align-items:center;gap:8px;color:#202938;font-size:12px}.client-download>footer img{height:32px;width:32px;border-radius:8px}.client-download>footer p{margin:16px 0;font-size:13px}.client-download>footer small{font-size:12px}.client-download a:hover{filter:brightness(.95)}.client-download a.busy{opacity:.65;pointer-events:none}.client-download a:focus-visible,.client-download button:focus-visible{outline:3px solid #80b4e8;outline-offset:3px}
@media(max-width:900px){.client-hero h1{font-size:39px}.client-platforms,.client-feature-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.client-header{padding:0 15px}}
@media(max-width:520px){.client-hero{padding:55px 16px 38px}.client-hero h1{font-size:30px;letter-spacing:-1px}.client-hero p{font-size:14px;line-height:1.8}.client-actions{flex-direction:column;align-items:stretch;gap:12px}.client-actions a,.client-actions button{width:100%;padding:0 18px}.client-platforms{grid-template-columns:1fr;padding:24px 15px 40px;gap:12px}.client-platforms article{padding:14px;grid-template-columns:32px minmax(0,1fr);gap:10px}.client-platforms i{width:32px;height:36px}.client-platforms b{font-size:14px}.client-platforms div span{line-height:1.5}.client-features{padding:45px 15px}.client-features>h2{font-size:25px}.client-feature-grid{grid-template-columns:1fr;gap:12px;margin-bottom:0}.client-feature-grid article{padding:18px}.client-feature-grid h3{font-size:14px}.client-help{grid-template-columns:1fr;padding:40px 24px;gap:26px}.client-download>footer{padding:30px 18px}}
</style>

