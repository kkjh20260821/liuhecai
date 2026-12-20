# 数据中心权益与原单来源

本轮只修改 `frontend/src/views/DashboardView.vue` 和 `frontend/src/components/DataCenterTable.vue`，没有更改后端业务、数据库、录单或结算金额。页面来源入口与赔率现在按原始金额大于零判断，读取不再依赖可选的次数字段。

次数按钮需当前账号 `FREQUENCY_RANK` 及快照 `frequencyAvailable=true`；权益失效时返回金额模式。业务员筛选需 `SALESPERSON_VIEW`；同账号撤销该权益会清空人员范围、取消目录请求并关闭旧弹窗，旧快照不能回填。后端继续校验指定人员和次数查询。

## 证据范围

留存的当前发布资源 `docs/evidence/live-assets-2026-11-27/HomeView-DzT5Jejt.js` 明确按上述两种权限显示控件，并使用 `Number(row.amount)>0` 显示赔率和来源链接。此前HomeView的REA静态Evidence保存在 `docs/verification/dashboard-rea-analysis-20261128.json`。这些是离线发布资源证据，本轮没有向源站发请求或写业务。

真实隔离套餐可删除业务员查看权益，但不能删除当前必选的次数排行权益；首个不合法fixture的拒绝日志保留为 `dashboard-access-invalid-fixture-20261128.txt`。缺少次数字段的分支用明确受控的真实快照投影测试，不冒充合法套餐购买或源站角色。原单来源、金额、赔率及10+3分页均读真实webman。

修复前：源金额13.00、历史赔率48、真实13单可查，但按钮0个、赔率“-”，无权益人员筛选仍显示。修复后：按钮1个、赔率48.00、来源10+3分页可用；受限套餐隐藏人员筛选。原始金额为零无来源链接，单项和组合共八类均可追溯。受控快照省略次数时不显示次数入口；真实合法套餐仍可切次数视图，并通过390px来源弹窗/焦点恢复检查。同账号权益变化为明确的客户端身份投影，后端实际权限未被该测试改变。

## 重放与运行

```powershell
Set-Location D:\liuhecai\frontend
npx playwright test --config playwright.dashboard-access.config.js
npx playwright test --config playwright.dashboard-entitlement-change.config.js
Set-Location D:\liuhecai
python tools/verification/run-dashboard-access-checks.py
```

所有浏览器套件独占5174/8789，必须依次运行。日常5180/8896不写业务。运行包、表结构和安装步骤见 [网页交付](web-delivery.md) 及 [数据库设计](database-design.md)。本轮没有新DDL，现有站点更新完整dist即可；源码开发预览由Vite加载。

最大亏损和风险预估仍依赖未取得的源后端非零预计输赢；本地参考结算回执不会被充当该预测输入。完整源站账务与全站视觉等价仍未证明。

## 最终验收

新增5项及原数据中心11/归属7/窗口1/实际结算3项通过。干净包21项验收、197单元/231模块构建通过；607份后端逐字节保持，25迁移/84表不变。日常37业务键摘要和28单/12人员/2反馈保持。

运行包：`dafuhao-web-20261128-024259.zip`；SHA256：`ac5e5cec7e443c9c73de31ac6356dc6b7ec514a54352d511738f322cdc87406f`。最终证据：`docs/verification/dashboard-access-summary-20261128.json`。
