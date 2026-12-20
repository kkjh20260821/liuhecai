# 玩法配置、模板与预处理契约

调查日期：2026-11-24。本次只读取已保存的源站资源与页面证据，没有请求源站、保存配置、提交订单或执行结算。下文用于 Vue/webman 重建；“静态契约”指发布前端实际构造或读取的字段，不代表已取得原服务端实现或完整响应。

复用 REA Evidence `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef` 的资源集，不重复全量分析。关联文档：[页面清单](./site-inventory.md)、[手动录单契约](./manual-order-contract.md)、[静态分析](./static-analysis.md)。

## 1. 来源与偏移约定

下面简称对应 `docs/evidence/source-assets/` 内文件。所有偏移均为从 0 起算的 **UTF-16 code unit**，范围结束位置不包含在内；不是 UTF-8 字节偏移。通过 Babel AST 定位，未加载执行目标模块。四个文件的实际 SHA-256 与下载清单一致。

| 简称 | 文件 | 字节数 | SHA-256 |
|---|---|---:|---|
| A | `AddSalespersonView-BbjEkgmm.js` | 20827 | `862ec2ab1e83274e69b81f974935bf2f59d5abdb8ab2ac7d94d8f7d1d504af27` |
| S | `SalesView-C6eaJyV4.js` | 167049 | `f2070304e7370c49e6f7ab71e79f3a033ce1fa612859f07ca479484dc196ed4c` |
| P | `salespersons-4D1yhCFt.js` | 819 | `d9a05c4ac91b596b1ef7aa07a2c71aadd951bd3c886eee0a34a72f56b3efac00` |
| I | `index-DjsMS4mC.js` | 100629 | `ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b` |

原始下载记录：[source-assets-manifest.json](./evidence/source-assets-manifest.json)。

## 2. 29 玩法与静态初始参数

以下数值仅是 A `z`@2499–3887 的初始化值，**不能当作当前账号、当前模板或全站统一参数**。A `B`@3888、`V`@4004 默认 `allowed:true`；A `ft`@7082 在加载模板或已保存配置后覆盖初始值。标签到代码映射另由 S `mu`@95508–96017 确认。

表中返水单位为百分数，`8` 表示 `8%`。`—` 表示不存在该 UI 变体。二中特和三中二各只有一个返水输入，提交时复制给 A、B 两个变体。

| 录单标签 | playCode | 赔率 A | 赔率 B | UI 返水 A | UI 返水 B |
|---|---|---:|---:|---:|---:|
| 特码 | `TE_MA` | 47 | — | 4 | — |
| 平码 | `PING_MA` | 7 | — | 8 | — |
| 平特尾 | `PING_TE_WEI` | 1.8 | 2 | 3 | 5 |
| 平特肖 | `PING_TE_XIAO` | 2 | 1.8 | 6 | 3 |
| 三中三 | `SAN_ZHONG_SAN` | 600 | — | 8 | — |
| 三中二 | `SAN_ZHONG_ER` | 20 | 100 | 8（共享） | — |
| 二全中（配置页：二中二） | `ER_ZHONG_ER` | 60 | — | 8 | — |
| 特串 | `TE_CHUAN` | 100 | — | 8 | — |
| 二中特 | `ER_ZHONG_TE` | 100 | 20 | 8（共享） | — |
| 四不中 | `BU_ZHONG_4` | 1.8 | — | 8 | — |
| 五不中 | `BU_ZHONG_5` | 2 | — | 8 | — |
| 六不中 | `BU_ZHONG_6` | 2.5 | — | 8 | — |
| 七不中 | `BU_ZHONG_7` | 3 | — | 8 | — |
| 八不中 | `BU_ZHONG_8` | 3.5 | — | 8 | — |
| 九不中 | `BU_ZHONG_9` | 4 | — | 8 | — |
| 十不中 | `BU_ZHONG_10` | 5 | — | 8 | — |
| 十一不中 | `BU_ZHONG_11` | 5.5 | — | 8 | — |
| 十二不中 | `BU_ZHONG_12` | 7 | — | 8 | — |
| 十三不中 | `BU_ZHONG_13` | 8.5 | — | 8 | — |
| 十四不中 | `BU_ZHONG_14` | 10.5 | — | 8 | — |
| 十五不中 | `BU_ZHONG_15` | 13 | — | 8 | — |
| 二肖连 | `XIAO_LIAN_2` | 4 | 3.5 | 8 | 8 |
| 三肖连 | `XIAO_LIAN_3` | 10 | 9 | 8 | 8 |
| 四肖连 | `XIAO_LIAN_4` | 30 | 28 | 8 | 8 |
| 五肖连 | `XIAO_LIAN_5` | 100 | 90 | 8 | 8 |
| 二尾连 | `WEI_LIAN_2` | 3 | 3 | 8 | 8 |
| 三尾连 | `WEI_LIAN_3` | 7 | 7 | 8 | 8 |
| 四尾连 | `WEI_LIAN_4` | 16 | 16 | 8 | 8 |
| 五尾连 | `WEI_LIAN_5` | 47 | 47 | 8 | 8 |

配置页分五组排列：不中组 → 尾数连组 → 连码 → 连肖组 → 其他玩法。连码组顺序为二中特、二中二、特串、三中三、三中二；其他组为平特尾、平特肖、平码、特码。录单页面的八大类及上述表格顺序不能直接替代配置页顺序。

## 3. A/B 变体模型、允许开关及返水开关

A `Y`@5702–5876 将每个玩法展开为扁平数组。29 玩法共 **41 条变体配置**，不是每个玩法固定两条：

```ts
type PlayConfig = {
  playCode: string
  variantCode: 'A' | 'B'
  allowed: boolean
  odds: number | null
  rebateRate: number | null
}
```

每个 UI 行只有一个 `allowed`，展开后复制到该玩法所有变体；A `W`@4163 实现全部允许/禁用。A `X`@6345 将空串转换为 `null`，其余值转换为 `Number`，不能把空赔率自动变成 0。`rebateRate` 来自 `refunds[index] ?? refunds[0] ?? ''`，因此二中特/三中二共享返水会在请求中分别写到 A 和 B。

A `Z`@6415–6768 按 `playCode:variantCode` 回填。未返回的变体保持当前值；每个返回变体都会赋值同一行的 `allowed`，若 A/B 不一致，后处理的 B 会覆盖 A。三中二的 B 不回填返水；二中特的 B 会覆盖其唯一返水框。重建服务端应保持同一玩法允许值一致、共享返水一致；这是避免前端歧义的实施约束，未证明原服务端如何处理冲突配置。

`F=true` 表示“一键关闭返水”；保存为 `rebateEnabled:false`，不会删除或清零已输入的返水值（A `lt`@5876）。页面禁用返水框及“补全”，`pt` 不校验返水范围；说明文案称“所有投注都不计算退水，统计与导出也不显示退水”。S `al`@87178 实际以选中业务员的 `rebateEnabled !== false` 决定显示，`tl`@86702 与导出代码使用该开关。没有源站订单/结算响应可证实资金层效果。

## 4. 页面流程与接口

| 页面/流程 | 路由与行为 | 发布前端来源 |
|---|---|---|
| 新建业务员 | `/sales/add`；默认 NORMAL；类型可改 ADMIN_REPLENISHMENT，同时清空占成 | A `C/w/T`@1784–1956；渲染@10532 起 |
| 编辑已有业务员 | `/sales/add?edit=<数字>`；读取资料、规则、玩法，隐藏类型选择 | A `w`@1831；`ft`@7082 |
| 当前管理员补货配置 | `/sales/manager-replenishment/edit`；依据路由 name 单独分支，只显示微信字段与玩法配置 | A `C`@1784；`ft`@7082；`gt`@9910 |

新建的 `ADMIN_REPLENISHMENT` 仍通过业务员新增接口创建记录；它与“当前管理员补货配置”不是同一保存流程。前者存在业务员记录 ID；后者录单时使用 `salespersonId:null`，见手动录单契约。

当前发布页面没有邮箱和密码输入控件。新建时 A `at`@4965 自动生成八位数字 `@qq.com` 邮箱，`ot`@5082 生成 12 字符密码；编辑使用读取的邮箱，密码置空。这些字段存在于请求和校验中，但不能据此增加原界面没有的表单项。现有 [04](./evidence/04-sales-add.txt)、[29](./evidence/29-sales-edit.txt) DOM 也未显示邮箱/密码输入。

| HTTP / 路径 | 请求/前端读取结果 | 来源 |
|---|---|---|
| GET `/api/salespersons[?keyword=…]` | 关键字 URL 编码 | P `t`@39 |
| GET `/api/salespersons/{id}` | `{profile,rules,playConfigs}`；读取 profile.updatedAt | P `n`@137；A `ft`@7082 |
| POST `/api/salespersons` | 下方完整新增体 | P `r`@186；A `lt`@5876 |
| PUT `/api/salespersons/{id}` | 完整体加 `expectedUpdatedAt` | P `i`@269；A `gt`@9910 |
| DELETE `/api/salespersons/{id}` | 包装器存在；本次未删除记录 | P `a`@358 |
| GET `/api/salespersons/template/current` | 直接使用返回的 `PlayConfig[]` | P `o`@425；A `rt`@4555 |
| DELETE `/api/salespersons/template/current` | 成功后清空页面赔率/返水；保留 allowed 等其他字段 | P `s`@485；A `it`@4752 |
| GET `/api/salespersons/manager-replenishment/current` | 读取 `wechatName,wechatId,playConfigs` | P `c`@563；A `ft`@7082 |
| PUT `/api/salespersons/manager-replenishment/current` | `{wechatName,wechatId,playConfigs}` | P `l`@636；A `gt`@9910 |

公共包装器使用 `{code:'0',data:...}` 成功封装，返回解包后的 data；见静态分析。上表是客户端调用契约，没有获取这些写接口的完整成功/错误响应。

新增体、编辑体公共部分（A `lt`@5876–6345）：

```ts
{
  name, email, password,
  accountType,                         // NORMAL / ADMIN_REPLENISHMENT
  shareRate,                           // NORMAL: number|null；其他: null
  rebateEnabled,
  wechatName, wechatId,
  recordSelfMessage,
  remark,
  rules: [{
    enabled, sourceText, replacementText,
    localExclusions, wholeSkipTerms
  }],
  playConfigs: PlayConfig[]
}
```

多数文本保存前 trim，密码不 trim。普通业务员默认 `recordSelfMessage:true`、`rebateEnabled:true`。编辑读取 `profile.name,email,accountType,shareRate,wechatName,wechatId,recordSelfMessage,remark,rebateEnabled,updatedAt`，并把原 `updatedAt` 原样作为 `expectedUpdatedAt`；缺少此值时前端拒绝保存。未观察到该业务员保存请求使用整数 `version`。管理员专用 PUT 不携带 `expectedUpdatedAt`。

## 5. 模板应用与覆盖顺序

A `dt`@6779 先恢复静态初始状态，A `ft`@7082 随后加载对应实例：

1. 新增：生成内部邮箱/密码，然后 GET 当前模板；非空数组经 `Z` 覆盖初始参数。
2. 编辑：GET 指定业务员；使用 profile、rules、playConfigs。
3. 当前管理员：GET 管理员专用配置；使用其微信字段与 playConfigs。

“应用模板”再次 GET 当前模板，空数组提示“当前没有可应用的玩法模板”。“清除模板”会调用 DELETE，不是单纯本地重置；成功后仅清空当前表单的赔率和返水。

页面说明称填写赔率/返水会保存为模板，后续自动填充；本次定位的模块没有单独模板 POST/PUT。新增/编辑保存是否同时更新模板，以及更新范围、事务与失败行为，尚无写接口运行证据。不要把自拟 `/template/save` 当成原站已确认端点。

## 6. 预处理规则及表单校验

默认规则（A `N`@2278、`dt`@6779）：

```json
{"enabled":false,"sourceText":"各","replacementText":"各数","localExclusions":"数,肖,号,组","wholeSkipTerms":""}
```

新增规则默认启用，其余四字段为空。最多 50 条，超过提示“预处理规则最多添加50条”（A `st`@5269）；删除按数组下标移除并清除规则错误（`ct`@5393）。保存保持数组顺序，但未取得服务端执行顺序的独立证明。

页面文案为“先按原文替换；局部排除只保护当前词，整条跳过只跳过当前规则；多个词用逗号分隔”（渲染文字@13995）。这描述预期语义；没有完整解析器证据，不能推定正则/字面匹配、分词、大小写、递归替换或中文逗号归一化规则。

source/target 输入 `maxlength=100`；exclude/skip 为 500。局部排除非空时，**只禁用整条跳过输入框**，并提示“先清空局部排除”；未看到反向禁用局部排除。保存校验仍禁止两者同时填写（渲染@14400–15365；A `pt`@8091）。

| 字段 | 发布前端校验 |
|---|---|
| 姓名 | trim 后必填，最多 64 字符；管理员专用配置跳过 |
| 邮箱 | `^[0-9]{6,9}@qq\.com$`；管理员专用配置跳过 |
| 密码 | 新增必填；编辑空值允许；非空至少 6 字符且 UTF-8 最多 72 字节 |
| 占成 | NORMAL 才校验；空值允许，否则 0–100，最多 3 位小数 |
| 微信名字/ID | 最多 128 字符 |
| 备注 | 非管理员专用配置最多 500 字符 |
| 规则 source/target | 启用规则时两者必填；非空 source 与 target 相同时拒绝，即使规则未启用 |
| 规则 exclude/skip | 两者不能同时非空，即使规则未启用 |
| odds | 空值允许；否则 >0、≤99999999.9999、最多 4 位小数 |
| rebateRate | 未关闭返水时校验；空值允许，否则 0–100、最多 3 位小数 |

依据 A `pt`@8091–9471、`mt`@9471、`Q`@9549–9749。数值字符串接受 `^-?\d+(\.\d+)?$`，不接受指数形式或末尾小数点；范围再排除负数。`nt`@4205 的“补全返水”先检查非空、有限数、0–100，再填入所有返水框；最终保存仍走最多三位小数校验。服务端需要独立验证，不可仅依赖输入控件。

## 7. 录单 play-context 的最小响应契约

I `Zs`@82583–82745：`GET /api/bets/play-context?playCode=...`；仅当业务员非 null 时添加 `salespersonId`。S `vu`@96063–96397 清空旧 K，abort 旧请求，用递增序列防止较慢的旧响应覆盖新选择。

发布前端明确读取的字段：

| 字段 | 用途/边界 | 来源 |
|---|---|---|
| `allowed` | 严格等于 false 时禁止该玩法；组合确认要求已加载 K | S `Fd`@106942；`Lr`@72137 |
| `oddsA` | 单变体及 A 赔率 | S `df`@112087；`Qd`@109135 |
| `oddsB` | null/未定义时按单赔率显示；非空显示 A/B | 同上 |
| `rebateRate` | A/单返水；**字段名不是 rebateRateA** | S `tl`@86702；`nl`@86878 |
| `rebateRateB` | 非空且数值与 rebateRate 不同才显示双返水 | 同上 |
| `shareRate` | 占成；null/未定义显示“—” | S `rl`@87028；`df`@112087 |

这是满足当前页面读取的最小字段集，不是完整源站 DTO。尚无响应抓包证明额外字段。这里未发现 play-context 版本字段；业务员编辑 `updatedAt`、快捷条件 `ruleSetVersion`、任务状态 `updatedAt` 不应混为该响应的版本。

I `Xs`@82489 存在 `/api/bets/tema/context[?salespersonId=...]` 专用包装器，但现有 SalesView 的实际直接调用链为 `vu → je → Zs`。不能仅凭专用包装器存在就替换当前请求路径。

### A/B 在界面上的判定

| 玩法 | 发布前端显示的 B 条件 | 依据 |
|---|---|---|
| 平特尾 | 选择 `0尾` | S `il`@87068 |
| 平特肖 | 选择当前配置的本年生肖 | S `il`@87068 |
| 尾数连 | 当前组合包含 `0尾` | S `Qd`@109135 |
| 生肖连 | 当前组合包含本年生肖 | S `Qd`@109135 |
| 三中二 / 二中特 | 预览标记“A/B 开奖判定”；三中二配置页 B 注释“全中三个” | S `Qd`@109135；A `R`@2375 |

这些是界面/预览分支，**不是已经验证的中奖结算公式**。尤其二中特不能凭 A/B 数值猜测中正码/中特码的结算含义。

本年生肖由期号前四位年份查询生肖字典，`groups` 按 `groupNo` 排序后取首组；必须有 12 组（S `xu`@96457）。`Cr`@71088 还含年份推算 fallback，但生肖连提交会刷新并在配置错误时阻止。不要把 2026 年观察到的生肖映射永久写死。

## 8. 已保存页面证据与差异

| 证据 | 当时页面显示 | 可证明范围 |
|---|---|---|
| [04 新增](./evidence/04-sales-add.txt) | 特码 45/8%；三中三 600/10%；二中特 55/25、返水 10% | 新增实例展示值明显不同于静态初始值；不是全站默认 |
| [29 编辑](./evidence/29-sales-edit.txt) | 以上几项同为 45/8%、600/10%、55/25/10% | 某一编辑记录展示值，不能推出其他业务员配置 |
| [30 管理员配置](./evidence/30-manager-replenishment-edit.txt) | 特码 47/4%；三中三 600/8% | 该配置表单截图时的值 |
| [57 普通组合](./evidence/57-lianma-normal-preview.txt)、[60 拖头](./evidence/60-lianma-draghead-valid.txt) | 管理员录单三中三 600/6%，占成 0% | 对应录单上下文的展示值 |
| [64 四不中普通](./evidence/64-buzhong-normal-confirmation.txt)、[65 拖头](./evidence/65-buzhong-drag-confirmation.txt) | 赔率 1.8、返水 6%、占成 0%；确认前预览 | 预览显示与组合选择行为，没有确认提交 |

30 的三中三 8% 与后续录单上下文 6% 存在差异；这些保存材料不足以证明差异来自异步加载、配置变更或服务端上下文规则。应保留两份观测，不以初始化值覆盖运行证据，也不把 6%/8% 任一值推广为永久统一配置。

## 9. 实施约束与未确认范围

- 请求发送代码 `TE_MA`、`ER_ZHONG_ER` 等，不能发送中文标签；当前管理员 ID 为 null；尾数选择传 `"0尾"` 等字符串。手动提交不带客户端赔率、返水、占成，详细请求见手动录单契约。
- 重建存储可按“归属对象、playCode、variantCode”做唯一键，独立保存 allowed/odds/rebateRate；模板与实例配置分别管理。该建议是重建设计，不是原站数据库表结构。
- profile.updatedAt 应原样读写进行编辑并发控制；具体冲突状态码、服务器时间精度和事务策略尚未实测。
- 规则字段、版本、模板覆盖可以按上述契约实现；模板保存副作用、共享返水冲突策略、原文预处理精确算法、29 玩法中奖/舍入/资金结算仍需独立样例或运行证据。
- 现有资料不能证明任何真实写入、模板删除、订单结算或历史订单参数快照行为。本次没有进行这些操作。

## 10. 离线复核

在仓库根目录运行以下只读 PowerShell 命令，检查本次四个源文件与下载清单：

```powershell
Set-Location D:\liuhecai
$playSources = 'AddSalespersonView-BbjEkgmm.js','SalesView-C6eaJyV4.js',
  'salespersons-4D1yhCFt.js','index-DjsMS4mC.js'
$playManifest = Get-Content docs/evidence/source-assets-manifest.json -Raw -Encoding utf8 | ConvertFrom-Json
foreach ($playFile in $playSources) {
  $playEntry = $playManifest | Where-Object { $_.file.EndsWith('/' + $playFile) }
  $playHash = (Get-FileHash -LiteralPath $playEntry.file -Algorithm SHA256).Hash.ToLowerInvariant()
  if ($playHash -ne $playEntry.sha256) { throw "Hash mismatch: $playFile" }
  Write-Output "$playFile OK"
}
```

精确定位示例（Node 的 `slice` 与本文 UTF-16 偏移单位一致）：

```powershell
node -e 'const fs=require("node:fs");const s=fs.readFileSync("docs/evidence/source-assets/AddSalespersonView-BbjEkgmm.js","utf8");console.log(s.slice(5702,5876));console.log(s.slice(9910,10478));'
node -e 'const fs=require("node:fs");const s=fs.readFileSync("docs/evidence/source-assets/SalesView-C6eaJyV4.js","utf8");console.log(s.slice(86702,87068));console.log(s.slice(96063,96397));'
```

上述检查只验证资料来源与引用，不替代重建站接口测试或原站业务验收。
