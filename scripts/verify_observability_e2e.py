#!/usr/bin/env python3

from __future__ import annotations

import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from typing import Any

ROOT_DIR = Path(__file__).resolve().parent.parent
API_BASE = os.getenv("API_BASE", "http://localhost:8000/api/v1")
PROM_BASE = os.getenv("PROM_BASE", "http://localhost:9090/api/v1")
GRAFANA_BASE = os.getenv("GRAFANA_BASE", "http://localhost:3000")

JWT_RE = re.compile(r"eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}")


def http_req(
    method: str,
    url: str,
    body: dict[str, Any] | None = None,
    headers: dict[str, str] | None = None,
) -> tuple[int, dict[str, str], Any]:
    req_headers = {"Accept": "application/json", **(headers or {})}
    data = None
    if body is not None:
        data = json.dumps(body).encode("utf-8")
        req_headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, data=data, headers=req_headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            txt = resp.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(txt) if txt else None
            except Exception:
                parsed = txt
            return resp.status, {k.lower(): v for k, v in resp.headers.items()}, parsed
    except urllib.error.HTTPError as err:
        txt = err.read().decode("utf-8", errors="replace")
        try:
            parsed = json.loads(txt) if txt else None
        except Exception:
            parsed = txt
        return err.code, {k.lower(): v for k, v in err.headers.items()}, parsed


def prom_query(expr: str) -> list[dict[str, Any]]:
    q = urllib.parse.urlencode({"query": expr})
    status, _, data = http_req("GET", f"{PROM_BASE}/query?{q}")
    assert status == 200 and data.get("status") == "success", f"PromQL failed for {expr}: {data}"
    return data["data"]["result"]


def prom_alerts() -> list[dict[str, Any]]:
    status, _, data = http_req("GET", f"{PROM_BASE}/alerts")
    assert status == 200 and data.get("status") == "success", f"Prom alerts failed: {data}"
    return data["data"]["alerts"]


def compose(*args: str) -> str:
    proc = subprocess.run(
        ["docker", "compose", *args],
        cwd=str(ROOT_DIR),
        capture_output=True,
        text=True,
        encoding="utf-8",
        errors="replace",
    )
    if proc.returncode != 0:
        raise RuntimeError(f"docker compose {' '.join(args)} failed:\n{proc.stderr}")
    return proc.stdout


def step(title: str) -> None:
    print(f"\n=== {title} ===", flush=True)


def wait_until(desc: str, timeout_s: float, predicate) -> Any:
    deadline = time.time() + timeout_s
    last_err = None
    while time.time() < deadline:
        try:
            val = predicate()
            if val:
                return val
        except Exception as exc:
            last_err = exc
        time.sleep(2)
    raise AssertionError(f"Timeout waiting for {desc} (last_err={last_err})")


def main() -> int:
    step("1) Verify Prometheus targets & Grafana provisioning")
    def all_targets_up():
        status, _, data = http_req("GET", f"{PROM_BASE}/targets")
        if status != 200:
            return False
        active = data["data"]["activeTargets"]
        up_jobs = {t["labels"].get("job") for t in active if t["health"] == "up"}
        down = [t["labels"] for t in active if t["health"] != "up"]
        expected = {"prometheus", "laravel-app", "warehouse", "email-worker", "rabbitmq"}
        if expected.issubset(up_jobs) and not down:
            return active
        return False

    targets = wait_until("all Prometheus targets UP", 60, all_targets_up)
    print(f"OK: {len(targets)} Prometheus targets are UP.")

    st, _, g_health = http_req("GET", f"{GRAFANA_BASE}/api/health")
    assert st == 200 and g_health.get("database") == "ok", f"Grafana unhealthy: {st} {g_health}"
    st, _, dash = http_req("GET", f"{GRAFANA_BASE}/api/dashboards/uid/shop-observability")
    assert st == 200 and dash.get("dashboard", {}).get("uid") == "shop-observability", f"Dashboard missing: {st}"
    print("OK: Grafana healthy & dashboard 'shop-observability' provisioned.")

    step("2) Generate load and verify per-instance metrics, latency, errors & queue metric")
    login_cid = f"trace-login-{uuid.uuid4().hex[:10]}"
    st, hdrs, login_data = http_req(
        "POST",
        f"{API_BASE}/auth/login",
        {"email": "customer1@example.com", "password": "Customer@123"},
        {"X-Correlation-ID": login_cid},
    )
    assert st == 200, f"Login failed: {st} {login_data}"
    assert hdrs.get("x-correlation-id") == login_cid
    token = login_data["data"]["access_token"]

    def hit_products(_i: int):
        http_req("GET", f"{API_BASE}/products")
        http_req("GET", f"{API_BASE}/products/1")

    with ThreadPoolExecutor(max_workers=8) as pool:
        list(pool.map(hit_products, range(18)))
    http_req("GET", f"{API_BASE}/products/999999")

    def metrics_populated():
        reqs = prom_query("sum by (app_instance) (http_requests_total)")
        instances = {r["metric"].get("app_instance"): float(r["value"][1]) for r in reqs}
        dur = prom_query("sum(http_request_duration_seconds_count)")
        errs = prom_query("sum(http_errors_total)")
        q = prom_query('rabbitmq_queue_messages_ready{queue="orders.email"}')
        if len(instances) >= 3 and dur and float(dur[0]["value"][1]) > 0 and errs and float(errs[0]["value"][1]) > 0 and q:
            return instances, float(dur[0]["value"][1]), float(errs[0]["value"][1]), float(q[0]["value"][1])
        return False

    instances, dur_cnt, err_cnt, q_ready = wait_until("Prometheus metrics populated", 30, metrics_populated)
    print(f"OK: Requests per instance = {instances}, duration_samples={dur_cnt}, errors={err_cnt}, orders.email_ready={q_ready}")

    step("3) Trace single order end-to-end via Correlation ID & check log redaction")
    trace_cid = f"trace-e2e-{uuid.uuid4().hex[:12]}"
    st, hdrs, order_res = http_req(
        "POST",
        f"{API_BASE}/orders",
        {"items": [{"product_id": 2, "quantity": 1}]},
        {"Authorization": f"Bearer {token}", "X-Correlation-ID": trace_cid},
    )
    assert st == 201, f"Order creation failed: {st} {order_res}"
    assert hdrs.get("x-correlation-id") == trace_cid
    order_id = order_res["data"]["id"]
    print(f"Created order #{order_id} with X-Correlation-ID={trace_cid}")

    time.sleep(3)

    services_to_check = [
        "nginx", "app-1", "app-2", "app-3", "warehouse",
        "email-worker-1", "email-worker-2", "email-worker-3",
    ]
    matched_by_service: dict[str, list[dict[str, Any]]] = {}
    all_raw_logs = ""
    for svc in services_to_check:
        out = compose("logs", "--since=120s", "--no-log-prefix", svc)
        all_raw_logs += "\n" + out
        for line in out.splitlines():
            line = line.strip()
            if not line or not line.startswith("{"):
                continue
            try:
                rec = json.loads(line)
            except json.JSONDecodeError:
                continue
            if rec.get("correlation_id") == trace_cid:
                matched_by_service.setdefault(rec.get("service", svc), []).append(rec)

    print("Trace entries found per service:", {k: len(v) for k, v in matched_by_service.items()})
    assert "laravel-app" in matched_by_service, "Missing laravel-app trace logs"
    assert "warehouse-service" in matched_by_service, "Missing warehouse-service trace logs"
    assert "email-worker" in matched_by_service, "Missing email-worker trace logs"

    assert "Customer@123" not in all_raw_logs, "Plaintext password leaked into logs!"
    assert token not in all_raw_logs, "JWT access token leaked into logs!"
    assert not JWT_RE.search(all_raw_logs), "Unredacted JWT pattern found in logs!"
    print("OK: End-to-end trace verified across Laravel -> Warehouse -> Email Worker, and 0 secrets leaked!")

    step("4) Trigger alerts by stopping warehouse & filling email queue")
    try:
        compose("stop", "warehouse")
        for _ in range(5):
            http_req("POST", f"{API_BASE}/orders", {"items": [{"product_id": 2, "quantity": 1}]}, {"Authorization": f"Bearer {token}"})

        def warehouse_alerts_firing():
            firing = {a["labels"]["alertname"] for a in prom_alerts() if a["state"] == "firing"}
            if "ServiceDown" in firing and "HighErrorRate" in firing:
                return firing
            return False

        firing = wait_until("ServiceDown and HighErrorRate firing", 45, warehouse_alerts_firing)
        print(f"OK: Warehouse outage triggered firing alerts: {sorted(firing)}")
    finally:
        compose("start", "warehouse")

    try:
        compose("stop", "email-worker-1", "email-worker-2", "email-worker-3")
        for _ in range(12):
            st, _, res = http_req(
                "POST",
                f"{API_BASE}/orders",
                {"items": [{"product_id": 2, "quantity": 1}]},
                {"Authorization": f"Bearer {token}"},
            )
            assert st == 201, f"Order failed while workers stopped: {st} {res}"

        def queue_alert_firing():
            firing = {a["labels"]["alertname"] for a in prom_alerts() if a["state"] == "firing"}
            if "QueueBacklogHigh" in firing:
                return firing
            return False

        firing_q = wait_until("QueueBacklogHigh firing", 45, queue_alert_firing)
        print(f"OK: Queue backlog alert triggered: {sorted(firing_q)}")
    finally:
        compose("start", "email-worker-1", "email-worker-2", "email-worker-3")

    wait_until(
        "orders.email queue drained",
        30,
        lambda: float(prom_query('max(rabbitmq_queue_messages_ready{queue="orders.email"})')[0]["value"][1]) == 0,
    )
    print("OK: Email workers recovered and drained orders.email queue.")
    print("\nALL OBSERVABILITY PROOFS PASSED!")
    return 0


if __name__ == "__main__":
    sys.exit(main())
