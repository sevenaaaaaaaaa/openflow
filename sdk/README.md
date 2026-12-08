# OpenFlow Platform v3 多语言插件 SDK 与官方模板

本目录提供面向第三方与内部开发者的 **OpenFlow Platform v3** 零依赖 SDK、JSON Schema 与可运行插件模板。完整协议规范见 [docs/PLUGIN-PLATFORM-RFC.md](../docs/PLUGIN-PLATFORM-RFC.md)，上手指南见 [docs/PLUGIN-DEV.md](../docs/PLUGIN-DEV.md)。

---

## 目录一览

| 路径 | 面向语言 / 运行时 | 包含内容 |
|---|---|---|
| `sdk/schema/openflow-plugin.v3.schema.json` | 全部（JSON Schema 2020-12） | `openflow-plugin.json` v3 清单规范，支持 VS Code / Cursor 自动补全与字段校验 |
| `sdk/python/openflow_sdk.py` | **Python 3.9+**（零第三方依赖） | ForwardAuth 验签、CloudEvents 1.0 Webhook 验签、出站签名 HTTP 客户端、Client PAT 配对兑换 |
| `sdk/python/template_service/` | **Python `service`** | 完整可运行的 HTTP 微服务插件（含 `/api/health`、`openflow-bridge.js` 嵌入台、EventBus 幂等消费、Dockerfile） |
| `sdk/typescript/openflow-sdk.ts` | **TypeScript / Node ≥ 22**（零依赖） | ForwardAuth 验签、CloudEvents 1.0 验签、App Bridge 类型定义、出站 `fetch` 客户端、PAT 兑换 |
| `sdk/typescript/template-service/` | **TypeScript `service`** | Node 22 原生可运行 `.ts` 微服务插件（含 `/api/health`、`openflow-bridge.js` 嵌入台、EventBus 幂等消费、Dockerfile） |
| `sdk/php/template-inproc/` | **PHP 8.1+ `php-inproc`** | 独立命名空间 + `strict_types` + 原子 JSON 更新 + EventBus + MCP + CSRF 后台页 |
| `sdk/php/template-client/` | **PHP 8.1+ `client` 连接器** | 60 秒一次性配对码 + 深链 + PAT Token 最小 Scope 鉴权入站同步 |

---

## 一键脚手架与清单校验

无需手工复制目录，直接用内置 CLI 生成与校验：

```bash
# 生成 Python Service 插件
php bin/of plugin new my-py-plugin --runtime=service --lang=python --area=insight

# 生成 TypeScript Service 插件
php bin/of plugin new my-ts-plugin --runtime=service --lang=ts --area=touch

# 生成桌面 / 浏览器 Client 连接器
php bin/of plugin new my-connector --runtime=client --area=studio

# 生成同进程 PHP 模块（仅限审核通过的同进程插件）
php bin/of plugin new my-module --runtime=php-inproc --area=sales

# 校验清单与目录合规性
php bin/of plugin validate plugins/my-py-plugin
```

---

## 运行跨语言 SDK 单元测试

```bash
# Python SDK 单测
python3 -m unittest sdk/python/test_openflow_sdk.py

# TypeScript SDK 单测（Node >= 22）
node --test sdk/typescript/openflow-sdk.test.ts

# 全链路跨语言互通契约测试（PHP ↔ Python ↔ TypeScript 签名互验 + CLI 脚手架/校验）
php tests/milestone4_sdk_test.php
```
