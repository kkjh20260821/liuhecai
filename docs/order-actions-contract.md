# 订单删除、子项明细与插入订单契约

更新：2026-11-24。本次只读取已保存的 SalesView、BetDetailsView、index 发布资源；未访问源站、未执行发布代码、未执行删除或插入。本文件记录客户端可达行为，不能证明服务端事务、数据库排序或实际写入效果。沿用既有 REA Evidence `ev_841982d32f8991b76fb3bcfd283e6b0f01a86a884df0321586beb12c5aea55ef` 的资源身份；以下是自定义 AST 与文本摘录，不是新的 REA 输出，也不消除原分析的覆盖限制。

**已证实：两页的批量删除只提交选择的订单 ID；插入请求只提交 requestId、rawText，并在 URL 指定目标订单。三份资源没有在这些路径依据 sourceBatchId 扩展删除或定位插入的客户端逻辑。服务端是否扩展批次仍未知。**

## 入口与选择范围

| 功能 | 业务员页 SalesView（S） | 统计明细 BetDetailsView（B） |
|---|---|---|
| 初始勾选 | 新行 selected=false；相同查询上下文刷新时保留已存在行的勾选 | 空 Set；重新加载首页清空，追加分页不清空 |
| 全选 | 当前已加载并符合页面关键词过滤的 Lc 行；aria-label 为“选择当前已加载的全部单据” | 当前已加载 z 行，不代表全部分页结果 |
| 单行删除 | 图标“删除整条订单”→ Gc(row)；使用批量删除接口，仅传 [row.id] | 单行删除→ It(id)；使用单条 DELETE |
| 工具栏删除 | 有选中项时“删除选中 (N)”；否则“删除全部”。total=0 禁用 | “删除选中 (N)”；无选择、删除中、加载中或期号无效时禁用 |
| 未选择时 | 有关键词时提示“搜索结果中请先勾选需要删除的订单”；无关键词时允许当前范围全部删除 | 不打开删除确认框 |
| 查看子项 | 点击原文→ Bu(row)，先尝试图片订单分支，普通订单回退至子项弹层 | 点击原文→ Rt(id)，打开“投注子项”弹层 |
| 删除子项 | 明细中的“删除子订单”，二次确认 | 本页明细只读，没有删除子项按钮 |
| 插入订单 | 有 AUTO_PROCESS 权限时显示“在此订单下方插入” | 此发布文件未发现插入入口 |

S 的关键词处理为转小写、按空白拆词、要求 raw 包含全部词；工具栏选中计数和待删 ID 来自整个已加载 P，不只来自 Lc。单行 Gc 始终把确认框 ids 设为单个目标 ID；函数的条件分支还可能重置列表勾选，但不会扩大此次请求。（A01–A03、A07–A12、A19–A21、A24–A30）

B 的业务员筛选默认 all。all 对应 salespersonId=null、allSalespeople=true；manager 对应 null、false；具体业务员对应数字 ID、false。它影响列表读取，不为批量删除请求附加批次范围。（A07、A08、A28）

## 删除请求、确认与响应

| 操作 | 请求 | 客户端消费 |
|---|---|---|
| S 单行 / S、B 批量 | POST /api/bets/tema/batch-delete，JSON `{orderIds: [id, ...]}` | 响应对象的 deletedOrderIds；据此移除已加载行并更新本地汇总 |
| B 单行 | DELETE /api/bets/tema/{id} | 不读取返回内容，仅从本地列表移除目标 ID |
| S 当前范围全部 | DELETE /api/bets/tema/current?lotteryCode=…&issueNumber=…，salespersonId 非 null 时附加 | 返回值直接插入“已删除 N 条订单”文案；清空列表、分页和汇总 |
| 查看子项 | GET /api/bets/tema/{id}/items | 数组直接赋给 items；两页均无子项客户端排序 |
| S 删除子项 | DELETE /api/bets/tema/{orderId}/items/{itemId} | 不消费响应内容；重新 GET items，再刷新订单列表 |

包装器和绑定见 A05、A22 与末尾绑定表。批量包装器默认 20 秒超时；中止时报 BET_DELETE_TIMEOUT，文案“删除请求超时，未确认是否已完成，请刷新列表后重试”。超时不代表服务端没有完成。（A05）

S 确认框标题“确认”，取消/确定，提交中“删除中...”。全部删除提示“确定删除当前条件下的全部 N 条记录吗？”，选中删除提示“确定删除选中的 N 条记录吗？”。**“当前条件”文案与实际参数有差异：列表读取携带 keyword 和可选 status=ERROR；current DELETE 只携带业务员、彩种、期号。** 关键词非空且无选择会被前端阻止，但仅错误状态不会传入删除请求。不能把文案当作后端会按 ERROR 过滤的证据。（A02–A05、A29、A31）

B 单行确认标题“删除这条订单？”，说明“订单及其全部投注子项会被永久删除，此操作无法撤销。”，按钮“确认删除”。批量标题“删除选中的 N 条订单？”，说明“选中订单及其投注子项会被永久删除，此操作无法撤销。”，按钮“全部删除”。该按钮文案仍只提交 G 中选择的 ID，不是当前筛选范围全部删除。（A10、A11）

S 按返回 ID 计算实际已加载命中的行，金额减 accountedAmount，返水减 rebate，中奖减 win，结算重算 win-amount+rebate；B 类似，但金额读取 amount，并保留页面滚动位置。两者只按本地命中行减少 total，不能据此证明返回 ID 全都在当前分页或服务端总数如何变化。S current 路径直接清零；B 单行忽略服务端额外删除 ID 的可能性。（A06、A11、A32）

## 子项弹层

S 的 Bu 先调用图片订单读取方法；成功时进入图片核对分支。失败后，只有被 Fu 判定为 ERROR 且 errorCode 包含 QUICK_IMAGE_ 的订单停留在图片错误提示；其他订单继续 GET items。普通明细弹层保存 row、items、loading、error；错误订单可显示原 errorMessage，并有“删除错误订单”整单入口，最终复用 Gc。图片分支返回结构不在本文件覆盖内。（A13、A16、A33）

| S 子项显示 | 数据字段与规则 |
|---|---|
| 行标识 | id |
| 玩法 | playCode 经 Nu 转显示名称 |
| 内容 | betNumber 存在时显示补零号码；betNumber===null 时显示 selectionText 或破折号；否则显示 zodiac 或当前生肖表的回退值 |
| 倍数 | oddsB 为 null/undefined 时只显示 odds，否则显示 odds / oddsB |
| 金额 | amount，转 Number 后格式化 |
| 返水 | rebateRate，转 Number 后格式化；不是在此处读取 rebateAmount |
| 已中奖样式 | 外部 orderViewLimit helper Je；本次未展开该 helper，不据此推断完整中奖字段契约 |

B 仅显示“下注内容 / 金额 / 赔率”，分别使用 betNumber??selectionText??'—'、amount、odds；它不显示 S 的玩法、生肖、第二赔率和返水列。两页均直接遍历接口数组，没有按 id、sourceOrder 或金额重新排列。（A14、A15、A18）

S 子项删除确认标题“确认删除”，正文“确认删除子订单‘玩法名’吗？”（原文采用中文双引号），按钮取消/确定，提交中“删除中...”。成功后重新读取 items；空数组关闭弹层，否则替换数组，再刷新列表。**原客户端把该次明细重读失败 catch 为 []，因此关闭弹层不证明服务器真的已无子项。** 最后一个子项删除后整单是否保留、金额如何重算，不能由该 UI 推定。（A16、A17）

## 插入与来源批次

插入入口由 permissions.includes('AUTO_PROCESS') 控制。点击目标行将 Eu=row，挂载 InsertOrderDialog；成功后清空 Eu、发布更新、提示“插入成功”、刷新订单。页面没有在目标下方直接 splice 一个客户端订单。（A19–A23、A34）

弹层标题“在此订单下方插入”，显示目标业务员、彩种、期号、单号与原文引用。输入框 6 行、maxlength=2000，标签“插入订单原文”；空白输入或提交中禁用“插入并入账”。发送前只用 trim 判断是否为空，实际 rawText 保留输入中的首尾空白。关闭、Escape、点遮罩关闭；提交中关闭被阻止。（A21）

请求为 POST /api/bets/quick/{targetOrderId}/insert-after，JSON 仅含 requestId、rawText。当前弹层中相同原文重试复用 requestId；原文发生变化后生成新 requestId。此复用规则不证明服务端幂等保存期限、冲突响应或重复订单行为。（A21、A22）

请求没有 sourceBatchId、sourceOrder、salespersonId、lotteryCode、issueNumber 或排序位置字段。UI 通过 URL 目标 ID 表达“在此单下方”，但服务端是否继承业务员/彩种/期号、是否加入目标 sourceBatchId、如何分配 sourceOrder/排序键以及是否允许已结算订单插入，均未由这三份文件证明。

有界检索：S 的 sourceBatchId 出现于主任务创建/恢复、列表行映射、解析过程 props、导出；B 没有 sourceBatchId 文本。S 的 Gc/Kc/Zc/Hr/Du 与 B 的 It/Lt/Vt 均不读取它。S、B 的批量请求只是当前选择 ID；没有发现按来源批次查找其他订单并展开选择的客户端代码。**这不是服务端不会扩展删除的结论。**

## 排序与待验证边界

S 的 En(oldRows,newRows) 对 newRows 做 map，仅按 id 保留既有对象及 selected，新增行 selected=false；不排序，也不去重。Rl 依据查询上下文决定是否保留旧行勾选。追加分页在旧数组后拼接，新读取多页按页顺序 flatMap。B 初次加载与追加同样沿用 rows 顺序；后台刷新按页收集后仅按 id 保留首次出现行。不应因其他报表组件存在 sort 就认为订单列表按金额排序。（A24–A29）

两页序号使用 total-index 递减显示；这仅是显示规则，不能证明数据库 ORDER BY id DESC/createdAt DESC。插入成功后的列表刷新决定实际位置；源站的服务端排序键和同时间订单的稳定顺序仍未知。（A30、A35）

复刻时以下事项需要单独的服务端设计或获准写入后的运行证据，不能写成已复原源站事实：

1. 删除所选是否扩展同 sourceBatchId，deletedOrderIds 是否返回选择外 ID，以及跨批次部分删除规则。
2. 删除的真实持久化方式、恢复能力、已结算金额冲正、事务/并发保护与读取范围限制。
3. current DELETE 的管理员 null 范围、仅错误筛选差异，以及是否会删除当前 UI 未加载的行。
4. 子项金额/赔率完整字段类型、最后一项删除后的整单状态、中奖高亮 helper 的完整条件。
5. 插入的归属继承、批次关系、稳定排序、幂等冲突与解析失败时的返回结构。

## 来源与校验

全部偏移为零起算 UTF-16 code unit；范围右端不包含末位。下文摘录直接由 String.slice(start,end) 取得，未修改压缩变量名或运行目标代码。各来源都是 docs/evidence/source-assets 下的文件。

| 简称 | 文件 | 字节数 | UTF-16 长度 | SHA-256 |
|---|---|---:|---:|---|
| S | SalesView-C6eaJyV4.js | 167049 | 155673 | f2070304e7370c49e6f7ab71e79f3a033ce1fa612859f07ca479484dc196ed4c |
| B | BetDetailsView-BrFY0yeG.js | 21809 | 20302 | 0ffd9cda12cf4ed2ecf440075d114a0d561ef251b03b629ff60b58ca743ca831 |
| I | index-DjsMS4mC.js | 100629 | 98552 | ee7a5e39084c9546f4fd08a07eeba4d78f3b86e71324250cfe2b7fdab5de687b |

验证结果：3 个来源 SHA-256、35 段 JS 摘录、10 组 import/export 绑定全部通过。这里的验证证明摘录与资源一致，不证明源站运行效果。可在 PowerShell 复核：

```powershell
Set-Location 'D:\liuhecai'
@'
const fs = require('fs'), crypto = require('crypto');
const doc = fs.readFileSync('docs/order-actions-contract.md', 'utf8');
const sources = {};
let hashes = 0, excerpts = 0, bindings = 0;
for (const m of doc.matchAll(/^\| ([SBI]) \| ([^| ]+\.js) \| (\d+) \| (\d+) \| ([0-9a-f]{64}) \|$/gm)) {
  const raw = fs.readFileSync('docs/evidence/source-assets/' + m[2]);
  sources[m[1]] = raw.toString('utf8');
  if (raw.length !== +m[3] || sources[m[1]].length !== +m[4] ||
      crypto.createHash('sha256').update(raw).digest('hex') !== m[5]) throw Error('source mismatch');
  hashes++;
}
for (const m of doc.matchAll(/([SBI]) `\[(\d+),(\d+)\)`\r?\n\r?\n```js\r?\n([\s\S]*?)\r?\n```/g)) {
  if (sources[m[1]].slice(+m[2], +m[3]) !== m[4]) throw Error('excerpt mismatch');
  excerpts++;
}
for (const m of doc.matchAll(/^\| [SB]\.\w+ \| `([^`]+)` ([SB]) \[(\d+),(\d+)\) \| `([^`]+)` I \[(\d+),(\d+)\) \| (\w+) \|$/gm)) {
  if (sources[m[2]].slice(+m[3], +m[4]) !== m[1] ||
      sources.I.slice(+m[6], +m[7]) !== m[5]) throw Error('binding mismatch');
  bindings++;
}
if (hashes !== 3 || excerpts !== 35 || bindings !== 10) throw Error('coverage mismatch');
console.log({ hashes, excerpts, bindings, result: 'PASS' });
'@ | node
```

<!-- GENERATED-EXCERPTS -->

### A01 过滤、勾选计数和当前已加载全选

S `[84585,85103)`

```js
Lc=T(()=>{let e=$t.value.toLowerCase().split(/\s+/).filter(Boolean);return e.length===0?P.value:P.value.filter(t=>e.every(e=>t.raw.toLowerCase().includes(e)))});async function Rc(){let e=Qt.value.trim();$t.value=e,await zl(!1,!0)}async function zc(){Qt.value=``,$t.value&&($t.value=``,await zl())}let Bc=T(()=>P.value.filter(e=>e.selected).length),Vc=T(()=>Lc.value.length>0&&Lc.value.every(e=>e.selected)),Hc=T(()=>Lc.value.some(e=>e.selected));function Uc(e){let t=e.target.checked;Lc.value.forEach(e=>e.selected=t)}
```

### A02 单行及工具栏删除范围

S `[85118,85460)`

```js
function Gc(e){c.value||P.value.forEach(t=>t.selected=t.id===e.id),Wc.value={ids:[e.id],all:!1,count:1,submitting:!1}}function Kc(){let e=P.value.filter(e=>e.selected).map(e=>e.id);if(e.length!==0||Lt.value!==0){if(e.length===0&&$t.value){q(`搜索结果中请先勾选需要删除的订单`);return}Wc.value={ids:e,all:e.length===0,count:e.length||Lt.value,submitting:!1}}}
```

### A03 删除提交与响应消费

S `[86083,86492)`

```js
async function Zc(){if(!Wc.value||Wc.value.submitting)return;let e=Wc.value;e.submitting=!0,bl++;try{if(e.all){let e=await Ne({salespersonId:Y.value?.id??null,lotteryCode:W.value,issueNumber:ll()});Xc(),q(`已删除 ${e} 条订单`)}else{let t=await Pe(e.ids);Yc(t.deletedOrderIds),q(`已删除 ${t.deletedOrderIds.length} 条订单`)}Wc.value=null}catch(e){Wc.value&&(Wc.value.submitting=!1),q(e instanceof Error?e.message:`删除失败`)}}
```

### A04 业务员页删除确认

S `[151680,152192)`

```js
Wc.value?(f(),k(`div`,{key:9,class:`sales-delete-mask`,onClick:Ee(qc,[`self`])},[O(`section`,ec,[O(`header`,null,[t[149]||=O(`h3`,null,`确认`,-1),O(`button`,{"aria-label":`关闭`,onClick:qc},`×`)]),O(`p`,null,y(Wc.value.all?`确定删除当前条件下的全部 ${Wc.value.count} 条记录吗？`:`确定删除选中的 ${Wc.value.count} 条记录吗？`),1),O(`footer`,null,[O(`button`,{disabled:Wc.value.submitting,onClick:qc},`取消`,8,tc),O(`button`,{class:`confirm-delete`,disabled:Wc.value.submitting,onClick:Zc},y(Wc.value.submitting?`删除中...`:`确定`),9,nc)])])])):C(``,!0),
```

### A05 删除与明细 API 包装器

I `[84983,85719)`

```js
function oc(e){return d(`/api/bets/tema/${e}`,{method:`DELETE`})}async function sc(e,t=2e4){let n=new AbortController,r=setTimeout(()=>n.abort(),t);try{return await d(`/api/bets/tema/batch-delete`,{method:`POST`,body:JSON.stringify({orderIds:e}),signal:n.signal})}catch(e){throw n.signal.aborted?new m(`删除请求超时，未确认是否已完成，请刷新列表后重试`,0,`BET_DELETE_TIMEOUT`):e}finally{clearTimeout(r)}}function cc(e){return d(`/api/bets/tema/${e}/items`)}function lc(e,t){return d(`/api/bets/tema/${e}/items/${t}`,{method:`DELETE`})}function uc(e){let t=new URLSearchParams({lotteryCode:e.lotteryCode,issueNumber:e.issueNumber});return e.salespersonId!==null&&t.set(`salespersonId`,String(e.salespersonId)),d(`/api/bets/tema/current?${t}`,{method:`DELETE`})}
```

### A06 业务员页局部移除和清空

S `[85565,86083)`

```js
function Yc(e){let t=new Set(e),n=P.value.filter(e=>t.has(e.id));if(!n.length)return;P.value=P.value.filter(e=>!t.has(e.id)),Lt.value=Math.max(0,Lt.value-n.length);let r=Jc(L.value.amount-n.reduce((e,t)=>e+t.accountedAmount,0)),i=Jc(L.value.rebate-n.reduce((e,t)=>e+t.rebate,0)),a=Jc(L.value.win-n.reduce((e,t)=>e+t.win,0));L.value={amount:r,rebate:i,win:a,settlement:Jc(a-r+i)},Vt.value=P.value.length<Rt.value}function Xc(){P.value=[],Lt.value=0,Bt.value=1,Vt.value=!1,L.value={amount:0,rebate:0,win:0,settlement:0}}
```

### A07 统计明细初始筛选及空勾选集

B `[5942,6121)`

```js
R=c(`all`),z=c([]),B=c(null),Ct=m(()=>B.value?me(B.value):H.value),wt=m(()=>B.value?ge(B.value):``),V=b({amount:0,rebate:0,win:0,settlement:0}),H=c(0),U=c(1),W=c(!1),G=b(new Set),
```

### A08 统计明细业务员范围

B `[6826,7011)`

```js
function kt(){return R.value===`all`?{salespersonId:null,allSalespeople:!0}:R.value===`manager`?{salespersonId:null,allSalespeople:!1}:{salespersonId:Number(R.value),allSalespeople:!1}}
```

### A09 统计明细切换与全选

B `[8468,8592)`

```js
function Nt(e){G.has(e)?G.delete(e):G.add(e)}function Pt(){let e=!Et.value;z.value.forEach(t=>e?G.add(t.id):G.delete(t.id))}
```

### A10 统计明细确认和明细入口

B `[8725,9065)`

```js
function It(e){Ft(`delete-one`,`删除这条订单？`,`订单及其全部投注子项会被永久删除，此操作无法撤销。`,`确认删除`,e)}function Lt(){let e=G.size;e&&Ft(`delete-selected`,`删除选中的 ${e} 条订单？`,`选中订单及其投注子项会被永久删除，此操作无法撤销。`,`全部删除`)}async function Rt(e){Ft(`items`,`投注子项`,`查看该订单解析后的下注内容、金额和赔率。`,`关闭`,e),M.value=!0;try{P.value=await ne(e)}catch(e){N.value=$(e,`明细加载失败`)}finally{M.value=!1}}
```

### A11 统计明细删除提交

B `[9768,10147)`

```js
async function Vt(){if(!M.value){M.value=!0,N.value=``;try{if(F.mode===`delete-one`)await ae(F.targetId),Bt([F.targetId]),te(`该订单及其投注明细已删除`,`删除成功`);else if(F.mode===`delete-selected`){let e=[...G];D.value=!0;let t=await oe(e);Bt(t.deletedOrderIds),te(`已删除选中的 ${t.deletedOrderIds.length} 条订单`,`批量删除成功`)}F.open=!1}catch(e){N.value=$(e,`操作失败，请稍后重试`)}finally{M.value=!1,D.value=!1}}}
```

### A12 统计明细工具栏禁用条件

B `[16150,16364)`

```js
{class:`danger-light records-delete-selected`,disabled:G.size===0||D.value||E.value||!K.value,onClick:Lt},[r[23]||=_(`span`,{"aria-hidden":`true`},`⌫`,-1),h(u(G.size?`删除选中 (${G.size})`:`删除选中`),1)],8,Ge)]),E.value&&
```

### A13 原文详情图片分流与子项读取

S `[100448,101012)`

```js
async function Bu(e){let t=++cn,n=j(),r=El();try{let i=await lt(e.id);if(t!==cn||n!==j()||r!==El())return;on.value=i;return}catch(i){if(t!==cn||n!==j()||r!==El())return;if(Fu(e)){q(i instanceof Error?i.message:`图片读取失败`);return}}X.value={row:e,items:[],loading:!0,error:e.status===`ERROR`?e.errorMessage||`内容无法识别，请重新解析`:``};try{let t=await Se(e.id);X.value?.row.id===e.id&&(X.value.items=t,X.value.loading=!1)}catch(t){if(X.value?.row.id===e.id){X.value.loading=!1;let e=t instanceof Error?t.message:`明细加载失败`;X.value.error=X.value.error?`${X.value.error}；${e}`:e}}}
```

### A14 业务员页子项内容拼接

S `[100040,100147)`

```js
function Pu(e){return e.betNumber===null?e.selectionText??`—`:` ${e.zodiac||wr.value[(e.betNumber-1)%12]}`}
```

### A15 业务员页子项列与操作

S `[154248,155078)`

```js
X.value.items.length?(f(),k(`table`,gc,[t[164]||=O(`thead`,null,[O(`tr`,null,[O(`th`,null,`玩法`),O(`th`,null,`内容`),O(`th`,null,`倍数`),O(`th`,null,`金额`),O(`th`,null,`返水`),O(`th`,null,`操作`)])],-1),O(`tbody`,null,[(f(!0),k(D,null,o(X.value.items,e=>(f(),k(`tr`,{key:e.id,class:A({"bet-item-won":u(Je)(e)}),title:u(Je)(e)?`已中奖`:void 0},[O(`td`,null,y(Nu(e.playCode)),1),O(`td`,null,[e.betNumber?(f(),k(`span`,{key:0,class:A(`detail-ball ball-${At(e.betNumber)}`)},y(String(e.betNumber).padStart(2,`0`)),3)):C(``,!0),E(y(Pu(e)),1)]),O(`td`,null,y(e.oddsB==null?Qc(Number(e.odds)):`${Qc(Number(e.odds))} / ${Qc(Number(e.oddsB))}`),1),O(`td`,null,y(Qc(Number(e.amount))),1),O(`td`,null,y(Qc(Number(e.rebateRate))),1),O(`td`,null,[O(`button`,{class:`delete-order`,title:`删除子订单`,onClick:t=>Uu(e)},`🗑️`,8,vc)])],10,_c))),128))])])):C(``,!0),
```

### A16 错误整单和子项删除处理

S `[101065,101429)`

```js
function Hu(){let e=X.value?.row;e&&(Vu(),Gc(e))}function Uu(e){Au.value=e}async function Wu(){let e=X.value,t=Au.value;if(!(!e||!t||ju.value)){ju.value=!0;try{await xe(e.row.id,t.id),Au.value=null;let n=await Se(e.row.id).catch(()=>[]);n.length===0?X.value=null:e.items=n,await zl(),q(`删除成功`)}catch(e){q(e instanceof Error?e.message:`删除失败`)}finally{ju.value=!1}}}
```

### A17 子项删除确认文案

S `[155172,155603)`

```js
Au.value&&X.value?(f(),k(`div`,bc,[O(`section`,xc,[O(`header`,null,[t[165]||=O(`h3`,null,`确认删除`,-1),O(`button`,{"aria-label":`关闭`,onClick:t[58]||=e=>Au.value=null},`×`)]),O(`p`,null,`确认删除子订单“`+y(Nu(Au.value.playCode))+`”吗？`,1),O(`footer`,null,[O(`button`,{disabled:ju.value,onClick:t[59]||=e=>Au.value=null},`取消`,8,Sc),O(`button`,{class:`confirm-delete`,disabled:ju.value,onClick:Wu},y(ju.value?`删除中...`:`确定`),9,Cc)])])])):C(``,!0)
```

### A18 统计明细子项渲染

B `[19444,19920)`

```js
F.mode===`items`?(i(),v(`div`,gt,[P.value.length?(i(),v(`table`,_t,[r[38]||=_(`thead`,null,[_(`tr`,null,[_(`th`,null,`下注内容`),_(`th`,null,`金额`),_(`th`,null,`赔率`)])],-1),_(`tbody`,null,[(i(!0),v(g,null,e(P.value,(e,t)=>(i(),v(`tr`,{key:t,class:y({"bet-item-won":n(pe)(e)}),title:n(pe)(e)?`已中奖`:void 0},[_(`td`,null,u(e.betNumber??e.selectionText??`—`),1),_(`td`,null,`¥ `+u(Q(e.amount)),1),_(`td`,null,u(e.odds),1)],10,vt))),128))])])):(i(),v(`div`,yt,`该单据没有投注子项`))])):f(``,!0),
```

### A19 插入权限初值

S `[70520,70571)`

```js
wn=g(Jt?.permissions?.includes(`AUTO_PROCESS`)??!1)
```

### A20 插入行按钮

S `[139242,139546)`

```js
wn.value?(f(),k(`button`,{key:1,type:`button`,class:`edit-order`,title:`在此订单下方插入`,"aria-label":`在此订单下方插入`,onClick:t=>Eu.value=e},[...t[129]||=[O(`svg`,{viewBox:`0 0 24 24`,fill:`none`,"aria-hidden":`true`},[O(`path`,{d:`M4 5h16M12 10v10m-5-5h10`})],-1)]],8,Io)):C(``,!0),O(`button`,{type:`button`,class:`
```

### A21 插入弹层和请求体复用

S `[43635,45038)`

```js
Hr=_e(b({__name:`InsertOrderDialog`,props:{row:{}},emits:[`close`,`saved`],setup(e,{emit:t}){let n=e,r=t,i=g(``),a=g(!1),o=g(``),s=g(null),c=null;ee(()=>s.value?.focus());function l(){a.value||r(`close`)}async function u(){if(!(a.value||!i.value.trim())){a.value=!0,o.value=``,(!c||c.rawText!==i.value)&&(c={requestId:fe(),rawText:i.value});try{await he(n.row.id,c),r(`saved`)}catch(e){o.value=e instanceof Error?e.message:`插入失败，请重试`}finally{a.value=!1}}}return(t,n)=>(f(),v(x,{to:`body`},[O(`div`,{class:`insert-order-mask`,onClick:Ee(l,[`self`])},[O(`section`,{class:`insert-order-dialog`,role:`dialog`,"aria-modal":`true`,"aria-labelledby":`insert-order-title`,onKeydown:se(l,[`esc`])},[O(`header`,null,[n[1]||=O(`h3`,{id:`insert-order-title`},`在此订单下方插入`,-1),O(`button`,{type:`button`,disabled:a.value,onClick:l},`关闭`,8,q)]),O(`p`,null,y(e.row.salesperson)+` · `+y(e.row.lotteryCode===`MACAU`?`澳门`:`香港`)+` `+y(e.row.issue)+` · 目标单号 `+y(e.row.id),1),O(`blockquote`,null,y(e.row.raw),1),p(O(`textarea`,{ref_key:`editor`,ref:s,"onUpdate:modelValue":n[0]||=e=>i.value=e,disabled:a.value,rows:`6`,maxlength:`2000`,"aria-label":`插入订单原文`,placeholder:`请输入要插入的订单原文`},null,8,zr),[[pe,i.value]]),o.value?(f(),k(`p`,Br,y(o.value),1)):C(``,!0),O(`footer`,null,[O(`button`,{type:`button`,disabled:a.value||!i.value.trim(),onClick:u},y(a.value?`插入中…`:`插入并入账`),9,Vr)])],32)])]))}}),[[`__scopeId`,`data-v-838184ae`]])
```

### A22 插入 API 包装器

I `[86075,86177)`

```js
function mc(e,t){return d(`/api/bets/quick/${e}/insert-after`,{method:`POST`,body:JSON.stringify(t)})}
```

### A23 插入成功刷新

S `[99340,99400)`

```js
async function Du(){Eu.value=null,ot(),q(`插入成功`),await Yl()}
```

### A24 保留原顺序及勾选的 map

S `[23896,24073)`

```js
function En(e,t){let n=new Map(e.map(e=>[e.id,e]));return t.map(e=>{let t=n.get(e.id);if(!t)return{...e,selected:!1};let r=t.selected;return Object.assign(t,e,{selected:r}),t})}
```

### A25 查询上下文与合并

S `[88852,88918)`

```js
function Rl(e){let t=El(),n=En(wl===t?P.value:[],e);return wl=t,n}
```

### A26 追加分页顺序

S `[90206,90440)`

```js
P.value=Rl(t?[...P.value,...o]:o),L.value={amount:Number(a.summary.amount),rebate:Number(a.summary.rebate),win:Number(a.summary.win),settlement:Number(a.summary.settlement)},Lt.value=a.total,Bt.value=a.page,Vt.value=a.hasMore}catch(e)
```

### A27 多页刷新拼接

S `[91516,92136)`

```js
function Jl(e){let t=e[0];if(!t)return!1;if(!Ze(e))return F.value&&e.some(e=>!Xe(F.value,e))&&(P.value=[],F.value=null,Vt.value=!1,zl()),!1;let n=e.flatMap(e=>e.rows.map(t=>cl(t,e.disputedRowIds,e.disputedRecognizedAmounts,e.disputedRecognizedRebates))),r=new Set(e.flatMap(e=>e.successfulImageOrderIds??[]));for(let e of n)e.successfulImageOrder=r.has(e.id);return c.value&&(x.value=``),F.value=t,P.value=Rl(n),L.value={amount:Number(t.summary.amount),rebate:Number(t.summary.rebate),win:Number(t.summary.win),settlement:Number(t.summary.settlement)},Lt.value=t.total,Bt.value=e.length,Vt.value=P.value.length<Ye(t),!0}
```

### A28 统计明细读取、追加和后台刷新

B `[7068,8424)`

```js
async function Y(e,t){let n=++J;if(!K.value){E.value=!1,k.value=``;return}E.value=!0,k.value=``;try{let r=await T({...kt(),lotteryCode:L.value,issueNumber:K.value,keyword:j.value,page:e,pageSize:50});if(n!==J)return;if(t&&B.value&&!he([B.value,r])){z.value=[],B.value=null,await Y(1,!1);return}B.value=r,z.value=t?[...z.value,...r.rows]:r.rows,Object.assign(V,{amount:Number(r.summary.amount),rebate:Number(r.summary.rebate),win:Number(r.summary.win),settlement:Number(r.summary.settlement)}),H.value=r.total,U.value=r.page,W.value=r.hasMore,t||G.clear()}catch(e){n===J&&(k.value=$(e,`单据加载失败`))}finally{n===J&&(E.value=!1)}}async function jt(){if(document.visibilityState===`hidden`||Ot||E.value||D.value||O.value||F.open||G.size||!K.value)return;Ot=!0;let e=J,t=U.value,n={...kt(),lotteryCode:L.value,issueNumber:K.value,keyword:j.value,pageSize:50};try{let r=[],i,a;for(let o=1;o<=t;o++){if(i=await T({...n,page:o}),e!==J||E.value||F.open||G.size||a&&!he([a,i]))return;if(a??=i,r.push(...i.rows),!i.hasMore)break}if(e!==J||E.value||F.open||G.size||!i)return;let o=new Set;z.value=r.filter(e=>!o.has(e.id)&&(o.add(e.id),!0)),B.value=i,Object.assign(V,{amount:Number(i.summary.amount),rebate:Number(i.summary.rebate),win:Number(i.summary.win),settlement:Number(i.summary.settlement)}),H.value=i.total,U.value=i.page,W.value=i.hasMore}catch{}finally{Ot=!1}}
```

### A29 列表请求参数（无排序参数）

I `[83205,83760)`

```js
function nc(e,t){let n=new URLSearchParams({lotteryCode:e.lotteryCode,issueNumber:e.issueNumber,page:String(e.page??1),pageSize:String(e.pageSize??50),allSalespeople:String(e.allSalespeople??!1),keyword:e.keyword??``});e.status&&n.set(`status`,e.status),e.salespersonId!==null&&n.set(`salespersonId`,String(e.salespersonId));let r=Bs(),i=G();return zs(e=>d(`/api/bets/tema?${n}`,{signal:e,headers:{"X-DFH-Read-Id":r}}),()=>G()===i?Rs(e=>d(`/api/bets/tema/cancel-read?requestId=${r}`,{method:`POST`,signal:e,keepalive:!0}),void 0,3e3):Promise.resolve(),t)}
```

### A30 业务员页全选标签、序号和原文入口

S `[136655,138001)`

```js
l,[O(`th`,mo,[O(`label`,ho,[O(`input`,{type:`checkbox`,checked:Vc.value,indeterminate:Hc.value&&!Vc.value,"aria-label":`选择当前已加载的全部单据`,onChange:Uc},null,40,go)])]),t[117]||=O(`th`,null,`序号`,-1),t[118]||=O(`th`,null,`期号`,-1),t[119]||=O(`th`,null,`业务员`,-1),t[120]||=O(`th`,null,`时间`,-1),t[121]||=O(`th`,null,`原文`,-1),t[122]||=O(`th`,null,`解析`,-1),t[123]||=O(`th`,null,`金额`,-1),al.value?(f(),k(`th`,_o,`退水`)):C(``,!0),t[124]||=O(`th`,null,`中奖`,-1),t[125]||=O(`th`,{class:`tema-row-actions-heading`},`操作`,-1)])]),O(`tbody`,null,[(f(!0),k(D,null,o(Lc.value,(e,n)=>(f(),k(`tr`,{key:e.id,onClick:t=>Iu(t,e),class:A({"parse-error-row":e.status===`ERROR`&&!It(e),"parse-disputed-row":It(e),"image-order-row":Fu(e)})},[O(`td`,yo,[O(`label`,bo,[p(O(`input`,{"onUpdate:modelValue":t=>e.selected=t,type:`checkbox`,"aria-label":`选择第 ${Lt.value-n} 条单据`},null,8,xo),[[ge,e.selected]])])]),O(`td`,null,[Fu(e)?(f(),k(D,{key:0},[E(y(Lt.value-n),1)],64)):e.status===`ERROR`&&!It(e)?(f(),k(`span`,So,`错误`)):(f(),k(D,{key:2},[E(y(Lt.value-n),1)],64))]),O(`td`,null,[O(`mark`,{class:A([`issue-market-badge`,e.lotteryCode===`MACAU`?`is-macau`:`is-hong-kong`])},y(e.lotteryCode===`MACAU`?`澳`:`港`)+y(e.issue),3)]),O(`td`,{title:e.salesperson},y(e.salesperson),9,Co),O(`td`,null,y(e.time),1),O(`td`,wo,[O(`button`,{title:e.errorMessage||e.raw,onClick:t=>Bu(e)},[It(e)?(f(),k
```

### A31 业务员页关键词和错误状态读取

S `[89353,89512)`

```js
let a=await be({salespersonId:Y.value?.id??null,lotteryCode:W.value,issueNumber:e,keyword:$t.value,status:R.value?`ERROR`:void 0,page:n,pageSize:50},fl.signal)
```

### A32 统计明细局部汇总和滚动保留

B `[9218,9768)`

```js
function Bt(e){if(!e.length)return;let t=new Set(e),n=z.value.filter(e=>t.has(e.id));if(!n.length)return;let r=window.scrollX,i=window.scrollY;z.value=z.value.filter(e=>!t.has(e.id)),t.forEach(e=>G.delete(e)),H.value=Math.max(0,H.value-n.length),V.amount=Z(V.amount-n.reduce((e,t)=>e+Number(t.amount||0),0)),V.rebate=Z(V.rebate-n.reduce((e,t)=>e+Number(t.rebate||0),0)),V.win=Z(V.win-n.reduce((e,t)=>e+Number(t.win||0),0)),V.settlement=Z(V.win-V.amount+V.rebate),W.value=z.value.length<Ct.value,o(()=>window.scrollTo({left:r,top:i,behavior:`auto`}))}
```

### A33 图片错误判定

S `[100147,100229)`

```js
function Fu(e){return e.status===`ERROR`&&!!e.errorCode?.includes(`QUICK_IMAGE_`)}
```

### A34 插入弹层条件挂载

S `[140795,140915)`

```js
Eu.value?(f(),v(Hr,{key:Eu.value.id,row:Eu.value,onClose:t[42]||=e=>Eu.value=null,onSaved:Du},null,8,[`row`])):C(``,!0),
```

### A35 统计明细序号、原文和删除按钮

B `[17430,18170)`

```js
{key:e.id},[_(`td`,null,[_(`input`,{type:`checkbox`,checked:G.has(e.id),"aria-label":`选择第 ${H.value-t} 条单据`,onChange:t=>Nt(e.id)},null,40,tt)]),_(`td`,nt,u(H.value-t),1),_(`td`,null,u(e.issueNumber),1),_(`td`,rt,u(e.salesperson),1),_(`td`,it,u(Ut(e.createdAt)),1),_(`td`,at,[_(`button`,{title:e.rawText,onClick:t=>Rt(e.id)},u(e.rawText),9,ot)]),_(`td`,st,u(Ht(e.amount)),1),q.value?(i(),v(`td`,{key:0,class:y([`records-money`,{refund:Number(e.rebate)===0}])},u(Ht(e.rebate)),3)):f(``,!0),_(`td`,{class:y([`records-money`,{win:e.status===`SETTLED`&&Number(e.win)>0}])},u(e.status===`SETTLED`&&Number(e.win)>0?Ht(e.win):`—`),3),_(`td`,ct,[_(`button`,{class:`action-delete`,title:`删除整条订单`,onClick:t=>It(e.id)},`⌫`,8,lt)])]))),128))])])])):(i()
```

## import / export 绑定核对

仅将 API 包装器与调用点对应，不根据压缩变量名猜测用途。表内 import/export 摘录同样为原始文本。

| 调用点 | import 片段与范围 | I export 片段与范围 | I 定义 |
|---|---|---|---|
| S.Ne | `s as Ne` S [673,680) | `uc as s` I [98353,98360) | uc |
| S.Pe | `u as Pe` S [681,688) | `sc as u` I [98405,98412) | sc |
| S.Se | `d as Se` S [576,583) | `cc as d` I [97981,97988) | cc |
| S.xe | `c as xe` S [568,575) | `lc as c` I [97955,97962) | lc |
| S.he | `S as he` S [519,526) | `mc as S` I [97723,97730) | mc |
| S.be | `b as be` S [560,567) | `nc as b` I [97929,97936) | nc |
| B.ae | `l as ae` B [287,294) | `oc as l` I [98180,98187) | oc |
| B.oe | `u as oe` B [295,302) | `sc as u` I [98405,98412) | sc |
| B.ne | `d as ne` B [262,269) | `cc as d` I [97981,97988) | cc |
| B.T | `b as T` B [255,261) | `nc as b` I [97929,97936) | nc |
