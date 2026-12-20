"""Run issue-catalog HTTP read-through checks on an owned disposable MySQL instance."""
import datetime
import json
import os
import pathlib
import shutil
import socket
import subprocess
import time
import urllib.request

import psutil

root = pathlib.Path(__file__).resolve().parents[2]
stamp = datetime.datetime.now().strftime('%Y%m%d_%H%M%S_%f')
runtime = root / ('backend/runtime/mysql-issue-http-validation-' + stamp)
mysql_base = pathlib.Path(r'C:\Program Files\MySQL\MySQL Server 8.0')
mysqld = mysql_base / 'bin/mysqld.exe'
mysql = mysql_base / 'bin/mysql.exe'
mysqladmin = mysql_base / 'bin/mysqladmin.exe'
php = shutil.which('php')
mysql_port = 33308
app_port = 8897
database = 'dafuhao_issue_http_' + stamp[:15].replace('_', '') + '_validation'
flags = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
assert php and mysqld.is_file() and mysql.is_file() and mysqladmin.is_file()
for port in (mysql_port, app_port):
    with socket.socket() as probe:
        assert probe.connect_ex(('127.0.0.1', port)) != 0, f'Port {port} is occupied; refusing to connect to or stop it'
runtime.mkdir(parents=True, exist_ok=False)
data = runtime / 'data'
log = runtime / 'mysqld.log'
init = subprocess.run([str(mysqld), '--no-defaults', '--basedir=' + str(mysql_base), '--datadir=' + str(data),
    '--log-error=' + str(log), '--initialize-insecure'], creationflags=flags, capture_output=True, timeout=60)
assert init.returncode == 0, 'Fresh isolated MySQL initialization failed; inspect ' + str(log)
mysql_command = [str(mysql), '--no-defaults', '--host=127.0.0.1', '--port=' + str(mysql_port), '--user=root', '--batch', '--skip-column-names']

def sql(statement):
    return subprocess.check_output(mysql_command + ['-e', statement], creationflags=flags, stderr=subprocess.PIPE, text=True, timeout=20)

def listeners():
    return {c.pid for c in psutil.net_connections(kind='tcp') if c.status == psutil.CONN_LISTEN and c.laddr
        and c.laddr.port == mysql_port and c.laddr.ip in ('127.0.0.1', '0.0.0.0', '::1', '::')}

def owned_mysql_pid(server):
    try:
        pid_file = runtime / 'mysqld.pid'
        if not pid_file.is_file(): return None
        pid = int(pid_file.read_text(encoding='ascii').strip())
        process = psutil.Process(pid)
        if process.is_running() and pathlib.Path(process.exe()).resolve() == mysqld.resolve() \
                and str(data).lower() in ' '.join(process.cmdline()).lower() and process.ppid() == server.pid:
            return pid
    except (psutil.Error, OSError, ValueError):
        return None
    return None

db_server = subprocess.Popen([str(mysqld), '--no-defaults', '--basedir=' + str(mysql_base), '--datadir=' + str(data),
    '--log-error=' + str(log), '--bind-address=127.0.0.1', '--port=' + str(mysql_port), '--mysqlx=OFF', '--skip-log-bin',
    '--pid-file=' + str(runtime / 'mysqld.pid')], creationflags=flags, stdin=subprocess.DEVNULL,
    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
api = None
summary = {'database': database, 'mysqlPort': mysql_port, 'appPort': app_port, 'mysqlServerPid': db_server.pid,
    'success': False, 'mysqlShutdown': False, 'apiShutdown': False}
api_log = root / 'docs/verification/issues-http-mysql-server.log'
result_log = root / 'docs/verification/issues-http-mysql.txt'
try:
    for _ in range(100):
        if db_server.poll() is not None: raise RuntimeError('Dedicated MySQL exited; inspect ' + str(log))
        pid = owned_mysql_pid(db_server)
        opened = listeners()
        if opened and (pid is None or opened != {pid}): raise RuntimeError('Validation port belongs to another process')
        if pid is not None and opened == {pid}:
            try:
                summary['mysqlVersion'] = sql('SELECT VERSION()').strip()
                break
            except (subprocess.CalledProcessError, subprocess.TimeoutExpired): pass
        time.sleep(0.2)
    else: raise RuntimeError('Dedicated MySQL instance did not become ready')
    pid = owned_mysql_pid(db_server)
    assert pid is not None and listeners() == {pid}
    uuid = next((line.split('=', 1)[1].strip() for line in (data / 'auto.cnf').read_text(encoding='ascii').splitlines()
        if line.strip().startswith('server-uuid=')), '')
    assert uuid and sql('SELECT @@server_uuid').strip() == uuid, 'MySQL server UUID does not match the isolated datadir'
    summary['mysqlServerUuid'] = uuid
    sql('CREATE DATABASE `' + database + '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
    access_code = 'issue-http-' + stamp[-12:]
    login = 'issues-http-' + stamp[-10:] + '@example.test'
    password = 'IsolatedIssue_' + stamp[-8:] + '!'
    env = dict(os.environ, DB_DRIVER='mysql', DB_HOST='127.0.0.1', DB_PORT=str(mysql_port), DB_NAME=database,
        DB_USER='root', DB_PASSWORD='', APP_HOST='127.0.0.1', APP_PORT=str(app_port), WEBMAN_WORKERS='1',
        DEMO_ACCESS_CODE=access_code, DEMO_LOGIN=login, DEMO_PASSWORD=password, BILLING_DEMO_MODE='false',
        QUICK_WORKER_ENABLED='false', REGRESSION_WORKER_ENABLED='false', SECURITY_WORKER_ENABLED='false',
        COOKIE_SECURE='false', ALLOW_DEMO_SEED='true')
    migration = subprocess.run([php, 'scripts/migrate.php'], cwd=root / 'backend', env=env,
        creationflags=flags, capture_output=True, text=True, timeout=300)
    assert migration.returncode == 0, 'Migration failed: ' + migration.stdout + migration.stderr
    (root / 'docs/verification/issues-http-mysql-migrations.txt').write_text(migration.stdout + migration.stderr, encoding='utf8')
    with api_log.open('w', encoding='utf8') as output:
        api = subprocess.Popen([php, 'scripts/mysql-http-server.php'], cwd=root / 'backend', env=env,
            creationflags=flags, stdin=subprocess.DEVNULL, stdout=output, stderr=subprocess.STDOUT)
    base = f'http://127.0.0.1:{app_port}'
    for _ in range(100):
        if api.poll() is not None: raise RuntimeError('Webman exited; inspect ' + str(api_log))
        try:
            with urllib.request.urlopen(base + '/health', timeout=2) as response:
                health = json.loads(response.read())
            if response.status == 200 and (health.get('data') or {}).get('storage') == 'mysql': break
        except Exception:
            pass
        time.sleep(0.2)
    else: raise RuntimeError('Webman did not become healthy; inspect ' + str(api_log))
    verify = subprocess.run([php, 'scripts/verify-issues-http-mysql.php', base], cwd=root / 'backend', env=env,
        creationflags=flags, capture_output=True, text=True, timeout=120)
    result_log.write_text(verify.stdout + verify.stderr, encoding='utf8')
    assert verify.returncode == 0, 'HTTP issue verification failed; inspect ' + str(result_log) + ' and ' + str(api_log)
    summary['assertions'] = sum(1 for line in verify.stdout.splitlines() if line.startswith('PASS '))
    summary['success'] = True
finally:
    if api is not None:
        if api.poll() is None:
            try:
                api.terminate()
                api.wait(timeout=20)
                summary['apiShutdown'] = True
            except subprocess.TimeoutExpired:
                api.kill(); api.wait(timeout=10)
        else:
            summary['apiShutdown'] = True
    if db_server.poll() is None and owned_mysql_pid(db_server) is not None:
        try:
            if sql('SELECT @@server_uuid').strip() != summary.get('mysqlServerUuid'):
                raise RuntimeError('MySQL identity changed; refusing shutdown')
            subprocess.run([str(mysqladmin), '--no-defaults', '--host=127.0.0.1', '--port=' + str(mysql_port),
                '--user=root', 'shutdown'], creationflags=flags, capture_output=True, check=True, timeout=20)
            db_server.wait(timeout=30)
            summary['mysqlShutdown'] = True
        except (subprocess.SubprocessError, OSError, RuntimeError):
            db_server.terminate(); db_server.wait(timeout=10)
    elif db_server.poll() is None:
        db_server.terminate(); db_server.wait(timeout=10)
    (root / 'docs/verification/issues-http-mysql-summary.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2) + '\n', encoding='utf8')
    print(json.dumps(summary, ensure_ascii=False), flush=True)
