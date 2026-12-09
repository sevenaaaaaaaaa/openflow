# Contributing to OpenFlow

欢迎参与 OpenFlow（开务）核心代码与 Platform v3 插件生态建设！本文档说明本地环境、编码纪律、测试门禁与提交规范。

---

## 1. 本地开发环境

### 环境要求
- **PHP 8.1+**（生产为 PHP 8.3，含 `pdo_sqlite` / `curl` / `zip` / `mbstring`）
- **Node.js ≥ 22**（用于前端 TypeScript 构建与 Platform v3 TS SDK 测试）
- **Python 3.9+**（用于运维脚本与 Platform v3 Python SDK 测试）
- 可选：`composer`（PHPStan / PHPUnit）、`docker`（Compose Profiles 联调）、`uv`（`ruff` lint）

### 安装与启动

```bash
# 安装开发依赖
composer install
npm install

# 本地运行（镜像生产 .htaccess 路由）
php -S 127.0.0.1:8080 router.php

# 或通过 Docker Compose 启动核心栈 / 完整生态栈
docker compose up -d
docker compose --profile worker --profile gateway up -d
```

---

## 2. 质量门禁（提交 PR 前必跑）

所有核心改动在提交前请运行以下命令并确保全绿：

```bash
# 1. 一键快速门禁（TS typecheck/build + Python单测 + PHPStan + ruff + strict_types棘轮 + 全部契约测试 + 故事线审计 + 设计护栏）
bash scripts/ci.sh --fast

# 2. 全量契约测试套（CI 阻断项）
php tests/contract_suite.php

# 3. PHPUnit（如已安装 composer 依赖）
composer test

# 4. 公开面防泄露守卫（严禁提交内网 IP、本机路径、Cloudflare ID、密钥）
bash scripts/check-public-surface.sh

# 5. 若增删了测试/API/插件/页面，同步文档单一真源口径数字
php scripts/metrics.php --sync
```

---

## 3. 编码与架构纪律

### PHP
- **新增文件强制 `declare(strict_types=1);`**（`scripts/ci.sh` 内置 `strict_types` 覆盖率棘轮，只许升不许降）。
- **命名空间规范**：新增核心平台类或新 `php-inproc` 插件应避免污染全局命名空间，使用 PSR-4 `App\*` 或插件专属命名空间/前缀。
- **原子 JSON 写入**：写 `data/` 下 JSON 文件请使用 `json_write()`（临时文件 + `LOCK_EX` + 原子 `rename`）；读-改-写并发路径必须使用 `json_update($path, callable)`。
- **安全基线**：
  - 所有后台 POST 写操作必须调用 `csrf_verify()`，表单必须带 `csrf_field()`；
  - 所有渲染到 HTML 的动态内容必须 `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`；
  - 新建 `api/*.php` 端点必须在 `lib/ApiPolicy.php` 登记权限档位（默认 fail-closed）；
  - 插件 `register_api_route()` 默认要求 `admin` 登录，公开端点需显式声明 `['auth' => 'none']` 并自行实现 HMAC / Bearer 鉴权。
- **PHPStan 基线棘轮**：允许修复历史告警降低 `phpstan-baseline.neon`，禁止引入新的静态分析错误。

### 前端（TypeScript / CSS）
- `src/` 改动后必须运行 `npm run build` 并提交更新后的 `assets/site-shell.js`。
- 修改 `tokens.css` / `modules.css` / `fonts.css` / `site-shell.js` / `inject.js` 必须同步 bump `includes/site-nav.php` 中的 `OF_SHELL_VER`（后台样式为 `OF_ADMIN_UI_VER`），页面禁止硬编码 `?v=`。
- 新增 HTML class 需已在公共样式表中定义，确保 `php scripts/design-guard.php --all` 通过。

### Python
- 兼容 Python 3.9+，遵循 `ruff.toml`（`uvx ruff check .` 零告警）。

### 测试隔离
- 任何新增 `tests/*_test.php` 必须通过 `putenv('OF_DATA_DIR=' . $tmp)`（以及需要时的 `OF_PLUGINS_DIR`）隔离到系统临时目录，并在退出前清理临时目录，**严禁直写或污染仓库 `data/`**。

---

## 4. 开发并贡献 Platform v3 插件

推荐第三方插件优先选择 **`service`**（容器/HTTP 进程隔离，支持 Python / TypeScript / Go / Rust）或 **`client`**（桌面/浏览器连接器）运行时：

```bash
# 用脚手架生成插件骨架
php bin/of plugin new my-plugin --runtime=service --lang=python
php bin/of plugin new my-plugin --runtime=service --lang=ts
php bin/of plugin new my-connector --runtime=client
php bin/of plugin new my-module --runtime=php-inproc

# 校验清单与目录合规性
php bin/of plugin validate plugins/my-plugin

# 将旧版 v2 plugin.json 平滑迁移为 v3 openflow-plugin.json
php bin/of plugin migrate plugins/legacy-plugin --dry-run
php bin/of plugin migrate plugins/legacy-plugin

# 校验 Platform v3 全仓契约门禁（插件清单 + ApiPolicy 登记 + 路由不变量 + 跨语言双活验签）
php scripts/check-platform-contracts.php
```

详细协议、治理规范与多语言 SDK 参考：
- 平台长期演进与 L0/L1/L2 治理规范：[docs/PLATFORM-EVOLUTION-GOVERNANCE.md](docs/PLATFORM-EVOLUTION-GOVERNANCE.md)
- 平台协议规范：[docs/PLUGIN-PLATFORM-RFC.md](docs/PLUGIN-PLATFORM-RFC.md)
- 插件开发入门：[docs/PLUGIN-DEV.md](docs/PLUGIN-DEV.md)
- 多语言 SDK 与模板：[sdk/README.md](sdk/README.md)

---

## 5. Commit 与 PR 规范

- **Conventional Commits**：
  - `feat(platform): ...` / `feat(plugins): ...`
  - `fix(api): ...`
  - `docs(sdk): ...`
  - `test(sdk): ...`
  - `refactor(...): ...`
- **绝不提交敏感与运行时文件**：`.env`、`data/`、`uploads/`、`ops/`、`vendor/`、`node_modules/`、`data/cloudflare.json` 等。
- 本地并行开发不同特性请使用 `git worktree`，不要在同一工作目录反复切换分支。
