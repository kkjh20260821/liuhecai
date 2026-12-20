"""Run normalized business persistence checks on an owned, fresh loopback MySQL instance."""
import datetime
import argparse
import json
import os
import pathlib
import socket
import subprocess
import time

import psutil

root = pathlib.Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--suite', choices=['business-validation', 'order-exports', 'catalog-deletion-http', 'catalog-deletion', 'financial-matrix', 'billing', 'normalized-business', 'wechat-inbox', 'order-view-limit', 'image-ocr', 'admin-resources', 'lottery-sources', 'lottery-manual', 'lottery-sync', 'opening-times', 'admin-parser', 'admin-regression', 'shared-titles', 'compound', 'declared-total', 'package-total', 'settlement-preview', 'issue-settlement', 'settlement-review', 'sidebar-settlement', 'issue-deletion', 'deletion-overlap', 'current-documents', 'chinese-amount', 'number-sequence', 'data-center-settlement', 'entry-note', 'order-receipt', 'property-composition', 'bare-price', 'pingma-selector', 'conditional-combination', 'review-gate', 'interpretations', 'entry-aliases'], default='normalized-business')
parser.add_argument('--runtime-root', type=pathlib.Path, help='Optional volume for the dedicated temporary MySQL data directory')
arguments = parser.parse_args()
suite = arguments.suite
stamp = datetime.datetime.now().strftime('%Y%m%d_%H%M%S_%f')
runtime = (arguments.runtime_root.resolve() if arguments.runtime_root else root / 'backend/runtime') / ('mysql-business-validation-' + stamp)
mysql_base = pathlib.Path(r'C:\Program Files\MySQL\MySQL Server 8.0')
mysqld = mysql_base / 'bin/mysqld.exe'
mysql = mysql_base / 'bin/mysql.exe'
mysqladmin = mysql_base / 'bin/mysqladmin.exe'
port = 33307
database_kind = {'admin-parser': 'parser', 'admin-regression': 'regression'}.get(suite, 'business')
database = 'dafuhao_' + database_kind + '_' + stamp[:15].replace('_', '') + '_validation'
if os.name == 'nt' and len(str(runtime / 'data' / database / ('x' * 64 + '.ibd'))) >= 260:
    raise ValueError('MySQL Windows table paths would exceed MAX_PATH; choose a shorter --runtime-root before initialization')
flags = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
assert mysqld.is_file() and mysql.is_file() and mysqladmin.is_file()
with socket.socket() as probe:
    assert probe.connect_ex(('127.0.0.1', port)) != 0, 'Validation port is already occupied; refusing to connect or stop it'
runtime.mkdir(parents=True, exist_ok=False)
data = runtime / 'data'
log = runtime / 'mysqld.log'
result = subprocess.run([str(mysqld), '--no-defaults', '--basedir=' + str(mysql_base), '--datadir=' + str(data), '--log-error=' + str(log), '--initialize-insecure'], creationflags=flags, capture_output=True, timeout=60)
assert result.returncode == 0, 'Fresh isolated MySQL initialization failed; inspect ' + str(log)
command = [str(mysql), '--no-defaults', '--host=127.0.0.1', '--port=' + str(port), '--user=root', '--batch', '--skip-column-names']

def sql(statement):
    return subprocess.check_output(command + ['-e', statement], creationflags=flags, stderr=subprocess.PIPE, text=True, timeout=20)

def listeners():
    return {c.pid for c in psutil.net_connections(kind='tcp') if c.status == psutil.CONN_LISTEN and c.laddr and c.laddr.port == port and c.laddr.ip in ('127.0.0.1', '0.0.0.0', '::1', '::')}

def owned_mysql_pid(server):
    try:
        pid_file = runtime / 'mysqld.pid'
        if not pid_file.is_file():
            return None
        pid = int(pid_file.read_text(encoding='ascii').strip())
        process = psutil.Process(pid)
        if process.is_running() and pathlib.Path(process.exe()).resolve() == mysqld.resolve() and str(data).lower() in ' '.join(process.cmdline()).lower() and process.ppid() == server.pid:
            return pid
    except (psutil.Error, OSError, ValueError):
        return None
    return None

server = subprocess.Popen([str(mysqld), '--no-defaults', '--basedir=' + str(mysql_base), '--datadir=' + str(data), '--log-error=' + str(log), '--bind-address=127.0.0.1', '--port=' + str(port), '--mysqlx=OFF', '--skip-log-bin', '--pid-file=' + str(runtime/'mysqld.pid')], creationflags=flags, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
summary = {'database': database, 'port': port, 'serverPid': server.pid, 'success': False, 'shutdown': False}
try:
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError('Dedicated MySQL process exited; inspect ' + str(log))
        listening = listeners()
        mysql_pid = owned_mysql_pid(server)
        if listening and (mysql_pid is None or listening != {mysql_pid}):
            raise RuntimeError('Validation port is owned by a different process; refusing to query or stop it')
        if mysql_pid is not None and listening == {mysql_pid}:
            try:
                summary['mysqlVersion'] = sql('SELECT VERSION()').strip()
                break
            except (subprocess.CalledProcessError, subprocess.TimeoutExpired):
                pass
        time.sleep(0.2)
    else:
        raise RuntimeError('Dedicated MySQL instance did not become ready')
    pid = owned_mysql_pid(server)
    assert pid is not None and listeners() == {pid}
    auto_cnf = data / 'auto.cnf'
    uuid = next((line.split('=', 1)[1].strip() for line in auto_cnf.read_text(encoding='ascii', errors='ignore').splitlines() if line.strip().startswith('server-uuid=')), '')
    assert uuid and sql('SELECT @@server_uuid').strip() == uuid, 'Connected MySQL UUID does not match the dedicated data directory'
    summary['serverUuid'] = uuid
    summary['mysqldPid'] = pid
    sql('CREATE DATABASE `' + database + '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
    environment = dict(os.environ, DB_DRIVER='mysql', DB_HOST='127.0.0.1', DB_PORT=str(port), DB_NAME=database, DB_USER='root', DB_PASSWORD='')
    verification_script = {'order-exports':'verify-order-exports-mysql.php','catalog-deletion':'verify-catalog-deletion-mysql.php','billing':'verify-billing-mysql.php','wechat-inbox':'verify-wechat-inbox-mysql.php','order-view-limit':'verify-order-view-limit-mysql.php','image-ocr':'verify-image-ocr-mysql.php','admin-resources':'verify-admin-resources-mysql.php','lottery-sources':'verify-lottery-sources-mysql.php','lottery-manual':'verify-lottery-manual-mysql.php','lottery-sync':'verify-lottery-sync-mysql.php','opening-times':'verify-opening-times-mysql.php','admin-parser':'verify-admin-parser-mysql.php','admin-regression':'verify-admin-regression-mysql.php','shared-titles':'verify-shared-title-mysql.php','compound':'verify-compound-mysql.php','declared-total':'verify-declared-total-mysql.php','package-total':'verify-package-total-mysql.php','settlement-preview':'verify-settlement-preview-mysql.php','issue-settlement':'verify-issue-settlement-mysql.php','settlement-review':'verify-settlement-review-mysql.php','sidebar-settlement':'verify-sidebar-settlement-mysql.php','issue-deletion':'verify-issue-deletion-mysql.php','deletion-overlap':'verify-deletion-overlap-mysql.php','current-documents':'verify-current-document-mysql.php','chinese-amount':'verify-chinese-amount-mysql.php','number-sequence':'verify-number-sequence-mysql.php','data-center-settlement':'verify-data-center-settlement-mysql.php','entry-note':'verify-entry-note-mysql.php','order-receipt':'verify-order-receipt-mysql.php','property-composition':'verify-property-composition-mysql.php','bare-price':'verify-bare-price-mysql.php','pingma-selector':'verify-pingma-selector-mysql.php','conditional-combination':'verify-conditional-combination-mysql.php','review-gate':'verify-review-gate-mysql.php','interpretations':'verify-interpretations-mysql.php','entry-aliases':'verify-entry-aliases-mysql.php'}.get(suite,'verify-normalized-business-mysql.php')
    for script, output_name in [('migrate.php', suite+'-migrations.txt'), (verification_script, suite+'-mysql.txt'), ('migrate.php', suite+'-migrations-repeat.txt')]:
        output_path = root / 'docs/verification' / output_name
        with output_path.open('w', encoding='utf8') as output:
            command_args = [__import__('sys').executable, str(root/'tools/verification/verify-nginx-deployment.py'), '--financial-matrix'] if suite=='financial-matrix' and script==verification_script else ['php', str(root/'backend/scripts'/script)]
            if suite=='business-validation' and script==verification_script:command_args=[__import__('sys').executable,str(root/'tools/verification/verify-business-batch.py')]
            if suite=='catalog-deletion-http' and script==verification_script:command_args=[__import__('sys').executable,str(root/'tools/verification/verify-catalog-deletion-webman.py')]
            timeout = 1200 if suite == 'business-validation' else 900 if suite == 'financial-matrix' else 300
            completed = subprocess.run(command_args, cwd=root, env=environment, creationflags=flags, stdout=output, stderr=subprocess.STDOUT, timeout=timeout)
        assert completed.returncode == 0, 'Validation failed; inspect ' + str(output_path)
        if output_name == suite+'-migrations-repeat.txt':
            repeated = output_path.read_text(encoding='utf8').splitlines()
            assert repeated and all(line.startswith('SKIP ') for line in repeated), 'Applied migrations were not all skipped on the second run'
            summary['repeatMigrationSkips'] = len(repeated)
    summary['remainingTriggers'] = int(sql("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='" + database + "'").strip())
    assert summary['remainingTriggers'] == 0
    summary['tableCount'] = int(sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='" + database + "' AND table_type='BASE TABLE'").strip())
    assert summary['tableCount'] == 86, 'Fresh schema table count differs from migration declarations plus schema_migrations'
    summary['success'] = True
finally:
    if server.poll() is None and owned_mysql_pid(server) is not None:
        try:
            if sql('SELECT @@server_uuid').strip() != summary.get('serverUuid'):
                raise RuntimeError('Server identity changed; refusing shutdown')
            subprocess.run([str(mysqladmin), '--no-defaults', '--host=127.0.0.1', '--port=' + str(port), '--user=root', 'shutdown'], creationflags=flags, capture_output=True, check=True, timeout=20)
            server.wait(timeout=30)
            summary['shutdown'] = True
        except (subprocess.SubprocessError, OSError, RuntimeError):
            server.terminate()
            server.wait(timeout=10)
    elif server.poll() is None:
        server.terminate()
        server.wait(timeout=10)
    (root/('docs/verification/'+suite+'-mysql-summary.json')).write_text(json.dumps(summary, ensure_ascii=False, indent=2)+'\n', encoding='utf8')
    print(json.dumps(summary, ensure_ascii=False), flush=True)
