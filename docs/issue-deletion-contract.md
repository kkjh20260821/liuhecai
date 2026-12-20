# 整期数据清理契约

2026-11-28后续：[期号与开奖结果清理](issue-catalog-deletion-implementation.md)已交付。新任务在最终事务移除活动期号/开奖，删除当前期后明确未配置，新增026迁移；下文“保留期号/开奖”属于旧范围历史记录，不代表新任务。旧已完成任务不会自动补删；源成功策略仍未实证。

2026-11-28。范围为Vue网页及webman。已有源客户端调查见[原始契约](admin-lottery-settlement-contract.md)，用户已要求基于现有证据继续，允许采用同类业务参考。源管理员非空删除成功回执仍未取得，以下明确本地任务语义。

## 页面与接口清单

开奖管理每期“删除”→范围统计确认→提交后台任务→轮询实际进度→完成返回。未准备任务可取消；失败可继续同任务。开始后没有撤销清理入口，页面可关闭让后台继续。

| 路径（前缀 `/api/admin/lottery`） | 方法与作用 |
|---|---|
| `/deletions/summary?lotteryCode=MACAU&issueNumber=...` | GET所有账号该期orderCount/accountCount/cancelledCount/observedAt |
| `/deletions?lotteryCode=MACAU` | GET最近100任务公开状态 |
| `/deletions?lotteryCode=MACAU&issueNumber=...` | POST空body，支持Idempotency-Key |
| `/deletions/{id}/retry` | POST空body，继续原清单和已提交游标 |
| `/deletions/{id}/cancel` | POST空body，仅未prepared且未fenced的QUEUED/FAILED |

仅SUPER_ADMIN，鉴权先于回放。未知参数、金额/任意记录集合注入拒绝。市场HONG_KONG兼容，内部HONGKONG。公开任务字段id/lotteryCode/issueNumber/generation/revision/status/prepared/fenced/completed/total/createdAt/updatedAt/finishedAt/error/scope，不公开原文清单或请求键。

## 范围与时间

包括所有账号该彩种/期号的原单（含软删除/取消单）、逐注、相关快捷任务、图片案例元数据和来源回执、原文修订/附言、操作和导出回执/记录及目标期导出计数、补货日志和补货回执。按已保存ID关系选择关联记录，不能按字符串模糊匹配。

工作台当前仅有已保存的快捷处理记录与图片案例，没有远程微信消息存储。本模块按各账号该期开奖日的有效开盘时刻至下一期开盘前半开窗口选取，截止不晚于任务准备时刻；个人/组织开盘与已冻结时刻优先。已直接关联本期原单的案例/任务亦纳入。没有有效时间且无法关联的工作记录会阻止准备，避免宣称范围完整。图片文件字节保留在服务器私有存储，业务元数据及下载入口清除，原元数据路径仅保留在私有审计；不宣称物理擦除图片或清理远程微信系统。

账号、业务员资料、会员套餐、充值钱包、支付流水、开奖结果和已有结算/复核财务审计不在清理范围。清理已结算单后，结算审计继续保留；该期不能再撤销结算或重新结算。此为明确的本地管理语义，不是源服务端成功结果证明。

## 状态与事务

QUEUED（可取消，无数据变更）→RUNNING准备（记录账号窗口、精确清单、封锁范围，无记录删除）→每批最多100逻辑记录同事务提交→COMPLETED。逻辑记录计数与SQL行数不同，原单一条可能包含多条明细。上限50000逻辑记录。配置DELETION_WORKER_ENABLED=false仅暂停调度，生产仍须先处理在途任务。

MySQL每批将app_state、规范订单/逐注/运行链接移除、关联规范行移除及游标一并提交。第二条出错会回滚本批全部更改，之前成功批次保留。FAILED→retry沿用同ID、原始清单和游标。准备后不能取消或重新取动态清单覆盖；原记录hash变化会失败，不覆盖未知并发改动。

封锁保存在根事务，覆盖AccountStore、后台维护和工作器：目标期不能新增、编辑、重结算或重新开盘；冻结窗口不能再变化；已清理requestId/taskId/sourceKey不能改投下一期重建。任务仍保留原数据快照供审计，不在业务读接口返回。幂等键迟到只能取回原QUEUED/CANCELLED/COMPLETED任务；新的显式请求也不会重复清理已封锁期。

数据库新增024两表：local_issue_deletions存任务payload/游标/私有清单，local_issue_deletion_fences存期次和账号窗口。001–024新建库83表；app_state仍为任务运行状态源。JSON模式用于开发，沿用已有非崩溃安全写入边界，生产使用MySQL事务。
