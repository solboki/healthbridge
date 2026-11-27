FROM python:3.13-slim

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY healthbridge_garmin ./healthbridge_garmin

# Unprivileged user. The gateway writes nothing: run it with --read-only.
USER 10001:10001
EXPOSE 8765
CMD ["python", "-m", "healthbridge_garmin.server"]
