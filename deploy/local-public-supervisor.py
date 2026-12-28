"""Own the existing preview backend and public static proxy; Windows task entrypoint."""
import datetime
import json
import msvcrt
import os
from pathlib import Path
import signal
import socket
import subprocess
import time

ROOT = Path(__file__).resolve().parents[1]
RUN = ROOT/'backend/runtime/local-public'
PRIVATE = RUN/'private'
STOP = RUN/'stop.request'
FLAGS = subprocess.CREATE_NO_WINDOW
lock = (RUN/'supervisor.lock').open('a+b')
lock.seek(0)
lock.write(b'0')
lock.flush()
lock.seek(0)
try:
    msvcrt.locking(lock.fileno(), msvcrt.LK_NBLCK, 1)
except OSError:
    raise SystemExit('Deployment supervisor already running')
config = json.loads((PRIVATE/'environment.json').read_text(encoding='utf-8'))
environment = dict(os.environ, **config['environment'])
php = config['php']
nginx = config['nginx']
prefix = RUN.as_posix()+'/'
children = {}
handles = []

def log(message):
    with (RUN/'supervisor.log').open('a', encoding='utf-8') as out:
        out.write(datetime.datetime.now().isoformat()+' '+message+'\n')

def listening(port):
    with socket.socket() as s:
        s.settimeout(1)
        return s.connect_ex(('127.0.0.1', port)) == 0

def start(name):
    port = 8896 if name == 'api' else 8088 if name == 'edge' else None
    if port is not None and listening(port):
        raise RuntimeError('Port already occupied; refusing to replace existing process: '+str(port))
    output = (RUN/(name+'-console.log')).open('ab')
    handles.append(output)
    if name == 'api':
        args = [php, 'windows.php']
    elif name == 'lottery':
        args = [php, 'scripts/lottery-sync-worker.php']
    elif name in ('business','monitor'):
        args = [php, 'scripts/local-background-worker.php', name]
    else:
        args = [nginx, '-p', prefix, '-c', 'conf/nginx.conf']
    php_child = name in ['api','lottery','business','monitor']
    process = subprocess.Popen(args, cwd=ROOT/'backend' if php_child else RUN, env=environment if php_child else os.environ.copy(), stdin=subprocess.DEVNULL, stdout=output, stderr=subprocess.STDOUT, creationflags=FLAGS)
    children[name] = process
    log('Started '+name+' PID '+str(process.pid))
    if port is None:
        time.sleep(0.5)
        if process.poll() is not None:
            raise RuntimeError(name+' exited during startup')
        return
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError(name+' exited during startup; see private local console log')
        if listening(port):
            return
        if STOP.exists():
            return
        time.sleep(0.2)
    raise RuntimeError(name+' did not become ready')

def stop_children():
    for name in ['lottery','business','monitor']:
        process = children.get(name)
        if process and process.poll() is None:
            if STOP.exists():
                try:
                    process.wait(10)
                except subprocess.TimeoutExpired:
                    process.terminate()
                    process.wait(10)
            else:
                process.terminate()
                process.wait(10)
    edge = children.get('edge')
    if edge and edge.poll() is None:
        subprocess.run([nginx, '-p', prefix, '-c', 'conf/nginx.conf', '-s', 'quit'], cwd=RUN, capture_output=True, creationflags=FLAGS, timeout=10)
        try:
            edge.wait(15)
        except subprocess.TimeoutExpired:
            edge.terminate()
            edge.wait(10)
    api = children.get('api')
    if api and api.poll() is None:
        api.terminate()
        api.wait(15)

try:
    start('api')
    start('edge')
    if environment.get('BACKGROUND_WORKERS_EXTERNAL') == 'true':
        start('business')
        start('monitor')
    if environment.get('LOTTERY_SYNC_ENABLED') == 'true':
        start('lottery')
    while not STOP.exists():
        for name in list(children):
            process = children[name]
            if process.poll() is not None:
                log(name+' exited '+str(process.returncode)+'; restarting in 3 seconds')
                time.sleep(3)
                if not STOP.exists():
                    start(name)
        status = {'supervisorPid': os.getpid(), 'apiPid': children['api'].pid, 'nginxPid': children['edge'].pid,
                  'businessPid': children['business'].pid if 'business' in children else None,
                  'monitorPid': children['monitor'].pid if 'monitor' in children else None,
                  'url': config['url'], 'statePath': config['environment']['DFH_STATE_PATH'], 'updatedAt': datetime.datetime.now().isoformat()}
        status['lotteryPid'] = children['lottery'].pid if 'lottery' in children else None
        temporary = RUN/'processes.tmp'
        temporary.write_text(json.dumps(status, indent=2)+'\n', encoding='utf-8')
        temporary.replace(RUN/'processes.json')
        time.sleep(2)
finally:
    stop_children()
    if STOP.exists():
        STOP.unlink()
    log('Stopped owned processes')
    for handle in handles:
        handle.close()
    lock.close()
