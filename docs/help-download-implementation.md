# 教程与下载页面交付

源发布客户端下载页还会读取 `GET /api/client-downloads/windows`，回执包含 `hostname/version/setup/portable` 及文件名、大小、版本和可选 SHA-512。Webman 已注册同路径：只有运维实际放置并在 `CLIENT_RELEASE_DIR/manifest.json` 声明安装包时才返回该结构；当前工作区没有真实发行文件，接口明确返回 `503 CLIENT_RELEASE_UNAVAILABLE`，不伪造源站版本、大小或 SHA-512。现有本地 `/api/client-downloads` 清单和下载路径保持兼容。

更新：2026-11-24。对应全站清单 F08、F09。本次以源站当前页面、保存的桌面截图和实际 DOM 为依据补齐页面，不把客户端介绍当作客户端程序已经交付。

## 观察和页面修复

源站当前 `/tutorials` 与 `/download` 已重新打开，只读取内容，没有下载或运行原站安装包。新增证据为 `docs/evidence/66-tutorial-current.txt/.jpg`、`67-download-current.txt/.jpg` 和下载页尺寸记录；旧桌面参照保留在 `docs/evidence/screenshots/17-tutorials.jpg`、`09-download.jpg`。2026-11-27 再次对照源站与本地 `/download` 的 Windows/Android 可用态，记录见 `docs/evidence/download-live-comparison-2026-11-27.json`。新增文件的独立索引见 `docs/evidence/help-download-index.json`，原 65 组调查索引不改写。

- 教程页恢复账户中心标题、深色引导栏、四张步骤卡片和底部提示。四个入口分别指向 `/sales`、`/sales`、`/bet-details`、`/rewards`，与源站当前入口一致。窄屏改为纵向排列，显式移动模式保留 `mobile=1`。
- 教程、奖励页取消不属于这些源站页面的彩种/期次栏。
- 下载页从 `AppShell` 中移出，使用独立品牌导航和返回业务系统入口；补齐双下载按钮、Windows/macOS/Android/iOS 卡片、功能介绍、三步安装说明和页脚；保留公告入口。
- Windows 下载点击前先读取 `/api/client-downloads/windows`，只有版本/文件元数据可读时才跳转包路径；失败显示可重试错误，避免沿用失效链接。Android/macOS/iOS 仍按源站可用/敬请期待状态展示。
- 原站关于自动结算、桌面桥接和自动更新的行为尚未完成本地实现。教程采用当前可用行为说明；下载页版本状态来自本地发行文件，不直接声明未提供的客户端可用。上述文案和共享业务头栏仍属于与源站的剩余差异，尚非逐像素等价验收。

代码：`frontend/src/views/TutorialsView.vue`、`DownloadView.vue`、`components/HelpIcon.vue`、`router.js`、`views/AppShell.vue`；后端 `app/support/ClientReleaseService.php` 与 `ApiController.php`。

## 下载接口与发行配置

新增登录后接口：

| 方法与路径 | 行为 |
|---|---|
| `GET /api/client-downloads` | 三种发行物的可用状态；可用时提供版本、文件名、字节数和本地下载 URL |
| `GET /api/client-downloads/windows/setup` | 下载配置的 Windows EXE/MSI 安装包 |
| `GET /api/client-downloads/windows/portable` | 下载配置的 Windows EXE/ZIP 便携包 |
| `GET /api/client-downloads/android/apk` | 下载配置的 Android APK |

匿名访问返回 401；未配置、禁用、文件缺失、空文件、未知版本路径返回 404。仅支持 GET。文件通过 webman 流式发送，并带 attachment、private/no-store 和 nosniff；不把包读入 JSON，也不在 URL 中放登录令牌。当前账号隔离复用本地会话机制，不复制原站 accountSlot 协议。

默认私有目录为 `backend/storage/client-releases/`；可使用 `CLIENT_RELEASE_DIR` 指定绝对目录。该目录的 `manifest.json` 是管理员部署配置，不提供网站上传或远程下载代理。包名只允许安全 basename，扩展名须与平台匹配；解析后的真实路径必须仍位于该目录，阻止目录穿越和链接到目录外的文件。API 不返回本机绝对路径。

配置示例（仅文件名示例，不含实际客户端）：

```json
{
  "windows/setup": {"file":"DaFuHao-Setup-1.0.0.exe","version":"1.0.0","sha512":"<base64-or-128-hex-sha512>","enabled":true},
  "windows/portable": {"file":"DaFuHao-Portable-1.0.0.zip","version":"1.0.0","enabled":true},
  "android/apk": {"file":"DaFuHao-Android-1.0.0.apk","version":"1.0.0","enabled":true}
}
```

`sha512` 应使用对应发行文件的真实摘要，可在 Windows 上通过 `(Get-FileHash .\DaFuHao-Setup-1.0.0.exe -Algorithm SHA512).Hash` 获取十六进制值；服务端会先与文件内容比对，再规范化为源站元数据使用的 Base64。摘要错误时该版本会被视为不可用，不会返回错误校验值。

先将对应的实际发行包放入私有目录，再发布 manifest。替换发行版本时使用新文件名并原子替换 manifest，保留仍在下载中的旧文件。回退时把 manifest 指回上一版；禁用某版本设 `enabled:false`。该目录与配置需一同备份，不应配置为 Nginx 静态目录。修改环境目录变量需完整重启 webman；manifest 更新在下次请求生效。

发行文件属于部署资源，当前没有新增 SQL 表，也没有编造原站发行数据库。管理员可自行维护文件摘要/签名发布流程，本接口未验证安装包签名、更新协议或客户端内部行为。

## 验证和运行

```powershell
Set-Location D:\liuhecai\backend
php scripts/client-release-smoke.php
Set-Location ..\frontend
npm run test:help
npm run build
```

- 服务检查 **14/14**：默认未配置、有效 ZIP 大小、内部路径不泄漏、流式响应、非法 ID/文件名/扩展名、禁用、缺失文件、非法版本及空文件。
- 浏览器 **2/2**：登录后清单和下载、匿名 401、缺失 404、写方法 405、HTTP 与浏览器文件逐字节比对、私有目录不可静态访问、四步导航与移动参数、503 重试恢复、1265px/390px 布局、无页面 JS 错误。
- 生产构建成功；修改的 PHP 文件语法检查通过。浏览器脚本在独立 5174/8789 服务中使用一个 **22 字节空 ZIP 测试样本**，不运行它，也不把它放入日常预览目录。
- 共享导航改动后的账务浏览器回归 **1/1**、前端单元测试 **16/16** 通过。

日志：`docs/verification/client-release-tests-2026-11-27.txt`（20项，含文件内容 SHA-512 校验）、`client-release-tests.txt`、`help-browser-tests.txt`。帮助页端到端测试还读取 `/api/client-downloads/windows` 并核对 Base64 摘要。截图：`local-tutorials-desktop.png`、`local-tutorials-mobile.png`、`local-download-desktop.png`、`local-download-mobile.png` 为隔离测试；`local-download-current.jpg`、`local-tutorials-current.jpg` 为当前 5178 预览。

当前预览：[教程](http://127.0.0.1:5178/tutorials)、[下载](http://127.0.0.1:5178/download)，后端 8894 已完整重启并沿用原预览状态。更新前副本为 `backend/runtime/preview-before-help-20261124.json`。日常预览没有实际发行包，所以显示暂未提供；系统全功能复刻目标仍未完成。
