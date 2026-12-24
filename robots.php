<?php
/**
 * Dynamic robots.txt 兜底入口 — 与根目录 robots.txt 保持单一真源，避免双份漂移。
 */
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$static = __DIR__ . '/robots.txt';
if (is_file($static)) {
    readfile($static);
    exit;
}

$host = $_SERVER['HTTP_HOST'] ?? 'nownexts.com';
$isLocal = str_starts_with($host, 'localhost') || str_starts_with($host, '127.0.0.1');
$base = ($isLocal ? 'http://' : 'https://') . $host;
echo "User-agent: *\nContent-Signal: search=yes, ai-input=yes, ai-train=no\nAllow: /\nDisallow: /admin/\nDisallow: /p$\nDisallow: /p/\nDisallow: /p?\nDisallow: /r/\nDisallow: /prodeck\nSitemap: {$base}/sitemap.xml\n";
