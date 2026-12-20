# Vue + PHP webman 网页交付包

本包包含可编辑的Vue源码、预构建网页、webman源码及PHP依赖、25份数据库迁移和运行说明。仅网页端。

- [安装与运行](RUNBOOK.md)：全新本地预览、MySQL及Nginx部署。
- [模块索引](MODULES.md)：页面、前后端代码及数据库入口。
- [下注与结算](BETTING.md)：操作顺序、参考赔率口径和撤销。
- [当前限制](LIMITATIONS.md)：源站证据不足和未实现的等价范围。

解压后可先执行 `python tools/release/verify-manifest.py`，核对包内文件的SHA256。`RELEASE-MANIFEST.json`记录工作区文件来源、发行版元数据调整和离线测试fixture的提取字段。运行生成状态或安装node_modules后可追加 `--allow-generated`，这只允许文档列出的运行目录；源码哈希仍须一致。

预构建网页位于`frontend/dist`，PHP依赖位于`backend/vendor`。源码编译需要Node22+，API需要PHP8.1+。本包不带本站运行密码或业务数据；`.env.example`中的公开演示值仅供全新本地预览。

当前本地参考结算与下注流程可运行，源站非零账务、争议单写入及全站等价仍未完成证明。详细边界见LIMITATIONS.md。
