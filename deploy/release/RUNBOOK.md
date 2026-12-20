# 安装与运行

## 全新Windows本地预览

要求PHP8.1+及json、mbstring、openssl、curl、fileinfo；Node22+用于源码开发。包内已包含锁定的PHP vendor，正常解压无需再次下载。下面仅针对全新目录；已有站点须先备份和核对端口。

```powershell
Set-Location .\backend
Copy-Item .env.example .env
php windows.php
```

另开终端，在包根目录执行：

```powershell
Set-Location .\frontend
npm ci
npm run dev -- --host 127.0.0.1
```

打开`http://127.0.0.1:5173`，API默认8787。全新公开演示配置是入口`local-demo-gate`、账号`demo@example.test`、密码`ChangeMe_12345`；本地后台路径`/dfh-control-75d3957c717019e8`，账号`admin@example.test`、密码`ChangeAdmin_12345`。对外部署前在.env设置自己的入口、业务/管理员凭据、随机APP_KEY和APP_ORIGIN；初始化管理员成功登录后密码哈希持久化，后续改.env不会重置密码。

JSON模式首次启动初始化本地示例业务员、玩法目录和固定期次，不代表导入源站数据；真实使用前核对后台的期次、开奖结果和配置。运行文件在backend/runtime、backend/storage；保留其私有访问权限。

```powershell
# 修改Vue后重新构建
Set-Location .\frontend
npm test
npm run build
```

## MySQL8安装

使用MySQL8.0.16+，PHP启用pdo_mysql。创建独立utf8mb4数据库和应用/迁移账号，不让API使用数据库root。示例：

```sql
CREATE DATABASE dafuhao_rebuild CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dafuhao_app'@'127.0.0.1' IDENTIFIED BY 'replace-app-password';
GRANT SELECT, INSERT, UPDATE, DELETE ON dafuhao_rebuild.* TO 'dafuhao_app'@'127.0.0.1';
CREATE USER 'dafuhao_migrator'@'127.0.0.1' IDENTIFIED BY 'replace-migration-password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON dafuhao_rebuild.* TO 'dafuhao_migrator'@'127.0.0.1';
```

在backend/.env配置DB_HOST/PORT/NAME/USER/PASSWORD，先使用迁移账号：

```bash
cd backend
php scripts/migrate.php
```

迁移001–026，新库设计84表；迁移器保存校验摘要并互斥执行，已应用迁移不可修改。完成后设DB_DRIVER=mysql，换回应用账号，再启动webman。全新启动会初始化兼容app_state及关系投影；已有库必须先在副本验证，不用种子覆盖历史数据。

本版新增026迁移，将活动当前期指针改为可空。已有MySQL库必须先备份并运行迁移，然后更新代码和重启；JSON不需要DDL。新整期清理最终事务会移除期号和开奖结果，删除当前期后需由管理员明确恢复，旧版本不支持这种空态。旧已完成清理任务不会在升级时自动补删历史期次。

此前MySQL业务员新增/编辑的微秒版本令牌投影修复继续保留。升级后完整重启webman，在隔离验收账号新增/编辑业务员，确认配置可回读且版本更新；用原单快照核对结算，更新当前赔率不会重算旧单。

## Linux及Nginx

需要PHP8.1+，额外启用pcntl、posix；使用专用dafuhao服务用户，允许它写backend/runtime和backend/storage，代码及dist只读。部署路径示例`/srv/dafuhao`。

```bash
cd /srv/dafuhao/backend
test -e .env || cp .env.example .env
mkdir -p runtime/logs storage
# 配置数据库并运行迁移后先前台检查
php start.php start
```

完成前台检查并停止后，安装`deploy/dafuhao.service`：

```bash
sudo install -m 0644 /srv/dafuhao/deploy/dafuhao.service /etc/systemd/system/dafuhao.service
sudo systemctl daemon-reload
sudo systemctl enable --now dafuhao
curl --fail http://127.0.0.1:8787/health
```

Nginx使用`deploy/nginx.conf`，在http上下文载入；替换域名、dist路径和上游端口，`nginx -t`后reload。模板仅HTTP，TLS证书需另行配置，完成HTTPS后设置COOKIE_SECURE=true。APP_ORIGIN使用实际浏览器入口，受信单代理设置SECURITY_TRUSTED_PROXIES。生产建议APP_ENV=production、APP_DEBUG=false、DB_DRIVER=mysql、BILLING_DEMO_MODE=false、ALLOW_DEMO_SEED=false。

当前已有Windows真实Nginx对dist/API的部署和参考结算验证；本发行包未宣称Linux/systemd/TLS现场验收完成。

## 升级与恢复

排空快捷/OCR、结算、删除和统计任务后，备份数据库/JSON、私有原图与反馈附件及安全sidecar。成套更新PHP和完整dist，应用新增迁移，完整重启webman主进程。.env变化也需restart；reload不能替换主进程继承环境。恢复时配套恢复代码和对应备份，不覆盖之后新增的合法订单；数据库迁移和已持久化的新状态不宜向旧逻辑盲目回退。
