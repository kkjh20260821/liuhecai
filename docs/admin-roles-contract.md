# 角色与专属域名：编码前契约

本地实现、部署配置和验证见 [模块交付](./admin-roles-implementation.md)；以下源证据边界保持。公共主题补查记录在静态 JSON 的 `sharedThemeRules`，来源 `index-DcC56Mes.css`，用于标题卡片、统计卡阴影和字号。

2026-11-25。证据来自已保存的源发布组件、API包装器和作用域CSS，以及localhost合成数据重放；源后台没有有效身份，未执行创建、改密、域名保存或验证。本文先列出完整模块范围，后续实现不能将本地结果当作源服务端证据。

## 页面结构与操作

后台内嵌“角色管理”仅SUPER_ADMIN可见，不是独立URL。蓝色标题区、四张统计卡（超级管理员/管理员/启用/域名）、三级关系图（超管→管理员→一级代理）、搜索和管理员列表。列表字段为姓名/账号、权限数、最近登录、域名状态、启停，以及域名/权限两个操作。没有删除管理员按钮。

新增弹窗：账号3–32字符且仅字母数字下划线点横线；姓名必填最长64；密码8–72字符（本地bcrypt需额外限制72字节）；默认六项权限。编辑账号不可改，可修改姓名、启停及权限；提供全部/分组选择。共8项后台权限和7项业务权限，精确枚举见静态JSON。超管不可从该页编辑。

重置密码采用输入框和二次确认；源文案要求至少8位并立即退出全部设备。域名弹窗包含当前状态、hostname、HTTPS失败跳转地址、平台目标地址、DNS说明、检测和解绑。状态为PENDING/ACTIVE/ERROR；源文案称完整检测DNS、HTTPS、首页和API，通过后仅所属管理员及下级能使用该入口。客户端不含实际域名验证算法、反向代理配置或组织范围实现。

手机统计卡/层级/列表重排，编辑器单列、内部滚动。已目视1440px列表和390px编辑器；手机页面scrollWidth=390，无横向溢出。

## 请求契约

| 方法与路径 | 输入/消费字段 |
|---|---|
| GET `/api/admin/roles` | 全数组；userId、username、displayName、status、permissions、lastLoginAt、domainBinding |
| GET `/api/admin/roles/domain-configuration` | targetAddresses、bindableIpAddresses |
| POST `/api/admin/roles/admins` | username、displayName、password、permissions |
| PUT `/api/admin/roles/admins/{id}` | displayName、status（ENABLED/DISABLED）、permissions |
| PUT `/api/admin/roles/admins/{id}/password` | newPassword |
| PUT `/api/admin/roles/admins/{id}/domain` | hostname、failureRedirectUrl |
| POST `/api/admin/roles/admins/{id}/domain/verify` | 无请求体；消费返回的域名状态和错误 |
| DELETE `/api/admin/roles/admins/{id}/domain` | 无请求体 |

域名DTO消费hostname、failureRedirectUrl、status、lastError；DNS配置返回实际部署参数，不填合成公网地址。源公共认证代码还引用 `/api/domain-routing/login-failure-redirect`，但现有资源没有该接口的调用/返回字段证据，不能臆造其源响应。

## 本地实施必须贯通

1. 创建独立管理员凭据并关联业务身份，15项权限同时约束菜单和服务端；不得只增加可编辑的角色列表。
2. 明确所属组织范围，普通管理员不能看到其他管理员/业务根账户的数据。现有AdminMemberService要求明确managedAccountIds；应从关联业务根及其下级实时推导，不能采用任意客户端ownerId。
3. 姓名、启停、权限和密码在管理员/业务身份间保持一致；权限变更和改密立即撤销旧会话；根超管不可降权，审计不保存明文密码。
4. 创建/修改带本地请求键与revision；丢响应可核对同一回执，不能重复创建；MySQL身份镜像与根状态同事务。
5. 域名保存只进入待验证；真实DNS结果必须匹配部署配置，HTTPS校验证书、首页及本应用API。未配置基础设施时明确报告检测失败，不能返回模拟ACTIVE。
6. 通过的域名落实Host到组织的约束、失败跳转、停用/解绑后的即时失效；不信任任意转发Host头。
7. 前端处理草稿、冲突、丢响应、迟到请求和身份切换；用隔离本地数据验收创建→登录→有权限/无权限请求→修改→旧会话失效→重新登录。

源端尚缺非空GET、各角色运行/失败样例、域名真实DNS/证书/代理配置与组织范围语义。它们不从完整目标中移除，本地实现选择须单独注明。其他后台功能未实现的部分，授予菜单权限也不意味着该业务已完成。

## 证据与复现

- [静态切片、15项权限、请求与CSS哈希](./evidence/admin-roles-static.json)
- [合成重放](./evidence/admin-roles-offline-replay.json)：16条GET、搜索和全选通过、无写请求/外站请求/pageerror；三个无关反馈/公告接口未映射。
- [桌面](./evidence/admin-roles-offline-desktop.png)、[新增](./evidence/admin-roles-offline-create.png)、[手机](./evidence/admin-roles-offline-mobile.png)、[手机编辑](./evidence/admin-roles-offline-mobile-editor.png)、[域名](./evidence/admin-roles-offline-domain.png)。

```powershell
Set-Location D:\liuhecai
node tools/research/admin_roles_contract.mjs
node tools/research/admin_source_replay.mjs --roles
```

以上仅解析已保存文件及localhost重放，不联系或修改源站。
