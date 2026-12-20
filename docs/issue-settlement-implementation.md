# 本地整期结算、回执与撤销交付

2026-11-28整期删除已接通：所有账号范围统计、确认、持久后台任务、分批事务、未开始取消、失败续跑、丢响应查询及完成后期次封锁。服务34、MySQL13、网页3/3、原结算4/4与复核1/1、单元170/170、206模块构建通过。新增024两表，当前83表；日常37业务键及28单/12业务员/2反馈保持，未执行日常删除。[代码、范围与运行](./issue-deletion-implementation.md)。此前“未开放删除/81表”描述为对应历史版本；图片字节及私有审计保留，源真实删除语义仍未证明。

2026-11-28。按用户重点，在[编码前契约](issue-settlement-task-contract.md)之后接通Vue、webman、持久任务、订单和MySQL。这里执行的是明确选择的29玩法本地参考模型；源站成功结算、部分提交和资金清算语义仍未取得实证。

## 网页操作

1. 业务网页正常下注，订单保存原赔率、返水、占成及生肖快照。
2. 使用本地超级管理员进入“开奖管理”，关闭目标期次并保存完整六个正码和一个特码；未来开奖时间不能结算。
3. 在目标行点击“结算”，明确保存该彩种的“含本金”或“净利润”策略，再点击“确认整期结算”。提交请求不携带号码或金额，服务端读取保存值。
4. 页面轮询QUEUED/RUNNING，只有COMPLETED才显示最终完成与各账号汇总。提交响应丢失时先重新读取任务，不立即另建任务。
5. 已结算行变为“撤销结算”。撤销依据原结果和原订单恢复，增加订单修订，保留结算及反向汇总记录；不会按当前赔率重算。

参考策略的GROSS/NET、返水与占成定义见[下注与结算流程](betting-settlement-workflow.md)。账号汇总是本期业务应收应付，充值/订阅钱包不参与扣款。本地管理员凭据取部署配置，不使用源站业务账号冒充管理员。

## 事务与并发

`IssueSettlementService`在提交时冻结模型、策略、七球、开奖时间、订单集合和修订。RUNNING阶段再次核对，订单或结果更正、开奖延期会失败而不改原单。当前上限5000单/20000明细，采用整期原子提交；这一点与源端可能分批保留已完成部分的行为不同，明确保留为本地边界。

计算成功后，全部账号的逐注明细、订单财务字段、期次SETTLED、任务回执及账户汇总在同一锁/事务提交。缺少原配置或错误原单进入REVIEW_WAIT，整期尚未提交；可以查看原因并修正原单后重试同一任务。专用网页复核编辑、多玩法重解析、配置确认及单条/批量软删除已在[待复核交付](settlement-review-implementation.md)接通。

订单`winAmount/payoutAmount`保存派奖，`rebateAmount`保存实际返水，`settlementAmount`保存玩家净额（可负）。每注保存实际中奖A/B档和`settlementOdds`，三中二全中显示实际B档赔率；原录单配置保持。原有统计页能读取已结算结果。已结算单的修改和删除继续被状态门禁拒绝。

重复提交返回同任务。网页另带Idempotency-Key，服务器将键保存于操作回执；撤销后迟到的原结算请求仍返回原UNDONE任务，不开启下一轮派奖。显式重新结算才建立下一代任务。撤销逐单核对结算后hash，发现内容变化则拒绝覆盖。

## 代码模块

- `backend/app/support/IssueSettlementService.php`：策略、准备、执行、复核等待、完成、撤销、重试和回执。
- `backend/app/support/SettlementRepository.php`、`MySqlStore.php`：任务/结果/汇总与app_state同事务镜像；app_state仍是运行任务状态源，不宣称全部已改为独立Repository。
- `backend/app/support/NormalizedBusinessRepository.php`：关系订单保存正负结算金额，已结算明细状态同步为SETTLED。
- `backend/app/support/Bootstrap.php`：每0.5秒检查任务，空闲不写业务状态；可用SETTLEMENT_WORKER_ENABLED=false暂停本地调度。
- `frontend/src/components/AdminIssueSettlement.vue`及`AdminLotteryManual.vue`：策略选择、确认、轮询、复核原因、汇总与撤销；香港HONG_KONG/HONGKONG别名已验证。

```text
GET /api/admin/lottery/settlement-policy?lotteryCode=MACAU
PUT /api/admin/lottery/settlement-policy?lotteryCode=MACAU
GET /api/admin/lottery/operations?lotteryCode=MACAU
GET /api/admin/lottery/operations/{id}?lotteryCode=MACAU
POST /api/admin/lottery/issues/{issue}/settle-task?lotteryCode=MACAU
POST /api/admin/lottery/issues/{issue}/undo-task?lotteryCode=MACAU
```

GET与写入均校验超级管理员身份，普通管理员/财务不能执行全账号结算。POST body为空对象，拒绝客户端金额与七球。策略PUT只接受expectedRevision、modelVersion和oddsMode。

## 数据库

新增`023_issue_settlement.sql`四张表，最新新建库为23迁移、81表：

| 表 | 保存内容 |
|---|---|
| local_settlement_policies | 每彩种策略版本与完整策略 |
| local_settlement_operations | 操作状态、代数、进度、冻结任务、回执及复核信息 |
| local_settlement_order_results | 原订单、结算后hash、逐注结果与7类精确金额 |
| local_settlement_account_totals | 每操作/每账号的精确汇总及撤销反向值 |

复用orders/order_items保存业务可见结果。结果表不因撤销而删除。MySQL部署须先执行023迁移；缺表时写结算策略/任务会失败，不能仅更新JSON兼容状态。

## 验证

本模块服务28项、网页4/4、MySQL16项通过；前端单元160/160、Vite199模块及变更PHP语法检查通过。网页包含真实本地手工下注→关闭/开奖→策略→整期完成→业务订单回读→禁止删除→撤销回读；还包含响应丢失后的多账号任务恢复、非法提交及香港真实单据结算。390px截图已查看：[手机任务结果](verification/local-issue-settlement-mobile-20261128.png)。

MySQL新建隔离实例验证：第二个账号汇总SQL故障时，所有订单/结果/汇总/期次一并回滚；去故障后同任务重启续跑，仅提交一次。另注入撤销订单UPDATE故障，原已结算数据完整保留，移除故障后同任务恢复财务NULL并保留原结果；独立连接回读完成状态。23迁移重复全部SKIP、81表、触发器残留0，专用进程关闭。

回归：开奖维护网页7/7、单单试算网页4/4、订单操作网页4/4；参考计算器85、只读试算27、开奖维护36、自动同步43、订单操作42、订单投影65、包额98服务项通过。跨日后同步测试原来混用固定与真实时钟，现分别核对固定时刻开盘和实际时刻投影，不修改生产时间规则。

在`D:\liuhecai`执行：

```powershell
php backend/scripts/issue-settlement-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite issue-settlement
```

在`D:\liuhecai\frontend`顺序执行（浏览器独占5174/8789）：

```powershell
npm run test:issue-settlement
npm run test:lottery-manual
npm run test:settlement
npm run test:orders
npm test
npm run build
```

## 部署与回退

MySQL先备份并执行`php scripts/migrate.php`，再成套替换PHP与Vue dist，确认快捷/结算任务空闲后完整重启webman。JSON预览不执行数据库迁移、不seed。日常5180→8896已部署，备份为backend/runtime/preview-final-20261125.json.before-restart-20261128-002450及对应.security。仅发布代码，没有配置策略或执行现有订单结算；只读接口回查及原37业务键保存情况见[验证摘要](verification/issue-settlement-summary-20261128.json)。

日常实例验证命令：`python tools/verification/verify-issue-settlement-preview.py`。它复用已有管理员会话，只GET策略与操作列表，不创建登录、策略或任务；部署前`--capture-baseline`检查快捷与结算队列空闲并记业务摘要。

代码回退须先处理正在执行的任务；已经结算的业务应先通过已验证撤销流程处理，不能用旧状态整份覆盖。023表包含审计结果，不随代码回退删除。任务采用本地参考模型、原子整期提交、超级管理员权限；源站分批处理及财务语义、正式支付和清算及全站等价验收仍未完成。
