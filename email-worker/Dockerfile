FROM python:3.12-slim
WORKDIR /app
COPY email-worker/requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY observability_py/observability.py .
COPY email-worker/ .
EXPOSE 9103
CMD ["python", "-u", "worker.py"]
