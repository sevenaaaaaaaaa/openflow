# Hello TypeScript Service（Platform v3 官方模板）

零第三方依赖的 Node 22+ TypeScript Service 插件模板（原生运行 `.ts`，无需编译步骤；也可直接替换为 Fastify / Hono / Express 并复用 `openflow-sdk.ts`）。

## 快速启动

```bash
# 1. 启动服务
OF_GATEWAY_SECRET="your_gateway_secret" \
OF_WEBHOOK_SECRET="your_webhook_secret" \
node sdk/typescript/template-service/server.ts

# 2. 健康探测
curl -s http://127.0.0.1:8720/api/health
```

## 挂载到 OpenFlow

1. 把 `openflow-plugin.json` 复制到 `plugins/hello-ts-service/openflow-plugin.json`。
2. 在 `deploy/Caddyfile.platform` 添加 `handle_path /svc/hello-ts-service/*` 并开启 `forward_auth`。
3. 在 OpenFlow 后台「能力与生态中心」（`/manage-plugins`）开启插件。
