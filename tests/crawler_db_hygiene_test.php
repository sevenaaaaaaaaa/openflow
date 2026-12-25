<?php
declare(strict_types=1);
/**
 * Meta 爬虫堵漏 + SQLite 热库定时保洁契约测试
 *   php tests/crawler_db_hygiene_test.php
 */

$tmp = sys_get_temp_dir() . '/of-crawler-hyg-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REMOTE_ADDR'] = '1.2.3.4';
$_SERVER['REQUEST_URI'] = '/t';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/TrafficFilter.php';
require_once __DIR__ . '/../lib/FlowCron.php';

$pass = 0; $fail = 0;
function c_check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "爬虫过滤堵漏与热库保洁测试\n";

// 1. meta-webindexer UA 检测
$metaUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/159.0.0.0 Safari/537.36 (compatible; meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler))';
$det = CrawlerDetect::detect($metaUa);
c_check('CrawlerDetect 精准识别 meta-webindexer 为 AI 爬虫', !empty($det['is_crawler']) && $det['type'] === 'ai' && $det['name'] === 'meta-webindexer');

// 2. TrafficFilter 支持 props.ua 与 Meta IPv6 网段拦截
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36';
$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
$tHuman = traffic_classify();
c_check('普通公网浏览器识别为 human', $tHuman['channel'] === 'human');

$tPropsBot = traffic_classify($metaUa);
c_check('HTTP UA 伪装但 props.ua 含 meta-webindexer 时被拦截为 bot_ai', $tPropsBot['channel'] === 'bot_ai');

$_SERVER['REMOTE_ADDR'] = '2a03:2880:15ff:3::';
$tMetaNet = traffic_classify();
c_check('Meta IPv6 爬虫段 2a03:2880::/32 直接拦截为 bot_ai', $tMetaNet['channel'] === 'bot_ai');

// 3. 源码守卫：api/cdp.php 接入 traffic_classify，api/track.php 先分流再 cdp_get_or_create
$cdpSrc = (string)file_get_contents(__DIR__ . '/../api/cdp.php');
c_check('api/cdp.php 在 track 与 track_batch 均接入 traffic_classify()', substr_count($cdpSrc, 'traffic_classify(') >= 2);

$trackSrc = (string)file_get_contents(__DIR__ . '/../api/track.php');
$posFilter = strpos($trackSrc, 'traffic_classify(');
$posCreate = strpos($trackSrc, 'cdp_get_or_create(');
c_check('api/track.php 先执行 traffic_classify 再执行 cdp_get_or_create（禁止爬虫建僵尸客户）', $posFilter !== false && $posCreate !== false && $posFilter < $posCreate);

// 4. FlowCron db_hygiene 清理过期 events_bot 与过期匿名 cdp_customers，同时保留真实客户与近期数据
Database::migrate();
Database::conn()->exec("CREATE TABLE IF NOT EXISTS cdp_customers (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id TEXT DEFAULT '', visitor_id TEXT DEFAULT '', email TEXT DEFAULT '', last_seen TEXT DEFAULT '', created_at TEXT DEFAULT '')");
Database::insert('events_bot', ['event' => 'page_view', 'page' => '/old', 'created_at' => date('Y-m-d H:i:s', time() - 20 * 86400), 'channel' => 'bot_ai', 'ua' => 'meta']);
Database::insert('events_bot', ['event' => 'page_view', 'page' => '/new', 'created_at' => date('Y-m-d H:i:s', time() - 2 * 86400), 'channel' => 'bot_ai', 'ua' => 'meta']);
Database::insert('cdp_customers', ['visitor_id' => 'v1', 'email' => '', 'member_id' => '', 'last_seen' => date('Y-m-d H:i:s', time() - 45 * 86400), 'created_at' => date('Y-m-d H:i:s', time() - 45 * 86400)]);
Database::insert('cdp_customers', ['visitor_id' => 'v2', 'email' => 'real@example.com', 'member_id' => '', 'last_seen' => date('Y-m-d H:i:s', time() - 90 * 86400), 'created_at' => date('Y-m-d H:i:s', time() - 90 * 86400)]);

$res = flow_cron_run(['force' => true]);
$remBots = (int)Database::query("SELECT COUNT(*) AS c FROM events_bot")[0]['c'];
$remCust = (int)Database::query("SELECT COUNT(*) AS c FROM cdp_customers")[0]['c'];
c_check('FlowCron db_hygiene 清理 >14 天爬虫日志并保留近期日志', ($res['db_hygiene']['status'] ?? '') === 'done' && ($res['db_hygiene']['summary']['pruned_events_bot'] ?? 0) === 1 && $remBots === 1);
c_check('FlowCron db_hygiene 清理 >30 天无身份匿名客户并 100% 保留实名客户', ($res['db_hygiene']['summary']['pruned_anon_customers'] ?? 0) === 1 && $remCust === 1);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
