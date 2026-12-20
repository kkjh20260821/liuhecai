# 大富豪 Windows x64 桌面版 0.2.2

桌面端使用 Electron 主进程收件，Vue 负责连接操作、群配置和结果展示。业务服务器提供 webman API、MySQL 及录单工作进程。桌面端不需要安装 PHP、MySQL、Python 或 Pillow。微信窗口识别和预览已移除。业务图片识别保持独立。

## 升级与使用

1. 升级前先处理旧版待发件，备份业务库、服务端和客户端数据。保留 `release/0.2.1` 和升级前的完整 `wechat-delivery` 目录。旧客户端无法直接写入 0.2.2 的队列表。
2. 按[接入说明](../docs/desktop-wechat-integration.md)核对服务端版本、签名密钥和授权来源。新客户端不包含微信账号、授权节点或消息提供方服务。
3. 在 `release/0.2.2` 选择 `Dafuhao-0.2.2-x64-setup.exe` 或 `Dafuhao-0.2.2-x64-portable.exe`。服务器地址只填 HTTPS 源地址，本机测试可用 HTTP 回环地址。`/health` 须返回项目的健康状态。
4. 登录业务账号后进入「收件审核」。确认微信账号，在「业务员」维护与群名完全相同的全名，然后开始采集。仅监听唯一匹配的有效业务员，主账号除外。首次监听跳过历史。核对新收件后，按需开启整群自动录单。未配置来源时仍可查历史及人工审核。
5. 关闭主窗口会隐藏至托盘。双击恢复，右键可查看采集状态、暂停、恢复或退出。退出业务账号、切换服务器、完整刷新窗口会停止当前连接。完整退出后请重新登录、开始采集，客户端会恢复对应队列。

## 从源码构建

在项目根目录运行。该版本使用 Node 22.19 验证，队列依赖 `node:sqlite`。构建依赖版本见两个 npm 锁文件。

```powershell
npm --prefix frontend ci
npm --prefix desktop ci
npm --prefix frontend test
npm --prefix desktop run test:release
npm --prefix desktop run dev
# 退出开发客户端后构建 Windows x64 的两种发行包
npm --prefix desktop run dist
```

## 复验发行包

本机需要 PHP、`backend/vendor`、前端 Playwright 和 7-Zip。`DFH_7ZIP` 可以指定 7z.exe 路径。测试使用独立临时目录和回环端口。实际服务响应、微信身份和群消息由测试数据模拟。测试不需要使用个人微信。

```powershell
Set-Location desktop
node tests/verify-package.cjs setup
node tests/verify-package.cjs portable
$env:DFH_DESKTOP_TEST_EXE = (Resolve-Path 'release/0.2.2/win-unpacked/Dafuhao.exe').Path
Remove-Item Env:DFH_DESKTOP_TEST_PROVIDER -ErrorAction SilentlyContinue
node tests/electron-smoke.cjs
foreach ($mode in 'sqlite','callback','gwpad','car') {
    $env:DFH_DESKTOP_TEST_PROVIDER = $mode
    node tests/electron-smoke.cjs
    if ($LASTEXITCODE) { throw "检查失败 $mode" }
}
Remove-Item Env:DFH_DESKTOP_TEST_PROVIDER,Env:DFH_DESKTOP_TEST_EXE -ErrorAction SilentlyContinue
```

`test-results` 保存报告和隔离测试数据。两种外层 EXE 通过解包与主程序及 ASAR 的哈希比对，自动化界面测试直接运行 `win-unpacked/Dafuhao.exe`。安装向导、卸载、免安装外层启动和实际 HTTPS 部署另行验收。该版本未配置 Windows 数字签名。

## 发布到下载页

审核后将两个 EXE 和同次生成的 `manifest.json` 放入服务器 `CLIENT_RELEASE_DIR` 指向的私有发行目录，沿用 `/api/client-downloads`。`SHA256SUMS.txt` 供本地校验。构建操作不会上传文件或切换线上版本。

## 微信采集通道（DFH_WECHAT_PROVIDER）

桌面端按环境变量选择消息源，全部走同一套 `WechatManager` 过滤/队列/签名提交链，消息行契约统一为
`wx_account/group_id/group_name/sender_id/sender_name/msg_id/msg_type/msg_time/content`。

| 通道 | 取值 | 依赖环境变量 | 说明 |
|---|---|---|---|
| SQLite 明文库 | `sqlite` | `DFH_WECHAT_DB`、`DFH_WECHAT_ACCOUNT` | 只读授权来源的约定消息表 |
| HTTP 回调 | `callback` | `DFH_WECHAT_PORT`、`DFH_WECHAT_CALLBACK_KEY`（≥32字符）、`DFH_WECHAT_ACCOUNT` | 外部投递器 POST `/wechat/events`，Bearer 密钥认证 |
| 车载协议 | `car` | `DFH_WXAUTO_SERVICE_DIR`、`DFH_WXAUTO_LICENSE_CACHE` | 需另行部署服务、Redis 和有效授权 |
| 节点协议 | `gwpad` | `DFH_GWPAD_ACCESS_TOKEN`、`DFH_GWPAD_ACCOUNT_ID`、`DFH_GWPAD_BUSINESS_ORIGIN` | 远程节点 WebSocket 同步 |

所有通道共用：

- `DFH_WECHAT_PROVIDER` 选通道；`DFH_WECHAT_INGEST_KEY` 为客户端与服务端的采集签名密钥（≥32 字符）。
- `DFH_WECHAT_BUSINESS_ORIGIN` / `DFH_WECHAT_BUSINESS_ACCOUNT`：sqlite/callback 通道要求与当前登录服务器和业务账号一致。
- 群发现与业务员匹配由服务端 `/api/wechat/groups*` 驱动，通道只需如实上报 `group_id/group_name/sender_id`。

- 撤回消息使用 `msg_type=10000` 和原消息的 `recallTarget` 字符串。字段兼容、队列隔离及升级回退详见[接入说明](../docs/desktop-wechat-integration.md)。
- 发行包只包含上表四种适配器。`npm run dist` 会校验安装版及免安装版内的 ASAR、主程序和前端资源，校验成功后生成下载清单。

### 微信协议授权分发（car 通道）

`chatbot_server.exe` 用内嵌 RSA 公钥校验 license，服务端无法自签。运营流程：在参考客户端取得有效 `wxauto-go-license.json` 后，由超级管理员上传到 `POST /api/admin/wxauto-licenses`（按 machineId 存储），采集端登录后 `POST /api/wechat/wxauto-license` 按本机 machineId 拉取并写入本地缓存（`WxAutoService.fetchLicenseFromServer`），缺失时启动报 `WX_LICENSE_REQUIRED` 并提示联系管理员。
