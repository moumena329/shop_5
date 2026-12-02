FROM python:3.12-slim
WORKDIR /app
COPY warehouse-service/requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY proto/ /proto/
RUN python -m grpc_tools.protoc -I/proto --python_out=. --grpc_python_out=. /proto/warehouse.proto
COPY observability_py/observability.py .
COPY warehouse-service/server.py .
EXPOSE 50051 9102
CMD ["python", "-u", "server.py"]
