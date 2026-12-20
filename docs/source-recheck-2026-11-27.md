# 现行网页发布资源与路由复核

2026-11-27重新GET `https://www.dafuhao.co/` 及其已确认引用图中的公开资源。只读取资源字节，不执行网页脚本、登录、支付、录单、删除或其他业务写入。

## 可确认事实

- 入口及引用的64个HTML/JS/CSS均为200，共3,161,583字节；与2026-11-26基线的64个SHA-256逐一一致，没有新增/变更的已引用文件。原始字节和路径、响应类型、哈希见[现行清单](./evidence/live-assets-2026-11-27/manifest.json)。
- 复核脚本随后修正为兼容首页 HTML 中的 `/assets/...` 前导斜杠，并重新 GET 入口中直接引用的7个 JS/CSS：全部 HTTP 200，7/7 SHA-256 与清单一致；结果保存在 `docs/verification/live-public-recheck-2026-11-27.json`。这7个文件是入口直接引用子集，不替代上面的完整64文件清单。
- 当前入口脚本是 `index-NHwpJoMY.js`，SHA-256为 `078ad20884d5ef068f62093b21b8c80767f34aa146d1f98832d284705109bdec`。
- 从当前脚本的 `routes` 声明重新抽取25个路由，与原有25个路径集合一致。五个管理/财务路径常量同时核对了 `auth-Bm472Uw1.js` 中的字面值、路径拼接及导入/导出别名；没有执行这些代码。每条记录保留源文件SHA-256和UTF-8字节偏移，见[当前路由清单](./evidence/routes-static-2026-11-27.json)。
- `frontend/tests/routeInventory.test.js` 已改读当前清单，25路径挂载/明确重定向及catch-all两项断言通过。此检查不等于所有路由所有角色的动态验收。
- 使用本地 Edge（不下载新浏览器）以用户提供的业务账号登录后，对清单中可直接访问的22个非参数路由逐一执行导航：导航 HTTP 全部为200、页面运行时异常0；没有点击注册、录单、付款、删除、导出或结算控件。注意：首次未拦截的探索中，`/rewards` 和 `/banks/add` 页面自身自动发出 `POST /api/invites/account-drafts`，并有 `POST /api/diagnostics/client`；不能把那一轮概括为完全无写请求，草稿请求可能产生短时预留。管理入口 `/dfh-control-75d3957c717019e8` 被送回其登录页，财务入口 `/dfh-ledger-4f87c2a91b6d` 未建立管理员/授权码会话；动态摘要（只保存路径、状态、标题、标题元素，不保存订单正文）见[路由运行证据](./evidence/live-route-runtime-2026-11-27.json)。后续重放使用拦截器，命令为`$env:SOURCE_ACCESS=...; $env:SOURCE_EMAIL=...; $env:SOURCE_PASSWORD=...; node tools/verification/capture-live-route-runtime.cjs`。
- 同日单独提交一次管理员登录（不进行任何后台写操作）仍停留在 `/dfh-control-75d3957c717019e8/login`，当前页面明确显示“该账号没有管理后台权限”；输入字段和错误提示摘要见[管理员入口复核](./evidence/live-admin-login-recheck-2026-11-27.json)。这不是财务身份或非空账务样例，不能扩大为后台/财务功能验证。
- 初次动态路由探索发现：仅导航 `/rewards` 或其 `/banks/add` 重定向页，页面自身会自动 `POST /api/invites/account-drafts`；业务页还会自动上报 `POST /api/diagnostics/client`。没有点击表单，但这类请求仍可能改变草稿/诊断状态；仅保存了路径和响应 schema 的原始记录 `live-route-runtime-2026-11-27-unblocked.json`，未保存正文。随后已将 `capture-live-route-runtime.cjs` 改为在登录后拦截所有非 `GET/HEAD/OPTIONS` 请求，当前主证据 `live-route-runtime-2026-11-27.json` 的 `blockedMutations` 明确记录拦截项，后续重放不会触发这些副作用。

## REA辅助静态分析

使用已安装的 `reverse-engineer-anything` 技能和REA CLI；MCP连接诊断发现Codex注册偏差，未修改配置或安装原生分析器，转为本地CLI分析保存的网页资源。

```powershell
Set-Location D:\liuhecai
rea analyze-javascript-application D:/liuhecai/docs/evidence/live-assets-2026-11-27 --format json --full-output > docs/evidence/live-js-analysis-2026-11-27.json
rea analyze-javascript-application D:/liuhecai/docs/evidence/live-assets-2026-11-27 --source-path index-NHwpJoMY.js --format json --full-output > docs/evidence/live-router-analysis-2026-11-27.json
Set-Location D:\liuhecai\frontend
node --test tests/routeInventory.test.js
```

全树分析静态解析41个JavaScript文件，访问433,741个AST节点，0个解析失败；返回1,665个静态观察。这些观察不是漏洞或已执行功能证明。独立入口分析再次解析1个脚本，32,485个AST节点、0个解析失败；用于补充全树分析预算限制下没有展开的入口事实。

完整原始Evidence分别保存为233,304,990字节及37,468,313字节，摘要见[全树摘要](./evidence/live-js-analysis-summary-2026-11-27.json)和[入口摘要](./evidence/live-router-analysis-summary-2026-11-27.json)。摘要记录原始Evidence的ID及SHA-256，便于回查；不得用摘要替换原始未知项或截断记录。

## 证据限制

REA图覆盖为partial：全树受父级结果预算限制，部分关系/语义图未展开；入口定向分析仍有每文件20,000个语义节点上限、7,031个显式未知项。完整局限保留在Evidence与摘要中。路由25项结论来自对声明和路径常量的另行逐项核对，不能从这些未知项反推“没有其他功能”。

分析根目录包含本次采集清单，因此本地目录摘要不是远程后端或原始构建包的完整性证明。公开脚本中出现的API、存储键和客户端桥接也不证明其服务端可用。源后台管理员/财务成功写入、非空结算状态及最终账务仍缺运行证据；本轮没有改变[完成审计](./completion-audit.md)中的这些边界。原生客户端仍不在网页端交付范围。
