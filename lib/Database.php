<?php
declare(strict_types=1);
/**
 * SQLite 数据库层 — 增量数据存储
 * 用于高并发/关联查询/事务场景（社区、订单、提交、日志）
 * PHP 内置 PDO 驱动，无需额外安装
 */

class Database {
    private static ?PDO $pdo = null;
    private static string $activeDriver = 'sqlite';
    /** @var array<string, PDO> */
    private static array $pluginPdos = [];

    public static function driver(): string {
        if (self::$pdo !== null) {
            return self::$activeDriver;
        }
        $env = strtolower(trim((string)(getenv('OF_DB_DRIVER') ?: '')));
        $dsn = trim((string)(getenv('OF_PG_DSN') ?: ''));
        return ($env === 'pgsql' || $env === 'postgres' || $env === 'postgresql' || $dsn !== '') ? 'pgsql' : 'sqlite';
    }

    public static function isPgsql(): bool {
        return self::driver() === 'pgsql';
    }

    public static function autoIncrementPk(): string {
        return self::isPgsql() ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    }

    /** 关闭并重置缓存的数据库连接（用于测试隔离或切换驱动） */
    public static function reset(): void {
        self::$pdo = null;
        self::$pluginPdos = [];
        self::$activeDriver = 'sqlite';
    }

    /** 规范化插件隔离 Schema 名：plugin_{safe} */
    public static function pluginSchema(string $pluginId): string {
        $safe = strtolower(preg_replace('/[^a-z0-9_]/i', '_', $pluginId) ?? '');
        $safe = trim($safe, '_');
        if ($safe === '') {
            throw new \InvalidArgumentException('无效的插件 ID');
        }
        return 'plugin_' . substr($safe, 0, 50);
    }

    /**
     * 获取插件隔离数据库连接：
     *  - PostgreSQL 模式：自动建独立 Schema `plugin_{id}` 并切换 search_path（严禁直写 public 宿主表）
     *  - SQLite 模式（默认零依赖）：为每个插件分配独立 `DATA_DIR/plugins/{id}/plugin.db`（WAL 模式）
     */
    public static function pluginConn(string $pluginId): PDO {
        $schema = self::pluginSchema($pluginId);
        if (isset(self::$pluginPdos[$schema])) {
            return self::$pluginPdos[$schema];
        }
        if (self::isPgsql()) {
            $pdo = self::createPgsqlPdo();
            $pdo->exec('CREATE SCHEMA IF NOT EXISTS "' . $schema . '"');
            $pdo->exec('SET search_path TO "' . $schema . '", public');
            self::$pluginPdos[$schema] = $pdo;
            return $pdo;
        }
        $safeDir = preg_replace('/[^a-z0-9_-]/i', '', $pluginId) ?: $schema;
        $dir = (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data')) . '/plugins/' . $safeDir;
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $pdo = new PDO('sqlite:' . $dir . '/plugin.db');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode=WAL;');
        $pdo->exec('PRAGMA busy_timeout=15000;');
        self::$pluginPdos[$schema] = $pdo;
        return $pdo;
    }

    /** 插件级 ACID KV 存储（替代插件直接读写宿主 data/*.json） */
    public static function pluginKvSet(string $pluginId, string $key, mixed $value): void {
        $pdo = self::pluginConn($pluginId);
        $pdo->exec('CREATE TABLE IF NOT EXISTS plugin_kv (k TEXT PRIMARY KEY, v TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $pdo->prepare('INSERT INTO plugin_kv (k, v, updated_at) VALUES (?, ?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v, updated_at = excluded.updated_at');
        $stmt->execute([$key, $json === false ? 'null' : $json, $now]);
    }

    public static function pluginKvGet(string $pluginId, string $key, mixed $default = null): mixed {
        $pdo = self::pluginConn($pluginId);
        $pdo->exec('CREATE TABLE IF NOT EXISTS plugin_kv (k TEXT PRIMARY KEY, v TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $stmt = $pdo->prepare('SELECT v FROM plugin_kv WHERE k = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $default;
        $decoded = json_decode((string)$row['v'], true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
    }

    public static function pluginKvDelete(string $pluginId, string $key): bool {
        $pdo = self::pluginConn($pluginId);
        $pdo->exec('CREATE TABLE IF NOT EXISTS plugin_kv (k TEXT PRIMARY KEY, v TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $stmt = $pdo->prepare('DELETE FROM plugin_kv WHERE k = ?');
        $stmt->execute([$key]);
        return $stmt->rowCount() > 0;
    }

    private static function createPgsqlPdo(): PDO {
        $dsn = trim((string)(getenv('OF_PG_DSN') ?: ''));
        $user = (string)(getenv('OF_PG_USER') ?: 'openflow');
        $pass = (string)(getenv('OF_PG_PASSWORD') ?: '');
        if ($dsn === '') {
            $host = (string)(getenv('OF_PG_HOST') ?: 'postgres');
            $port = (string)(getenv('OF_PG_PORT') ?: '5432');
            $db   = (string)(getenv('OF_PG_DB') ?: 'openflow');
            $dsn  = "pgsql:host={$host};port={$port};dbname={$db}";
        }
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        return $pdo;
    }

    /** 兼容 SQLite / PostgreSQL 的建表语句执行器 */
    private static function execDdl(PDO $db, string $sql): void {
        if (self::$activeDriver === 'pgsql') {
            $sql = preg_replace('/INTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT/i', 'BIGSERIAL PRIMARY KEY', $sql) ?? $sql;
        }
        $db->exec($sql);
    }

    public static function conn(): PDO {
        if (self::$pdo === null) {
            if (self::driver() === 'pgsql') {
                try {
                    self::$pdo = self::createPgsqlPdo();
                    self::$activeDriver = 'pgsql';
                    return self::$pdo;
                } catch (\Throwable $e) {
                    // 仅当显式允许降级时回退 SQLite；否则向上抛错避免静默写错库
                    if (getenv('OF_DB_FALLBACK_SQLITE') !== '1') {
                        throw $e;
                    }
                }
            }
            $dir = DATA_DIR . '/db';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $file = $dir . '/openflow.db';
            self::$pdo = new PDO('sqlite:' . $file);
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            self::$pdo->exec('PRAGMA journal_mode=WAL;');
            // 写竞争主要来自 batch 事务与后台导出；5s 在高峰时不够，15s 让写操作排队而不是直接失败
            self::$pdo->exec('PRAGMA busy_timeout=15000;');
            self::$activeDriver = 'sqlite';
        }
        return self::$pdo;
    }

    public static function query(string $sql, array $params = []): array {
        // 事件表查询自动路由到 EventStore（配置 MySQL 时用 MySQL，否则 SQLite）
        if (self::isEventsSql($sql)) {
            require_once __DIR__ . '/EventStore.php';
            return EventStore::query($sql, $params);
        }
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function execute(string $sql, array $params = []): int {
        // 事件表写操作自动路由到 EventStore
        if (self::isEventsSql($sql)) {
            require_once __DIR__ . '/EventStore.php';
            return self::eventsExecute($sql, $params);
        }
        $stmt = self::conn()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * 判断 SQL 是否操作 events 表
     */
    private static function isEventsSql(string $sql): bool {
        $s = strtolower(trim(preg_replace('/\s+/', ' ', $sql)));
        // 匹配 FROM/JOIN/INTO/UPDATE events 表（排除 events 开头的其他表如 events_calendar）
        return (bool)preg_match('/(?:from|join|into|update|delete\s+from)\s+events\b/', $s);
    }

    /**
     * 执行 events 表写操作（兼容 SQLite/MySQL）
     */
    private static function eventsExecute(string $sql, array $params = []): int {
        try {
            EventStore::ensureTable();
            $conn = EventStore::conn();
            $stmt = $conn->prepare(EventStore::translateWrite($sql));
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (Exception $e) {
            return 0;
        }
    }

    public static function insert(string $table, array $data): int {
        $keys = array_keys($data);
        $cols = implode(',', $keys);
        $place = implode(',', array_fill(0, count($keys), '?'));
        self::execute("INSERT INTO {$table} ({$cols}) VALUES ({$place})", array_values($data));
        return (int)self::conn()->lastInsertId();
    }

    public static function lastInsertId(): int {
        return (int)self::conn()->lastInsertId();
    }

    // 迁移建表
    public static function migrate(): void {
        $db = self::conn();
        // 社区帖子
        $db->exec("CREATE TABLE IF NOT EXISTS community_posts (
            id TEXT PRIMARY KEY,
            title TEXT, content TEXT, topic TEXT,
            author_id TEXT, author_name TEXT,
            votes INTEGER DEFAULT 0,
            comments_count INTEGER DEFAULT 0,
            status TEXT DEFAULT 'published',
            created_at TEXT
        )");
        // 社区评论
        $db->exec("CREATE TABLE IF NOT EXISTS community_comments (
            id TEXT PRIMARY KEY,
            post_id TEXT, author_id TEXT, author_name TEXT,
            content TEXT, created_at TEXT
        )");
        // 订单
        $db->exec("CREATE TABLE IF NOT EXISTS orders (
            id TEXT PRIMARY KEY,
            member_id TEXT, course_id TEXT, course_title TEXT,
            amount REAL DEFAULT 0, status TEXT DEFAULT 'pending',
            payment_method TEXT, referrer_id TEXT, commission REAL DEFAULT 0,
            created_at TEXT, paid_at TEXT
        )");
        // 数字商品订单扩展列（兼容旧库：尝试添加）
        foreach (['goods_type TEXT DEFAULT \'\'', 'product_id TEXT DEFAULT \'\'', 'period TEXT DEFAULT \'\'', 'author TEXT DEFAULT \'\'', 'commission_rate REAL DEFAULT 0.7', 'distributor_rate REAL DEFAULT 0', 'platform_fee REAL DEFAULT 0', 'original_amount REAL DEFAULT 0', 'coupon_discount REAL DEFAULT 0', 'refunded_at TEXT DEFAULT \'\'', 'refund_reason TEXT DEFAULT \'\'', 'refund_amount REAL DEFAULT 0', 'shipped_at TEXT DEFAULT \'\'', 'source TEXT DEFAULT \'\''] as $col) {
            $colName = explode(' ', $col)[0];
            try { $db->exec("ALTER TABLE orders ADD COLUMN {$col}"); } catch (Exception $e) {}
        }
        // 表单提交
        $db->exec("CREATE TABLE IF NOT EXISTS submissions (
            id TEXT PRIMARY KEY,
            form_id TEXT, form_type TEXT, data TEXT,
            created_at TEXT
        )");
        // 访问日志（埋点）
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event TEXT, label TEXT, variant TEXT,
            page TEXT, uid TEXT,
            member_id TEXT, member_email TEXT, props TEXT,
            ip TEXT, created_at TEXT
        )");
        // CDP 事件扩展列（session/去重/时间戳/事件类别）
        foreach (['session_id TEXT DEFAULT \'\'', 'message_id TEXT DEFAULT \'\'', 'ts INTEGER DEFAULT 0', 'event_category TEXT DEFAULT \'\''] as $col) {
            try { $db->exec("ALTER TABLE events ADD COLUMN {$col}"); } catch (Exception $e) {}
        }
        // 事件去重唯一索引（message_id）
        try { $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_events_message ON events(message_id) WHERE message_id != ''"); } catch (Exception $e) {}

        // 非人类流量事件表（开发访问 / AI 爬虫 / 搜索爬虫 / 其他机器人）
        // 与 events 同构 + channel/ua 两列；track.php 入库前按 TrafficFilter 分流，
        // 所有现存分析查询只查 events → 自动只统计真实用户，零回归。
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS events_bot (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event TEXT, label TEXT, variant TEXT,
            page TEXT, uid TEXT,
            member_id TEXT, member_email TEXT, props TEXT,
            ip TEXT, created_at TEXT,
            message_id TEXT DEFAULT '',
            channel TEXT DEFAULT 'bot_other', ua TEXT DEFAULT ''
        )");
        try { $db->exec("CREATE INDEX IF NOT EXISTS idx_events_bot_channel ON events_bot(channel, created_at)"); } catch (Exception $e) {}

        // ─── events 查询索引（D1）───────────────────────────
        // events 是全库最大的表（生产约 52 万行），此前只有上面那条
        // message_id 部分唯一索引，所有分析查询一律全表扫描。
        // 下面五条按 tests/events_index_bench.php 实测的查询形状来定，
        // 不是拍脑袋：12 条真实查询里 9 条明显变快，工作台首屏
        // 从 ~500ms 降到 ~80ms。代价是磁盘 +76%、写入 +0.01ms/条。
        // 首次部署时这几条索引要建几秒（一次性，之后 IF NOT EXISTS 只查目录）。
        foreach ([
            // 绝大多数查询的谓词是 event=? [AND created_at>=?]；
            // 最左前缀让只按 event 过滤的查询也能用上
            'idx_events_event_created' => 'events(event, created_at)',
            // DAU/WAU/MAU 与留存清理只按时间过滤
            'idx_events_created'       => 'events(created_at)',
            // 画像按访客取事件流，且要按 id 倒序
            'idx_events_uid'           => 'events(uid, id)',
            // 分群规则「某访客某事件发生过几次」——每次埋点后的分群评估都要算，
            // 是仅次于写入的第二热路径。见 CdpSystem::countUserEvents()
            'idx_events_uid_event'     => 'events(uid, event, created_at)',
            // 热门页面是 event=? GROUP BY page，靠索引顺序省掉临时 B 树
            'idx_events_event_page'    => 'events(event, page)',
            // member_id != '' 是不等值，普通索引用不上；
            // 部分索引只收非空行，体积约为整表的 1/9
            'idx_events_member'        => "events(member_id) WHERE member_id != ''",
        ] as $name => $def) {
            try { $db->exec("CREATE INDEX IF NOT EXISTS {$name} ON {$def}"); } catch (Exception $e) {}
        }
        // 舆情监测结果
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS sentiment_results (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            topic_id TEXT, source TEXT, title TEXT, url TEXT, snippet TEXT,
            sentiment TEXT DEFAULT '中性', created_at TEXT
        )");
        // 评论/点评（UGC 高并发场景）
        $db->exec("CREATE TABLE IF NOT EXISTS comments (
            id TEXT PRIMARY KEY,
            target_type TEXT, target_id TEXT,
            member_id TEXT, author TEXT, rating INTEGER DEFAULT 0,
            text TEXT, parent_id TEXT, likes INTEGER DEFAULT 0,
            pinned INTEGER DEFAULT 0, status TEXT DEFAULT 'approved',
            created_at TEXT
        )");
        // 站内信
        $db->exec("CREATE TABLE IF NOT EXISTS messages (
            id TEXT PRIMARY KEY,
            recipient TEXT, title TEXT, content TEXT, type TEXT,
            link TEXT, icon TEXT, read_flag INTEGER DEFAULT 0,
            created_at TEXT
        )");
        // 审核日志（风控）
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS moderation_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            target_type TEXT, target_id TEXT, action TEXT, reason TEXT,
            ai_score REAL DEFAULT 0, reviewer TEXT,
            created_at TEXT
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_sentiment_topic ON sentiment_results(topic_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_sentiment_date ON sentiment_results(created_at)");
        // 新表索引
        $db->exec("CREATE INDEX IF NOT EXISTS idx_comments_target ON comments(target_type, target_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_comments_status ON comments(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_messages_recipient ON messages(recipient, read_flag)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_moderation_target ON moderation_log(target_type, target_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_moderation_date ON moderation_log(created_at)");
        
        // ─── 商城模块 ───
        // 商品表
        $db->exec("CREATE TABLE IF NOT EXISTS products (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            description TEXT,
            price REAL DEFAULT 0,
            original_price REAL DEFAULT 0,
            stock INTEGER DEFAULT 0,
            sales_count INTEGER DEFAULT 0,
            cover TEXT,
            category TEXT,
            status TEXT DEFAULT 'active',
            sort_order INTEGER DEFAULT 0,
            created_at TEXT,
            updated_at TEXT
        )");
        // 优惠券表
        $db->exec("CREATE TABLE IF NOT EXISTS coupons (
            id TEXT PRIMARY KEY,
            code TEXT UNIQUE NOT NULL,
            name TEXT,
            type TEXT DEFAULT 'fixed',
            value REAL DEFAULT 0,
            min_amount REAL DEFAULT 0,
            max_uses INTEGER DEFAULT 0,
            used_count INTEGER DEFAULT 0,
            start_time TEXT,
            end_time TEXT,
            status TEXT DEFAULT 'active',
            created_at TEXT
        )");
        // 优惠券使用记录
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS coupon_uses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            coupon_id TEXT,
            member_id TEXT,
            order_id TEXT,
            used_at TEXT
        )");
        // 收货地址表
        $db->exec("CREATE TABLE IF NOT EXISTS addresses (
            id TEXT PRIMARY KEY,
            member_id TEXT,
            name TEXT,
            phone TEXT,
            province TEXT,
            city TEXT,
            district TEXT,
            address TEXT,
            is_default INTEGER DEFAULT 0,
            created_at TEXT
        )");
        // 物流表
        $db->exec("CREATE TABLE IF NOT EXISTS shipments (
            id TEXT PRIMARY KEY,
            order_id TEXT,
            company TEXT,
            tracking_no TEXT,
            status TEXT DEFAULT 'pending',
            created_at TEXT,
            updated_at TEXT
        )");
        
        // ─── 课程模块 ───
        // 课时内容表
        $db->exec("CREATE TABLE IF NOT EXISTS lessons (
            id TEXT PRIMARY KEY,
            course_id TEXT,
            chapter_id TEXT,
            title TEXT,
            content TEXT,
            video_url TEXT,
            duration INTEGER DEFAULT 0,
            sort_order INTEGER DEFAULT 0,
            is_free INTEGER DEFAULT 0,
            created_at TEXT,
            updated_at TEXT
        )");
        // 学习进度表
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS learning_progress (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id TEXT,
            course_id TEXT,
            lesson_id TEXT,
            progress INTEGER DEFAULT 0,
            completed INTEGER DEFAULT 0,
            last_position INTEGER DEFAULT 0,
            created_at TEXT,
            updated_at TEXT,
            UNIQUE(member_id, lesson_id)
        )");
        // 课程评论表
        $db->exec("CREATE TABLE IF NOT EXISTS course_reviews (
            id TEXT PRIMARY KEY,
            course_id TEXT,
            member_id TEXT,
            rating INTEGER DEFAULT 5,
            content TEXT,
            status TEXT DEFAULT 'approved',
            created_at TEXT
        )");
        // 课程证书表
        $db->exec("CREATE TABLE IF NOT EXISTS certificates (
            id TEXT PRIMARY KEY,
            course_id TEXT,
            member_id TEXT,
            cert_no TEXT UNIQUE,
            issued_at TEXT
        )");
        
        // ─── CRM 模块 ───
        // 线索表
        $db->exec("CREATE TABLE IF NOT EXISTS leads (
            id TEXT PRIMARY KEY,
            name TEXT,
            email TEXT,
            phone TEXT,
            company TEXT,
            source TEXT,
            stage TEXT DEFAULT 'new',
            score INTEGER DEFAULT 0,
            amount REAL DEFAULT 0,
            assignee TEXT,
            expected_close TEXT,
            tags TEXT,
            notes TEXT,
            created_at TEXT,
            updated_at TEXT
        )");
        // 跟进记录表
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS lead_activities (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lead_id TEXT,
            type TEXT,
            content TEXT,
            member_id TEXT,
            created_at TEXT
        )");
        
        // ─── 会员模块 ───
        // 会员表（前台用户）
        $db->exec("CREATE TABLE IF NOT EXISTS members (
            id TEXT PRIMARY KEY,
            email TEXT UNIQUE,
            phone TEXT,
            password_hash TEXT,
            nickname TEXT,
            avatar TEXT,
            level TEXT DEFAULT 'free',
            points INTEGER DEFAULT 0,
            balance REAL DEFAULT 0,
            referred_by TEXT,
            last_login TEXT,
            created_at TEXT
        )");
        // 会员数字资产/API套餐扩展列
        foreach (['unlocked_skills TEXT DEFAULT \'[]\'', 'api_plans TEXT DEFAULT \'[]\'', 'membership_plan TEXT DEFAULT \'\'', 'membership_expires TEXT DEFAULT \'\''] as $col) {
            try { $db->exec("ALTER TABLE members ADD COLUMN {$col}"); } catch (Exception $e) {}
        }
        // 会员积分记录
        self::execDdl($db, "CREATE TABLE IF NOT EXISTS point_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id TEXT,
            points INTEGER,
            type TEXT,
            description TEXT,
            created_at TEXT
        )");
        
        // ─── 索引 ───
        $db->exec("CREATE INDEX IF NOT EXISTS idx_products_status ON products(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_products_category ON products(category)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_coupons_code ON coupons(code)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_addresses_member ON addresses(member_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_shipments_order ON shipments(order_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_lessons_course ON lessons(course_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_learning_progress_member ON learning_progress(member_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_learning_progress_course ON learning_progress(course_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_course_reviews_course ON course_reviews(course_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_certificates_member ON certificates(member_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_leads_stage ON leads(stage)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_leads_assignee ON leads(assignee)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_leads_source ON leads(source)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_lead_activities_lead ON lead_activities(lead_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_members_email ON members(email)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_members_phone ON members(phone)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_members_level ON members(level)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_point_logs_member ON point_logs(member_id)");
        
        // 兼容旧表：补充列
        try { $db->exec("ALTER TABLE events ADD COLUMN member_id TEXT"); } catch (Exception $e) {}
        try { $db->exec("ALTER TABLE events ADD COLUMN member_email TEXT"); } catch (Exception $e) {}
        try { $db->exec("ALTER TABLE events ADD COLUMN props TEXT"); } catch (Exception $e) {}
        try { $db->exec("ALTER TABLE events ADD COLUMN ip TEXT"); } catch (Exception $e) {}
        // 索引
        $db->exec("CREATE INDEX IF NOT EXISTS idx_comments_post ON community_comments(post_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_orders_member ON orders(member_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_subs_form ON submissions(form_id)");
    }
}

// 确保表存在（require 时自动迁移）
Database::migrate();
