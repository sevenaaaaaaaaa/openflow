# OpenFlow Official Headless Astro Starter

官方无头前端样板（双模同步架构）：与 OpenFlow 内置 PHP 主题共享同一套 **Headless API v1**、**ThemeSystem oklch Design Tokens**、**WebsFlow 44 区块 AST JSON** 与 **PayFlow 嵌入式收银**。

## 快速开始

```bash
export OPENFLOW_SITE_URL="https://nownexts.com"
npm install
npm run dev
```

## 前后端同步机制
1. **视觉同源**：启动/构建时读取 `GET /api/v1/headless/site` 自动注入后台当前激活的 `ThemeSystem::cssFor()` oklch 变量；
2. **契约版本锁**：在 CI 中调用 `openflow.checkFrontendSync('1')`，若后端升级破坏性 Schema 立即阻断发版；
3. **草稿安全预览**：访问 `/lp/<slug>?preview=<hmac_token>` 直接通过 `/api/v1/headless/preview` 预览未发布落地页；
4. **自动更新**：在 OpenFlow 后台 Webhook 订阅 `article.published` / `page.published` / `offer.updated` / `theme.changed` 触发 Cloudflare Pages / Vercel 重新构建或按需 Revalidate。
