# 业务员页“过程”入口与嵌入布局

更新：2026-11-24。只核对已保存发布文件，未运行目标代码、未访问源站、未改应用代码。以下是静态可达关系与 CSS，不代替源站非空订单弹层的运行截图。通用请求契约沿用 [快捷解析契约](./quick-parse-contract.md)，不重复提取原有 51 条。

**本地“过程”入口应为当前 SalesView 上的弹层，不应跳转为独立路由。** 普通文本订单点击“过程”调用 Lu(row)，唯一赋值为 Tu={row,edit:false}；Tu 非空时挂载 QuickParseTraceModal，Vue Teleport 到 body，关闭清空 Tu。对应点击路径没有 router.push/replace。I 路由声明范围 [91447,94385) 未出现快捷解析页路由；该负面结果仅限所检索发布路由表。

R 的 [23137,23170) 定义 Hn={name:Teleport,__isTeleport:true…}，[25704,25709) 为 Gn=Hn，[64159,64166) 为 Gn as i；S 从 R 导入 i as x，故 v(x,{to:body}) 的组件身份明确。

## 开关及可达性

| 参数 | SalesView “过程”实际值 | 结果 |
|---|---|---|
| edit | false | 只读核对，不能确认或替换订单 |
| autoAnalyze | true | 7 位期号有效且原文非空时自动试算 |
| embedded | true | 空字符串传入 Boolean prop，按 Vue 语义为 true；不是默认 false |
| showClauseSource | 未传，默认 false | 嵌入卡片不逐段显示“原文片段” |
| showResults | 未传，默认 true | 显示解析结果 |
| canConfirm | edit && status===ERROR，因此 false | 无“重新解析入库”按钮 |
| replaceMode | edit && status!==ERROR，因此 false | 不替换原订单 |
| saveOnAnalyze | 未传，默认 false | “开始解析/重新解析”仅试算 |

组件保留 edit:true 的能力：ERROR 单走 canConfirm，其他状态走 replaceMode。但检索 S 的全部 Tu.value 引用，只找到 Lu 中 edit:false 的赋值，没有可达的 edit:true 入口。**不能因组件支持而认定列表“过程”可以编辑入库。** 当前列表“修改原文”调用 Ku(row) → Ou → OrderTextDialog，标题“新解析器重解析”，通过 save-modification 保存；它与只读过程弹层分开。

例外：status=ERROR 且 errorCode 包含 QUICK_IMAGE_ 的行经 Fu 判定，Lu 改调 Bu，转图片核对分支；本文件不把图片分支混入文本 trace。

## 实际可见结构

1. 弹层头部：“解析过程”；“订单 #ID · 当前规则核对”；彩种、期号、业务员、原金额、状态；右上关闭按钮。原订单 ERROR 时另显示“原订单错误”及 errorMessage。
2. 内容第一部分：“第 1 步 / 读取原文”，标签“可修改后重算 · 不入库”；4 行原文编辑器、字数、说明、按钮“恢复订单原文”“开始解析/重新解析”。只读是禁止写入订单，并非禁止编辑试算文本。
3. 第二部分：“第 2 步 / 拆分并识别”；按段列玩法、地区、计价口径、状态、简化投注内容和金额公式。embedded 下不显示独立页面的顶部状态统计卡、详细选择 chip 面板及逐段原文；多号码用可展开“展开号码”显示。未决块、声明金额、警告、附言和兼容记录按返回值显示。
4. 第三部分：“第 3 步 金额汇总”，通过/阻断结论、段数、注数、金额。
5. 非 embedded 的“新解析器 · 只读核对/解析结果”大页头与四步 pipeline 虽生成 DOM，但 embedded CSS 将二者 display:none。
6. 页脚文案“本页只读核对”“完成查看”在桌面 CSS 隐藏；720px 及以下显示。关闭按钮、Escape、点遮罩可关闭；recording 时禁止关闭。挂载时锁 body 滚动、聚焦关闭按钮，卸载恢复原 overflow。

布局：桌面固定遮罩 z-index 1200，居中 760px 上限弹层，最大高度 86dvh，内容独立滚动；720px 以下全屏 100vw/100dvh、无圆角，后置规则将 max-height 设为 100dvh。最终字号有 SalesView 后置覆盖（例如 textarea 16px），不应只复制 trace 页较早的 embedded 11px 字号。

## 来源与精确摘录

所有偏移均为从 0 起算的 UTF-16 code unit，范围右侧不包含末位。片段为原始发布文本，未执行。

| 简称 | 文件（均在 docs/evidence/source-assets） | SHA-256 |
|---|---|---|
| S | `SalesView-C6eaJyV4.js` | `f2070304e7370c49e6f7ab71e79f3a033ce1fa612859f07ca479484dc196ed4c` |
| T | `QuickParseTracePage-5n2w14q8.js` | `30b4b2d889e8afb381f28ae5e0469a26aabba426eb84f978e7b44c7961348ba7` |
| SC | `SalesView-CwM_7Lob.css` | `a9cb0215df8ad77b7208a10deb7fee21e02bf7450f7ef1c85513f4100e941b0f` |
| TC | `QuickParseTracePage-BCAFnWg_.css` | `245df0f769515cbf48bc26d287b08c0424c65c2f2c26665781bda7dbc6d1971b` |
| I | `index-DjsMS4mC.js` | `ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b` |
| R | `runtime-core.esm-bundler-CEMrs7qC.js` | `7ca0983892dabe28f66e432666e14901dd4eabc299110e05f0a75ba51e13af3a` |

### U01 入口固定只读

S `[100302,100365)`

```js
function Lu(e){if(Fu(e)){Bu(e);return}Tu.value={row:e,edit:!1}}
```

### U02 桌面按钮

S `[138616,138638)`

```js
onClick:t=>Lu(e)},`过程`
```

### U03 条件挂载弹层

S `[140674,140798)`

```js
Tu.value?(f(),v(Mr,{key:5,row:Tu.value.row,edit:Tu.value.edit,onClose:Ru,onRecorded:zu},null,8,[`row`,`edit`])):C(``,!0),Eu.
```

### U04 挂载到 body 与遮罩点击

S `[40575,40661)`

```js
(t,n)=>(f(),v(x,{to:`body`},[O(`div`,{class:`trace-modal-mask`,onClick:Ee(u,[`self`])}
```

### U05 传入 trace 页的参数

S `[41628,42053)`

```js
v(Ke,{key:e.row.id,"order-id":e.row.id,"salesperson-id":e.row.salespersonId,"can-confirm":e.edit&&e.row.status===`ERROR`,"replace-mode":e.edit&&e.row.status!==`ERROR`,"source-batch-id":e.row.sourceBatchId,onRecorded:n[0]||=e=>r(`recorded`),onRecording:n[1]||=e=>o.value=e,"issue-number":e.row.issue,"default-lottery-code":e.row.lotteryCode,"initial-raw-text":e.row.raw,"source-amount":e.row.amount,"auto-analyze":``,embedded:
```

### U06 Boolean 默认值

T `[5212,5369)`

```js
autoAnalyze:{type:Boolean,default:!1},embedded:{type:Boolean,default:!1},showClauseSource:{type:Boolean,default:!1},showResults:{type:Boolean,default:!0},sou
```

### U07 修改原文的另一路入口

S `[101453,101479)`

```js
function Ku(e){Ou.value=e}
```

### U08 修改按钮

S `[138958,139026)`

```js
class:`edit-order`,title:`修改原文`,"aria-label":`修改原文`,onClick:t=>Ku(e)
```

### U09 嵌入模式隐藏大标题与四步条

TC `[16066,16155)`

```css
.embedded .trace-hero[data-v-963aaed8],.embedded .pipeline[data-v-963aaed8]{display:none}
```

### U10 桌面弹层尺寸

SC `[184,452)`

```css
.trace-modal[data-v-be6b921b]{background:#fff;border:1px solid #d9e1ea;border-radius:10px;flex-direction:column;width:min(760px,100vw - 32px);max-height:86dvh;animation:.2s ease-out trace-modal-in-be6b921b;display:flex;overflow:hidden;box-shadow:0 18px 48px #02102340}
```

### U11 内容独立滚动

SC `[2941,3069)`

```css
.trace-modal-scroll[data-v-be6b921b]{overscroll-behavior:contain;scrollbar-gutter:stable;flex:0 auto;min-height:0;overflow:auto}
```

### U12 桌面页脚隐藏

SC `[3282,3453)`

```css
.trace-modal-footer[data-v-be6b921b]{background:#fff;border-top:1px solid #d9e2ed;justify-content:space-between;align-items:center;gap:12px;padding:10px 14px;display:none}
```

### U13 窄屏全屏

SC `[4139,4287)`

```css
@media (width<=720px){.trace-modal-mask[data-v-be6b921b]{padding:0}.trace-modal[data-v-be6b921b]{border:0;border-radius:0;width:100vw;height:100dvh}
```

### U14 窄屏页脚显示（位于上述 media 内）

SC `[4672,4722)`

```css
.trace-modal-footer[data-v-be6b921b]{display:flex}
```

### U15 后置窄屏高度覆盖

SC `[9923,9993)`

```css
@media (width<=720px){.trace-modal[data-v-be6b921b]{max-height:100dvh}
```

## 未知与实现边界

这些文件证明当前文本过程入口为只读弹层及样式条件；没有新源站截图证明浏览器中的最终尺寸、字体、长单滚动和错误数据渲染。也不能据此认定其他页面或未来版本不使用独立路由、edit:true 或 reviewTransport。若本地增加独立调试路由，应标为本地扩展，主列表“过程”仍按此弹层复现。
