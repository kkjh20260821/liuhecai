# Nginx真实代理交付验证

2026-11-28。交付的`deploy/nginx.conf`已通过真实Nginx、当前Vue dist和隔离webman的端到端验证。原模板无需修改；新增了[简明运行入口](../deploy/README.md)、官方运行包获取工具和可重放的代理验证脚本。

依据[验证前契约](nginx-deployment-contract.md)，本轮没有连接源站或日常8896。当前机器Docker不可用，`wsl --list`退出1并返回安装器用法，未获得Linux执行环境；实际运行的是Windows Nginx1.30.8及本机PHP。源于[官方发行页](https://nginx.org/en/download.html)的ZIP地址及归档/二进制SHA256见[运行包记录](verification/nginx-runtime-20261128.json)。获取工具固定归档摘要并检查解压成员路径，不声称进行过独立PGP验证。

[最终报告](verification/nginx-deployment-20261128.json)28项通过：

- 原Nginx server块完成语法检查，/health确实返回webman JSON。
- 首页及/sales、/bet-details、/issues读取同一构建HTML。
- 全部86个构建资产逐一字节比对，JS/CSS MIME及immutable缓存正确，缺失资产404。
- 点路径及私有附件/下载路径不静态暴露，匿名API401。
- 通过Nginx登录取得HttpOnly/SameSite Cookie，实际保存两注共30元；相同请求回执复用，只存在1单，待结算净额仍未知。
- 两个SSE接口在5秒内收到ready，无须等完整流结束。
- 合法PNG原图19,923,032字节，base64 JSON经代理创建成功，认证回读SHA256一致；仅留存原图、不执行OCR，也不额外产生投注。
- 声明33MiB的Content-Length在发送正文前被Nginx413拒绝。此项是header上限验证，不声称发送过33MiB正文。
- 注销后恢复401；模板文件不变；测试拥有的进程停止、两个端口释放，日常37业务键及28单/12业务员/2反馈保持。

在 `D:\liuhecai` 执行：

```powershell
python tools/verification/fetch-nginx-windows.py
python tools/verification/verify-nginx-deployment.py
```

脚本默认由系统挑选空闲端口，可用`--api-port`及`--proxy-port`指定未占用的高端口；拒绝复用日常/浏览器专项端口。原模板只替换监听地址/端口、server_name、dist路径及上游端口，main/events/http外围补齐独立PID、日志、mime和临时目录。生成的PHP启动器通过框架支持的同名helper入口仅隔离runtime_path，再执行交付的App::run；防止Linux验证与现有服务共用PID文件。JSON、sidecar及原图均保留在最终报告指向的随机目录，可直接检查配置和日志。

初次验证目录缺少Nginx默认临时目录；另一次探针只读取了重复Cache-Control中的第一项。修正验证容器目录及多值响应头读取后通过，初始报告保留在[目录失败](verification/nginx-deployment-initial-20261128.json)和[响应头探针](verification/nginx-deployment-header-probe-20261128.json)。最终配置按原始UTF-8字节写入，renderedSha256来自实际文件，避免Windows换行转换使记录摘要偏离运行文件。

Linux机器可执行：

```bash
python3 tools/verification/verify-nginx-deployment.py \
  --nginx /usr/sbin/nginx --mime-types /etc/nginx/mime.types
```

本会话未运行Linux分支、systemd或TLS。代理验证用JSON隔离状态，不替代既有MySQL迁移/事务验证，也不证明源站非零资金等价。没有产品PHP、Vue、DDL、模板或日常进程配置变更，解析引擎仍v16；汇总及边界见[模块记录](verification/nginx-deployment-summary-20261128.json)。
