# 图片识别与录单：编码前契约

2026-11-26。依据已归档的当前 `SalesView-CYGQki3z.js`：粘贴图片通过 POST `/api/bets/quick/image-cases` 提交 `sourceType=PASTE/sourceKey/wechatAccountKey/conversationName/salespersonId/fallbackLotteryCode/contentType/imageBase64`；返回 OCR_QUEUED/OCR_PROCESSING 时按案例ID轮询，终态应有 orderId 或可核对的错误。状态包括 RECEIVED、OCR_QUEUED、OCR_PROCESSING、REVIEW_REQUIRED、OCR_FAILED、RESOLVED 等。当前本地只有原图留存及手工转录，没有真正的OCR。

本机 Windows PowerShell 5.1 只读查询已证明 Windows.Media.Ocr 存在 `zh-Hans-CN` 识别语言。后续先用明确的本地印刷文本图片核验引擎，再把识别结果送入已有解析/录单链路；不向源站上传测试图片或落单。

## 实现与验收范围

- 显式配置的真实OCR引擎；未配置时保留原图及人工转录，不虚构识别文字或成功回执。
- 图片提交/重试、队列领取/超时恢复、真实识别、解析失败待核对、成功后关联本地订单；同一sourceKey和案例任务不得重复录单。
- 图片、识别结果、状态与订单按账号隔离；权限与账号状态在实际处理时重新核验，不能由请求指定其他owner。
- 20MiB原图限制、MIME签名校验、OCR像素与耗时限制；只把服务生成的本地图片路径传给引擎，不运行上传内容。
- Vue显示原图、排队/处理中/失败/待核对/已入单状态；保留手工修正入口，跨账号及离页丢弃旧轮询结果。
- 从新隔离状态开始，验证含中文玩法和号码金额的真实图片识别、持久订单回读、响应丢失后的幂等、另一账号拒读、OCR失败不生成订单，并检查桌面/手机页面。

## 证据边界

源OCR服务端实现、模型、置信度阈值、非空成功回执及复杂手写图片表现仍未知。本地引擎的正确输出只能证明本地链路，不能作为源OCR算法一致的证明。Linux部署需要另配真实引擎；不能用同名空实现代替Windows识别。
