<?php
declare(strict_types=1);
/**
 * CourseStudyTools —— LearnFlow 前台课内学习工具（P1-G2）
 *
 * 补齐独立 LearnFlow 的前台学习体验细节：
 *   1. 课内笔记与文本高亮（SQLite lf_lesson_notes 真源，按会员+课程+课时隔离）
 *   2. 课内 AI 助教问答（基于当前课时讲稿与学员高亮作答；AI 未配置时安全降级为讲稿精准摘录）
 */

if (!function_exists('lf_study_ensure')) {

    function lf_study_ensure(): void {
        static $readyConnId = null;
        require_once __DIR__ . '/Database.php';
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS lf_lesson_notes (
            id TEXT PRIMARY KEY,
            member_id TEXT NOT NULL,
            course_id TEXT NOT NULL,
            lesson_id TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT 'note',
            quote TEXT NOT NULL DEFAULT '',
            content TEXT NOT NULL DEFAULT '',
            video_ts INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_lf_notes_lookup ON lf_lesson_notes(member_id, course_id, lesson_id)");
        $readyConnId = $cid;
    }

    /** 保存或更新一条课内笔记 / 文本高亮 */
    function lf_note_save(string $memberId, string $courseId, string $lessonId, array $in): array {
        lf_study_ensure();
        $memberId = trim($memberId);
        $courseId = trim($courseId);
        $lessonId = trim($lessonId);
        if ($memberId === '' || $courseId === '' || $lessonId === '') {
            return ['ok' => false, 'error' => '缺少 member_id / course_id / lesson_id'];
        }
        $kind = (($in['kind'] ?? 'note') === 'highlight') ? 'highlight' : 'note';
        $quote = mb_substr(trim((string)($in['quote'] ?? '')), 0, 1000);
        $content = mb_substr(trim((string)($in['content'] ?? '')), 0, 4000);
        if ($kind === 'note' && $content === '') {
            return ['ok' => false, 'error' => '笔记内容不能为空'];
        }
        if ($kind === 'highlight' && $quote === '' && $content === '') {
            return ['ok' => false, 'error' => '高亮摘录内容不能为空'];
        }
        $videoTs = max(0, (int)($in['video_ts'] ?? 0));
        $id = trim((string)($in['id'] ?? ''));
        $now = gmdate('Y-m-d\TH:i:s\Z');

        if ($id !== '') {
            $exists = Database::query("SELECT id FROM lf_lesson_notes WHERE id = ? AND member_id = ? LIMIT 1", [$id, $memberId]);
            if ($exists) {
                Database::execute(
                    "UPDATE lf_lesson_notes SET kind=?, quote=?, content=?, video_ts=?, updated_at=? WHERE id=? AND member_id=?",
                    [$kind, $quote, $content, $videoTs, $now, $id, $memberId]
                );
                return ['ok' => true, 'id' => $id, 'updated' => true, 'note' => lf_note_get($id, $memberId)];
            }
        }

        $id = 'lfn_' . substr(bin2hex(random_bytes(8)), 0, 12);
        Database::execute(
            "INSERT INTO lf_lesson_notes (id, member_id, course_id, lesson_id, kind, quote, content, video_ts, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)",
            [$id, $memberId, $courseId, $lessonId, $kind, $quote, $content, $videoTs, $now, $now]
        );
        return ['ok' => true, 'id' => $id, 'updated' => false, 'note' => lf_note_get($id, $memberId)];
    }

    function lf_note_get(string $id, string $memberId): ?array {
        lf_study_ensure();
        $rows = Database::query("SELECT * FROM lf_lesson_notes WHERE id = ? AND member_id = ? LIMIT 1", [$id, $memberId]);
        return $rows[0] ?? null;
    }

    /** 列出某学员在某课程（或指定课时）下的笔记与高亮 */
    function lf_note_list(string $memberId, string $courseId, string $lessonId = '', string $kind = ''): array {
        lf_study_ensure();
        $sql = "SELECT * FROM lf_lesson_notes WHERE member_id = ? AND course_id = ?";
        $params = [$memberId, $courseId];
        if ($lessonId !== '') { $sql .= " AND lesson_id = ?"; $params[] = $lessonId; }
        if (in_array($kind, ['note', 'highlight'], true)) { $sql .= " AND kind = ?"; $params[] = $kind; }
        $sql .= " ORDER BY created_at DESC LIMIT 200";
        return Database::query($sql, $params);
    }

    function lf_note_delete(string $id, string $memberId): bool {
        lf_study_ensure();
        $exists = lf_note_get($id, $memberId);
        if (!$exists) return false;
        Database::execute("DELETE FROM lf_lesson_notes WHERE id = ? AND member_id = ?", [$id, $memberId]);
        return true;
    }

    /**
     * 课内 AI 助教问答（基于当前课程与课时讲稿作答；AI 未配置时降级为讲稿关键词检索摘录，绝不白屏或编造）
     *
     * @param array<string,mixed> $course
     * @param array<string,mixed> $lesson
     * @param array<string,mixed> $opts member_id(string), transport(callable|null)
     * @return array<string,mixed>
     */
    function lf_ai_tutor_answer(array $course, array $lesson, string $question, array $opts = []): array {
        $question = trim($question);
        if ($question === '') {
            return ['ok' => false, 'error' => '请输入你想提问的内容'];
        }
        $courseTitle = (string)($course['title'] ?? '当前课程');
        $lessonTitle = (string)($lesson['title'] ?? '当前课时');
        $lessonText = trim(strip_tags((string)($lesson['content'] ?? ($lesson['summary'] ?? ($course['description'] ?? '')))));

        $notesCtx = '';
        $memberId = trim((string)($opts['member_id'] ?? ''));
        if ($memberId !== '' && !empty($course['id']) && !empty($lesson['id'])) {
            $notes = array_slice(lf_note_list($memberId, (string)$course['id'], (string)$lesson['id']), 0, 5);
            if ($notes) {
                $parts = array_map(fn($n) => trim((string)($n['quote'] ?: $n['content'])), $notes);
                $notesCtx = "\n学员本节高亮/笔记：\n- " . implode("\n- ", array_filter($parts));
            }
        }

        $system = "你是林下学院课程《{$courseTitle}》的课内 AI 助教。仅依据本节讲稿与学员笔记回答问题，表达清晰、可执行，不编造讲稿外的虚假数字。";
        $user = "当前课时：{$lessonTitle}\n\n课时讲稿：\n" . mb_substr($lessonText, 0, 4000) . $notesCtx . "\n\n学员问题：{$question}";

        $transport = $opts['transport'] ?? null;
        if (is_callable($transport)) {
            $r = (array)$transport($system, $user, ['feature' => 'learnflow_tutor']);
            if (!empty($r['ok']) && trim((string)($r['text'] ?? '')) !== '') {
                return [
                    'ok'          => true,
                    'mode'        => 'ai',
                    'answer'      => trim((string)$r['text']),
                    'lesson_title'=> $lessonTitle,
                ];
            }
        } elseif (class_exists('AiCenter') && method_exists('AiCenter', 'chat')) {
            $prov = method_exists('AiCenter', 'defaultProvider') ? AiCenter::defaultProvider() : null;
            if (is_array($prov) && !empty($prov['api_key'])) {
                $r = AiCenter::chat($system, $user, ['feature' => 'learnflow_tutor', 'tier' => 'fast', 'max_tokens' => 600]);
                if (!empty($r['ok']) && trim((string)($r['text'] ?? '')) !== '') {
                    return [
                        'ok'          => true,
                        'mode'        => 'ai',
                        'answer'      => trim((string)$r['text']),
                        'lesson_title'=> $lessonTitle,
                    ];
                }
            }
        }

        // 优雅降级：离线/未配模型时按问题关键词检索本节讲稿相关段落
        $paragraphs = array_values(array_filter(preg_split('/\R+/', $lessonText) ?: [], fn($p) => trim($p) !== ''));
        $tokens = array_values(array_filter(preg_split('/[\s,，。？?!！、；;：:]+/u', mb_strtolower($question)) ?: [], fn($t) => mb_strlen($t) >= 2));
        $scored = [];
        foreach ($paragraphs as $p) {
            $lp = mb_strtolower($p);
            $hits = 0;
            foreach ($tokens as $tk) {
                if (str_contains($lp, $tk)) $hits++;
            }
            $scored[] = ['score' => $hits, 'text' => trim($p)];
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice(array_filter($scored, fn($x) => $x['score'] > 0), 0, 2);
        if (!$top && $paragraphs) {
            $top = [['text' => mb_substr($paragraphs[0], 0, 280)]];
        }
        $excerpt = $top ? implode("\n\n", array_map(fn($x) => mb_substr((string)$x['text'], 0, 280), $top)) : '本节暂无可检索讲稿正文，建议先记录一条课内笔记或联系讲师点评。';

        return [
            'ok'           => true,
            'mode'         => 'offline_excerpt',
            'answer'       => "【讲稿摘录参考 · {$lessonTitle}】\n{$excerpt}\n\n（当前未启用在线 AI 模型，已自动为你定位最相关的本节原文。）",
            'lesson_title' => $lessonTitle,
        ];
    }
}
