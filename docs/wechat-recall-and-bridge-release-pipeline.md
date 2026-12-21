# 撤回自动撤单与 Nuitka 发行流水线

本轮两项交付：

1. **撤单 API 级自动撤销**：微信 `msg_type=10000` 撤回事件在入站同一事务内定位原消息收件记录，自动撤销该消息产生的订单，无需人工点单。
2. **Nuitka 编译纳入发行流水线**：`tools/build-bridge.py` 增加版本标记、发布与严格校验，新增 GitHub Actions 工作流与本地等价脚本。

## 1. 撤单 API 级自动撤销

### 1.1 为什么是"入站事务内"撤销

原实现把 `msg_type=10000` 撤回行当作展示行收进收件箱，再由人工在订单页撤单。这有两个问题：

- 撤单延迟取决于人工是否注意到；
- 撤回事件与原单之间只靠 `content` 里的一段文本关联，服务端无法校验。

现在撤回行携带 `recallTarget`（被撤回消息的 server id），服务端在 `WechatInboxService::ingest()` 的同一个 `store->update()` 事务里完成：写入撤回收件 → 定位原收件 → 撤销原单 → 写回执。要么全成，要么全不成。

### 1.2 状态机

撤回收件行（`msg_type=10000`）的状态：

| 状态 | 含义 | 进入条件 |
|---|---|---|
| `PENDING` | 等待人工确认 | 手工导入，或自动开关未开 |
| `RECALLED` | 已撤销 | 自动撤销成功，或人工确认成功 |
| `RECALL_PENDING` | 需要人工决策 | 原单已结算、身份不一致、权限不足等 |
| `RECALL_UNMATCHED` | 找不到原单 | `recallTarget` 缺失或原收件不在本账号 |

原收件行被撤销后标记 `RECALLED`，并写入 `recalledAt` 与 `recallReceiptId`（撤回行的收件 ID）。

### 1.3 自动撤销的门槛

自动撤销只在以下条件同时满足时发生，与自动录单共用同一套授权：

- 来源不是手工导入（`source !== ''` 且 `source !== 'manual'`）；
- 绑定 `autoSubmit === true` 且 `mode === 'enabled'`；
- `watchGeneration` 与当前绑定 generation 一致；
- 撤回消息时间不早于 `autoSince`。

任一条件不满足，撤回行留在 `PENDING`，由操作员点「撤销原单」调用 `POST /api/wechat/inbox/{id}/recall`。

### 1.4 幂等

- 撤回行的收件 ID（`ParserRuleConfig::digest([owner, wx_account, group_id, msg_id])`）就是撤销操作的 `requestId`，重复投递命中同一条 `orderActionReceipts`。
- 重复调用 `/recall` 走 `WechatRecallService::apply()` 的已撤销分支，不再改订单版本。
- 订单以 `deletedReason: "RECALLED"` 和 `recallReceiptId` 落库，审计可追溯。

### 1.5 不会被自动撤销的情况

- 订单已 `SETTLED`（`OrderLedger::mutable()` 拒绝）→ 撤回行 `RECALL_PENDING`，订单状态不变；
- 撤回行的业务员与原单业务员不一致 → `RECALL_PENDING`，错误码 `WECHAT_RECALL_IDENTITY_MISMATCH`；
- 账号无 `AUTO_PROCESS` 权益 → `RECALL_PENDING`；
- 原单已删除 → 跳过（`revokeOrders` 对非活动订单直接 continue）。

### 1.6 改动清单

| 文件 | 改动 |
|---|---|
| `backend/app/support/OrderMutationService.php` | 抽出 `applyInSnapshot()`（可在外层事务内复用幂等操作）与 `revokeOrders()`（撤销/删除共用规则）；新增 `recallSelected()`；回执写入前用 JSON 规范化，保证首次调用与重放比较相等 |
| `backend/app/support/WechatRecallService.php` | 新增。`isRecall()`、`target()`、`apply()`，负责定位与撤销决策 |
| `backend/app/support/WechatInboxService.php` | 撤回行入站分支、`autoRecall()`、`recall()` 人工入口、`publicRow()` 不把撤回行当文本审核行、`eligibility()` 对撤回行只做绑定归属 |
| `backend/app/controller/ApiController.php` | 新增 `POST /api/wechat/inbox/{id}/recall` |
| `backend/database/migrations/031_order_action_recall.sql` | `order_actions` / `order_action_receipts` 的 operation CHECK 白名单加入 `recall-selected` |
| `frontend/src/views/WechatInboxView.vue` | 撤回状态标签、撤回目标展示、「撤销原单」按钮 |
| `desktop/lib/decrypt-source.cjs` | `mapRecallMessage()` 透出 `recallTarget` |
| `desktop/lib/wechat-manager.cjs` | `normalize()` 保留 `recallTarget` |
| `backend/scripts/wechat-recall-smoke.php` | 新增 21 条断言 |
| `desktop/tests/recall-target.test.cjs` | 新增 3 条断言 |

### 1.7 验证

```powershell
cd backend
php scripts/wechat-recall-smoke.php      # 21 assertions
php scripts/wechat-inbox-smoke.php       # 46 assertions（回归）
php scripts/order-actions-smoke.php      # 42 assertions（回归）
cd ../desktop
node --test tests/recall-target.test.cjs tests/decrypt-recall.test.cjs
```

## 2. Nuitka 编译纳入发行流水线

### 2.1 现状

`tools/build-bridge.py` 只把 EXE 写到 `desktop/dist/bridge/`。桌面端实际读取的是 `desktop/resources/wechat-decrypt/bridge_server.exe` 并校验同目录 `bridge-manifest.json`，所以发布前还要手工拷贝一次，且没有任何环节校验拷贝后的 hash 与 manifest 一致。

### 2.2 改动

- `build-bridge.py` 新增：
  - `--version`：写入 manifest 的版本戳，也可用 `BRIDGE_VERSION` 环境变量；
  - `--publish`：构建后复制 EXE 与 manifest 到 `desktop/resources/wechat-decrypt/`；
  - `--check --publish`：除校验构建目录外，还校验已发布副本与构建 manifest 完全一致（EXE hash + manifest 内容）；
  - 版本号格式校验（`^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$`）；
  - manifest 输出以换行结尾。
- 新增 `.github/workflows/release-bridge.yml`：tag `v*` 或手动触发，安装固定版本 Nuitka 4.4.3 与依赖，构建、校验、上传 artifact。
- 新增 `tools/release/build-bridge-ci.ps1`：与工作流执行同一条命令，本地可复现。

### 2.3 为什么 `--publish` 是 opt-in

开发时在 `desktop/dist/bridge` 构建不应悄悄替换已提交到仓库的 `desktop/resources/wechat-decrypt/` 资源副本，否则每次本地构建都会产生二进制 diff。CI 显式传 `--publish`，本地默认不传。

### 2.4 验证

```powershell
python tools/build-bridge.py --check --publish
powershell -NoProfile -File tools/release/build-bridge-ci.ps1 -Check
```
