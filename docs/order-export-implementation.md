# 订单图片、CSV及导出额度交付

2026-11-28后续：[本地持久结算回读](order-settlement-receipt-implementation.md)已接通原回执校验、零派奖中奖、实际A/B赔率和隐藏退水保持净额。无本地回执标记的历史单仍沿用下文兼容口径，源财务等价未证明。

更新：2026-11-24。业务员页简约图/详情图、统计明细分页图片、两处CSV及服务端登记已实现。本模块沿用 [导出契约](./export-contract.md) 中的发布资源证据，已重新核对3份主要源文件SHA-256。源站当前无非空订单，未生成源站文件，也未调用源站额度写接口；因此版式按已发布canvas逻辑重建，服务端额度策略属于本地设计。

## 页面与文件

| 入口 | 实现范围 |
|---|---|
| 业务员→导出表格 | 只导出已加载行，反转为由旧到新；业务员、期次、原文、金额、可选退水、中奖、结算和右侧汇总。保留CSV公式前缀中和；待结算值显示`—` |
| 业务员→导出简约图 | 聚合读取全部当前范围，再按已应用关键词取交集；单张长图，保留完整长原文、金额、中奖、返水、结算及玩法汇总 |
| 业务员→导出详情图 | 在简约布局增加“中奖情况”，按玩法/金额/赔率分组列出实际中奖子项；未开奖显示等待开奖 |
| 统计明细→导出表格 | 每次从第一页以200条读取，校验revision、总量、唯一ID及完整性，导出全部筛选结果；勾选复选框不改变导出范围 |
| 统计明细→导出图片 | 同上；每张最多250条，1500px宽、高为150+34×(行数+1)，先生成全部Blob再触发下载，长字段截短 |
| 订阅管理 | 回读澳门/香港各自当前期累计导出、额度及剩余数；刷新后与服务端记录一致 |

业务员图片列宽、16px正文、40px表头、44px最小行高、2倍缩放/最高30000px、灰白边框、红色中奖和蓝色业务员名称来自发布资源。原文按行宽换行而非截断，emoji不拆成半个代理字符。两地开奖页眉由本地期次目录提供；当前仍是演示目录，不能冒充正式开奖源。

业务员单图且页面有焦点时尝试复制到剪贴板；失败时下载PNG。状态提示区分“已复制”和“已生成并触发下载”，不把触发下载等同磁盘保存。取消/账号、业务员、彩种、期次、返水显示、日期或筛选改变时中止本次呈现，自动刷新在导出中暂停。测试另核验了实际落盘PNG/CSV。

## 接口、校验与计数

- `GET /api/bets/tema/image-export`：当前彩种、期号、业务员、状态和`variant=simple|detail`；在一次状态快照内读取全部订单和子项，返回rows/details/total/viewRevision/draws。业务员关键词在客户端过滤，保持源站请求范围。
- `POST /api/account/order-exports`：源站字段`exportType=TABLE|IMAGE,orderIds`；本地增加`requestId,variant,context,expectedViewRevision`。校验归属、未删除、当前期、版本，再原子写计数、事件和回执；任何一笔失败则全部回滚。
- `GET /api/account/membership`：新增`exportUsed,exportLimit,exportPeriods`，原有`exportRemaining`保留为澳门当前期兼容字段。

图片生成前服务端与前端分别核对子项唯一性、状态、订单金额与有效子项金额、已结算中奖金额一致性。返水允许订单/子项尾差，图片说明以订单合计为准。历史本地手工单未保存实际返水金额时，使用原单配置快照按整数分计算并注明；绝不使用后来修改的业务员配置。统计明细图片/CSV仍沿用列表summary，尚未计算的中奖、返水和结算为`—`，不编造结算结果。

**本地额度策略（未取得源站服务端实证）：** 每账号、彩种、期号对订单ID去重，TABLE/IMAGE共用计数。已计入订单重复导出、响应丢失重试不再次计额；修改不增加计数，删除不返还额度，新期另计。默认演示额度1888，可用`DEMO_EXPORT_LIMIT`配置，0表示禁止新订单计入。该1888仅取自已观察专业版页面，不代表所有正式套餐权益。混合彩种请求任一范围不足时整批拒绝。

保持源站“登记后生成”的顺序；如果canvas生成失败、浏览器取消或上下文变化，已登记记录保留。前端保留原请求键重试并明确提示，服务端回读已有回执，不能把取消当成额度回退。源站有`cancel-read`通知，本地聚合是同步快照读取，取消通过AbortController终止前端使用结果；未实现服务端协作取消，未声称中断可停止已开始的服务器计算。

## 代码与数据库

- `backend/app/support/OrderExportService.php`：聚合快照、子项/金额校验、额度、导出事件及幂等。
- `backend/app/controller/ApiController.php`：鉴权路由和订阅读数。
- `frontend/src/domain/orderImages.js`：报告校验、两种业务员PNG、统计明细分页PNG、下载。
- `frontend/src/domain/orderRead.js`：分页revision及两种CSV。
- `frontend/src/components/OrderList.vue`、`views/AccountView.vue`：按钮、进度/取消/重试和额度回读。
- `backend/database/migrations/008_order_exports.sql`：`order_exports`、`order_export_usage`、`order_export_receipts`三张规范化目标表，唯一键和复合外键约束。

当前累计**39张规范化目标表，加app_state/schema_migrations共41张**。实际API仍使用JSON锁/MySQL app_state事务；上述三张目标表已迁移验证，尚未接入规范化repository。计数和回执分别保存在`exportedOrders`、`orderExports`、`exportReceipts`，备份时须保留整个状态。

## 验证与回放

```powershell
Set-Location D:\liuhecai\backend
php scripts/order-export-smoke.php
Set-Location D:\liuhecai\frontend
npm test
npm run build
npm run test:exports
npm run test:orders
npm run test:quick
```

服务测试创建独立verification JSON。浏览器套件依次占用5174/8789，自动建立新样本，不修改预览；新增`exports`套件包含251条合成订单及一条合成已结算记录，仅用于文件布局/一致性测试，不证明结算引擎已实现。MySQL在独立本机`*_validation`库配置`DB_DRIVER=mysql`和DB连接后运行`php scripts/migrate.php`、`php scripts/verify-order-exports-mysql.php`，脚本恢复原app_state。

本轮已验证：

- **34项服务断言**：251条聚合、源数据只读、金额/中奖拒绝、返水尾差、账号隔离、陈旧快照、重复/跨格式/跨期计数、删除后回执、超额及混合彩种原子拒绝。日志[order-export-service-tests.txt](./verification/order-export-service-tests.txt)。
- **14项MySQL断言**：唯一/外键/期号/彩种约束、跨连接额度/回执、重叠范围去重、拒绝回滚。008首次APPLIED、再次SKIP，41表，验证后正常关闭独立33307实例。日志[order-export-mysql-tests.txt](./verification/order-export-mysql-tests.txt)、[迁移](./verification/order-export-migration.txt)。
- **4条浏览器流程**：跨200条读取/250条图片分页并实际保存、关键词长图/剪贴板失败下载、登记响应丢失/canvas失败重试、取消和登记前内容变化。日志[order-export-browser-tests.txt](./verification/order-export-browser-tests.txt)。
- 前端**16项单元**、生产构建、**60个PHP文件**语法检查通过；订单浏览器**4/4**、快捷浏览器**7/7**和业务HTTP **65项**回归通过。日志见[订单回归](./verification/order-export-orders-regression.txt)、[快捷回归](./verification/order-export-quick-regression.txt)、[HTTP回归](./verification/order-export-business-regression.txt)。

已目视检查的实际文件：[简约图](./verification/local-export-sales-simple.png)、[详情图](./verification/local-export-sales-detail.png)、[统计第二页](./verification/local-export-statistics-page-2.png)、[统计CSV](./verification/local-export-statistics.csv)、[390px额度页](./verification/local-export-quota-mobile.png)。251条导出图片分别为1500×8684和1500×218；业务员示例图宽度分别1760和2320。

## 部署与剩余差异

新部署仍按[部署说明](./deployment.md)使用5173/8787；已有MySQL先执行008迁移、前端重新build、重启对应webman。当前更新预览使用5175/8790。进入业务员，选择已有数据的业务员，点击简约图/详情图；统计明细可导出分页图，订阅管理刷新核对计数。

更新前停写并备份状态；回退保留导出事件/计数/回执，旧版本不具备额度校验，不应继续开放导出写入。未完成正式套餐权益、源站重复计费策略验证、争议识别金额覆盖、服务器协作取消、超长图可读性/内存极限压测以及与真实非空原站文件逐像素对齐。

预览升级补查发现早期演示单只有playName、无playCode及配置快照。现已兼容已知名称到代码的确定映射；缺历史返水/赔率时返回409及明确单据提示，不再500，也不使用当前配置补历史值。新增3项专项断言（服务累计34项）、42项订单操作回归通过；新预览保留28单/12业务员/2反馈，旧不完整单仍须依据原始记录补证后才能生成金额可靠的业务员图片。
