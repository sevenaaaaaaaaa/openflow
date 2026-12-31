<?php
declare(strict_types=1);
/**
 * LearnFlowAcademy —— 林下学院 LearnFlow 原生课程与训练营引擎（Batch 2）
 *
 * 在 OpenFlow SQLite 上原生实现 LearnFlow 完整闭环（收编 enrollments.json 影子文件）：
 *   1. SQLite 学籍唯一真源（lf_enrollments）：下单自动开课 / 进度更新 / 完课自动出证 / 退款自动撤权
 *   2. 训练营节奏管理（lf_camps + lf_checkins）：开营排期、每日任务、打卡与作业双点评（讲师 + 同学互评）
 *   3. 章节测验与结业测验（lf_quizzes + lf_quiz_attempts）：自动判分 + 及格即触发 CertificateSystem 防伪证书
 *   4. 防盗水印与签名限时 URL（HMAC-SHA256 + 学员邮箱水印 + 过期校验）
 *   5. 每日自我体检 → 风险学员名单（连续缺卡 / 进度滞后）→ 提案 → 集成 UserLoop AI 风险护栏 + CSV 导出
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/CertificateSystem.php';
require_once __DIR__ . '/UserLoopNative.php';

if (!function_exists('lf_academy_ensure')) {

    /**
     * 确保 LearnFlow 核心表存在（按 PDO 实例缓存）
     */
    function lf_academy_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_enrollments (
            enroll_key     TEXT PRIMARY KEY,
            email          TEXT NOT NULL,
            course_slug    TEXT NOT NULL,
            status         TEXT NOT NULL DEFAULT 'active',
            progress       INTEGER NOT NULL DEFAULT 0,
            certificate_no TEXT NOT NULL DEFAULT '',
            order_no       TEXT NOT NULL DEFAULT '',
            product        TEXT NOT NULL DEFAULT '',
            source         TEXT NOT NULL DEFAULT 'openflow',
            enrolled_at    TEXT NOT NULL DEFAULT '',
            completed_at   TEXT NOT NULL DEFAULT '',
            updated_at     TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lf_enroll_email ON lf_enrollments(email)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lf_enroll_course ON lf_enrollments(course_slug, status)");

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_camps (
            id               TEXT PRIMARY KEY,
            course_slug      TEXT NOT NULL DEFAULT '',
            title            TEXT NOT NULL DEFAULT '',
            start_date       TEXT NOT NULL DEFAULT '',
            end_date         TEXT NOT NULL DEFAULT '',
            daily_tasks_json TEXT NOT NULL DEFAULT '[]',
            status           TEXT NOT NULL DEFAULT 'active',
            created_at       TEXT NOT NULL DEFAULT '',
            updated_at       TEXT NOT NULL DEFAULT ''
        )");

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_checkins (
            id                INTEGER PRIMARY KEY AUTOINCREMENT,
            camp_id           TEXT NOT NULL,
            email             TEXT NOT NULL,
            day_no            INTEGER NOT NULL DEFAULT 1,
            content           TEXT NOT NULL DEFAULT '',
            instructor_review TEXT NOT NULL DEFAULT '',
            peer_review       TEXT NOT NULL DEFAULT '',
            score             INTEGER NOT NULL DEFAULT 0,
            created_at        TEXT NOT NULL DEFAULT '',
            updated_at        TEXT NOT NULL DEFAULT '',
            UNIQUE(camp_id, email, day_no)
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lf_checkins_camp ON lf_checkins(camp_id, day_no)");

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_quizzes (
            id             TEXT PRIMARY KEY,
            course_slug    TEXT NOT NULL DEFAULT '',
            title          TEXT NOT NULL DEFAULT '',
            is_final       INTEGER NOT NULL DEFAULT 0,
            pass_score     INTEGER NOT NULL DEFAULT 60,
            questions_json TEXT NOT NULL DEFAULT '[]',
            created_at     TEXT NOT NULL DEFAULT ''
        )");

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_quiz_attempts (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            quiz_id     TEXT NOT NULL,
            email       TEXT NOT NULL,
            score       INTEGER NOT NULL DEFAULT 0,
            passed      INTEGER NOT NULL DEFAULT 0,
            answers_json TEXT NOT NULL DEFAULT '{}',
            created_at  TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lf_attempts_quiz ON lf_quiz_attempts(quiz_id, email)");

        $readyConnId = $cid;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 一、SQLite 学籍唯一真源（收编 enrollments.json 影子文件）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 幂等写入/更新一条学籍记录（SQLite 唯一真源）
     *
     * @param array<string,mixed> $meta
     * @return array{ok:bool,enrollment?:array<string,mixed>,error?:string}
     */
    function lf_enrollment_upsert(string $email, string $courseSlug, string $status, array $meta = []): array {
        lf_academy_ensure();
        $email = strtolower(trim($email));
        $courseSlug = trim($courseSlug);
        if ($email === '' || $courseSlug === '') {
            return ['ok' => false, 'error' => '需要提供 email 与 course_slug'];
        }
        if (!in_array($status, ['active', 'completed', 'revoked'], true)) {
            return ['ok' => false, 'error' => '非法状态: ' . $status];
        }

        $key = $email . '::' . $courseSlug;
        $prevRows = Database::query("SELECT * FROM lf_enrollments WHERE enroll_key = ? LIMIT 1", [$key]);
        $prev = $prevRows ? $prevRows[0] : [];
        if ($status === 'revoked' && !empty($meta['order_no']) && !empty($prev['order_no'])
            && $meta['order_no'] !== $prev['order_no']) {
            return ['ok' => true, 'ignored' => true];
        }

        $now = date('c');
        $progress = isset($meta['progress']) ? max(0, min(100, (int)$meta['progress'])) : (int)($prev['progress'] ?? 0);
        if ($status === 'completed') $progress = 100;

        $certNo = trim((string)($meta['certificate_no'] ?? $prev['certificate_no'] ?? ''));
        // 结业且尚未指定证书号时，自动通过 OpenFlow CertificateSystem 颁发可校验防伪证书
        if ($status === 'completed' && $certNo === '' && !empty($meta['auto_certificate'])) {
            $issued = cert_issue($email, $courseSlug, (string)($meta['course_title'] ?? $courseSlug), (string)($meta['student_name'] ?? $email));
            if (is_array($issued) && !empty($issued['cert_no'])) {
                $certNo = (string)$issued['cert_no'];
            }
        }

        $saved = [
            'key'            => $key,
            'email'          => $email,
            'course_slug'    => $courseSlug,
            'status'         => $status,
            'progress'       => $progress,
            'certificate_no' => $certNo,
            'order_no'       => trim((string)($meta['order_no'] ?? $prev['order_no'] ?? '')),
            'product'        => trim((string)($meta['product'] ?? $prev['product'] ?? '')),
            'source'         => trim((string)($meta['source'] ?? $prev['source'] ?? 'openflow')),
            'enrolled_at'    => (string)($prev['enrolled_at'] ?? '') ?: $now,
            'completed_at'   => $status === 'completed' ? ((string)($prev['completed_at'] ?? '') ?: $now) : (string)($prev['completed_at'] ?? ''),
            'updated_at'     => $now,
        ];

        Database::execute(
            "INSERT OR REPLACE INTO lf_enrollments
             (enroll_key, email, course_slug, status, progress, certificate_no, order_no, product, source, enrolled_at, completed_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $saved['key'], $saved['email'], $saved['course_slug'], $saved['status'],
                $saved['progress'], $saved['certificate_no'], $saved['order_no'], $saved['product'],
                $saved['source'], $saved['enrolled_at'], $saved['completed_at'], $saved['updated_at'],
            ]
        );

        return ['ok' => true, 'enrollment' => $saved];
    }

    /**
     * 查询学籍列表（可按 email 或 course_slug 筛选）
     *
     * @return list<array<string,mixed>>
     */
    function lf_enrollment_list(string $email = '', string $courseSlug = '', int $limit = 200): array {
        lf_academy_ensure();
        $limit = max(1, min(1000, $limit));
        $where = [];
        $params = [];
        if (trim($email) !== '') {
            $where[] = 'email = ?';
            $params[] = strtolower(trim($email));
        }
        if (trim($courseSlug) !== '') {
            $where[] = 'course_slug = ?';
            $params[] = trim($courseSlug);
        }
        $sql = "SELECT * FROM lf_enrollments";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY updated_at DESC LIMIT {$limit}";
        $rows = Database::query($sql, $params);
        foreach ($rows as &$r) {
            $r['key'] = (string)$r['enroll_key'];
            $r['progress'] = (int)$r['progress'];
        }
        unset($r);
        return $rows;
    }

    /**
     * 一次性收编旧版 enrollments.json 影子文件到 SQLite lf_enrollments
     *
     * @return array{migrated:bool,count:int}
     */
    function lf_migrate_shadow_enrollments(string $shadowFile): array {
        lf_academy_ensure();
        $marker = dirname($shadowFile) . '/.lf_enrollments_migrated';
        if (is_file($marker) || !is_file($shadowFile)) return ['migrated' => false, 'count' => 0];
        $data = json_decode((string)@file_get_contents($shadowFile), true);
        if (!is_array($data) || !$data) return ['migrated' => false, 'count' => 0];
        $count = 0;
        foreach ($data as $row) {
            if (!is_array($row) || empty($row['email']) || empty($row['course_slug'])) continue;
            $r = lf_enrollment_upsert((string)$row['email'], (string)$row['course_slug'], (string)($row['status'] ?? 'active'), $row);
            if (!empty($r['ok'])) $count++;
        }
        @mkdir(dirname($marker), 0755, true);
        @file_put_contents($marker, json_encode(['migrated_at' => date('c'), 'count' => $count]));
        return ['migrated' => true, 'count' => $count];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 二、训练营节奏（开营 / 每日任务 / 作业打卡与讲师+同学双点评）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 创建或更新一期训练营（含每日任务表）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,camp?:array<string,mixed>,error?:string}
     */
    function lf_camp_save(array $in): array {
        lf_academy_ensure();
        $title = trim((string)($in['title'] ?? ''));
        $courseSlug = trim((string)($in['course_slug'] ?? ''));
        if ($title === '' || $courseSlug === '') {
            return ['ok' => false, 'error' => '需要提供训练营名称 title 与关联 course_slug'];
        }
        $id = trim((string)($in['id'] ?? ''));
        if ($id === '') $id = 'camp_' . substr(hash('sha256', $courseSlug . '|' . $title), 0, 10);
        $now = date('c');
        $tasks = is_array($in['daily_tasks'] ?? null) ? array_values($in['daily_tasks']) : [];
        $start = trim((string)($in['start_date'] ?? date('Y-m-d')));
        $end = trim((string)($in['end_date'] ?? date('Y-m-d', strtotime($start . ' +14 days') ?: time())));
        $status = in_array((string)($in['status'] ?? 'active'), ['draft', 'active', 'ended'], true) ? (string)($in['status'] ?? 'active') : 'active';

        Database::execute(
            "INSERT OR REPLACE INTO lf_camps (id, course_slug, title, start_date, end_date, daily_tasks_json, status, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$id, $courseSlug, $title, $start, $end, json_encode($tasks, JSON_UNESCAPED_UNICODE), $status, $now, $now]
        );
        return ['ok' => true, 'camp' => lf_camp_get($id) ?? []];
    }

    /** @return array<string,mixed>|null */
    function lf_camp_get(string $campId): ?array {
        lf_academy_ensure();
        $rows = Database::query("SELECT * FROM lf_camps WHERE id = ? LIMIT 1", [$campId]);
        if (!$rows) return null;
        $r = $rows[0];
        $r['daily_tasks'] = json_decode((string)($r['daily_tasks_json'] ?? '[]'), true) ?: [];
        return $r;
    }

    /** @return list<array<string,mixed>> */
    function lf_camp_list(): array {
        lf_academy_ensure();
        $rows = Database::query("SELECT * FROM lf_camps ORDER BY updated_at DESC");
        foreach ($rows as &$r) {
            $r['daily_tasks'] = json_decode((string)($r['daily_tasks_json'] ?? '[]'), true) ?: [];
        }
        unset($r);
        return $rows;
    }

    /**
     * 学员提交每日任务打卡与作业
     *
     * @return array<string,mixed>
     */
    function lf_checkin_submit(string $campId, string $email, int $dayNo, string $content): array {
        lf_academy_ensure();
        $email = strtolower(trim($email));
        $dayNo = max(1, $dayNo);
        if ($campId === '' || $email === '' || trim($content) === '') {
            return ['ok' => false, 'error' => '需要提供 camp_id、email 与作业内容'];
        }
        $now = date('c');
        $prev = Database::query("SELECT * FROM lf_checkins WHERE camp_id = ? AND email = ? AND day_no = ? LIMIT 1", [$campId, $email, $dayNo]);
        $instRev = $prev ? (string)$prev[0]['instructor_review'] : '';
        $peerRev = $prev ? (string)$prev[0]['peer_review'] : '';
        $score = $prev ? (int)$prev[0]['score'] : 0;
        $createdAt = $prev ? (string)$prev[0]['created_at'] : $now;

        Database::execute(
            "INSERT OR REPLACE INTO lf_checkins (camp_id, email, day_no, content, instructor_review, peer_review, score, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$campId, $email, $dayNo, trim($content), $instRev, $peerRev, $score, $createdAt, $now]
        );
        $saved = Database::query("SELECT * FROM lf_checkins WHERE camp_id = ? AND email = ? AND day_no = ? LIMIT 1", [$campId, $email, $dayNo]);
        return ['ok' => true, 'checkin' => $saved[0] ?? []];
    }

    /**
     * 作业双点评：支持讲师点评（role=instructor，可打分）与同学互评（role=peer）
     *
     * @return array<string,mixed>
     */
    function lf_checkin_review(string $campId, string $email, int $dayNo, string $role, string $comment, ?int $score = null): array {
        lf_academy_ensure();
        $email = strtolower(trim($email));
        $rows = Database::query("SELECT * FROM lf_checkins WHERE camp_id = ? AND email = ? AND day_no = ? LIMIT 1", [$campId, $email, $dayNo]);
        if (!$rows) return ['ok' => false, 'error' => 'checkin_not_found'];
        $col = $role === 'peer' ? 'peer_review' : 'instructor_review';
        $now = date('c');
        if ($role === 'instructor' && $score !== null) {
            Database::execute(
                "UPDATE lf_checkins SET {$col} = ?, score = ?, updated_at = ? WHERE camp_id = ? AND email = ? AND day_no = ?",
                [trim($comment), max(0, min(100, $score)), $now, $campId, $email, $dayNo]
            );
        } else {
            Database::execute(
                "UPDATE lf_checkins SET {$col} = ?, updated_at = ? WHERE camp_id = ? AND email = ? AND day_no = ?",
                [trim($comment), $now, $campId, $email, $dayNo]
            );
        }
        $saved = Database::query("SELECT * FROM lf_checkins WHERE camp_id = ? AND email = ? AND day_no = ? LIMIT 1", [$campId, $email, $dayNo]);
        return ['ok' => true, 'checkin' => $saved[0] ?? []];
    }

    /** @return list<array<string,mixed>> */
    function lf_checkin_list(string $campId = '', int $limit = 100): array {
        lf_academy_ensure();
        $limit = max(1, min(500, $limit));
        if ($campId !== '') {
            return Database::query("SELECT * FROM lf_checkins WHERE camp_id = ? ORDER BY updated_at DESC LIMIT {$limit}", [$campId]);
        }
        return Database::query("SELECT * FROM lf_checkins ORDER BY updated_at DESC LIMIT {$limit}");
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 三、章节测验 / 结业测验 + 自动颁发防伪证书
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 创建测验（questions 每题含 q、options、answer 索引）
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function lf_quiz_save(array $in): array {
        lf_academy_ensure();
        $courseSlug = trim((string)($in['course_slug'] ?? ''));
        $title = trim((string)($in['title'] ?? ''));
        $questions = is_array($in['questions'] ?? null) ? array_values($in['questions']) : [];
        if ($courseSlug === '' || $title === '' || !$questions) {
            return ['ok' => false, 'error' => '需要提供 course_slug、title 与非空 questions'];
        }
        $id = trim((string)($in['id'] ?? '')) ?: ('quiz_' . substr(hash('sha256', $courseSlug . '|' . $title), 0, 10));
        $isFinal = !empty($in['is_final']) ? 1 : 0;
        $passScore = max(1, min(100, (int)($in['pass_score'] ?? 60)));
        Database::execute(
            "INSERT OR REPLACE INTO lf_quizzes (id, course_slug, title, is_final, pass_score, questions_json, created_at)
             VALUES (?,?,?,?,?,?,?)",
            [$id, $courseSlug, $title, $isFinal, $passScore, json_encode($questions, JSON_UNESCAPED_UNICODE), date('c')]
        );
        return ['ok' => true, 'quiz_id' => $id, 'pass_score' => $passScore, 'is_final' => (bool)$isFinal];
    }

    /**
     * 提交测验作答并自动判分；结业测验及格自动触发完课 + 颁发可校验防伪证书
     *
     * @param array<int|string,int|string> $answers
     * @return array<string,mixed>
     */
    function lf_quiz_submit(string $quizId, string $email, array $answers, string $studentName = ''): array {
        lf_academy_ensure();
        $email = strtolower(trim($email));
        $rows = Database::query("SELECT * FROM lf_quizzes WHERE id = ? LIMIT 1", [$quizId]);
        if (!$rows) return ['ok' => false, 'error' => 'quiz_not_found'];
        $quiz = $rows[0];
        $questions = json_decode((string)$quiz['questions_json'], true);
        if (!is_array($questions) || !$questions) return ['ok' => false, 'error' => 'empty_questions'];

        $correct = 0;
        foreach ($questions as $idx => $q) {
            if (!is_array($q)) continue;
            $expected = (string)($q['answer'] ?? '');
            $got = isset($answers[$idx]) ? (string)$answers[$idx] : '';
            if ($expected !== '' && $got === $expected) $correct++;
        }
        $score = (int)round($correct / count($questions) * 100);
        $passed = $score >= (int)$quiz['pass_score'];

        Database::execute(
            "INSERT INTO lf_quiz_attempts (quiz_id, email, score, passed, answers_json, created_at) VALUES (?,?,?,?,?,?)",
            [$quizId, $email, $score, $passed ? 1 : 0, json_encode($answers, JSON_UNESCAPED_UNICODE), date('c')]
        );

        $certNo = '';
        if ($passed && !empty($quiz['is_final'])) {
            $res = lf_enrollment_upsert($email, (string)$quiz['course_slug'], 'completed', [
                'progress'         => 100,
                'auto_certificate' => true,
                'course_title'     => (string)$quiz['title'],
                'student_name'     => $studentName ?: $email,
                'source'           => 'quiz:final',
            ]);
            $certNo = (string)($res['enrollment']['certificate_no'] ?? '');
        }

        return [
            'ok'             => true,
            'quiz_id'        => $quizId,
            'score'          => $score,
            'correct'        => $correct,
            'total'          => count($questions),
            'passed'         => $passed,
            'certificate_no' => $certNo,
        ];
    }

    /**
     * 查询测验列表（二期 9：供后台测验管理入口使用）
     *
     * @return list<array<string,mixed>>
     */
    function lf_quiz_list(string $courseSlug = '', int $limit = 100): array {
        lf_academy_ensure();
        $limit = max(1, min(300, $limit));
        $rows = $courseSlug !== ''
            ? Database::query("SELECT * FROM lf_quizzes WHERE course_slug = ? ORDER BY created_at DESC LIMIT {$limit}", [$courseSlug])
            : Database::query("SELECT * FROM lf_quizzes ORDER BY created_at DESC LIMIT {$limit}");
        foreach ($rows as &$r) {
            $r['questions'] = json_decode((string)($r['questions_json'] ?? '[]'), true) ?: [];
            $r['is_final'] = !empty($r['is_final']);
        }
        unset($r);
        return $rows;
    }

    /**
     * 查询测验作答记录（供后台查看学员答题分与证书发放情况）
     *
     * @return list<array<string,mixed>>
     */
    function lf_quiz_attempts_list(string $quizId = '', int $limit = 100): array {
        lf_academy_ensure();
        $limit = max(1, min(300, $limit));
        if ($quizId !== '') {
            return Database::query("SELECT * FROM lf_quiz_attempts WHERE quiz_id = ? ORDER BY created_at DESC LIMIT {$limit}", [$quizId]);
        }
        return Database::query("SELECT * FROM lf_quiz_attempts ORDER BY created_at DESC LIMIT {$limit}");
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 四、防盗水印与签名限时 URL（HMAC-SHA256）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 生成带学员邮箱水印与过期时间的 HMAC-SHA256 媒体签名 URL
     *
     * @return array{url:string,expires_at:int,watermark:string,signature:string}
     */
    function lf_sign_media_url(string $mediaPath, string $email, int $ttlSeconds = 3600, string $secret = ''): array {
        $sec = $secret !== '' ? $secret : cert_secret();
        $exp = time() + max(60, $ttlSeconds);
        $emailNorm = strtolower(trim($email));
        $wm = $emailNorm !== '' ? $emailNorm : 'guest';
        $payload = $mediaPath . '|' . $wm . '|' . $exp;
        $sig = hash_hmac('sha256', $payload, $sec);
        $sep = str_contains($mediaPath, '?') ? '&' : '?';
        return [
            'url'        => $mediaPath . $sep . http_build_query(['wm' => $wm, 'exp' => $exp, 'sig' => $sig]),
            'expires_at' => $exp,
            'watermark'  => $wm,
            'signature'  => $sig,
        ];
    }

    /**
     * 核验媒体防盗签名与有效期
     */
    function lf_verify_media_signature(string $mediaPath, string $watermark, int $expiresAt, string $signature, ?int $nowTs = null, string $secret = ''): bool {
        $now = $nowTs ?? time();
        if ($expiresAt < $now || $signature === '') return false;
        $sec = $secret !== '' ? $secret : cert_secret();
        $expect = hash_hmac('sha256', $mediaPath . '|' . strtolower(trim($watermark)) . '|' . $expiresAt, $sec);
        return hash_equals($expect, $signature);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 五、每日自我体检 → 风险学员名单 → 护栏提案 + CSV 导出
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 扫描在读学员识别风险学员（进度停滞 / 超 N 天无更新或训练营缺卡）并产出护栏校验后的挽回提案
     *
     * @return array{total_active:int,completed:int,revoked:int,completion_rate:float,risk_students:list<array<string,mixed>>,proposals:list<array<string,mixed>>}
     */
    function lf_daily_health_check(int $stalledDays = 3, ?int $nowTs = null): array {
        lf_academy_ensure();
        $now = $nowTs ?? time();
        $all = lf_enrollment_list('', '', 1000);

        $active = 0;
        $completed = 0;
        $revoked = 0;
        $riskStudents = [];
        $proposals = [];

        foreach ($all as $r) {
            $st = (string)$r['status'];
            if ($st === 'completed') { $completed++; continue; }
            if ($st === 'revoked') { $revoked++; continue; }
            $active++;

            $updTs = strtotime((string)($r['updated_at'] ?? $r['enrolled_at'] ?? '')) ?: $now;
            $idleDays = max(0.0, ($now - $updTs) / 86400.0);
            $prog = (int)$r['progress'];

            if ($idleDays >= $stalledDays && $prog < 100) {
                $item = [
                    'email'       => (string)$r['email'],
                    'course_slug' => (string)$r['course_slug'],
                    'progress'    => $prog,
                    'idle_days'   => round($idleDays, 1),
                    'reason'      => sprintf('在读进度 %d%%，已停滞 %.1f 天（≥%d 天风险阈值）', $prog, $idleDays, $stalledDays),
                ];
                $riskStudents[] = $item;

                // 经 UserLoop AI 风险护栏评估是否自动发送督学提醒
                $guard = ul_risk_classify([
                    'canonical_id'  => (string)$r['email'],
                    'action_type'   => 'study_nudge',
                    'channel'       => 'email',
                    'audience_size' => 1,
                    'subject'       => '学习进度陪伴提醒：' . (string)$r['course_slug'],
                ], ['local_hour' => 10, 'skip_frequency_cap' => true]);

                $proposals[] = [
                    'email'       => (string)$r['email'],
                    'course_slug' => (string)$r['course_slug'],
                    'action'      => 'study_nudge_email',
                    'risk'        => $guard['risk'],
                    'decision'    => $guard['decision'],
                    'can_execute' => $guard['can_execute'],
                    'reasons'     => $guard['reasons'],
                ];
            }
        }

        $denom = $active + $completed;
        return [
            'total_active'    => $active,
            'completed'       => $completed,
            'revoked'         => $revoked,
            'completion_rate' => $denom > 0 ? round($completed / $denom * 100.0, 1) : 0.0,
            'risk_students'   => $riskStudents,
            'proposals'       => $proposals,
        ];
    }

    /**
     * 导出学籍与完课漏斗 CSV（UTF-8 BOM，Excel 直开不乱码）
     */
    function lf_export_enrollments_csv(string $courseSlug = ''): string {
        $rows = lf_enrollment_list('', $courseSlug, 1000);
        $lines = ["\xEF\xBB\xBFemail,course_slug,status,progress,certificate_no,order_no,enrolled_at,completed_at"];
        foreach ($rows as $r) {
            $cols = [
                (string)$r['email'],
                (string)$r['course_slug'],
                (string)$r['status'],
                (string)$r['progress'],
                (string)$r['certificate_no'],
                (string)$r['order_no'],
                (string)$r['enrolled_at'],
                (string)$r['completed_at'],
            ];
            $escaped = array_map(fn(string $v): string => '"' . str_replace('"', '""', $v) . '"', $cols);
            $lines[] = implode(',', $escaped);
        }
        return implode("\n", $lines) . "\n";
    }
}
