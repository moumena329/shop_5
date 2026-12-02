import logging
import os
import time
from concurrent import futures
from contextlib import contextmanager

import grpc
import psycopg2
from prometheus_client import Counter, Histogram, start_http_server
from psycopg2.pool import ThreadedConnectionPool

import warehouse_pb2 as pb
import warehouse_pb2_grpc as pb_grpc
from observability import correlation_scope, setup_json_logging

setup_json_logging(service="warehouse-service", instance=os.getenv("INSTANCE_NAME", "warehouse"))
log = logging.getLogger("warehouse")

DATABASE_URL = os.environ["DATABASE_URL"]
PORT = int(os.getenv("GRPC_PORT", "50051"))
METRICS_PORT = int(os.getenv("METRICS_PORT", "9102"))
MAX_WORKERS = int(os.getenv("GRPC_WORKERS", "16"))
ARTIFICIAL_DELAY_MS = int(os.getenv("ARTIFICIAL_DELAY_MS", "0"))

WAREHOUSE_REQUESTS = Counter(
    "warehouse_grpc_requests_total",
    "Total gRPC requests handled by warehouse-service",
    ["method", "status"],
)
WAREHOUSE_ERRORS = Counter(
    "warehouse_grpc_errors_total",
    "Total failed gRPC requests in warehouse-service",
    ["method", "grpc_code"],
)
WAREHOUSE_DURATION = Histogram(
    "warehouse_grpc_duration_seconds",
    "Warehouse gRPC call duration in seconds",
    ["method"],
)

SCHEMA = """
CREATE TABLE IF NOT EXISTS stock (
    product_id BIGINT PRIMARY KEY,
    quantity   INTEGER NOT NULL CHECK (quantity >= 0)
);
CREATE TABLE IF NOT EXISTS reservations (
    reservation_id UUID PRIMARY KEY,
    status         TEXT NOT NULL CHECK (status IN ('RESERVED', 'RELEASED')),
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS reservation_items (
    reservation_id UUID NOT NULL REFERENCES reservations(reservation_id),
    product_id     BIGINT NOT NULL,
    quantity       INTEGER NOT NULL CHECK (quantity > 0),
    PRIMARY KEY (reservation_id, product_id)
);
"""


def create_pool() -> ThreadedConnectionPool:
    for attempt in range(1, 61):
        try:
            return ThreadedConnectionPool(2, MAX_WORKERS + 4, DATABASE_URL)
        except psycopg2.OperationalError as exc:
            log.info("waiting for database (%s/60): %s", attempt, str(exc).strip())
            time.sleep(1)
    raise SystemExit("database not reachable")


pool = create_pool()


@contextmanager
def transaction():
    conn = pool.getconn()
    try:
        with conn.cursor() as cur:
            yield conn, cur
        conn.commit()
    except Exception:
        conn.rollback()
        raise
    finally:
        pool.putconn(conn)


def init_schema():
    with transaction() as (_, cur):
        cur.execute(SCHEMA)


def delay():
    if ARTIFICIAL_DELAY_MS > 0:
        time.sleep(ARTIFICIAL_DELAY_MS / 1000)


def valid_uuid(value: str) -> bool:
    import uuid
    try:
        uuid.UUID(value)
        return True
    except (ValueError, AttributeError, TypeError):
        return False


class ObservabilityInterceptor(grpc.ServerInterceptor):

    def intercept_service(self, continuation, handler_call_details):
        handler = continuation(handler_call_details)
        if handler is None or handler.unary_unary is None:
            return handler

        method_name = handler_call_details.method.rsplit("/", 1)[-1]
        meta = dict(handler_call_details.invocation_metadata or ())
        cid = meta.get("x-correlation-id")
        inner = handler.unary_unary

        def wrapped(request, context):
            started = time.perf_counter()
            status_label = "OK"
            with correlation_scope(cid, grpc_method=method_name):
                try:
                    return inner(request, context)
                except Exception as exc:
                    status_label = "ERROR"
                    aborted_code = getattr(getattr(context, "_state", None), "code", None)
                    code_name = aborted_code.name if hasattr(aborted_code, "name") else "INTERNAL"
                    WAREHOUSE_ERRORS.labels(method=method_name, grpc_code=code_name).inc()
                    if code_name == "INTERNAL":
                        log.exception("gRPC %s failed: %s", method_name, exc)
                    else:
                        log.warning("gRPC %s aborted (%s): %s", method_name, code_name, exc)
                    raise
                finally:
                    elapsed = max(0.0, time.perf_counter() - started)
                    WAREHOUSE_DURATION.labels(method=method_name).observe(elapsed)
                    WAREHOUSE_REQUESTS.labels(method=method_name, status=status_label).inc()

        return grpc.unary_unary_rpc_method_handler(
            wrapped,
            request_deserializer=handler.request_deserializer,
            response_serializer=handler.response_serializer,
        )


class WarehouseService(pb_grpc.WarehouseServicer):
    def GetStock(self, request, context):
        delay()
        with transaction() as (_, cur):
            cur.execute("SELECT quantity FROM stock WHERE product_id = %s", (request.product_id,))
            row = cur.fetchone()
        qty = row[0] if row else 0
        log.info("get_stock product_id=%s quantity=%s", request.product_id, qty)
        return pb.GetStockResponse(product_id=request.product_id, quantity=qty)

    def SetStock(self, request, context):
        delay()
        if request.quantity < 0:
            context.abort(grpc.StatusCode.INVALID_ARGUMENT, "quantity must be >= 0")
        with transaction() as (_, cur):
            cur.execute(
                """INSERT INTO stock (product_id, quantity) VALUES (%s, %s)
                   ON CONFLICT (product_id) DO UPDATE SET quantity = EXCLUDED.quantity""",
                (request.product_id, request.quantity),
            )
        log.info("set_stock product_id=%s quantity=%s", request.product_id, request.quantity)
        return pb.SetStockResponse(product_id=request.product_id, quantity=request.quantity)

    def ReserveStock(self, request, context):
        delay()
        if not valid_uuid(request.reservation_id) or not request.items:
            context.abort(grpc.StatusCode.INVALID_ARGUMENT, "reservation_id (uuid) and items are required")

        wanted: dict[int, int] = {}
        for item in request.items:
            if item.quantity <= 0:
                context.abort(grpc.StatusCode.INVALID_ARGUMENT, "quantity must be > 0")
            wanted[item.product_id] = wanted.get(item.product_id, 0) + item.quantity

        with transaction() as (conn, cur):
            cur.execute(
                """INSERT INTO reservations (reservation_id, status) VALUES (%s, 'RESERVED')
                   ON CONFLICT DO NOTHING""",
                (request.reservation_id,),
            )
            if cur.rowcount == 0:
                cur.execute("SELECT status FROM reservations WHERE reservation_id = %s", (request.reservation_id,))
                status = cur.fetchone()[0]
                return pb.ReserveStockResponse(
                    success=(status == "RESERVED"), message=f"reservation already {status}"
                )

            shortages = []
            for product_id in sorted(wanted):
                qty = wanted[product_id]
                cur.execute(
                    """UPDATE stock SET quantity = quantity - %s
                       WHERE product_id = %s AND quantity >= %s""",
                    (qty, product_id, qty),
                )
                if cur.rowcount == 0:
                    cur.execute("SELECT quantity FROM stock WHERE product_id = %s", (product_id,))
                    row = cur.fetchone()
                    shortages.append(pb.Shortage(product_id=product_id, requested=qty, available=row[0] if row else 0))
                else:
                    cur.execute(
                        "INSERT INTO reservation_items (reservation_id, product_id, quantity) VALUES (%s, %s, %s)",
                        (request.reservation_id, product_id, qty),
                    )

            if shortages:
                conn.rollback()
                log.info("reserve %s REJECTED shortages=%s", request.reservation_id, [s.product_id for s in shortages])
                return pb.ReserveStockResponse(success=False, shortages=shortages, message="insufficient stock")

        log.info("reserve %s OK items=%s", request.reservation_id, wanted)
        return pb.ReserveStockResponse(success=True, message="reserved")

    def ReleaseStock(self, request, context):
        delay()
        if not valid_uuid(request.reservation_id):
            context.abort(grpc.StatusCode.INVALID_ARGUMENT, "reservation_id (uuid) is required")

        with transaction() as (_, cur):
            cur.execute(
                "SELECT status FROM reservations WHERE reservation_id = %s FOR UPDATE",
                (request.reservation_id,),
            )
            row = cur.fetchone()
            if row is None:
                return pb.ReleaseStockResponse(success=True, message="nothing to release")
            if row[0] == "RELEASED":
                return pb.ReleaseStockResponse(success=True, message="already released")

            cur.execute(
                "SELECT product_id, quantity FROM reservation_items WHERE reservation_id = %s ORDER BY product_id",
                (request.reservation_id,),
            )
            for product_id, qty in cur.fetchall():
                cur.execute("UPDATE stock SET quantity = quantity + %s WHERE product_id = %s", (qty, product_id))
            cur.execute(
                "UPDATE reservations SET status = 'RELEASED' WHERE reservation_id = %s",
                (request.reservation_id,),
            )
        log.info("release %s OK", request.reservation_id)
        return pb.ReleaseStockResponse(success=True, message="released")


def serve():
    init_schema()
    start_http_server(METRICS_PORT)
    server = grpc.server(
        futures.ThreadPoolExecutor(max_workers=MAX_WORKERS),
        interceptors=[ObservabilityInterceptor()],
    )
    pb_grpc.add_WarehouseServicer_to_server(WarehouseService(), server)
    server.add_insecure_port(f"[::]:{PORT}")
    server.start()
    log.info("listening on :%s (metrics=:%s, delay=%sms)", PORT, METRICS_PORT, ARTIFICIAL_DELAY_MS)
    server.wait_for_termination()


if __name__ == "__main__":
    serve()
