# 下注与结算：真实代理/MySQL验证

本轮针对网页录单和整期账务，不新增客户端。使用现有 Vue dist、部署 Nginx 模板、webman HTTP 接口、真实后台 worker，以及每次新建的独立 MySQL 数据库。规则仍为明确选择的本地参考模型；源站现有账号只有全零结算样本，不能据此声称非零账务一致。

## 本轮修复

真实 `POST /api/salespersons` 在 MySQL 模式触发 `timestamp cannot be normalized`：接口用 `updatedAt` 的 epoch 秒与六位微秒字符串作为乐观版本令牌，关系表投影此前按普通日期解析。

`backend/app/support/NormalizedBusinessRepository.php` 仅为业务员 `updated_at` 增加精确令牌转换，保留原接口令牌，使用 `DateTimeImmutable::createFromFormat('U.u', ...)` 转上海时区 `DATETIME(6)`。普通日期仍走原路径；没有修改金额、赔率、幂等键或迁移。验证同时检查新增和编辑后的 SQL 微秒值，不只看 HTTP 成功。

## 录单与金额核对

两市场各70个单注订单，每注1.23元、每市场86.10元，覆盖全部29玩法的命中/未中及A/B档。固定正码01、02、03、04、05、10，特码07，年生肖马。原单使用A赔率12.3456、B赔率3.4567、返水1.125%/2.375%、占成15.5%；保存后把当前业务员配置改为赔率99、返水及占成0，核实结算仍读取原单快照。

两市场分别执行GROSS和NET结算，每次均实际撤销并重启webman。期望输赢由固定选择清单明确给出；金额用独立 Python Decimal 逐注 ROUND_HALF_UP 算出，没有调用产品计算器生成期望。对照逐注、订单、账号合计、侧栏、数据中心、图片导出API、关系订单和结算审计表。重启及重复请求检查原任务/原单稳定，订阅钱包全程不扣投注本金。

返水和占成均先逐注四舍五入到分，再合计。因此整期占成可能与“整期收单方净额×占成率后只舍入一次”不同；核对时应相加已保存逐注回执。

操作说明与公式见 [下注与结算流程](betting-settlement-workflow.md)，完整表结构见 [数据库设计](database-design.md)。

## 重放

在工作区根目录依次执行；验证器使用本机已安装的 MySQL8 与私有 Nginx 验证运行时。端口33307被占用时直接退出，每次建立独立数据目录/数据库，不连接日常预览数据库。

```powershell
python tools/verification/run-normalized-business-mysql.py --suite financial-matrix
python tools/verification/run-normalized-business-mysql.py --suite normalized-business
python tools/verification/run-normalized-business-mysql.py --suite issue-settlement
```

主要证据为 `docs/verification/financial-matrix-nginx-20261128.json` 与 `financial-matrix-mysql-summary.json`。首轮失败与定位记录另存，最终验收须 `passed=true`、全部check通过、私有进程停止/端口释放，并确认25迁移重跑全部SKIP、84表、无遗留触发器。

部署包按 [部署手册](deployment.md) 或包内 RUNBOOK 操作。已有 MySQL 站点本轮无需新DDL；备份后更新PHP并完整重启webman。回退须与数据库备份配套评估，不能覆盖升级后新增订单。本机Windows实测不替代Linux/systemd/TLS现场验证。

## 最终验收记录

真实代理/MySQL共97项检查通过，140原单、280次逐注计算及4次结算/撤销闭环通过；每次结算与撤销后均重启回读。25迁移重跑全部SKIP，84表、无遗留触发器，隔离进程及端口已释放。常规关系投影和整期故障回滚MySQL专项通过。新包197项单元、231模块构建与21项干净解压验收通过；89份dist文件与上一包相同。

| 市场 | 策略 | 本金 | 派奖 | 返水 | 玩家净额 | 分配占成 | 保留净额 |
|---|---|---:|---:|---:|---:|---:|---:|
| MACAU | GROSS | 86.10 | 491.51 | 1.06 | 406.47 | -63.06 | -343.41 |
| MACAU | NET | 86.10 | 541.94 | 1.06 | 456.90 | -70.85 | -386.05 |
| HONGKONG | GROSS | 86.10 | 491.51 | 1.06 | 406.47 | -63.06 | -343.41 |
| HONGKONG | NET | 86.10 | 541.94 | 1.06 | 456.90 | -70.85 | -386.05 |

运行包：`dafuhao-web-20261128-021909.zip`；SHA256：`acbe2f1c3fcde7632ce6aec0440ab168f7b09db620f424bebe6e9514c6964416`。日常37业务键、28单/12人员/2反馈摘要保持，未向日常预览写入结算。最终摘要：`docs/verification/financial-matrix-summary-20261128.json`。
