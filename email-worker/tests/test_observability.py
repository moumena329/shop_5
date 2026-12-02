import json
import logging
from io import StringIO

from observability import JsonLogFormatter, correlation_scope, redact_string
from test_worker import FakeChannel, FakeIdempotency, FakeSender, make_delivery, sample_payload
from worker import WORKER_ID, WORKER_MESSAGES, EmailDeliveryError, MessageProcessor, Config


def test_json_formatter_emits_valid_json_with_correlation_id_and_redacts_secrets():
    stream = StringIO()
    handler = logging.StreamHandler(stream)
    handler.setFormatter(JsonLogFormatter(service="email-worker", instance="email-worker-test"))
    logger = logging.getLogger("obs-test")
    logger.handlers.clear()
    logger.setLevel(logging.INFO)
    logger.propagate = False
    logger.addHandler(handler)

    jwt_tok = "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxIn0.abcdef123456"
    with correlation_scope("corr-xyz-99", order_id=77):
        logger.info(
            "Auth Bearer %s db=postgresql://shop:TopSecretPass@db:5432/shop",
            jwt_tok,
            extra={"password": "UserSecret!9", "token": jwt_tok, "safe": "visible"},
        )

    raw = stream.getvalue().strip()
    data = json.loads(raw)
    assert data["service"] == "email-worker"
    assert data["instance"] == "email-worker-test"
    assert data["correlation_id"] == "corr-xyz-99"
    assert data["context"]["order_id"] == 77
    assert data["context"]["password"] == "[REDACTED]"
    assert data["context"]["token"] == "[REDACTED]"
    assert data["context"]["safe"] == "visible"
    assert "TopSecretPass" not in raw
    assert "UserSecret!9" not in raw
    assert jwt_tok not in raw
    assert "Secret" not in redact_string("password=MySecret123")


def test_worker_propagates_correlation_id_and_records_metrics():
    cfg = Config(max_retries=2)
    sender = FakeSender(fail_with=EmailDeliveryError("SMTP temporary failure"))
    idem = FakeIdempotency()
    ch = FakeChannel()
    payload = sample_payload()
    payload["correlation_id"] = "trace-order-888"
    method, props = make_delivery(tag=5, headers={"x-retry-count": 0, "x-correlation-id": "trace-order-888"})

    before = WORKER_MESSAGES.labels(worker_id=WORKER_ID, outcome="retry")._value.get()
    MessageProcessor(cfg, sender, idem).handle(ch, method, props, json.dumps(payload).encode())
    after = WORKER_MESSAGES.labels(worker_id=WORKER_ID, outcome="retry")._value.get()

    assert after == before + 1
    assert len(ch.published) == 1
    pub_props = ch.published[0]["properties"]
    assert pub_props.correlation_id == "trace-order-888"
    assert pub_props.headers["x-correlation-id"] == "trace-order-888"
