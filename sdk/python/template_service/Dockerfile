FROM python:3.12-slim

WORKDIR /app
COPY openflow_sdk.py /app/openflow_sdk.py
COPY template_service/server.py /app/server.py

ENV PORT=8710
EXPOSE 8710

CMD ["python3", "/app/server.py"]
