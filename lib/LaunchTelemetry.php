<?php
declare(strict_types=1);
/**
 * LaunchTelemetry —— V5 公测 / 邀请激活漏斗与留存周报（Dogfooding）
 *
 * 用 OpenFlow 自己的 inFlow 事件底座追踪受邀工作空间的激活漏斗：
 *   注册激活 → 5 分钟首个产出 → 接通外部 Agent/MCP → 产生真实访客/线索
 *   → 产生首笔订单 → D7 / D30 留存
 *
 * 约定：
 * - 事件落在「主数据目录」launch/telemetry.json（不是 tenant 内部），跨工作空间汇总；
 * - 演示数据（is_demo / launch/demo.json / wfp_demo_*）绝不进入真实漏斗；
 * - 每个关键阶段同时镜像写入 inFlow 的 events 表（EventStore）；
 * - 每周报告落盘 launch/reports/weekly-YYYY-MM-DD.{json,md}，按流失环节给出下一步优化动作。
 */

require_once __DIR__ . '/WorkspaceTenancy.php';
require_once __DIR__ . '/InviteWorkspace.php';

if (!function_exists('launch_telemetry_stages')) {

    /** @return array<string,array<string,string>> 全漏斗阶段定义（含留存派生阶段） */
    function launch_telemetry_stages(): array
    {
        return [
            'activated' => [
                'label' => '注册激活',
                'short' => '激活',
                'desc'  => '受邀者打开邀请链接并在 30 秒内建好独立 workspace',
            ],
            'first_output' => [
                'label' => '5 分钟首个产出',
                'short' => '首产出',
                'desc'  => '发布首篇内容 / 首个落地页，或完成首胜引导',
            ],
            'agent_connected' => [
                'label' => '接通外部 Agent / MCP',
                'short' => '接 Agent',
                'desc'  => '签发本地 Agent 令牌并接入外部 Agent / MCP',
            ],
            'audience_or_lead' => [
                'label' => '产生真实访客 / 线索',
                'short' => '访客/线索',
                'desc'  => '非演示线索进入线索池 / CRM，或产生真实访客',
            ],
            'first_order' => [
                'label' => '产生首笔订单',
                'short' => '首单',
                'desc'  => '非演示订单支付成功，完成商业闭环',
            ],
            'retained_d7' => [
                'label' => 'D7 留存',
                'short' => 'D7',
                'desc'  => '激活满 7 天后仍有真实经营动作',
            ],
            'retained_d30' => [
                'label' => 'D30 留存',
                'short' => 'D30',
                'desc'  => '激活满 30 天后仍有真实经营动作',
            ],
        ];
    }

    /** @return list<string> 可显式上报的阶段 */
    function launch_telemetry_event_stages(): array
    {
        return ['activated', 'first_output', 'agent_connected', 'audience_or_lead', 'first_order'];
    }

    /** @return array<string,string> 每个流失环节的下一步优化动作 */
    function launch_telemetry_dropoff_actions(): array
    {
        return [
            'activated'        => '邀请链接 30 秒开通率偏低：检查邀请码是否过期 / 已用尽，简化开通表单字段并在邀请页说明「将获得什么」。',
            'first_output'     => '首产出前流失：在 onboarding 首屏预置可一键发布的模板（3 篇文章 / 1 个落地页），并在注册后 5 分钟内给出一条最省力的首胜路径。',
            'agent_connected'  => '未接通外部 Agent：在首胜完成后直接展示可复制的 MCP 配置与一条验证命令，并用真实令牌预填。',
            'audience_or_lead' => '没有真实访客/线索：先用双环境体检把 HTTPS、分享链接与落地页表单打通，引导用户分享第一个公开页面或二维码。',
            'first_order'      => '没有首笔订单：体检支付通道（国内支付宝/微信 · 出海 Stripe/PayPal/USDT），生成 1 行收银按钮或报价链接引导首单。',
            'retained_d7'      => 'D7 留存偏低：首胜后第 3 / 7 天自动回访邮件，推送本周经营复盘与下一步最值得做的 1 件事。',
            'retained_d30'     => 'D30 留存偏低：接入订阅 / 复购提醒与月度经营报告，让老客户/老学员持续产生复购或续费。',
        ];
    }

    function launch_telemetry_file(): string
    {
        return invite_launch_dir() . '/telemetry.json';
    }

    /** @return list<array<string,mixed>> */
    function launch_telemetry_events(): array
    {
        $raw = json_read(launch_telemetry_file());
        $list = $raw['events'] ?? [];
        if (!is_array($list)) return [];
        return array_values(array_filter($list, 'is_array'));
    }

    function launch_telemetry_parse_ts($v): int
    {
        if (is_int($v)) return $v;
        if (is_numeric($v)) return (int)$v;
        $s = trim((string)$v);
        if ($s === '') return 0;
        $ts = strtotime($s);
        return $ts === false ? 0 : $ts;
    }

    function launch_telemetry_iso(int $ts): string
    {
        return date('c', $ts > 0 ? $ts : time());
    }

    /**
     * 上报一个漏斗阶段（幂等：同一 workspace 同一阶段只记第一次；留存阶段由活动时间自动推导）
     *
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $opts at / allow_repeat / mirror_event_store
     * @return array<string,mixed>
     */
    function launch_telemetry_track(string $workspaceId, string $stage, array $meta = [], array $opts = []): array
    {
        $wsId = workspace_safe_id($workspaceId);
        if ($wsId === '') return ['ok' => false, 'error' => 'invalid_workspace_id'];
        if (!in_array($stage, launch_telemetry_event_stages(), true)) {
            return ['ok' => false, 'error' => 'unknown_stage'];
        }
        $ws = workspace_get($wsId);
        if ($ws === null) return ['ok' => false, 'error' => 'workspace_not_found'];
        if (($ws['status'] ?? 'active') !== 'active') return ['ok' => false, 'error' => 'workspace_inactive'];

        $atTs = isset($opts['at']) ? launch_telemetry_parse_ts($opts['at']) : time();
        if ($atTs <= 0) $atTs = time();
        $at = launch_telemetry_iso($atTs);
        $allowRepeat = !empty($opts['allow_repeat']);

        $result = ['ok' => true, 'recorded' => false, 'deduped' => false, 'event' => null, 'workspace' => $wsId, 'stage' => $stage];
        $mutation = static function (array $cur) use ($wsId, $stage, $meta, $at, $atTs, $ws, $allowRepeat, &$result): array {
            if (!isset($cur['events']) || !is_array($cur['events'])) $cur['events'] = [];
            if (!$allowRepeat) {
                foreach ($cur['events'] as $ev) {
                    if (!is_array($ev)) continue;
                    if ((string)($ev['workspace_id'] ?? '') === $wsId && (string)($ev['stage'] ?? '') === $stage) {
                        $result['deduped'] = true;
                        $result['event'] = $ev;
                        return $cur;
                    }
                }
            }
            $ev = [
                'id'            => 'evt_' . substr(hash('sha256', $wsId . '|' . $stage . '|' . $at . '|' . json_encode($meta, JSON_UNESCAPED_UNICODE)), 0, 16),
                'workspace_id'  => $wsId,
                'persona_pack'  => (string)($ws['persona_pack'] ?? ''),
                'stage'         => $stage,
                'at'            => $at,
                'ts'            => $atTs,
                'source'        => (string)($meta['source'] ?? 'explicit'),
                'meta'          => $meta,
            ];
            $cur['events'][] = $ev;
            $cur['updated_at'] = date('c');
            $result['recorded'] = true;
            $result['event'] = $ev;
            return $cur;
        };

        $file = launch_telemetry_file();
        $res = function_exists('json_update') ? json_update($file, $mutation) : ['ok' => json_write($file, $mutation(json_read($file))), 'data' => []];
        if (empty($res['ok'])) return ['ok' => false, 'error' => 'telemetry_write_failed'];
        $event = is_array($result['event'] ?? null) ? (array)$result['event'] : [];

        // 同步更新 workspace manifest（最近活动 / 首产出时间 / meta.telemetry）
        if (!empty($result['recorded'])) {
            try {
                $mf = workspace_manifest_file($wsId);
                if ($mf !== '' && is_file($mf) && function_exists('json_update')) {
                    $recordedEvent = $event;
                    json_update($mf, static function (array $cur) use ($recordedEvent, $stage, $at, $atTs): array {
                        if (!isset($cur['id'])) return $cur;
                        if (!isset($cur['meta']) || !is_array($cur['meta'])) $cur['meta'] = [];
                        if (!isset($cur['meta']['telemetry']) || !is_array($cur['meta']['telemetry'])) $cur['meta']['telemetry'] = [];
                        $cur['meta']['telemetry'][$stage] = ['at' => $at, 'ts' => $atTs, 'event_id' => (string)($recordedEvent['id'] ?? '')];
                        if ($stage === 'first_output' && empty($cur['first_output_at'])) $cur['first_output_at'] = $at;
                        if (strcmp((string)($cur['last_seen_at'] ?? ''), $at) < 0) $cur['last_seen_at'] = $at;
                        $cur['updated_at'] = date('c');
                        return $cur;
                    });
                    @chmod($mf, 0600);
                }
            } catch (\Throwable $e) {
                // 旁路失败不影响事件落盘
            }
        }

        // 镜像到 OpenFlow inFlow events 表（EventStore），让公测漏斗也出现在自家分析里
        if (!empty($result['recorded']) && ($opts['mirror_event_store'] ?? true)) {
            try {
                require_once __DIR__ . '/EventStore.php';
                if (class_exists('EventStore')) {
                    EventStore::record([
                        'event'       => 'launch_funnel',
                        'visitor_id'  => $wsId,
                        'member_id'   => $wsId,
                        'member_email'=> (string)($ws['owner_email_masked'] ?? ''),
                        'url'         => '/join.php?code=' . rawurlencode((string)($ws['invite_code'] ?? '')),
                        'timestamp'   => date('Y-m-d H:i:s', $atTs),
                        'ts'          => $atTs * 1000,
                        'message_id'  => 'launch_funnel:' . $wsId . ':' . $stage . ':' . (string)($event['id'] ?? ''),
                        'properties'  => [
                            'event_category' => 'launch',
                            'stage'          => $stage,
                            'workspace_id'   => $wsId,
                            'persona_pack'   => (string)($ws['persona_pack'] ?? ''),
                            'source'         => 'launch-telemetry',
                        ],
                    ]);
                }
            } catch (\Throwable $e) {
                // 事件镜像失败不影响主流程
            }
        }

        return $result;
    }

    /**
     * 读取工作空间 tenant 中真实（非 demo）业务的落地证据
     *
     * @param array<string,mixed> $ws
     * @return array<string,array{reached:bool,at:string,ts:int,source:string}>
     */
    function launch_telemetry_detect_tenant(string $wsId, array $ws): array
    {
        $tenant = workspace_tenant_dir($wsId);
        $demo = json_read($tenant . '/launch/demo.json');
        $demoLandingId = (string)($demo['landing_page']['page_id'] ?? 'wfp_demo_');
        $demoLandingSlug = (string)($demo['landing_page']['slug'] ?? '');
        $demoOrderNo = (string)($demo['order']['order_no'] ?? '');
        $out = [];

        $set = static function (string $stage, int $ts, string $source) use (&$out): void {
            if ($ts <= 0) return;
            $iso = launch_telemetry_iso($ts);
            if (!isset($out[$stage]) || $ts < $out[$stage]['ts']) {
                $out[$stage] = ['reached' => true, 'at' => $iso, 'ts' => $ts, 'source' => $source];
            }
        };

        // 1) first_output：非 demo 的已发布文章 / 已发布落地页 / 完成首胜引导
        $articlesRaw = json_read($tenant . '/articles/index.json');
        $articles = $articlesRaw;
        if (isset($articlesRaw['articles']) && is_array($articlesRaw['articles'])) $articles = $articlesRaw['articles'];
        foreach ($articles as $a) {
            if (!is_array($a)) continue;
            if (!empty($a['is_demo'])) continue;
            if (($a['status'] ?? '') !== 'published') continue;
            $ts = launch_telemetry_parse_ts($a['published_at'] ?? ($a['date'] ?? ($a['updated_at'] ?? ($a['created_at'] ?? ''))));
            $set('first_output', $ts, 'article');
        }
        $dbFile = $tenant . '/db/openflow.db';
        if (is_file($dbFile)) {
            try {
                $pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $hasWf = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='wf_pages'")->fetchColumn();
                if ($hasWf) {
                    foreach ($pdo->query("SELECT id, slug, status, created_at, updated_at FROM wf_pages WHERE status = 'published'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $id = (string)($row['id'] ?? '');
                        $slug = (string)($row['slug'] ?? '');
                        if ($id === '' || str_starts_with($id, 'wfp_demo_')) continue;
                        if ($demoLandingId !== '' && $id === $demoLandingId) continue;
                        if ($demoLandingSlug !== '' && $slug === $demoLandingSlug) continue;
                        $ts = launch_telemetry_parse_ts($row['updated_at'] ?: $row['created_at']);
                        $set('first_output', $ts, 'landing_page');
                    }
                }
                $hasPf = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='pf_orders'")->fetchColumn();
                if ($hasPf) {
                    foreach ($pdo->query("SELECT order_no, status, amount, currency, paid_at, created_at, email FROM pf_orders WHERE status = 'paid'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $no = (string)($row['order_no'] ?? '');
                        if ($no === '' || $no === $demoOrderNo || str_starts_with($no, 'DEMO-')) continue;
                        $ts = launch_telemetry_parse_ts($row['paid_at'] ?: $row['created_at']);
                        $set('first_order', $ts, 'payflow_order');
                    }
                }
            } catch (\Throwable $e) {
                // 忽略坏库
            }
        }
        $onb = json_read($tenant . '/onboarding.json');
        if (!empty($onb['first_win_done_at'])) {
            $set('first_output', launch_telemetry_parse_ts($onb['first_win_done_at']), 'onboarding');
        }

        // 2) agent_connected：tenant 中存在启用的 [MCP] Agent 令牌
        $keys = json_read($tenant . '/api_keys.json');
        foreach ($keys as $k) {
            if (!is_array($k)) continue;
            $name = (string)($k['name'] ?? '');
            if (!str_starts_with($name, '[MCP]')) continue;
            if (array_key_exists('enabled', $k) && empty($k['enabled'])) continue;
            $ts = launch_telemetry_parse_ts($k['created_at'] ?? '');
            $set('agent_connected', $ts > 0 ? $ts : time(), 'mcp_token');
        }

        // 3) audience_or_lead：leads.csv 非演示线索 / crm.json 非演示线索
        $csv = $tenant . '/leads.csv';
        if (is_file($csv)) {
            $fh = @fopen($csv, 'r');
            if ($fh) {
                $header = fgetcsv($fh);
                $header = is_array($header) ? array_map(static fn($h): string => strtolower(trim((string)$h)), $header) : [];
                $demoCol = array_search('is_demo', $header, true);
                $emailCol = array_search('email', $header, true);
                $createdCol = array_search('created_at', $header, true);
                while (($row = fgetcsv($fh)) !== false) {
                    if (count(array_filter($row, static fn($v) => trim((string)$v) !== '')) === 0) continue;
                    if ($demoCol !== false && in_array(strtolower(trim((string)($row[$demoCol] ?? ''))), ['1', 'true', 'yes'], true)) continue;
                    $email = $emailCol !== false ? strtolower(trim((string)($row[$emailCol] ?? ''))) : '';
                    if ($email !== '' && str_ends_with($email, '@example.test')) continue;
                    $ts = $createdCol !== false ? launch_telemetry_parse_ts($row[$createdCol] ?? '') : 0;
                    $set('audience_or_lead', $ts > 0 ? $ts : time(), 'leads_csv');
                    break;
                }
                fclose($fh);
            }
        }
        $crm = json_read($tenant . '/crm.json');
        if (is_array($crm['leads'] ?? null)) {
            foreach ($crm['leads'] as $lead) {
                if (!is_array($lead) || !empty($lead['is_demo'])) continue;
                $email = strtolower(trim((string)($lead['email'] ?? '')));
                if ($email !== '' && str_ends_with($email, '@example.test')) continue;
                $ts = launch_telemetry_parse_ts($lead['created_at'] ?? ($lead['updated_at'] ?? ''));
                $set('audience_or_lead', $ts > 0 ? $ts : time(), 'crm');
                break;
            }
        }

        // 4) first_order：shop/orders.json 非演示已支付订单
        $orders = json_read($tenant . '/shop/orders.json');
        foreach ($orders as $order) {
            if (!is_array($order) || !empty($order['is_demo'])) continue;
            $no = (string)($order['order_no'] ?? ($order['id'] ?? ''));
            if ($no === $demoOrderNo || str_starts_with($no, 'DEMO-')) continue;
            $status = strtolower(trim((string)($order['status'] ?? '')));
            if (!in_array($status, ['paid', 'completed', 'succeeded'], true)) continue;
            $ts = launch_telemetry_parse_ts($order['paid_at'] ?? ($order['created_at'] ?? ''));
            $set('first_order', $ts > 0 ? $ts : time(), 'shop_order');
        }

        return $out;
    }

    /**
     * 汇总单个工作空间各阶段到达状态
     *
     * @param array<string,mixed> $ws
     * @param list<array<string,mixed>> $events
     * @return array<string,array{reached:bool,at:string,ts:int,source:string}>
     */
    function launch_telemetry_workspace_stages(string $wsId, array $ws, array $events, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $stages = [];
        $reached = static function (array &$stages, string $stage, int $ts, string $source): void {
            if ($ts <= 0) return;
            $iso = launch_telemetry_iso($ts);
            if (!isset($stages[$stage]) || $ts < $stages[$stage]['ts']) {
                $stages[$stage] = ['reached' => true, 'at' => $iso, 'ts' => $ts, 'source' => $source];
            }
        };

        // 激活时间：manifest activated_at → created_at → activated 事件
        $activatedTs = launch_telemetry_parse_ts($ws['activated_at'] ?? '');
        if ($activatedTs <= 0) $activatedTs = launch_telemetry_parse_ts($ws['created_at'] ?? '');
        // 显式事件
        foreach ($events as $ev) {
            if ((string)($ev['workspace_id'] ?? '') !== $wsId) continue;
            $stage = (string)($ev['stage'] ?? '');
            if (!in_array($stage, launch_telemetry_event_stages(), true)) continue;
            $ts = launch_telemetry_parse_ts($ev['ts'] ?? ($ev['at'] ?? ''));
            if ($stage === 'activated' && ($activatedTs <= 0 || $ts < $activatedTs)) $activatedTs = $ts;
            $reached($stages, $stage, $ts, 'event:' . (string)($ev['source'] ?? 'explicit'));
        }
        if ($activatedTs <= 0) $activatedTs = launch_telemetry_parse_ts($ws['created_at'] ?? '');
        if ($activatedTs <= 0) $activatedTs = $now;
        $reached($stages, 'activated', $activatedTs, 'workspace');

        // manifest / 事件 meta 中已记录的首产出（如 onboarding 完成时写入）
        if (!empty($ws['first_output_at'])) {
            $reached($stages, 'first_output', launch_telemetry_parse_ts($ws['first_output_at']), 'manifest');
        }
        $metaTel = is_array($ws['meta']['telemetry'] ?? null) ? $ws['meta']['telemetry'] : [];
        foreach ($metaTel as $stage => $info) {
            if (!is_array($info)) continue;
            if (in_array((string)$stage, launch_telemetry_event_stages(), true)) {
                $reached($stages, (string)$stage, launch_telemetry_parse_ts($info['ts'] ?? ($info['at'] ?? '')), 'manifest_meta');
            }
        }

        // tenant 实际业务证据（自动检测，不依赖显式上报）
        foreach (launch_telemetry_detect_tenant($wsId, $ws) as $stage => $info) {
            $reached($stages, (string)$stage, (int)($info['ts'] ?? 0), 'auto:' . (string)($info['source'] ?? 'tenant'));
        }

        // 留存 D7 / D30：激活满 N 天，且之后有真实活动
        $activityTs = [];
        $ls = launch_telemetry_parse_ts($ws['last_seen_at'] ?? '');
        if ($ls > 0) $activityTs[] = $ls;
        foreach ($events as $ev) {
            if ((string)($ev['workspace_id'] ?? '') !== $wsId) continue;
            // 激活事件本身不算留存活跃（留存要求激活满 7/30 天后仍有真实活动）
            if ((string)($ev['stage'] ?? '') === 'activated') continue;
            $ts = launch_telemetry_parse_ts($ev['ts'] ?? ($ev['at'] ?? ''));
            if ($ts > 0) $activityTs[] = $ts;
        }
        foreach (['activated', 'first_output', 'agent_connected', 'audience_or_lead', 'first_order'] as $st) {
            if (!empty($stages[$st]['ts'])) $activityTs[] = (int)$stages[$st]['ts'];
        }
        $maxActivity = $activityTs !== [] ? max($activityTs) : 0;
        foreach (['retained_d7' => 7, 'retained_d30' => 30] as $stage => $days) {
            $due = $activatedTs + $days * 86400;
            $eligible = $now >= $due;
            $stages[$stage] = [
                'reached'  => $eligible && $maxActivity >= $due && $maxActivity <= $now + 300,
                'at'       => ($eligible && $maxActivity >= $due) ? launch_telemetry_iso($maxActivity) : '',
                'ts'       => ($eligible && $maxActivity >= $due) ? $maxActivity : 0,
                'source'   => 'auto:activity',
                'eligible' => $eligible,
            ];
        }
        foreach (launch_telemetry_stages() as $stage => $_) {
            if (!isset($stages[$stage])) $stages[$stage] = ['reached' => false, 'at' => '', 'ts' => 0, 'source' => ''];
        }
        return $stages;
    }

    /**
     * 全量漏斗（含分流诊断与每个工作空间的下一步提示）
     *
     * @param array<string,mixed> $opts include_inactive bool
     * @return array<string,mixed>
     */
    function launch_telemetry_funnel(?int $nowTs = null, array $opts = []): array
    {
        $now = $nowTs ?? time();
        $events = launch_telemetry_events();
        $workspaces = workspace_list();
        $defs = launch_telemetry_stages();
        $actions = launch_telemetry_dropoff_actions();
        $includeInactive = !empty($opts['include_inactive']);

        $rows = [];
        $counts = array_fill_keys(array_keys($defs), 0);
        $eligible = ['retained_d7' => 0, 'retained_d30' => 0];
        $personaCounts = [];
        $personaWins = [];

        foreach ($workspaces as $ws) {
            if (!is_array($ws)) continue;
            $wsId = (string)($ws['id'] ?? '');
            if ($wsId === '') continue;
            if (!$includeInactive && ($ws['status'] ?? 'active') !== 'active') continue;
            $stages = launch_telemetry_workspace_stages($wsId, $ws, $events, $now);
            foreach ($stages as $st => $info) {
                if (!empty($info['reached'])) $counts[$st] = ($counts[$st] ?? 0) + 1;
                if (($st === 'retained_d7' || $st === 'retained_d30') && !empty($info['eligible'])) $eligible[$st]++;
            }
            $persona = (string)($ws['persona_pack'] ?? 'unknown');
            if (!isset($personaCounts[$persona])) {
                $personaCounts[$persona] = ['total' => 0] + array_fill_keys(array_keys($defs), 0);
                $personaWins[$persona] = 0;
            }
            $personaCounts[$persona]['total']++;
            foreach ($stages as $st => $info) {
                if (!empty($info['reached'])) $personaCounts[$persona][$st]++;
            }
            if (!empty($stages['first_order']['reached'])) $personaWins[$persona]++;

            // 下一步最值得做的一件事：找第一个未到达的非留存阶段
            $next = null;
            $nextStage = '';
            foreach (launch_telemetry_event_stages() as $st) {
                if (empty($stages[$st]['reached'])) {
                    $nextStage = $st;
                    $next = $actions[$st] ?? '';
                    break;
                }
            }
            if ($nextStage === '' && empty($stages['retained_d7']['reached'])) {
                $nextStage = 'retained_d7';
                $next = $actions['retained_d7'] ?? '';
            }
            $rows[] = [
                'id'              => $wsId,
                'name'            => (string)($ws['name'] ?? ''),
                'owner_name'      => (string)($ws['owner_name'] ?? ''),
                'owner_username'  => (string)($ws['owner_username'] ?? ''),
                'persona_pack'    => $persona,
                'persona_name'    => (string)($ws['persona_name'] ?? ''),
                'invite_code'     => (string)($ws['invite_code'] ?? ''),
                'status'          => (string)($ws['status'] ?? 'active'),
                'created_at'      => (string)($ws['created_at'] ?? ''),
                'activated_at'    => (string)($ws['activated_at'] ?? ''),
                'first_output_at' => (string)($ws['first_output_at'] ?? ''),
                'last_seen_at'    => (string)($ws['last_seen_at'] ?? ''),
                'stages'          => $stages,
                'stage_keys'      => array_values(array_filter(array_keys($defs), static fn(string $st): bool => !empty($stages[$st]['reached']))),
                'next_stage'      => $nextStage,
                'next_action'     => $next,
                'usage'           => (array)($ws['usage'] ?? []),
                'quota'           => (array)($ws['quota'] ?? []),
            ];
        }

        $activated = max(0, (int)$counts['activated']);
        $total = $includeInactive ? count($rows) : count(array_filter($rows, static fn(array $r): bool => $r['status'] === 'active'));
        $stageOut = [];
        $prevCount = $activated;
        foreach ($defs as $st => $def) {
            $isRetention = in_array($st, ['retained_d7', 'retained_d30'], true);
            $count = (int)($counts[$st] ?? 0);
            $denom = $isRetention ? max(0, (int)($eligible[$st] ?? 0)) : $activated;
            $rate = $denom > 0 ? round($count / $denom, 4) : 0.0;
            $dropBase = $st === 'activated' ? $total : ($isRetention ? $denom : $prevCount);
            $drop = max(0, $dropBase - $count);
            $stepRate = $dropBase > 0 ? round($count / $dropBase, 4) : ($st === 'activated' ? 1.0 : 0.0);
            $stageOut[] = [
                'id'            => $st,
                'label'         => $def['label'],
                'short'         => $def['short'],
                'desc'          => $def['desc'],
                'count'         => $count,
                'eligible'      => $isRetention ? (int)$eligible[$st] : $activated,
                'rate'          => $rate,
                'step_rate'     => $stepRate,
                'dropoff'       => $drop,
                'dropoff_rate'  => $dropBase > 0 ? round($drop / $dropBase, 4) : 0.0,
                'dropoff_action'=> $drop > 0 ? (string)($actions[$st] ?? '') : '',
            ];
            if (!$isRetention) $prevCount = $count;
        }

        $dropoffs = [];
        foreach ($stageOut as $s) {
            if ($s['dropoff'] > 0 && $s['id'] !== 'activated') {
                $dropoffs[] = [
                    'stage'    => $s['id'],
                    'label'    => $s['label'],
                    'count'    => $s['dropoff'],
                    'rate'     => $s['dropoff_rate'],
                    'action'   => $s['dropoff_action'],
                    'priority' => $s['dropoff'],
                ];
            }
        }
        usort($dropoffs, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return [
            'ok'            => true,
            'generated_at'  => date('c', $now),
            'total_workspaces' => $total,
            'active_workspaces' => count(array_filter($rows, static fn(array $r): bool => $r['status'] === 'active')),
            'events_count'  => count($events),
            'stages'        => $stageOut,
            'dropoffs'      => $dropoffs,
            'personas'      => $personaCounts,
            'persona_orders'=> $personaWins,
            'workspaces'    => $rows,
        ];
    }

    /** @return list<array<string,mixed>> 最近保存的周报摘要 */
    function launch_telemetry_reports(int $limit = 20): array
    {
        $dir = invite_launch_dir() . '/reports';
        $files = glob($dir . '/weekly-*.json') ?: [];
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, max(1, $limit)) as $file) {
            $raw = json_read($file);
            if ($raw === []) continue;
            $out[] = [
                'id'           => (string)($raw['id'] ?? basename($file, '.json')),
                'date'         => (string)($raw['date'] ?? ''),
                'generated_at' => (string)($raw['generated_at'] ?? ''),
                'file'         => $file,
                'md_file'      => preg_replace('/\.json$/', '.md', $file) ?: $file,
                'summary'      => (array)($raw['summary'] ?? []),
                'priorities'   => (array)($raw['priorities'] ?? []),
            ];
        }
        return $out;
    }

    /**
     * 生成（并默认落盘）最近 7 天公测激活漏斗周报
     *
     * @param array<string,mixed> $opts persist bool / id suffix
     * @return array<string,mixed>
     */
    function launch_weekly_report(?int $nowTs = null, bool $persist = true, array $opts = []): array
    {
        $now = $nowTs ?? time();
        $funnel = launch_telemetry_funnel($now);
        $periodStart = $now - 7 * 86400;
        $events = launch_telemetry_events();
        $newActivations = 0;
        $periodEvents = 0;
        foreach ($funnel['workspaces'] as $w) {
            $ts = launch_telemetry_parse_ts($w['activated_at'] ?: $w['created_at']);
            if ($ts >= $periodStart && $ts <= $now) $newActivations++;
        }
        foreach ($events as $ev) {
            $ts = launch_telemetry_parse_ts($ev['ts'] ?? ($ev['at'] ?? ''));
            if ($ts >= $periodStart && $ts <= $now) $periodEvents++;
        }
        $priorities = [];
        foreach (array_slice($funnel['dropoffs'], 0, 5) as $d) {
            $priorities[] = [
                'stage'  => $d['stage'],
                'label'  => $d['label'],
                'count'  => $d['count'],
                'rate'   => $d['rate'],
                'action' => $d['action'],
            ];
        }
        $firstOrder = 0;
        foreach ($funnel['stages'] as $s) {
            if ($s['id'] === 'first_order') $firstOrder = (int)$s['count'];
        }
        $summary = [
            'total_workspaces'  => $funnel['total_workspaces'],
            'active_workspaces' => $funnel['active_workspaces'],
            'new_activations_7d'=> $newActivations,
            'events_7d'         => $periodEvents,
            'activated'         => (int)($funnel['stages'][0]['count'] ?? 0),
            'first_output'      => (int)($funnel['stages'][1]['count'] ?? 0),
            'agent_connected'   => (int)($funnel['stages'][2]['count'] ?? 0),
            'audience_or_lead'  => (int)($funnel['stages'][3]['count'] ?? 0),
            'first_order'       => $firstOrder,
            'retained_d7'       => (int)($funnel['stages'][5]['count'] ?? 0),
            'retained_d30'      => (int)($funnel['stages'][6]['count'] ?? 0),
            'top_dropoff'       => $priorities[0]['label'] ?? '',
        ];
        $date = date('Y-m-d', $now);
        $id = 'weekly-' . $date . (isset($opts['suffix']) && $opts['suffix'] !== '' ? '-' . preg_replace('/[^a-z0-9-]/i', '', (string)$opts['suffix']) : '');
        $report = [
            'ok'           => true,
            'id'           => $id,
            'date'         => $date,
            'generated_at' => date('c', $now),
            'period_start' => date('c', $periodStart),
            'period_end'   => date('c', $now),
            'summary'      => $summary,
            'stages'       => $funnel['stages'],
            'dropoffs'     => $funnel['dropoffs'],
            'priorities'   => $priorities,
            'personas'     => $funnel['personas'],
            'workspaces'   => $funnel['workspaces'],
        ];

        $md = '# OpenFlow 公测激活漏斗周报（' . $date . "）\n\n";
        $md .= '> 周期：' . date('Y-m-d H:i', $periodStart) . ' ~ ' . date('Y-m-d H:i', $now) . "\n\n";
        $md .= "## 本周概览\n\n";
        $md .= "- 活跃工作空间：**{$summary['active_workspaces']}** / 累计 {$summary['total_workspaces']}\n";
        $md .= "- 本周新激活：**{$newActivations}**\n";
        $md .= "- 本周漏斗事件：**{$periodEvents}**\n";
        $md .= "- 激活 → 首产出 → 接 Agent → 访客/线索 → 首单：{$summary['activated']} → {$summary['first_output']} → {$summary['agent_connected']} → {$summary['audience_or_lead']} → {$summary['first_order']}\n";
        $md .= "- D7 / D30 留存：{$summary['retained_d7']} / {$summary['retained_d30']}\n\n";
        $md .= "## 激活漏斗与流失诊断\n\n| 阶段 | 到达 | 转化率 | 流失 | 下一步优化 |\n|---|---:|---:|---:|---|\n";
        foreach ($funnel['stages'] as $s) {
            $pct = number_format(((float)$s['rate']) * 100, 1) . '%';
            $drop = (int)$s['dropoff'];
            $act = str_replace(['|', "\n"], ['/', ' '], (string)$s['dropoff_action']);
            $md .= '| ' . $s['label'] . " | {$s['count']} | {$pct} | " . ($s['id'] === 'activated' ? '-' : (string)$drop) . " | " . ($act !== '' ? $act : '—') . " |\n";
        }
        $md .= "\n## 按人群包\n\n| 人群包 | 总数 | 激活 | 首产出 | 接 Agent | 访客/线索 | 首单 |\n|---|---:|---:|---:|---:|---:|---:|\n";
        foreach ($funnel['personas'] as $pack => $c) {
            $name = function_exists('persona_pack_get') ? (string)((persona_pack_get((string)$pack)['name'] ?? (string)$pack)) : (string)$pack;
            $md .= "| {$name} | {$c['total']} | {$c['activated']} | {$c['first_output']} | {$c['agent_connected']} | {$c['audience_or_lead']} | {$c['first_order']} |\n";
        }
        $md .= "\n## 下周优先优化\n\n";
        if ($priorities === []) {
            $md .= "1. 当前漏斗无流失记录：继续邀请新用户并观察 D7 留存。\n";
        } else {
            foreach ($priorities as $i => $p) {
                $md .= ($i + 1) . ". **{$p['label']}** 流失 {$p['count']} 个（" . number_format(((float)$p['rate']) * 100, 1) . "%）：{$p['action']}\n";
            }
        }
        $md .= "\n## 工作空间明细\n\n| 工作空间 | 人群包 | 已完成阶段 | 下一步 |\n|---|---|---|---|\n";
        foreach ($funnel['workspaces'] as $w) {
            $done = $w['stage_keys'] !== [] ? implode(' → ', array_map(static fn(string $k): string => launch_telemetry_stages()[$k]['short'] ?? $k, $w['stage_keys'])) : '—';
            $nextLabel = $w['next_stage'] !== '' ? (launch_telemetry_stages()[$w['next_stage']]['label'] ?? $w['next_stage']) : '持续留存';
            $md .= '| ' . str_replace('|', '/', (string)$w['name']) . ' | ' . (string)($w['persona_name'] ?: $w['persona_pack']) . ' | ' . $done . ' | ' . $nextLabel . " |\n";
        }
        $md .= "\n---\n由 OpenFlow LaunchTelemetry 自动生成 · 演示数据（is_demo）已排除。\n";

        $files = ['json' => '', 'md' => ''];
        if ($persist) {
            $dir = invite_launch_dir() . '/reports';
            if (!is_dir($dir)) @mkdir($dir, 0750, true);
            $files['json'] = $dir . '/' . $id . '.json';
            $files['md'] = $dir . '/' . $id . '.md';
            json_write($files['json'], $report);
            @file_put_contents($files['md'], $md, LOCK_EX);
        }

        return [
            'ok'       => true,
            'id'       => $id,
            'report'   => $report,
            'markdown' => $md,
            'files'    => $files,
        ];
    }

    /**
     * 自动周报（cron 每周首次调用时生成一次，写入 reports/.auto-week 幂等标记）
     * 没有工作空间时跳过且不写标记，等有受邀用户后再生成。
     *
     * @return array<string,mixed>
     */
    function launch_weekly_report_auto(?int $nowTs = null, bool $force = false): array
    {
        $now = $nowTs ?? time();
        $week = date('o-\WW', $now);
        $dir = invite_launch_dir() . '/reports';
        $marker = $dir . '/.auto-week';
        $last = is_file($marker) ? trim((string)@file_get_contents($marker)) : '';
        if (!$force && $last === $week) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'already_generated_this_week', 'week' => $week, 'id' => ''];
        }
        if (workspace_list() === []) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'no_workspaces', 'week' => $week, 'id' => ''];
        }
        $rep = launch_weekly_report($now, true, ['suffix' => 'auto']);
        if (empty($rep['ok'])) return ['ok' => false, 'error' => 'weekly_report_failed', 'week' => $week];
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        @file_put_contents($marker, $week, LOCK_EX);
        @chmod($marker, 0600);
        return [
            'ok' => true,
            'skipped' => false,
            'week' => $week,
            'id' => (string)($rep['id'] ?? ''),
            'report' => $rep['report'] ?? [],
            'files' => $rep['files'] ?? [],
            'markdown' => $rep['markdown'] ?? '',
        ];
    }
}
