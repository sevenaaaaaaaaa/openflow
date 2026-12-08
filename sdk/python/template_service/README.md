# Hello Python Service（Platform v3 官方模板）

零第三方依赖的 Python Service 插件模板（也可平滑迁移到 FastAPI / Flask，复用同一个 `openflow_sdk.py`）。

## 快速启动

```bash
# 1. 启动服务（开发模式默认允许 Standalone 访问）
OF_GATEWAY_SECRET="your_gateway_secret" \
OF_WEBHOOK_SECRET="your_webhook_secret" \
python3 sdk/python/template_service/server.py

# 2. 健康探测
curl -s http://127.0.0.1:8710/api/health
```

## 挂载到 OpenFlow

1. 把 `openflow-plugin.json` 复制到 `plugins/hello-python-service/openflow-plugin.json`（无需写 PHP 代码即可按 `mount` 自动挂载到后台侧栏）。
2. 在 `deploy/Caddyfile.platform` 添加一段 `handle_path /svc/hello-python-service/*` 指向 `127.0.0.1:8710` 并开启 `forward_auth`。
3. 在 OpenFlow 后台「能力与生态中心」（`/xmp/plugins`）启用该插件。
