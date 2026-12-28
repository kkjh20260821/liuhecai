# 业务员预处理规则：可观察契约与验证边界

## 2026-12-28 本地执行规则（v26）

以下为本项目现在的行为，后面的早期调查只记录当时的情况。

- 业务员预处理在换行统一后、全局别名及全角数字转换前执行。按保存顺序逐条做区分大小写的字面替换，每条只扫描一次；关闭的规则不执行。
- 局部排除按当前规则输入逐处匹配。以 `各 → 各数` 为例，填写 `数,肖,号,组,尾`，也可以填 `各数,各肖,各号,各组,各尾`。只有紧接的后缀或该处完整词受保护；`01各10 02各数20` 变为 `01各数10 02各数20`。组合计价支持 `各组`。已有配置不自动改写，旧模板若要保护 `各尾`，在局部排除中补上 `尾`。
- 整条跳过依据原始消息（统一换行后）判断，跨行有效。任一词出现就略过当前规则，其余规则按顺序执行；前序替换生成的词不触发跳过。两种排除方式互斥，支持中英文逗号，忽略两侧空白、重复与空项。只含分隔符的启用配置会提示修正。
- 只记录实际替换的命中和原文位置。微信收件、快捷预览、复核和任务处理共用后端解析；部署时同步重启 API 与任务进程。旧失败回执需预览确认，不自动重放，历史订单不修改。检查：`php backend/scripts/person-preprocess-smoke.php`。

## 早期调查（历史记录）

2026-11-24。第一轮静态读取已保存发布资源、页面记录和 preview/trace 响应；第二轮在独立登录槽中只读取得业务员列表和一个已有业务员的详情。未保存配置、未落单、未执行发布 JS、未重跑旧金标。沿用已有 REA 资源树 Evidence `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef`；以下是自定义摘录、有界检索和另行保存的 HTTP 观察，不是新的 REA 执行记录。

**结论：可以复原规则编辑、保存和读取契约，但现有证据不足以复原排除匹配算法。没有找到客户端纯预处理函数，也没有证实 preview/trace 支持请求内临时规则覆盖。第二轮所读取业务员仅有一条禁用规则，按约停止；未发送新的 preview/trace，不能推断其余业务员的规则状态。**

## 编辑与持久化契约

2026-11-25后续补查已读取当前账号列表返回的全部8位业务员详情；8位都只有同一条禁用默认规则，启用数均为0。此结论仅针对这次实际返回的8位，不包括其他身份或未来配置。新增证据 [preprocess-profiles-live-20261125.json](./evidence/preprocess-profiles-live-20261125.json) 不含姓名、邮箱、真实ID或会话；独立登录槽已注销。没有配置、任务、订单写入。此前“只读取一位”的停止条件属于当轮调查范围；现在无需重复这些详情，继续验证复杂排除需要现成的启用配置或录制样例。

系统文法中的“各数 / 每个数 / 每个号码”和全角数字另经只读preview/trace确认，已在 [数量词与全角数字模块](./quick-normalization-implementation.md) 接通。这不能证明业务员替换/局部排除/整条跳过算法。

| 项目 | 已证实行为 | 证据 |
|---|---|---|
| 字段 | enabled、sourceText、replacementText、localExclusions、wholeSkipTerms | P03 |
| 初始规则 | 默认存在一条禁用规则：各 → 各数；局部排除 数,肖,号,组；整条跳过为空 | P01 |
| 添加 / 删除 | 最多 50 条；新增规则 enabled=true，四个文本为空；删除按数组下标 splice | P02 |
| 文本提交 | 四个文本均 trim；排除项仍是一个字符串，不在客户端拆成词数组 | P03 |
| 顺序 | UI 按 N 数组顺序展示，保存使用 N.map，读取按 n.rules.map 还原；没有拖动或排序入口 | P03、P05、P06 |
| 启用校验 | 启用时原文、替换内容都必须非空，不能通过编辑器配置删除式空替换 | P04 |
| 通用校验 | 非空 source 等于 target 时拒绝；局部排除与整条跳过不能同时填写；这两项校验不受 enabled 限制 | P04 |
| 输入长度 | 原文、替换内容的 HTML maxlength=100；局部排除、整条跳过 maxlength=500 | P06 |
| 排除互斥 UI | 局部排除 trim 后非空时禁用整条跳过输入，提示“先清空局部排除”；输入局部排除不自动清空既有 skip，由保存校验拦截 | P06 |
| 已有业务员加载 | GET /api/salespersons/{id}，响应的 profile、rules、playConfigs 分别填充界面 | P05、P08 |
| 新建 / 编辑 | POST /api/salespersons；PUT /api/salespersons/{id}；编辑额外发送 expectedUpdatedAt=profile.updatedAt | P07、P08 |
| 管理员补货配置 | manager-replenishment-edit 隐藏规则区；保存只发送 wechatName、wechatId、playConfigs | P07、P09 |

源站页面明示：**“先按原文替换；局部排除只保护当前词，整条跳过只跳过当前规则；多个词用逗号分隔。”** 此文案同时存在于发布资源与既有页面记录 `docs/evidence/04-sales-add.txt`。因此可以确定“整条跳过”不是跳过全部规则或丢弃整张订单的 UI 承诺；局部排除也不是全局停止替换。（P06）

不过文案没有定义“当前词”的边界，也没有证明以下执行细节：按原文还是前一规则输出匹配、从左到右还是按长词优先、是否区分大小写、是否全局替换、正则或字面匹配、逗号是否同时支持中英文、空项去重、排除词是源词前缀/后缀/任意包含、跳过范围是完整消息还是分句、重复/重叠匹配、规则串联是否递归，以及 Unicode/空白归一化顺序。**保存数组保序不等于服务端一定按该顺序执行。**

## 是否存在不保存规则的只读预览

| 入口 | 发布代码实际传参 | 能证明什么 |
|---|---|---|
| 业务员页 preview | salespersonId、rawText、fallbackLotteryCode、autoRegionDetect | 根据业务员 ID 试算；调用点没有 rules 或临时配置字段（P10） |
| preview 包装器 Ks | 将调用对象 JSON.stringify 后整体发送 | 包装器本身不限制字段；**不证明服务端接受或执行未声明字段**（P11） |
| 普通 trace | rawText、issueNumber、defaultLotteryCode、annotations、salespersonId | 明确构造五个字段；没有规则覆盖（P12、P13） |
| trace 的 reviewTransport | 调用传入适配器的 trace(text,annotations) | 为既有审核流程切换 transport，未传本地规则编辑器状态；不是规则覆盖接口（P13） |
| AddSalesperson 的 query.preview=1 | 保存成功后原样带回 /sales 查询串 | 无论该查询值如何，gt 仍先调用 POST/PUT 保存；不能用它实现无保存规则试算（P07） |
| 管理端 parser-rules/tryout | POST /api/admin/parser-rules/tryout?sourceTable=true，body 仅 {sourceText} | UI 表示比较生产与草稿版本、仅计算不入单；请求没有业务员 ID，也没有未保存规则对象（P14、P15） |

管理员工作台的“保存草稿并试算”针对全局解析规则的已保存草稿。其编辑保存走另一组 POST/PUT `/api/admin/parser-rules/rules…` 请求，不能把此机制当作业务员局部排除规则的临时覆盖。当前账号是否可访问管理端、试算内部具体快照选择也未由本次静态文件证明。本次未调用管理端接口。

有界检索覆盖 `docs/evidence/source-assets` 的 **42 个 JS 文件，共 1,999,576 字节**。搜索 localExclusions、wholeSkipTerms、sourceText、replacementText、preprocess、预处理、局部排除、整条跳过及常见 override 字段，并追踪 AddSalesperson → salespersons API、SalesView → preview、QuickParseTracePage → trace 的绑定。localExclusions、wholeSkipTerms 的客户端读写只出现在 AddSalesperson 的表单序列化和反序列化；未发现消费它们以转换下注原文的函数。这个结论限于已保存发布资源，不能排除未保存模块或服务端实现。

## 既有响应能证明的范围

复核以下 8 个 JSON 中的 78 次观察，没有发起新请求：

| 文件（docs/evidence） | 数量 | 请求上下文 |
|---|---:|---|
| quick-preview-live-20261124.json | 1 | salespersonId=null |
| quick-preview-rules-live-20261124.json | 24 | salespersonId=null |
| quick-preview-categories-live-20261124.json | 14 | salespersonId=null |
| quick-preview-boundaries-live-20261124.json | 19 | salespersonId=null |
| quick-preview-zodiac-packages-20261124.json | 7 | salespersonId=null |
| quick-trace-live-20261124.json | 2 | salespersonId=null |
| quick-trace-boundaries-live-20261124.json | 7 | salespersonId=null |
| quick-trace-annotations-live-20261124.json | 4 | salespersonId=null |

65 次 preview 的请求都只有 salespersonId、rawText、fallbackLotteryCode、autoRegionDetect；13 次 trace 都只有 salespersonId、rawText、issueNumber、defaultLotteryCode、annotations。没有一次包含规则覆盖，也没有绑定具有已知启用预处理规则的业务员。文件名中的 rules 是已观察解析文法样例，不是业务员预处理规则样例。

preview 的 normalizedText 与 trace 的 sourceText/normalizedText/normalizationEdits 是可用于下一轮对照的输出面，但当前样例不能证明这些字段是否展示业务员替换前还是替换后文本。trace 的 ruleSetVersion=`MACAU-v76` 仅是返回的解析规则版本，不能作为业务员规则版本证据。归一化编辑也不能自动视作 localExclusions 的执行记录。

## 与本地实现的差异

本地 `backend/app/support/QuickParser.php:29` 先把 CRLF/CR 归一为 LF、trim 原文；第 32–36 行按 person.rules 数组顺序处理已启用规则。只要某条已启用规则的 localExclusions 或 wholeSkipTerms 非空，就直接抛出不支持错误，即使 sourceText 并未命中当前原文。否则使用 PHP str_replace 执行字面、区分大小写、全局替换；后一规则会读到前一规则输出。输出 preview.normalizedText 仍是替换前的 normalized 字符串。这些是**本地实现事实，不是已经证实的原站算法**。

`backend/app/support/QuickTraceService.php:71` 还有更严格的来源范围保护：已启用规则命中原文，或包含任一种排除字段，就认为替换会影响来源定位；第 86 行阻断解析，提示尚未建立替换前后范围映射。因此即使 QuickParser 可以处理一个简单替换，trace 当前也不会提供看似正确但实际错位的 sourceSpan。

本地 `PlayConfig.php:90` 已覆盖规则数量、字段文本长度、启用非空、相同文本和两类排除互斥的存储校验。这部分可由表单发布证据支持；**不能据此解除 QuickParser 对复杂排除的阻断**。纯替换的串联、重叠及 normalizedText 契约也应在新增有针对性的证据后再声称与原站一致。

## 第一轮建议与当前边界

不保存配置的下一条决定性取证是：在已登录会话中 GET `/api/salespersons`，从响应选一个当前账号可见的真实 ID，再 GET `/api/salespersons/{id}`，仅保留该对象的 rules、profile.id、profile.updatedAt；检查是否存在 enabled=true 且含 localExclusions 或 wholeSkipTerms 的规则。已有静态资源确认两个 GET 路由，无需猜测参数或枚举 ID。

若存在这样的已保存规则，可针对其**实际 sourceText 与排除词**构造一个含命中点的最小完整原文，对 `/api/bets/quick/preview` 做两次只读差分：同一 salespersonId，一次未出现排除词，一次只改变排除词是否与命中点相邻；必要时第三次将排除词移至另一行。随后对相同原文调用 trace，核对 sourceText、normalizedText、normalizationEdits、注数和金额。先确认变化真的来自预处理，再扩展到多规则串联；不要重跑旧金标。

请求形状沿用已证实包装器：

```json
{"salespersonId":"从 GET 响应取得的真实 ID","rawText":"按现有规则构造的新差分原文","fallbackLotteryCode":"MACAU","autoRegionDetect":true}
```

其中 ID 应保留源响应实际类型；trace 另用当前真实期号，并发送 defaultLotteryCode 与 annotations=[]。若所有已有规则都未启用，或者没有两种排除模式，则当前只读调查无法验证这些模式；需要取得包含已启用规则的现成配置/录制响应，或另行安排隔离环境中的写入实验。**没有证据支持直接给 preview 填入 rules、ruleOverrides 等自造字段并据成功响应认定覆盖生效。**

## 第二轮：已完成最小只读取证

脱敏证据：[preprocess-runtime-20261124.json](./evidence/preprocess-runtime-20261124.json)。采集时间为 2026-11-24 22:06:59–22:07:04（Asia/Shanghai）；文件 SHA-256 为 `1db285091a462887075449ea255e154621f3dc61b5a34f065a3a92498fc71268`。

1. 使用仅传给临时进程的凭据建立随机独立 X-DFH-Account-Slot；未复用浏览器的登录槽。临时取证脚本结束后删除，凭据不在脚本或证据文件内。
2. GET `/api/salespersons` 返回 HTTP 200、业务 code `"0"`，列表共 8 条。列表只提供 id/name/email/status/accountType/shareRate/rebateEnabled，没有规则字段或启用规则提示；证据仅保留字段名及数量，不保存姓名、邮箱、真实 ID。
3. 选择列表第 1 个符合普通、可用业务员条件的对象，只对这一个真实 ID 请求详情。GET 返回 HTTP 200、code `"0"`，规则如下。真实 ID 在证据中替换为 `selected-person`，原 ID 类型为 number。

   ```json
   [{"enabled":false,"sourceText":"各","replacementText":"各数","localExclusions":"数,肖,号,组","wholeSkipTerms":null}]
   ```

4. enabledRuleCount=0，按本轮“只取一个详情、无启用规则则停止”的范围结束。**本轮没有调用 preview、trace、任务、订单或配置写入端点。** 其余 7 位业务员未读取详情，不能把这一结果写成全账号没有启用规则。
5. finally 注销该独立登录槽；注销返回 HTTP 200、code `"0"`。证据中没有凭据、Cookie、登录槽值、姓名、邮箱或真实业务员 ID。

新增证实的读取边界：服务端未填写的 wholeSkipTerms 可以返回 null；发布表单用 `e.wholeSkipTerms??''` 转为空输入，因此读接口适配应保留这种兼容。已有默认局部排除文本确实可以被持久化在 disabled 规则上，但禁用状态不能用来推断该规则运行效果。此轮没有足够新证据解除本地复杂排除阻断，也没有证实纯替换或范围映射算法。

若继续研究，下一项需要的是**已知启用排除规则的现成业务员配置或录制响应**；本轮已经按指定停止条件结束，不扩展查询其他详情，不为制造样例启用或修改规则。

## 精确来源摘录

下面区间为零起算 UTF-16 code unit，右端不含末位。代码片段均与原文件 String.slice 校验一致；仅解析文本，不执行发布模块。

<!-- PREPROCESS-EVIDENCE -->

| 简称 | 发布文件 | SHA-256 |
|---|---|---|
| A | AddSalespersonView-BbjEkgmm.js | 862ec2ab1e83274e69b81f974935bf2f59d5abdb8ab2ac7d94d8f7d1d504af27 |
| P | salespersons-4D1yhCFt.js | d9a05c4ac91b596b1ef7aa07a2c71aadd951bd3c886eee0a34a72f56b3efac00 |
| I | index-DjsMS4mC.js | ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b |
| S | SalesView-C6eaJyV4.js | f2070304e7370c49e6f7ab71e79f3a033ce1fa612859f07ca479484dc196ed4c |
| T | QuickParseTracePage-5n2w14q8.js | 30b4b2d889e8afb381f28ae5e0469a26aabba426eb84f978e7b44c7961348ba7 |
| D | AdminDashboardView-DsqiYWN1.js | 74824dd85b2ba1aec2679a95e15604c41dd7002166ebc29bec6a3d349b933821 |

### P01 禁用的默认示例

A `[6779,7082)`

```js
function dt(){Object.assign(M,{name:``,email:``,password:``,accountType:`NORMAL`,share:``,wechatName:``,wechatId:``,recordSelf:!0,remark:``}),N.splice(0,N.length,{enabled:!1,source:`各`,target:`各数`,exclude:`数,肖,号,组`,skip:``}),P.value=``,F.value=!1,k.value=``,Object.keys(j).forEach(e=>delete j[e]),Z(ut)}
```

### P02 规则数量上限、新增及删除

A `[5269,5521)`

```js
function st(){if(N.length>=50){G(`error`,`预处理规则最多添加50条`);return}N.push({enabled:!0,source:``,target:``,exclude:``,skip:``})}function ct(e){N.splice(e,1),Object.keys(j).filter(e=>e.startsWith(`rule.`)).forEach(e=>delete j[e])}function K(e){delete j[e]}f
```

### P03 保存字段和数组顺序

A `[5876,6345)`

```js
function lt(){return{name:M.name.trim(),email:M.email.trim(),password:M.password,accountType:M.accountType,shareRate:M.accountType===`NORMAL`?X(M.share):null,rebateEnabled:!F.value,wechatName:M.wechatName.trim(),wechatId:M.wechatId.trim(),recordSelfMessage:M.recordSelf,remark:M.remark.trim(),rules:N.map(e=>({enabled:e.enabled,sourceText:e.source.trim(),replacementText:e.target.trim(),localExclusions:e.exclude.trim(),wholeSkipTerms:e.skip.trim()})),playConfigs:Y()}}
```

### P04 规则保存前校验

A `[8775,9136)`

```js
C.value||N.forEach((e,t)=>{let n=String(e.source??``).trim(),r=String(e.target??``).trim(),i=String(e.exclude??``).trim(),a=String(e.skip??``).trim();e.enabled&&!n&&(j[`rule.${t}.source`]=`启用的规则必须填写原文和替换内容`),e.enabled&&!r&&(j[`rule.${t}.target`]=`启用的规则必须填写原文和替换内容`),n&&n===r&&(j[`rule.${t}.target`]=`原文和替换内容不能相同`),i&&a&&(j[`rule.${t}.mode`]=`局部排除和整条跳过不能同时填写`)})
```

### P05 读取规则并还原编辑器

A `[7810,7981)`

```js
N.splice(0,N.length,...n.rules.map(e=>({enabled:e.enabled,source:e.sourceText??``,target:e.replacementText??``,exclude:e.localExclusions??``,skip:e.wholeSkipTerms??``}))),
```

### P06 规则说明、输入限制与互斥 UI

A `[13874,15379)`

```js
C.value?c(``,!0):(n(),m(`section`,ke,[p(`header`,null,[i[27]||=p(`div`,null,[p(`h4`,null,`预处理规则（可选）`),p(`p`,null,`先按原文替换；局部排除只保护当前词，整条跳过只跳过当前规则；多个词用逗号分隔。`)],-1),p(`button`,{type:`button`,onClick:st},`添加规则`)]),i[29]||=p(`div`,{class:`rule-head`},[p(`span`,null,`启用`),p(`span`,null,`原文`),p(`span`,null,`替换为`),p(`span`,null,`局部排除`),p(`span`,null,`整条跳过`),p(`span`)],-1),(n(!0),m(f,null,e(N,(e,t)=>(n(),m(`div`,{key:t,class:`rule-row`},[p(`button`,{type:`button`,class:h([`switch`,{on:e.enabled}]),role:`switch`,"aria-checked":e.enabled,onClick:n=>{e.enabled=!e.enabled,q(t)}},[...i[28]||=[p(`i`,null,null,-1)]],10,Ae),r(p(`input`,{"onUpdate:modelValue":t=>e.source=t,class:h({invalid:j[`rule.${t}.source`]}),maxlength:`100`,placeholder:`各`,onInput:e=>q(t)},null,42,je),[[_,e.source]]),r(p(`input`,{"onUpdate:modelValue":t=>e.target=t,class:h({invalid:j[`rule.${t}.target`]}),maxlength:`100`,placeholder:`各数`,onInput:e=>q(t)},null,42,Me),[[_,e.target]]),r(p(`input`,{"onUpdate:modelValue":t=>e.exclude=t,class:h({invalid:j[`rule.${t}.mode`]}),maxlength:`500`,placeholder:`数，肖`,onInput:e=>q(t)},null,42,Ne),[[_,e.exclude]]),r(p(`input`,{"onUpdate:modelValue":t=>e.skip=t,class:h({invalid:j[`rule.${t}.mode`]}),maxlength:`500`,disabled:!!String(e.exclude??``).trim(),placeholder:String(e.exclude??``).trim()?`先清空局部排除`:`平`,onInput:e=>q(t)},null,42,Pe),[[_,e.skip]]),p(`button`,{class:`delete-rule`,type:`button`,"aria-label":`删除规则`,onClick:e=>ct(t)},`×`,8,Fe),J(t)?(n(),m(`p`,Ie,o(J(t)),1)):c(``,!0)]))),128))])),
```

### P07 保存函数、版本字段与 preview 查询串

A `[9910,10478)`

```js
async function gt(){if(!(E.value||D.value)){if(!pt()){G(`error`,`请检查标红的输入内容`),await ht();return}E.value=!0;try{if(C.value)await oe({wechatName:M.wechatName.trim(),wechatId:M.wechatId.trim(),playConfigs:Y()});else{let e=lt();if(w.value===null)await de(e);else{if(!k.value)throw Error(`业务员资料尚未加载完成`);await ce(w.value,{...e,expectedUpdatedAt:k.value})}}await ie(!0),G(`success`,C.value?`管理员补货配置保存成功`:T.value?`业务员修改成功`:`业务员创建成功`),setTimeout(()=>S.push({path:`/sales`,query:y.query.preview===`1`?{preview:`1`}:{}}),500)}catch(e){G(`error`,$(e,`保存失败`))}finally{E.value=!1}}}
```

### P08 业务员 API 模块

P `[0,819)`

```js
import{l as e}from"./auth-BVc-Uzok.js";function t(t=``){let n=t?`?keyword=${encodeURIComponent(t)}`:``;return e(`/api/salespersons${n}`)}function n(t){return e(`/api/salespersons/${t}`)}function r(t){return e(`/api/salespersons`,{method:`POST`,body:JSON.stringify(t)})}function i(t,n){return e(`/api/salespersons/${t}`,{method:`PUT`,body:JSON.stringify(n)})}function a(t){return e(`/api/salespersons/${t}`,{method:`DELETE`})}function o(){return e(`/api/salespersons/template/current`)}function s(){return e(`/api/salespersons/template/current`,{method:`DELETE`})}function c(){return e(`/api/salespersons/manager-replenishment/current`)}function l(t){return e(`/api/salespersons/manager-replenishment/current`,{method:`PUT`,body:JSON.stringify(t)})}export{o as a,l as c,c as i,i as l,s as n,n as o,a as r,t as s,r as t};
```

### P09 管理员配置路由标记

A `[1784,1831)`

```js
C=u(()=>y.name===`manager-replenishment-edit`),
```

### P10 主输入 preview 参数

S `[73956,74065)`

```js
d=await ce({salespersonId:Y.value?.id??null,rawText:n,fallbackLotteryCode:W.value,autoRegionDetect:yn.value})
```

### P11 preview 包装器为对象透传

I `[81842,81952)`

```js
function Ks(e,t){return Rs(t=>d(`/api/bets/quick/preview`,{signal:t,method:`POST`,body:JSON.stringify(e)}),t)}
```

### P12 trace 包装器封闭字段

I `[81952,82147)`

```js
function qs(e,t,n,r=[],i=null){return Rs(a=>d(`/api/bets/quick/trace`,{signal:a,method:`POST`,body:JSON.stringify({rawText:e,issueNumber:t,defaultLotteryCode:n,annotations:r,salespersonId:i})}))}
```

### P13 trace 读取输入与可选审核适配器

T `[7864,8501)`

```js
async function V(){if(P.value||D.value||!M.value.trim()||!L.value)return;let e=M.value,t=[...S.value],n=A.value;P.value=!0,F.value=``;try{let r=await(_.reviewTransport?_.reviewTransport.trace(e,t):te(e,_.issueNumber,_.defaultLotteryCode,t,_.salespersonId??null));return e!==M.value||n!==A.value?void 0:(N.value=r,k.value=n,!t.length&&!_.replaceMode&&(C.value=(r.parseResult.unresolvedBlocks||[]).filter(e=>e.reason===`UNCLASSIFIED_BOUNDARY_TEXT`).map(e=>({start:e.sourceSpan.start,end:e.sourceSpan.end,text:G(e.sourceSpan)}))),!0)}catch(e){N.value=null,k.value=``,F.value=e instanceof Error?e.message:`解析失败，请检查服务状态。`}finally{P.value=!1}}
```

### P14 管理员试算包装器

D `[242644,243073)`

```js
async function q_(e){let t=await Q(`/api/admin/parser-rules/tryout?sourceTable=true`,{method:`POST`,body:JSON.stringify({sourceText:e})}),n=t.sourceTextTable;if(n){let e=t=>{if(!t||typeof t!=`object`)return;let r=t;if(typeof r.sourceText==`number`){let e=n[r.sourceText];if(typeof e!=`string`)throw Error(`解析结果原文索引无效`);r.sourceText=e}Object.values(r).forEach(e)};e(t.oldVersion),e(t.newVersion),delete t.sourceTextTable}return t}
```

### P15 管理员规则保存与只传原文试算

D `[254458,254747)`

```js
async function Ae(){if(d.value){y.value=!0,b.value=``;try{d.value.id?await K_(d.value.id,ke()):await G_(ke()),d.value=null,await ve()}catch(e){We(e)}finally{y.value=!1}}}async function je(){L.value=!0,b.value=``,te.value=``;try{z.value=await q_(I.value)}catch(e){We(e)}finally{L.value=!1}}
```
