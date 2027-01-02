<?php
declare(strict_types=1);
/**
 * 课时级学习进度真源（SQLite 行级）
 *
 * 背景：进度原本有两套真源——data/courses/progress.json（课时明细）与 lf_enrollments.progress（百分比），
 * 两者会互相打架；百分比又无法表达「具体哪几课完成」。
 *
 * 现在：课时明细落到本表的行级记录（与学籍同库、同事务），百分比退化为它的汇总缓存。
 *   · 学员端可以精确标记 / 取消任意一课，播放断点精确到秒，不强制顺序。
 *   · 品牌方口径不变：lf_enrollments.progress、完课、证书、报表全部照旧。
 *   · 只有一条写入路径；progress.json 仅作为一次性迁移输入，迁移后不再写。
 */
if (!function_exists('lfp_ensure')) {
    function lfp_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_lesson_progress (
            email        TEXT NOT NULL,
            course_id    TEXT NOT NULL,
            lesson_id    TEXT NOT NULL,
            done         INTEGER NOT NULL DEFAULT 0,
            position     INTEGER NOT NULL DEFAULT 0,
            duration     INTEGER NOT NULL DEFAULT 0,
            completed_at TEXT NOT NULL DEFAULT '',
            updated_at   TEXT NOT NULL DEFAULT '',
            PRIMARY KEY (email, course_id, lesson_id)
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lfp_course ON lf_lesson_progress(course_id, lesson_id)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lfp_email ON lf_lesson_progress(email)");
        $readyConnId = $cid;
    }
}

if (!function_exists('lfp_norm_email')) {
    function lfp_norm_email(string $email): string {
        return strtolower(trim($email));
    }
}

if (!function_exists('lfp_course')) {
    /** 课程定义（courses/index.json） */
    function lfp_course(string $courseId): ?array {
        foreach (json_read(DATA_DIR . '/courses/index.json') as $c) {
            if ((string)($c['id'] ?? '') === $courseId) return $c;
        }
        return null;
    }
}

if (!function_exists('lfp_course_lesson_ids')) {
    /** 课程课时顺序（仅用于统计总课时数，不强制学习顺序） */
    function lfp_course_lesson_ids(string $courseId): array {
        $course = lfp_course($courseId);
        if (!$course) return [];
        $ids = [];
        foreach ($course['chapters'] ?? [] as $ch) {
            foreach ($ch['lessons'] ?? [] as $l) {
                $lid = (string)($l['id'] ?? '');
                if ($lid !== '') $ids[] = $lid;
            }
        }
        return $ids;
    }
}

if (!function_exists('lfp_course_slugs')) {
    /** 该课程在 lf_enrollments 里可能使用的 course_slug（兼容 slug 与 id 两种写法） */
    function lfp_course_slugs(string $courseId): array {
        $out = [$courseId];
        $course = lfp_course($courseId);
        $slug = trim((string)($course['slug'] ?? ''));
        if ($slug !== '') $out[] = $slug;
        return array_values(array_unique($out));
    }
}

if (!function_exists('lfp_row')) {
    function lfp_row(string $email, string $courseId, string $lessonId): ?array {
        lfp_ensure();
        $rows = Database::query(
            "SELECT * FROM lf_lesson_progress WHERE email = ? AND course_id = ? AND lesson_id = ? LIMIT 1",
            [lfp_norm_email($email), $courseId, $lessonId]
        );
        return $rows[0] ?? null;
    }
}

if (!function_exists('lfp_get')) {
    /** 某学员某课程的全部课时状态：lesson_id => ['done','position','duration','completed_at','updated_at'] */
    function lfp_get(string $email, string $courseId): array {
        lfp_ensure();
        $rows = Database::query(
            "SELECT * FROM lf_lesson_progress WHERE email = ? AND course_id = ?",
            [lfp_norm_email($email), $courseId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string)$r['lesson_id']] = [
                'done'         => (int)$r['done'] === 1,
                'position'     => (int)$r['position'],
                'duration'     => (int)$r['duration'],
                'completed_at' => (string)$r['completed_at'],
                'updated_at'   => (string)$r['updated_at'],
            ];
        }
        return $out;
    }
}

if (!function_exists('lfp_set')) {
    /**
     * 写一条课时状态（只写传入的字段，其余保持原值）。
     * done 由 false→true 时记录 completed_at；done 置 false 时清空。
     */
    function lfp_set(string $email, string $courseId, string $lessonId, array $state): array {
        lfp_ensure();
        $email = lfp_norm_email($email);
        if ($email === '' || $courseId === '' || $lessonId === '') return ['ok' => false, 'error' => 'missing_key'];

        $prev = lfp_row($email, $courseId, $lessonId) ?? ['done' => 0, 'position' => 0, 'duration' => 0, 'completed_at' => ''];
        $done     = array_key_exists('done', $state)     ? (!empty($state['done']) ? 1 : 0)        : (int)$prev['done'];
        $position = array_key_exists('position', $state) ? max(0, (int)$state['position'])         : (int)$prev['position'];
        $duration = array_key_exists('duration', $state) ? max(0, (int)$state['duration'])         : (int)$prev['duration'];
        $completedAt = (string)$prev['completed_at'];
        if ($done === 1 && $completedAt === '') $completedAt = date('Y-m-d H:i:s');
        if ($done === 0) $completedAt = '';
        $now = date('Y-m-d H:i:s');

        Database::execute(
            "INSERT OR REPLACE INTO lf_lesson_progress (email, course_id, lesson_id, done, position, duration, completed_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?)",
            [$email, $courseId, $lessonId, $done, $position, $duration, $completedAt, $now]
        );
        return [
            'ok' => true, 'done' => $done === 1, 'position' => $position, 'duration' => $duration,
            'completed_at' => $completedAt, 'updated_at' => $now,
        ];
    }
}

if (!function_exists('lfp_all')) {
    /** 全部课时记录（可按课程过滤） */
    function lfp_all(?string $courseId = null): array {
        lfp_ensure();
        $rows = $courseId === null || $courseId === ''
            ? Database::query("SELECT * FROM lf_lesson_progress")
            : Database::query("SELECT * FROM lf_lesson_progress WHERE course_id = ?", [$courseId]);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'email'        => (string)$r['email'],
                'course_id'    => (string)$r['course_id'],
                'lesson_id'    => (string)$r['lesson_id'],
                'done'         => (int)$r['done'] === 1,
                'position'     => (int)$r['position'],
                'duration'     => (int)$r['duration'],
                'completed_at' => (string)$r['completed_at'],
                'updated_at'   => (string)$r['updated_at'],
            ];
        }
        return $out;
    }
}

if (!function_exists('lfp_done_count')) {
    function lfp_done_count(string $email, string $courseId): int {
        lfp_ensure();
        $rows = Database::query(
            "SELECT COUNT(*) AS n FROM lf_lesson_progress WHERE email = ? AND course_id = ? AND done = 1",
            [lfp_norm_email($email), $courseId]
        );
        return (int)($rows[0]['n'] ?? 0);
    }
}

if (!function_exists('lfp_enrollment_row')) {
    /** 找到该学员该课程的有效学籍（已撤权视为没有） */
    function lfp_enrollment_row(string $email, string $courseId): ?array {
        if (!function_exists('lf_enrollment_list')) {
            if (!is_file(__DIR__ . '/LearnFlowAcademy.php')) return null;
            require_once __DIR__ . '/LearnFlowAcademy.php';
        }
        if (!function_exists('lf_enrollment_list')) return null;
        $email = lfp_norm_email($email);
        if ($email === '') return null;
        try { $rows = lf_enrollment_list($email, '', 200); } catch (\Throwable $e) { return null; }
        $slugs = lfp_course_slugs($courseId);
        foreach ($rows as $r) {
            if (!in_array((string)($r['course_slug'] ?? ''), $slugs, true)) continue;
            if ((string)($r['status'] ?? '') === 'revoked') return null;
            return $r;
        }
        return null;
    }
}

if (!function_exists('lfp_percent')) {
    /** 汇总百分比（纯计算）：已完成课时 / 课程总课时 × 100 */
    function lfp_percent(string $email, string $courseId): int {
        $total = count(lfp_course_lesson_ids($courseId));
        if ($total === 0) return 0;
        $done = lfp_done_count($email, $courseId);
        return (int)round(min($done, $total) / $total * 100);
    }
}

if (!function_exists('lfp_rollup')) {
    /**
     * 把课时明细汇总回 lf_enrollments.progress（缓存），完课自动转 completed。
     * 没有有效学籍时只返回百分比、不写库（不凭空建学籍）。
     */
    function lfp_rollup(string $email, string $courseId, bool $allowDowngrade = false): array {
        $pct = lfp_percent($email, $courseId);
        $row = lfp_enrollment_row($email, $courseId);
        if ($row === null) return ['ok' => true, 'percent' => $pct, 'written' => false];
        if (!function_exists('lf_enrollment_upsert')) {
            if (!is_file(__DIR__ . '/LearnFlowAcademy.php')) return ['ok' => false, 'percent' => $pct, 'written' => false];
            require_once __DIR__ . '/LearnFlowAcademy.php';
        }
        $slug = (string)($row['course_slug'] ?? '');
        $status = (string)($row['status'] ?? 'active');
        $current = max(0, min(100, (int)($row['progress'] ?? 0)));

        // 只升不降（除非显式取消）：保护测验 / 后台完课不被学习写入反向覆盖
        if ($pct < $current && !$allowDowngrade) {
            return ['ok' => true, 'percent' => $current, 'written' => false, 'kept' => true];
        }
        if ($pct === $current && !($pct >= 100 && $status !== 'completed')) {
            return ['ok' => true, 'percent' => $pct, 'written' => false];
        }
        if ($pct >= 100) $status = 'completed';
        elseif ($status === 'completed') $status = 'active';
        try {
            $res = lf_enrollment_upsert(lfp_norm_email($email), $slug, $status, ['progress' => $pct]);
        } catch (\Throwable $e) { return ['ok' => false, 'percent' => $pct, 'written' => false]; }
        return ['ok' => !empty($res['ok']), 'percent' => $pct, 'written' => true];
    }
}

if (!function_exists('lfp_legacy_file')) {
    function lfp_legacy_file(): string { return DATA_DIR . '/courses/progress.json'; }
}

if (!function_exists('lfp_migrate_legacy')) {
    /**
     * 一次性迁移：把旧的 data/courses/progress.json 收编进本表（幂等，只补不覆盖）。
     * 迁移后写标记文件，不再重复扫描；旧文件保留原样，仅作历史留档。
     */
    function lfp_migrate_legacy(): array {
        $marker = DATA_DIR . '/courses/.progress-migrated.json';
        if (is_file($marker)) return ['ok' => true, 'skipped' => true];
        lfp_ensure();

        $legacy = is_file(lfp_legacy_file()) ? json_read(lfp_legacy_file()) : [];
        if (!is_array($legacy) || !$legacy) {
            @file_put_contents($marker, json_encode(['at' => date('c'), 'rows' => 0], JSON_UNESCAPED_UNICODE));
            return ['ok' => true, 'rows' => 0];
        }

        // member_id → email
        $emailOf = [];
        if (function_exists('member_get_all')) {
            foreach (member_get_all() as $m) {
                $mid = (string)($m['id'] ?? '');
                $em  = lfp_norm_email((string)($m['email'] ?? ''));
                if ($mid !== '' && $em !== '') $emailOf[$mid] = $em;
            }
        }

        $rows = 0;
        $touched = [];
        foreach ($legacy as $mid => $byCourse) {
            $email = $emailOf[(string)$mid] ?? '';
            if ($email === '') continue;
            foreach ((array)$byCourse as $courseId => $lessons) {
                $courseId = (string)$courseId;
                foreach ((array)$lessons as $lessonId => $st) {
                    if (!is_array($st)) continue;
                    if (lfp_row($email, $courseId, (string)$lessonId) !== null) continue;   // 只补不覆盖
                    lfp_set($email, $courseId, (string)$lessonId, [
                        'done'     => !empty($st['done']),
                        'position' => (int)($st['position'] ?? 0),
                        'duration' => (int)($st['duration'] ?? 0),
                    ]);
                    $rows++;
                    $touched[$email . '|' . $courseId] = [$email, $courseId];
                }
            }
        }
        foreach ($touched as [$email, $courseId]) lfp_rollup($email, $courseId);

        @file_put_contents($marker, json_encode(['at' => date('c'), 'rows' => $rows], JSON_UNESCAPED_UNICODE));
        return ['ok' => true, 'rows' => $rows];
    }
}
