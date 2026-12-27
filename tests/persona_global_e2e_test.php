<?php
declare(strict_types=1);
/**
 * V5 Golden Journey E2E ④：出海增长包（Global）
 *
 * MFlow 10 语言重写发布 → GEO AI 引用缺口 → 合规 Consent + 英文落地页 → Stripe 订阅 + Crypto 收款 + Resend/SMTP 送达护栏
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('global');
$root = $boot['root'];
echo "=== V5 E2E ④ 出海增长包 Golden Journey ===\n";

$w = e2e_open_workspace('global', 'founder@globalgrowth.io', 'Ava Founder', 'Global Growth E2E');
$wsId = $w['ws_id'];
$token = $w['token'];
$tenant = $w['tenant'];

e2e_ok(!empty($w['redeem']['ok']) && str_starts_with($w['code'], 'INV-GLOBAL-'), '邀请码 INV-GLOBAL-XXXX 兑换并开通工作空间：' . $w['code']);
e2e_ok(is_file($tenant . '/launch/demo.json'), '出海演示数据（英/日文章、英文落地页、条纹演示单）已装配进隔离 tenant');
$seedSettings = json_read($tenant . '/settings.json');
e2e_ok(($seedSettings['multilang_enabled'] ?? false) === true && count(explode(',', (string)($seedSettings['multilang_languages'] ?? ''))) === 10, '出海包预置 10 语种多语言配置');
e2e_ok(!empty(workspace_boundary_report($wsId)['ok']), 'workspace 隔离边界全部通过');

$pre = launch_telemetry_funnel();
$row = null;
foreach ($pre['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $row = $r;
e2e_ok(is_array($row) && !empty($row['stages']['activated']['reached']) && empty($row['stages']['first_output']['reached']) && empty($row['stages']['first_order']['reached']), '开通初期：演示内容与 demo 跨境订单不点亮真实漏斗');

$body = <<<'BODY'
require_once $root . '/lib/MFlowFactory.php';
require_once $root . '/lib/MFlowMultiLang.php';
require_once $root . '/lib/GeoSystem.php';
require_once $root . '/lib/ThemeSystem.php';
require_once $root . '/lib/I18n.php';
require_once $root . '/lib/WebsFlowStudio.php';
require_once $root . '/lib/PayFlowCommerce.php';
require_once $root . '/lib/ConsentSystem.php';
require_once $root . '/lib/CdpSystem.php';
require_once $root . '/lib/CrmSystem.php';
require_once $root . '/lib/EmailDeliverability.php';
require_once $root . '/lib/MailChannel.php';
require_once $root . '/lib/LaunchTelemetry.php';

// 1) MFlow 主稿任务 → 10 语种本地化重写计划 → 发布英/日真实文章
$task = mflow_task_upsert([
    'title' => 'How to launch a growth OS in 10 languages',
    'stage' => 'writing',
    'languages' => array_keys(MFLOW_TEN_LANGUAGES),
    'category' => 'Global Growth',
    'excerpt' => 'E2E multilingual plan',
]);
$taskId = (string)($task['task']['id'] ?? '');
$plan = $taskId !== '' ? mflow_multilang_plan($taskId, 'How to launch a growth OS in 10 languages', array_keys(MFLOW_TEN_LANGUAGES)) : ['ok' => false];
$planLangs = array_values(array_unique(array_map(static fn($j) => (string)$j['lang'], (array)($plan['jobs'] ?? []))));
$briefsOk = count(array_filter((array)($plan['jobs'] ?? []), static fn($j) => trim((string)($j['brief'] ?? '')) !== '')) === 10;
$enSaved = save_article('global-e2e-en', [
    'title' => 'Global E2E: launch in 10 languages',
    'slug' => 'global-e2e-en',
    'lang' => 'en',
    'language' => 'en',
    'excerpt' => 'Native English rewrite from MFlow',
    'content' => '<p>Global growth loop playbook.</p>',
    'category' => 'Global Growth',
    'status' => 'published',
    'is_demo' => false,
    'date' => date('Y-m-d'),
    'created_at' => date('c'),
    'updated_at' => date('c'),
]);
$jaSaved = save_article('global-e2e-ja', [
    'title' => 'グローバル E2E：10言語で展開する',
    'slug' => 'global-e2e-ja',
    'lang' => 'ja',
    'language' => 'ja',
    'excerpt' => '日本語ネイティブリライト',
    'content' => '<p>10言語でグローバル展開するための実践ガイド。</p>',
    'category' => 'グローバル成長',
    'status' => 'published',
    'is_demo' => false,
    'date' => date('Y-m-d'),
    'created_at' => date('c'),
    'updated_at' => date('c'),
]);
$result['i18n'] = [
    'task_ok' => !empty($task['ok']),
    'plan_ok' => !empty($plan['ok']) && (int)($plan['language_count'] ?? 0) === 10,
    'ten_langs' => count($planLangs) === 10 && in_array('ja', $planLangs, true) && in_array('en', $planLangs, true),
    'briefs_ok' => $briefsOk,
    'en_published' => (bool)$enSaved,
    'ja_published' => (bool)$jaSaved,
    'i18n_enabled' => i18n_enabled(),
    'i18n_default' => i18n_default_locale(),
    'supported_count' => count(i18n_supported()),
];

// 2) GEO AI 引用缺口监控 + 自动生成补位任务
geo_save_settings(['enabled' => true, 'auto_submit' => false]);
geo_add_topic(['title' => 'AI search citation for global SaaS', 'score' => 88, 'lang' => 'en']);
$gap = mflow_citation_record([
    'engine' => 'perplexity',
    'query' => 'best growth os for overseas startups',
    'cited' => false,
    'competitor_urls' => ['https://competitor.example/guide'],
    'auto_enqueue' => true,
]);
$hit = mflow_citation_record([
    'engine' => 'perplexity',
    'query' => 'openflow global growth os',
    'cited' => true,
    'cited_url' => 'https://globalgrowth.io/en/global-e2e-en',
]);
$summary = mflow_citation_summary();
$faq = geo_build_faq_jsonld([['q' => 'What is GEO?', 'a' => 'Generative Engine Optimization.']]);
$result['geo'] = [
    'topics' => count(geo_get_topics()),
    'gap_recorded' => !empty($gap['ok']) && !empty($gap['rework_task_id']),
    'hit_recorded' => !empty($hit['ok']) && empty($hit['rework_task_id']),
    'total' => (int)($summary['total_probes'] ?? 0),
    'hits' => (int)($summary['cited_hits'] ?? 0),
    'rate' => (float)($summary['citation_rate'] ?? 0),
    'faq_type' => (string)($faq['@type'] ?? ''),
];

// 3) 英文 / 日文主题（自定义主题覆盖 + 切换）
$enTheme = ThemeSystem::get('editorial') ?? [];
$enTheme['name'] = 'Global English Editorial';
$enTheme['desc'] = 'English theme for global pages';
ThemeSystem::saveCustom('global-en', $enTheme);
$jaTheme = ThemeSystem::get('notion') ?? [];
$jaTheme['name'] = '日本語向けテーマ';
$jaTheme['desc'] = 'Japanese theme';
ThemeSystem::saveCustom('global-ja', $jaTheme);
ThemeSystem::activate('global-en');
$activeEn = ThemeSystem::activeId();
ThemeSystem::activate('global-ja');
$activeJa = ThemeSystem::activeId();
ThemeSystem::activate('global-en');
$result['theme'] = [
    'en_exists' => ThemeSystem::get('global-en') !== null,
    'ja_exists' => ThemeSystem::get('global-ja') !== null,
    'active_en' => $activeEn === 'global-en',
    'active_ja' => $activeJa === 'global-ja',
    'css_ok' => str_contains(ThemeSystem::cssFor('global-ja'), '--accent'),
];

// 4) 合规 Consent（explicit 门禁）+ 未同意不采集 / 同意后采集 → CRM + 英文落地页
$consent = consent_save(['mode' => 'explicit', 'retention_days' => 365, 'banner_text' => 'We use cookies to improve content and experience.']);
$banner = consent_banner_config();
$_COOKIE = [];
$blocked = CdpSystem::track('form_submit', ['email' => 'ava@overseas.io', 'name' => 'Ava', 'channel' => 'organic'], 'vis-ava-global-e2e');
$_COOKIE['of_consent'] = 'granted';
$allowed = CdpSystem::track('form_submit', [
    'email' => 'ava@overseas.io',
    'name' => 'Ava',
    'source' => 'global-e2e-en',
    'utm_source' => 'ai-search',
    'utm_campaign' => 'global-launch',
    'channel' => 'organic',
], 'vis-ava-global-e2e');
unset($_COOKIE['of_consent']);
crm_ensure_lead('ava@overseas.io', 'Ava');
crm_update_lead('ava@overseas.io', ['source' => 'global-e2e-en', 'tags' => ['gdpr-consented']]);
$lp = wf_save_page([
    'slug' => 'global-e2e-en',
    'title' => 'Global Growth Pack — English Landing',
    'template_id' => 'saas-growth',
    'status' => 'published',
    'blocks' => [['type' => 'hero', 'title' => 'Launch in 10 languages with compliant checkout']],
]);
$result['consent'] = [
    'mode' => (string)($consent['mode'] ?? ''),
    'denied_without_cookie' => !consent_granted([]),
    'granted_with_cookie' => consent_granted(['of_consent' => 'granted']),
    'explicit_denied' => !consent_granted(['of_consent' => 'denied']),
    'banner_need' => !empty($banner['need']) && ($banner['mode'] ?? '') === 'explicit',
    'track_blocked_before_consent' => $blocked === false,
    'track_allowed_after_consent' => $allowed === true,
    'landing_ok' => !empty($lp['ok']) && (string)($lp['page']['slug'] ?? '') === 'global-e2e-en',
];

// 5) Stripe 订阅 + Crypto 收款 + Resend/SMTP 送达率护栏
$sub = pf_subscription_create([
    'email' => 'ava@overseas.io',
    'product_slug' => 'global-e2e-pro',
    'amount' => 49,
    'plan_days' => 30,
    'channel' => 'stripe',
    'source' => 'global-e2e',
]);
$crypto = pf_order_create([
    'email' => 'ken@overseas.io',
    'product_slug' => 'global-e2e-setup',
    'amount' => 99,
    'currency' => 'USD',
    'channel' => 'crypto',
]);
$cryptoNo = (string)($crypto['order']['order_no'] ?? '');
$cryptoPaid = $cryptoNo !== '' ? pf_order_mark_paid($cryptoNo, ['reason' => 'e2e-crypto-confirm']) : ['ok' => false];
$avaEnt = pf_entitlement_get('ava@overseas.io');
$kenEnt = pf_entitlement_get('ken@overseas.io');

mail_channels_save([
    '_default' => 'smtp',
    'smtp' => ['enabled' => true, 'params' => [
        'host' => 'smtp.resend.com', 'port' => 587, 'user' => 'resend', 'pass' => 're_e2e_placeholder',
        'from' => 'hello@globalgrowth.io', 'from_name' => 'Global Growth',
    ]],
]);
email_record_sent(20);
email_record_bounce('bounce@overseas.io', 'hard');
email_suppress('optout@overseas.io', 'unsubscribe');
$stats = email_deliverability_stats();
$result['payments_mail'] = [
    'sub_active' => !empty($sub['ok']) && ($sub['subscription']['status'] ?? '') === 'active' && ($sub['subscription']['channel'] ?? '') === 'stripe',
    'sub_entitlement' => !empty($avaEnt['active']) && ($avaEnt['product'] ?? '') === 'global-e2e-pro',
    'crypto_paid' => $cryptoNo !== '' && !empty($cryptoPaid['ok']) && ($cryptoPaid['order']['status'] ?? '') === 'paid' && ($cryptoPaid['order']['currency'] ?? '') === 'USD',
    'crypto_entitlement' => !empty($kenEnt['active']),
    'smtp_ready' => mail_available() && (mail_channels()['smtp']['params']['host'] ?? '') === 'smtp.resend.com',
    'bounce_suppressed' => !email_can_marketing_send('bounce@overseas.io'),
    'unsub_suppressed' => email_is_suppressed('optout@overseas.io'),
    'valid_sendable' => email_can_marketing_send('ava@overseas.io'),
    'stats_sent' => (int)($stats['sent'] ?? 0),
    'stats_bounces' => (int)($stats['bounces'] ?? 0),
    'stats_suppressed' => (int)($stats['suppressed'] ?? 0),
];

$funnel = launch_telemetry_funnel();
$mine = null;
foreach ($funnel['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $mine = $r;
$result['stages'] = is_array($mine) ? array_keys(array_filter((array)$mine['stages'], static fn($s) => !empty($s['reached']))) : [];
$result['usage'] = workspace_get($wsId)['usage'] ?? [];
BODY;

$out = e2e_ws_exec($root, $boot['data'], $boot['upload'], $wsId, $token, 'founder@globalgrowth.io', 'Ava Founder', $body);

e2e_ok(!empty($out['i18n']['task_ok']) && !empty($out['i18n']['plan_ok']) && !empty($out['i18n']['ten_langs']) && !empty($out['i18n']['briefs_ok']), 'MFlow 主稿扇出 10 语种本地化重写计划（每语种带文化适配简报）');
e2e_ok(!empty($out['i18n']['en_published']) && !empty($out['i18n']['ja_published']), '英文主稿与日文重写稿发布为真实（非 demo）文章');
e2e_ok(!empty($out['i18n']['i18n_enabled']) && ($out['i18n']['i18n_default'] ?? '') === 'en' && (int)($out['i18n']['supported_count'] ?? 0) === 10, 'I18n 启用 10 语种且默认英文');
e2e_ok((int)($out['geo']['topics'] ?? 0) === 1 && !empty($out['geo']['gap_recorded']) && !empty($out['geo']['hit_recorded']), 'GEO 引用监控：未命中自动生成补位任务，命中不重复建任务');
e2e_ok((int)($out['geo']['total'] ?? 0) === 2 && (int)($out['geo']['hits'] ?? 0) === 1 && abs((float)($out['geo']['rate'] ?? 0) - 50.0) < 0.1 && ($out['geo']['faq_type'] ?? '') === 'FAQPage', 'GEO 引用命中率 50% 且 FAQ JSON-LD 结构可生成');
e2e_ok(!empty($out['theme']['en_exists']) && !empty($out['theme']['ja_exists']) && !empty($out['theme']['active_en']) && !empty($out['theme']['active_ja']) && !empty($out['theme']['css_ok']), '英文 / 日文主题可保存、切换并生成 CSS 变量');
e2e_ok(($out['consent']['mode'] ?? '') === 'explicit' && !empty($out['consent']['denied_without_cookie']) && !empty($out['consent']['granted_with_cookie']) && !empty($out['consent']['explicit_denied']) && !empty($out['consent']['banner_need']), 'Consent explicit 模式：未同意不建画像，拒绝则屏蔽，横幅配置生效');
e2e_ok(!empty($out['consent']['track_blocked_before_consent']) && !empty($out['consent']['track_allowed_after_consent']), 'GDPR 同意门接入 CDP 采集链路（同意前阻断、同意后采集）');
e2e_ok(!empty($out['consent']['landing_ok']), '发布英文落地页 global-e2e-en');
e2e_ok(!empty($out['payments_mail']['sub_active']) && !empty($out['payments_mail']['sub_entitlement']), 'Stripe 订阅收款生效并自动开通 Pro 权益');
e2e_ok(!empty($out['payments_mail']['crypto_paid']) && !empty($out['payments_mail']['crypto_entitlement']), 'USDT/Crypto 收款订单支付成功并开通权益（USD）');
e2e_ok(!empty($out['payments_mail']['smtp_ready']) && !empty($out['payments_mail']['bounce_suppressed']) && !empty($out['payments_mail']['unsub_suppressed']) && !empty($out['payments_mail']['valid_sendable']), 'Resend/SMTP 发信就绪，硬退信/退订进抑制名单，正常邮箱可发');
e2e_ok((int)($out['payments_mail']['stats_sent'] ?? 0) === 20 && (int)($out['payments_mail']['stats_bounces'] ?? 0) === 1 && (int)($out['payments_mail']['stats_suppressed'] ?? 0) >= 2, '送达率指标统计正确（发送 20 / 退信 1 / 抑制名单 2+）');
$stages = (array)$out['stages'];
e2e_ok(in_array('activated', $stages, true) && in_array('first_output', $stages, true) && in_array('audience_or_lead', $stages, true) && in_array('first_order', $stages, true), '漏斗点亮：激活 → 首产出 → 海外线索 → 首单');
e2e_ok((int)($out['usage']['articles'] ?? 0) === 2 && (int)($out['usage']['landing_pages'] ?? 0) === 1 && (int)($out['usage']['orders'] ?? 0) === 1, '独立配额统计正确：2 文章 / 1 落地页 / 1 订单');

e2e_finish($boot['tmp']);
