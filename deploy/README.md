# 网页部署入口

新安装请优先使用[详细部署手册](../docs/deployment-guide.zh-CN.md)：包含Ubuntu 24.04、MySQL账号与26项迁移、HTTPS、systemd、首次业务配置、备份恢复、升级以及Windows/宝塔对应说明。可复制的[生产环境模板](production.env.example)单独提供；已有站点不要覆盖原`.env`。

应用由Vue构建目录、webman API和状态存储组成。当前工作区预览是5180的Vite开发服务及8896的API；生产Nginx应读取`frontend/dist`，上游模板为127.0.0.1:8787。

已在Windows用真实Nginx验证模板、全部86个构建资产、登录、手工下注/幂等回读、SSE、19MiB图片保留/回读及请求大小限制；28项通过，进程和端口已释放。[实测结果](../docs/verification/nginx-deployment-20261128.json)包含具体版本、配置摘要和隔离目录。Linux/systemd、生产MySQL及TLS未由这轮测试证明。

另可运行完整参考结算闭环，包含保存七球、真实任务、441.20净额跨页面API回读、完成后重启、撤销及再次重启；[44项证据](../docs/verification/nginx-settlement-20261128.json)和[范围说明](../docs/nginx-settlement-implementation.md)保留。该样例是本地参考结算，不代表源站账本验证。

## 本地复验

在项目根目录执行：

```powershell
python tools/verification/fetch-nginx-windows.py
python tools/verification/verify-nginx-deployment.py
# 连同隔离结算/撤销验证
python tools/verification/verify-nginx-deployment.py --settlement
```

下载器使用nginx官方HTTPS发行包，固定版本和归档SHA256，落盘在`backend/runtime/verification-tools`。验证默认挑选两个空闲回环端口，使用随机JSON状态及附件目录；只结束自己启动的进程，不接管已有端口。报告中的端口是当次测试值，测试结束后不能继续访问。

若Linux机器已有PHP、Nginx和Python3，可用同一脚本验证本机dist/API代理；这是可执行入口，本工作区没有实际运行Linux分支：

```bash
python3 tools/verification/verify-nginx-deployment.py \
  --nginx /usr/sbin/nginx --mime-types /etc/nginx/mime.types
```

验证调用交付的`support\App::run()`，只在生成的PHP启动器中隔离`runtime_path()`，避免验证进程和已运行服务共用PID/日志目录。业务环境、状态、图片和安全sidecar均指向本次随机目录。OCR关闭，图片测试只证明接收和原图回读。

## 全新Linux安装

以下以`/srv/dafuhao`为例。需要PHP8.1+以及`pcntl/posix/mbstring/openssl/curl/fileinfo/pdo_mysql`，数据库要求MySQL8.0.16+；包内已有dist，只有重建前端才需要Node22+。先按[详细部署手册](../docs/deployment-guide.zh-CN.md)创建数据库、应用账号和迁移账号；迁移为001–026，当前设计84表。

```bash
cd /srv/dafuhao/frontend
npm ci
npm run build
cd ../backend
php composer.phar install --no-dev --prefer-dist --optimize-autoloader
test -e .env || cp .env.example .env
```

编辑`.env`：设置本站自己的入口、业务/管理员账号和密码、随机APP_KEY、APP_ORIGIN、MySQL连接；设置APP_ENV=production、APP_DEBUG=false、DB_DRIVER=mysql、BILLING_DEMO_MODE=false、ALLOW_DEMO_SEED=false。模板仅监听HTTP；完成HTTPS接入后设置COOKIE_SECURE=true，HTTP本地调试则使用false。

用迁移账号运行以下命令，完成后把数据库连接改回应用账号，再启动服务。首次启动仍初始化本地示例期次/业务员，实际录单前应通过管理员页面核对期次、数据源及玩法配置；这不是源站业务数据库导入。

```bash
cd /srv/dafuhao/backend
mkdir -p runtime/logs storage
php scripts/migrate.php
php start.php start
```

前台检查后停止该进程，再安装`dafuhao.service`。先创建专用dafuhao用户，并只把runtime和storage的写权限交给它；`.env`可用root:dafuhao、0640，代码保持只读。不要在前台服务仍占用8787时启动第二套服务。

```bash
cd /srv/dafuhao
sudo install -m 0644 deploy/dafuhao.service /etc/systemd/system/dafuhao.service
sudo systemctl daemon-reload
sudo systemctl enable --now dafuhao
sudo systemctl status dafuhao
curl --fail http://127.0.0.1:8787/health
```

把`nginx.conf`中的域名、dist路径和上游端口改为部署值，安装在Nginx的http上下文；Nginx用户需要读取dist及其父目录。启用前执行`nginx -t`，再reload。模板保留Vue history回退、缺失asset404、私有路径拒绝、SSE不缓冲及32MiB请求上限；HTTPS证书需在部署机器另行配置。

升级前备份MySQL及私有附件，排空录单/结算/删除任务，成套发布需要变更的PHP与完整dist，应用新增迁移后完整重启webman。修改`.env`也需完整restart；reload不重新加载主进程环境。恢复步骤及各模块兼容条件见[详细部署手册](../docs/deployment.md)和[网页交付](../docs/web-delivery.md)。不要把工作区验证状态、缓存的Windows运行包或源站账号配置复制到正式运行数据目录。
