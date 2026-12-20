# 后台套餐目录与续费报价

2026-11-26更新：普通试用新注册已接入当前TRIAL目录快照/权益绑定，天数与查看上限从目录读取；既有历史账号的期限和数据不迁移。此前本地7天策略属于旧实现，详见[订单查看上限与试用权益](./order-view-limit-implementation.md)。

2026-11-25。后台“套餐管理”新增真实持久化目录：逐卡新增、改名、调价、修改周期/查看条数/可选功能和停用；超级管理员可调整固定试用套餐的查看条数。保存后，邀请目录与新的续费选项、报价读取同一份配置。此交付不包含正式付款、会员调套餐扣款或账号权益执行；全站目标仍未完成。

## 调查依据与页面结构

编码前形成[实施契约](./admin-plans-contract.md)，以[静态契约](./admin-plans-contract-draft.md)、[发布资源切片](./evidence/admin-plans-static-audit.json)和[隔离重放](./evidence/admin-plans-offline-replay.json)确定页面。三个发布资源哈希、99段源码/CSS切片及四组请求别名已经校验。源站邀请页当前六档名称、价格、31天周期及可查看条数与参考快照一致，见[只读观察](./evidence/admin-plans-live-observation.json)。

页面位于后台内部 `plans` 标签，使用独立标题卡、三张摘要、两列套餐卡、四个基础字段、七个功能按钮、查看条数和单卡保存。试用卡采用蓝白渐变；1050px以下单列，700px以下字段单列、功能两列。现存编码只读；新增初始零价格、31天、10条及三项必选功能；没有删除或批量保存入口。

源后台管理身份尚不可用。源组件在 localhost 使用合成响应运行，所有非 GET 请求被阻止，附属未映射接口返回403。该证据说明发布界面如何工作，不能证明源后台的授权、写入校验或资金事务。源站未提交注册、付款或套餐修改。

## 模块与代码

| 模块 | 主要文件 | 行为 |
|---|---|---|
| 管理页面 | `frontend/src/components/AdminPlans.vue` | 独立读取身份/目录、逐卡草稿、保存与冲突核对、15秒超时、冻结原请求重试、离开保护 |
| 页面领域规则 | `frontend/src/domain/adminPlans.js` | DTO/字段校验、编码去重、草稿合并、权限判断、保存响应核验 |
| 管理外壳 | `frontend/src/views/AdminView.vue` | 异步分包、ADMIN_PLANS菜单、会话键、保存时阻止切换/退出 |
| 目录仓储投影 | `backend/app/support/MembershipCatalog.php` | 参考种子/已配置目录、版本历史、完整性校验和公共投影 |
| 管理写服务 | `backend/app/support/AdminPlanService.php` | 锁内授权、双版本校验、幂等回执、前后审计及目录原子保存 |
| 业务读取 | `backend/app/support/MembershipQuoteService.php` | 同一根状态快照读取目录/身份/钱包，识别停用的当前套餐，仅向候选开放启用项 |
| 报价界面 | `MembershipRenewalDialog.vue`、`domain/membershipRenewal.js` | 支持本地配置更新时间和零价，目录变化时隐藏金额并要求重新核对 |

接口保留源形状：`GET /api/admin/plans` 的 data 是裸数组；`PUT /api/admin/plans/{code}` 返回单套餐。管理接口额外提供单项 `revision`、全局 `catalogVersion`、能力与请求回执。PUT携带 `requestId` 和相同 `Idempotency-Key`；同key同内容返回原结果，同key异内容返回409。过期目录/套餐版本必须刷新后核对。

本地额外校验：名称1–64字符、金额0–99,999,999.99且最多两位、期限1–366整天、条数1–2,147,483,647、七特性白名单、三项必选。普通ADMIN要求ADMIN_PLANS；TRIAL条数只允许SUPER_ADMIN，其余试用字段固定。业务身份、财务查账会话不可管理目录。

## 数据与已有账号

首次保存把完整参考目录冻结为 `membershipCatalog`，包含当前版本、单项revision、更新时间及不可变版本历史；`membershipCatalogReceipts`和`membershipCatalogAudit`与修改同事务提交。JSON采用根锁，MySQL采用现有 `app_state` 事务。本轮没有新表或迁移，不写历史成交用的规范化 `plans` 表，也不运行旧账务镜像。

未配置时读取参考种子并保持零写入；已存在但损坏的目录报错，不能静默退回参考值。配置前metadata为REFERENCE，保存后为LOCAL_CONFIGURED，观察时间与更新时间分别保留。历史账号权限、到期、订单、余额、流水不会因目录保存被改写。现有本地试用注册仍遵循原7天策略，不能将参考TRIAL的3天覆盖到历史账号。

报价继续按当前目录单期价格与剩余时长估算，`quotePolicy.sourceVerified=false`、`paymentAvailable=false`。它不重建历史成交价值。权限和查看条数目前属于套餐配置，尚未接入账号权益执行器；rankingLimit不会被误用为导出额度。

## 回放与运行

使用现有开发环境（Node 22+、PHP 8.1+和项目依赖），专项浏览器测试自动创建独立JSON状态并启动5174/8789，不连接日常预览。测试套件须串行运行。

```powershell
Set-Location D:\liuhecai\frontend
npm test
npm run build
npm run test:admin-plans
npm run test:membership-renewal
npm run test:admin-members
npm run test:admin
npm run test:accounts
npm run test:billing
```

源发布资源隔离重放：

```powershell
Set-Location D:\liuhecai
node tools/research/admin_source_replay.mjs --plans
```

它只在localhost8900提供已保存资源并阻止外联和写操作，不登录或修改源站。后端专项命令与MySQL独立库复现见[后端交付](./admin-plans-backend-implementation.md)。根目录可运行 `php backend/scripts/admin-plans-smoke.php`；完整HTTP专项需按后端文档启动独立8898服务。

已有安装应成套发布Vue构建产物与新增/修改PHP服务，并完整重启webman。无需迁移或重新seed；初始种子路径须随代码部署。全新安装按[部署指南](./deployment.md)执行。回退必须保留新的目录/历史/审计及业务数据，避免旧静态目录报价代码与新配置混用；不可直接用旧状态文件覆盖上线后产生的业务。

## 验收记录

| 验证 | 通过数 | 证据 |
|---|---:|---|
| 套餐浏览器/HTTP | 8 | [专项日志](./verification/admin-plans-browser.txt) |
| 相关浏览器回归 | 20 | 续费6、会员7、财务3、账号3、演示账务1，日志为 `verification/admin-plans-regression-*.txt` |
| 最终布局调整后回放 | 1，已计入上述8条 | [布局日志](./verification/admin-plans-layout-final.txt) |
| 全部前端单元 | 74 | [单元日志](./verification/admin-plans-unit.txt) |
| 后端服务/HTTP | 453 | 套餐103、报价198、会员75、账号54、演示账务23，详见后端交付 |
| 独立MySQL | 15 | [MySQL日志](./evidence/admin-plans-mysql.log)，15项迁移在新库全部应用 |
| 生产构建 | 135模块 | [构建日志](./verification/admin-plans-build.txt)，主JS496.00kB，套餐异步JS21.84kB |
| PHP语法 | 9个相关文件 | [最终语法日志](./verification/admin-plans-php-lint.txt) |

浏览器专项验证真实保存→用户options/quote变化、零价、停用保留当前身份、幂等重放、普通ADMIN与查账隔离、只允许SUPER修改TRIAL、保留其他卡草稿、双版本冲突、丢成功响应后的冻结原key重试、账号切换与迟到响应、390px无横向溢出。测试均使用独立状态，没有向日常预览写测试套餐。最终桌面/手机截图已目视核对：[桌面](./verification/local-admin-plans-desktop-top.png)、[手机](./verification/local-admin-plans-mobile-top.png)。与源发布界面仍存在明确的本地差异：额外刷新/保存保护、固定两位价格、能力提示和配置适用范围说明。

预览 [http://127.0.0.1:5180](http://127.0.0.1:5180) → webman8896已更新。后端PID24572；保留原进程环境、资金演示关闭。备份 `backend/runtime/preview-before-admin-plans-20261125.json`。只读HTTP验证确认管理员与用户目录版本一致，保留初始7档REFERENCE目录；原28单/12业务员/2反馈及15个业务/目录键逐内容不变，见[预览核验](./verification/admin-plans-preview-http.json)。

本机后台：[管理入口](http://127.0.0.1:5180/dfh-control-75d3957c717019e8)，本地账号 `admin@example.test` / `ChangeAdmin_12345`，进入“套餐管理”。这是本地演示身份，不是源站管理员。新安装与生产部署应按部署文档配置自己的身份。

只读复核命令（根目录运行，不保存套餐）：

```powershell
node tools/verification/verify-admin-plans-preview.mjs
```

汇总见[验证JSON](./verification/admin-plans-summary.json)。独立测试5174/8789、8898及33307均已关闭。源后台非空写流程、正式付款、会员权益版本绑定、查看额度强制执行、其余后台模块及全站视觉等价仍待继续交付。
