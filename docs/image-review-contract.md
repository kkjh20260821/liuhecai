# 图片核对与修复建议：编码前契约

2026-11-26。本轮依据已保存的 `wechatBusinessRefresh-BJ6v6TeG.js` 中实际由SalesView导入的 `QuickImageCaseDialog` 与 `QuickImageRepairPage`，纠正现有空body修复调用的含义，再补齐关联单据读取及原图核对布局。源站业务写入和非空图片回执仍未实测。

## 发布客户端明确消费的行为

- 图片核对为左右两栏：原始图片（格式、缩放100%–300%、90°旋转、打开原图）与识别/手工文字；窄屏纵向排列。
- `GET /api/bets/quick/image-cases/{caseId}/order` 返回关联单据；`GET /api/bets/quick/image-cases/order/{orderId}` 按单据寻找图片。客户端使用单据的id、status、sourceBatchId、rawText、amount、salespersonId、lotteryCode、issueNumber。
- `POST .../{caseId}/repair` 无body返回文字建议对象，客户端读取 `text`、`fragments[].original/text/needsReview/alternatives`，显示建议/疑点/对比及撤销，最后由解析页显式确认。此调用不能自动录单。
- 修复草稿发生变化时，迟到建议不能覆盖草稿；采用建议前需保留撤销内容。关闭单据不保存草稿，返回核对页保留。
- 已入库、已删除、已撤回及处理中状态不能触发新的修复录单。图片与单据读取按账号和有效套餐查看上限控制。

## 本地实现与验证要求

空body修复改为只读的本地解析规范化建议，保留未识别内容并标记需要人工核对；明确说明没有实现源站增强识别模型，不伪造备选识别结果。现有带 `rawText/requestId` 的人工确认接口作为本地扩展继续幂等入单，必须经过显式确认，不与空body建议混用。图片接收时的期号在识别重试或人工修复时保持不变，不能静默改录下一期。

关联单据返回实际账本DTO及本地items/orderIds扩展，不合成ERROR占位单。没有关联订单返回404，超套餐范围403；多订单案例只暴露可查看且未删除的关联项。原图关联不得由任意请求指定owner或orderId改写。

验证从全新隔离状态开始：建议不变更订单/任务/图片状态/回执，重复读取一致；规范化不丢失未识别文字；手工草稿的迟到响应保护、采用/撤销；真实图片→关联订单→详情金额核对；删除/额度降级/另一账号不能越权读取；跨期重试不产生下一期订单。桌面及390px截图核对布局、缩放/旋转、原图弹窗和键盘关闭。使用已有真实Windows OCR测试与MySQL事务测试验证回归。

## 边界

现有源站证据没有证明服务端repair算法、OCR模型、错误占位单事务或多单返回选择策略。当前本地读取策略及解析规范化是可核查实现，不能声称算法等价。微信register/receipt-failure、撤回事件和真实桌面采集另行实现。专用移动首页组件已确认默认未启用，本轮不改变其路由状态。
