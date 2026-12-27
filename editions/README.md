# 零侵入定制版目录（editions/）

每个定制版一个子目录 `editions/<name>/`，由 `php bin/of edition create <name>` 生成，后台
「Flow 家族与定制版 → 定制版 Overlay」可激活、校验、构建。

约定：

- **绝不 fork Core 文件**：品牌配置、私有主题、私有插件、菜单裁剪、预置模板、迁移脚本全部落在
  该目录内；Core 升级后 `bin/of edition build <name>` 一键重新构建。
- 目录结构：`edition.json`、`theme/`（`theme.json` + CSS）、`plugins/<id>/openflow-plugin.json`、
  `templates/`、`migrations/`（`*.php` / `*.sql` / `*.json`）。
- 子目录默认被 `.gitignore` 排除（`editions/*/`），由客户现场或私有仓库维护；仓库只保留本说明。

详见 `contracts/README.md` 与 `docs/ROADMAP-V1-TO-V5.md` 的 V4 章节。
