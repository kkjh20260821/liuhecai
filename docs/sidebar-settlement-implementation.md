# 网页侧栏结算回读交付

2026-11-28。后台整期结算/撤销已能持久化，但共享业务员侧栏仍固定显示“结 —”。本轮接通源形状GET接口和通知回读，使实际保存的结算结果回到下注、开奖及业务员资料页面。网页端范围，不开发原生客户端。[源证据与约定](sidebar-settlement-contract.md)。

## 用户操作

1. 在`/sales`录单，当前业务员显示“结 待结算”；没有本期订单的业务员显示“结 0.00”。
2. 后台开奖管理保存七球、策略并完成整期结算后，网页收到变更通知，重新读取已保存金额。例如隔离验证中的管理员赢单显示“结 +460.40”，另一业务员输单显示“结 -9.60”。这里是本地参考结算的玩家净额。
3. 不用刷新整个页面。切换澳门/香港读取各自当前期，切换账号清空旧结果，迟到响应不能覆盖新范围。
4. 断网时保留同一范围的上次结果并显示“· 未更新”，恢复连接后重读；没有可用历史值时显示暂不可用。撤销结算后重新显示待结算。

源端只取得九行零值样本，未证明非空账的资金视角；源脚本提示还涉及两地微信记录，本地不合成远程微信账。当前金额含义和范围有明确标注，不宣称与源站财务公式完全一致。

## 代码模块

| 文件 | 变化 |
|---|---|
| `backend/app/support/SalesSettlementReadService.php` | 当前账号/彩种/期号及套餐窗口内，按业务员汇总已保存结算字段；未知与空账区分 |
| `backend/app/controller/ApiController.php` | `GET /api/bets/settlements`，严格参数与no-store；禁止写入 |
| `backend/app/support/BusinessAccess.php` | 共享侧栏摘要和无内容通知允许既有数据中心/业务员/统计/开奖模块访问；不会开放原订单列表 |
| `frontend/src/domain/salesSettlements.js` | 精确分金额、正负格式、8范围缓存、超时、退避及取消/迟到响应保护 |
| `frontend/src/state/useSalesSettlements.js` | 账号/彩种/期号/目录变化、SSE通知、页面可见性与在线恢复 |
| `frontend/src/components/SalesSidebar.vue`、`sales-sidebar.css` | 替换固定占位，显示正负金额、待结算和未更新状态 |
| `frontend/src/domain/feedbackStream.js` | 允许指定变更事件名，原反馈默认行为不变，并有专项回归 |

复用`OrderDisplayProjection`，不重算赔率，不改订单/钱包/七球/任务。只要组内仍有待结算单，就不把部分结果当总额。套餐查看窗口先全局截取再分业务员，受限范围附viewLimited并在提示里注明。无新增DDL，仍是001–023迁移、81表；现有app_state及规范表事务投影的架构不变。

## 运行与验证

首次安装、环境变量、Nginx和MySQL见[部署说明](deployment.md)。后端`composer install`，配置数据库后`php scripts/migrate.php`；Linux运行`php start.php start`，Windows运行`php windows.php`。前端`npm install`、`npm run build`，部署dist并将`/api`反代webman。

在`D:\liuhecai`执行：

```powershell
php backend/scripts/sidebar-settlement-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite sidebar-settlement --runtime-root C:\Users\Administrator\.codex\tmp\liuhecai-validation
```

在`D:\liuhecai\frontend`顺序执行（浏览器独占5174/8789）：

```powershell
npm run test:sidebar-settlement
npm run test:sidebar
npm run test:feedback -- --grep "SSE reconnects"
npm test
npm run build
```

实测：服务29项；MySQL9项，含写事务故障后无部分余额、重启读取规范金额、账号/彩种隔离及撤销回读；浏览器3/3，覆盖真实本地结算任务→SSE→侧栏、撤销、断网恢复、香港切换、迟到响应及另一账号；原侧栏6/6、反馈通知1/1、业务权限服务30项、前端167/167、203模块构建通过；PHP7文件lint和Python2文件语法检查通过。机器证据见[验证摘要](verification/sidebar-settlement-summary-20261128.json)，移动图见[实际侧栏](verification/local-sidebar-settlement-mobile-20261128.png)。

## 预览与状态保留

预览`http://127.0.0.1:5180`，webman8896。更新前全部任务空闲，完整保留原进程环境后重启，不seed、不配置策略、不在日常单据上结算。业务JSON与SecurityStore完整备份分别为：

```text
C:\Users\Administrator\.codex\tmp\liuhecai-preview-backups\preview-before-sidebar-settlement-20261128.json
C:\Users\Administrator\.codex\tmp\liuhecai-preview-backups\preview-before-sidebar-settlement-20261128.security
```

只读金额验收命令：`python tools/verification/verify-sidebar-settlement-preview.py`。该脚本仅执行本地登录/退出、当前期和侧栏GET；没有下注、复核、配置策略、结算或撤销。澳门12行：4待结算、8空账；香港12行：1待结算、11空账。37个非认证业务键摘要未变，原28单/12业务员/2反馈保持。

本轮D盘空间耗尽后，将一份已停止的隔离测试库完整迁至C盘，保留238个文件、198990112字节，释放约190MiB；没有删除或移动日常业务库。精确源/目的及验证见[迁移记录](verification/sidebar-settlement-runtime-relocation-20261128.json)。REA原始输出与新的隔离MySQL运行目录也位于C盘。此前自动审批拒绝的旧测试库递归清理未执行。

前后端代码应配套发布；回退代码仍保留现有结算及复核审计。该模块只有只读业务接口，不需要回滚结算金额或DDL。源站成功财务回执、整期删除及完整站点等价仍未完成。
