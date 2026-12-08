/**
 * OpenFlow Platform v3 TypeScript Service Plugin Template (Node >= 22, zero dependencies).
 *
 * Run directly with Node 22+:
 *   OF_GATEWAY_SECRET=dev_gw_secret OF_WEBHOOK_SECRET=dev_wh_secret node server.ts
 */

import { createServer, type IncomingMessage, type ServerResponse } from 'node:http';
import {
  type OpenFlowActor,
  parseCloudEvent,
  verifyActorHeaders,
  verifyWebhookSignature,
} from '../openflow-sdk.ts';

const PORT = Number.parseInt(process.env.PORT ?? '8720', 10);
const GATEWAY_SECRET = process.env.OF_GATEWAY_SECRET ?? '';
const WEBHOOK_SECRET = process.env.OF_WEBHOOK_SECRET ?? '';
const ALLOW_STANDALONE = (process.env.ALLOW_STANDALONE ?? '1') === '1';

const seenKeys = new Set<string>();
const recentEvents: Array<{ id: string; type: string; time: string }> = [];

function esc(value: string): string {
  return value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

function sendJson(res: ServerResponse, status: number, body: Record<string, unknown>): void {
  const payload = Buffer.from(JSON.stringify(body), 'utf8');
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': String(payload.length),
  });
  res.end(payload);
}

function readRawBody(req: IncomingMessage, maxBytes = 1024 * 1024): Promise<Buffer> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    let total = 0;
    req.on('data', (chunk: Buffer) => {
      total += chunk.length;
      if (total > maxBytes) {
        reject(new Error('Payload too large'));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('end', () => resolve(Buffer.concat(chunks)));
    req.on('error', reject);
  });
}

function renderConsole(actor: OpenFlowActor | null): string {
  const who = actor ? `${actor.actorId} (${actor.role} · tenant=${actor.tenant})` : 'Standalone Dev Mode';
  const rows = recentEvents.length
    ? recentEvents
        .slice(0, 20)
        .map(
          (ev) =>
            `<tr><td><code>${esc(ev.type)}</code></td><td><code>${esc(ev.id)}</code></td><td>${esc(ev.time)}</td></tr>`,
        )
        .join('')
    : '<tr><td colspan="3" style="opacity:.6">暂无收到的 EventBus 事件</td></tr>';

  return `<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Hello TypeScript Service · OpenFlow Plugin</title>
  <style>
    body{margin:0;padding:20px;font-family:system-ui,-apple-system,sans-serif;background:var(--bg,#fff);color:var(--text,#111)}
    .card{background:var(--surface,#f8fafc);border:1px solid var(--border,#e5e7eb);border-radius:var(--radius,12px);padding:16px;margin-bottom:14px}
    table{width:100%;border-collapse:collapse;font-size:13px}
    th,td{padding:8px 10px;border-bottom:1px solid var(--border,#e5e7eb);text-align:left}
    button{padding:8px 14px;border-radius:8px;border:1px solid var(--border,#d1d5db);background:var(--accent,#111);color:#fff;cursor:pointer}
  </style>
</head>
<body>
  <div class="card">
    <h2 style="margin:0 0 6px">Hello TypeScript Service（Platform v3）</h2>
    <p style="margin:0;font-size:13px;color:var(--muted,#6b7280)">当前鉴权主体：<strong>${esc(who)}</strong></p>
    <div style="margin-top:12px">
      <button type="button" onclick="window.__ofBridge && window.__ofBridge.toast('来自 TypeScript Service 插件的通知', 'info')">测试宿主 Toast</button>
    </div>
  </div>
  <div class="card">
    <h3 style="margin:0 0 10px;font-size:15px">最近收到的 CloudEvents（${recentEvents.length}）</h3>
    <table>
      <thead><tr><th>事件类型</th><th>Event ID</th><th>时间</th></tr></thead>
      <tbody>${rows}</tbody>
    </table>
  </div>
  <script src="/assets/openflow-bridge.js"></script>
  <script>
    if (window.OpenFlowBridge) {
      window.__ofBridge = window.OpenFlowBridge.initClient({ name: 'hello-ts-service' });
      window.__ofBridge.setHeight(Math.max(480, document.documentElement.scrollHeight + 24));
    }
  </script>
</body>
</html>`;
}

const server = createServer(async (req, res) => {
  const urlPath = (req.url ?? '/').split('?', 1)[0];

  if (req.method === 'GET' && urlPath === '/api/health') {
    sendJson(res, 200, { ok: true, plugin: 'hello-ts-service', events_received: recentEvents.length });
    return;
  }

  if (req.method === 'GET' && (urlPath === '/' || urlPath === '/console')) {
    let actor: OpenFlowActor | null = null;
    if (GATEWAY_SECRET) {
      actor = verifyActorHeaders(req.headers, GATEWAY_SECRET);
      if (!actor && !ALLOW_STANDALONE) {
        sendJson(res, 401, { ok: false, error: 'Invalid ForwardAuth signature' });
        return;
      }
    }
    const htmlBuf = Buffer.from(renderConsole(actor), 'utf8');
    res.writeHead(200, {
      'Content-Type': 'text/html; charset=utf-8',
      'Content-Length': String(htmlBuf.length),
    });
    res.end(htmlBuf);
    return;
  }

  if (req.method === 'POST' && urlPath === '/api/openflow/events') {
    try {
      const raw = await readRawBody(req);
      if (WEBHOOK_SECRET && !verifyWebhookSignature(req.headers, raw, WEBHOOK_SECRET)) {
        sendJson(res, 401, { ok: false, error: 'Invalid EventBus HMAC signature' });
        return;
      }
      const ev = parseCloudEvent(raw);
      if (ev.idempotency_key && seenKeys.has(ev.idempotency_key)) {
        sendJson(res, 200, { ok: true, deduped: true, id: ev.id });
        return;
      }
      if (ev.idempotency_key) seenKeys.add(ev.idempotency_key);
      recentEvents.unshift({ id: ev.id, type: ev.type, time: ev.time });
      recentEvents.length = Math.min(recentEvents.length, 100);
      sendJson(res, 200, { ok: true, deduped: false, id: ev.id, type: ev.type });
    } catch (err) {
      sendJson(res, 400, { ok: false, error: err instanceof Error ? err.message : 'Bad request' });
    }
    return;
  }

  sendJson(res, 404, { ok: false, error: 'Not found' });
});

server.listen(PORT, '0.0.0.0', () => {
  console.log(`[hello-ts-service] listening on :${PORT}`);
});
