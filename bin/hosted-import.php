#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * CLI：把本地目录或 ZIP 导入 OpenFlow 托管项目（Report Hub）
 *
 * 用法：
 *   php bin/hosted-import.php --slug=moodio-global-2026-11 --name="Moodio · 报表系统" \
 *       --src=/path/to/moodio-global-2026-11 --visibility=members --tags=moodio,驾驶舱
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$opts = getopt('', ['slug:', 'name::', 'src:', 'kind::', 'visibility::', 'tags::', 'note::']);
$slug = strtolower(trim((string)($opts['slug'] ?? '')));
$src = trim((string)($opts['src'] ?? ''));
if ($slug === '' || $src === '') {
    fwrite(STDERR, "Usage: php bin/hosted-import.php --slug=<slug> --src=<dir|zip> [--name=...] [--visibility=members]\n");
    exit(1);
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/ReportHub.php';

$name = trim((string)($opts['name'] ?? ''));
if ($name === '' && is_file($src . '/index.html')) {
    $head = (string)file_get_contents($src . '/index.html', false, null, 0, 4096);
    if (preg_match('/<title[^>]*>(.*?)<\/title>/si', $head, $m)) {
        $name = trim(strip_tags($m[1]));
    }
}
if ($name === '') $name = $slug;

$kind = (string)($opts['kind'] ?? (str_ends_with(strtolower($src), '.zip') ? 'archive' : 'static'));
$visibility = (string)($opts['visibility'] ?? 'members');
$tags = (string)($opts['tags'] ?? '');
$note = (string)($opts['note'] ?? ('CLI 导入 ' . date('Y-m-d H:i')));

if (!rh_project($slug)) {
    $created = rh_create_project($slug, $name, '', $visibility, 'cli', $kind, $tags);
    if (!$created['ok']) {
        fwrite(STDERR, "Create failed: " . ($created['error'] ?? 'unknown') . "\n");
        exit(1);
    }
    echo "Created project: {$slug} ({$name})\n";
} else {
    echo "Project exists: {$slug}, publishing new version...\n";
}

$res = (is_file($src) && str_ends_with(strtolower($src), '.zip'))
    ? rh_publish_zip($slug, $src, $note, 'cli')
    : rh_publish($slug, $src, $note, 'cli');

if (!$res['ok']) {
    fwrite(STDERR, "Publish failed: " . ($res['error'] ?? 'unknown') . "\n");
    exit(1);
}

echo sprintf(
    "Published %s v%d (%d files, %s KB, entry=%s) -> /r/%s\n",
    $slug,
    (int)$res['version'],
    (int)$res['files'],
    number_format(((int)$res['bytes']) / 1024, 1),
    (string)$res['entry'],
    $slug
);
