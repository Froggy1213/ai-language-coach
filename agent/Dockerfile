# Pin to a specific Python 3.11 patch release and Debian suite for reproducible builds (M10).
# For strict supply-chain pinning, append the registry manifest digest (@sha256:...)
# resolved via `docker buildx imagetools inspect python:3.11.11-slim-bookworm`.
FROM python:3.11.11-slim-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    curl \
    libffi-dev \
    libssl-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt \
    && apt-get purge -y --auto-remove build-essential \
    && rm -rf /var/lib/apt/lists/*

# Run container as non-root user with writable home directory for caches (MED-07)
RUN useradd -m -u 1000 -s /bin/bash appuser \
    && mkdir -p /home/appuser/.cache \
    && chown -R appuser:appuser /home/appuser /app

COPY --chown=appuser:appuser . .

USER appuser
ENV HOME=/home/appuser
ENV PYTHONUNBUFFERED=1

EXPOSE 8081

HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=5 \
    CMD curl -fsS http://127.0.0.1:8081/ || exit 1

CMD ["python", "agent.py", "start"]
