/**
 * @openflow/sdk — OpenFlow Headless CMS Delivery API v1 & Ecosystem SDK (Zero Dependencies)
 *
 * Keeps external frontends (Astro / Next.js / Nuxt / React / Vue) in strict lockstep
 * with the OpenFlow backend via:
 *   - Unified ApiEnvelope<T> typing
 *   - WebsFlow 44-Block AST JSON & ThemeSystem oklch Design Tokens
 *   - Automatic schema_version / frontend_compat version-lock checks
 *   - Signed HMAC draft preview & PayFlow embedded checkout bindings
 */

export const SUPPORTED_HEADLESS_SCHEMA = '1.0';

export interface ApiEnvelopeMeta {
  api_version: string;
  request_id: string;
  timestamp: string;
  schema_version?: string;
  frontend_compat?: string;
  etag?: string;
}

export interface ApiEnvelope<T> {
  ok: boolean;
  data: T | null;
  error: { code: string; message: string; details?: unknown } | null;
  meta: ApiEnvelopeMeta;
}

export interface OpenFlowSitePayload {
  schema_version: string;
  frontend_compat: string;
  site: { name: string; url: string; tagline: string; locale: string };
  navigation: Array<{ label: string; href: string }>;
  theme: {
    active_id: string;
    name: string;
    tokens: {
      light: Record<string, string>;
      dark: Record<string, string>;
      layout: Record<string, string>;
    };
    css_vars: string;
  };
  block_schema: { version: string; total_blocks: number; types: string[] };
  sync: {
    webhook_events: string[];
    sdk_package: string;
    starter_kit: string;
    endpoints: Record<string, string>;
  };
}

export interface OpenFlowArticle {
  slug: string;
  title: string;
  summary: string;
  category: string;
  tags: string[];
  author: string;
  cover: string;
  status: string;
  published_at: string;
  updated_at: string;
  url: string;
  seo: { title: string; description: string };
  body_markdown?: string;
  body_html?: string;
}

export interface WebsFlowBlockNode {
  id: string;
  type: string;
  label?: string;
  props: Record<string, unknown>;
  audience?: Record<string, unknown>;
}

export interface WebsFlowPagePayload {
  id: string;
  slug: string;
  title: string;
  template_id: string;
  status: string;
  version: number;
  seo: Record<string, string>;
  blocks_count: number;
  blocks?: WebsFlowBlockNode[];
  updated_at: string;
  embed_js: string;
}

export interface OpenFlowOffer {
  id: string;
  slug: string;
  title: string;
  subtitle: string;
  category: string;
  price: number;
  currency: string;
  billing_mode: 'one_time' | 'subscription';
  billing_days: number;
  entitlements: Array<{ type: string; target: string; label?: string }>;
  embed_html: string;
}

export interface OpenFlowCommercePayload {
  schema_version: string;
  offers: OpenFlowOffer[];
  courses: Array<{ slug: string; title: string; price: number; cover: string }>;
  payflow_embed_js: string;
  checkout_api: string;
}

export interface OpenFlowClientOptions {
  baseUrl: string;
  apiKey?: string;
  fetchImpl?: typeof fetch;
}

export class OpenFlowHeadlessClient {
  private readonly baseUrl: string;
  private readonly apiKey?: string;
  private readonly fetcher: typeof fetch;

  constructor(opts: OpenFlowClientOptions) {
    this.baseUrl = opts.baseUrl.replace(/\/+$/, '');
    this.apiKey = opts.apiKey;
    this.fetcher = opts.fetchImpl ?? globalThis.fetch.bind(globalThis);
  }

  private async request<T>(path: string, init: RequestInit = {}): Promise<ApiEnvelope<T>> {
    const headers: Record<string, string> = {
      Accept: 'application/json',
      ...(init.headers as Record<string, string> | undefined),
    };
    if (this.apiKey) {
      headers.Authorization = `Bearer ${this.apiKey}`;
    }
    const res = await this.fetcher(`${this.baseUrl}${path}`, { ...init, headers });
    const json = (await res.json()) as ApiEnvelope<T>;
    if (!res.ok || !json.ok) {
      const msg = json?.error?.message || `OpenFlow API error (${res.status})`;
      throw new Error(msg);
    }
    return json;
  }

  async getSite(): Promise<OpenFlowSitePayload> {
    const env = await this.request<OpenFlowSitePayload>('/api/v1/headless/site');
    return env.data!;
  }

  async getArticles(params: { category?: string; tag?: string; q?: string; limit?: number; offset?: number } = {}): Promise<{ total: number; items: OpenFlowArticle[] }> {
    const qs = new URLSearchParams();
    if (params.category) qs.set('category', params.category);
    if (params.tag) qs.set('tag', params.tag);
    if (params.q) qs.set('q', params.q);
    if (params.limit) qs.set('limit', String(params.limit));
    if (params.offset) qs.set('offset', String(params.offset));
    const q = qs.toString();
    const env = await this.request<{ total: number; items: OpenFlowArticle[] }>(`/api/v1/headless/content${q ? `?${q}` : ''}`);
    return env.data!;
  }

  async getArticle(slug: string): Promise<OpenFlowArticle> {
    const env = await this.request<{ article: OpenFlowArticle }>(`/api/v1/headless/content?slug=${encodeURIComponent(slug)}`);
    return env.data!.article;
  }

  async getLandingPages(limit = 50): Promise<{ total: number; items: WebsFlowPagePayload[] }> {
    const env = await this.request<{ total: number; items: WebsFlowPagePayload[] }>(`/api/v1/headless/pages?limit=${limit}`);
    return env.data!;
  }

  async getLandingPage(slug: string): Promise<WebsFlowPagePayload> {
    const env = await this.request<{ page: WebsFlowPagePayload }>(`/api/v1/headless/pages?slug=${encodeURIComponent(slug)}`);
    return env.data!.page;
  }

  async getCommerce(): Promise<OpenFlowCommercePayload> {
    const env = await this.request<OpenFlowCommercePayload>('/api/v1/headless/commerce');
    return env.data!;
  }

  async getPreview(token: string): Promise<{ preview: true; kind: 'article' | 'page'; article?: OpenFlowArticle; page?: WebsFlowPagePayload }> {
    const env = await this.request<{ preview: true; kind: 'article' | 'page'; article?: OpenFlowArticle; page?: WebsFlowPagePayload }>(
      `/api/v1/headless/preview?token=${encodeURIComponent(token)}`
    );
    return env.data!;
  }

  /**
   * Verify backend Headless Schema version matches this frontend build.
   * Call during CI/CD or Astro/Next.js build to eliminate silent frontend/backend drift.
   */
  async checkFrontendSync(expectedMajor = '1'): Promise<{ compatible: boolean; backendSchema: string; compatRange: string; activeTheme: string }> {
    const site = await this.getSite();
    const backendMajor = String(site.schema_version || '').split('.')[0];
    return {
      compatible: backendMajor === expectedMajor,
      backendSchema: site.schema_version,
      compatRange: site.frontend_compat,
      activeTheme: site.theme.active_id,
    };
  }
}

export function createOpenFlowClient(opts: OpenFlowClientOptions): OpenFlowHeadlessClient {
  return new OpenFlowHeadlessClient(opts);
}
