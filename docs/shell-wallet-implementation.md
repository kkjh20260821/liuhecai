# 共用导航、设置与下级钱包弹窗

更新：2026-11-24。对应原站业务头栏、账户设置和“给下级充值”弹窗。当前源站仅观察界面、展开菜单、填写快捷金额并取消，没有提交充值或修改源站业务数据。

## 页面与交互依据

源站设置菜单固定六项：充值（给直属下级钱包充值）、修改密码、订阅管理、登录设备、邀请奖励、教程中心。桌面为右上角菜单，390px 手机为底部浮层。退出在头栏，公告保留独立浮动入口。业务导航仍为数据中心、业务员、统计明细、开奖数据、下载和意见反馈。

充值弹窗含余额卡、直属下级选择、金额、备注、充值账户/本次充值/充值后余额摘要、用途说明及底部确认按钮。快捷金额 `+100 / +500 / +1000 / +2000` **替换金额，不累加**；全部余额填入当前余额。源站当前账号没有直属下级、余额为零，所以到账、扣款和真实套餐续费没有源站提交证据。

新增证据见 `docs/evidence/settings-wallet-index.json`：

- `68-settings-current.jpg/.txt`：设置菜单；TXT 已重新采完整树，截图为之前约625px视口。
- `69-downline-wallet-empty.jpg/.txt`：无直属下级。TXT 为390px完整树，保留此前填写的100元，文件名的 empty 指下级为空。
- `70-downline-wallet-amount.txt`：旧差分快照只记载“无变化”和 +100 焦点，不是完整字段快照；不得单独用其证明金额值。
- `71-settings-mobile.jpg`、`72-downline-wallet-mobile.jpg`：390×844。
- `73-settings-desktop.jpg`：1440×1000。

## 实现文件与接口

| 文件 | 实现 |
|---|---|
| `frontend/src/views/AppShell.vue` | 六项设置菜单、导航图标、真实Logo、菜单键盘/外部关闭、共享充值入口、成功提示与刷新 |
| `frontend/src/shell.css` | 桌面导航边框/当前态、右上菜单、手机底部菜单；菜单层级高于公告按钮 |
| `frontend/src/components/DownlineWalletDialog.vue` | 表单、整数分验证、完整直属列表、空态、演示关闭状态、焦点循环、固定footer、重试回执 |
| `frontend/src/views/RewardsView.vue` | 行内钱包转账使用同一弹窗，转账成功刷新列表/流水 |
| `frontend/tests/browser/shell.spec.js` | 独立浏览器测试，实际HTTP提交/回读以及丢响应重试 |
| `backend/scripts/browser-server.php shell` | 独立JSON样本、12个有效直属、过期/停用/隔级各一个、500元演示余额 |

复用已有接口，不新增数据库表或正式支付接口：

- `GET /api/invites/rebates`：完整当前下级组织；前端只允许 `parentId === self.id`、ACTIVE、未到期的账号。不会受邀请页每页10条限制。
- `GET /api/account/membership`：钱包余额与 `demoMode`。
- `POST /api/invites/{id}/wallet-transfer`：带 `Idempotency-Key`，payload 为 `{amount, remark}`。后端复核直属/状态/权益/余额，在同一事务产生父扣款、子入账、回执和规范化账务镜像。
- 转账后发出 `dfh:refresh`，邀请页重新读取服务端数据。

后端仍由 `BillingService`、`InvitationService` 提供；JSON模式和MySQL模式的表/事务约束见 [账务模块](./billing-demo-implementation.md)、[数据库设计](./database-design.md) 与 [MySQL HTTP 验证](./mysql-http-verification.md)。本轮没有重新运行MySQL迁移。

## 重试规则

提交前先把请求编号、目标及规范化金额/备注写入当前账号的 `sessionStorage`。只有拿到完整成功回执才清除；明确的首次业务拒绝（余额不足等）也可释放表单。网络断开、5xx或不完整成功响应不能被当作未提交。

结果未知时，锁定收款账号、金额和备注，并显示“重试确认”。用户暂时关闭、切换路由或刷新当前标签页后再打开，仍读取相同请求编号和payload；重试走后端原有幂等回执。本轮实测服务端已扣完500元且响应丢失，刷新后即使当前余额为0仍能重放原成功回执，最终仅一笔扣款。

保留记录仅覆盖当前标签页会话；关闭标签页、清空浏览器存储、换设备不能自动恢复。遇到仍无法核实的请求，应核对钱包流水，不能清掉记录后把同一操作当作新充值。本地尚无正式支付渠道或跨设备待处理交易中心。

## 运行和验收

当前预览：[http://127.0.0.1:5178](http://127.0.0.1:5178)，业务后端8894。前端改动由Vite刷新加载，本轮未更改或重启预览后端。入口 `local-demo-gate`，账号 `demo@example.test`，密码 `ChangeMe_12345`。预览 `BILLING_DEMO_MODE=false`，可查看弹窗但不能充值。

```powershell
Set-Location D:\liuhecai\frontend
npm run test:shell
npm run test:billing
npm run test:help
npm test
npm run build
```

浏览器命令必须顺序运行，各套自动建立专用5174/8789和新JSON状态。shell测试开启演示钱包仅作用于它自己的进程和样本，不修改常规预览配置。

验证结果：5条专项浏览器流程、1条账务完整流程、2条教程/下载回归、16项前端单元、生产构建及测试服务器PHP语法检查通过。专项覆盖：六项菜单/箭头键/Escape/焦点归还/外部关闭/mobile参数、12个有效直属全部可选、非直属后端404、金额精度与不足/取消无写、演示关闭、失效余额拒绝后表单恢复，以及提交后丢响应/关闭/刷新/相同key重试只扣一次。

截图已逐一检查，390px弹窗最初被长账号选项撑宽的问题已修复，并增加实际弹窗左右边界断言。日志：`docs/verification/shell-browser-tests.txt`、`shell-billing-regression.txt`、`shell-help-regression.txt`。截图：`local-settings-desktop.png`、`local-settings-mobile.png`、`local-downline-wallet-desktop.png`、`local-downline-wallet-mobile.png`。

## 剩余差异

本地显示“确认演示充值”及资金演示说明，默认不可提交；不会把测试资金描述为原站真实余额。手机头栏采用两行，避免原站极窄布局中账户按钮与业务信息挤压。全站逐像素一致性仍未验收。正式支付、完整结算、开奖源、OCR、部分后台和配套客户端继续在总交付清单中保留，不因本模块完成而算作全站完成。
