# 回归案例：实现、运行与验证

2026-11-25。先完成[编码前清单](./admin-regression-contract.md)，再接入Vue与webman。工作台覆盖原文创建、解析过程、人工预期、审核、金标、批量/整期运行、导入、去重、回收站和完整历史。当前实现运行已知的本地解析能力；源后台数据、权限政策及完整解析语法仍未实证，不能据此宣称全站等价完成。

## 页面与源证据

当前三份发布资源GET哈希与保存文件一致；14个接口helper、34个setup函数、三个组件及473条作用域CSS已归档。[字段审计](./evidence/admin-regression-fields-audit.md)记录精确UTF-16位置、请求字段和响应消费方式。[源组件本地重放](./evidence/admin-regression-offline.json)使用明确合成数据覆盖列表、详情、预期设置、回归记录、审核历史、导入六种视图，共19条GET、零页面异常、390px无页面横向溢出；外网阻断。外层通知/会员/支付请求未映射，不计为回归接口覆盖。

Vue保留主页面粘贴表单、审核分布图、折叠操作栏、期次/地区/关键字过滤、分组原单列表和20条分页。详情展示原文、来源、真实解析段与金额公式、号码、未识别范围、归一化和词元来源、详细预期及审核意见；历史和导出保留完整证据。案件金标独立于规则配置金标。桌面与手机截图、最终测试和已知限制汇总于[验证摘要](./verification/admin-regression-summary.json)。

选择字符串以源页面实际显示helper为依据：数字两位显示，如 `01、02`；生肖为 `兔肖`，尾数为 `1尾`，固定组为 `[兔肖、鼠肖]`；保持顺序和重复。源后台actual的精确串行化尚无运行样本，不将该显示格式当作源服务返回已实证。

## 功能和状态

所有接口仅独立SUPER_ADMIN可访问。创建原文最多60000字符，保持原文与换行；业务快捷入口仍限制20000字符。案例试算使用已发布规则副本及选定的年度生肖，只改变临时计算上下文，不写业务单据、钱包、生产规则或年度配置。自定义已编辑号码集合保留，未编辑默认生肖集合根据测试上下文旋转。

人工意见与详细预期可以分别保存。详细预期核对允许状态、金额是否完整、总额、已识别金额、注数、逐段地区/玩法/选择与展开/计价范围/单价/注数/金额和未识别原文；金额按分比较，数组与选择文本保留顺序、重复。只比较总额不足以通过。引用程序结果仅填入编辑草稿，需要人工逐项确认；“解析没问题”绑定当前最新运行，不自动生成预期或金标。

无预期的运行标UNREVIEWED，错误预期标FAILED，执行异常标ERROR。INCORRECT/UNCERTAIN案例在当前预期下通过后进入VERIFY，必须人工接受当前最新运行才为FIXED；旧版本、修改前结果、其他上下文不能用于验收。失败案例可保存为金标，用于后续修复验证。删除只移入回收站并取消金标，原文、运行和审计保留，恢复不会暗中恢复金标。

完整候选解释搜索仍未实现。`comparisonComplete=true`仅表示当前已支持语法中的确定性完整解析或明确拒绝词分支可进行全字段核对，scope为 `LOCAL_SUPPORTED_GRAMMAR`；其他未决或歧义分支不能PASSED，即使当前投影与预期一致。界面区分当前语法核对和完整解释搜索，所有原始解析诊断保留。

## 并发、任务和导入

所有POST带requestId，单案例审核/动作带revision，创建/导入/去重/整期提交带expectedRevision。同一管理员的同编号同请求返回原回执，不重复创建、审计或运行；同编号不同内容冲突。响应不明时重试原请求，版本冲突时保留输入并要求重新读取后主动提交。新会话不会被旧读取或写响应覆盖。

原发布组件通过长POST获取整期完整结果，本地采用明确异步扩展：POST返回持久作业回执，前端轮询 `/progress/{id}`。独立worker每0.5秒最多处理一条，在根事务锁内同时提交运行、进度和计数；GET纯读，重启继续未处理项，多worker不会重复记录。作业锁定创建时的案例/预期/上下文及发布快照；中途审核、删除、发布变化留下STALE历史，不更新当前通过状态。管理员被移除、停用、降权或改密，以及解析代码版本变化，将终止旧作业并显示FAILED原因。运行中的作业不通过页面关闭而删除。

本地限制：一次所选运行最多200条，整期最多2000条；现有全局状态锁适合此版本的有限数据量，大规模语料/并发吞吐尚未压测。全部运行和审核历史持久保留，详情界面显示最近10/20条，导出包含完整记录。数据量增长时需另行迁移独立仓储和历史分页，不能将当前实现称为无界容量系统。

迁入读取本地cc133账户订单，或用户选择的JSON文件（最多5MiB、1–200行）。来源URL只保存为元数据，绝不据此发网络请求。相同来源URL/规范账号/来源ID只迁入一次，原始record保留，全部新案例为待审核且不是金标。去重按期号、地区、来源账号/来源URL和精确原文，不跨来源合并；已有人工意见、审核、预期或金标的重复案例受保护，其他重复项软删除并记保留目标。该保护策略为本地实现，源后台精细规则未知。

## 文件和数据库

- `frontend/src/components/AdminRegressionCases.vue`、`frontend/src/domain/adminRegression.js`、`frontend/src/admin-regression.css`：页面、校验、展示与交互；AdminView按权限接入。
- `backend/app/support/AdminRegressionService.php`：读取、审核、版本/幂等、作业与worker。
- `backend/app/support/RegressionCaseParser.php`：隔离上下文、真实解析投影及逐字段预期比较。
- `ApiController.php`与`Bootstrap.php`：实际路由及独立定时worker；`QuickParser.php`/`QuickTraceService.php`增加内部原文上限参数，默认业务限制不变。
- `backend/scripts/admin-regression-smoke.php`、`verify-admin-regression-mysql.php`、`tools/verification/verify-admin-regression-http.mjs`：隔离验证。

真实持久化为既有 `app_state.state_json.regressionState`，包含全局revision、cases、jobs、receipts；cases包含原文、上下文、人工结论、详细预期、gold、删除时间、完整runs/events。根 `adminAudit` 同事务记录操作；回归状态不投影到业务订单或账务表。本轮没有新DDL，继续使用001–018迁移。MySQL通过InnoDB根行锁保证提交/回滚；JSON文件模式为开发用途，不提供数据库级崩溃保证。分模块细节见[后端实现](./admin-regression-backend-implementation.md)和[前端实现](./admin-regression-frontend-implementation.md)。

## 运行与验证

首次安装按[部署文档](./deployment.md)安装PHP/Composer、前端依赖和数据库迁移。启动：

```powershell
Set-Location D:\liuhecai\backend
php windows.php
# 另开终端
Set-Location D:\liuhecai\frontend
npm run dev -- --host 127.0.0.1
```

后台入口 `/dfh-control-75d3957c717019e8` → 回归案例。本地默认管理员 `admin@example.test` / `ChangeAdmin_12345`，部署时更换默认凭据。默认worker自动启用；`REGRESSION_WORKER_ENABLED=false`会暂停作业消费，GET不会推进作业。

```powershell
Set-Location D:\liuhecai
php backend/scripts/admin-regression-smoke.php
node tools/verification/verify-admin-regression-http.mjs
Set-Location frontend
npm test
npm run test:admin-regression
npm run build
```

HTTP验证自动启动独立8792服务并进行真实重启续跑；浏览器套件独占5174/8789，须与其他套件顺序执行。MySQL验证只允许全新本机33307 `dafuhao_regression_<唯一后缀>_validation` 数据库，不能用于现有业务库：

```powershell
Set-Location D:\liuhecai
$env:DB_DRIVER='mysql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='33307'
$env:DB_NAME='dafuhao_regression_<唯一后缀>_validation'
$env:DB_USER='<验证账号>'
$env:DB_PASSWORD='<验证密码>'
php backend/scripts/migrate.php
php backend/scripts/verify-admin-regression-mysql.php
```

实际MySQL 8.0.43独立c验证库通过40项：四处真实SQL触发器失败回滚、跨连接幂等、双进程同revision竞争、重启续跑、双worker无重复、完整运行历史和业务/身份/账务保持。初轮发现JSON关联键重排错误已修正；另一次测试fixture补齐真实持久管理员身份后，用新空库完整重跑。触发器已移除、33307正常关闭。最终详细日志保留在验证摘要，未将早期失败计为通过。

最终服务验证为121项专项加345项关联，共466项；真实HTTP37项包含进程重启续跑。浏览器专项10项及管理员12项、规则11项、快捷解析11项全部通过，共44项；完整前端单元102项、PHP语法165文件、Vite156模块构建通过。主入口550.95kB仍有既有的500kB构建提示。桌面与390px手机真实视口已目视核对，尚未完成全站像素等价验收。

## 升级与边界

PHP和前端须成套部署，升级前等待所有业务队列与回归作业空闲，备份状态，再重启webman；不重新seed。旧代码不理解回归运行身份与案例revision，不能覆盖生产状态作回退。需要停止消费时使用worker环境开关，保留作业和历史；恢复相同版本可续跑，版本变化需创建新运行。

本机日常预览已于2026-11-25升级：[前端5180](http://127.0.0.1:5180)，webman8896。前端进程18164、后端新进程20632；升级前锁读备份为 `backend/runtime/preview-before-admin-regression-20261125.json`，详见[重启记录](./verification/admin-regression-preview-restart.json)。随后只进行登录、GET与退出，核对新版本、29种玩法和100项业务快捷条件；案例库仍为0条、revision0。原28单、12业务员、2反馈及33个非认证根键逐内容一致，身份除登录活动时间外保持，见[预览验证](./verification/admin-regression-preview-http.json)。隔离验证端口5174、8789、8792、33307均已释放。

本模块没有消除完整目标的剩余缺口：源后台真实权限/数据/服务语义、完整解析规则和候选解释、支付结算、OCR/客户端、其他后台功能及全站逐页视觉等价仍需完成。
