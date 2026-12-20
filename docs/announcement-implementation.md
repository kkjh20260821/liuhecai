# 公告中心与管理交付

2026-11-24。原先固定维护文案已替换为真实持久化公告：用户公告中心、未读提醒、图文详情与确认阅读；管理员草稿、接收范围、预览发布、撤回、永久删除与回执。原站用户页面已只读观察，管理写入依据发布资源，见[编码前契约](./announcement-contract.md)。未向源站发布或删除公告。

## 交付范围

| 模块 | 已实现行为 |
|---|---|
| 用户公告中心 | 固定入口、未读点、20条分页、类型/时间/状态；纯文本换行，图片加载、重试与放大；手机自适应 |
| 提醒和确认 | 登录首次检查，60秒轮询，隐藏暂停/重新可见刷新；ONCE首次确认后停提醒，LOGIN在新登录会话重新提醒；关闭仅关弹窗，shown/read分别记录 |
| 管理编辑 | 标题100、正文20000 UTF-16字符；类型、提醒、生效/结束、ALL/SELECTED/FILTER；草稿保存、预览、范围确认后发布，发布后内容不可直接编辑 |
| 图片 | 6张、单张5 MiB、合计15 MiB；PNG/JPEG；后端校验实际文件类型/字节/尺寸，最多4000万像素为本地内存保护；鉴权、no-store、nosniff，撤回后不可再读取 |
| 接收范围 | ALL动态接收；SELECTED/FILTER发布时固定名单及显示身份快照；按账号搜索、会员状态与祖先关系查询；财务样本会员不冒充可登录账号 |
| 生命周期 | 定时生效，结束时停止确认但保留历史；撤回隐藏用户详情/图片；删除清除正文、图片、接收名单及阅读记录，并清除旧内容回执 |
| 回执/一致性 | 首次/最后展示与首次阅读分开；未确认筛选；写请求重试不重复，revision冲突拒绝，审计与数据同事务 |

新的安装没有自动生成维护通知。必须由本地管理员创建，避免把原站历史维护消息当作本地正在发生的事件。当前正常预览也未自动写入公告样本。

## 文件和接口

- `backend/app/support/AnnouncementService.php`、`AnnouncementException.php`：内容、可见性、接收名单、图片、展示/阅读与写回执。
- `backend/app/controller/ApiController.php`：三组已鉴权接口：`/api/announcements`、`/api/admin/announcement-inbox`、`/api/admin/announcements`。
- `frontend/src/components/AnnouncementHost.vue`、`AnnouncementImage.vue`、`AnnouncementAdmin.vue`：用户入口、图片、管理员工作台。
- `frontend/src/views/AppShell.vue`、`AdminView.vue`：业务/管理员公告收件入口；只读财务授权码访客没有收件入口或管理权限。
- `backend/database/migrations/009_announcements.sql`：announcements、announcement_recipients、announcement_reads、announcement_images、announcement_request_receipts五张目标表；`010_announcement_snapshots.sql`补充定向接收人身份快照与最小审计两张目标表。

列表/详情GET使用no-store。管理POST/PUT/DELETE须带`Idempotency-Key`；publish/withdraw须带JSON `revision`，DELETE从查询参数读取revision。普通业务Cookie不能访问管理接口；管理写入口要求SUPER_ADMIN；管理员收件箱与管理列表分开。

运行时图片Base64与正文同存JSON/MySQL app_state，省去文件与事务不一致问题，但不适合大量大图片长期使用。接收和阅读分别存`announcements`、`announcementReads`，写回执及审计存`announcementRequests`、`announcementAudit`。LOGIN按服务端会话保存确认，源站使用客户端sessionStorage；这是本地选择。删除保留不含正文的删除回执及操作标识以支持网络重试；源站文案声称全部相关审计删除，两者不完全等同。

009/010在公告模块交付时已于MySQL 8.0.43迁移，首次APPLIED、重跑SKIP；当时累计46张规范化目标表，加`app_state`/`schema_migrations`共48张。后续011账号邀请迁移再增加2张目标表，当前为48张目标表、50张总表。API仍未使用规范化repository，不能直接视为关系型实现已完成。临时33307实例已正常关闭，系统MySQL80未改。

## 运行与验证

```powershell
Set-Location D:\liuhecai\backend
php scripts/migrate.php # MySQL模式按部署文档配置连接
php scripts/announcement-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:announcements
npm test
npm run build
```

53项服务断言、20项MySQL断言已通过：权限、草稿隐藏、时间边界、展示/阅读区分、会话提醒、固定/动态名单、图片内容和大小、事务回滚与删除后重试。浏览器套件自动建立5174/8789和独立状态，包含后台发布→用户显示→确认→回执、图片撤回/删除、请求丢失重试/重登、21条分页/移动以及HTTP鉴权。**5/5浏览器通过**；最终结果见[浏览器日志](./verification/announcement-browser-tests.txt)。

服务日志：[announcement-service-tests.txt](./verification/announcement-service-tests.txt)；MySQL：[announcement-mysql-tests.txt](./verification/announcement-mysql-tests.txt)；迁移：[announcement-migration.txt](./verification/announcement-migration.txt)。浏览器样本中永久删除仅针对套件自己创建的可丢弃数据。

部署：更新代码、执行迁移、构建前端、重启webman。备份完整状态；图片也在状态内。回退旧代码前停止公告写入并保留这四个状态桶；旧版本固定文案不支持真实发布/撤回状态。不得恢复旧快照来撤销已经执行的永久删除。

剩余差异：原站管理账号/最终写响应仍缺；正式会员状态、支付和返佣未接通，不能把试用组织目录当作正式财务权益。轮询非SSE，无大量大图片/大名单压力验证；正式文件存储、规范化repository及Linux运行待后续。功能通过不等于全站界面和业务已等价。

更新预览5175/8790已重启并只读核对：用户/管理公告均0条，业务会话管理入口401；原有28单/12业务员/2反馈保留。停写备份为 `backend/runtime/preview-before-announcements-20261124.json`。53服务、20MySQL、5公告浏览器，以及后台3/3、反馈4/4、导出4/4回归通过；16单元、生产构建及67个PHP文件语法通过。
