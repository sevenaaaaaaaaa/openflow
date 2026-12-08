# OpenFlow 插件开发指南（Platform v3）

> 面向第三方与内部开发者。OpenFlow Platform v3 全面支持 **Python / TypeScript / Go / Rust / PHP** 多语言扩展，提供三种运行时、统一网关 ForwardAuth 免密鉴权、CloudEvents 1.0 事件总线、微前端桥 `openflow-bridge.js`、10 大能力槽接管与 MCP Hub 工具聚合。
>
> - 完整底层协议与签名算法规范见 **[RFC-003：OpenFlow Platform v3 开放插件平台协议规范](PLUGIN-PLATFORM-RFC.md)**
> - 零依赖多语言 SDK 与官方模板见 **[sdk/README.md](../sdk/README.md)**
> - `openflow-plugin.json` JSON Schema 见 **[sdk/schema/openflow-plugin.v3.schema.json](../sdk/schema/openflow-plugin.v3.schema.json)**

---

## 1. 先选运行时（决策树）

| 运行时 (`runtime`) | 适用场景 | 语言限制 | 隔离等级 | 官方模板 |
|---|---|---|---|---|
| **`service`**（推荐首选） | AI Agent、数据服务、现代前端画布、独立微服务、第三方生态插件 | 任意语言（Python / TypeScript / Go / Rust …） | 独立进程 / 容器隔离，经 Caddy ForwardAuth 免密接入 | `sdk/python/template_service/`、`sdk/typescript/template-service/` |
| **`client`** | 桌面应用（Electron/Tauri/Swift）、浏览器扩展、CLI 同步器 | 任意客户端技术 | 60 秒一次性配对码 → 最小 Scope PAT Token (`ofc_*`) | `sdk/php/template-client/` |
| **`php-inproc`** | 轻量钩子、后台页面、前台插槽、需与核心同进程交互的审核模块 | PHP 8.1+（强制 `strict_types` + 独立命名空间） | 同进程（仅限审核/签名模块） | `sdk/php/template-inproc/` |

> 向下兼容：老版 v2 `plugin.json` + `lib/PluginSDK.php` 插件继续 100% 运行，无需强制迁移。

---

## 2. 30 秒脚手架与清单校验

使用内置 CLI 直接生成符合 RFC-003 规范的插件骨架：

```bash
# 1) 生成 Python Service 插件（推荐第三方默认路线）
php bin/of plugin new my-analyzer --runtime=service --lang=python --area=insight

# 2) 生成 TypeScript / Node 22+ Service 插件
php bin/of plugin new my-builder --runtime=service --lang=ts --area=touch

# 3) 生成桌面 / 浏览器 Client 连接器
php bin/of plugin new my-connector --runtime=client --area=studio

# 4) 生成同进程 PHP 模块
php bin/of plugin new my-module --runtime=php-inproc --area=sales

# 5) 校验清单与目录结构（CI 与上架闸门同款校验器）
php bin/of plugin validate plugins/my-analyzer
```

---

## 3. 路线 A：用 Python / TypeScript 写一个 `service` 插件

`service` 插件**无需写一行 PHP 代码**——只要在 `plugins/{id}/` 放一份 `openflow-plugin.json`，OpenFlow 的 `PluginSystem::load_plugins()` 就会自动：
1. 把插件挂进指定的 TIPS 侧栏区（`touch` / `insight` / `personalize` / `sales` / `studio`）并生成多标签页；
2. 用 `FamilyBridge::renderEmbeddedHost()` 通过 `/assets/openflow-bridge.js` 嵌入你的前端页面（自动同步明暗主题、Design Tokens、Toast 与全屏切换）；
3. 自动把 `events.subscribes` 订阅的事件接入 `EventBus` 异步 Outbox（失败按 5s → 30s → 300s 重试，超限进死信队列）。

### 3.1 清单 `openflow-plugin.json`

```json
{
  "$schema": "../../sdk/schema/openflow-plugin.v3.schema.json",
  "schema_version": 3,
  "id": "my-analyzer",
  "name": "我的数据分析插件",
  "version": "1.0.0",
  "license": "MIT",
  "category": "community",
  "runtime": "service",
  "enabled_by_default": false,
  "mount": {
    "area": "insight",
    "group": "生态扩展",
    "label": "数据分析插件",
    "subs": [
      { "id": "console", "label": "控制台", "ui": "embedded", "path": "/p/my-analyzer/" }
    ]
  },
  "service": {
    "health": "/api/health",
    "default_upstream": "http://127.0.0.1:8710",
    "compose_profile": "my-analyzer",
    "auth_mode": "forward_auth"
  },
  "events": {
    "subscribes": ["commerce.order.paid", "clip.captured"],
    "webhook_path": "/api/openflow/events"
  },
  "permissions": ["menu", "page", "events.sub", "api"]
}
```

### 3.2 下游验签（零手写加密，直接用 SDK）

- **Python（`sdk/python/openflow_sdk.py`）**：
  ```python
  from openflow_sdk import verify_actor_headers, verify_webhook_signature, parse_cloud_event

  actor = verify_actor_headers(request.headers, os.environ["OF_GATEWAY_SECRET"])
  if actor is None:
      return 401

  if not verify_webhook_signature(request.headers, raw_body, os.environ["OF_WEBHOOK_SECRET"]):
      return 401
  event = parse_cloud_event(raw_body)
  ```

- **TypeScript / Node 22+（`sdk/typescript/openflow-sdk.ts`）**：
  ```ts
  import { verifyActorHeaders, verifyWebhookSignature, parseCloudEvent } from './openflow-sdk.ts';

  const actor = verifyActorHeaders(req.headers, process.env.OF_GATEWAY_SECRET ?? '');
  if (!actor) return sendJson(res, 401, { ok: false });

  if (!verifyWebhookSignature(req.headers, rawBody, process.env.OF_WEBHOOK_SECRET ?? '')) {
    return sendJson(res, 401, { ok: false });
  }
  const event = parseCloudEvent(rawBody);
  ```

### 3.3 网关路由挂载（`deploy/Caddyfile.platform`）

```caddyfile
handle_path /p/my-analyzer/* {
    forward_auth {$OPENFLOW_CORE_UPSTREAM:openflow:80} {
        uri /api/internal-auth.php?require=admin&plugin=my-analyzer
        copy_headers X-OpenFlow-Actor-Type X-OpenFlow-Actor-Id X-OpenFlow-User-Email X-OpenFlow-Role X-OpenFlow-Tenant X-OpenFlow-Permissions X-OpenFlow-Timestamp X-OpenFlow-Signature
    }
    reverse_proxy 127.0.0.1:8710
}
```

---

## 4. 路线 B：写一个桌面 / 浏览器 `client` 连接器

适用于类似 Litmus / LinkTo / Liana / ZeroZen 的本地软件或扩展：
1. 后台通过 `FamilyBridge::issuePairingCode($pid, $actor, ['clip.write'], 60, 'myclient')` 生成 60 秒配对码与深链；
2. 客户端调用 `POST /api/plugin/{id}/pair/redeem` 兑换持久 PAT（`ofc_*`）；
3. 后续请求带 `Authorization: Bearer ofc_*`，服务端用 `FamilyBridge::verifyClientToken($pid, $pat, 'clip.write')` 校验。

完整参考：`sdk/php/template-client/`、以及仓内实战实现 `plugins/connector-litmus/`、`plugins/connector-zerozen/`。

---

## 5. 路线 C：写一个同进程 `php-inproc` 插件

必须遵守 Platform v3 四条硬规则：
1. 文件顶部声明 `declare(strict_types=1);` 与独立 `namespace OpenFlow\Plugins\{StudlyId};`；
2. 写盘使用 `json_write()` / `json_update()`，禁止裸 `file_put_contents` 写共享业务 JSON；
3. 后台写操作必须 `csrf_verify()`，HTML 输出必须 `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`；
4. `enabled_by_default` 设为 `false`，禁用后菜单、API、能力槽、MCP 必须全部失效。

### 核心平台 API 速查

| 能力 | Platform v3 API | 说明 |
|---|---|---|
| 后台菜单（支持 TIPS 分区） | `PluginSystem::register_admin_menu(['id'=>..., 'label'=>..., 'area'=>'touch\|insight\|personalize\|sales\|studio', 'sort'=>50])` | 禁用即自动卸载 |
| 后台设置页 | `PluginSystem::register_admin_page($id, callable)` | 访问 `/plugin/{id}`，自带后台外壳与登录保护 |
| API 路由 | `PluginSystem::register_api_route($id, 'GET\|POST', 'path', $cb, ['auth'=>'admin\|member\|none'])` | 端点 `/api/plugin/{id}/path`，未写 `auth` 默认 `admin` |
| EventBus 异步总线 | `EventBus::publish($type, $data, $source, $idemKey)` / `EventBus::subscribe($pattern, $cb, $pid)` | CloudEvents 1.0 + 幂等去重 + 异步 Outbox |
| 业务能力槽接管 | `CapabilityProvider::register($slot, $pid, $handler, 50)` | 返回 `['fallback'=>true]` 自动降级到原生实现 |
| MCP 工具聚合 | `PluginSystem::register_mcp_tool($pid, $name, $desc, $schema, $cb)` | 需权限 `mcp`，自动聚合进 `mcp-server.php` |
| 前台插槽与资产 | `PluginSystem::register_front_slot('head\|body_end\|footer_before\|article_after', $cb)` / `register_front_asset('css\|js', $url)` | 全站自动注入 |
| 定时任务 | `PluginSystem::register_schedule($name, '5min\|hourly\|daily', $cb)` | 由 `bin/of-worker.php` 或 `/api/cron.php` 驱动 |
| 区块 / CLI 扩展 | `PluginSystem::register_block(...)` / `PluginSystem::register_cli(...)` | 分别需权限 `block` / `cli` |

---

## 6. 仓内旗舰插件实战参考

| 插件目录 | 运行时 | 适合学习的范例 |
|---|---|---|
| `plugins/payflow-commerce/` | `php-inproc` | HMAC Webhook、幂等权益升级/撤权、接管 `billing` 能力槽、注册 MCP |
| `plugins/websflow-builder/` | `service` | Caddy ForwardAuth + `openflow-bridge.js` 微前端画布嵌入、接管 `landing` 槽 |
| `plugins/userloop-engine/` | `service` | 消费跨插件 EventBus 实名归并、接管 `ma_cdp` 槽 |
| `plugins/mflow-geo/` | `service` | 订阅 `insight.high_priority` 与 `clip.captured`、草稿强锁 `draft` 交给人工审批 |
| `plugins/connector-litmus/` | `client` | 60 秒一次性配对码 + `litmus://` 深链 + 设备授权撤销 |
| `plugins/connector-linkto/` | `client` | EventBus 驱动待审通知队列 + 带签名预览 + 一键批准发布 |
| `plugins/connector-zerozen/` | `client` | 仅写 Token (`clip.write`) 入库知识库并广播 `clip.captured` |

---

## 7. 本地联调与测试隔离

```bash
# 校验你的插件清单
php bin/of plugin validate plugins/my-plugin

# 跑单轮异步事件 Worker（消化 EventBus Outbox 与插件定时任务）
php bin/of-worker.php --once

# 跑 Platform v3 全套契约测试（使用临时 OF_DATA_DIR，零污染仓库）
php tests/platform_v3_test.php
php tests/milestone2_plugins_test.php
php tests/milestone3_plugins_test.php
php tests/milestone4_sdk_test.php
```
