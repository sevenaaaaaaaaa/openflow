# Hello PHP Inproc（Platform v3 同进程模板）

演示符合 Platform v3 工程纪律的同进程 PHP 插件骨架：
- `declare(strict_types=1)` + 独立 `namespace OpenFlow\Plugins\*`
- `openflow-plugin.json` v3 清单（`enabled_by_default: false`）
- 并发安全 `json_update()` + CloudEvents `EventBus::subscribe()` / `EventBus::publish()`
- Fail-closed API 路由 + MCP 工具聚合 + 带 CSRF 防护的后台页面

## 使用方式

推荐直接用 CLI 脚手架生成带自定义 ID 的同进程插件：

```bash
php bin/of plugin new my-module --runtime=php-inproc --area=insight
php bin/of plugin validate plugins/my-module
```
