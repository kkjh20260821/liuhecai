# 规范化业务持久化契约

2026-11-28后续[本地整期结算与撤销](issue-settlement-implementation.md)已交付；原文中的“尚未接通/不推断结算”描述保留为此前模块或源端证据边界，当前本地参考模型可提交订单结算。源站资金公式和分批语义仍未证明。

## 目标与边界

MySQL 模式下，业务订单与业务员除兼容状态文档外，也写入 `salespersons`、`issues`、`draw_results`、`orders`、`order_items`；开奖目录成员/当前指针/开奖来源元数据写入运行目录关系表；每个账号的每日开盘偏好写入 `account_issue_settings`；本地TEMA补货试算操作日志与请求回执、按号码金额写入022关系表。现有 API 继续提供原 `app_state` 兼容结构；个人开奖偏好、目录与本地操作日志由 `MySqlStore` 从规范化表覆盖回同一形状。相关写入在同一 InnoDB 事务同时更新两侧；这不是全量 Repository 迁移。JSON 模式行为不变。

本模块只投影已录订单，不推断占成后输赢、返水结算、开奖结果或资金账本。未知玩法/身份引用、非法金额和不一致订单必须拒绝并回滚，不能用默认业务值掩盖数据损坏。

## 映射规则

- 账号通过 `runtime_account_links` 映射；业务员按账号隔离映射。`manager` 是该账号的独立业务员记录，不能与其他账号共享。
- 彩种/期号来自校验后的期次目录；有已保存开奖号码时写入 `draw_results`，结果来源取目录中的来源标记，生肖属性版本明确标为本地配置版本，未知发布时间保持 `NULL`。历史订单关联的期次若不在目录中，建立日期、开盘和开奖时间均为 `NULL`、状态为 `UNKNOWN` 的占位期次；不会按系统日期补造值。
- 玩法目录来自服务器 `PlayRules`，仅用于 `order_items.play_code` 外键完整性。
- 精确的每市场目录成员和顺序映射到 `runtime_issue_catalog_entries`；当前期、开奖时间、目录来源/来源地址/采集时刻及快照摘要映射到 `runtime_issue_catalog_state`。开奖版本在 `draw_results.winning_metadata` 保存来源号码对应的生肖/颜色/五行元数据；更正追加版本，历史版本不可变。`MySqlStore::read()` 按这两张关系表重建目录市场列表，按 `issues.result_version` 联接开奖结果，然后覆盖兼容状态中的目录；订单自动创建的未知期次不加入catalog entries。个人开盘偏好按 runtime account ID 映射到 `account_issue_settings`；`MACAU` 保存该账号实际偏好，`HONGKONG` 行只投影同一值以反映当前继承语义，不能独立修改。保存新偏好时 SQL 投影和 `app_state` 在同一事务提交，任一镜像失败均回滚；根及业务账号的设置修订号包含在投影内容哈希内。
- `orders.total_amount` 保存当前订单的 `totalAmount`（已删除明细不计入）；`order_items` 同时保存当前及已删除明细，后者标为 `DELETED`。缺少来源的玩法规则版本、属性版本使用显式 `UNVERIFIED` 哨兵。
- `rebate_amount`、`payout_amount`、`settlement_amount` 仅在源状态明确存在时才可填充；当前没有结算证据时保持 `NULL`。
- 每次持久化用业务投影哈希避免纯会话/认证写入重复重建订单表。业务数据镜像失败时 `app_state` 也不能提交。
- `tema_replenishments` 保存账号/期次/模式/目标/赔率/总额、requestId、请求hash与响应回执；`tema_replenishment_items` 保存1–49号码的单行金额。该结构是本地操作日志，不表示外部交易/玩家下注/钱包流水/结算。仅支持从当前已录特码金额重算的 `AVERAGE`/`NUMBERS`；最大亏损需预计盈亏尚未验证，拒绝提交。SQL写入与兼容状态/幂等回执同事务提交，读操作从SQL父子表投影回本地记录列表。

## 验收

在新建、隔离的 MySQL `*_validation` 数据库中验证：初始目录与偏好投影、每账号港澳偏好隔离/继承、偏好更新、订单/明细更新、缺失期次的未知占位、重启幂等，以及非法订单导致 JSON 状态、偏好和规范化行同时回滚。2026-11-26最终独立验证为 **24 项**，21项迁移重复运行全部SKIP，75张表；运行器验证 MySQL 8.0.43 UUID/PID并正常关闭其专用实例。完整SQL读写差分见[验证记录](./verification/normalized-issue-catalog-sql-readthrough-2026-11-26.txt)，此前个人偏好读穿检查见[历史记录](./verification/normalized-business-account-issue-settings-2026-11-26.txt)。测试不连接或改动日常预览数据库。

真实 Webman HTTP 回归在独立数据库最新验证 **25 项**：除登录与规范化目录读穿外，使用本地HTTP下单fixture后验证补货提交、SQL父子行、SQL回读、相同body幂等、同requestId改body拒绝，并以SQL trigger故障注入证明业务JSON/SQL父子表和回执全回滚；回滚后同requestId可安全重试。测试没有扣钱包/产生结算。运行摘要和原始日志见[HTTP验证](./verification/issues-http-mysql.txt)；专用 API 与 MySQL 在回归后均正常关闭。该测试证明本地实现路径，不证明源站财务规则或全站其他API已迁离 `app_state`。
