# 组织统一开盘时间与影响预览

2026-11-26。本模块按[编码前契约](./admin-opening-times-contract.md)接通三个组织开盘时间接口和 Vue 确认流程。源发布资源确认了接口形状、确认文案和页面范围；源后台非空组织写回与继承算法仍没有运行证据，因此本地策略和源站等价性分别记录。

## 接口与代码

- `backend/app/support/AdminOpeningTimeService.php`：管理员鉴权、组织范围解析、当前读取、签名预览、一次性确认、幂等回执、版本/成员/期次 fence。SUPER_ADMIN覆盖平台全部活动账号；带 `ADMIN_ISSUES` 的组织管理员仅覆盖本人及全部未删除后代；财务身份和查询参数越权均拒绝。
- `backend/app/support/OpeningTimePolicy.php`：账户个人覆盖、最近组织祖先、平台 `*` 默认及香港独立覆盖的解析；无个人澳门设置的新下级不会被伪造为个人设置。
- `backend/app/support/IssueSchedule.php` 与 `IssueReadService.php`：统一时间和现有个人设置共用开关盘投影。手动模式可重算尚未开奖本期并恢复关盘；自动模式记录已开盘的真实 `openAt` 冻结，个人后续修改不回退该期。
- `frontend/src/components/AdminOpeningTimes.vue`：时间表单、预览遮罩、作用人数/范围、生效期文案、取消/确认、失败重读和会话撤销；`openingTimes.js` 严格校验 DTO。

路径为 `GET /api/admin/lottery/opening-times/{MACAU|HONG_KONG}`、`GET /api/admin/lottery/opening-times/{market}/preview?openTime=HH:mm:ss` 和 `PUT /api/admin/lottery/opening-times/{market}`。确认 body 仅接受预览回传的 `openTime` 与 `previewToken`，不能由客户端自报 `affectedAccounts` 或 owner。token 绑定管理员登录、会话摘要、彩种、时间、范围/期次 fence、120秒有效期和服务器 `APP_KEY`/凭据派生密钥；相同 token+时间重试返回原回执，不重复批量写入。

## 本地策略

预览只读，不初始化账户设置、不改期次、不写审计。确认在一个根事务中写入目标账户 `issueSettings`、账户个人/组织来源标志、历史冻结时间、祖先规则、审计和回执；范围外账号与订单、结果、钱包保持不变。成员移动、个人设置变化、管理模式/期次变化或 token 过期都会使旧预览失效，不能部分更新。

每个账户解析顺序为：显式个人市场覆盖 → 最近组织祖先规则 → 平台 `*` 规则 → 市场默认。香港没有个人覆盖时继承该账户澳门时间；组织香港确认会建立独立香港市场覆盖，不修改澳门。确认澳门后用户仍可在业务页单独修改个人时间；新加入后代从适用祖先规则继承，但不会得到虚假的个人标志。

当前期处理遵循源页面文案：自动模式下已开盘期保留真实安排；手动模式下未开奖本期按新时间重新判断，未到时保持关闭；已有订单保留原期号。已开奖/已结算期不改结果，统一设置不执行结算、撤销、复核、删除或资金操作。当前实现把有效设置与手动/自动开奖、独立采集和普通业务 GET 共享同一时间投影。

修正记录（2026-11-26）：香港组织统一保存时会清除没有显式个人标志的 `macau` 展示默认值，避免把账户快照中的默认时间持久化为个人覆盖；新加入的下级仍继承原澳门组织时间，已有显式澳门个人设置则保留。

## 存储与部署

无新增 DDL，继续使用迁移001–022。JSON兼容状态新增/使用 `openingTimeRules`、`openingTimeRevision`、`openingTimeReceipts`、账户 `issueSettings.marketOverrides/openingManagedIssues/openingFreezes`；MySQL通过现有 `account_issue_settings` 和根 `app_state` 同事务投影，账户偏好覆盖保留到规范化读模型。部署前备份完整 app_state、规范化业务表和.security，不能只备份 `account_issue_settings`。

`APP_KEY` 必须在部署时替换为随机秘密（当前示例 `.env` 仍是占位值）；改变 APP_KEY 会使旧预览 token 失效。成套构建 Vue 并重启 webman，不seed。预览/确认属于实际写操作，日常预览保持不调用该流程。

## 验证

```powershell
Set-Location D:\liuhecai
php backend/scripts/opening-times-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite opening-times
Set-Location frontend
npm run test:opening-times
npm test
npm run build
```

当前证据：**37项**隔离服务、18项独立MySQL、5条浏览器通过；新增覆盖组织澳门规则下的新下级在统一香港后仍保留澳门继承。MySQL实际 account_issue_settings/app_state 故障回滚、独立连接/新 PHP 进程读回、两市场不同时间与组织成员变化均通过。浏览器覆盖组织管理员3账户范围、总管理员全平台范围、390px确认弹层、取消无写、个人后续覆盖、丢确认回执、预览失效与会话撤销。截图为 `docs/verification/local-opening-times-desktop.png` 与 `local-opening-times-mobile.png`。测试账号和组织均为隔离 fixture，不代表源后台真实身份政策。

本模块仍不能替代完整结算、29玩法资金核算、撤销/复核/删除、正式支付、微信客户端和全站逐像素验收；源后台的精确祖先优先级及已开盘边界继续标记为本地选择。
