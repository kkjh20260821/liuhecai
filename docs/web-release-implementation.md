# 可下载源码与运行包

当前232835包包含本页模块与[投注来源弹窗对齐](data-center-source-dialog-implementation.md)，此前包及其验收结果保留。

此页保留220840首版包验收。当前230728包含手工下注路径、组合确认和香港休市提醒，下载和新验包见[最新交付](manual-flow-implementation.md)及[当前发行汇总](verification/web-release-summary-20261128.json)。

2026-11-28。按[打包前契约](release-bundle-contract.md)，已生成独立可移交包：[dafuhao-web-20261127-220840.zip](../releases/dafuhao-web-20261127-220840.zip)，3,729,479字节、916个文件；[SHA256校验文件](../releases/dafuhao-web-20261127-220840.zip.sha256)。文件名时间为UTC，清单记录相同UTC创建时间。

SHA256：`b2149b730b619b3daf67495d500c26c7ee30ca1733bb1164f2afca6c7e483c7d`。

交付内容包含完整Vue src/public和当前dist、webman app/config/support、锁定PHP vendor及第三方license、Composer、001–025迁移、运行seed/CA/Windows辅助脚本和必要运维CLI。前后端应用源码逐字节复制，生产代码没有因打包修改。包内独立README、RUNBOOK、MODULES、BETTING和LIMITATIONS提供安装、分模块入口、下注结算步骤和剩余差异。

`frontend/package.json`只保留发行包中可执行的dev/build/preview/test，依赖及锁不改。188项单元测试全部保留；安全/路由/生肖fixture只提取所用字段，补货四个纯函数保留其固定静态HomeView及片段摘要。来源路径、原文件SHA256和提取说明均在`RELEASE-MANIFEST.json`，不将提取数据冒称完整源证据。

真实.env、日常或验证状态、附件、日志、会话、node_modules、客户端包及整批研究抓包没有打入ZIP。构建时通过临时环境传入源账号标识作额外禁止扫描，报告只保留0匹配，不记录标识值。包内`.env.example`的公开演示值供新环境预览，不是原站账号。

在全新解压目录[实际验包结果](verification/web-release-validation-original-package-20261128.json)16项通过（本页记录首个包；后续包单独留存逐包构建/验证记录）：

- 解压前检查ZIP成员唯一、路径和总大小，解压后逐文件核验SHA256。
- 完整应用源码及25份迁移与工作区字节一致，Composer manifest valid。
- 独立npm ci安装锁定依赖；188项单元通过，Vite构建212模块。
- 重新构建后的88个dist文件与发行包预构建产物逐字节一致。
- 从包自带vendor启动真实webman，匿名401，随机新账号登录，实际保存两注30元；同请求回执复用，持久订单只有1单，最终结算仍未知。
- 结束所拥有的webman进程后，运行生成目录以外的所有清单文件再次校验通过，原ZIP哈希不变。

验证日志在报告指向的`releases/validation-.../verification`，npm缓存和运行生成数据仅存在该验证目录，不会回写ZIP。初次clean-manifest因测试日志写进解压根导致意外文件检查失败；将验证日志放在包外的同级目录后完整复验通过，初始记录保留为`web-release-validation-initial-20261128.json`。

工作区重建及复验命令：

```powershell
python tools/release/build-web-release.py
python tools/release/verify-web-release.py
```

构建器只从显式白名单读取，每次创建新时间戳ZIP，不覆盖旧发行包；可用`--output releases/<新名字>.zip`。`DFH_RELEASE_FORBIDDEN_TOKENS`可临时配置额外禁止标识，用`|`分隔；不要把该环境值写入配置或命令日志。验包器默认读取最新构建报告，也可使用`--archive`指向releases内的指定包。

收件人解压后在包根执行：

```powershell
python tools/release/verify-manifest.py
# 安装依赖和生成运行状态后
python tools/release/verify-manifest.py --allow-generated
```

哈希清单提供文件完整性检查，不是数字签名。收件人还应核对独立校验文件中的ZIP摘要。验证覆盖Windows本地JSON运行，不替代目标Linux/MySQL/TLS部署，也不证明源站非零账本或全站等价。正式资金、源争议单持久化等限制已随包说明。
