# 图片识别、修复与关联订单

后续纠正：空body repair为只读建议，新增关联单据读取、图片核对布局和来源期保护；以[图片核对交付](./image-review-implementation.md)为当前行为。下文保留本阶段记录。

2026-11-26。编码前契约见 [图片识别契约](./image-ocr-contract.md)。本轮利用本机真实 Windows.Media.Ocr 简体中文引擎，实现原图→持久队列→识别→现有解析器→关联订单；没有向源站上传图片或落单。源引擎、模型、置信度阈值及手写表现仍未知。

## 实现

`QuickImageCaseService` 保留20MiB原图限制，并核验MIME签名、可读尺寸与4000万像素上限。开启引擎并具备 IMAGE_BET/AUTO_PROCESS 权益时，POST 原图返回 OCR_QUEUED；未配置引擎时仍留存为 RECEIVED，保留手工录入工作流。sourceKey与原图内容、人员、市场的摘要绑定，重复提交回读同一案例，变更内容返回409。竞争请求产生的多余文件会清理。

`ImageOcrWorker` 用60秒租约领取案例。识别在独立 PowerShell/WinRT 进程运行，Webman定时器只检查进程状态，不同步等待引擎；最长30秒、输出大小有限制。进程崩溃后的过期租约可被其他worker接管，旧租约结果不能覆盖新任务。实际调用的是固定脚本和服务生成的本地文件路径，不执行图片内容。

Windows引擎会在汉字之间，以及个别连印数字之间插入空格。适配器依据同一行词框间距和同类字符作有限连接：近邻汉字恢复玩法名、近邻数字恢复金额，较宽间距的独立号码保持分隔。`ocrRawText`与处理后的`ocrText`同时保留。这是本地识别适配，不能等同于源OCR的修正规则。已实测单行“特码 08 各 10”和两行“特码 08 09 各 10 / 平码 10 各 2”，权威订单金额分别10.00及20.00/2.00。

识别文字进入既有 QuickTaskService，不绕过玩法权限、当前期、关盘、配置及生肖版本校验。每个案例/修复版本有确定任务ID；成功后关联全部 orderIds。识别失败为 OCR_FAILED；空白或解析失败为 REVIEW_REQUIRED，不生成虚构订单。关联写入前崩溃时，恢复worker回读原任务成功回执并补上关联，不重复录单。图像上传时固定来源期号，旧期结果不能悄悄录入新期。

POST `{id}/recognize` 只对 RECEIVED/OCR_FAILED 重新排队，已处理案例不重复识别录单。POST `{id}/repair` 支持源客户端无body调用，以原识别文字和当前解析器身份作幂等重处理；本地Vue人工修复扩展可提交 `rawText/requestId`，仍关联原图。相同修复请求不能变更文字，响应丢失可重放；已入单或处理中的案例拒绝新修复。原始识别结果仍留存，人工结果带 manuallyCorrected。

Vue显示图片处理记录、原图、排队/识别中/待修复/失败/已入单及识别文字，轮询终态后刷新订单。图片提交丢回执使用同一sourceKey；修复丢回执使用同一requestId。账号或业务员切换、离页都会丢弃旧响应。弹窗支持键盘焦点循环、Escape、滚动锁及关闭后恢复焦点，390px下无页面横向溢出。

GET `/api/bets/workbench-read/images` 现在返回账号图片收件箱的稳定字符串stamp，随原图/状态/关联/订单移除投影改变；这是实际本地数据的摘要，不是源stamp算法。已入单案例的所有关联订单被删除时，读取投影为 ORDER_REMOVED。微信采集/register/receipt-failure及客户端图片来源仍未接入。

## 代码与存储

| 部分 | 文件 |
|---|---|
| 图片与修复协议 | `backend/app/support/QuickImageCaseService.php`、`controller/ApiController.php` |
| 实际引擎与异步租约 | `ImageOcrEngine.php`、`ImageOcrWorker.php`、`Bootstrap.php` |
| WinRT识别适配 | `tools/windows-image-ocr.ps1` |
| 页面 | `frontend/src/components/QuickEntry.vue` |
| 可重放印刷输入 | `tools/verification/create-ocr-fixtures.py` |

本轮无新迁移。图片元数据、OCR结果/租约/修复摘要和案例回执保存在既有账号分区 `quickImageCases/quickImageCaseReceipts`（MySQL为app_state）；实际订单及QuickTask仍走原事务链路，MySQL订单同步到既有规范化表。原图按账号hash分目录，默认 `backend/runtime/image-cases` 或 `DFH_IMAGE_CASE_STORAGE`。备份必须同时保留状态数据库和该私有目录；不能仅备份SQL后删除原图。

## 启用与运行

要求 Windows 10/11、Windows PowerShell 5.1、可用的简体中文OCR语言组件、PHP proc_open；当前实测语言为zh-Hans-CN，能力回执见 `verification/image-ocr-engine-capabilities-2026-11-26.json`。PowerShell7不支持同一WinRT调用，适配器明确使用系统5.1。Linux端本轮未提供真实OCR引擎，不把未配置状态当作识别成功。

```powershell
Set-Location D:\liuhecai
powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File tools/windows-image-ocr.ps1 -Capabilities
python tools/verification/create-ocr-fixtures.py
powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File tools/windows-image-ocr.ps1 -ImagePath D:\liuhecai\docs\verification\ocr-print-fixture.png
```

在部署环境或backend/.env设置，然后重启Webman：

```dotenv
IMAGE_OCR_ENGINE=windows
IMAGE_OCR_LANGUAGE=zh-Hans-CN
IMAGE_OCR_WORKER_ENABLED=true
DFH_IMAGE_CASE_STORAGE=D:/liuhecai/backend/storage/image-cases
```

使用具有IMAGE_BET/AUTO_PROCESS权益的账号；管理员补货录单还需ADMIN_REPLENISHMENT。本轮不改日常旧demo账号权限或历史套餐。关闭引擎时，仍可保存原图及手工核对；已有RECORDING阶段的关联恢复继续可执行。

## 验证命令

```powershell
Set-Location D:\liuhecai\backend
php scripts/image-ocr-smoke.php
php scripts/quick-image-case-smoke.php
Set-Location D:\liuhecai\frontend
npm run test:image-ocr
npm run test:quick
npm run test:workbench
npm run test:order-view-limit
npm test
npm run build
Set-Location D:\liuhecai
python tools/verification/run-normalized-business-mysql.py --suite image-ocr
python tools/verification/run-isolated-business-smoke.py
```

Webman的max_package_size和Nginx的client_max_body_size已成套调整为32MiB，以容纳20MiB原图膨胀后的base64 JSON（约27MiB）；应用自身仍拒绝超过20MiB的原图。

浏览器套件必须顺序运行，自动创建独立5174/8789状态和原图目录。OCR专项使用真实WinRT，不以固定识别响应代替引擎。普通quick套件显式关闭引擎验证未配置路径。MySQL运行器创建新目录/验证库，核验PID/UUID后执行并关闭其自有实例，不改已有库。

验证日志位于 `docs/verification/image-ocr-*`。真实OCR浏览器3/3（丢回执、空白修复、19MiB大原图），服务22/22、人工路径8/8、trace/review74/74、MySQL13/13通过；相关quick/workbench/view-limit浏览器13/13、12/12、2/2，前端单元121/121，174模块生产构建及9个相关PHP文件lint通过。MySQL22项迁移重跑均SKIP、77表、零残留触发器，临时实例已关闭。19MiB合法PNG经过base64 JSON提交、实际识别成功，原图回读字节一致。日志包括 `image-ocr-browser-2026-11-26.txt`、`image-ocr-large-browser-2026-11-26.txt`、`image-ocr-service-2026-11-26.txt`、`image-ocr-mysql.txt` 与 `image-ocr-mysql-summary.json`。截图：[桌面](./verification/local-image-ocr-desktop.png)、[手机](./verification/local-image-ocr-mobile.png)。

日常5180/8896已成套更新，后端PID23372（操作前须重新核对）；备份为 `backend/runtime/preview-before-image-ocr-20261126.json`。沿用原进程环境，`IMAGE_OCR_ENGINE`保持未配置，未改旧账号权益。只登录/GET/退出核验图片stamp为稳定64位字符串、案例列表和当前Vue均可读取；12个业务键逐项与备份一致，仍为28单/12业务员/2反馈。证据见 `verification/image-ocr-preview-http.json`，复核命令：

```powershell
Set-Location D:\liuhecai
node tools/verification/verify-image-ocr-preview.mjs http://127.0.0.1:5180
```

该复核仅适用于备份后尚无其他合法业务写入的状态；不能为通过比对而恢复旧整库。最终隔离基础HTTP smoke为77/77，测试进程已停止，确认没有改变日常预览业务数据；日志见 `verification/image-ocr-http-regression-2026-11-26.txt`。

## 部署与剩余范围

须配套发布PHP、Vue构建和 `tools/windows-image-ocr.ps1`，完整重启Webman，不能只热更前端。发布前检查图片及快捷队列空闲并备份原图/状态；预览重启工具已增加图片活动任务检查。回退保留当前原图、OCR结果、成功任务和订单回执，不能通过删除案例恢复额度或重录。

本轮没有实现微信桌面数据库/原图采集、真实客户端/自动升级或源OCR模型；也未证明复杂手写、旋转、模糊图片及全站视觉一致性。识别后仍应核对原图与订单。全站其余缺口保留在[覆盖矩阵](./feature-coverage-matrix.md)。
