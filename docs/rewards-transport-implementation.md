# 奖励数组与本地分页接口交付

2026-11-27。最新Vue消费方式见[数组网页交付](./rewards-array-ui-implementation.md)，以下保留接口拆分阶段记录。本轮只修改网页端读取协议，不产生源站注册、付款或其他业务写入。

源站当前 `GET /api/invites/rewards` 的运行样本为 `data: []`。现行发布资源进一步证明：helper 无 `page` 参数，页面直接对结果 `map`，再在浏览器按每页10条切分。导入/导出链、SHA-256和UTF-16位置见[协议证据](./evidence/rewards-transport-contract-2026-11-27.json)。这能确认数组和分页消费方式，不能验证非空源流水值或支付规则。

## 代码与接口

| 路径 | 当前行为 |
|---|---|
| `GET /api/invites/rewards` | 当前账号完整的公开本地钱包事件数组，空态为 `[]`；不分页、不返回汇总包装 |
| `GET /api/invites/rewards-ledger?page=1` | 本地兼容扩展（Vue现已改读完整数组）；返回原 `items,total,page,pages,walletAmount,rewardCount,totalAmount,available`，每页10条 |
| `GET /api/invites/rewards/{id}` | 保留原账号范围详情和跨账号404 |
| `GET /api/invites/rewards/events` | 保留原会话校验、revision与SSE通知 |

`BillingService::rewardEntries()` 在JSON模式过滤 owner，在MySQL模式读取已存在的规范化事件。两种模式都按时间/ID稳定排序，只公开 `id,type,amount,balanceBefore,balanceAfter,referenceId,description,createdAt`。不暴露内部 `ownerId` 或任意附加字段。

该公开行仍是本地DTO。没有把 `type` 猜成源 `entryType`、补造 `sourceAccount` 或改变本地金额符号；非空源行及真实账务含义仍未等价。后续Vue已改用浏览器分页，见[数组网页交付](./rewards-array-ui-implementation.md)。接口外层相同不代表非空交易协议全部相同。

修改点：`backend/app/support/BillingService.php`、`NormalizedBillingRepository.php`、`backend/app/controller/ApiController.php`、`frontend/src/views/RewardsView.vue`。数据库沿用001–022，无新增DDL和数据迁移，不运行seed。

## 验证

| 检查 | 结果 | 记录 |
|---|---|---|
| JSON完整数组/超过20条/排序/隔离/字段过滤/只读 | 7项通过 | [JSON smoke](./verification/rewards-transport-json-2026-11-27.txt) |
| 奖励页与独立接口认证边界 | 16/16 | [奖励浏览器](./verification/rewards-transport-browser-2026-11-27.txt) |
| 续费锁价与丢回执重试 | 7/7 | [续费回归](./verification/rewards-transport-renewal-2026-11-27.txt) |
| 到期钱包、异常余额和恢复 | 8/8 | [到期回归](./verification/rewards-transport-access-2026-11-27.txt) |
| 演示续费/返利/转账及SSE | 1/1 | [计费浏览器](./verification/rewards-transport-billing-2026-11-27.txt) |
| MySQL实际账务、数组、10条分页、隔离与读取无写入 | 25项通过 | [MySQL日志](./verification/billing-mysql.txt)、[实例回执](./verification/billing-mysql-summary.json) |
| Vite生产构建 | 194 modules | [构建](./verification/rewards-transport-build-2026-11-27.txt) |
| 日常8896已加载两个接口、匿名401、业务保持 | 通过 | [预览回读](./verification/rewards-transport-preview-2026-11-27.json) |

MySQL验证使用新建的独立数据库及回环端口33307，22次迁移重跑全SKIP、77表、0残留触发器，实例已关闭。旧计费测试原先假定可以先写入非法身份再在付款时失败；当前规范化存储已在首次更新拒绝该身份，本轮将故障注入放入正确事务边界，并保留身份/钱包/SQL回滚断言。

## 运行与部署

在工作区根目录执行JSON及MySQL验证；各浏览器套件共用5174/8789，必须顺序运行：

```powershell
Set-Location D:\liuhecai
php backend/scripts/reward-array-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite billing
Set-Location frontend
npm run test:rewards
npm run test:membership-renewal
npm run test:membership-access
npm run test:billing
npm run build
```

同步完整前端dist与上述PHP代码，备份现有状态并完整重启Webman。本轮日常预览5180/8896已更新，重启备份为 `backend/runtime/preview-final-20261125.json.before-restart-20261127-200353` 及同名security副本。只读回读确认37个非认证状态键未变，保持28单/12业务员/2反馈。

```powershell
Set-Location D:\liuhecai
python tools/verification/verify-rewards-transport-preview.py
node tools/verification/verify-local-stack.mjs
```

预览探针只向本地发起入口/登录/GET/退出，凭据可以通过 `DEMO_ACCESS_CODE`、`DEMO_LOGIN`、`DEMO_PASSWORD` 覆盖；只输出形状与计数。接口拆分要求前后端成套发布；旧Vue仍把 `/rewards` 当分页对象，不能仅更新PHP。需要回退时回退配套前后端代码并保留当前业务状态；重启数据备份不能代替代码版本，也不能覆盖备份后合法新增的数据。
