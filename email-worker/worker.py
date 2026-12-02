
from __future__ import annotations

import json
import logging
import os
import signal
import smtplib
import socket
import ssl
import time
from dataclasses import dataclass
from datetime import datetime, timezone
from email.message import EmailMessage
from typing import Any, Protocol

import pika
import redis
from prometheus_client import Counter, Histogram, start_http_server

from observability import correlation_scope, setup_json_logging

WORKER_ID = os.getenv("WORKER_ID") or socket.gethostname() or "email-worker"
METRICS_PORT = int(os.getenv("METRICS_PORT", "9103"))

setup_json_logging(service="email-worker", instance=WORKER_ID)
logging.getLogger("pika").setLevel(logging.WARNING)
log = logging.getLogger("email-worker")

WORKER_MESSAGES = Counter(
    "email_worker_messages_total",
    "Total messages processed by email-worker",
    ["worker_id", "outcome"],
)
WORKER_DURATION = Histogram(
    "email_worker_processing_duration_seconds",
    "Email processing duration in seconds",
    ["worker_id"],
)


class EmailDeliveryError(Exception):
    pass


@dataclass(frozen=True)
class Config:
    rmq_host: str = "rabbitmq"
    rmq_port: int = 5672
    rmq_user: str = "shop"
    rmq_password: str = "shop"
    rmq_vhost: str = "/"
    exchange: str = "shop.events"
    email_queue: str = "orders.email"
    email_routing_key: str = "order.placed"
    retry_exchange: str = "shop.events.retry"
    retry_queue: str = "orders.email.retry"
    retry_routing_key: str = "order.placed.retry"
    dlx_exchange: str = "shop.events.dlx"
    dlq_queue: str = "orders.email.dlq"
    dlq_routing_key: str = "order.placed.dlq"
    max_retries: int = 3
    retry_delay_ms: int = 5000

    mail_host: str = "sandbox.smtp.mailtrap.io"
    mail_port: int = 2525
    mail_username: str = ""
    mail_password: str = ""
    mail_encryption: str = "tls"
    mail_from_address: str = "orders@shop.local"
    mail_from_name: str = "Shop Orders"
    mail_timeout: int = 15
    simulate_email_fail: bool = False
    fail_email_domain: str = "@dlq.invalid"

    redis_host: str = "redis"
    redis_port: int = 6379
    idempotency_ttl: int = 604800

    @classmethod
    def from_env(cls) -> "Config":
        return cls(
            rmq_host=os.getenv("RABBITMQ_HOST", "rabbitmq"),
            rmq_port=int(os.getenv("RABBITMQ_PORT", "5672")),
            rmq_user=os.getenv("RABBITMQ_USER", "shop"),
            rmq_password=os.getenv("RABBITMQ_PASSWORD", "shop"),
            rmq_vhost=os.getenv("RABBITMQ_VHOST", "/"),
            exchange=os.getenv("RABBITMQ_EXCHANGE", "shop.events"),
            email_queue=os.getenv("RABBITMQ_EMAIL_QUEUE", "orders.email"),
            email_routing_key=os.getenv("RABBITMQ_EMAIL_ROUTING_KEY", "order.placed"),
            retry_exchange=os.getenv("RABBITMQ_RETRY_EXCHANGE", "shop.events.retry"),
            retry_queue=os.getenv("RABBITMQ_RETRY_QUEUE", "orders.email.retry"),
            retry_routing_key=os.getenv("RABBITMQ_RETRY_ROUTING_KEY", "order.placed.retry"),
            dlx_exchange=os.getenv("RABBITMQ_DLX_EXCHANGE", "shop.events.dlx"),
            dlq_queue=os.getenv("RABBITMQ_DLQ_QUEUE", "orders.email.dlq"),
            dlq_routing_key=os.getenv("RABBITMQ_DLQ_ROUTING_KEY", "order.placed.dlq"),
            max_retries=int(os.getenv("MAX_RETRIES", "3")),
            retry_delay_ms=int(os.getenv("RETRY_DELAY_MS", "5000")),
            mail_host=os.getenv("MAIL_HOST", "sandbox.smtp.mailtrap.io"),
            mail_port=int(os.getenv("MAIL_PORT", "2525")),
            mail_username=os.getenv("MAIL_USERNAME", ""),
            mail_password=os.getenv("MAIL_PASSWORD", ""),
            mail_encryption=os.getenv("MAIL_ENCRYPTION", "tls").lower(),
            mail_from_address=os.getenv("MAIL_FROM_ADDRESS", "orders@shop.local"),
            mail_from_name=os.getenv("MAIL_FROM_NAME", "Shop Orders"),
            mail_timeout=int(os.getenv("MAIL_TIMEOUT", "15")),
            simulate_email_fail=os.getenv("SIMULATE_EMAIL_FAIL", "false").lower() in ("1", "true", "yes"),
            fail_email_domain=os.getenv("FAIL_EMAIL_DOMAIN", "@dlq.invalid").lower(),
            redis_host=os.getenv("REDIS_HOST", "redis"),
            redis_port=int(os.getenv("REDIS_PORT", "6379")),
            idempotency_ttl=int(os.getenv("IDEMPOTENCY_TTL_SECONDS", "604800")),
        )


def declare_topology(channel: Any, cfg: Config) -> None:
    channel.exchange_declare(exchange=cfg.exchange, exchange_type="topic", durable=True)
    channel.queue_declare(queue=cfg.email_queue, durable=True)
    channel.queue_bind(queue=cfg.email_queue, exchange=cfg.exchange, routing_key=cfg.email_routing_key)

    channel.exchange_declare(exchange=cfg.retry_exchange, exchange_type="direct", durable=True)
    channel.queue_declare(
        queue=cfg.retry_queue,
        durable=True,
        arguments={
            "x-message-ttl": cfg.retry_delay_ms,
            "x-dead-letter-exchange": cfg.exchange,
            "x-dead-letter-routing-key": cfg.email_routing_key,
        },
    )
    channel.queue_bind(queue=cfg.retry_queue, exchange=cfg.retry_exchange, routing_key=cfg.retry_routing_key)

    channel.exchange_declare(exchange=cfg.dlx_exchange, exchange_type="direct", durable=True)
    channel.queue_declare(queue=cfg.dlq_queue, durable=True)
    channel.queue_bind(queue=cfg.dlq_queue, exchange=cfg.dlx_exchange, routing_key=cfg.dlq_routing_key)


def build_confirmation_email(payload: dict[str, Any], cfg: Config) -> EmailMessage:
    order_id = payload.get("order_id", "?")
    customer = payload.get("customer") or {}
    customer_name = customer.get("name") or "Customer"
    customer_email = (customer.get("email") or "").strip()
    total = payload.get("total", "0.00")
    created_at = payload.get("created_at", "")
    items = payload.get("items") or []

    msg = EmailMessage()
    msg["Subject"] = f"تأكيد الطلب #{order_id} — Order Confirmation #{order_id}"
    msg["From"] = f"{cfg.mail_from_name} <{cfg.mail_from_address}>"
    msg["To"] = customer_email
    msg["X-Order-ID"] = str(order_id)
    if payload.get("event_id"):
        msg["X-Event-ID"] = str(payload["event_id"])

    lines_text = [
        f"مرحباً {customer_name}،",
        f"تم استلام طلبك رقم #{order_id} بنجاح.",
        f"الإجمالي: ${total}",
        f"التاريخ: {created_at}",
        "",
        "تفاصيل المنتجات:",
    ]
    rows_html = []
    for item in items:
        pname = item.get("product_name", f"Product #{item.get('product_id')}")
        qty = item.get("quantity", 1)
        price = item.get("unit_price", "0.00")
        lines_text.append(f"  - {pname} x {qty} (${price})")
        rows_html.append(
            f"<tr><td style='padding:6px 10px;border:1px solid #ddd'>{pname}</td>"
            f"<td style='padding:6px 10px;border:1px solid #ddd'>{qty}</td>"
            f"<td style='padding:6px 10px;border:1px solid #ddd'>${price}</td></tr>"
        )

    lines_text.append("\nشكراً لتسوقك معنا!")
    msg.set_content("\n".join(lines_text))

    items_html = "".join(rows_html) or "<tr><td colspan='3'>—</td></tr>"
    html = f"""<!doctype html>
<html lang="ar" dir="rtl"><body style="font-family:Tahoma,Arial,sans-serif;background:#f8fafc;padding:20px;color:#0f172a">
  <div style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:20px">
    <h2 style="margin-top:0;color:#1d4ed8">تأكيد الطلب #{order_id}</h2>
    <p>مرحباً <strong>{customer_name}</strong>، تم استلام طلبك بنجاح وهو قيد المراجعة.</p>
    <table style="width:100%;border-collapse:collapse;margin:14px 0">
      <thead><tr style="background:#f1f5f9">
        <th style="padding:6px 10px;border:1px solid #ddd;text-align:right">المنتج</th>
        <th style="padding:6px 10px;border:1px solid #ddd;text-align:right">الكمية</th>
        <th style="padding:6px 10px;border:1px solid #ddd;text-align:right">سعر الوحدة</th>
      </tr></thead>
      <tbody>{items_html}</tbody>
    </table>
    <p style="font-size:16px"><strong>الإجمالي: ${total}</strong></p>
    <p style="color:#64748b;font-size:12px">وقت الطلب: {created_at}</p>
  </div>
</body></html>"""
    msg.add_alternative(html, subtype="html")
    return msg


class EmailSender(Protocol):
    def send(self, payload: dict[str, Any]) -> None: ...


class IdempotencyStore(Protocol):
    def is_processed(self, event_id: str) -> bool: ...
    def mark_processed(self, event_id: str) -> None: ...


class SmtpEmailSender:

    def __init__(self, cfg: Config) -> None:
        self.cfg = cfg

    def send(self, payload: dict[str, Any]) -> None:
        customer = payload.get("customer") or {}
        recipient = (customer.get("email") or "").strip()
        if not recipient:
            raise EmailDeliveryError("Missing customer email address in order.placed payload")

        if self.cfg.simulate_email_fail:
            raise EmailDeliveryError("Simulated SMTP failure (SIMULATE_EMAIL_FAIL=true)")

        if self.cfg.fail_email_domain and recipient.lower().endswith(self.cfg.fail_email_domain):
            raise EmailDeliveryError(f"Undeliverable test domain rejected: {recipient}")

        msg = build_confirmation_email(payload, self.cfg)

        try:
            if self.cfg.mail_encryption == "ssl":
                ctx = ssl.create_default_context()
                with smtplib.SMTP_SSL(
                    self.cfg.mail_host, self.cfg.mail_port, timeout=self.cfg.mail_timeout, context=ctx
                ) as smtp:
                    if self.cfg.mail_username:
                        smtp.login(self.cfg.mail_username, self.cfg.mail_password)
                    smtp.send_message(msg)
            else:
                with smtplib.SMTP(self.cfg.mail_host, self.cfg.mail_port, timeout=self.cfg.mail_timeout) as smtp:
                    smtp.ehlo()
                    if self.cfg.mail_encryption == "tls":
                        smtp.starttls(context=ssl.create_default_context())
                        smtp.ehlo()
                    if self.cfg.mail_username:
                        smtp.login(self.cfg.mail_username, self.cfg.mail_password)
                    smtp.send_message(msg)
        except smtplib.SMTPException as exc:
            raise EmailDeliveryError(f"SMTP error ({self.cfg.mail_host}:{self.cfg.mail_port}): {exc}") from exc
        except OSError as exc:
            raise EmailDeliveryError(f"Network error contacting SMTP {self.cfg.mail_host}:{self.cfg.mail_port}: {exc}") from exc


class RedisIdempotencyStore:
    def __init__(self, cfg: Config) -> None:
        self.ttl = cfg.idempotency_ttl
        self.client = redis.Redis(
            host=cfg.redis_host, port=cfg.redis_port, socket_connect_timeout=2, socket_timeout=2, decode_responses=True
        )

    def _key(self, event_id: str) -> str:
        return f"email:sent:{event_id}"

    def is_processed(self, event_id: str) -> bool:
        if not event_id:
            return False
        try:
            return bool(self.client.exists(self._key(event_id)))
        except Exception as exc:
            log.warning("Redis idempotency check skipped: %s", exc)
            return False

    def mark_processed(self, event_id: str) -> None:
        if not event_id:
            return
        try:
            self.client.setex(self._key(event_id), self.ttl, "1")
        except Exception as exc:
            log.warning("Redis idempotency mark skipped: %s", exc)


class MessageProcessor:

    def __init__(self, cfg: Config, sender: EmailSender, idempotency: IdempotencyStore) -> None:
        self.cfg = cfg
        self.sender = sender
        self.idempotency = idempotency

    def handle(self, channel: Any, method: Any, properties: Any, body: bytes) -> None:
        started = time.perf_counter()
        headers = dict(getattr(properties, "headers", None) or {})
        retry_count = int(headers.get("x-retry-count", 0))
        header_cid = headers.get("x-correlation-id") or getattr(properties, "correlation_id", None)

        try:
            payload = json.loads(body.decode("utf-8"))
            if not isinstance(payload, dict):
                raise ValueError("Payload JSON must be an object")
        except Exception as exc:
            with correlation_scope(header_cid, worker_id=WORKER_ID):
                log.error("Poison message (invalid JSON) -> sending directly to DLQ: %s", exc)
                self._send_to_dlq(channel, body, headers, retry_count, f"Invalid JSON payload: {exc}", header_cid)
                channel.basic_ack(delivery_tag=method.delivery_tag)
                WORKER_MESSAGES.labels(worker_id=WORKER_ID, outcome="poison").inc()
                WORKER_DURATION.labels(worker_id=WORKER_ID).observe(max(0.0, time.perf_counter() - started))
            return

        event_id = str(payload.get("event_id") or "")
        order_id = payload.get("order_id", "?")
        recipient = ((payload.get("customer") or {}).get("email") or "").strip()
        correlation_id = str(header_cid or payload.get("correlation_id") or "").strip() or None

        with correlation_scope(correlation_id, worker_id=WORKER_ID, order_id=order_id, event_id=event_id):
            outcome = "sent"
            try:
                if event_id and self.idempotency.is_processed(event_id):
                    outcome = "duplicate"
                    log.info("Duplicate event %s (order #%s) already sent -> ACK", event_id, order_id)
                    channel.basic_ack(delivery_tag=method.delivery_tag)
                    return

                try:
                    log.info(
                        "Sending confirmation email for order #%s to %s (attempt %d/%d)",
                        order_id, recipient or "<missing>", retry_count + 1, self.cfg.max_retries + 1,
                    )
                    self.sender.send(payload)
                    if event_id:
                        self.idempotency.mark_processed(event_id)
                    channel.basic_ack(delivery_tag=method.delivery_tag)
                    log.info("Email delivered for order #%s (event=%s) -> ACK", order_id, event_id)
                except Exception as exc:
                    err = str(exc)[:500]
                    if retry_count < self.cfg.max_retries:
                        outcome = "retry"
                        next_retry = retry_count + 1
                        log.warning(
                            "Delivery failed for order #%s (%s) -> scheduling retry %d/%d in %dms",
                            order_id, err, next_retry, self.cfg.max_retries, self.cfg.retry_delay_ms,
                        )
                        self._send_to_retry(channel, body, headers, next_retry, err, correlation_id)
                    else:
                        outcome = "dlq"
                        log.error(
                            "Delivery permanently failed for order #%s after %d retries (%s) -> moving to DLQ (%s)",
                            order_id, retry_count, err, self.cfg.dlq_queue,
                        )
                        self._send_to_dlq(channel, body, headers, retry_count, err, correlation_id)
                    channel.basic_ack(delivery_tag=method.delivery_tag)
            finally:
                WORKER_MESSAGES.labels(worker_id=WORKER_ID, outcome=outcome).inc()
                WORKER_DURATION.labels(worker_id=WORKER_ID).observe(max(0.0, time.perf_counter() - started))

    def _send_to_retry(
        self,
        channel: Any,
        body: bytes,
        headers: dict[str, Any],
        next_retry: int,
        error: str,
        correlation_id: str | None = None,
    ) -> None:
        now_iso = datetime.now(timezone.utc).isoformat()
        new_headers = {
            **headers,
            "x-retry-count": next_retry,
            "x-last-error": error,
            "x-first-failed-at": headers.get("x-first-failed-at", now_iso),
            "x-retried-at": now_iso,
        }
        if correlation_id:
            new_headers["x-correlation-id"] = correlation_id
        channel.basic_publish(
            exchange=self.cfg.retry_exchange,
            routing_key=self.cfg.retry_routing_key,
            body=body,
            properties=pika.BasicProperties(
                content_type="application/json",
                delivery_mode=2,
                correlation_id=correlation_id,
                headers=new_headers,
            ),
        )

    def _send_to_dlq(
        self,
        channel: Any,
        body: bytes,
        headers: dict[str, Any],
        retry_count: int,
        error: str,
        correlation_id: str | None = None,
    ) -> None:
        now_iso = datetime.now(timezone.utc).isoformat()
        new_headers = {
            **headers,
            "x-retry-count": retry_count,
            "x-last-error": error,
            "x-failed-at": now_iso,
            "x-original-queue": self.cfg.email_queue,
            "x-original-routing-key": self.cfg.email_routing_key,
        }
        if correlation_id:
            new_headers["x-correlation-id"] = correlation_id
        channel.basic_publish(
            exchange=self.cfg.dlx_exchange,
            routing_key=self.cfg.dlq_routing_key,
            body=body,
            properties=pika.BasicProperties(
                content_type="application/json",
                delivery_mode=2,
                correlation_id=correlation_id,
                headers=new_headers,
            ),
        )


def run_worker() -> None:
    cfg = Config.from_env()
    start_http_server(METRICS_PORT)
    log.info("Metrics endpoint listening on :%d (worker_id=%s)", METRICS_PORT, WORKER_ID)
    processor = MessageProcessor(cfg, SmtpEmailSender(cfg), RedisIdempotencyStore(cfg))
    stopping = False
    connection: pika.BlockingConnection | None = None

    def handle_signal(signum: int, _frame: Any) -> None:
        nonlocal stopping
        log.info("Received signal %s -> shutting down gracefully...", signum)
        stopping = True
        if connection and connection.is_open:
            try:
                connection.add_callback_threadsafe(connection.close)
            except Exception:
                pass

    signal.signal(signal.SIGTERM, handle_signal)
    signal.signal(signal.SIGINT, handle_signal)

    credentials = pika.PlainCredentials(cfg.rmq_user, cfg.rmq_password)
    params = pika.ConnectionParameters(
        host=cfg.rmq_host,
        port=cfg.rmq_port,
        virtual_host=cfg.rmq_vhost,
        credentials=credentials,
        heartbeat=30,
        blocked_connection_timeout=30,
    )

    while not stopping:
        try:
            log.info("Connecting to RabbitMQ at %s:%d (mail=%s:%d)...",
                     cfg.rmq_host, cfg.rmq_port, cfg.mail_host, cfg.mail_port)
            connection = pika.BlockingConnection(params)
            channel = connection.channel()
            declare_topology(channel, cfg)
            channel.basic_qos(prefetch_count=1)
            channel.basic_consume(
                queue=cfg.email_queue,
                on_message_callback=processor.handle,
                auto_ack=False,
            )
            log.info("Ready! Consuming '%s' (max_retries=%d, retry_delay=%dms, dlq='%s')",
                     cfg.email_queue, cfg.max_retries, cfg.retry_delay_ms, cfg.dlq_queue)
            channel.start_consuming()
        except pika.exceptions.AMQPConnectionError as exc:
            if not stopping:
                log.warning("RabbitMQ unavailable (%s); retrying in 3s...", exc)
                time.sleep(3)
        except Exception as exc:
            if not stopping:
                log.exception("Worker error (%s); reconnecting in 3s...", exc)
                time.sleep(3)
        finally:
            if connection and connection.is_open:
                try:
                    connection.close()
                except Exception:
                    pass
            connection = None

    log.info("Email worker stopped cleanly.")


if __name__ == "__main__":
    run_worker()
