#!/usr/bin/env python3

from __future__ import annotations

import argparse
import base64
import json
import os
import socket
import struct
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any

API_BASE = os.getenv("API_BASE", "http://localhost:8000/api/v1")
REVERB_HOST = os.getenv("REVERB_HOST", "127.0.0.1")
REVERB_PORT = int(os.getenv("REVERB_PORT", "8081"))
REVERB_KEY = os.getenv("REVERB_APP_KEY", "shop-reverb-key")
RMQ_API = os.getenv("RMQ_API", "http://localhost:15672/api")
RMQ_USER = os.getenv("RABBITMQ_USER", "shop")
RMQ_PASS = os.getenv("RABBITMQ_PASSWORD", "shop")


def http_json(
    method: str,
    url: str,
    body: dict[str, Any] | None = None,
    token: str | None = None,
    basic_auth: tuple[str, str] | None = None,
) -> tuple[int, Any]:
    headers = {"Accept": "application/json"}
    data = None
    if body is not None:
        data = json.dumps(body).encode("utf-8")
        headers["Content-Type"] = "application/json"
    if token:
        headers["Authorization"] = f"Bearer {token}"
    if basic_auth:
        raw = f"{basic_auth[0]}:{basic_auth[1]}".encode("utf-8")
        headers["Authorization"] = "Basic " + base64.b64encode(raw).decode("ascii")
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=10) as resp:
            txt = resp.read().decode("utf-8")
            return resp.status, json.loads(txt) if txt else None
    except urllib.error.HTTPError as err:
        txt = err.read().decode("utf-8")
        try:
            parsed = json.loads(txt) if txt else None
        except Exception:
            parsed = txt
        return err.code, parsed


class MinimalWebSocket:

    def __init__(self, host: str, port: int, path: str) -> None:
        self.sock = socket.create_connection((host, port), timeout=10)
        key = base64.b64encode(os.urandom(16)).decode("ascii")
        handshake = (
            f"GET {path} HTTP/1.1\r\n"
            f"Host: {host}:{port}\r\n"
            f"Upgrade: websocket\r\n"
            f"Connection: Upgrade\r\n"
            f"Sec-WebSocket-Key: {key}\r\n"
            f"Sec-WebSocket-Version: 13\r\n\r\n"
        )
        self.sock.sendall(handshake.encode("ascii"))
        resp = b""
        while b"\r\n\r\n" not in resp:
            chunk = self.sock.recv(4096)
            if not chunk:
                raise RuntimeError("WebSocket handshake closed unexpectedly")
            resp += chunk
        status_line = resp.split(b"\r\n", 1)[0].decode("ascii", errors="replace")
        if "101" not in status_line:
            raise RuntimeError(f"WebSocket handshake failed: {status_line}")
        self._buf = resp.split(b"\r\n\r\n", 1)[1]

    def _read_exact(self, n: int) -> bytes:
        while len(self._buf) < n:
            chunk = self.sock.recv(4096)
            if not chunk:
                raise RuntimeError("WebSocket closed while reading")
            self._buf += chunk
        out, self._buf = self._buf[:n], self._buf[n:]
        return out

    def send_text(self, text: str) -> None:
        payload = text.encode("utf-8")
        mask = os.urandom(4)
        header = bytearray([0x81])
        length = len(payload)
        if length < 126:
            header.append(0x80 | length)
        elif length < 65536:
            header.append(0x80 | 126)
            header.extend(struct.pack("!H", length))
        else:
            header.append(0x80 | 127)
            header.extend(struct.pack("!Q", length))
        masked = bytes(b ^ mask[i % 4] for i, b in enumerate(payload))
        self.sock.sendall(bytes(header) + mask + masked)

    def recv_json(self, timeout: float = 10.0) -> dict[str, Any]:
        self.sock.settimeout(timeout)
        while True:
            b1, b2 = self._read_exact(2)
            opcode = b1 & 0x0F
            masked = bool(b2 & 0x80)
            length = b2 & 0x7F
            if length == 126:
                length = struct.unpack("!H", self._read_exact(2))[0]
            elif length == 127:
                length = struct.unpack("!Q", self._read_exact(8))[0]
            mask = self._read_exact(4) if masked else b""
            data = self._read_exact(length)
            if masked:
                data = bytes(b ^ mask[i % 4] for i, b in enumerate(data))
            if opcode == 0x9:
                self.sock.sendall(bytes([0x8A, 0x80]) + b"\x00\x00\x00\x00")
                continue
            if opcode == 0x8:
                raise RuntimeError("WebSocket closed by server")
            if opcode == 0x1:
                msg = json.loads(data.decode("utf-8"))
                if msg.get("event") == "pusher:ping":
                    self.send_text(json.dumps({"event": "pusher:pong", "data": {}}))
                    continue
                return msg

    def close(self) -> None:
        try:
            self.sock.close()
        except Exception:
            pass


def subscribe_private(token: str, channel: str) -> MinimalWebSocket:
    path = f"/app/{REVERB_KEY}?protocol=7&client=python-e2e&version=1.0&flash=false"
    ws = MinimalWebSocket(REVERB_HOST, REVERB_PORT, path)
    est = ws.recv_json(timeout=5)
    assert est["event"] == "pusher:connection_established", f"unexpected event: {est}"
    data = json.loads(est["data"]) if isinstance(est["data"], str) else est["data"]
    socket_id = data["socket_id"]

    status, auth = http_json(
        "POST",
        f"{API_BASE}/broadcasting/auth",
        {"socket_id": socket_id, "channel_name": channel},
        token=token,
    )
    assert status == 200, f"broadcast auth failed for {channel}: {status} {auth}"
    ws.send_text(json.dumps({"event": "pusher:subscribe", "data": {"channel": channel, "auth": auth["auth"]}}))
    sub = ws.recv_json(timeout=5)
    assert sub["event"] == "pusher_internal:subscription_succeeded", f"subscribe failed: {sub}"
    return ws


def login(email: str, password: str) -> str:
    st, data = http_json("POST", f"{API_BASE}/auth/login", {"email": email, "password": password})
    assert st == 200, f"login failed for {email}: {st} {data}"
    return data["data"]["access_token"]


def get_queue_info(queue_name: str) -> dict[str, Any]:
    try:
        out = subprocess.check_output(
            ["docker", "compose", "exec", "-T", "rabbitmq", "rabbitmqctl", "list_queues", "-q", "name", "messages", "messages_ready", "messages_unacknowledged"],
            text=True,
            stderr=subprocess.DEVNULL,
            timeout=10,
        )
        for line in out.splitlines():
            parts = line.split()
            if len(parts) >= 4 and parts[0] == queue_name:
                return {
                    "name": parts[0],
                    "messages": int(parts[1]),
                    "messages_ready": int(parts[2]),
                    "messages_unacknowledged": int(parts[3]),
                }
    except Exception:
        pass
    url = f"{RMQ_API}/queues/%2F/{urllib.parse.quote(queue_name, safe='')}"
    st, data = http_json("GET", url, basic_auth=(RMQ_USER, RMQ_PASS))
    assert st == 200, f"RabbitMQ API error for {queue_name}: {st} {data}"
    return data


def ensure_stock(admin_token: str, product_id: int = 1, qty: int = 500) -> None:
    st, data = http_json("PUT", f"{API_BASE}/products/{product_id}/stock", {"quantity": qty}, token=admin_token)
    assert st == 200, f"set stock failed: {st} {data}"


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--skip-dlq", action="store_true", help="Skip 3x retry + DLQ wait")
    parser.add_argument("--skip-worker-stop", action="store_true", help="Skip stopping/starting email-worker")
    args = parser.parse_args()

    print("1) Logging in seeded accounts (admin, customer1, customer2)...")
    admin_tok = login("admin@example.com", "Admin@12345")
    c1_tok = login("customer1@example.com", "Customer@123")
    c2_tok = login("customer2@example.com", "Customer@123")
    ensure_stock(admin_tok, 1, 500)
    print("   OK")

    print("2) Verifying real-time channel authorization rules (401/403/200)...")
    st, _ = http_json("POST", f"{API_BASE}/broadcasting/auth", {"socket_id": "1.1", "channel_name": "private-admin.orders"})
    assert st == 401, f"expected 401 unauthenticated, got {st}"
    st, _ = http_json("POST", f"{API_BASE}/broadcasting/auth", {"socket_id": "1.1", "channel_name": "private-admin.orders"}, token=c1_tok)
    assert st == 403, f"expected 403 customer on admin channel, got {st}"
    print("   OK (unauthenticated=401, customer->admin=403)")

    print("3) Real-time Admin Dashboard proof: subscribe admin -> customer creates order -> instant WS event...")
    admin_ws = subscribe_private(admin_tok, "private-admin.orders")
    try:
        t0 = time.monotonic()
        st, order_res = http_json("POST", f"{API_BASE}/orders", {"items": [{"product_id": 1, "quantity": 1}]}, token=c1_tok)
        api_ms = (time.monotonic() - t0) * 1000
        assert st == 201, f"create order failed: {st} {order_res}"
        order_id = order_res["data"]["id"]
        print(f"   Order #{order_id} created in {api_ms:.0f}ms (non-blocking)")

        ev = admin_ws.recv_json(timeout=5)
        assert ev["event"] == "order.created", f"expected order.created, got {ev}"
        ev_data = json.loads(ev["data"]) if isinstance(ev["data"], str) else ev["data"]
        assert ev_data["order_id"] == order_id, f"order_id mismatch: {ev_data}"
        print(f"   Admin WS received order.created for Order #{order_id} immediately! OK")
    finally:
        admin_ws.close()

    print("4) Verifying customer2 & admin cannot subscribe to customer1's order channel...")
    st, _ = http_json("POST", f"{API_BASE}/broadcasting/auth", {"socket_id": "2.2", "channel_name": f"private-orders.{order_id}"}, token=c2_tok)
    assert st == 403, f"expected 403 for other customer, got {st}"
    st, _ = http_json("POST", f"{API_BASE}/broadcasting/auth", {"socket_id": "2.2", "channel_name": f"private-orders.{order_id}"}, token=admin_tok)
    assert st == 403, f"expected 403 for admin on customer track channel, got {st}"
    print("   OK (customer2=403, admin=403)")

    print("5) Real-time Customer Order Tracking proof: subscribe customer1 -> admin approves -> instant WS event...")
    cust_ws = subscribe_private(c1_tok, f"private-orders.{order_id}")
    try:
        st, upd = http_json("PATCH", f"{API_BASE}/orders/{order_id}/status", {"status": "confirmed"}, token=admin_tok)
        assert st == 200, f"status update failed: {st} {upd}"
        ev = cust_ws.recv_json(timeout=5)
        assert ev["event"] == "order.status_changed", f"expected order.status_changed, got {ev}"
        ev_data = json.loads(ev["data"]) if isinstance(ev["data"], str) else ev["data"]
        assert ev_data["order_id"] == order_id and ev_data["from"] == "pending" and ev_data["to"] == "confirmed"
        print(f"   Customer WS received order.status_changed ({ev_data['from']} -> {ev_data['to']}) immediately! OK")
    finally:
        cust_ws.close()

    if not args.skip_worker_stop:
        print("6) Durability proof: stop email-worker -> place 2 orders -> verify queued -> start worker -> drained...")
        subprocess.run(["docker", "compose", "stop", "email-worker"], check=True)
        try:
            q_before = get_queue_info("orders.email").get("messages_ready", 0)
            for _ in range(2):
                st, _ = http_json("POST", f"{API_BASE}/orders", {"items": [{"product_id": 1, "quantity": 1}]}, token=c1_tok)
                assert st == 201
            time.sleep(1.5)
            q_after = get_queue_info("orders.email").get("messages_ready", 0)
            assert q_after >= q_before + 2, f"expected >=2 queued messages while worker stopped, got before={q_before} after={q_after}"
            print(f"   While worker stopped: orders.email has {q_after} durable messages waiting. OK")
        finally:
            subprocess.run(["docker", "compose", "start", "email-worker"], check=True)

        deadline = time.monotonic() + 25
        while time.monotonic() < deadline:
            ready = get_queue_info("orders.email").get("messages_ready", 0)
            if ready == 0:
                break
            time.sleep(1)
        final_ready = get_queue_info("orders.email").get("messages_ready", 0)
        assert final_ready == 0, f"expected orders.email to drain to 0 after worker start, still {final_ready}"
        print("   After starting email-worker: orders.email drained to 0 (all queued orders processed!). OK")

    if not args.skip_dlq:
        print("7) Retry + DLQ proof: placing order for undeliverable test email (@dlq.invalid)...")
        dlq_before = get_queue_info("orders.email.dlq").get("messages", 0)
        unique_email = f"dlq_{int(time.time())}@dlq.invalid"
        st, reg = http_json("POST", f"{API_BASE}/auth/register", {
            "name": "DLQ Tester", "email": unique_email, "password": "Password123",
        })
        assert st == 201, f"register dlq user failed: {st} {reg}"
        dlq_tok = reg["data"]["access_token"]
        st, ord_res = http_json("POST", f"{API_BASE}/orders", {"items": [{"product_id": 1, "quantity": 1}]}, token=dlq_tok)
        assert st == 201, f"dlq order failed: {st} {ord_res}"
        dlq_order_id = ord_res["data"]["id"]
        print(f"   Order #{dlq_order_id} created for {unique_email}; waiting for 3 retries + DLQ (~18s)...")

        deadline = time.monotonic() + 35
        dlq_after = dlq_before
        while time.monotonic() < deadline:
            dlq_after = get_queue_info("orders.email.dlq").get("messages", 0)
            if dlq_after > dlq_before:
                break
            time.sleep(1.5)
        assert dlq_after > dlq_before, f"expected DLQ count to grow (before={dlq_before}, after={dlq_after})"
        print(f"   DLQ 'orders.email.dlq' grew from {dlq_before} to {dlq_after} after exhausting retries! OK")

    print("\nALL REQUIREMENT 4 END-TO-END CHECKS PASSED!")
    return 0


if __name__ == "__main__":
    sys.exit(main())
