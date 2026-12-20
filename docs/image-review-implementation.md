# 图片核对、修复建议与关联单据

2026-11-26。编码前范围见[核对契约](./image-review-contract.md)。本轮纠正空body修复调用的含义，并把简易图片提示改为发布客户端的左右栏核对布局。没有新增源站写入或源OCR运行实证。

## 最终行为

`POST /api/bets/quick/image-cases/{id}/repair` 无body现在只返回文字建议及 `fragments`，不更改图片、任务、订单或回执。源客户端的修复页读取 `text`、疑点与备选结果，然后交给解析页核对提交；此前将该调用直接排队的本地行为已纠正。当前建议使用真实本地解析规范化（`method=PARSER_NORMALIZATION`），保留未识别文字并标记待核对，备选数组为空，不冒充源端增强OCR模型。非空图片原文缺失、已成功/已删除/正在处理时拒绝生成建议。

带 `rawText/requestId` 的人工确认仍为本地扩展。Vue必须先预览注数、金额与可保存状态，再勾选已对照原图；确认携带 `traceCheck`。服务在接收时复算，worker在创建快捷任务的同一事务内再次校验，配置/期号变化后要求重新核对；丢回执保持原requestId及载荷，重放不重复入单。未带traceCheck的旧本地调用保留人工确认兼容，不能用于声称源端完整复核协议等价。

原图接收时的 `sourceIssueNumber` 不再在重试和人工确认时替换为新期；旧期重试返回409，不会静默把旧图金额记到下一期。未保留来源期的历史图明确拒绝重试，需人工核实后重新提交。

新增两个实际读模型：

- `GET /api/bets/quick/image-cases/{caseId}/order`：返回原图主关联单据，金额和items来自实际订单账本，另附当前可查看的 `linkedOrders/orderIds`。
- `GET /api/bets/quick/image-cases/order/{orderId}`：从有效单据反查所属账号原图；删除、其他账号及超套餐查看范围均不暴露单据。

主关联单据不可查看时返回403/404，不自动选另一个主单；多单扩展仅含有效且可查看项。这是本地明确策略，源多单选择行为仍未知。普通订单列表只在确有本账号关联时附加 `imageCaseId`，Vue显示“原图”入口，回到同一个图片核对页。没有构造虚假的ERROR占位单。

图片弹窗显示原图格式、缩放100%–300%、90度旋转、原图预览、原识别文字及关联单据的号码金额。桌面两栏，窄屏纵向排列；CSS来自留存发布组件的244条相关规则中图片核对部分，保留媒体查询并去除源scopeId。建议页支持草稿、原文对比、疑点、采用与撤销；迟到建议不能覆盖已修改草稿。账号/业务员切换、离页取消或丢弃迟到读取，弹窗锁滚动、键盘焦点循环及Escape关闭。

## 代码、持久化与发布

前端：`QuickImageCaseDialog.vue`、`image-review.css`、`QuickEntry.vue`、`OrderList.vue`。后端：`QuickImageCaseService.php`、`ImageOcrWorker.php`、`QuickTaskService.php`、`ApiController.php`。没有新DDL，沿用图片案例的私有原图目录与账号元数据、已有订单和SQL投影；新字段为来源期公开投影及可选人工核对凭据。

必须成套发布PHP与Vue并完整重启Webman；原图存储和状态数据库配套备份，不运行seed或改变旧账号套餐。原图限制20MiB、HTTP封装32MiB及Windows引擎显式配置保持。当前Linux OCR、微信递交/撤回、register/receipt-failure及源模型没有新增实现。

## 精确回放

在独立测试端口运行，浏览器套件须顺序执行：

```powershell
Set-Location D:\liuhecai
node tools/research/image_review_contract.mjs
php backend/scripts/image-review-smoke.php
php backend/scripts/image-ocr-smoke.php
php backend/scripts/quick-task-smoke.php
python tools/verification/run-normalized-business-mysql.py --suite image-ocr
Set-Location frontend
npm run test:image-ocr
npm run test:quick
npm run test:order-view-limit
npm test
npm run build
Set-Location D:\liuhecai
python tools/verification/run-isolated-business-smoke.py
```

静态证据：`evidence/image-review-static.json` 给出文件hash、零起点UTF-16范围、helper/组件及CSS；`evidence/image-review-rea.json.gz` 对应REA `ev_2981cfa8dd095a4faba2be186828c74b55c5b3cdb05a73cb35885d0182a0f94d`，完整局限见 `evidence/image-review-rea-summary.json`。它只分析选中文件，其余依赖关系与源后端行为未知，不能当作源运行成功证据。移动组件调查另留 `mobile-sales-rea.json.gz`，未据此启用源站未接通页面。

本轮验证日志前缀 `verification/image-review-*`；桌面/手机截图 `local-image-ocr-desktop.png`、`local-image-ocr-mobile.png`、`local-image-repair-suggestion-desktop.png`、`local-image-repair-suggestion-mobile.png`。图片浏览器4/4（真实OCR/丢回执/关联与反查/建议不写入/迟到草稿/采用撤销/19MiB原图）、新服务21/21、原OCR服务22/22、原图人工留存8/8、快捷任务18/18、快捷浏览器13/13、查看上限浏览器2/2、MySQL16/16、前端单元121/121、176模块生产构建及相关7个PHP文件lint通过。

MySQL测试曾将含动态权限resolvedAt的读取投影整包比较，导致误判建议写入；现在直接比较 `app_state.state_json` 的实际持久字节，不省略任何持久字段。独立连接确认建议不改库、关联读取和金额正确，SQL故障时修复整体回滚。22项迁移重放全SKIP、77表、零残留trigger，临时实例已关闭；证据 `verification/image-review-mysql.txt`、`image-review-mysql-summary.json`。源入口及三份本轮JS/CSS于18:26再次公共HTTP GET，hash与留存资源一致，记录 `evidence/image-review-public-entry-2026-11-26.json`。

5180/8896已更新，后端PID27196（操作前应重新核对），原进程环境沿用，日常引擎仍未配置。备份 `backend/runtime/preview-before-image-review-20261126.json`；只读核验当前Vue、新关联路由确实返回受控404而非未接入503、图片stamp稳定。12个业务键与备份逐项相同，仍为28单/12业务员/2反馈，没有日常图片上传或修复。记录 `verification/image-review-preview-http.json`，复核命令：

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-image-ocr-preview.mjs http://127.0.0.1:5180 --review
```

该比对只适用于备份后没有其他合法业务变化的情况，不可为通过核验而回写旧库。

完整工作台回归12/12通过。首次几何测试在条件目录GET尚未渲染时同步测量，得到null；trace确认条件请求200但晚于其他登录读取完成。现等待既有预期的100个条件按钮就绪后再测量，尺寸误差≤1px与100项/7行/无溢出断言均保留，没有更改产品布局或放宽阈值。日志 `verification/image-review-workbench-regression-2026-11-26.txt`。

最终基础Webman HTTP回归77/77，使用8789独立fixture；测试进程已停止，日常预览业务数据保留。日志 `verification/image-review-http-regression-2026-11-26.txt`。

回退需要前后端协议相容，保留原图、历史成功回执、订单及来源期。不得为恢复旧行为而回写整份旧库，或把空body建议改回隐式录单。
