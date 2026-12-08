# RFC-003：OpenFlow Platform v3 开放插件平台协议规范

- **状态**：已落地（M1 底座 + M2 旗舰插件 + M3 全家桶引擎 + M4 多语言 SDK 已全部在主仓实现并通过契约测试）
- **版本**：`v3.0`（2026-12-08）
- **适用对象**：为 OpenFlow 开发插件、微服务 Sidecar、桌面/浏览器连接器或 MCP 扩展的第三方与内部开发者
- **同源实现文件**：
  - 插件引擎：`lib/PluginSystem.php`
  - 事件总线：`lib/EventBus.php`
  - 统一通信/配对/嵌入桥：`lib/FamilyBridge.php`
  - 能力槽与降级：`lib/CapabilityProvider.php`
  - 统一主体与 ForwardAuth：`lib/MatrixTicket.php`、`api/internal-auth.php`
  - 微前端桥：`assets/openflow-bridge.js`
  - 异步事件 Worker：`bin/of-worker.php`
  - 网关参考配置：`deploy/Caddyfile.platform`
  - 清单 JSON Schema：`sdk/schema/openflow-plugin.v3.schema.json`

---

## 1. 设计目标与安全铁律

OpenFlow Platform v3 把「PHP 单体插件」升级为**语言无关、进程可隔离、默认 fail-closed** 的开放插件平台：

1. **三种运行时按隔离等级分层**：
   - **`service`（第三方插件默认首选）**：独立 HTTP/容器服务（Python / TypeScript / Go / Rust / 任意语言），通过 Caddy/Nginx 网关挂载到 `/svc/{plugin_id}/*`（与 ProDeck 项目空间 `/p/{slug}` 完全解耦），物理上接触不到 OpenFlow 宿主的 `data/`、`users.json` 或 PHP 进程内存。
   - **`client`（桌面应用 / 浏览器扩展连接器）**：通过 60 秒一次性配对码兑换带最小 `scopes` 的持久 PAT Token（`ofc_*`），严格受限于声明的 API 端点。
   - **`php-inproc`（同进程 PHP 模块）**：仅限官方或经过代码审查签名的模块，强制 `declare(strict_types=1)` 与命名空间隔离（`OpenFlow\Plugins\{StudlyId}\*`），无沙箱隔离风险对外部贡献者默认不开放直装。
2. **禁用即清零（Zero-Residue Contract）**：插件关闭后，其 TIPS 菜单、后台设置页、API 路由、前台插槽、事件订阅、能力槽接管、MCP 工具全部停止生效；已接管的能力槽自动无缝回退到 OpenFlow 原生默认实现（`priority=10`）。
3. **默认 Fail-Closed**：
   - 插件 API 路由未声明 `auth` 时默认 `admin`（必须后台登录）；
   - manifest 未声明 `permissions` 时仅授予基础只读观测集 `["hooks", "config", "log"]`；
   - 新插件 `enabled_by_default` 必须为 `false`（安装后由站点管理员手动开启）；
   - 第三方插件注册的 MCP 工具通过 HTTP SSE 调用时强制需要 `admin` 权限并写审计日志。

---

## 2. 清单协议：`openflow-plugin.json`（Schema v3）

每个插件位于 `plugins/{plugin_id}/` 目录，主清单文件为 `openflow-plugin.json`（向下兼容老版 `plugin.json`，存在 `openflow-plugin.json` 时优先读取）。

完整机器可读规范见 `sdk/schema/openflow-plugin.v3.schema.json`，可通过 CLI 校验：

```bash
php bin/of plugin validate plugins/my-plugin
```

### 2.1 核心字段定义

| 字段 | 必填 | 类型 / 枚举 | 说明 |
|---|---|---|---|
| `schema_version` | 是 | `3` | 固定整数 `3` |
| `id` | 是 | `^[a-z][a-z0-9_-]{1,62}$` | 必须与目录名完全一致 |
| `name` | 是 | `string` | 后台与生态中心展示名 |
| `version` | 是 | SemVer | 如 `1.0.0` |
| `runtime` | 是 | `service` \| `client` \| `php-inproc` | `php-inproc` 必须提供 `plugin.php`；`service` / `client` 允许零 PHP 纯声明式挂载 |
| `category` | 否 | `community` \| `flow` \| `studio` \| `core_module` | 生态中心分栏，默认 `community` |
| `enabled_by_default` | 否 | `boolean` | 第三方插件一律设为 `false` |
| `mount` | 否 | `object` | 挂载到 TIPS 导航区（`area`: `touch` / `insight` / `personalize` / `sales` / `studio` / `system` / `""`）及多标签 `subs`（`ui`: `embedded` / `native` / `schema`） |
| `service` | `service` 时必填 | `{health, default_upstream, compose_profile?, auth_mode?}` | 供健康探针、EventBus 远端投递和 Compose Profiles 使用 |
| `provides` | 否 | `string[]` | 声明接管的 `CapabilityProvider` 能力槽 ID |
| `events` | 否 | `{subscribes?, publishes?, webhook_path?}` | 声明订阅（支持精确、`prefix.*`、`*`）与发布的 CloudEvents 类型；默认投递到 `upstream + webhook_path`（默认 `/api/openflow/events`） |
| `mcp` | 否 | `{transport, endpoint}` | 声明 MCP 能力暴露方式 |
| `permissions` | 是 | `string[]` | 白名单能力授权，运行时由 `PluginSystem::plugin_can()` 强制校验 |

### 2.2 权限白名单（21 项）

`hooks` · `config` · `log` · `data.read` · `data.write` · `http` · `cdp` · `email` · `notify` · `schedule` · `api` · `menu` · `page` · `slot` · `asset` · `block` · `cli` · `mcp` · `events.pub` · `events.sub` · `ai.proxy`

---

## 3. 统一网关与 ForwardAuth 鉴权协议

对于 `runtime: "service"` 插件，Caddy（见 `deploy/Caddyfile.platform`）或 Nginx 在反代 `/svc/{plugin_id}/*` 之前，先内部请求 OpenFlow 的：

```http
GET /api/internal-auth.php?require=admin&plugin={plugin_id}
```

- `require` 可选值：`admin`（默认）、`member`、`any`。
- 若 `plugin` 对应插件在后台处于关闭状态，`/api/internal-auth.php` 直接返回 `403`。
- 鉴权通过后返回 `200` 并附带以下 8 个标准响应头，由网关 `copy_headers` 透传给下游服务：

| HTTP Header | 示例值 | 说明 |
|---|---|---|
| `X-OpenFlow-Actor-Type` | `admin` / `member` | 统一主体类型（后台管理员优先于前台会员） |
| `X-OpenFlow-Actor-Id` | `admin:seveno` / `mem_123` | 主体唯一 ID |
| `X-OpenFlow-User-Email` | `user@example.com` | 邮箱 |
| `X-OpenFlow-Role` | `admin` / `editor` / `member` | 角色 |
| `X-OpenFlow-Tenant` | `default` / `tenant_acme` | 多租户隔离标识 |
| `X-OpenFlow-Permissions` | `articles,settings,plugins` | 逗号分隔权限清单 |
| `X-OpenFlow-Timestamp` | `1765180800` | Unix 秒级时间戳 |
| `X-OpenFlow-Signature` | `sha256=<hex>` | HMAC-SHA256 防伪签名 |

### 3.1 下游服务验签算法（必做）

即使服务在内网，下游插件也**必须**校验 `X-OpenFlow-Signature`，防止内网伪造身份头：

1. 检查 `abs(now_unix_seconds - int(X-OpenFlow-Timestamp)) <= 300`（±300 秒防重放窗口）。
2. 构造规范串（严格用 `\n` 连接以下 5 个字段，顺序不可调换）：

```text
{X-OpenFlow-Timestamp}\n{X-OpenFlow-Actor-Type}\n{X-OpenFlow-Actor-Id}\n{X-OpenFlow-Role}\n{X-OpenFlow-Tenant}
```

3. 使用共享密钥（`OF_GATEWAY_SECRET` 或宿主机 `data/platform-auth.key`）计算：

```text
expected = "sha256=" + hex(HMAC_SHA256(secret, canonical))
```

4. 使用常量时间比较（Python `hmac.compare_digest` / Node `crypto.timingSafeEqual` / PHP `hash_equals`）比对 `expected` 与 `X-OpenFlow-Signature`。

> 多语言现成验签函数：`sdk/python/openflow_sdk.py`（`verify_actor_headers`）、`sdk/typescript/openflow-sdk.ts`（`verifyActorHeaders`）、`lib/FamilyBridge.php`（`FamilyBridge::verifyActorHeaders`）。

---

## 4. CloudEvents 1.0 事件总线协议（EventBus）

OpenFlow 通过 `lib/EventBus.php` 与常驻消费器 `bin/of-worker.php` 实现异步事件解耦。

### 4.1 信封结构（`Content-Type: application/cloudevents+json; charset=utf-8`）

```json
{
  "specversion": "1.0",
  "id": "evt_7a9f2d8e4b1c6a0e3f5d2b1a",
  "source": "plugin:payflow-commerce",
  "type": "commerce.order.paid",
  "time": "2026-12-08T08:00:00Z",
  "tenant_id": "default",
  "idempotency_key": "order.paid:ORD20261208:1",
  "data": {
    "order_no": "ORD20261208",
    "email": "buyer@example.com",
    "product_slug": "openflow_solo",
    "amount": 99
  }
}
```

### 4.2 Webhook 投递头与验签算法

| HTTP Header | 说明 |
|---|---|
| `X-OpenFlow-Event-Id` | 与信封 `id` 一致 |
| `X-OpenFlow-Event-Type` | 与信封 `type` 一致 |
| `X-OpenFlow-Tenant` | 租户 ID |
| `X-OpenFlow-Timestamp` | Unix 秒级时间戳 |
| `X-Idempotency-Key` | 幂等去重键（消费端应对同一键幂等） |
| `X-OpenFlow-Signature` | 配置了插件 `secret` 时附带：`sha256=` + `hex(HMAC_SHA256(secret, "{ts}.{raw_body}"))` |

**重要区别（请勿混淆）**：
- **ForwardAuth 身份头签名**的载荷是 `"{ts}\n{actor_type}\n{actor_id}\n{role}\n{tenant}"`；
- **EventBus Webhook / FamilyBridge 出站请求签名**的载荷是 `"{ts}.{raw_body}"`。

### 4.3 投递保障与重试策略

- `2xx` 响应视为投递成功；
- 非 `2xx` 或网络超时（连接 2s / 读写 5s）触发指数退避重试：**5s → 30s → 300s**（最多 3 次）；
- 连续失败 3 次转入死信队列 `data/event-bus/dead-letter.json` 供后台排障与重放。

### 4.4 标准域事件目录

| 事件类型 | 发布者 | 典型消费者与载荷摘要 |
|---|---|---|
| `commerce.order.paid` | `payflow-commerce` | 成交：`{email, order_no, product_slug, amount}` → UserLoop 实名、LearnFlow 自动开课、LinkTo 成交播报 |
| `commerce.order.refunded` | `payflow-commerce` | 退款：`{email, order_no, product_slug}` → 会员降级、LearnFlow 自动撤权 |
| `landing.page.published` | `websflow-builder` | 落地页发布：`{slug, title, hosted_url, template}` |
| `landing.form.submitted` | `websflow-builder` | 落地页留资：`{slug, email, phone, utm, fields}` → UserLoop 归并 |
| `content.draft.created` | 核心 / `mflow-geo` / `conflow-bridge` | 新草稿入库：`{article_id, title, content}` → LinkTo 人工审阅发布队列 |
| `clip.captured` | `connector-zerozen` | 网页剪藏：`{id, url, title, excerpt, tags, target}` → MFlow 选题队列 |
| `insight.high_priority` | `insight-flow` | 高优外部情报：`{action_id, insight_id, title, action}` → MFlow 选题与今日主线 |
| `course.completed` | `learnflow-academy` | 学员结业：`{email, course_slug, certificate_no}` |

---

## 5. 微前端嵌入协议：App Bridge SDK v1

当插件在 `mount.subs` 中声明 `"ui": "embedded", "path": "/p/my-plugin/"` 时，OpenFlow 宿主通过 `FamilyBridge::renderEmbeddedHost()` 渲染带全屏切换的 iframe，并加载 `/assets/openflow-bridge.js`。

子应用只需在自己的页面中引入 `/assets/openflow-bridge.js` 并调用 `OpenFlowBridge.initClient()`（独立打开时自动静默降级，零报错）：

```html
<script src="/assets/openflow-bridge.js"></script>
<script>
  const bridge = window.OpenFlowBridge.initClient({ name: 'my-plugin' });
  bridge.onTheme(({ theme, tokens }) => {
    // 宿主已自动写入 document.documentElement[data-theme] 与核心 CSS Variables
  });
  bridge.setHeight(document.documentElement.scrollHeight);
  bridge.toast('保存成功', 'info');
</script>
```

### 5.1 `postMessage` 协议表（固定命名空间 `ns: "openflow.bridge.v1"`）

| 方向 | `type` | `payload` | 说明 |
|---|---|---|---|
| 宿主 → 插件 | `host:theme` | `{ theme: "light"\|"dark", tokens: Record<string,string> }` | 页面加载与主题切换时下发 `--bg/--surface/--surface-2/--text/--muted/--border/--accent/--radius` |
| 插件 → 宿主 | `client:ready` | `{ version: "1", name: string }` | 子页就绪，请求宿主立即下发一次主题 |
| 插件 → 宿主 | `client:resize` | `{ height: number }` | 自适应高度（320–4000px，非全屏时生效） |
| 插件 → 宿主 | `client:toast` | `{ message: string, kind: "info"\|"error" }` | 唤起宿主统一 Toast 通知 |
| 插件 → 宿主 | `client:navigate` | `{ path: string }` | 站内相对路径跳转（宿主强制校验以单 `/` 开头，拦截 `//` 与 `javascript:`） |

---

## 6. Client 桌面与浏览器连接器配对协议

面向无法常驻服务端的桌面软件或浏览器扩展（`runtime: "client"`）：

1. **后台签发一次性配对码**：管理员在插件后台页点击生成，调用 `FamilyBridge::issuePairingCode($pluginId, $actor, $scopes, 60, $scheme)`，返回 `code`（`ofp_*`，60 秒有效、落盘仅存 SHA-256 哈希）与可选深链 `{scheme}://connect?site=...&code=...`。
2. **客户端兑换持久 PAT Token**：客户端请求 `POST /api/plugin/{plugin_id}/pair/redeem`，Body 为 `{"code":"ofp_...","device":"My Laptop"}`，后端调用 `FamilyBridge::redeemPairingCode()` 原子核销配对码（防重放），返回持久 Token（`ofc_*`，明文仅此一次）。
3. **业务请求带 Scope 鉴权**：客户端后续携带 `Authorization: Bearer ofc_...`，插件端点调用 `FamilyBridge::verifyClientToken($pluginId, $pat, $requiredScope)` 校验是否未撤销且具备最小权限 Scope。

---

## 7. CapabilityProvider 业务能力槽协议

OpenFlow 定义了 10 个核心业务能力槽（见 `CapabilityProvider::SLOTS`）：

`billing` · `landing` · `ma_cdp` · `intelligence` · `geo_content` · `courses` · `video_content` · `notify_approval` · `knowledge_sync` · `web_clip`

- **优先级约定**：OpenFlow 原生轻量实现注册为 `priority = 10`；扩展插件注册为 `priority = 50`（或更高）。
- **优雅降级契约**：当插件服务离线或无法处理某动作时，回调只需返回 `['fallback' => true, 'error' => '...']`（或抛出异常），`CapabilityProvider::dispatch()` 会自动降级调用下一个低优先级提供者，并在返回结果中标记 `degraded: true`。

---

## 8. MCP Hub 动态工具聚合协议

已启用插件可通过 `PluginSystem::register_mcp_tool($pluginId, $toolName, $desc, $inputSchema, $cb)` 注册工具（要求 manifest `permissions` 包含 `"mcp"`）。

- `mcp-server.php` 会自动把已启用插件的工具聚合进 `tools/list` 和 `tools/call`，并在描述前自动加 `[{plugin_id}] ` 前缀。
- **命名规范**：工具名仅允许 `[a-z0-9_]`，强烈建议以 `{plugin_short_prefix}_` 开头（如 `payflow_entitlement_check`、`websflow_list_pages`），避免与核心工具或其它插件碰撞。
- **权限门禁**：本地 `stdio` 模式与带 `admin` 权限的 HTTP API Key 可见并可调用插件 MCP 工具；只读/普通 Key 默认屏蔽（fail-closed）。

---

## 9. 工程交付与上架五道闸门

在提交第三方插件 PR 或上架生态市场前，需满足：

1. **清单合法性**：`php bin/of plugin validate <plugin_dir>` 零错误；`enabled_by_default` 为 `false`。
2. **许可证白名单**：明确 SPDX 开源协议（推荐 MIT / Apache-2.0 / BSD / ISC / MPL-2.0）。
3. **测试隔离**：契约测试必须注入临时 `OF_DATA_DIR` / `OF_PLUGINS_DIR`，零污染仓库 `data/`。
4. **安全与静态检查**：PHP 插件必须启用 `declare(strict_types=1)`、所有后台写操作必须 `csrf_verify()`、所有 HTML 输出必须 `htmlspecialchars()`；Python 插件需通过 `ruff check`；仓库扫描 `bash scripts/check-public-surface.sh` 零命中。
5. **禁用即清零复核**：验证开启前、开启后、关闭后三个状态，关闭后无残留菜单、无活跃 API、能力槽无损回退。
