<?php
declare(strict_types=1);
/**
 * 课程学习进度 — 章节打勾 / 断点续播 / 完成度
 *
 * 真源：lib/LessonProgressStore.php 的 lf_lesson_progress（SQLite 行级课时记录）
 * 汇总：lf_enrollments.progress（百分比缓存，由课时明细汇总写回；完课自动转 completed）
 * 兼容：data/courses/progress.json 只作为一次性迁移输入，迁移后不再读写
 *
 * 行为约定：
 *   · 学员可以精确标记 / 取消任意一课，不强制顺序。
 *   · 只更新播放位置（position/duration）不改完成度，也不会把已完成的课改回未完成。
 *   · 显式取消（progress_undone）才允许把百分比往回退；测验 / 后台完课不会被学习写入反向覆盖。
 *   · 没有学籍的学员也能记录课时进度，但不会凭空建学籍。
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/LessonProgressStore.php';

/** 旧 JSON 路径（仅供迁移与清理脚本使用，不再作为真源） */
function progress_file(): string { return lfp_legacy_file(); }
/** 旧 JSON 原始快照（仅供迁移与历史排查使用） */
function progress_all_raw(): array { return json_read(progress_file()); }

/** 学员邮箱（真源按 email 记课时） */
function progress_member_email(string $memberId): string {
    if (!function_exists('member_get') && is_file(__DIR__ . '/MemberSystem.php')) {
        require_once __DIR__ . '/MemberSystem.php';
    }
    if (!function_exists('member_get')) return '';
    $m = member_get($memberId);
    return lfp_norm_email((string)($m['email'] ?? ''));
}

/** 旧形状：lesson_id => ['done','position','duration','last_at','completed_at'] */
function progress_get(string $memberId, string $courseId): array {
    lfp_migrate_legacy();
    $email = progress_member_email($memberId);
    if ($email === '') return [];
    $out = [];
    foreach (lfp_get($email, $courseId) as $lid => $st) {
        $out[$lid] = [
            'done'         => $st['done'],
            'position'     => $st['position'],
            'duration'     => $st['duration'],
            'last_at'      => $st['updated_at'],
            'completed_at' => $st['completed_at'],
        ];
    }
    return $out;
}

/** 记录学习状态：done 只有显式为真才推进完成度；播放位置更新不动完成度 */
function progress_set(string $memberId, string $courseId, string $lessonId, array $state): void {
    lfp_migrate_legacy();
    $email = progress_member_email($memberId);
    if ($email === '') return;
    $patch = [];
    if (array_key_exists('position', $state)) $patch['position'] = (int)$state['position'];
    if (array_key_exists('duration', $state)) $patch['duration'] = (int)$state['duration'];
    if (!empty($state['done'])) $patch['done'] = true;
    if (!$patch) return;
    lfp_set($email, $courseId, $lessonId, $patch);
    lfp_rollup($email, $courseId, false);
}

// 标记完成
function progress_done(string $memberId, string $courseId, string $lessonId): void {
    progress_set($memberId, $courseId, $lessonId, ['done' => true]);

    // 营销自动化：课程完成触发（整门课全部学完时触发 course_complete）
    try {
        $course = null;
        foreach (json_read(DATA_DIR . '/courses/index.json') as $c) if ($c['id'] === $courseId) { $course = $c; break; }
        if ($course) {
            $sum = progress_summary($memberId, $courseId, $course);
            if ($sum['total'] > 0 && $sum['done'] >= $sum['total'] && function_exists('flow_handle')) {
                flow_handle('course_complete', [
                    'member_id' => $memberId,
                    'course_id' => $courseId,
                    'course_title' => $course['title'] ?? '',
                    'label' => ($course['title'] ?? '') . ' 已学完',
                    'props' => ['percent' => 100, 'lessons' => $sum['total']],
                ]);
                // 结业证书：认证课或开启证书的课程，完课即颁发
                try {
                    require_once __DIR__ . '/CertificateSystem.php';
                    if (function_exists('cert_maybe_issue')) {
                        $m = function_exists('member_get') ? member_get($memberId) : null;
                        cert_maybe_issue($memberId, $course, (string)($m['name'] ?? ''));
                    }
                } catch (\Throwable $e) {}
            }
        }
    } catch (Exception $e) {}
}

// 未完成（显式取消：允许把百分比往回退）
function progress_undone(string $memberId, string $courseId, string $lessonId): void {
    lfp_migrate_legacy();
    $email = progress_member_email($memberId);
    if ($email === '') return;
    lfp_set($email, $courseId, $lessonId, ['done' => false]);
    lfp_rollup($email, $courseId, true);
}

// 续播：找上次未完成且位置>0 的节
function progress_resume(string $memberId, string $courseId, array $course): ?array {
    $pg = progress_get($memberId, $courseId);
    if (empty($pg)) return null;
    // 按 last_at 倒序找位置>0 且未完成的
    $candidates = [];
    foreach ($pg as $lid => $s) {
        if (!empty($s['position']) && empty($s['done'])) $candidates[$lid] = $s;
    }
    if ($candidates) {
        uasort($candidates, fn($a, $b) => strcmp($b['last_at'] ?? '', $a['last_at'] ?? ''));
        $lid = array_key_first($candidates);
        return ['lesson_id' => $lid, 'position' => (int)$candidates[$lid]['position'], 'state' => $candidates[$lid]];
    }
    return null;
}

// 课程完成度计算（百分比按课时明细真源计算）
function progress_summary(string $memberId, string $courseId, array $course): array {
    $pg = progress_get($memberId, $courseId);
    $total = 0; $done = 0; $inProgress = 0;
    foreach ($course['chapters'] ?? [] as $ch) {
        foreach ($ch['lessons'] ?? [] as $l) {
            $total++;
            $st = $pg[$l['id']] ?? null;
            if ($st && !empty($st['done'])) $done++;
            elseif ($st && !empty($st['position'])) $inProgress++;
        }
    }
    return [
        'total'       => $total,
        'done'        => $done,
        'in_progress' => $inProgress,
        'percent'     => $total ? (int)round($done / $total * 100) : 0,
    ];
}

/** 全站课时记录：member_id => course_id => lesson_id => state（形状与旧接口一致） */
function progress_all(): array {
    lfp_migrate_legacy();
    $midOf = [];
    if (function_exists('member_get_all')) {
        foreach (member_get_all() as $m) {
            $em  = lfp_norm_email((string)($m['email'] ?? ''));
            $mid = (string)($m['id'] ?? '');
            if ($em !== '' && $mid !== '') $midOf[$em] = $mid;
        }
    }
    $out = [];
    foreach (lfp_all() as $r) {
        $mid = $midOf[$r['email']] ?? '';
        if ($mid === '') continue;   // 没有会员账号的邮箱不进会员维度
        $out[$mid][$r['course_id']][$r['lesson_id']] = [
            'done'         => $r['done'],
            'position'     => $r['position'],
            'duration'     => $r['duration'],
            'last_at'      => $r['updated_at'],
            'completed_at' => $r['completed_at'],
        ];
    }
    return $out;
}
