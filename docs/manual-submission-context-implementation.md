# 手工下注的账号归属与迟到回执

此页保留223531包的归属增量；后续230728包同时包含本模块和[直接下注/组合确认/休市提醒对齐](manual-flow-implementation.md)，当前金额玩法已直接提交。

2026-11-28。确认、提交和回读现在绑定当前账号、业务员、彩种及期次。切换账号会清空旧金额和确认，重新读取配置/录单状态；切换业务员或期次会使旧确认失效。迟到请求仍可能已经保存，因此只忽略旧归属的界面结果，不撤销已经提交的订单。同归属结果未知时，继续使用原requestId查询/重试。

[编码前契约](manual-submission-context-contract.md)依据保留发布代码的bd/Sd/Td/Ed：发送前和返回后核对登录槽、业务员、彩种、期次及卸载状态，清空前额外比较原草稿。[静态证据](evidence/manual-submission-context-static-20261128.json)记录原JS哈希和UTF-16范围。本轮没有源站写入或新增网络请求，不把静态检查称为源站成功落单实测。另核对的MobileAmountEditor属于mobileDesign实验分支，未将其误作普通网页的窄屏行为。

修改前以真实隔离Webman录单并延迟响应，使用现有跨标签页storage通知切换业务员，复现[旧成功提示进入新归属](verification/manual-context-person-before-20261128.json)。另在页面identity状态切换账号，复现[确认框仍在、旧草稿10元仍在](verification/manual-context-account-before-20261128.json)。这些账号转换是本地UI测试，不冒充两个源站真实会话。原先尝试直接点击侧栏的测试被确认框遮挡，已纠正为实际存储通知路径；初次日志保留，不作为产品失败证据。

`frontend/src/views/SalesView.vue`增加归属快照和代次检查，统一用于手工三个提交入口、正常响应、错误处理和回执恢复；卸载后不再启动旧恢复查询。账号变化时清空手工草稿并重读配置，支持读取也带代次检查，防止旧录单状态/赔率覆盖新结果。原有草稿指纹继续保护提交后新编辑的金额。未新增组件、弹窗、PHP、迁移或规则，仍v16、001–025/84表。

修改后[新业务员草稿27元保留且没有旧成功提示](verification/manual-context-person-after-20261128.json)；[新账号旧确认和金额均清空](verification/manual-context-account-after-20261128.json)。新增浏览器9/9通过，覆盖特码/平码/组合三种实际POST、跨账号迟到成功/失败/回执、卸载无恢复查询、同归属丢响应回读、同一requestId重试仅生成一单、旧配置/禁录状态隔离。测试中的服务端成功确实保存，随后通过原requestId回读RECORDED，不把界面忽略误认为撤销。

在`D:\liuhecai\frontend`顺序运行，浏览器专项独占隔离5174/8789：

```powershell
npx playwright test --config=playwright.manual-context.config.js --reporter=line
npm run test:workbench -- --reporter=line
npm run test:quick -- --reporter=line
npm test
npm run build
```

不要设置`DFH_MANUAL_CONTEXT_BASELINE`重写修改前证据。完整结果及日志索引见[验证汇总](verification/manual-context-summary-20261128.json)。原工作台13/13、原始快捷28/28整组复跑、单元188/188与213模块构建通过；本轮没有改动后端或结算算法，因此未重复运行独立MySQL/财务专项。

完整快捷回归初次26/28，失败项为手机超时编辑关闭后焦点恢复、最后一个修改用例重载后5秒内找不到订单。手机用例独立1/1、加入32笔真实本地订单后的两个原失败用例2/2通过，未稳定重现原因；临时焦点诊断已移除。对[初次失败保留状态的PHP只读回放](verification/manual-context-initial-regression-readback-20261128.json)确认30元修改单为RECORDED且在第一页第1行，不能将该UI断言失败解释为订单未保存，也不能把窄范围通过当作完整回归通过。初次日志、独立/增量测试及原始28项复跑结果在汇总中分别列出。

在`D:\liuhecai`只读检查当前预览及证据库存：

```powershell
python tools/verification/verify-manual-context-preview.py
python tools/research/audit_inventory.py
```

5180已服务新Vue模块，日常业务摘要保持，仍37键、28单/12业务员/2反馈；测试没有访问日常8896写接口。发布完整dist；前一版dist备份在`backend/runtime/deployment-backups/manual-context-20261128/dist`。回退只替换前端文件，不覆盖业务状态或迁移。

最新[源码与运行包](../releases/dafuhao-web-20261127-223531.zip)包含917文件、Vue/webman完整源码、预构建dist、PHP vendor及25迁移，大小3,733,879字节，SHA256 `f940da4114c9c0b03c9faca6d024168a8baa6a630c3678d563b5a793757621be`。独立[验包记录](../releases/dafuhao-web-20261127-223531.validation.json)与[构建记录](../releases/dafuhao-web-20261127-223531.build.json)随ZIP保留；旧222222包保留。包内RUNBOOK.md列Windows预览、MySQL与Nginx部署，MODULES.md列模块入口。源站非零账本/管理员成功写回、全站等价及Linux/systemd/TLS现场验收仍未证明。下注和结算流程见[操作说明](betting-settlement-workflow.md)。

[新旧包源码比较](verification/manual-context-release-diff-20261128.json)核对766文件，生产源码仅SalesView.vue改变，整个backend树逐字节一致。全新解压16项验包通过，含npm ci、188单元、213模块构建、88个预构建文件一致及30元真实录单/幂等/持久回读；隔离webman已停止。
