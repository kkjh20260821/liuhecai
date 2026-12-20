# 只读开奖证据导入

`backend/scripts/import-issue-evidence.php` 将已保存的源站只读响应
`docs/evidence/issues-runtime-20261124.json` 转换为带来源和采集时间的本地期次目录。
脚本只读取本地证据，不访问源站、不提交请求、不写 `app_state`。

```powershell
Set-Location D:\liuhecai\backend
php scripts/import-issue-evidence.php
$env:DFH_ISSUE_CATALOG_PATH = (Join-Path (Get-Location) 'database/seeds/issues-source-20261124.json')
php windows.php
```

未设置 `DFH_ISSUE_CATALOG_PATH` 时仍使用 `database/seeds/issues.json` 的本地演示目录；因此现有预览和测试不会被静默切换。导入目录仅代表 **2026-11-24 的源站只读快照**，不是实时开奖源，也不代表当前期次、封盘、结算或开奖结果调度规则。生产环境应使用经过审核的官方数据导入流程，不要把该快照当作自动更新源。

导入输出包含澳门 7 期、香港 8 期、七球元数据（号码/生肖/颜色）及原始 `openAt/drawAt/status`。`IssueCatalog::seed()` 会验证期号、日期、时区、号码唯一性和元数据顺序；无效证据会在写文件前失败。
## 2026-11-26 浏览器只读开奖记录快照

在当前认证源站 `/issues` 分别读取澳门与香港第一页的可见 DOM，保留了澳门4条、香港8条记录，含期号、日期、开盘/开奖时间、状态与七个可见号码/生肖。澳门本期 `2026329`、香港本期 `2026124`；采集未修改源站数据。

可选目录：`backend/database/seeds/issues-source-20261126-dom.json`。该快照通过 `IssueCatalog::validate()`，并由 `php scripts/issues-live-snapshot-smoke.php` 对两市场当前期、顺序、状态、日期、号码、生肖与开盘时间执行 **93 项**检查。账户范围的 `betCount/orderCount` 刻意不复制：本地读取只统计本地会话所属订单。记录的只是一刻的第一页数据，不是彩票开奖接口、实时源、自动排期或结算证据。

默认 `issues.json`、现有 `app_state` 和日常预览均未更改。只有新建的隔离空状态才可用 `DFH_ISSUE_CATALOG_PATH` 显式选用该快照；已有状态中的 `issueCatalog` 优先，因此环境变量不会覆盖已保存记录。机器可读的 DOM 观察和范围见 [现场证据](./evidence/live-issues-desktop-readonly-2026-11-26.json)。
