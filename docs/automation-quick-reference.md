<!-- 全自动功能集成 — 快速参考卡 -->

# 🤖 全自动功能集成 — 快速参考

## 核心组件映射表

| 用户操作 | 触发组件 | 文件位置 | 核心方法 |
|---------|---------|--------|--------|
| 点击「全自动模式」按钮 | WechatInboxView | `frontend/src/views/WechatInboxView.vue:16` | `openAutoMode()` |
| ⬇️ 弹出方案选择框 | WxBotModeDialog | `frontend/src/components/WxBotModeDialog.vue` | `select(scheme)` |
| 选择方案3「本机监听」 | WechatInboxView | `frontend/src/views/WechatInboxView.vue:18` | `onModeSelected('local-monitor')` |
| ⬇️ 自动弹出账号选择 | WxBotAutoPanel | `frontend/src/components/WxBotAutoPanel.vue` | 生命周期自动触发 |
| 枚举本机微信账号 | IPC 链路 | `desktop/preload.cjs` ➜ `desktop/main.cjs` ➜ `desktop/lib/decrypt-source.cjs` | `listAccounts()` |
| 用户选中账号 | WxAccountSelectDialog | `frontend/src/components/WxAccountSelectDialog.vue` | `@select` 事件 |
| ⬇️ 加载采集面板 | WxBotAutoPanel | `frontend/src/components/WxBotAutoPanel.vue` | 条件显示，加载分组列表 |
| ⬇️ 显示实时浮窗 | AutoSubmitFloatingWindow | `frontend/src/components/AutoSubmitFloatingWindow.vue` | 条件显示 |

---

## IPC 接口定义

### `window.dafuhaoClient.wechat.listAccounts()`

**调用位置**：`frontend/src/components/WxAccountSelectDialog.vue`

```javascript
// 前端调用示例
const accounts = await window.dafuhaoClient.wechat.listAccounts()
// 返回: [
//   {wxid: "wxid_xxx", lastActiveTime: "2026-12-29 15:30:45", ...},
//   {wxid: "wxid_yyy", lastActiveTime: "2026-12-29 14:20:30", ...},
// ]
```

**处理链路**：
1. `preload.cjs:28` → `invokeWechat('listAccounts')`
2. `main.cjs:271` → `ipcMain.handle('desktop:wechat:listAccounts')`
3. `decrypt-source.cjs:342` → `async listAccounts()`

---

## 状态变量速查

| 变量 | 类型 | 位置 | 用途 |
|------|------|------|------|
| `showModeDialog` | Boolean | WechatInboxView | 控制方案选择框显示 |
| `autoMode` | Boolean | WechatInboxView | 控制全自动面板显示 |
| `selectedAccount` | String | WxBotAutoPanel | 记录用户选中的 wxid |
| `showFloatingWindow` | Boolean | AutoSubmitFloatingWindow | 控制悬浮窗显示（通过权限/采集状态) |
| `floatingWindowPos` | Object | localStorage | 悬浮窗位置持久化 |

---

## 编译与部署

### 前端编译
```bash
cd frontend
npm run build
# 输出: dist/
# 关键chunk: WechatInboxView.*.js, AppShell.*.js
```

### 桌面端编译与启动
```bash
cd desktop
npm run build:renderer    # 渲染进程
npm start                 # 启动完整应用
```

### 验收测试
```bash
cd desktop
node tests/e2e-verification.cjs
# 输出: ✅ 7/7 检查通过
```

---

## 常见问题排查

### Q1: 账号列表为空
- ✓ 检查 `wechatChannel === 'decrypt'` 是否为真
- ✓ 检查 bridge 是否正确启动（临时或已运行）
- ✓ 查看 `/accounts` 端点是否返回有效数据

### Q2: 浮窗位置重置
- ✓ 检查 localStorage 是否可用
- ✓ 确认 `autoSubmitFloatingWindow:pos` 键是否被存储
- ✓ 检查浏览器是否清空了 localStorage

### Q3: 悬浮窗不显示
- ✓ 检查权限：`userPermissions.includes('WECHAT_AUTOMATION')`
- ✓ 检查采集状态：`phase` 是否为 `syncing/paused/retrying`
- ✓ 检查应用过期：`v-if="!expired"`

### Q4: IPC 调用超时
- ✓ 检查 `isMain(event)` 权限验证
- ✓ 检查 Electron 是否正确加载 preload
- ✓ 检查 bridge 临时启动耗时，考虑增加超时时间

---

## 关键代码片段

### 切换全自动模式
```javascript
// WechatInboxView.vue
function onModeSelected(id) {
  showModeDialog.value = false
  if (id === 'local-monitor') {
    autoMode.value = true  // 加载全自动面板
  }
}
```

### 枚举账号的 IPC 调用
```javascript
// WxBotAutoPanel.vue 或 WxAccountSelectDialog.vue
async function fetchAccounts() {
  try {
    const list = await window.dafuhaoClient.wechat.listAccounts()
    accounts.value = list || []
  } catch (e) {
    error.value = e.message
  }
}
```

### 保存浮窗位置
```javascript
// AutoSubmitFloatingWindow.vue
function savePosition() {
  localStorage.setItem('autoSubmitFloatingWindow:pos', JSON.stringify({
    x: position.value.x,
    y: position.value.y
  }))
}
```

### DecryptSource 的双模式账号枚举
```javascript
// decrypt-source.cjs
async listAccounts() {
  if (this.child) {
    // 模式1：bridge 已运行，直接查询
    return await this.request('/accounts').then(r => r?.accounts || [])
  } else {
    // 模式2：bridge 未运行，临时启动
    const child = spawn(cmd, args, ...)
    try {
      await this.handshake(child)
      return await this.request('/accounts').then(r => r?.accounts || [])
    } finally {
      child.kill()
    }
  }
}
```

---

## 实时数据流

```
采集运行中 ──┬─→ 投递成功 ──┐
            │             ├─→ AutoSubmitFloatingWindow 显示计数
            ├─→ 待提交      │
            │             ├─→ 实时更新（websocket / polling）
            └─→ 待核对      │
                           └─→ 用户可看到进度

浮窗显示条件：
  ✓ 有 WECHAT_AUTOMATION 权限
  ✓ 采集状态为 syncing/paused/retrying
  ✓ 应用未过期 (!expired)
```

---

## 下一步工作

- [ ] 在实际 Electron 环境中启动应用并测试
- [ ] 验证多微信号场景下的账号枚举准确性
- [ ] 测试方案1/2 的置灰状态显示
- [ ] 验证浮窗拖拽、最小化、位置持久化
- [ ] 核实后端 API 是否提供 `auto_submit` 字段
- [ ] 性能监测：账号枚举耗时、浮窗更新频率
- [ ] 完成方案1（WxBot 扫码）和方案2（移动设备注入）的实现

---

**文档版本**：v1.0  
**最后更新**：2026-12-29  
**维护者**：IrisCode
