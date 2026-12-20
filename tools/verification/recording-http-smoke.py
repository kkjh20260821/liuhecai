"""Exercise the recording pause through an isolated real Webman HTTP process."""
from __future__ import annotations

import json
import os
import pathlib
import tempfile
import shutil
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
import uuid


ROOT = pathlib.Path(__file__).resolve().parents[2]
BACKEND = ROOT / "backend"
PORT = 8794
suffix = uuid.uuid4().hex
state = BACKEND / "runtime" / f"recording-http-{suffix}.json"
stdout = state.with_suffix(".out.log")
stderr = state.with_suffix(".err.log")
env = os.environ.copy()
env.update(
    {
        "APP_HOST": "127.0.0.1",
        "APP_PORT": str(PORT),
        "DFH_STATE_PATH": str(state),
        "DB_DRIVER": "json",
        "COOKIE_SECURE": "false",
        "WEBMAN_WORKERS": "1",
        "DEMO_ACCESS_CODE": "local-demo-gate",
        "DEMO_LOGIN": "demo@example.test",
        "DEMO_PASSWORD": "ChangeMe_12345",
        "RECORDING_BLOCKED_UNTIL": str(int(time.time()) + 600),
        "RECORDING_BLOCK_MESSAGE": "维护期间暂停录单",
    }
)


def request(opener, method, path, body=None):
    data = None if body is None else json.dumps(body, ensure_ascii=False).encode()
    request_obj = urllib.request.Request(
        f"http://127.0.0.1:{PORT}{path}",
        data=data,
        method=method,
        headers={"Accept": "application/json", "Content-Type": "application/json"},
    )
    try:
        with opener.open(request_obj, timeout=10) as response:
            return response.status, json.loads(response.read().decode())
    except urllib.error.HTTPError as exc:
        return exc.code, json.loads(exc.read().decode())


def open_stream(opener, path):
    request_obj = urllib.request.Request(
        f"http://127.0.0.1:{PORT}{path}",
        method="GET",
        headers={"Accept": "text/event-stream"},
    )
    return opener.open(request_obj, timeout=10)


def change_issue_fixture(path):
    state = json.loads(path.read_text(encoding="utf-8-sig"))
    market = state["issueCatalog"]["markets"]["MACAU"]
    choices = [row["issueNumber"] for row in market["items"] if row["issueNumber"] != market["current"]]
    assert choices
    market["current"] = choices[0]
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", dir=path.parent, delete=False) as temp:
        json.dump(state, temp, ensure_ascii=False)
        staged = pathlib.Path(temp.name)
    staged.replace(path)
    return choices[0]


def main():
    with stdout.open("wb") as out, stderr.open("wb") as err:
        child = subprocess.Popen(["php", "windows.php"], cwd=BACKEND, env=env, stdout=out, stderr=err)
    try:
        for _ in range(60):
            try:
                status, _ = request(urllib.request.build_opener(), "GET", "/health")
                if status == 200:
                    break
            except OSError:
                pass
            time.sleep(0.25)
        else:
            raise RuntimeError(f"isolated Webman did not start: {stderr.read_text(errors='replace')}")

        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor())
        assert request(opener, "POST", "/api/auth/access", {"code": "local-demo-gate"})[0] == 200
        assert request(opener, "POST", "/api/auth/login", {"login": "demo@example.test", "password": "ChangeMe_12345"})[0] == 200
        status, payload = request(opener, "GET", "/api/system/recording-status")
        assert status == 200 and payload["data"]["blocked"] is True
        assert payload["data"]["message"] == "维护期间暂停录单"
        tema_status, tema = request(opener, "GET", "/api/bets/tema/context?salespersonId=manager")
        assert tema_status == 200 and all(key in tema["data"] for key in ("allowed", "odds", "rebateRate", "shareRate"))
        issue_events_status, issue_events = request(opener, "GET", "/api/current-issue/events")
        bets_updates_status, bets_updates = request(opener, "GET", "/api/bets/updates")
        assert issue_events_status == bets_updates_status == 200
        assert isinstance(issue_events["data"]["revision"], str) and isinstance(bets_updates["data"]["revision"], str)
        issue_stream = open_stream(opener, "/api/current-issue/events")
        bets_stream = open_stream(opener, "/api/bets/updates")
        assert issue_stream.status == bets_stream.status == 200
        assert issue_stream.headers.get("Content-Type", "").lower().startswith("text/event-stream")
        assert bets_stream.headers.get("Content-Type", "").lower().startswith("text/event-stream")
        assert issue_stream.readline().decode("utf-8").strip() == "event: ready"
        assert bets_stream.readline().decode("utf-8").strip() == "event: ready"
        change_issue_fixture(state)
        issue_events = []
        while len(issue_events) < 12:
            line = issue_stream.readline().decode("utf-8", errors="replace").strip()
            if line.startswith("event:"):
                issue_events.append(line)
                if line == "event: draw-changed":
                    break
        assert "event: draw-changed" in issue_events, f"issue stream did not publish after fixture change: {issue_events}"
        issue_stream.close()
        issue_status, issue_payload = request(opener, "GET", "/api/current-issue?lotteryCode=MACAU")
        assert issue_status == 200
        issue = issue_payload["data"]["current"]
        baseline = json.loads(state.read_text(encoding="utf-8-sig"))
        bet_status, bet = request(opener, "POST", "/api/bets/tema", {"requestId": "recording-http-bet-1234", "salespersonId": "manager", "lotteryCode": "MACAU", "issueNumber": issue, "items": [{"number": 1, "amount": "1"}]})
        task_status, task = request(opener, "POST", "/api/bets/quick/tasks", {"taskId": "recording-http-task-1234", "sourceBatchId": "recording-http-task-1234", "rawText": "特码 01 各1", "salespersonId": "manager", "sourceLotteryCode": "MACAU", "fallbackLotteryCode": "MACAU", "sourceIssueNumber": issue})
        image_status, image = request(opener, "POST", "/api/bets/quick/image-cases/nonexistent/recognize", {})
        repair_status, repair = request(opener, "POST", "/api/bets/quick/image-cases/nonexistent/repair", {})
        insert_status, inserted = request(opener, "POST", "/api/bets/quick/nonexistent/insert-after", {})
        for name, actual in (("direct bet", bet_status), ("quick task", task_status), ("image recognize", image_status), ("image repair", repair_status), ("insert after", insert_status)):
            assert actual == 409, f"{name} returned {actual}"
        assert all(row["code"] == "ORDER_RECORDING_PAUSED" for row in (bet, task, image, repair, inserted))
        saved = json.loads(state.read_text(encoding="utf-8-sig"))
        assert saved.get("orders") == baseline.get("orders") and saved.get("quickTasks") == baseline.get("quickTasks"), "a rejected request changed business state"
        logout_status, _ = request(opener, "POST", "/api/auth/logout", {})
        assert logout_status == 200
        expiry_events = []
        while len(expiry_events) < 8:
            line = bets_stream.readline().decode("utf-8", errors="replace").strip()
            if line.startswith("event:"):
                expiry_events.append(line)
                if line == "event: auth-expired":
                    break
        bets_stream.close()
        assert "event: auth-expired" in expiry_events, f"event stream did not end when session expired: {expiry_events}"
        print(json.dumps({"recordingStatus": status, "temaContext": tema_status, "issueEvents": {"status": issue_events_status, "firstEvent": "ready", "changeEvent": "draw-changed"}, "betsUpdates": {"status": bets_updates_status, "firstEvent": "ready", "authExpiry": "auth-expired"}, "directBet": bet_status, "quickTask": task_status, "imageRecognize": image_status, "imageRepair": repair_status, "insertAfter": insert_status, "persistedOrders": len(saved.get("orders", [])), "persistedQuickTasks": len(saved.get("quickTasks", [])), "errorCode": bet["code"]}, ensure_ascii=False))
    finally:
        if child.poll() is None:
            child.terminate()
            try:
                child.wait(timeout=10)
            except subprocess.TimeoutExpired:
                child.kill()
                child.wait()
        for path in (state, pathlib.Path(f"{state}.security"), stdout, stderr):
            for attempt in range(10):
                try:
                    if path.is_dir():
                        shutil.rmtree(path)
                    else:
                        path.unlink(missing_ok=True)
                    break
                except PermissionError:
                    if attempt == 9:
                        raise
                    time.sleep(0.2)


if __name__ == "__main__":
    main()
