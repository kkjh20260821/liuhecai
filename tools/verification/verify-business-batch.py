"""Five fresh databases on the one MySQL instance owned by the parent runner."""
import datetime
import json
import os
from pathlib import Path
import subprocess
import sys
import uuid

ROOT = Path(__file__).resolve().parents[2]
OUT = Path(json.loads((ROOT/'docs/verification/business-validation-current.json').read_text())['output'])
assert os.getenv('DB_DRIVER') == 'mysql' and os.getenv('DB_HOST') == '127.0.0.1'
assert os.getenv('DB_PORT') == '33307' and os.getenv('DB_NAME', '').endswith('_validation')
mysql = Path(r'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe')
flags = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
sql_command = [str(mysql), '--no-defaults', '--host=127.0.0.1', '--port=33307', '--user=root', '--batch', '--skip-column-names']
def sql(statement):
    return subprocess.check_output(sql_command+['-e', statement], text=True, creationflags=flags, timeout=30).strip()
results = []
def execute(command, environment, name, timeout=300):
    with (OUT/(name+'.log')).open('w', encoding='utf-8') as log:
        response = subprocess.run(command, cwd=ROOT, env=environment, stdout=log, stderr=subprocess.STDOUT, timeout=timeout, creationflags=flags)
    return response.returncode

for index, suite in enumerate(['financial-matrix', 'issue-settlement', 'settlement-review', 'order-receipt', 'order-exports']):
    database = os.environ['DB_NAME'] if index == 0 else 'dfh_'+uuid.uuid4().hex[:12]+'_validation'
    if index:
        sql('CREATE DATABASE `'+database+'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')
    environment = dict(os.environ, DB_NAME=database)
    print('RUN fresh database '+suite, flush=True)
    row = {'suite': suite, 'database': database, 'startedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'passed': False}
    migration = execute(['php', str(ROOT/'backend/scripts/migrate.php')], environment, 'fresh-'+suite+'-migrations')
    row['migrationExitCode'] = migration
    if migration == 0:
        command = [sys.executable, str(ROOT/'tools/verification/verify-nginx-deployment.py'), '--financial-matrix'] if index == 0 else ['php', str(ROOT/'backend/scripts'/('verify-'+suite+'-mysql.php'))]
        row['exitCode'] = execute(command, environment, 'fresh-'+suite, 900 if index == 0 else 300)
        if index == 0:
            report = ROOT/'docs/verification/financial-matrix-nginx-20261128.json'
            if report.exists():
                (OUT/'fresh-financial-matrix-nginx.json').write_bytes(report.read_bytes())
        repeat = execute(['php', str(ROOT/'backend/scripts/migrate.php')], environment, 'fresh-'+suite+'-migrations-repeat')
        lines = (OUT/('fresh-'+suite+'-migrations-repeat.log')).read_text().splitlines()
        row['repeatMigrationSkips'] = len(lines) if repeat == 0 and all(x.startswith('SKIP ') for x in lines) else None
        row['tables'] = int(sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='"+database+"' AND table_type='BASE TABLE'"))
        row['remainingTriggers'] = int(sql("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='"+database+"'"))
        row['passed'] = row['exitCode'] == 0 and row['repeatMigrationSkips'] == 28 and row['tables'] == 86 and row['remainingTriggers'] == 0
    results.append(row)
    (OUT/'database-results.json').write_text(json.dumps(results, indent=2)+'\n')
    print(('PASS ' if row['passed'] else 'FAIL ')+suite, flush=True)
sys.exit(0 if all(row['passed'] for row in results) else 1)
