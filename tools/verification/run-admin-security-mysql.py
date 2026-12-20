"""Run security verification against a dedicated loopback MySQL instance and a fresh database."""
import datetime
import json
import os
import pathlib
import socket
import subprocess
import time
import psutil

root = pathlib.Path(__file__).resolve().parents[2]
stamp = datetime.datetime.now().strftime('%Y%m%d_%H%M%S_%f')
runtime = root / ('backend/runtime/mysql-security-validation-' + stamp)
mysql_base = pathlib.Path(r'C:\Program Files\MySQL\MySQL Server 8.0')
mysqld = mysql_base / 'bin/mysqld.exe'
mysql = mysql_base / 'bin/mysql.exe'
mysqladmin = mysql_base / 'bin/mysqladmin.exe'
port = 33307
database = 'dafuhao_security_' + stamp[:15].replace('_', '') + '_validation'
flags = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
assert mysqld.is_file() and mysql.is_file() and mysqladmin.is_file()
with socket.socket() as probe:
    assert probe.connect_ex(('127.0.0.1', port)) != 0, 'Isolated validation port is already occupied'
runtime.mkdir(parents=True, exist_ok=False)
data = runtime / 'data'
log = runtime / 'mysqld.log'
assert not data.exists()
args = [str(mysqld), '--no-defaults', '--basedir=' + str(mysql_base), '--datadir=' + str(data), '--log-error=' + str(log)]
if not data.exists():
    result = subprocess.run(args + ['--initialize-insecure'], creationflags=flags, capture_output=True, timeout=60)
    assert result.returncode == 0, 'Dedicated database initialization failed; inspect ' + str(log)
command = [str(mysql), '--no-defaults', '--host=127.0.0.1', '--port=' + str(port), '--user=root', '--batch', '--skip-column-names']
def sql(statement):
    return subprocess.check_output(command + ['-e', statement], creationflags=flags, stderr=subprocess.PIPE, text=True, timeout=15)

def listening_pids():
    return {
        connection.pid
        for connection in psutil.net_connections(kind='tcp')
        if connection.status == psutil.CONN_LISTEN
        and connection.laddr
        and connection.laddr.port == port
        and connection.laddr.ip in ('127.0.0.1', '0.0.0.0', '::1', '::')
    }

def started_mysql_pid():
    try:
        pid_file = runtime / 'mysqld.pid'
        if not pid_file.is_file():
            return None
        pid = int(pid_file.read_text(encoding='ascii').strip())
        process = psutil.Process(pid)
        owned = (
            process.is_running()
            and pathlib.Path(process.exe()).resolve() == mysqld.resolve()
            and str(data).lower() in ' '.join(process.cmdline()).lower()
            and process.ppid() == server.pid
        )
        return pid if owned else None
    except (psutil.Error, OSError):
        return None

def owns_started_server():
    pid = started_mysql_pid()
    return pid is not None and listening_pids() == {pid}

server = subprocess.Popen(args + ['--bind-address=127.0.0.1', '--port=' + str(port), '--mysqlx=OFF', '--skip-log-bin', '--pid-file=' + str(runtime/'mysqld.pid')], creationflags=flags, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
summary = {'database': database, 'port': port, 'serverPid': server.pid, 'success': False, 'shutdown': False}
try:
    for attempt in range(100):
        if server.poll() is not None:
            raise RuntimeError('Dedicated server exited; inspect ' + str(log))
        listeners = listening_pids()
        mysql_pid = started_mysql_pid()
        if listeners and (mysql_pid is None or listeners != {mysql_pid}):
            raise RuntimeError('Validation port is owned by another process; refusing to query or stop it')
        if mysql_pid is None or mysql_pid not in listeners:
            time.sleep(0.2)
            continue
        try:
            version = sql('SELECT VERSION()').strip()
            break
        except (subprocess.CalledProcessError, subprocess.TimeoutExpired):
            time.sleep(0.2)
    else:
        raise RuntimeError('Dedicated server did not become ready')
    summary['mysqlVersion'] = version
    auto_cnf = data / 'auto.cnf'
    assert auto_cnf.is_file(), 'Dedicated MySQL server UUID file missing'
    uuid_line = next((line.split('=', 1)[1].strip() for line in auto_cnf.read_text(encoding='ascii', errors='ignore').splitlines() if line.strip().startswith('server-uuid=')), '')
    assert uuid_line, 'Dedicated MySQL server UUID missing'
    summary['serverUuid'] = uuid_line
    assert sql('SELECT @@server_uuid').strip() == uuid_line, 'Connected to an unexpected MySQL server'
    pid_file = runtime / 'mysqld.pid'
    assert pid_file.is_file(), 'Dedicated MySQL pid file missing'
    mysqld_pid = int(pid_file.read_text(encoding='ascii').strip())
    mysql_process = psutil.Process(mysqld_pid)
    assert mysql_process.is_running() and pathlib.Path(mysql_process.exe()).resolve() == mysqld.resolve(), 'Dedicated MySQL pid is not the expected executable'
    assert str(data).lower() in ' '.join(mysql_process.cmdline()).lower(), 'Dedicated MySQL pid does not use the fresh datadir'
    summary['mysqldPid'] = mysqld_pid
    sql('CREATE DATABASE `' + database + '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
    environment = dict(os.environ, DB_DRIVER='mysql', DB_HOST='127.0.0.1', DB_PORT=str(port), DB_NAME=database, DB_USER='root', DB_PASSWORD='')
    for script, filename in [('migrate.php', 'admin-security-migrations.txt'), ('verify-admin-security-mysql.php', 'admin-security-mysql.txt')]:
        with (root/'docs/verification'/filename).open('w', encoding='utf8') as output:
            result = subprocess.run(['php', str(root/'backend/scripts'/script)], cwd=root, env=environment, creationflags=flags, stdout=output, stderr=subprocess.STDOUT, timeout=240)
        assert result.returncode == 0, 'Validation failed; inspect docs/verification/' + filename
    summary['remainingTriggers'] = int(sql("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='" + database + "'").strip())
    assert summary['remainingTriggers'] == 0
    summary['success'] = True
finally:
    if server.poll() is None and owns_started_server() and 'serverUuid' in summary:
        try:
            if sql('SELECT @@server_uuid').strip() != summary['serverUuid']:
                raise RuntimeError('Connected server UUID changed; refusing to issue shutdown')
            subprocess.run([str(mysqladmin), '--no-defaults', '--host=127.0.0.1', '--port=' + str(port), '--user=root', 'shutdown'], creationflags=flags, capture_output=True, check=True, timeout=20)
            server.wait(timeout=30)
            summary['shutdown'] = True
        except (subprocess.SubprocessError, OSError, RuntimeError):
            server.terminate()
            server.wait(timeout=10)
            summary['shutdown'] = False
    elif server.poll() is None:
        mysql_pid = started_mysql_pid()
        if mysql_pid is not None:
            try:
                psutil.Process(mysql_pid).terminate()
                psutil.Process(mysql_pid).wait(timeout=10)
            except (psutil.Error, psutil.TimeoutExpired):
                pass
        server.terminate()
        server.wait(timeout=10)
    (root/'docs/verification/admin-security-mysql-summary.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2)+'\n', encoding='utf8')
    print(json.dumps(summary, ensure_ascii=False), flush=True)
