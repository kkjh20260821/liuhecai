# 开奖数据源配置与测试读取交付

后续增量已接通[自动来源采集与期次应用](./admin-lottery-sync-implementation.md)，来源active/SYNC日志来自实际应用；手动模式现按源客户端契约禁止测试。以下“尚无采集worker”描述属于本模块发布时边界，结算任务仍未完成。

2026-11-26。后台“开奖管理”新增澳门/香港数据源入口；弹窗依当前发布资源还原来源列表、优先级、启停、添加/编辑、181649快速填写、标准JSON样例、真实测试结果/七球及最近30条记录。先梳理 [编码前契约](./admin-lottery-sources-contract.md)，再实现本地持久化与网络读取。

本轮填补的是来源配置/测试路径。自动采集、期次应用、账户开关盘及结算/撤销/删除任务仍未接通；页面明确说明该运行状态，不能将来源启用标志当作自动同步已生效。原期次只读目录保持；整体复刻尚未完成。

## 实现与接口

前端：`frontend/src/components/AdminLotterySources.vue`、`src/domain/lotterySources.js`、`admin-lottery-sources.generated.css` 和本地附加样式；入口挂载在 `AdminView.vue` 的开奖管理页。原生dialog可关闭/键盘操作，未保存编辑离页确认，写入时阻止后台切换；10秒请求边界、会话/权限失效清空、关闭后迟到读取隔离、丢回执重试与409核对已覆盖。

后端：`backend/app/support/AdminLotterySources.php`、`LotterySourceReader.php`，路由由 `ApiController` 分派。普通ADMIN且含 `ADMIN_ISSUES` 可读；SUPER_ADMIN可配置与测试，业务/财务身份不能因此获得全局权限。

| 方法 | 路径 | 行为 |
|---|---|---|
| GET | `/api/admin/lottery/sources?lotteryCode=MACAU\|HONG_KONG` | 来源、最近30条日志、能力状态；无默认写入 |
| POST | 同上 | 新增来源，name/endpoint/format/priority/enabled/revision=0 |
| PUT | `/api/admin/lottery/sources/{id}?lotteryCode=...` | 更新指定版本，拒绝并发覆盖 |
| POST | `/api/admin/lottery/sources/{id}/test?lotteryCode=...` | 实际GET外部JSON并留存校验结果，不应用业务数据 |

本地扩展 `requestId` 用于保存丢回执重试，Vue始终提交；同ID更改请求返回409。无该字段的源风格创建也按同名/地址/字段去重。每市场最多20源；priority较小优先，同值按添加序号。记录配置版本与TEST/CONFIG用途；所有写入和管理审计同事务。网络读取不持有业务锁，提交前重新校验身份及版本；配置改变/身份撤销后拒绝旧结果。GET不初始化来源或触发测试。

DTO状态区分COMPLETE、INCOMPLETE、STALE、CONFLICT、ERROR；COMPLETE只表示本次内容完整，不表示期次已同步。与本地同一期七球冲突时不覆盖；下一期开奖日期早于今天标STALE，未来“已开奖”日期标INCOMPLETE。标准JSON号码属性来自本地年度映射，UNITE49保留实际供应商属性并标注来源。

## 运行配置与存储

无新DDL。配置、有限日志、最近200个保存回执放入 `app_state.lotterySources[MACAU|HONGKONG]`，MySQL复用现有兼容根事务；尚未建立独立source关系表或周期采集worker。备份现有JSON/MySQL `app_state` 即包含该数据。原始接口响应不整包落到运行状态，仅保存规范化期号/日期/号码；请求错误不返回远端异常/连接秘密。

```dotenv
LOTTERY_SOURCE_HOSTS=181649.com
LOTTERY_SOURCE_CA_FILE=
LOTTERY_SOURCE_ALLOW_HTTP_LOOPBACK=false
```

自定义来源须由部署者把主机加入逗号分隔的HOSTS列表；只支持HTTPS443，无URL凭据/片段、不携带业务cookie、禁用重定向和代理，连接1.5秒/总4秒、响应512KiB，强制证书校验。管理员显式测试为同步cURL请求，最多阻塞当前webman worker约4秒；本轮不宣称生产高并发压测完成。独立测试环境可显式允许127.0.0.1 HTTP；正式服务保持false。

本机PHP8.1/OpenSSL cURL没有系统CA配置，首次真实读取报传输代码60。项目新增 `backend/resources/ca-bundle.pem`（官方curl.se分发的Mozilla信任根，118张证书），Windows且未设置curl.cainfo/openssl.cafile时使用它；Linux保留系统信任库，显式LOTTERY_SOURCE_CA_FILE优先。来源、时间和SHA-256见 `docs/evidence/lottery-source-ca-provenance.json`。部署应跟随系统/官方信任库更新，不关闭TLS校验。新的PHP真实读取验证在未设置CA环境变量时已成功。

新安装按 [部署手册](./deployment.md) 安装Composer/npm、迁移001–022、配置本地账号后启动；已有环境先备份业务状态，完整重启PHP并重新构建前端，不seed。后台 `/dfh-control-75d3957c717019e8` → 开奖管理 → 澳门/香港数据源。5180/8896已更新，日常预览不自动保存或启用来源，新增配置由管理员正常操作。升级前业务备份 `backend/runtime/preview-before-lottery-sources-20261126.json`，监控sidecar备份同名 `.security`；只读核验脚本为 `node tools/verification/verify-lottery-sources-preview.mjs http://127.0.0.1:5180`，对比16个业务/配置/审计键。

## 重放与证据

```powershell
Set-Location D:\liuhecai
node tools/research/admin_lottery_contract.mjs
php backend/scripts/lottery-sources-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite lottery-sources
# 下条命令向客户端明示的181649固定两条公开GET发起读取，不写业务状态
php backend/scripts/lottery-source-live-read.php
Set-Location frontend
npm run test:lottery-sources
npm run test:admin
npm run test:issues
npm test
npm run build
Set-Location ..
python tools/verification/run-isolated-business-smoke.py
```

浏览器套件顺序使用5174/8789；数据源专项另启动自有8794回环服务器，回放已保存的实际公开响应，通过生产PHP cURL传输/解析。不是源后台运行证据，也不是连接远端服务的浏览器证据。MySQL使用自有33307新库、验证PID/UUID，检查22迁移重放SKIP/77表、关闭自有实例；不连接日常库。

服务47项、MySQL24项、来源浏览器6/6、前端单元127/127已有通过证据。MySQL包含实际SQL UPDATE故障、配置/回执/审计整体回滚、独立连接变更及新PHP进程回读。日志与截图为 `docs/verification/lottery-sources-*.txt/json`、`local-lottery-sources-desktop.png`、`local-lottery-sources-mobile.png`。后台14/14、业务开奖8/8、基础HTTP77项回归通过；186模块生产构建、203个PHP文件语法通过。汇总为 `lottery-sources-summary.json`；预览核验另见同目录最终记录。

当前发布客户端的6个开奖组件、25个请求包装器、591条相关样式提取见 `docs/evidence/admin-lottery-static.json`；其中本轮只实现来源路径，不能按25条请求全覆盖计数。原站后台身份仍不可用。复用同JS既有REA Evidence的静态边界；实际两条公开provider响应见 `lottery-provider-runtime-2026-11-26.json`，生产PHP读回见 `lottery-source-php-transport.json`。

另新增源下载元数据实证 `client-download-runtime-2026-11-26.json`：安装版0.11.105、便携版0.11.98，各自大小/SHA-512不同。原二进制连接原站，未下载/运行/作为本地发行；本地客户端和微信采集仍缺实现。

回退应使用兼容现有lotterySources状态的旧代码或停止服务后恢复匹配备份。已发生合法业务写入后不要回写整个旧状态；优先前滚或仅用界面停用来源。此模块没有周期worker，回退配置不会撤销任何开奖结果或结算。
