# 待办与执行顺序（TASKS）

> 用途：让执行者（人或 AI 会话）按队列推进。状态：`[x]` 完成 / `[~]` 进行中 / `[ ]` 待做 / `[!]` 阻塞。
> 方向性改动与后台 UI/侧栏/入口变动，开工前须报批改动清单；对外文案严格遵守 `docs/GTM.md` §2 护栏与 `docs/FACTBASE-2026-11.md` 唯一事实源。

---

## 商业化阶段（2026-11-29 起，当前主线）

**阶段转折**：从「做产品」转向「收钱」——OpenFlow 通过服务 + 托管订阅自造血，家族产品深耕各自细分市场。
**已拍板**：服务立刻卖，托管并行建；收款与订阅计费架构合并走已生产验证的 **PayFlow**（不继续维护 OpenFlow 内置半成品支付通道）。
**待拍板三项**：① 托管云部署落点 ② 最终定价数字（云托管 ¥99/¥299 草案校准；陪跑服务档定价）③ 家族优先开卖哪两件（候选 WebsFlow + LearnFlow）。

### 已核实底座（2026-12-02 只读代码核查结论）

- **支付渠道（OpenFlow 内置层不可直接用于收款）**：
  - `lib/PaymentChannel.php` 的 Stripe / 微信 / 支付宝均存在硬故障：读取顶层 `$ch[...]` 与 `admin/payment-settings.php` 写入的 `$ch['params'][...]` 错位；回调地址指向不存在的 `/api/payment-callback.php`；`api/shop.php` 仅读 `$_POST` 不兼容 JSON/XML 回调。
  - Stripe 下单 `line_items[0][unit_amount]` 嵌套层级错、仅 `mode=payment`、验签无 HMAC；微信 v2 签名串缺 `&`；支付宝请求未 `ksort` 且误排 `sign_type`、回调未校 `trade_status`。
  - 虎皮椒站内三套实现分裂；公开收款页 `pay.php` 读 `p.params`/`p.url` 与返回字段 `payload`/`pay_url` 不匹配；`shop_refund_order()` 仅本地记账，未调渠道退款 API。
  - **结论**：收款与订阅主栈统一合并到 PayFlow（生产已跑通支付宝 RSA2 / 微信 APIv3 / 人工确认 / 续费重试）。
- **订阅续费代扣（不可用，存在资损漏洞）**：
  - `lib/SubscriptionSystem.php` 无真实 off-session 代扣，且 `sub_try_renew_payment()` 拿到未支付的 `pay_url`/`qrcode` 即返回 `ok=true`，导致 `sub_attempt_renewals()` 未收款即顺延 `expires_at`；`api/cron.php` 未加载 `PaymentChannel.php`/`ShopSystem.php`；`sub_send_expiry_reminder` 等三处邮件通知函数全库零定义。
  - **结论**：不在 `SubscriptionSystem.php` 上修补伪代扣，改为 PayFlow 管账单/续费/重试 + OpenFlow 接收 Webhook 同步租户权益。
- **线索自动跟进（入库与内部催办通，自动培育有断口）**：
  - `api/form-submit.php` / `api/tob-apply.php` 入 CRM、管理员邮件通知、以及 `api/cron.php` 7 天未跟进 IM 催办已通。
  - 断口：`AutomationSystem` / `CanvasSystem` 发信仅认 Mautic/BillionMail，未回退 `MailChannel.php`（SMTP）；`delay` 节点存在穿透与重复执行（`AutomationSystem` 用 `break` 未 `return`，`CanvasSystem` 写入 `flow_id='canvas'` 导致 cron 续流失败）；SMTP 587 缺 STARTTLS 加密切换（仅 465 SSL 可用）。
- **本地业务数据**：开发环境 `data/db/openflow.db` 28 表全为 0 行，无本地订单或线索记录；真实生产订单以线上环境及 PayFlow 生产库为准。

### 轨道一 · 服务（本周开卖，已拍板）

- [!] 确定陪跑档定价（1v1 诊断 ¥199 已有；陪跑档待拍板）。
- [ ] 起草服务 offer 文案与交付物清单（每单沉淀 1 篇可核验复盘，遵循 GTM 护栏）。
- [ ] 通过 PayFlow 或后台咨询页上架服务条目，跑通首单收款与交付闭环。

### 轨道二 · 托管订阅（并行建；每段开工前报批改动清单）

- [~] **前置 · PayFlow 合并接入方案**：OpenFlow 收款/订阅统一走 PayFlow（下单/结账嵌入 + HMAC Webhook 验签回调 + 租户权益状态机），方案待审批。
- [ ] **阶段 A · 空间生命周期通用化**：基于 `lib/DemoSpace.php` 扩展试用（14 天可写）/ 托管两形态（纯接口层 lib + CLI + 测试；一并收口 G2 演示空间只读门禁、邀请页、到期回收 cron）。
- [ ] **阶段 B · 自助结账闭环**：定价页改直购入口，接通 PayFlow 支付/续费/退款/过期 Webhook → 自动开通、续期、冻结租户。
- [ ] **阶段 C · 试用首屏自动装配**：复用 `lib/Provisioner.php` 完成租户初始化。
- [ ] **阶段 D · 周报与续费提醒 + 自动化底座修复**：补通邮件提醒（SMTP 465 / 渠道层）并修复 `AutomationSystem`/`CanvasSystem` 的 `delay` 穿透与 SMTP 回退。

### 轨道三 · 家族产品与开源漏斗

- [ ] **WebsFlow**：跑通第一笔真实付费全链路（注册 → 升级 → 收款 → 权益 → 周报对账）。
- [ ] **LearnFlow**：作为第二件开卖产品推进外部讲师/训练营成交。
- [ ] **矩阵账号互通**：各家族仓库补齐 `/auth/matrix` 兑换端；签票 `level` 扩展为权益字段（家族套餐钩子）。
- [ ] **OpenFlow 开源发版**：将 Unreleased 能力收口发版（v2.6.0），清理 Draft Release。
- [ ] **合规与公开面巡检**：清理 `docs/FACTBASE-2026-11.md` 两处本机路径，使 `scripts/check-public-surface.sh` 恢复 exit=0。

---

## 阻塞（有明确触发条件，不空等）

- [!] P0 历史重写：需要 ①停部署窗口 30–60 分钟 ②另一会话把 `sitemap.php`、`lib/ArticleStats.php` 提交或停手。备份已就绪（`~/openflow-backups/pre-rewrite-20261123-0105.{git,bundle}`），触发后按八步执行。
- [!] 本机 `.env` 补齐：命令已就绪（`python3 scripts/deploy.py --init-env`），需在用户本机终端执行。
- [!] P4 回滚演练：需要一次可用部署窗口与目标机访问。
- [!] G5 外部试跑：需要 3 名真实外部用户。

---

## 已完成（历史基座建设）

- [x] P0 工作树脱敏：16 个文件占位符化；6 个脚本缺参即报错；新增 `scripts/check-public-surface.sh` 并接入 CI。
- [x] P0 配套：`--init-env` 引导、`.env.example` 补齐占位。
- [x] P1 配置真源：`docs/CONFIG-SOURCES.md`、`docs/ENV-MATRIX.md`。
- [x] P2 文档替换：AGENT-DEPLOY 重构为「现行 + 历史附录」；CONVENTIONS/INFRA/SERVICE/MCP 对齐；HANDOFF 归档。
- [x] P3 代码收敛：PHP/Python 两份 `.env` 解析对齐；属主与 `data/cloudflare.json` 回退改为显式告警。
- [x] P4 冷启动回放：`docs/VERIFY-REPLAY.md`（干净副本起站、三条探针、两条文案偏差）。
- [x] G1 第一批：`docs/guides/README.md`、`quickstart.md`、`go-live-checklist.md`；README 快速开始改指。
- [x] G1 第二批：`docs/guides/troubleshooting.md`（故障 Top10）、`docs/guides/upgrade-rollback.md`（升级与回滚）。
- [x] G2 Demo 设计：`docs/DEMO-ACCESS.md`（只读与模拟边界、90 天冻结回收、单客户一空间、管理入口 IA、配额）。
- [x] G2 表单扩展说明：字段映射写进 DEMO-ACCESS 附录（intent、demo_use、域名去重、线索打标）。
- [x] G3 平台指南：`docs/guides/nas.md`、`docs/guides/baota-1panel.md`。
- [x] G3 分发规划：`docs/DISTRIBUTION.md`（四种交付、版本标签、发布流程、校验与回滚）。
- [x] G4 新手引导文案：`docs/guides/first-run.md`（8 项体检、前三个动作、第一周）。
- [x] 已提交并推送：`71b392e`（公开面脱敏 + 配置真源 + 指南 + 看板）。
- [x] G4 命令行体检：`scripts/health-check.php`（PHP/扩展/目录/安装/HTTPS/日志/版本，退出码可判定）。
- [x] G4 网页版体检：`admin/health-check.php` + `lib/HealthCheck.php` + 后台导航入口 + `tests/health_check_test.php`（23 项通过）。
- [x] G2 核心：`lib/DemoSpace.php` + `scripts/demo-space.php` + 契约测试 12 项（开通/续期/冻结/到期/归档删除）。
- [x] 家族注册表接口层：`lib/FamilyRegistry.php`（12 件产品注册表）+ `lib/MatrixTicket.php` 播种驱动 + `tests/family_registry_test.php`（13 项通过）。

## 每项完成的验收口径

- 文档类：内容可执行（有命令/现象/判定），无内部地址与账号信息（`scripts/check-public-surface.sh` 无新增命中），指标同步后 `php scripts/metrics.php --check` 通过。
- 代码/脚本类：语法检查 + PHPStan 0 错误 + 单测通过 + 干净副本回放不回归。
