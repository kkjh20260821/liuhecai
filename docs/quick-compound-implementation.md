# 显式复式组合池交付

2026-11-27。已按[源端文法契约](quick-compound-contract.md)补齐复式/复试声明、组合池重复项的计算与原文证据、声明作用域和中途错误声明门禁。

“三中三 复式01 01 02 03 04各10”现在预览4注40元，trace保留五个原文号码位置和重复提示，入单仅保存四个唯一组合。未声明的四码池仍为待复核；换成“复试05 06 07 08各20”并核验后可整体修改为4注80元。中途插入声明不会把未核对内容写入订单。

## 代码

- backend/app/support/QuickCompoundSyntax.php：在实际消费的语法位置识别字面声明、等字节空格遮罩保持原文字节位置、多块声明证据。没有全原文包含关键字就授权的路径。
- QuickParser.php与QuickHeaderPlan.php：玩法/地区前后及独立标题声明，金额块作用域、玩法重置、池去重、显式胆拖约束、中途声明的诊断计划。
- QuickTraceService.php：保留重复selector与来源范围、复式池扁平结构、规范池命令、声明证据、已识别/待复核/无法识别状态；生肖/尾连仅trace转换源显示代码。
- ParserRuleRuntime.php：引擎身份升为literal-mapped-runtime-20261127-v6，preview/trace版本升至v9；旧队列和校验值不能复用新语义。
- frontend/src/components/QuickTraceDialog.vue：UNSUPPORTED子句显示“无法识别”及红色状态；整单不可执行时金额门禁为阻断，不能因前面的暂算子句而误显通过。

没有新增数据库迁移，也没有启用任意可配置POOL_MARKER、条件DSL或推测源端后台执行算法。原始订单/configSnapshot不重算。

## 复现与结果

~~~powershell
Set-Location D:\liuhecai
php backend/scripts/quick-compound-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite compound
Set-Location frontend
npm run test:quick
npm test
npm run build
~~~

源端28条样例中27条HTTP200、1条预期400；独立观察会话均已注销，没有源任务或订单提交。服务fixture与隔离JSON最终订单/修改/幂等/旧身份门禁共143项通过。旧预览73/73，trace74、计价范围67、共享标题124、运行层109、定时41、队列18、管理规则101及回归案例121项通过。

快捷录入浏览器15/15；新增用例验证web提交→去重组合真实GET回读→重复原文trace→错误中途声明0写请求→合法复试替换并回读全部四个金额，含390px截图。前端单元154/154，Vite194模块构建通过。SQL专项见下节。

## MySQL事务验证

专用新建MySQL8.0.43 loopback实例和空validation库：12项通过，22迁移二次全部SKIP、77表、触发器0残留、进程正常关闭。真实持久队列生成4条规范化组合明细，独立连接读回40.00；修改为80.00时在第4条明细注入SQL故障，订单金额、旧明细、回执、修改审计和app_state全部回滚。去掉故障后同一请求提交一次，回执重放不新增版本。

SQL JSON会重排对象键，回执验证使用规范化内容摘要比较；早期严格数组比较因此失败，独立复跑已验证内容一致及唯一审计。这项测试修正不改变业务回执内容。

## 部署与当前边界

成套同步PHP和Vue dist，确保所有账号PENDING/PROCESSING/PREVIEW队列为空，备份业务状态及安全sidecar后完整重启webman，不seed。无新DDL。旧代码不能正确复算本次声明语法，回退需先处理在途任务、保留新订单与回执，不能用升级前整份业务状态覆盖新增单据。

日常5180→8896已发布v6，升级前在途队列为0；备份为backend/runtime/preview-final-20261125.json.before-restart-20261127-224220及对应.security。认证preview/trace回读确认4注40元、五个原文selector、一次重复警告；错误中途声明执行为0。登录会话已注销，37个非认证键内容摘要及28单/12业务员/2反馈保持。复现脚本为python tools/verification/verify-compound-preview.py，基于本次预览基线，仅计算不提交任务。

部署回读及本轮证据集中于[验证摘要](verification/quick-compound-summary-20261127.json)。正式支付、完整结算、源后台写回、复杂规则DSL与全站视觉等价仍未证明；本轮源站行为依据仅为preview/trace，本地写回验证不能当成源端已落单。
