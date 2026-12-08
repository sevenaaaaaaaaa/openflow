#!/usr/bin/env python3
"""OpenFlow Platform v3 Python Service Plugin Template (zero external dependencies).

Endpoints:
  GET  /api/health          Health probe for FamilyBridge::health()
  GET  /                    Embedded admin UI integrated with /assets/openflow-bridge.js
  POST /api/openflow/events CloudEvents 1.0 receiver with HMAC-SHA256 + idempotency dedup

Run locally:
  OF_GATEWAY_SECRET=dev_gw_secret OF_WEBHOOK_SECRET=dev_wh_secret python3 server.py
"""

from __future__ import annotations

import html
import json
import os
import sys
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

# Allow running directly from sdk/python/template_service/ without installing a package
sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from openflow_sdk import (  # noqa: E402
    OpenFlowActor,
    parse_cloud_event,
    verify_actor_headers,
    verify_webhook_signature,
)

PORT = int(os.environ.get("PORT", "8710"))
GATEWAY_SECRET = os.environ.get("OF_GATEWAY_SECRET", "")
WEBHOOK_SECRET = os.environ.get("OF_WEBHOOK_SECRET", "")
ALLOW_STANDALONE = os.environ.get("ALLOW_STANDALONE", "1") == "1"

# In-memory idempotency cache & recent event log (replace with SQLite/Postgres in production)
SEEN_KEYS: set[str] = set()
RECENT_EVENTS: list[dict[str, object]] = []


def render_console_html(actor: OpenFlowActor | None) -> str:
    who = f"{actor.actor_id} ({actor.role} · tenant={actor.tenant})" if actor else "Standalone Dev Mode"
    rows = "".join(
        f"<tr><td><code>{html.escape(str(ev['type']))}</code></td>"
        f"<td><code>{html.escape(str(ev['id']))}</code></td>"
        f"<td>{html.escape(str(ev['time']))}</td></tr>"
        for ev in RECENT_EVENTS[:20]
    ) or '<tr><td colspan="3" style="opacity:.6">暂无收到的 EventBus 事件</td></tr>'

    return f"""<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Hello Python Service · OpenFlow Plugin</title>
  <style>
    body{{margin:0;padding:20px;font-family:system-ui,-apple-system,sans-serif;background:var(--bg,#fff);color:var(--text,#111)}}
    .card{{background:var(--surface,#f8fafc);border:1px solid var(--border,#e5e7eb);border-radius:var(--radius,12px);padding:16px;margin-bottom:14px}}
    table{{width:100%;border-collapse:collapse;font-size:13px}}
    th,td{{padding:8px 10px;border-bottom:1px solid var(--border,#e5e7eb);text-align:left}}
    button{{padding:8px 14px;border-radius:8px;border:1px solid var(--border,#d1d5db);background:var(--accent,#111);color:#fff;cursor:pointer}}
  </style>
</head>
<body>
  <div class="card">
    <h2 style="margin:0 0 6px">Hello Python Service（Platform v3）</h2>
    <p style="margin:0;font-size:13px;color:var(--muted,#6b7280)">当前鉴权主体：<strong>{html.escape(who)}</strong></p>
    <div style="margin-top:12px">
      <button type="button" onclick="window.__ofBridge && window.__ofBridge.toast('来自 Python Service 插件的通知', 'info')">测试宿主 Toast</button>
    </div>
  </div>
  <div class="card">
    <h3 style="margin:0 0 10px;font-size:15px">最近收到的 CloudEvents（{len(RECENT_EVENTS)}）</h3>
    <table>
      <thead><tr><th>事件类型</th><th>Event ID</th><th>时间</th></tr></thead>
      <tbody>{rows}</tbody>
    </table>
  </div>
  <script src="/assets/openflow-bridge.js"></script>
  <script>
    if (window.OpenFlowBridge) {{
      window.__ofBridge = window.OpenFlowBridge.initClient({{ name: 'hello-python-service' }});
      window.__ofBridge.setHeight(Math.max(480, document.documentElement.scrollHeight + 24));
    }}
  </script>
</body>
</html>"""


class PluginHandler(BaseHTTPRequestHandler):
    def _send_json(self, status: int, body: dict[str, object]) -> None:
        raw = json.dumps(body, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self) -> None:  # noqa: N802
        path = self.path.split("?", 1)[0]
        if path == "/api/health":
            self._send_json(200, {"ok": True, "plugin": "hello-python-service", "events_received": len(RECENT_EVENTS)})
            return

        if path in ("/", "/console"):
            actor: OpenFlowActor | None = None
            if GATEWAY_SECRET:
                actor = verify_actor_headers(self.headers, GATEWAY_SECRET)
                if actor is None and not ALLOW_STANDALONE:
                    self._send_json(401, {"ok": False, "error": "Invalid ForwardAuth signature"})
                    return
            page = render_console_html(actor).encode("utf-8")
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(page)))
            self.end_headers()
            self.wfile.write(page)
            return

        self._send_json(404, {"ok": False, "error": "Not found"})

    def do_POST(self) -> None:  # noqa: N802
        path = self.path.split("?", 1)[0]
        if path != "/api/openflow/events":
            self._send_json(404, {"ok": False, "error": "Not found"})
            return

        length = int(self.headers.get("Content-Length", "0") or "0")
        raw = self.rfile.read(min(length, 1024 * 1024))

        if WEBHOOK_SECRET and not verify_webhook_signature(self.headers, raw, WEBHOOK_SECRET):
            self._send_json(401, {"ok": False, "error": "Invalid EventBus HMAC signature"})
            return

        try:
            event = parse_cloud_event(raw)
        except Exception as exc:
            self._send_json(400, {"ok": False, "error": f"Invalid CloudEvent: {exc}"})
            return

        if event.idempotency_key and event.idempotency_key in SEEN_KEYS:
            self._send_json(200, {"ok": True, "deduped": True, "id": event.id})
            return

        if event.idempotency_key:
            SEEN_KEYS.add(event.idempotency_key)
        RECENT_EVENTS.insert(0, {"id": event.id, "type": event.type, "time": event.time, "data": event.data})
        del RECENT_EVENTS[100:]
        self._send_json(200, {"ok": True, "deduped": False, "id": event.id, "type": event.type})

    def log_message(self, fmt: str, *args: object) -> None:
        sys.stderr.write(f"[hello-python-service] {fmt % args}\n")


def main() -> None:
    server = HTTPServer(("0.0.0.0", PORT), PluginHandler)
    print(f"[hello-python-service] listening on :{PORT}", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
