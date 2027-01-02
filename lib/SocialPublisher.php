<?php
declare(strict_types=1);
/**
 * 多平台内容发布器 SocialPublisher
 * 把文章/内容推送到各平台：
 *  - 公众号：图文/文本群发（走 WechatMp）
 *  - 其他平台：Webhook / 开放接口 / 链接生成
 * 支持：平台内容变体（标题/摘要/标签按平台改写）、定时发布、发布记录
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/WechatMp.php';

class SocialPublisher {
    private static string $logFile = DATA_DIR . '/publish-log.json';
    private static string $queueFile = DATA_DIR . '/publish-queue.json';

    /**
     * 支持的平台
     */
    public static function platforms(): array {
        return [
            'wechat' => ['name' => '微信公众号', 'variant' => true],
            'zhihu' => ['name' => '知乎', 'variant' => true, 'manual' => true],
            'xiaohongshu' => ['name' => '小红书', 'variant' => true, 'manual' => true],
            'linkedin' => ['name' => 'LinkedIn', 'variant' => true, 'manual' => true],
            'twitter' => ['name' => 'X (Twitter)', 'variant' => true, 'manual' => true],
            'facebook' => ['name' => 'Facebook', 'variant' => true, 'manual' => true],
            'bilibili' => ['name' => 'B站', 'manual' => true],
            'video' => ['name' => '视频号', 'manual' => true],
            'douyin' => ['name' => '抖音', 'manual' => true],
            'email' => ['name' => '邮件推送', 'variant' => true],
        ];
    }

    /**
     * 平台内容变体：根据平台改写标题/摘要
     */
    public static function variantFor(array $article, string $platform): array {
        $title = $article['title'] ?? '';
        $excerpt = $article['excerpt'] ?? '';
        // 内容矩阵：对象自带规范地址时用它，否则回落到文章地址（兼容旧调用）
        $explicitUrl = trim((string)($article['url'] ?? ''));
        if ($explicitUrl === '') {
            $url = SITE_URL . '/article/' . ($article['slug'] ?? '');
        } elseif (str_starts_with($explicitUrl, 'http://') || str_starts_with($explicitUrl, 'https://')) {
            $url = $explicitUrl;
        } else {
            $url = rtrim((string)SITE_URL, '/') . $explicitUrl;
        }
        $tags = $article['tags'] ?? [];

        $out = ['title' => $title, 'excerpt' => $excerpt, 'tags' => $tags, 'url' => $url];

        switch ($platform) {
            case 'wechat':
                // 公众号：保留完整标题，摘要作导语
                $out['excerpt'] = mb_substr($excerpt, 0, 120);
                break;
            case 'xiaohongshu':
                // 小红书：标题带 emoji + 话题标签，内容短句化
                $out['title'] = '📌 ' . $title;
                $out['excerpt'] = mb_substr($excerpt, 0, 200) . "\n\n# " . implode(' #', array_slice($tags, 0, 3));
                break;
            case 'zhihu':
                // 知乎：疑问式标题 + 问题描述
                $out['title'] = '如何理解「' . $title . '」？';
                $out['excerpt'] = mb_substr($excerpt, 0, 150) . "\n\n" . $url;
                break;
            case 'linkedin':
                // LinkedIn：专业口吻，带 emoji 分段
                $out['title'] = $title;
                $out['excerpt'] = "📊 " . mb_substr($excerpt, 0, 180) . "\n\nFull article: " . $url;
                break;
            case 'twitter':
                // X：短标题 + 链接 + 话题
                $hash = array_map(fn($t) => '#' . str_replace(' ', '', $t), array_slice($tags, 0, 2));
                $out['title'] = mb_substr($title, 0, 60);
                $out['excerpt'] = mb_substr($excerpt, 0, 100) . ' ' . implode(' ', $hash) . ' ' . $url;
                break;
            case 'email':
                $out['excerpt'] = $excerpt;
                break;
            case 'bilibili':
            case 'video':
            case 'douyin':
                // 视频平台：标题控制在 30 字内，摘要压到一行，不塞外链（外链放评论区/简介）
                $out['title'] = mb_substr($title, 0, 30);
                $out['excerpt'] = mb_substr($excerpt, 0, 80);
                $out['video_hint'] = '视频类内容：标题≤30 字、简介≤80 字，外链放评论区或简介末尾';
                break;
        }
        return $out;
    }

    /**
     * 各平台创作中心 / 发布入口链接（手动平台「去发布」跳转用）
     */
    public static function platformHome(string $platform): string {
        return [
            'zhihu'       => 'https://www.zhihu.com/writes',
            'xiaohongshu' => 'https://creator.xiaohongshu.com/publish/publish',
            'linkedin'    => 'https://www.linkedin.com/feed/',
            'twitter'     => 'https://x.com/compose/post',
            'facebook'    => 'https://www.facebook.com/pages/creation/',
            'bilibili'    => 'https://member.bilibili.com/platform/upload',
            'video'       => 'https://channels.weixin.qq.com/platform/post/create',
            'douyin'      => 'https://creator.douyin.com/creator-micro/content/upload',
            'wechat'      => 'https://mp.weixin.qq.com/',
        ][$platform] ?? '';
    }

    /**
     * 内容矩阵：按 (type,id) 发布任意内容对象（视频/幻灯片/下载/播客…）。
     * 复用既有 publish()：对象先规整成「文章形状」，链接与文案仍按平台改写。
     */
    public static function publishObject(string $type, string $id, string $platform, array $opts = []): array {
        if (!function_exists('mflow_publish_item')) require_once __DIR__ . '/MFlowFactory.php';
        if (!function_exists('mflow_publish_item')) return ['ok' => false, 'message' => '内容对象解析不可用'];
        $item = mflow_publish_item($type, $id);
        if (!is_array($item)) return ['ok' => false, 'message' => '内容对象不存在：' . $type . ':' . $id];
        $r = self::publish($item, $platform, $opts);
        $r['content_type'] = $type;
        $r['object_id'] = $id;
        return $r;
    }

    /** 内容矩阵：按 (type,id) 取某平台的改写文案（手动平台用） */
    public static function variantForObject(string $type, string $id, string $platform): array {
        if (!function_exists('mflow_publish_item')) require_once __DIR__ . '/MFlowFactory.php';
        if (!function_exists('mflow_publish_item')) return ['ok' => false, 'message' => '内容对象解析不可用'];
        $item = mflow_publish_item($type, $id);
        if (!is_array($item)) return ['ok' => false, 'message' => '内容对象不存在：' . $type . ':' . $id];
        return self::variantFor($item, $platform);
    }

    /**
     * 发布内容到平台
     * @return array ['ok'=>bool, 'message'=>string, 'platform_id'=>string]
     */
    public static function publish(array $article, string $platform, array $opts = []): array {
        $cfg = self::config();
        $var = self::variantFor($article, $platform);

        if ($platform === 'wechat') {
            // 公众号：需要图文素材 media_id 或群发文本
            $mediaId = $opts['media_id'] ?? '';
            if (!empty($mediaId)) {
                $r = WechatMp::massSendByTag(['media_id' => $mediaId], 'mpnews', 0);
            } else {
                $content = ($opts['send_type'] ?? 'text') === 'text'
                    ? $var['title'] . "\n\n" . $var['excerpt'] . "\n\n" . $var['url']
                    : $var['title'] . "\n\n" . $var['excerpt'];
                $r = WechatMp::massSendByTag(['content' => $content], 'text', 0);
            }
            $ok = ($r['errcode'] ?? 1) === 0;
            return ['ok' => $ok, 'message' => ($r['errmsg'] ?? '') ?: ($ok ? '已群发' : '未知错误'), 'platform_id' => $r['msg_id'] ?? '', 'url' => $var['url']];
        }

        if ($platform === 'email') {
            // 邮件推送：给订阅者发文章
            try {
                require_once __DIR__ . '/../admin/config.php';
                $subscribers = json_read(DATA_DIR . '/newsletter/subscribers.json');
                $bm = BillionMail::fromConfig();
                $sent = 0;
                if ($bm) {
                    foreach ($subscribers as $s) {
                        if (($s['status'] ?? '') === 'subscribed' && !empty($s['email'])) {
                            $bm->send($s['email'], $var['title'], $var['excerpt'] . "\n\n" . $var['url']);
                            $sent++;
                        }
                    }
                }
                return ['ok' => $sent > 0, 'message' => "已推送 {$sent} 位订阅者", 'platform_id' => '', 'url' => $var['url']];
            } catch (Exception $e) {
                return ['ok' => false, 'message' => $e->getMessage(), 'platform_id' => ''];
            }
        }

        // 其他平台：交给适配器框架（api 真发 / manual 生成文案）；适配器不可用再回退旧文案逻辑
        try {
            if (!function_exists('pub_adapter_publish')) require_once __DIR__ . '/PublishAdapters.php';
            if (function_exists('pub_adapter_publish')) return pub_adapter_publish($platform, $article, $opts);
        } catch (\Throwable $e) {}

        // 保底：生成带链接的分享文案（明确「仅生成文案需手动发布」非假成功）
        $pname = (self::platforms()[$platform]['name'] ?? $platform);
        $msg = "已生成「{$pname}」平台文案，复制后到创作中心手动发布";
        return ['ok' => false, 'manual' => true, 'message' => $msg, 'platform_id' => 'manual_' . substr(bin2hex(random_bytes(4)), 0, 6), 'variant' => $var, 'publish_url' => self::platformHome($platform)];
    }

    /**
     * 定时发布到多平台
     */
    /** 按 (type,id) 排入定时发布队列（内容对象，不只是文章） */
    public static function scheduleObject(string $type, string $id, array $platforms, string $sendAt): array {
        $queue = json_read(self::$queueFile);
        $title = $id;
        if (function_exists('mflow_object_resolve')) {
            $r = mflow_object_resolve($type, $id);
            if (is_array($r) && (string)($r['title'] ?? '') !== '') $title = (string)$r['title'];
        }
        $task = [
            'id'           => 'pub_' . date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 6),
            'content_type' => $type,
            'object_id'    => $id,
            'article_id'   => $type === 'article' ? $id : '',
            'title'        => $title,
            'platforms'    => $platforms,
            'send_at'      => $sendAt,
            'status'       => 'pending',
            'created_at'   => date('Y-m-d H:i:s'),
        ];
        $queue[] = $task;
        json_write(self::$queueFile, $queue);
        return $task;
    }

    public static function schedule(array $article, array $platforms, string $sendAt): array {
        $queue = json_read(self::$queueFile);
        $task = [
            'id' => 'pub_' . date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 6),
            'article_id' => $article['id'] ?? '',
            'title' => $article['title'] ?? '',
            'platforms' => $platforms,
            'send_at' => $sendAt,
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $queue[] = $task;
        json_write(self::$queueFile, $queue);
        return $task;
    }

    /**
     * cron 处理定时发布队列
     */
    public static function processQueue(): array {
        $queue = json_read(self::$queueFile);
        $remaining = [];
        $done = [];
        foreach ($queue as $task) {
            if (($task['status'] ?? '') === 'sent') continue;
            if (strtotime($task['send_at'] ?? '') > time()) { $remaining[] = $task; continue; }
            if (!empty($task['next_retry_at']) && $task['next_retry_at'] > time()) { $remaining[] = $task; continue; }
            $ctype = (string)($task['content_type'] ?? '');
            $oid = (string)($task['object_id'] ?? '');
            $isObject = $ctype !== '' && $oid !== '';
            $article = $isObject ? null : get_article($task['article_id'] ?? '');
            $results = [];
            $retryable = false;
            foreach (($task['platforms'] ?? []) as $p) {
                $results[$p] = $isObject
                    ? self::publishObject($ctype, $oid, (string)$p)
                    : ($article ? self::publish($article, $p) : ['ok' => false, 'message' => '文章不存在']);
                if (empty($results[$p]['ok']) && empty($results[$p]['manual'])) $retryable = true;
            }
            $task['results'] = $results;
            $task['attempts'] = (int)($task['attempts'] ?? 0) + 1;
            if ($retryable && $task['attempts'] < 3) {
                // 可重试失败（非手动平台）→ 退避后重试
                $task['status'] = 'pending';
                $task['next_retry_at'] = time() + 300 * $task['attempts'];
                $remaining[] = $task;
            } else {
                $task['status'] = 'sent';
                $task['sent_at'] = date('Y-m-d H:i:s');
                $remaining[] = $task;
                self::log($task, $results);
                $done[] = $task['id'];
            }
        }
        json_write(self::$queueFile, $remaining);
        return $done;
    }

    /**
     * 平台连接配置（公众号/邮件等凭据）
     */
    public static function config(): array {
        return [
            'wechat_configured' => !empty((WechatMp::config())['appid']),
            'email_configured' => (bool)BillionMail::fromConfig(),
        ];
    }

    /**
     * 发布记录
     */
    public static function log(array $task, array $results): void {
        $log = json_read(self::$logFile);
        $log[] = [
            'time' => date('Y-m-d H:i:s'),
            'content_type' => $task['content_type'] ?? '',
            'object_id' => $task['object_id'] ?? '',
            'article_id' => $task['article_id'] ?? '',
            'title' => $task['title'] ?? '',
            'platforms' => $task['platforms'] ?? [],
            'results' => $results,
            'status' => 'sent',
        ];
        json_write(self::$logFile, array_slice($log, -200));
    }

    public static function recentLog(int $limit = 30): array {
        return array_slice(array_reverse(json_read(self::$logFile)), 0, $limit);
    }

    public static function queue(): array {
        return json_read(self::$queueFile);
    }

    public static function cancelTask(string $id): void {
        $queue = array_values(array_filter(json_read(self::$queueFile), fn($t) => $t['id'] !== $id));
        json_write(self::$queueFile, $queue);
    }
}
