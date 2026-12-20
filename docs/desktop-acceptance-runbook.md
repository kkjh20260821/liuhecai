# 生产配置验收

在正式部署前运行：

```powershell
node tools/verify-production-env.cjs backend/.env
```

脚本检查生产模式、HTTPS、64 位 `APP_KEY`、MySQL、Secure Cookie、关闭演示种子、关闭演示计费、未残留占位凭据，以及至少 32 字符的 `DFH_WECHAT_INGEST_KEY`。发现录单维护锁时会输出 warning。

## 桌面来源与发行包验收

```powershell
Set-Location desktop
npm run test:release
npm run dist
npm run test:smoke
```

`npm run dist` 会重建安装版和免安装版，随后检查 ASAR 内容。当前包包含：

- SQLite / HTTP callback 收件源
- Hook source、工具清单、版本门禁和回调服务
- 解密桥接 source、握手、SSE 游标和撤回映射
- GWPad 与车载适配器
- 持久化收件队列

Hook 和解密模块需要外部组件、真实微信进程或真实桥接服务；没有对应环境时，发行包保持模块可用但不会伪造登录状态。

## 升级回退验收

1. 完整退出 0.2.1，备份 Electron 用户目录下的 `wechat-delivery`。
2. 启动 0.2.2，确认相同服务器、业务账号和微信账号，检查待补推、失败、异常行和游标。
3. 新增一条测试消息，确认只生成一条收件记录和一笔订单。
4. 退出 0.2.2，另存新版队列目录。
5. 恢复 0.2.1 队列备份，启动旧版，核对旧版可读性和未投递记录。
6. 比较升级前后订单、收件、游标和待补推数量，确认没有同时运行两个版本。

真实微信扫码、正式 MySQL、HTTPS、iPad Token、车载 license 和生产 worker 需要在对应环境执行上述入口；本地验收不会替代这些外部条件。
