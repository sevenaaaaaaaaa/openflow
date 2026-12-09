/**
 * OpenFlow Platform v3 TypeScript SDK (Node >= 22, zero external dependencies).
 *
 * Exact cryptographic & protocol parity with:
 *   - ForwardAuth headers (`lib/FamilyBridge.php` / `api/internal-auth.php`)
 *   - CloudEvents 1.0 EventBus webhooks (`lib/EventBus.php`)
 *   - Client pairing & PAT exchange (`FamilyBridge::redeemPairingCode`)
 *   - App Bridge v1 (`assets/openflow-bridge.js`)
 */

import { createHmac, timingSafeEqual } from 'node:crypto';

export type HeaderMap = Record<string, string | string[] | undefined>;

export interface OpenFlowActor {
  actorType: 'admin' | 'member' | string;
  actorId: string;
  email: string;
  role: string;
  tenant: string;
  permissions: string[];
  isAdmin: boolean;
}

export interface CloudEvent<T = Record<string, unknown>> {
  specversion: string;
  id: string;
  source: string;
  type: string;
  time: string;
  tenant_id: string;
  idempotency_key: string;
  data: T;
}

export interface OpenFlowBridgeClient {
  readonly isEmbedded: boolean;
  toast(message: string, kind?: 'info' | 'error'): void;
  navigate(path: string): void;
  setHeight(height: number): void;
  onTheme(cb: (payload: { theme: string; tokens: Record<string, string> }) => void): void;
}

function normalizeHeaders(headers: HeaderMap): Record<string, string> {
  const out: Record<string, string> = {};
  for (const [k, v] of Object.entries(headers)) {
    if (v === undefined) continue;
    out[k.toLowerCase()] = Array.isArray(v) ? v.join(',') : String(v);
  }
  return out;
}

function constantTimeEquals(a: string, b: string): boolean {
  const ab = Buffer.from(a, 'utf8');
  const bb = Buffer.from(b, 'utf8');
  if (ab.length !== bb.length) return false;
  return timingSafeEqual(ab, bb);
}

/**
 * Build ForwardAuth headers matching `FamilyBridge::buildActorHeaders()`.
 */
export function signActorHeaders(
  actor: {
    actorType: string;
    actorId: string;
    role: string;
    email?: string;
    tenant?: string;
    permissions?: string[];
  },
  secret: string,
  timestamp?: number,
): Record<string, string> {
  const ts = String(timestamp ?? Math.floor(Date.now() / 1000));
  const tenant = actor.tenant ?? 'default';
  const canonical = [ts, actor.actorType, actor.actorId, actor.role, tenant].join('\n');
  const sig = 'sha256=' + createHmac('sha256', secret).update(canonical, 'utf8').digest('hex');

  return {
    'X-OpenFlow-Actor-Type': actor.actorType,
    'X-OpenFlow-Actor-Id': actor.actorId,
    'X-OpenFlow-User-Email': actor.email ?? '',
    'X-OpenFlow-Role': actor.role,
    'X-OpenFlow-Tenant': tenant,
    'X-OpenFlow-Permissions': (actor.permissions ?? []).join(','),
    'X-OpenFlow-Timestamp': ts,
    'X-OpenFlow-Signature': sig,
  };
}

function normalizeSecrets(secret: string | string[], prevSecret?: string): string[] {
  const raw = Array.isArray(secret) ? secret : [secret];
  if (prevSecret) raw.push(prevSecret);
  const out: string[] = [];
  for (const item of raw) {
    const s = String(item ?? '').trim();
    if (s && !out.includes(s)) out.push(s);
  }
  return out;
}

/**
 * Verify ForwardAuth headers injected by OpenFlow Caddy/Nginx gateway (supports dual-active secret rotation).
 * Returns null if the signature is missing, tampered, or outside +/- skew seconds.
 */
export function verifyActorHeaders(
  headers: HeaderMap,
  secret: string | string[],
  opts?: { skew?: number; now?: number; prevSecret?: string },
): OpenFlowActor | null {
  const secrets = normalizeSecrets(secret, opts?.prevSecret);
  if (secrets.length === 0) return null;
  const norm = normalizeHeaders(headers);
  const tsStr = (norm['x-openflow-timestamp'] ?? '').trim();
  const sig = (norm['x-openflow-signature'] ?? '').trim();
  if (!tsStr || !sig) return null;

  const tsVal = Number.parseInt(tsStr, 10);
  if (!Number.isFinite(tsVal)) return null;

  const now = opts?.now ?? Math.floor(Date.now() / 1000);
  const skew = opts?.skew ?? 300;
  if (Math.abs(now - tsVal) > skew) return null;

  const actorType = norm['x-openflow-actor-type'] ?? '';
  const actorId = norm['x-openflow-actor-id'] ?? '';
  const role = norm['x-openflow-role'] ?? '';
  const tenant = norm['x-openflow-tenant'] ?? '';

  const canonical = [tsStr, actorType, actorId, role, tenant].join('\n');
  const matched = secrets.some((sec) => {
    const expected = 'sha256=' + createHmac('sha256', sec).update(canonical, 'utf8').digest('hex');
    return constantTimeEquals(expected, sig);
  });
  if (!matched) return null;

  const perms = (norm['x-openflow-permissions'] ?? '')
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean);

  return {
    actorType,
    actorId,
    email: norm['x-openflow-user-email'] ?? '',
    role,
    tenant: tenant || 'default',
    permissions: perms,
    isAdmin: actorType === 'admin',
  };
}

/**
 * Sign a raw request/webhook body matching `EventBus::deliverHttp()` and `FamilyBridge::request()`.
 */
export function signWebhookBody(
  rawBody: string | Buffer,
  secret: string,
  timestamp?: number,
): { timestamp: string; signature: string } {
  const ts = String(timestamp ?? Math.floor(Date.now() / 1000));
  const bodyBuf = typeof rawBody === 'string' ? Buffer.from(rawBody, 'utf8') : rawBody;
  const payload = Buffer.concat([Buffer.from(`${ts}.`, 'utf8'), bodyBuf]);
  const signature = 'sha256=' + createHmac('sha256', secret).update(payload).digest('hex');
  return { timestamp: ts, signature };
}

/**
 * Verify HMAC-SHA256 signature on incoming EventBus / FamilyBridge HTTP deliveries (supports dual-active rotation).
 */
export function verifyWebhookSignature(
  headers: HeaderMap,
  rawBody: string | Buffer,
  secret: string | string[],
  opts?: { skew?: number; now?: number; prevSecret?: string },
): boolean {
  const secrets = normalizeSecrets(secret, opts?.prevSecret);
  if (secrets.length === 0) return false;
  const norm = normalizeHeaders(headers);
  const tsStr = (norm['x-openflow-timestamp'] ?? '').trim();
  const sig = (norm['x-openflow-signature'] ?? '').trim();
  if (!tsStr || !sig) return false;

  const tsVal = Number.parseInt(tsStr, 10);
  if (!Number.isFinite(tsVal)) return false;

  const now = opts?.now ?? Math.floor(Date.now() / 1000);
  const skew = opts?.skew ?? 300;
  if (Math.abs(now - tsVal) > skew) return false;

  return secrets.some((sec) => {
    const { signature: expected } = signWebhookBody(rawBody, sec, tsVal);
    return constantTimeEquals(expected, sig);
  });
}

/**
 * Verify OpenFlow ForwardAuth headers from environment variables (`OF_GATEWAY_SECRET` / `OPENFLOW_BRIDGE_SECRET` + `*_PREV`).
 */
export function verifyForwardAuthFromEnv(
  headers: HeaderMap,
  env: Record<string, string | undefined> = process.env,
  opts?: { skew?: number; now?: number },
): OpenFlowActor | null {
  const secrets = normalizeSecrets([
    env.OF_GATEWAY_SECRET ?? '',
    env.OF_GATEWAY_SECRET_PREV ?? '',
    env.OPENFLOW_BRIDGE_SECRET ?? '',
    env.OPENFLOW_BRIDGE_SECRET_PREV ?? '',
    env.OF_BRIDGE_SECRET ?? '',
    env.OF_BRIDGE_SECRET_PREV ?? '',
  ]);
  if (secrets.length === 0) return null;
  return verifyActorHeaders(headers, secrets, opts);
}

/**
 * Parse a CloudEvents 1.0 JSON body delivered by OpenFlow EventBus.
 */
export function parseCloudEvent<T = Record<string, unknown>>(rawBody: string | Buffer): CloudEvent<T> {
  const text = typeof rawBody === 'string' ? rawBody : rawBody.toString('utf8');
  const parsed: unknown = JSON.parse(text);
  if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
    throw new Error('CloudEvent payload must be a JSON object');
  }
  const obj = parsed as Record<string, unknown>;
  return {
    specversion: String(obj.specversion ?? '1.0'),
    id: String(obj.id ?? ''),
    source: String(obj.source ?? ''),
    type: String(obj.type ?? ''),
    time: String(obj.time ?? ''),
    tenant_id: String(obj.tenant_id ?? 'default'),
    idempotency_key: String(obj.idempotency_key ?? ''),
    data: (obj.data && typeof obj.data === 'object' ? obj.data : {}) as T,
  };
}

/**
 * Zero-dependency fetch client for OpenFlow plugin/core HTTP APIs.
 */
export class OpenFlowClient {
  private readonly baseUrl: string;
  private readonly token: string;
  private readonly secret: string;
  private readonly tenant: string;

  constructor(opts: { baseUrl: string; token?: string; secret?: string; tenant?: string }) {
    this.baseUrl = opts.baseUrl.replace(/\/+$/, '');
    this.token = opts.token ?? '';
    this.secret = opts.secret ?? '';
    this.tenant = opts.tenant ?? 'default';
  }

  async request<T = unknown>(
    method: string,
    path: string,
    body?: Record<string, unknown>,
    opts?: { idempotencyKey?: string; timeoutMs?: number },
  ): Promise<{ ok: boolean; status: number; data: T | null; raw: string; error?: string }> {
    const url = `${this.baseUrl}/${path.replace(/^\/+/, '')}`;
    const rawBody = body !== undefined ? JSON.stringify(body) : '';
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'X-OpenFlow-Tenant': this.tenant,
    };
    if (body !== undefined) headers['Content-Type'] = 'application/json; charset=utf-8';
    if (this.token) headers.Authorization = `Bearer ${this.token}`;
    if (opts?.idempotencyKey) headers['X-Idempotency-Key'] = opts.idempotencyKey;
    if (this.secret) {
      const signed = signWebhookBody(rawBody, this.secret);
      headers['X-OpenFlow-Timestamp'] = signed.timestamp;
      headers['X-OpenFlow-Signature'] = signed.signature;
    }

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), opts?.timeoutMs ?? 10_000);
    try {
      const resp = await fetch(url, {
        method: method.toUpperCase(),
        headers,
        body: body !== undefined ? rawBody : undefined,
        signal: controller.signal,
      });
      const raw = await resp.text();
      let data: T | null = null;
      try {
        data = JSON.parse(raw) as T;
      } catch {
        data = null;
      }
      return {
        ok: resp.ok,
        status: resp.status,
        data,
        raw,
        error: resp.ok ? undefined : `HTTP ${resp.status}`,
      };
    } catch (err) {
      return {
        ok: false,
        status: 0,
        data: null,
        raw: '',
        error: err instanceof Error ? err.message : String(err),
      };
    } finally {
      clearTimeout(timer);
    }
  }

  /**
   * Exchange a 60-second client pairing code (`ofp_*`) for a persistent PAT (`ofc_*`).
   */
  redeemPairingCode(pluginId: string, code: string, device = 'TypeScript Client') {
    return this.request('POST', `/api/plugin/${encodeURIComponent(pluginId)}/pair/redeem`, { code, device });
  }

  /**
   * Call OpenFlow's unified OpenAI-compatible AI Gateway (`/api/ai-proxy.php`).
   */
  async aiChat(
    pluginId: string,
    messages: Array<{ role: string; content: string }>,
    opts?: { model?: string; temperature?: number; maxTokens?: number; jsonMode?: boolean; timeoutMs?: number },
  ): Promise<{ ok: boolean; status: number; data: Record<string, unknown> | null; raw: string; error?: string }> {
    const body: Record<string, unknown> = { messages };
    if (opts?.model) body.model = opts.model;
    if (opts?.temperature !== undefined) body.temperature = opts.temperature;
    if (opts?.maxTokens !== undefined) body.max_tokens = opts.maxTokens;
    if (opts?.jsonMode) body.response_format = { type: 'json_object' };
    const url = `${this.baseUrl}/api/ai-proxy.php`;
    const rawBody = JSON.stringify(body);
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'Content-Type': 'application/json; charset=utf-8',
      'X-OpenFlow-Plugin-Id': pluginId,
      'X-OpenFlow-Tenant': this.tenant,
    };
    if (this.token) headers.Authorization = `Bearer ${this.token}`;
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), opts?.timeoutMs ?? 60_000);
    try {
      const resp = await fetch(url, { method: 'POST', headers, body: rawBody, signal: controller.signal });
      const raw = await resp.text();
      let data: Record<string, unknown> | null = null;
      try { data = JSON.parse(raw) as Record<string, unknown>; } catch { data = null; }
      return { ok: resp.ok, status: resp.status, data, raw, error: resp.ok ? undefined : `HTTP ${resp.status}` };
    } catch (err) {
      return { ok: false, status: 0, data: null, raw: '', error: err instanceof Error ? err.message : String(err) };
    } finally {
      clearTimeout(timer);
    }
  }
}

/**
 * Resolve OpenFlow AI Proxy endpoint & headers from environment variables.
 * Returns null when neither OPENFLOW_AI_PROXY_URL nor OPENFLOW_BASE_URL is configured.
 */
export function resolveAiProxyConfig(
  pluginId: string,
  env: Record<string, string | undefined> = process.env,
): { url: string; token: string; tenant: string; headers: Record<string, string> } | null {
  const explicit = (env.OPENFLOW_AI_PROXY_URL ?? '').trim();
  const base = (env.OPENFLOW_BASE_URL ?? '').trim().replace(/\/+$/, '');
  const url = explicit || (base ? `${base}/api/ai-proxy.php` : '');
  const token = (env.OPENFLOW_AI_PROXY_TOKEN ?? env.OPENFLOW_BRIDGE_SECRET ?? env.OF_BRIDGE_SECRET ?? '').trim();
  if (!url || !token) return null;
  const tenant = (env.OPENFLOW_TENANT ?? 'default').trim() || 'default';
  return {
    url,
    token,
    tenant,
    headers: {
      Authorization: `Bearer ${token}`,
      'X-OpenFlow-Plugin-Id': pluginId,
      'X-OpenFlow-Tenant': tenant,
    },
  };
}
