# 规则编辑器：分类切换与条件说明对齐

2026-11-27。覆盖网页后台“规则配置”的编辑表单；不增加PHP解析类别，不推断缺失的服务端DSL。

## 依据与行为

当前存档发布组件 AdminDashboardView-_3XljjCF.js 中的分类watcher、条件getter和表单说明给出了确定的客户端行为。已在loopback实际运行该组件，给它合成的目标目录，逐步切换分类和条件，记录在[源组件回放](evidence/parser-editor-source-2026-11-27.json)。全部成功API读取为GET，外网请求为0、页面异常为0，没有保存规则。无关后台初始化请求返回合成403，列于unknownApi。

| 触发 | 发布组件观察 | 本地修正 |
|---|---|---|
| 切换到CONTEXTUAL_TOKEN_ROLE | 清条件/金额范围；目标仍存在于服务器目录时保留，否则清空 | 修正此前无条件清空目标 |
| 切换到普通PLAY_FAMILY_ALIAS后再切回 | 保留原有目标模型 | 取消本地额外清空目标 |
| 切换到条件玩法族 | 只保留合法玩法族目标；金额范围允许空、EACH_COMBINATION、PACKAGE_TOTAL | 保持此约束，避免误套到普通玩法族 |
| trailingZodiacDrag条件回显 | field匹配、operator为EQ、value严格为true时选择后置拖 | 补齐operator判断，NE true不会误显为后置拖 |
| 上下文角色/条件具体玩法表单 | 展示结构成立、不匹配、明示计价、胆拖、review/compound说明 | 补齐缺失的两段说明 |

修改文件是 frontend/src/components/AdminParserRules.vue。服务端实际目录仍由API返回；测试中的SYNTHETIC_CONTEXT、LIAN_MA仅是合成选项，不代表恢复了源端目录，也不开放对应解析能力。未支持的规则仍由现有诊断阻止试算和发布。

## 复现

~~~powershell
Set-Location D:\liuhecai
node tools/research/verify_parser_editor_source.mjs
Set-Location frontend
npm run test:admin-parser
npm test
npm run build
~~~

源组件回放监听127.0.0.1:8900并自动关闭；本地浏览器套件使用独立5174/8789，须与其他浏览器套件顺序运行。新用例检查合成目录的保留/清空、合法范围保留、EQ/NE条件、JSON选择回写、普通玩法族返回后的目标、复核/拒绝常量及390px页面宽度；关闭草稿而不持久化合成目标。

规则工作台浏览器14/14、单元154/154及194模块生产构建通过；完整结果见[增量验证记录](verification/parser-editor-alignment-2026-11-27.json)。本轮不改数据库或PHP，不需要重启后端；5180开发预览已确认提供当前组件代码，正式环境发布完整新dist。回退恢复上一版完整dist。

## 分析工具的范围

REA静态分析选择的是早期存档 AdminDashboardView-DsqiYWN1.js，解析成功，未执行bundle；图有节点预算且41个文件未被选入，不能据此声称全包语义完整。两版后台整包hash不同；独立抽取的完整解析组件与API包装部分完全一致，均为53621字节、SHA-256为a9c43d6530055cbb71afed05e39d07fd27d86e212e2bbc144c033d55f56c4510。动态回放最终使用最新存档整个资源目录及入口，后台文件hash与其manifest一致。完整Evidence压缩保留为 verification/parser-editor-rea-2026-11-27.json.gz，摘要见[REA记录](verification/parser-editor-rea-summary-2026-11-27.json)。本次使用已有CLI完成分析，未修改工具注册配置。

条件玩法族/具体玩法的后端执行仍不能从客户端说明完整恢复；源端目标目录、条件DSL及其最终入单结果缺少运行证据。本轮证明编辑器行为对齐，不证明这些复杂规则已可执行或全站等价完成。
