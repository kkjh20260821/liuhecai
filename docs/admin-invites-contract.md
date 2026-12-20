# 后台邀请代理：编码前页面与接口清单

本地实现与验证现见[模块交付](./admin-invites-implementation.md)；下文保留编码前的来源边界和验收契约。

2026-11-25。依据保存的源发布 `AdminInviteView`（UTF-16 141856–157539）、API包装器、213条组件CSS及20条公共主题规则。已完成localhost合成重放：24条GET，搜索、删除弹窗取消、日期/管理员/IP筛选与禁止创建分支；无写请求、外站请求或pageerror。三个无关反馈/公告接口未映射。没有有效源后台身份，因此不将这些结果当作源后端行为。

## 页面与交互覆盖

后台内嵌“邀请代理”，无独立URL。蓝色标题卡片和刷新按钮；四张统计卡显示直属邀请数、试用中数量、剩余试用名额、可分配返利上限。桌面左栏创建表单，右栏直属列表和操作历史；手机改为纵向排列。源合成重放的手机直属列表有内容裁切，真实源手机状态尚未核验，本地须保证字段可读及无页面级溢出。

创建仅固定TRIAL套餐，不提供正式套餐选项或扣费按钮。账号格式 `cc` + 3–20位数字 + `@qq.com`，可手填或生成；姓名最长64；密码至少8字符且不超过72字节、确认一致；返利范围0–当前上限，上限0时隐藏输入并提交0。读取当前启用TRIAL的天数、查看条数和权限标签，默认参考目录为3天。每个管理员同时保留最多5个试用下级，转正或删除恢复名额；权限/创建能力不足时显示限制卡。

直属列表显示名称/账号、邀请时间、套餐、返利、会员状态、到期时间、可编辑备注；备注失焦保存，最长500。仅TRIAL显示删除，正式账号显示“正式账户”；删除须弹窗确认。页面没有启停按钮，旧本地账号启停接口继续供既有调用使用，会员管理保留启停操作。

历史表七列：时间/编号、操作管理员、类型、代理账户、详情、来源IP、结果。查询字段为日期、精确动作、管理员、目标、详情、IP；快捷时间7/30/90天、今年、全部。默认近30天，每页20/50/100。源客户端仅选择MEMBER_INVITED和TEMPORARY_MEMBER_DELETED。成功记录长期留存，账号删除后仍需显示当时名称和账号。

| 方法/路径 | 观察到的字段 |
|---|---|
| GET `/api/admin/invites?keyword=` | invitedCount/trialCount/inviteLimit/usedInviteCount/remainingInviteCount/canCreateTrialAccount/currentRewardRate/walletAmount/availablePermissions/ownAccount/invites |
| GET `/api/admin/invites/generated-account` | `{account}`，页面只取中间数字；源端是否预留未知 |
| POST `/api/admin/invites` | `{account,name,password,confirmPassword,rewardRate,planCode:'TRIAL'}` |
| DELETE `/api/admin/invites/{id}` | 源客户端无body |
| PUT `/api/admin/invites/{id}/remark` | `{remark}` |
| GET `/api/admin/invites/operations` | startDate/endDate/actionCode/operatorKeyword/targetKeyword/detailsKeyword/ipAddress/page/pageSize；返回items/total/page/pageSize |
| GET `/api/admin/plans` | 创建表单从共享目录读取启用TRIAL；本页不需要套餐写权限 |

## 本地必须贯通的行为

1. 独立管理员会话与ADMIN_INVITES权限；所有写操作在根锁/事务内重新认证。普通管理员使用其关联业务根，直属读写不得跨组织。超管旧凭据保持独立，首次创建时为其建立不可登录的内部组织根，不混入现有主业务账号；这是本地身份映射选择。
2. 生成账号只读候选，不宣称预留。创建事务检查账号唯一、当前目录、试用能力、配额和返利上限，绑定不可变TRIAL权益快照，实际可登录且业务数据独立。试用创建没有购买/钱包/返利流水。
3. 本地增加Idempotency-Key、revision、catalogVersion/planRevision，丢响应可原请求重试；并发名额争用只允许可用数量成功。目录冲突不消耗名额。
4. 删除软停用、撤销会话、恢复名额，保留业务及审计数据；正式账号、跨组织、仍有子级或资金余额的账号拒绝删除。本地附加保护不冒充已观察的源政策。
5. 备注冲突保留草稿；保存中阻止离页；列表、记录、身份切换使用有界请求和迟到响应保护；失败不可假装空列表或成功。操作历史使用服务端上海日历日与精确筛选、稳定排序/分页，仅从真实成功事务生成。
6. MySQL同事务镜像账号与会员快照；验证故障回滚、持久登录、创建→列表→会员管理/业务登录→备注→删除→旧会话失效→名额恢复完整链路。不得在日常预览写入测试代理。

源服务端真实返回、上限配置、跨层级审计可见性、删除资金处理及并发行为仍未验证。上述本地选择在交付时继续单独注明，不将模块实现当作全站完成。

证据：[静态切片与哈希](./evidence/admin-invites-static.json)、[合成重放](./evidence/admin-invites-offline-replay.json)、[桌面](./evidence/admin-invites-offline-desktop.png)、[手机](./evidence/admin-invites-offline-mobile.png)、[删除确认](./evidence/admin-invites-offline-delete.png)。复现：`node tools/research/admin_invites_contract.mjs`、`node tools/research/admin_source_replay.mjs --invites`。
