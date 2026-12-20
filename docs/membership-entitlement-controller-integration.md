# 权益服务控制器接入清单

本轮未修改 `ApiController.php`、`BillingService.php`、`AdminMemberService.php` 或前端。以下是根代理接入新 `MembershipEntitlements` 服务的精确点位；所有写检查必须在对应服务的根锁闭包内再次执行，控制器检查只用于尽早返回。

## 调用方式

### 已接入的业务服务

`AccountStore::snapshot()` 已放入 `_entitlements`。以业务快照调用：

```php
MembershipEntitlements::assertSnapshotFeature($state, 'AUTO_PROCESS');
```

以根状态调用：

```php
MembershipEntitlements::assertFeature($root, $ownerId, 'WECHAT_AUTOMATION');
```

精确读取：

```php
$entitlement = MembershipEntitlements::resolve($root, $ownerId, time());
```

原始 Cookie 的根锁内认证与权益解析：

```php
$resolved = AuthService::resolveSnapshot($root, $token, time());
// null = 会话无效；否则使用 $resolved['session'], ['account'], ['entitlements']。
```

### 仍需 `ApiController.php` 接入的点位

1. **`quickPreview()`**：控制器收到 POST 后可先对 `AccountStore` 快照调用 `assertSnapshotFeature(..., 'AUTO_PROCESS')`；真正的 preview 服务已再次检查。manager 目标还需 `ADMIN_REPLENISHMENT`。
2. **`bet()`（人工录单）**：不应加 AUTO_PROCESS；普通手动录单保持可用。若 `salespersonId=manager` 或目标记录 `accountType=ADMIN_REPLENISHMENT`，在根锁 mutator 内调用 `assertSnapshotFeature($state,'ADMIN_REPLENISHMENT')`。不要信任请求中的 `accountType`。
3. **`managerConfig()` 与 `salesperson()`**：manager 配置读/写及创建/修改 `accountType=ADMIN_REPLENISHMENT` 目标需 `ADMIN_REPLENISHMENT`；删除不因套餐新增绕过既有权限。应按持久化目标记录判断。
4. **`quickTasks()` POST**：服务 `enqueue()` 已检查；控制器可以同样早拒绝，但不能只放控制器。
5. **`orderAction()` insert-after**：服务 `OrderMutationService::insertAfter()` 已检查 AUTO_PROCESS 与 manager/admin-replenishment；控制器既有 AUTO_PROCESS 检查应保留。
6. **`orderReview()` trace/save**：服务已检查 AUTO_PROCESS；`items` 和销售共享只读读取不应误加 AUTO_PROCESS。独立统计核对入口后续应在专属路由处要求 `ORDER_REVIEW`。
7. **`pairingCreate()` / `pairingAction()`**：`PairingService` 根事务已检查 owner WECHAT_AUTOMATION、有效期与匿名 token 的当前 owner；控制器不应只检查 approve 请求者 actor。
8. **`summary()` 与 `DataCenterService`**：旧 `/data-center/summary` 仍需传递 `view=amount|frequency` 并在有 `salespersonId`/`allSalespeople=false` 时要求 `SALESPERSON_VIEW`；`view=frequency` 要求 `FREQUENCY_RANK`。金额视图对缺次数权益必须移除 `counts`/`itemCount`/`betCount`，不能只隐藏按钮。
9. **`/bets/tema/salesperson-report`**：后续统计页专属 ORDER_REVIEW 权限应在新 service/route guard；不要给 `/sales` 共享读接口 blanket gate。
10. **`/bets/tema/image-export`**：这是订单导出图片，不是 IMAGE_BET，不得以它声称图片投注已实现。

## 交易代理需要保持的绑定字段

根快照：`membershipPlanSnapshots[snapshotId]`；根绑定：`membershipBindings[bindingId]`；账号字段：`activeMembershipBindingId`、`membershipRevision`。快照 `contentHash` 必须是以下固定字段（不含 `snapshotId/contentHash/createdAt`）的 JSON SHA-256：

```text
planCode, planName, price, durationDays, active, sortOrder,
rankingLimit, permissions, catalogVersion, planRevision,
sourceMode, observedAt
```

绑定为不可变证据；购买完成时在同一根事务写绑定、账号指针和交易回执。身份 `expiresAt` 是当前授权到期的唯一权威；`expiryAtAtCommit` 只留作历史证据。管理员延期需推进 `membershipRevision`，但不能改写快照。

## 尚缺文件/功能

| 文件或模块 | 当前缺口 |
|---|---|
| `ApiController.php` | 上表控制器早拒绝、summary view 参数、manager/admin-replenishment 目标 guard、独立 ORDER_REVIEW route |
| `BillingService.php` / 购买服务 | 将现有本地演示购买改为同根不可变 binding；目前只改 planName/expiresAt，未写快照绑定 |
| `AdminMemberService.php` | 管理员免费延期推进 `membershipRevision`；不能改变 binding snapshot |
| `OrderQuery`/可见范围服务 | `rankingLimit` 账号级最新 N 条查看限制；本轮明确未实施，不能拿 exportLimit 代替 |
| 图片服务/OCR worker | `IMAGE_BET` 只有上传提示，无图片投注闭环 |
| 补货账本/提交服务 | `ADMIN_REPLENISHMENT` 仅保护现有 manager 配置/归属，真实批量补货仍 unavailable |
| 统计专属读服务 | `ORDER_REVIEW` 专属路由/权限域尚未新增；销售共享读取保持原契约 |

## 已验证

`php -l` 通过：`MembershipEntitlements.php`、`AuthService.php`、`AccountStore.php`、`QuickTaskService.php`、`OrderMutationService.php`、`OrderReviewService.php`、`PairingService.php`、`DataCenterService.php`、`membership-entitlements-smoke.php`。`php backend/scripts/membership-entitlements-smoke.php`：8/8 通过，覆盖绑定精确权限、rankingLimit snapshot、旧 Cookie 即时生效、AccountStore projection、缺特性拒绝、身份到期、legacy 隐式能力和坏绑定 fail-closed。
