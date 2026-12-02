import json
from types import SimpleNamespace
from typing import Any

import pytest

from worker import (
    Config,
    EmailDeliveryError,
    MessageProcessor,
    build_confirmation_email,
    declare_topology,
)


class FakeChannel:
    def __init__(self) -> None:
        self.exchanges: list[dict[str, Any]] = []
        self.queues: list[dict[str, Any]] = []
        self.bindings: list[dict[str, Any]] = []
        self.published: list[dict[str, Any]] = []
        self.acked: list[int] = []

    def exchange_declare(self, **kwargs: Any) -> None:
        self.exchanges.append(kwargs)

    def queue_declare(self, **kwargs: Any) -> None:
        self.queues.append(kwargs)

    def queue_bind(self, **kwargs: Any) -> None:
        self.bindings.append(kwargs)

    def basic_publish(self, exchange: str, routing_key: str, body: bytes, properties: Any) -> None:
        self.published.append({
            "exchange": exchange,
            "routing_key": routing_key,
            "body": body,
            "properties": properties,
        })

    def basic_ack(self, delivery_tag: int) -> None:
        self.acked.append(delivery_tag)


class FakeSender:
    def __init__(self, fail_with: Exception | None = None) -> None:
        self.fail_with = fail_with
        self.sent: list[dict[str, Any]] = []

    def send(self, payload: dict[str, Any]) -> None:
        if self.fail_with:
            raise self.fail_with
        self.sent.append(payload)


class FakeIdempotency:
    def __init__(self) -> None:
        self.seen: set[str] = set()

    def is_processed(self, event_id: str) -> bool:
        return event_id in self.seen

    def mark_processed(self, event_id: str) -> None:
        self.seen.add(event_id)


def sample_payload() -> dict[str, Any]:
    return {
        "event_id": "evt-1234",
        "event_type": "order.placed",
        "order_id": 42,
        "customer": {"id": 2, "name": "Sara", "email": "sara@example.com"},
        "total": "149.50",
        "status": "pending",
        "items": [{"product_id": 1, "product_name": "Keyboard", "unit_price": "149.50", "quantity": 1}],
        "created_at": "2026-11-18T12:00:00Z",
    }


def make_delivery(tag: int = 1, headers: dict[str, Any] | None = None):
    return SimpleNamespace(delivery_tag=tag), SimpleNamespace(headers=headers or {})


def test_declare_topology_creates_durable_main_retry_and_dlq():
    cfg = Config(retry_delay_ms=5000)
    ch = FakeChannel()
    declare_topology(ch, cfg)

    ex_names = {e["exchange"]: e for e in ch.exchanges}
    assert ex_names["shop.events"]["durable"] is True
    assert ex_names["shop.events.retry"]["durable"] is True
    assert ex_names["shop.events.dlx"]["durable"] is True

    q_names = {q["queue"]: q for q in ch.queues}
    assert q_names["orders.email"]["durable"] is True
    assert q_names["orders.email.dlq"]["durable"] is True
    retry_q = q_names["orders.email.retry"]
    assert retry_q["durable"] is True
    assert retry_q["arguments"]["x-message-ttl"] == 5000
    assert retry_q["arguments"]["x-dead-letter-exchange"] == "shop.events"
    assert retry_q["arguments"]["x-dead-letter-routing-key"] == "order.placed"


def test_successful_delivery_sends_email_marks_idempotent_and_acks():
    cfg = Config(max_retries=3)
    sender = FakeSender()
    idem = FakeIdempotency()
    ch = FakeChannel()
    method, props = make_delivery(tag=7)

    MessageProcessor(cfg, sender, idem).handle(ch, method, props, json.dumps(sample_payload()).encode())

    assert len(sender.sent) == 1
    assert sender.sent[0]["order_id"] == 42
    assert idem.is_processed("evt-1234") is True
    assert ch.acked == [7]
    assert ch.published == []


def test_duplicate_event_is_skipped_without_resending():
    cfg = Config(max_retries=3)
    sender = FakeSender()
    idem = FakeIdempotency()
    idem.mark_processed("evt-1234")
    ch = FakeChannel()
    method, props = make_delivery(tag=9)

    MessageProcessor(cfg, sender, idem).handle(ch, method, props, json.dumps(sample_payload()).encode())

    assert sender.sent == []
    assert ch.acked == [9]
    assert ch.published == []


def test_failed_delivery_below_max_retries_routes_to_retry_queue():
    cfg = Config(max_retries=3)
    sender = FakeSender(fail_with=EmailDeliveryError("SMTP timeout"))
    idem = FakeIdempotency()
    ch = FakeChannel()
    method, props = make_delivery(tag=11, headers={"x-retry-count": 1})

    MessageProcessor(cfg, sender, idem).handle(ch, method, props, json.dumps(sample_payload()).encode())

    assert ch.acked == [11]
    assert len(ch.published) == 1
    pub = ch.published[0]
    assert pub["exchange"] == "shop.events.retry"
    assert pub["routing_key"] == "order.placed.retry"
    assert pub["properties"].delivery_mode == 2
    assert pub["properties"].headers["x-retry-count"] == 2
    assert "SMTP timeout" in pub["properties"].headers["x-last-error"]


def test_failed_delivery_after_max_retries_routes_to_dlq():
    cfg = Config(max_retries=3)
    sender = FakeSender(fail_with=EmailDeliveryError("Mailbox permanently rejected"))
    idem = FakeIdempotency()
    ch = FakeChannel()
    method, props = make_delivery(tag=15, headers={"x-retry-count": 3})

    MessageProcessor(cfg, sender, idem).handle(ch, method, props, json.dumps(sample_payload()).encode())

    assert ch.acked == [15]
    assert len(ch.published) == 1
    pub = ch.published[0]
    assert pub["exchange"] == "shop.events.dlx"
    assert pub["routing_key"] == "order.placed.dlq"
    assert pub["properties"].delivery_mode == 2
    assert pub["properties"].headers["x-retry-count"] == 3
    assert "Mailbox permanently rejected" in pub["properties"].headers["x-last-error"]
    assert "x-failed-at" in pub["properties"].headers


def test_invalid_json_goes_straight_to_dlq():
    cfg = Config(max_retries=3)
    sender = FakeSender()
    idem = FakeIdempotency()
    ch = FakeChannel()
    method, props = make_delivery(tag=21)

    MessageProcessor(cfg, sender, idem).handle(ch, method, props, b"{not-valid-json")

    assert sender.sent == []
    assert ch.acked == [21]
    assert len(ch.published) == 1
    assert ch.published[0]["exchange"] == "shop.events.dlx"
    assert ch.published[0]["routing_key"] == "order.placed.dlq"


def test_build_confirmation_email_contains_order_details():
    msg = build_confirmation_email(sample_payload(), Config())
    assert msg["To"] == "sara@example.com"
    assert "#42" in msg["Subject"]
    parts = [part.get_content() for part in msg.iter_parts()]
    assert len(parts) == 2
    for content in parts:
        assert "Keyboard" in content
        assert "149.50" in content
        assert "Sara" in content
