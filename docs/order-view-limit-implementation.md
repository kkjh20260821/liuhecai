# 订单查看上限与试用权益交付

2026-11-26。编码前依据和未知项见 [契约](./order-view-limit-contract.md)。源共享 helper 的 SHA-256 为 `1cf443484b4394c69ba8ebc14cfbd4e00cef549a54ba70a0a7013104b9966394`。本轮没有源站业务写入，没有新的源站非空上限样例。

## 最终行为

账号有效套餐绑定的 `rankingLimit` 决定每个彩种当前期的最新可见订单集合；先取共享集合，再按业务员、关键词和状态筛选。`total` 和 `summary` 包含全部过滤结果，`visibleTotal/items/hasMore` 只反映可查看结果。所有业务员共用上限，不能通过切业务员、关键词、页码、订单详情或直接导出旧 ID 绕过。

工作台的 `access.viewLimit` 与列表采用同一策略，不再使用独立的导出计额配置。未绑定历史账号的查看上限为 `null`，保留旧的可读范围；本轮不自动迁移历史账号。订阅 `rankingLimit` 也读取同一配置快照；独立 `exportLimit/exportPeriods` 和本期导出计数继续保留。过期或待生效绑定的有效查看额度为0，订阅仍可显示其原配置上限。

Vue 按现有2秒/5秒节奏检查工作台访问上限。即使普通刷新因为勾选、录入或关闭自动刷新而暂停，额度变化仍会取消导出、关闭订单弹窗、清除选择并重新读取；旧账号/旧范围的迟到响应不应用，原文录入草稿保持。网络失败保留最近一次已确认数据。

普通试用注册原来没有绑定，已接入与后台邀请相同的不可变目录快照和 `INVITE_REGISTRATION` 绑定。新注册的试用天数、权限和查看上限来自当前 TRIAL 目录；旧 `DEMO_TRIAL_DAYS` 不再控制新注册（参考目录当前为3天，产品代码没有写死这个值）。原有历史到期时间、绑定和业务数据不改写。免费绑定不增加钱包扣款、购买流水或支付成功记录，领取草稿重试复用同一账号与绑定。

“删除当前范围”仍保留既有明确确认的全部当前期删除语义，弹窗包含尚未加载记录的提示；本轮只使它校验与列表相同的 revision，不将其悄悄改为仅删除可见行。旧成功导出回执也继续可重放，避免网络丢回执后重复计额。

## 代码与存储

| 模块 | 文件 |
|---|---|
| 权益与共享窗口 | `backend/app/support/OrderViewPolicy.php`、`OrderQuery.php` |
| 工作台、列表、详情、删除快照 | `WorkbenchReadSnapshot.php`、`OrderReviewService.php`、`OrderMutationService.php`、`controller/ApiController.php` |
| 图片/表格导出及订阅 | `OrderExportService.php` |
| 普通试用注册与SQL事务镜像 | `InvitationService.php`、既有 `MembershipPurchaseRepository.php` |
| 访问上限变化与页面刷新 | `frontend/src/components/OrderList.vue` |

无新迁移，复用 `016–018` 的 `membership_plan_snapshots`、`membership_bindings` 和账号映射表。部署必须已应用当前全部 `001–022` 迁移；缺会员表时 SQL 注册会失败并回滚，不允许创建无绑定的假成功账号。JSON 模式写在同一状态锁中；MySQL 模式账号、草稿、快照、绑定与关系表同一事务提交。

## 验证与重放

```powershell
Set-Location D:\liuhecai\backend
php scripts/order-view-limit-smoke.php
php scripts/subscription-read-smoke.php
php scripts/account-organization-smoke.php
php scripts/workbench-read-smoke.php
php scripts/order-export-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:order-view-limit
npm run test:order-table
npm run test:quick
npm run test:exports
npm run test:orders
npm run test:account-center
npm run test:accounts
npm run test:rewards
Set-Location D:\liuhecai
python tools/verification/run-normalized-business-mysql.py --suite order-view-limit
```

浏览器套件必须顺序运行，独占5174/8789并自行创建隔离状态。MySQL运行器先确认33307空闲，创建新数据目录/验证库，核验PID与server UUID后才执行，结束只关闭其创建的服务；不连接或关闭已存在的MySQL。

本轮结果：查看权益服务 **28/28**；订阅读取 **24/24**、账号组织 **55/55**、工作台 **11/11**、导出 **34/34**，订单动作 **42/42**、订单表服务 **65/65**、原文/过程 **74/74** 回归通过。前端单元 **121/121**、构建 **174模块**。浏览器上限 **2/2**、订单表 **10/10**、快捷 **13/13**、导出 **4/4**、订单动作 **4/4**、账户中心 **8/8**、账号 **3/3**、奖励 **14/14**，共 **58/58**。

隔离 MySQL 8.0.43 **13/13**：SQL插入故障会整体回滚账号/草稿和关系表；新连接可读绑定与上限；跨连接重试不增加账号、绑定或财务行。22项迁移重跑全部 SKIP，77张表、无残留触发器，实例已关闭。首次重试断言将PHP数组键顺序当成JSON对象语义，后按键排序保留严格值/类型比较；诊断确认返回值无差异、所有SQL表无差异，见 `verification/order-view-limit-sql-retry-diff.json`。

日志位于 `docs/verification/order-view-limit-*`。桌面及390px截图已目视核对：[桌面](./verification/local-order-view-limit-desktop.png)、[手机](./verification/local-order-view-limit-mobile.png)。这些是合成套餐绑定驱动的真实本地 Webman/浏览器流程，不是源站非空上限或支付成功证明。

## 发布与限制

配套发布上述 PHP 文件、完整 Vue 构建并重启 Webman；无需seed。日常预览5180→8896已成套升级，后端PID19972（操作前重新核对），原进程环境保留。备份为 `backend/runtime/preview-before-order-view-limit-20261126.json`。认证GET确认列表/工作台/订阅上限一致，当前旧demo账号均为null，独立导出额度仍为1888；新试用目录天数为3。原28单/12业务员/2反馈及12个业务键内容保留，未在日常预览注册测试账号。部署证据为 `verification/order-view-limit-preview-http.json`。

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-sales-directory-preview.mjs http://127.0.0.1:5180 --view-limit
```

隔离HTTP基础业务回归 **77/77** 通过，自动创建并关闭独立8789，日志 `verification/business-directory-http-2026-11-26.txt`。代码回退须前后端成套回退；保留当前业务状态，尤其不能删除升级后新注册账号的合法绑定。

源后端的精确排序键、会员周期起止及香港显示起点仍待非空样例。本地沿用有效账本插入顺序和配置的当前期；这不证明源站后端算法完全一致。全站支付/结算、OCR/微信客户端和其余总目标缺口仍见 [覆盖矩阵](./feature-coverage-matrix.md)。
