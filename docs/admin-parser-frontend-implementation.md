# 解析规则工作台：前端交付与验证

2026-11-25。前端范围基于 [编码前合同](./admin-parser-contract.md) 与 [字段审计](./evidence/admin-parser-fields-audit.md)，不能据此认定源后台服务或全站等价完成。

## 代码

- `frontend/src/components/AdminParserRules.vue`：13 个菜单、41 类规则编辑、只读年度/生肖/波色、快捷条件、双版本试算、金标案例与筛选、诊断修复、发布/回滚和日志。
- `frontend/src/domain/adminParser.js`：源字段目录、别名编码、严格号码/条件/金额校验、响应校验、sourceTextTable 还原、UTF-16 范围显示、金标筛选。
- `frontend/src/admin-parser.css`：源组件的 407 条作用域样式及相关主题规则，经 `.dfh-parser` 隔离；本地表单/诊断补充来自 `tools/research/admin-parser-local.css`。
- `tools/research/build_parser_styles.mjs`：从已保存 CSS 重新生成样式，不包含源站 JavaScript。源文件身份见 `evidence/admin-parser-static.json`。
- `frontend/src/views/AdminView.vue`：SUPER_ADMIN 可见的规则面板、跳转生肖、忙碌导航和退出/改密前的编辑检查。

所有更改状态的请求均带 `expectedRevision` 与 `requestId`。超时、网络错误或不完整回执保留同一请求内容与编号，禁止另起重复操作。409 仅在 `PARSER_CONFIG_CHANGED` 时显示版本冲突，其他业务原因保留服务器文案。重新读取保留编辑内容；会话改变或组件卸载使旧响应失效。没有完整有效 DTO 时写按钮停用。读接口本身不会生成假成功状态。

成功回执后重新读取总览、号码表、案例和日志；草稿试算绑定读取的 revision。进入金标菜单且没有当前结果时自动运行；案例保存或确认成功后，在读取最新 revision 后用独立 requestId 自动运行金标。自动任务串行执行，已提交案例不会随回归重试而再次创建；回读失败保留待运行意图，回归响应未知时仅重试该次金标请求，会话变化与卸载取消待执行任务。配置变更后须重新试算才能“确认无误，加入金标”。发布须有当前可发布金标且基准快照一致；不提供强制绕过。回滚文案明确保留当前编辑草稿。

号码输入不会像源客户端那样静默丢弃非法 token；带引号的别名必须是有效 JSON 字符串行。两者是本地校验增强。生效时间支持含时区 ISO 时间，留空时随版本发布生效，设值后按 UTC 边界激活。未知运行能力由服务端 diagnostics 展示，不能保存配置后假称其已执行。

## 可重复验证

```powershell
Set-Location D:\liuhecai
node tools/research/admin_parser_replay.mjs
node tools/research/build_parser_styles.mjs
Set-Location frontend
node --test tests/adminParser.test.js
npm run test:admin-parser
npm run build
```

浏览器配置自动启动隔离 JSON 状态的 webman（8789）及 Vite（5174），结束后关闭；不要与其他使用同端口的浏览器套件并行。

本轮实际 **8 项专项单元 / 92 项完整前端单元 / 11 条浏览器通过**，153 模块生产构建通过。浏览器包含：

1. 13 菜单、41 类字段、草稿与生产差异、确认金标、发布与回滚后真实状态。
2. 保存响应丢失后同 payload/requestId 重试一次，无重复规则。
3. 并发版本冲突，保留未保存编辑，刷新后明确保存。
4. 未支持规则阻止试算/发布；号码非法片段拒绝与真实保存。
5. 金标新增/编辑/筛选、失败结果和不能应用的诊断方案。
6. 写入进行中阻止导航/退出，未保存编辑离开确认。
7. 迟到读取不能覆盖新状态；不完整 DTO 禁止写入。
8. 390px 规则编辑无页面/字段溢出；会话过期离开工作台。
9. 唯一停用规则的可验证修复实际启用；年度来源变化后同步快照、清空旧金标。
10. 首次进入金标自动运行一次，已有结果再次进入不重复；案例保存后使用新 revision 和独立 key，运行响应丢失时只重试金标，案例没有重复。
11. 实际后端全角原文的归一化证据和非空词元列表，逐项展示原文范围；JSON 默认折叠，390px 无页面横向溢出。

日志：`verification/admin-parser-unit.txt`、`admin-parser-all-unit.txt`、`admin-parser-browser.txt`、`admin-parser-build.txt`。截图：`local-admin-parser-rules-desktop.png`、`tryout-desktop.png`、`gold-desktop.png`、`gold-mobile.png`、`editor-mobile.png`、`evidence-desktop.png`、`evidence-mobile.png`（共同前缀 `verification/local-admin-parser-`）。桌面截图前滚动到顶部，避免固定侧栏位置污染比较。

## 参考重放与视觉边界

`admin_parser_replay.mjs` 已修复不存在的 `.parser-content`、旧加载选择器，完成 13 菜单合成重放；19 条本地请求、0 页面脚本错误、390px 页面宽等于视口。所有外部 origin 在请求路由中阻断；数据完全是 localhost 合成 fixture，`POST gold-tests` 也只返回本地预置数据，不调用源接口。父后台加载的部分非本模块 GET 保持未映射并明确返回 403，记录在 `evidence/admin-parser-offline.json`；它们不是源站错误。

已目视源/本地规则桌面及编辑/金标手机图，修正规则标题独立卡片、卡片间距、按钮、停用状态和字体，确认可读与无页面级横向溢出。不同数据、导航外壳、诊断文案和试算详情组织仍存在差异；这不是像素级等价验收。

本次已补齐自动金标行为，并将归一化原文、归一化前后文本、词元类型和 UTF-16 原文范围按源组件组织为可读列表；JSON 仅作为附加详情保留。试算还展示双版本、金额、原文、selector、展开和解释候选。源后台动态 targets/复杂 DSL、未支持规则执行与完整视觉一致性继续列为未完成范围。

词元专项首次真实运行发现 `QuickTraceService` 固定返回空 tokens，主代理已修复为解析器 AST 来源投影后，保留相同浏览器断言重跑通过；没有用前端重新分词或合成响应绕过此缺口。新桌面与手机证据卡片截图已目视检查。
