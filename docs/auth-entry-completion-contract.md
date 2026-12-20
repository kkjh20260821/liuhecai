# 登录入口补齐契约（2026-11-26）

范围为两步登录、会话恢复、重新验证、错误及路由返回。复用 [认证静态证据](./evidence/auth-contracts-static.json) 的 REA 记录 `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef`；本轮重新检查 LoginView/auth 两个发布文件 SHA-256 与证据匹配。不把发布代码等同源服务端运行，源站不提交登录/订单/资金操作。

编码前核对：

- 源 `LoginView` 的 `X` 将 `ADMIN_DOMAIN_FORBIDDEN/AUTH_ACCESS_DENIED/AUTH_LOGIN_FAILED` 显示为标题“登录失败”、内容“账户密码错误”的公共提示，并清空密码；入口过期回到入口步；网络/服务器错误留在表单。
- 源入口和密码空值由表单内“请输入验证内容/请输入密码”提示；普通登录发送 `remember:false`，重新验证清空密码及显示密码状态。
- 入口成功读取 `username`；登录/恢复须读取有效身份再导航。目标使用本地业务守卫重新验证，移动参数和安全redirect规则保持。
- 源图49/50为1280×720，51/52移动入口与账号截图为存档视图。新增本地同尺寸截图与布局门禁，核对780×378入口卡及560×527账号卡、输入和按钮；不使用本地演示账号冒充源账号。

本地明确设计：读取/提交最多等待15秒；离页取消并丢弃迟到响应。成功HTTP但缺少有效username/account的响应不得推进步骤或写全局身份。超时后的实际服务端结果保持未知，页面可重新恢复会话；不把客户端取消等同撤销服务端登录。`ACCESS_DENIED/AUTH_INVALID/GATE_REQUIRED` 为本地现有服务错误代码，与源显示分支对应。域名失败跳转保留，并按原有HTTPS校验执行。

验收包括真实本地HTTP两步登录/退出/重新验证、失败清密提示、过期入口回退、503/异常响应不进入工作台、恢复会话、离页迟到响应、mobile=1参数与同尺寸布局。测试仅使用新建隔离状态和5174/8789服务。数据库、凭据、限流及源站后端规则不在本次变更中。

## 本地交付及验证（2026-11-26）

生产改动文件：`frontend/src/views/LoginView.vue`、`login.css`、新增`domain/authEntry.js`及失败域名重定向DTO校验。隔离webman HTTP/Playwright `npm run test:auth -- --reporter=line` **8/8**；桌面登录阶段以已存档1280×720源截图作几何断言，关键区域/控件误差≤1 CSS像素；移动图以本地390×844视口检查页面宽度与导航返回目标，不据宽度不同宣称逐像素相同。日志见[认证浏览器回归](./verification/auth-entry-browser-2026-11-26.txt)，本地桌面截图与坐标见[`入口`](./verification/local-login-gate-source-1280-2026-11-26.png)、[`账号`](./verification/local-login-account-source-1280-2026-11-26.png)、[坐标JSON](./verification/auth-entry-geometry-2026-11-26.json)。

最新 `npm test` **117/117**、生产构建成功（166模块），见[单测/构建日志](./verification/auth-entry-unit-build-2026-11-26.txt)。源端静态资源哈希与保存证据一致，但源站登录失败payload、server 5xx和额外身份权限边界尚未运行验证；Playwright使用本地演示凭据/隔离JSON状态，不能混淆为用户提供的源站账号证据。
