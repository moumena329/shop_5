
from __future__ import annotations

import contextvars
import json
import logging
import os
import re
import socket
import sys
from contextlib import contextmanager
from datetime import datetime, timezone
from typing import Any, Iterator

correlation_id_var: contextvars.ContextVar[str | None] = contextvars.ContextVar("correlation_id", default=None)
log_context_var: contextvars.ContextVar[dict[str, Any]] = contextvars.ContextVar("log_context", default={})

REDACTED = "[REDACTED]"
REDACTED_JWT = "[REDACTED_JWT]"

_SENSITIVE_KEY_RE = re.compile(
    r"(password|passwd|pwd|secret|token|jwt|authorization|cookie|api[_-]?key|credential|private[_-]?key)",
    re.IGNORECASE,
)
_JWT_RE = re.compile(r"\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b")
_BEARER_RE = re.compile(r"\b(Bearer)\s+[A-Za-z0-9\-_.=:+/]+", re.IGNORECASE)
_BASIC_RE = re.compile(r"\b(Basic)\s+[A-Za-z0-9+/=]+", re.IGNORECASE)
_URI_CREDS_RE = re.compile(r"([a-zA-Z][a-zA-Z0-9+.-]*://[^:\s/]+):([^@\s/]+)@")
_JSON_SECRET_RE = re.compile(
    r'("?(?:password|passwd|password_confirmation|access_token|refresh_token|token|jwt|secret|mail_password|rabbitmq_password)"?\s*[:=]\s*)"[^"]*"',
    re.IGNORECASE,
)
_KV_SECRET_RE = re.compile(
    r"(\b(?:password|passwd|access_token|refresh_token|token|secret|jwt)=)([^\s&]+)",
    re.IGNORECASE,
)

_STANDARD_RECORD_ATTRS = frozenset({
    "args", "asctime", "created", "exc_info", "exc_text", "filename", "funcName",
    "levelname", "levelno", "lineno", "module", "msecs", "message", "msg", "name",
    "pathname", "process", "processName", "relativeCreated", "stack_info", "thread",
    "threadName", "taskName",
})


def redact_string(text: str) -> str:
    if not text:
        return text
    text = _JWT_RE.sub(REDACTED_JWT, text)
    text = _BEARER_RE.sub(rf"\1 {REDACTED}", text)
    text = _BASIC_RE.sub(rf"\1 {REDACTED}", text)
    text = _URI_CREDS_RE.sub(rf"\1:{REDACTED}@", text)
    text = _JSON_SECRET_RE.sub(rf'\1"{REDACTED}"', text)
    text = _KV_SECRET_RE.sub(rf"\1{REDACTED}", text)
    return text


def redact_value(value: Any, key: str | None = None) -> Any:
    if key is not None and _SENSITIVE_KEY_RE.search(key):
        return REDACTED
    if isinstance(value, dict):
        return {k: redact_value(v, k if isinstance(k, str) else None) for k, v in value.items()}
    if isinstance(value, (list, tuple)):
        return [redact_value(v) for v in value]
    if isinstance(value, str):
        return redact_string(value)
    return value


class JsonLogFormatter(logging.Formatter):
    def __init__(self, service: str, instance: str | None = None) -> None:
        super().__init__()
        self.service = service
        self.instance = instance or socket.gethostname() or service

    def format(self, record: logging.LogRecord) -> str:
        ctx = dict(log_context_var.get() or {})
        for k, v in record.__dict__.items():
            if k not in _STANDARD_RECORD_ATTRS and not k.startswith("_"):
                ctx[k] = v

        cid = ctx.pop("correlation_id", None) or correlation_id_var.get()
        redacted_ctx = redact_value(ctx)

        payload: dict[str, Any] = {
            "timestamp": datetime.fromtimestamp(record.created, tz=timezone.utc).isoformat(),
            "level": record.levelname,
            "service": self.service,
            "instance": self.instance,
            "correlation_id": cid,
            "logger": record.name,
            "message": redact_string(record.getMessage()),
        }
        if redacted_ctx:
            payload["context"] = redacted_ctx
        if record.exc_info:
            payload["exception"] = redact_string(self.formatException(record.exc_info))
        return json.dumps(payload, ensure_ascii=False, default=str)


def setup_json_logging(service: str, instance: str | None = None, level: str | None = None) -> None:
    lvl_name = (level or os.getenv("LOG_LEVEL", "INFO")).upper()
    lvl = getattr(logging, lvl_name, logging.INFO)

    handler = logging.StreamHandler(sys.stdout)
    handler.setFormatter(JsonLogFormatter(service=service, instance=instance))

    root = logging.getLogger()
    root.handlers.clear()
    root.setLevel(lvl)
    root.addHandler(handler)


@contextmanager
def correlation_scope(correlation_id: str | None, **extra: Any) -> Iterator[str | None]:
    clean_cid = correlation_id.strip() if isinstance(correlation_id, str) and correlation_id.strip() else None
    t_cid = correlation_id_var.set(clean_cid)
    merged = dict(log_context_var.get() or {})
    merged.update({k: v for k, v in extra.items() if v is not None})
    t_ctx = log_context_var.set(merged)
    try:
        yield clean_cid
    finally:
        log_context_var.reset(t_ctx)
        correlation_id_var.reset(t_cid)
