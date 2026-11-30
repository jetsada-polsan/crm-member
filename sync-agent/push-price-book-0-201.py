"""Publish a complete Bplus set-0 snapshot from the source Windows agent."""
import json
import msvcrt
import os
import subprocess
import sys
import time
import urllib.error
import urllib.request
import uuid
from datetime import datetime
from pathlib import Path

import popstar_api_monitor_201 as monitor
from agent.http_client import HOME_CRM_VPN_URL, open_crm_request, send_batch


BASE = Path(__file__).resolve().parent
DATA = Path(os.environ.get("LOCALAPPDATA") or Path.home() / "AppData" / "Local") / "PopstarCrmAgent201"


def log(message):
    DATA.mkdir(parents=True, exist_ok=True)
    with (DATA / "price-push.log").open("a", encoding="utf-8") as handle:
        handle.write(f"{datetime.now().astimezone().isoformat(timespec='seconds')} {message}\n")


def price_request(base_url, token, method, payload):
    request = urllib.request.Request(
        f"{base_url}/api/sync/v1/price-request",
        data=json.dumps(payload).encode("utf-8"),
        method=method,
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": "application/json",
            "Accept": "application/json",
            "User-Agent": "PopstarSyncAgent/2.0",
        },
    )
    with open_crm_request(base_url, request, timeout=15) as response:
        return json.loads(response.read())


def run(on_demand):
    monitor.SETTINGS_PATH = DATA / "monitor-settings.json"
    cfg = monitor.load_env_files()
    base_url = cfg.get("SYNC_BASE_URL", "").strip().rstrip("/")
    if base_url == "http://127.0.0.1:18090":
        base_url = HOME_CRM_VPN_URL
    token = cfg.get("SYNC_API_TOKEN", "").strip()
    if not base_url.startswith("https://") or len(token) < 32:
        log("failed stage=config: missing HTTPS destination or sync token")
        return 1

    request_id = None
    if on_demand:
        try:
            request_id = price_request(base_url, token, "POST", {}).get("request_id")
            if request_id is None:
                return 0
            request_id = str(uuid.UUID(request_id))
        except (OSError, ValueError, TypeError) as exc:
            status = exc.code if isinstance(exc, urllib.error.HTTPError) else None
            log(f"failed stage=claim status={status or '-'} type={type(exc).__name__}")
            return 1

    result = publish_prices(base_url, token, request_id or str(uuid.uuid4()))
    if result and request_id:
        try:
            price_request(base_url, token, "PATCH", {"request_id": request_id})
        except (OSError, ValueError) as exc:
            log(f"failed stage=report type={type(exc).__name__}")
    return result


def publish_prices(base_url, token, batch_id):
    try:
        powershell = Path(os.environ["SystemRoot"]) / "System32" / "WindowsPowerShell" / "v1.0" / "powershell.exe"
        result = subprocess.run(
            [str(powershell), "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass",
             "-File", str(BASE / "sync-price-book-0.ps1"), "-ExportJson"],
            cwd=BASE, capture_output=True, check=True, timeout=120,
            creationflags=subprocess.CREATE_NO_WINDOW,
        )
        rows = json.loads(result.stdout.decode("utf-8-sig"))["rows"]
        if not isinstance(rows, list) or not 1 <= len(rows) <= 10000:
            raise ValueError("Price snapshot is empty or exceeds the limit")
    except (OSError, ValueError, subprocess.SubprocessError, KeyError) as exc:
        log(f"failed stage=sql-export type={type(exc).__name__}")
        return 1

    payload = json.dumps(
        {"batch_id": batch_id, "source": "BPLUS", "records": rows},
        ensure_ascii=False, separators=(",", ":"),
    )
    for attempt in range(3):
        try:
            reply = send_batch(base_url, token, "prices", payload, timeout=60)
            if reply.get("batch_id") != batch_id or reply.get("received") != len(rows):
                raise ValueError("Snapshot acknowledgement does not match")
            log(f"ok rows={len(rows)} batch={batch_id}")
            return 0
        except (OSError, ValueError, RuntimeError) as exc:
            status = exc.code if isinstance(exc, urllib.error.HTTPError) else None
            log(f"failed stage=push attempt={attempt + 1} status={status or '-'} type={type(exc).__name__}")
            if attempt == 2 or (status and status < 500 and status != 429):
                return 1
            time.sleep(5 * (attempt + 1))
    return 1


def main():
    on_demand = sys.argv[1:] == ["--on-demand"]
    if sys.argv[1:] and not on_demand:
        return 2
    DATA.mkdir(parents=True, exist_ok=True)
    with (DATA / "price-push.lock").open("a+b") as lock:
        lock.seek(0)
        try:
            msvcrt.locking(lock.fileno(), msvcrt.LK_NBLCK, 1)
        except OSError:
            return 0 if on_demand else 1
        return run(on_demand)


if __name__ == "__main__":
    sys.exit(main())
