# OpenFlow V4 契约层（Contract-First）

本目录是 OpenFlow Kernel 与 7 大 Flow 产品包之间的**唯一契约真源**。任何 Flow 能力（无论运行在 OpenFlow 内嵌 Lite 驱动，还是独立部署的 Pro 服务）都必须先在这里声明，Core 与外部仓库只依赖契约，不直接耦合对方内部表结构。

## 目录结构

- `compatibility.json` — Release Train 兼容矩阵：Kernel `core_api`、7 个 Flow 包版本、官方前端套件（`php-theme` / `astro-site` / `sdk-ts`）版本锁。
- `flows/<id>.json` — 7 大 Flow 标准能力接口（`mflow` / `websflow` / `inflow` / `userloop` / `payflow` / `learnflow` / `prodeck`）：
  - `capabilities`：对外声明的业务能力清单；
  - `ui`：`shell`（UI Shell 文件）+ `renderer`（渲染 / 投影函数）+ `host`（后台宿主页）；
  - `drivers.native`：Embedded Lite 原生驱动（`file` + 符号探针 `probes`）；
  - `drivers.remote`：Standalone Pro 服务驱动（`plugin_id` / `compose_profile` / `default_upstream` / `health_path` / `contract_endpoint`）；
  - `events`：发布与订阅的标准事件名（必须在 `events.json` 登记）；
  - `mcp_tools` / `permissions`：Agent 与权限边界。
- `events.json` — CloudEvents 1.0 兼容的标准事件 Schema 注册表（owner / version / required / properties）。

## 三条铁律

1. **契约先行**：先改契约与 `events.json`，再改 Driver；CI 的 `scripts/check-platform-contracts.php` 与 `scripts/check-frontend-sync.php` 会阻断缺文件、缺符号、未知事件、版本不匹配。
2. **双态同契约**：`bin/of pack install <id>` 安装的是这份契约包。默认走 `drivers.native`（零依赖，单机开箱即用）；启用对应插件并配置服务端点后，`FlowPackRuntime` 通过 `CapabilityProvider` 热切到 `drivers.remote`，远程不可用时自动降级回原生驱动。
3. **Release Train 版本锁**：`compatibility.json` 锁定每个 Flow 包与 Kernel `core_api`（当前 `>=1.0 <2.0`）。破坏性变更必须先升级 `core_api` 主版本并同步升级所有消费方，否则兼容矩阵红灯。

## 分层约定（UI Shell / Native Driver / Remote Service Driver）

| 层 | 位置 | 职责 |
| --- | --- | --- |
| UI Shell | 各 `lib/*Workspace.php`、`lib/ProDeckWorkspace.php`、后台宿主页 | 只渲染交互与工作台，不直接访问外部服务表结构 |
| Native Driver | `lib/MFlowFactory.php`、`lib/WebsFlowStudio.php`、`lib/InsightGlance.php`、`lib/UserLoopEngine.php`、`lib/PayFlowCommerce.php`、`lib/LearnFlowAcademy.php`、`lib/ProDeck.php` | 内嵌 Lite 能力，直接落地本机 SQLite / JSON |
| Remote Service Driver | `plugins/*/openflow-plugin.json` 对应的 service 服务 | 通过 Platform v3 网关、ForwardAuth 与 `/api/v1/contract/{action}` 补齐重度能力 |

## 常用命令

```bash
php bin/of pack list                 # 查看 7 大 Flow 包与驱动状态
php bin/of pack doctor --json        # 契约矩阵 / 驱动探针 / 前端同步体检
php bin/of pack install mflow        # 安装（登记）Flow 包
php bin/of pack upgrade mflow        # 跟随 Release Train 升级
php bin/of edition create acme --name="Acme 增长版"
php bin/of dev                       # 一键本地全栈（隔离沙箱 + 演示数据 + 热重载）
```

## 新增 / 变更契约

1. 新增事件先登记到 `events.json`（破坏性改负载须递增 `version`）。
2. 修改 `flows/<id>.json` 的 `version`，并同步 `compatibility.json`、`plugins/<plugin_id>/openflow-plugin.json`（版本 / provides / events）以及 `lib/*FlowWorkspace.php` 渲染入口。
3. 变更驱动探针：`probes[].file` 相对于仓库根，`symbol` 必须在该文件中定义。
4. 运行 `php scripts/check-platform-contracts.php` 与 `php scripts/check-frontend-sync.php`，0 错误方可提交。
