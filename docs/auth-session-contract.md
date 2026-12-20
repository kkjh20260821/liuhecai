# 登录、设备与改密契约

更新：2026-11-24。页面依据为源站证据 13（设备）、19（改密）、48（退出）、49/50（入口/账号登录）；静态片段及发布资源 SHA-256 见 `docs/evidence/auth-contracts-static.json`。复用先前 REA Evidence `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef`，没有重新执行源站模块，也没有在源站移除会话或修改密码。

## 已确认的发布前端行为

| 接口 | 字段与用途 |
|---|---|
| `POST /api/auth/access` | `{accessCode}`，入口验证成功后从返回数据读取 `username` 填写账号 |
| `POST /api/auth/access/reset` | 返回入口步骤并清除原入口验证 |
| `POST /api/auth/login` | `{username,password,remember}` |
| `GET /api/auth/me` | 校验当前会话；成功 `data` 直接返回账号 DTO（源站形状），Vue API 客户端对旧 `{account}` 包装做兼容归一化 |
| `POST /api/auth/logout[?forget=true]` | 退出确认可勾选“同时忘记此账号，下次需要输入密码” |
| `PUT /api/auth/password` | `{currentPassword,newPassword}`；前端确认新密码，成功提示所有设备已退出并转到登录页 |
| `GET /api/account/devices` | 返回设备 DTO 数组（不额外包 `items`），仅显示有效会话：`sessionId,userAgent,ipAddress,loginAt,lastActiveAt,expiresAt,current` |
| `DELETE /api/account/devices/{sessionId}` | 非当前设备显示移除按钮，二次确认后移除并刷新列表 |

`auth-BVc-Uzok.js` 存在 `POST /api/auth/remembered/login {username}` 包装器，但当前 `LoginView-CVGUJbDD.js` 的 `L=!1` 且 `function $(){return L}`，普通登录发送 `remember:false`。因此当前发布页面没有启用无密码快速重登，不能以包装器存在证明运行启用。重建前端保持关闭，并清理旧版浏览器记忆字段。

## 重建后端实现选择

这些是本地实现，不冒充源站服务端内部规则：

- `AuthService` 在状态存储的锁/事务内核验并消费入口凭据、建立/撤销会话和修改密码。兼容旧重建版本的 `code/login` 字段，前端改用观察到的 `accessCode/username`。
- 首次成功登录将环境初始账号写入 `identity`，密码使用 bcrypt 哈希。之后改 `.env` 的初始密码不会覆盖已保存的密码。
- 会话令牌随机生成，存储键为 SHA-256。设备公开 ID 与令牌独立；列表不暴露可用认证令牌。旧版本原始令牌键在认证维护时迁移，原浏览器 Cookie 继续有效。
- `SESSION_TTL_SECONDS` 控制新业务会话时长（默认 12 小时，最短 15 分钟）；活跃时间最多每分钟写一次；过期会话过滤/清理。真实 IP 使用 socket 对端地址，不直接信任客户端转发头。
- 移除设备后立即撤销其业务会话及关联的持久登录授权。不能移除当前会话；不存在或不属于当前登录账号的 ID 返回 404。
- 改密必须核验旧密码，新密码至少 6 字符且 UTF-8 不超过 72 字节，不能与旧密码相同。源站只观察到 JS 字符长度限制；字节限制避免 bcrypt 静默截断。改密成功撤销该登录账号所有业务会话和持久登录授权。
- 持久登录端点已有服务端 Cookie 验证，只有此前显式 `remember:true` 才会签发；普通 UI 不启用。`forget=true` 退出会撤销授权，正常退出只撤销当前会话。过期、改密或设备移除后的授权不能重新登录。
- 登录及旧密码失败限流默认每 IP/账号窗口 5 分钟、6 次；入口限流按 IP。触发返回 429 和 `Retry-After`。这些数值为本地配置，不是源站已验证阈值。
- Cookie 为 HttpOnly、SameSite=Lax；HTTPS 部署须设 `COOKIE_SECURE=true`。账户/设备响应禁止缓存。

业务身份、账号分区、组织关系和套餐到期由当前本地重建的 `AccountDirectory`、`AccountStore` 与 membership/access 守卫共同处理；设备级会话隔离仍不能单独当作全站权限完成。源站多角色权限和套餐服务端策略没有有效后台身份可供实测，因此本地隔离实现不代表源站内部规则。

## 验证

`backend/scripts/auth-smoke.php` 使用独立 HTTP 实例及 `verification-auth-*` JSON 文件，测试真实 Cookie、双设备撤销、过期和跨账号设备过滤、改密全设备退出、旧/新密码、持久登录撤销与限流。脚本不接受远程地址，不能对日常预览状态运行。结果见 `docs/verification/auth-smoke.txt`。

后端状态变化发生在独立测试文件；未改日常预览账号的密码，更未修改源站账号。
