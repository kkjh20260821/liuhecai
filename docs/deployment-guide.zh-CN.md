# 网页版详细部署手册

适用版本：2026-11-28，Vue 3 + PHP webman 2.1，迁移001–026，新库84张表。本文以 Ubuntu 24.04 LTS、单台服务器、本机MySQL为例；末尾提供Windows本地运行与宝塔面板注意事项。

生产建议采用 **Nginx + PHP CLI/webman + MySQL 8 + HTTPS**。Nginx直接提供Vue构建文件，将`/api/`转发到webman。无需配置PHP-FPM来运行本项目。

本文使用的示例域名为`bet.example.com`，必须替换成你自己的域名。服务器命令均为Bash；标注“本机PowerShell”的命令在当前Windows电脑运行。需要sudo权限。

## 1. 部署内容与验收范围

| 项目 | 内容 |
|---|---|
| 推荐源码包 | `dafuhao-web-20261128-094343.zip`，约3.85MB |
| 包SHA-256 | `32650a485ad3dff89f1489d0344003025d629f4f85e0cd1eb175e2628c51464f` |
| 应用目录 | `/srv/dafuhao` |
| 对外入口 | `https://bet.example.com`，80/443端口 |
| webman | `127.0.0.1:8787`，仅本机代理访问 |
| MySQL | `127.0.0.1:3306`，库`dafuhao_rebuild` |
| 网页管理入口 | `/dfh-control-75d3957c717019e8` |
| 服务账户 | Linux用户`dafuhao`，无交互登录 |
| 进程管理 | systemd，服务名`dafuhao` |
| 数据文件 | MySQL全库 + `backend/storage/`私有附件 + `backend/.env` |

源码包已包含`frontend/dist`和PHP `vendor`，直接部署不需要Node.js；修改前端时才安装Node并重新构建。包内不含工作区的28笔预览订单、源站密码或运行会话；首次安装不会迁入现有预览数据。

本轮已有Windows真实Nginx→webman→MySQL验证，覆盖29种玩法、140笔原单、280次逐注金额核对、4轮结算/撤销，以及失败回滚、复核、CSV和图片对账。49个不同网页用例已覆盖，其中1例同步等待调整后单独复跑通过。Linux/systemd及公网HTTPS需要在目标服务器按本文现场验收。

本项目结算采用已验证的本地参考规则；源站非零财务公式并未证实。本地普通下注、结算与订阅钱包是不同模块，不会把结算派奖自动当作订阅充值。支付渠道、原生客户端、微信客户端采集不在本次部署范围。

## 2. 服务器与网络准备

建议起步配置：64位Linux，2核CPU、4GB内存、40GB SSD。该配置是部署建议，不是压测容量结论；数据库备份、图片、日志应单独预留容量。

需要：

- PHP CLI 8.1及以上；Ubuntu 24.04可使用仓库PHP 8.3。
- MySQL 8.0.16及以上，使用InnoDB和utf8mb4；本文不以MariaDB代替MySQL。
- Nginx；Python 3用于包完整性检查，Node.js 22仅在需要源码构建时使用。
- PHP扩展：`pcntl`、`posix`、`mbstring`、`openssl`、`curl`、`fileinfo`、`pdo_mysql`、`json`。

域名A记录指向服务器公网IPv4；只有配置了可用IPv6时才添加AAAA。云安全组与系统防火墙开放80/443和实际SSH端口，不向公网开放3306/8787。如果SSH使用非22端口，先允许实际端口再启用防火墙。

```bash
sudo apt update
sudo apt install -y nginx mysql-server unzip rsync python3 curl ca-certificates \
  php-cli php-mysql php-mbstring php-curl php-xml php-zip \
  certbot python3-certbot-nginx
sudo systemctl enable --now mysql nginx
sudo timedatectl set-timezone Asia/Shanghai
timedatectl status
php -v
mysql --version
nginx -v
```

检查CLI扩展和64位整数；它必须输出`OK`。不要以面板中的PHP-FPM扩展列表代替此检查。

```bash
php -r '$need=["pcntl","posix","mbstring","openssl","curl","fileinfo","pdo_mysql","json"]; $bad=array_filter($need,fn($x)=>!extension_loaded($x)); if(PHP_INT_SIZE!==8||$bad){fwrite(STDERR,"64-bit PHP required; missing: ".implode(",",$bad).PHP_EOL);exit(1);} echo "OK\n";'
php --ini
php -r 'echo "disable_functions=",ini_get("disable_functions"),PHP_EOL;'
```

webman需要CLI进程控制能力；不能禁用其所需的`pcntl_*`、`posix_*`、`stream_socket_server`等函数。Windows资源探测和OCR用到的外部进程能力，不应照搬成Linux OCR依赖。

如使用UFW且SSH为默认端口：

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'
sudo ufw status
# 先确认SSH规则正确，再执行：
sudo ufw enable
```

已有防火墙策略时按现有规则管理，不重复启用另一套。

## 3. 上传、校验与解压

当前电脑需要上传两个文件：源码ZIP，以及本次单独提供的部署资料ZIP。部署资料ZIP包含本文与配置模板，不包含凭据。

在本机PowerShell运行，替换服务器地址和SSH用户：

```powershell
Get-FileHash D:\liuhecai\releases\dafuhao-web-20261128-094343.zip -Algorithm SHA256
scp D:\liuhecai\releases\dafuhao-web-20261128-094343.zip deployuser@YOUR_SERVER:/tmp/
scp D:\liuhecai\releases\dafuhao-deployment-guide-20261128.zip deployuser@YOUR_SERVER:/tmp/
```

在服务器运行，以下安装过程只适用于**全新且不存在的目录**，不会覆盖已有站点。逐步检查输出，任一校验或命令失败先停下来修复，不继续执行后续启动/切换命令：

```bash
cd /tmp
echo '32650a485ad3dff89f1489d0344003025d629f4f85e0cd1eb175e2628c51464f  dafuhao-web-20261128-094343.zip' | sha256sum -c - || exit 1
test ! -e /srv/dafuhao || { echo '/srv/dafuhao 已存在：停止全新安装，改走升级流程'; exit 1; }
test ! -e /srv/dafuhao-web || { echo '/srv/dafuhao-web 已存在：先核对现有目录'; exit 1; }
sudo mkdir -p /srv
sudo unzip /tmp/dafuhao-web-20261128-094343.zip -d /srv
sudo test -d /srv/dafuhao-web/backend
sudo mv /srv/dafuhao-web /srv/dafuhao
cd /srv/dafuhao
python3 tools/release/verify-manifest.py --root /srv/dafuhao
sudo install -d -o root -g root -m 0700 /var/lib/dafuhao/releases
sudo install -m 0600 /tmp/dafuhao-web-20261128-094343.zip \
  /var/lib/dafuhao/releases/dafuhao-web-20261128-094343.zip
```

期望`passed=true`，`contentErrors=[]`、`unexpectedFiles=[]`。在创建`.env`、安装额外文件或重建依赖之前执行此检查；它证明包内文件完整性，不替代业务验收。

部署资料单独解压，避免改变原源码包的完整性清单：

```bash
test ! -e /tmp/dafuhao-deployment-guide || { echo '部署资料目录已存在，请先核对'; exit 1; }
unzip /tmp/dafuhao-deployment-guide-20261128.zip -d /tmp
ls /tmp/dafuhao-deployment-guide
```

如果网络上传中断或校验不同，重新上传原ZIP，不继续安装损坏的文件。

## 4. 创建运行用户与目录权限

```bash
id dafuhao >/dev/null 2>&1 || sudo useradd --system --user-group \
  --home-dir /srv/dafuhao --shell /usr/sbin/nologin dafuhao
sudo chown -R root:root /srv/dafuhao
sudo find /srv/dafuhao -type d -exec chmod 0755 {} +
sudo find /srv/dafuhao -type f -exec chmod 0644 {} +
sudo install -d -o dafuhao -g dafuhao -m 0700 \
  /srv/dafuhao/backend/runtime /srv/dafuhao/backend/runtime/logs \
  /srv/dafuhao/backend/storage \
  /srv/dafuhao/backend/storage/feedback-attachments \
  /srv/dafuhao/backend/storage/image-cases
sudo chown -R dafuhao:dafuhao /srv/dafuhao/backend/runtime /srv/dafuhao/backend/storage
sudo chmod -R go-rwx /srv/dafuhao/backend/runtime /srv/dafuhao/backend/storage
```

这样Nginx可以读取`frontend/dist`，服务只对runtime/storage可写。不要把整个项目设为777，也不要把整个backend设为站点公开根目录。自定义私有附件路径时须另行授权并加入备份。

## 5. 创建数据库与独立账号

先分别生成应用密码、迁移密码；保存到你的密码管理工具，后文替换占位符。不使用源站登录信息作为本站默认凭据。

```bash
openssl rand -hex 24
openssl rand -hex 24
sudo mysql
```

在MySQL控制台执行下面SQL，先替换两个`REPLACE_*`密码。应用运行账号只获得读写权限，迁移账号负责DDL。

```sql
CREATE DATABASE dafuhao_rebuild CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dafuhao_app'@'127.0.0.1' IDENTIFIED BY 'REPLACE_APP_DB_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE
  ON dafuhao_rebuild.* TO 'dafuhao_app'@'127.0.0.1';
CREATE USER 'dafuhao_migrator'@'127.0.0.1' IDENTIFIED BY 'REPLACE_MIGRATION_DB_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
  ON dafuhao_rebuild.* TO 'dafuhao_migrator'@'127.0.0.1';
SHOW GRANTS FOR 'dafuhao_app'@'127.0.0.1';
EXIT;
```

MySQL的`localhost`与`127.0.0.1`账号匹配、socket/TCP连接含义不同；本文全程使用`DB_HOST=127.0.0.1`。若复用已有数据库，跳过本节新建SQL，先备份并走升级步骤。

## 6. 配置backend/.env

复制本次随部署资料提供的模板：

```bash
sudo install -o root -g dafuhao -m 0640 \
  /tmp/dafuhao-deployment-guide/deploy/production.env.example \
  /srv/dafuhao/backend/.env
openssl rand -hex 32
sudoedit /srv/dafuhao/backend/.env
```

模板中每个`REPLACE_`都必须替换。`APP_KEY`使用上一条命令生成的64位十六进制值；密码建议使用独立随机ASCII字符串，不含空白、`#`、引号或`$`，避免手工dotenv转义错误。

重点配置：

| 配置 | 本文设置 | 含义 |
|---|---|---|
| APP_ENV / APP_DEBUG | production / false | 生产环境不返回内部错误详情 |
| APP_ORIGIN | `https://bet.example.com` | 浏览器实际入口，含协议，不带路径 |
| APP_HOST / APP_PORT | 127.0.0.1 / 8787 | 只接受本机代理 |
| APP_KEY | 随机64位十六进制 | 签名身份，升级时保留 |
| DB_DRIVER | mysql | 不以JSON存储正式订单 |
| DB_USER / DB_PASSWORD | dafuhao_app / 应用密码 | 运行时权限 |
| DEMO_ACCESS_CODE | 本站入口口令 | 名称沿用DEMO，但仍由入口验证读取 |
| DEMO_LOGIN / DEMO_PASSWORD | 本站业务初始账号/密码 | 只在首次身份建立时使用 |
| DEMO_ADMIN_LOGIN / DEMO_ADMIN_PASSWORD | 独立管理员账号/密码 | 首次管理身份初始化 |
| COOKIE_SECURE | true | HTTPS Cookie；HTTP本地预览用false |
| ALLOW_DEMO_SEED | false | 禁止手工运行演示seed脚本 |
| BILLING_DEMO_MODE | false | 关闭模拟订阅/钱包流程 |
| ACCOUNTING_DEMO_CODE | 空 | 禁用固定演示财务访问码 |
| RECORDING_BLOCKED_UNTIL | 4102444800 | 首装暂停录单，完成配置后清空 |
| QUICK/SETTLEMENT/DELETION/DOCUMENT_STATISTICS_WORKER_ENABLED | true | 快捷、结算、删除、统计任务推进 |
| LOTTERY_SYNC_ENABLED | false | 默认不开启自动采集 |
| IMAGE_OCR_ENGINE | 空 | Linux不使用Windows OCR；仍可保存原图手工处理 |
| SECURITY_TRUSTED_PROXIES | 127.0.0.1/32,::1/128 | 本文单机Nginx代理 |
| SECURITY_ALLOWED_HOSTS / DOMAIN_PLATFORM_HOSTS | bet.example.com | 实际本站入口 |

模板还保留当前默认导出额度1888、邀请名额5等本地初始配置，它们并不是源站条款。按实际业务需求核对这些值。

**重要初始化行为：** `ALLOW_DEMO_SEED=false`只限制`seed-demo.php`，不会阻止空数据库在首次实例化`MySqlStore`时创建基础状态。本项目会初始化固定演示期次、示例业务员、玩法及参考套餐。开放录单前必须通过后台核对或整理，不会按系统日期自动生成真实期号。首次业务/管理员成功登录后密码哈希持久化，之后改`.env`不会重置已保存密码；请用网页改密功能。

核查是否还有占位符，此命令只输出行号，不打印密码值：

```bash
sudo awk '/^[[:space:]]*#/{next} /REPLACE_/{print "未替换配置：第 " NR " 行"; bad=1} END {exit bad}' /srv/dafuhao/backend/.env
sudo stat -c '%a %U:%G %n' /srv/dafuhao/backend/.env
```

期望无“未替换配置”，权限为`640 root:dafuhao`。不要把`.env`上传到公共站点目录或提交给前端。

## 7. 执行数据库迁移

直接使用包内vendor即可。可先进行平台依赖检查，不需要重新安装依赖：

```bash
cd /srv/dafuhao/backend
php composer.phar check-platform-reqs --no-dev
```

用迁移账号临时覆盖进程环境运行迁移，不把迁移密码写进命令行参数。Bash `read -s`不会显示输入；已有环境值优先于dotenv文件。

```bash
cd /srv/dafuhao/backend
read -rsp 'Migration DB password: ' DB_PASSWORD; echo
export DB_USER=dafuhao_migrator DB_PASSWORD
sudo --preserve-env=DB_USER,DB_PASSWORD -u dafuhao php scripts/migrate.php
# 再运行一次应全部SKIP，用于验证迁移幂等与摘要
sudo --preserve-env=DB_USER,DB_PASSWORD -u dafuhao php scripts/migrate.php
unset DB_USER DB_PASSWORD
```

首次应输出26条`APPLIED`，第二次26条`SKIP`。当前026为当前期指针允许为空的迁移；不能漏跑后直接使用整期删除功能。迁移文件有校验摘要，已应用文件不可随意修改。

检查：

```bash
sudo mysql -e "SELECT COUNT(*) AS migrations FROM dafuhao_rebuild.schema_migrations;"
sudo mysql -e "SELECT COUNT(*) AS tables_count FROM information_schema.tables WHERE table_schema='dafuhao_rebuild' AND table_type='BASE TABLE';"
sudo mysql -e "SELECT name FROM dafuhao_rebuild.schema_migrations ORDER BY name;"
```

期望26个迁移、84张表。新库此时`app_state`尚可为空，第一次启动或健康访问会初始化基础状态。迁移命令失败时先记录错误、清除临时环境值并修复，不启动服务；成功后确认使用`.env`中的应用账号。**不要执行`seed-demo.php`或smoke脚本来“初始化正式数据”。**

表结构中既有`app_state`兼容状态，也有订单、明细、期次、财务回执等关系投影。不是所有功能都只写单独业务表，备份必须包含全库，不可只导出`orders`。

## 8. 安装systemd服务

使用源码包中的模板。它以前台方式启动webman，由systemd监管；不要在systemd命令后加`-d`。

```bash
sudo install -m 0644 /srv/dafuhao/deploy/dafuhao.service /etc/systemd/system/dafuhao.service
sudo systemctl daemon-reload
sudo systemctl enable --now dafuhao
sudo systemctl status dafuhao --no-pager -l
curl --fail --silent --show-error http://127.0.0.1:8787/health
sudo ss -lntp | grep ':8787'
```

健康返回应包含：

```json
{"code":"0","message":"ok","data":{"status":"ok","service":"dafuhao-rebuild-api","storage":"mysql"}}
```

监听地址应为`127.0.0.1:8787`。如果返回`storage=json`，先修正`.env`并完整重启，不继续录单。健康成功不能证明队列、外部数据源或财务流程已验收。

常用命令：

```bash
sudo systemctl restart dafuhao
sudo systemctl stop dafuhao
sudo systemctl start dafuhao
sudo journalctl -u dafuhao -n 100 --no-pager
sudo journalctl -u dafuhao -f
sudo tail -n 100 /srv/dafuhao/backend/runtime/logs/workerman.log
```

`.env`修改、数据库连接切换、首次依赖或主进程配置变更，使用`restart`；`reload`不能保证重新加载主进程继承的环境。不要同时启动`php start.php start`与systemd两套8787服务。

快捷、结算、删除、统计、回归、安全及图片任务由`Bootstrap.php`中的定时器推进，随webman运行；不需要为它们各加一个cron。Linux自动开奖采集是可选独立process，见第12节。

## 9. 配置Nginx与HTTPS

本节假定目标服务器尚无同域名站点。已有站点不要直接覆盖，先备份配置并调整路径。Ubuntu的站点配置在`/etc/nginx/sites-available`，其文件由`http`上下文包含；源码Nginx模板开头有`log_format`，必须放在http上下文，不能粘贴进另一个server块。

```bash
sudo install -m 0644 /srv/dafuhao/deploy/nginx.conf /etc/nginx/sites-available/dafuhao.conf
sudo sed -i 's/server_name rebuild.example.test;/server_name bet.example.com;/' /etc/nginx/sites-available/dafuhao.conf
sudo ln -s /etc/nginx/sites-available/dafuhao.conf /etc/nginx/sites-enabled/dafuhao.conf
sudo nginx -t
sudo systemctl reload nginx
curl --fail --resolve bet.example.com:80:127.0.0.1 http://bet.example.com/health
```

模板已包含：

- 根目录`/srv/dafuhao/frontend/dist`；Vue history路由回退到`index.html`。
- `/api/`代理到webman，关闭代理缓冲，支持SSE心跳。
- 32MiB请求体上限；应用也设置32MiB，支持Base64图片请求。
- 缺失`/assets/`资源直接404，哈希资源长缓存。
- `/uploads/`、`/private-downloads/`返回404，点文件禁止访问。
- 覆盖不可信`X-Forwarded-For`前缀，适用于本文单Nginx代理。

在HTTP过渡阶段不要登录或录单：本文`.env`已启用`COOKIE_SECURE=true`，应先配置HTTPS。

域名已解析且外部可访问80/443后执行：

```bash
sudo certbot --nginx -d bet.example.com --redirect
sudo nginx -t
sudo systemctl reload nginx
sudo systemctl status certbot.timer --no-pager
sudo certbot renew --dry-run
curl --fail --silent --show-error https://bet.example.com/health
curl -I https://bet.example.com/sales
```

Certbot按提示填写你的联系邮箱并完成证书配置。配置完成后确认`APP_ORIGIN=https://bet.example.com`、`COOKIE_SECURE=true`，如有调整执行`sudo systemctl restart dafuhao`。

若使用已有证书，配置443和证书文件、80跳转HTTPS后再验收；不同时运行另一套监听相同端口的Nginx。CDN或多级反向代理需重新设计真实IP及HTTPS头的信任链，不能把任意公网地址加入`SECURITY_TRUSTED_PROXIES`。

正式开放前，让HTML每次重新验证，避免新版发布后仍引用旧哈希资源。在同一个server块的通用`location /`之前补充：

```nginx
location = /index.html {
    add_header Cache-Control "no-cache" always;
    try_files $uri =404;
}
```

然后`sudo nginx -t && sudo systemctl reload nginx`。有CDN时对HTML和API关闭缓存，API保持应用的`Cache-Control: no-store`；仅对哈希assets使用长期缓存。

## 10. 首次登录与业务配置

打开`https://bet.example.com`，入口口令、业务账号和密码使用你在`.env`中设置的值。后台访问`https://bet.example.com/dfh-control-75d3957c717019e8`，使用独立管理员账号。该路径不是权限控制替代品，管理权限仍由后端验证。

首次启动保持录单暂停，按顺序完成：

1. 业务账号和管理员分别登录，确认无默认演示密码；用网页改密并保存新密码。之后不要依靠编辑`.env`重置账号。
2. 在后台开奖管理分别核对澳门、香港的当前期号、业务日期、开奖时间、六正码/特码、年度生肖映射和开关盘设置。初始化期次是历史演示目录，不是当天实时排期。
3. 整理示例业务员，创建实际需要的业务员，保存29玩法中实际允许的玩法、赔率、A/B档、返水、占成及解析规则。保留历史订单归属，不通过SQL硬删关联记录。
4. 分别为澳门/香港明确保存结算策略，选择`GROSS`或`NET`。只有超级管理员可以提交整期结算。策略未配置时结算会被拒绝。
5. 配置账号权益、导出额度和邀请范围；订阅套餐数据是本地参考初始数据。真实支付渠道未接入时不以“充值成功”文案作为外部到账依据。
6. 在独立验收环境完成第11节小额闭环；确认后再开放本站录单。

当前规则口径：金额用整数分，逐注四舍五入；GROSS中奖派奖=本金×赔率，NET中奖派奖=本金×(赔率+1)；未中派奖0。返水按有效本金与原配置返水率计算；玩家净额=派奖+返水−本金；收单方净额相反，占成从收单方净额分配。结算读取原单快照，修改当前配置不会重算旧单。

开放录单：

```bash
sudoedit /srv/dafuhao/backend/.env
# 将 RECORDING_BLOCKED_UNTIL=4102444800 改为 RECORDING_BLOCKED_UNTIL=
sudo systemctl restart dafuhao
curl --fail https://bet.example.com/health
```

退出重登并刷新工作台，确认维护提示消失。注意：这个开关只暂停录单，不是全站只读模式，不会自动停止管理员修改、结算/删除或已有后台任务。

## 11. 上线验收与对账

先部署一个同版本、不同数据库和域名的验收环境进行写入测试。不要把仓库的smoke脚本直接指向正式数据，它们包含写入、故障注入或测试样本操作。

### 11.1 基础检查

```bash
curl --fail https://bet.example.com/health
curl -I https://bet.example.com/sales
curl -s -o /dev/null -w '%{http_code}\n' https://bet.example.com/api/auth/me
curl -s -o /dev/null -w '%{http_code}\n' https://bet.example.com/assets/definitely-missing.js
curl -s -o /dev/null -w '%{http_code}\n' https://bet.example.com/uploads/check
sudo systemctl is-active dafuhao nginx mysql
```

期望health为mysql、`/sales`200、匿名auth/me为401、缺失asset及uploads为404。登录成功后刷新`/sales`、开奖管理、统计明细，确保不是Nginx404。

### 11.2 录单与金额

- `特码01 02各1.23`：2注，总额2.46；查看逐注均1.23。
- `特码01 02 03包10`：总额10.00；明细按顺序分摊3.34/3.33/3.33。
- `特码01 02各10 合计20`：核对成功；改为合计30则不得直接落单。
- `特码01各0.001`、非法号码50：拒绝执行；“角”后缀不完整金额改成明确小数后再预览。
- 保存后刷新、退出重登并回读；同一提交重试不能重复创建订单。

### 11.3 结算、撤销与复核

在测试期内先录两笔各10元特码，配置赔率47、返水4%、GROSS，选一笔中、一笔不中。关闭期次，保存到期的六正码和一个特码，再提交整期结算并等待`COMPLETED`。

| 项目 | 中的一笔 | 未中的一笔 | 合计 |
|---|---:|---:|---:|
| 本金 | 10.00 | 10.00 | 20.00 |
| 派奖 | 470.00 | 0.00 | 470.00 |
| 返水 | 0.40 | 0.40 | 0.80 |
| 玩家净额 | 460.40 | -9.60 | 450.80 |

逐注、订单表、业务员业绩、侧栏、数据中心、CSV、图片应一致；图片“庄亏450.80”与玩家净额+450.80为相反方口径。隐藏返水列不能改变净额。重启API再次核对，撤销后应恢复待结算/未知金额，保留原审计。

如进入`REVIEW_WAIT`，整期尚未提交结算：查看原因、修复原文或确认允许的当前配置、保存后显式重试；不要修改数据库让状态看起来完成。失败原因排除后沿用同任务恢复，避免创建重复派奖。

当前本地整期原子结算一次最多5000单、20000条明细；超过会拒绝，不可通过增大PHP内存直接绕过边界。生产容量和长时并发需按你的规模另行验收。

### 11.4 其他网页流程

核对桌面和手机登录、业务员切换、港澳切换、图片原文保存/鉴权回读、反馈附件、SSE刷新、CSV和图片下载。Linux关闭OCR时应显示待手工处理，而非伪造识别成功；网页图片导出在HTTPS/localhost下更容易获得剪贴板权限，拒绝权限时应仍可下载。

## 12. 可选自动开奖采集

默认保持`LOTTERY_SYNC_ENABLED=false`即可手动维护开奖；正常结算任务无需开启自动采集。需要自动采集时：

1. 在后台确认来源域名允许列表、接口响应、七球、当前/下期号及下期开奖日期；先执行页面提供的测试。
2. 明确开启目标市场的自动模式，设置`.env`的`LOTTERY_SYNC_ENABLED=true`。
3. Linux完整重启`dafuhao`，`backend/config/process.php`会注册一个独立`lottery-sync`进程。
4. 检查日志与后台来源结果，确认仅目标市场应用，失败会保留可审计状态。

Linux不再额外加`php scripts/lottery-sync-worker.php`或cron，避免重复启动采集器。Windows可用该独立脚本，但需单独管理其进程；自动采集不等于自动结算，结算仍由明确任务触发。

## 13. 日志、巡检与常见运维

```bash
sudo install -m 0644 /srv/dafuhao/deploy/logrotate.conf /etc/logrotate.d/dafuhao
sudo logrotate -d /etc/logrotate.d/dafuhao
sudo journalctl -u dafuhao --since today --no-pager
sudo tail -n 100 /var/log/nginx/error.log
df -h
sudo du -sh /srv/dafuhao/backend/storage /srv/dafuhao/backend/runtime
```

每天关注health、systemd自动重启、磁盘、备份成功、证书期限、队列长期QUEUED/RUNNING、FAILED/REVIEW_WAIT和当前期配置。`/health`不是完整队列探针；财务异常应核对最终任务状态与订单回执。

`runtime/logs`可以轮转；不能把整个`storage`、SQL审计表或回执目录当缓存清理。启用Nginx安全入口采样时，使用模板的匿名化JSONL格式和`SECURITY_EDGE_LOG_PATH`，不把Cookie、Authorization、原文或查询凭据写进日志。

## 14. 备份：数据库、配置与附件同批保留

下面是单机Ubuntu在计划维护窗口中的停服备份，使用本机MySQL root的socket认证。数据库独立部署时改用受控备份账号，不把数据库密码写入命令参数或shell历史。

先通知用户停止操作，暂停新录单并重启加载配置，然后让既有快捷、图片、结算、删除、统计和回归任务到达稳定状态；暂不操作后台写入。最后停止服务备份。`RECORDING_BLOCKED_UNTIL`不是全站维护锁，不能只设置该变量就假定所有写入停止。

```bash
# 已确认任务稳定后执行
sudo systemctl stop dafuhao
sudo install -d -o root -g root -m 0700 /var/backups/dafuhao
DFH_BACKUP_DIR="/var/backups/dafuhao/$(date +%Y%m%d-%H%M%S)"
sudo install -d -o root -g root -m 0700 "$DFH_BACKUP_DIR"
sudo mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF \
  --default-character-set=utf8mb4 --triggers \
  --result-file="$DFH_BACKUP_DIR/database.sql" dafuhao_rebuild
sudo tar -czf "$DFH_BACKUP_DIR/private-files.tar.gz" -C /srv/dafuhao \
  backend/.env backend/storage backend/runtime
sudo cp /var/lib/dafuhao/releases/dafuhao-web-20261128-094343.zip "$DFH_BACKUP_DIR/application.zip"
sudo cp /etc/nginx/sites-available/dafuhao.conf "$DFH_BACKUP_DIR/nginx.conf"
sudo cp /etc/systemd/system/dafuhao.service "$DFH_BACKUP_DIR/dafuhao.service"
sudo bash -c 'cd "$1" && sha256sum database.sql private-files.tar.gz application.zip nginx.conf dafuhao.service > SHA256SUMS' _ "$DFH_BACKUP_DIR"
sudo chmod -R go-rwx "$DFH_BACKUP_DIR"
sudo systemctl start dafuhao
curl --fail http://127.0.0.1:8787/health
```

该过程一旦备份失败，不继续升级或删除原数据；检查退出码与文件后再恢复服务。本段是逐步命令，不是自动错误恢复脚本。升级后应保存实际运行版本的应用归档，而非始终复制上面的旧文件名。Nginx证书目录由Certbot管理，也应按主机备份策略保留。

MySQL安全状态在`security_control/security_records`中，随全库备份；JSON模式还需要整套`state.json.security`目录。自定义`DFH_FEEDBACK_STORAGE`、`DFH_IMAGE_CASE_STORAGE`或其他外部路径时，额外打包对应目录。备份含账号与附件，保持私有，并保存到另一台机器或受控对象存储；先验证新备份，再按保留周期处理旧备份。

定时备份可在这套操作经过恢复演练后自动化。在线数据库快照不能单独保证磁盘附件与数据行同一时刻一致；严格一致备份按上述维护窗口执行。

## 15. 恢复演练与故障恢复

优先在隔离服务器或全新数据库恢复，**不直接向现有正式库导入SQL覆盖**。以下演示创建恢复库；先确认库名不存在：

```bash
DFH_RESTORE_DIR=/var/backups/dafuhao/REPLACE_BACKUP_TIMESTAMP
sudo bash -c 'cd "$1" && sha256sum -c SHA256SUMS' _ "$DFH_RESTORE_DIR"
sudo mysql -e "CREATE DATABASE dafuhao_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo bash -c 'mysql --default-character-set=utf8mb4 dafuhao_restore < "$1/database.sql"' _ "$DFH_RESTORE_DIR"
sudo mysql -e "SELECT COUNT(*) FROM dafuhao_restore.schema_migrations; SELECT COUNT(*) FROM dafuhao_restore.orders;"
```

期望26个迁移；订单数和金额应与该备份时刻一致。解压匹配版本的代码、配置和附件到隔离目录，重新授予服务用户私有目录权限，将隔离`.env`指向恢复库和独立端口，不和正式PID/runtime共享。用单独数据库账号获得恢复库权限，不复用只授权旧库的应用账号直接启动。

恢复状态可能保留待处理任务；离线审阅前设置`QUICK_WORKER_ENABLED=false`、`SETTLEMENT_WORKER_ENABLED=false`、`DELETION_WORKER_ENABLED=false`、`DOCUMENT_STATISTICS_WORKER_ENABLED=false`、`REGRESSION_WORKER_ENABLED=false`、`IMAGE_OCR_WORKER_ENABLED=false`、`SECURITY_WORKER_ENABLED=false`、`LOTTERY_SYNC_ENABLED=false`，同时暂停录单并隔离外部流量。确认任务和审计后按需要恢复开关。

恢复验收包含登录、订单/逐注金额、当前期/开奖结果、已完成与待处理任务、结算回执、CSV/图片、反馈/原图附件鉴权。验收后在停写窗口切换正式连接，再完整重启并记录切换时间。

旧备份后的合法订单不能通过“回档”悄悄丢失。业务撤销使用应用撤销/复核流程；恢复旧库不是撤销结算的日常方法。正式多机容灾和MySQL时间点恢复依赖另行配置的binlog/备份策略，本项目未自动提供。

## 16. 版本升级与回退

升级采用维护窗口，保留当前包和完整备份，不覆盖旧版本唯一副本。

1. 新版本在独立目录解压、校验，独立库验证迁移及金额闭环。
2. 暂停新录单并停止新的管理写入，等待在途快捷、结算、删除、统计及回归任务稳定；停止服务。
3. 按第14节备份全库、`.env`、storage/runtime及当前代码。已有`.env`、`APP_KEY`、附件和密码不能被新模板覆盖。
4. 成套发布后端代码和**完整dist**，执行新增迁移。可以先把旧`/srv/dafuhao`重命名为带时间的保留目录，再将新目录放到原路径，复制私有配置与数据后重新设权；该操作应在停服且路径核实后进行。
5. 用已有应用账号完整启动，检查health、登录、期次、历史订单和任务回执；清理CDN的HTML缓存，浏览器强制刷新。
6. 验收通过后清空禁录配置、完整重启，再开放写入。原包、配置与备份继续保留。

前端发布不能先删除所有旧assets再慢慢上传新文件，旧标签页可能仍引用旧哈希。优先原子切换完整构建目录，并在短期内保留旧哈希资源可读；恢复旧前端同样恢复成套文件。

应用回退前确认数据库和状态向后兼容。026允许当前期为空，旧代码不能可靠处理；新解析身份/任务状态也可能不被旧代码识别。没有自动down迁移，不能仅删迁移记录或改摘要。若回退代码需要恢复数据库，只能在明确停写并处理备份后的新数据后进行配套恢复；优先修复新版本，不用回档抵消已确认业务。

## 17. 需要修改前端或重新安装依赖时

正常部署包内dist/vendor无需重建。需要源码构建时在开发/构建机安装Node 22及以上，再执行：

```bash
cd /srv/dafuhao/frontend
node --version
npm --version
npm ci
npm test
npm run build
```

构建结果是`frontend/dist`，生产仍由Nginx提供静态文件，**不使用`npm run dev`或Vite preview长期对外服务**。npm构建用户需要写构建目录，但无需给webman服务用户代码写权限。

PHP依赖缺失或需要重装时：

```bash
cd /srv/dafuhao/backend
php composer.phar install --no-dev --prefer-dist --optimize-autoloader
php composer.phar check-platform-reqs --no-dev
```

依照锁文件`install`，不在生产现场执行`composer update`或删除lock文件。依赖变更后完整重启。打包前重新验证；重建后字节不再与原发行清单完全一致是预期结果，保留自己的构建记录。

## 18. Windows本地运行

当前工作区已运行前端5180、API8896，直接访问`http://127.0.0.1:5180`即可。不要为查看现有站点重复启动，也不要对`preview-final-20261125.json`运行种子或验证脚本。

以下仅针对另外解压的全新目录，例如`D:\dafuhao-new`，需要64位PHP8.1+、Node22+；MySQL模式还需pdo_mysql和MySQL8。默认JSON仅用于本地试用，不保证崩溃提交原子性。

```powershell
# 新目录终端一；先检查8787未被占用
Get-NetTCPConnection -LocalPort 8787 -State Listen -ErrorAction SilentlyContinue
Set-Location D:\dafuhao-new\backend
Copy-Item .env.example .env
notepad .env
# 使用自己的初始账号；本地HTTP保留 COOKIE_SECURE=false
php windows.php
```

另开终端：

```powershell
Set-Location D:\dafuhao-new\frontend
npm ci
npm run dev -- --host 127.0.0.1 --port 5173 --strictPort
```

打开`http://127.0.0.1:5173`，API默认8787；`.env`的`APP_ORIGIN`设为这个地址。停止使用相应控制台Ctrl+C；改`.env`后重新启动。若改API端口，Vite启动环境相应设置`$env:DFH_API_TARGET='http://127.0.0.1:新端口'`。

迁移Windows JSON历史数据到服务器MySQL不是切换`DB_DRIVER`就能完成。当前没有提供“一键把任意预览JSON完整迁入正式MySQL”的验收脚本；需要对账号、钱包事件、规范化映射、订单和回执进行专门导入及对账。**只改驱动会连接另一份数据，可能看到全新空订单。** 如需保留当前28单，先备份并安排单独迁移，不将旧JSON直接覆盖`app_state`或借助seed回填。

## 19. 宝塔/其他面板部署对应关系

- 站点类型选择静态站点/反向代理，根目录为`/srv/dafuhao/frontend/dist`，不是backend/public；不要套用通用Laravel/ThinkPHP入口重写。
- webman仍使用PHP CLI。若面板PHP路径为`/www/server/php/83/bin/php`，先用该二进制检查扩展，再同步修改systemd模板中的ExecStart/ExecReload/ExecStop。
- 面板Nginx通常已有server块，只复制`location`等server内容进去；`log_format`应置于http配置，不重复嵌套server。
- `/api/`反代到127.0.0.1:8787、SSE不缓冲、上传32MiB、Vue history回退、HTTPS Cookie与本文一致。
- 进程只选systemd或面板守护其中一种，不让两套同时抢8787。面板扩展安装与禁用函数修改须作用于CLI使用的php.ini。
- 面板数据库备份不一定包含附件与`.env`，仍需按第14节备份私有文件。

## 20. 排错表

| 现象 | 优先检查 |
|---|---|
| Nginx 502 | `systemctl status dafuhao`、8787监听、上游端口、CLI日志 |
| `/sales`刷新404 | Vue history回退是否生效，Nginx root是否指向dist |
| 页面白屏，JS MIME为HTML | 错误assets路径、前后端构建不成套、CDN旧HTML；缺失assets应404 |
| 登录后又退回入口 | HTTPS/COOKIE_SECURE、APP_ORIGIN、Cookie域、服务环境是否完整重启 |
| 管理员新.env密码不生效 | 已持久化密码优先，使用网页改密；不要删表或清状态 |
| MySQL access denied | 127.0.0.1账号、密码、授权、实际CLI环境；迁移账号与应用账号分开 |
| 报缺表或投影未就绪 | 迁移26项、目标库名、应用是否误连旧库；不手建空表绕过 |
| 任务长期QUEUED | 对应worker开关、Bootstrap日志、数据库锁/异常、任务最终状态 |
| REVIEW_WAIT | 原单缺配置/数据不完整，网页复核后明确重试，不视为结算完成 |
| 自动采集不开启 | 全局LOTTERY_SYNC_ENABLED、市场autoMode、独立process、来源允许列表 |
| HTTP 413/大图失败 | Nginx与应用32MiB上限，Base64额外约1/3体积，不只看图片原始大小 |
| 图片能上传但无OCR | Linux未接Windows OCR，原图手工处理属于当前支持范围 |
| 私有附件403/404 | 登录权限、附件所属账号、storage权限及备份是否漏文件；不公开storage解决 |
| 健康为json | DB_DRIVER未生效、进程未重启，停止正式录单后修正 |
| 当前期为空/ISSUE_NOT_CONFIGURED | 管理员明确设本期或开新期；删除当前期后不会自动改投旧期 |
| 金额与预期差一个本金 | GROSS/NET口径，原单快照及实际中奖档位，不能只看当前赔率 |

日志中若有错误，保留对应时间、任务ID、期次和回执；分享前去除密码、Cookie、Authorization及不必要的业务原文。

## 21. 完成部署的判定

只有以下检查均满足，才开放实际使用：域名HTTPS正常；服务开机启动；数据库26迁移/84表且使用应用账号；默认凭据已替换；当前期与玩法配置正确；两地结算策略明确；验收环境录单→结算→撤销→导出对账通过；全库和附件已有成功备份与恢复演练；当前生产页面能登录、刷新并回读历史数据。

后续升级以实际版本的迁移与兼容说明为准。当前金额验证详细证据保存在工作区`docs/verification/business-validation-20261128-175803/REPORT.md`和`summary.json`；这些研究验证材料不属于原源码运行ZIP，部署资料另附简明验证摘要。
