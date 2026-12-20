# 待复核修正、删除与重试结算交付

2026-11-28。已接通Vue网页、webman接口、JSON/MySQL持久化和真实结算闭环。[实现前契约](settlement-review-contract.md)区分了源客户端证据和本地新增语义。没有新增客户端程序，也没有在日常预览订单上执行结算。

## 网页操作

1. 业务端从`/sales`正常录单；开奖管理保存完整七球并提交整期结算。
2. 原单错误或缺少原配置时，整期进入“待复核”，本期尚未提交任何结算。窗口展示原文、暂记金额、业务员、账号及原因，20条分页。
3. 选“修改原文并复核”，补充或更正原文，点“重新解析并核对”。查看标准化投注、注数、金额和配置变化；附言候选需明确确认后再解析。确认采用当前业务员配置后保存。支持一张原单拆成多种玩法。
4. 无效单勾选后填写原因再确认删除，保留原单和审计；批量操作整体提交。保存响应丢失时，点“重试同一复核请求”，复用原请求，不重复拆单或删除。
5. 复核处理完成仍不会自动结算。点“重试同一任务”，直到COMPLETED，查看各账号汇总；需要回退结算时点“撤销结算”。撤销保留此前明确确认的修正/删除。

缺少原赔率等条款不会被静默套入默认值；只有管理员看到并明确确认当前配置的这一步，才产生新的订单快照。策略和29玩法参考公式见[下注与结算说明](betting-settlement-workflow.md)。源站财务公式、分批提交、正式资金清算及全部页面等价仍未证明。

## 代码与持久化

- `backend/app/support/SettlementReviewService.php`：权限、账号分区、历史期只读解析、重算证明、多玩法保存、软删除、审计和重放。
- `frontend/src/components/AdminSettlementReviews.vue`：分页、原文修正、配置核对、删除确认及不明结果恢复；嵌入`AdminIssueSettlement.vue`。
- `IssueSettlementService.php`：同任务重试保留复核审计和回执。
- `ApiController.php`：注册源形状复核路由及no-store响应。

复用001–023迁移、81表；`local_settlement_operations.payload`保存原单审计与回执，app_state仍是运行任务状态来源，订单/逐注为同事务规范投影。没有新增独立复核表，不宣称全部业务已改成独立SQL仓储。

## 运行与验证

首次安装和生产配置见[部署说明](deployment.md)。后端`composer install`、配置数据库后执行`php scripts/migrate.php`，启动`php start.php start`（Windows使用`php windows.php`）；前端`npm install`、`npm run build`，由Nginx部署dist并反代`/api`。超级管理员凭据使用本地部署配置。

在`D:\liuhecai`执行：

```powershell
php backend/scripts/settlement-review-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite settlement-review --runtime-root C:\Users\Administrator\.codex\tmp\liuhecai-validation
```

在`D:\liuhecai\frontend`顺序执行（浏览器使用5174/8789隔离服务）：

```powershell
npm run test:settlement-review
npm run test:issue-settlement
npm test
npm run build
```

实际结果：复核服务27项；MySQL12项，含修正后的审计投影失败与跨账号第二条删除失败完整回滚、独立连接回读、相同请求恢复及结算后撤销；浏览器1条完整工作流通过，覆盖修正/两玩法拆单/响应丢失/重复请求/配置确认/删除/重试原任务/后台历史单状态/撤销及390px布局。原结算网页4/4、结算服务28、试算27、计算器85、前端单元160/160通过；构建201模块，PHP改动7文件lint通过。证据见[机器摘要](verification/settlement-review-summary-20261128.json)。

## 日常预览与备份

预览为`http://127.0.0.1:5180`，webman8896。更新前检查全部账号快捷、OCR、规则回归及整期结算队列空闲，保持进程环境重启；不seed、不配置策略、不提交日常结算。

D盘空间不足导致首次隔离MySQL初始化失败；自动审批拒绝旧临时库清理，旧文件保留。后续改在C盘新建隔离MySQL库并成功验证/关闭。日常状态与安全旁路完整备份在：

```text
C:\Users\Administrator\.codex\tmp\liuhecai-preview-backups\preview-before-settlement-review-20261128.json
C:\Users\Administrator\.codex\tmp\liuhecai-preview-backups\preview-before-settlement-review-20261128.security
```

日常只读验收：`python tools/verification/verify-issue-settlement-preview.py --reviews`。原37个非认证业务键摘要与28单/12业务员/2反馈保持，策略仍未配置，任务列表为空。复核列表匿名401，有效管理员读取无待复核任务返回409，未为验证创建测试任务。

代码回退时保留023审计和回执，不用旧JSON覆盖已经结算的业务。已提交结算须走原结果撤销；复核修正和软删除是独立人工操作，不随结算撤销反向覆盖。
