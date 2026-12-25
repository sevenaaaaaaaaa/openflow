<?php
declare(strict_types=1);
/**
 * 课程前台课内学习工具 API（笔记 / 高亮 / 课内 AI 助教问答）
 *   GET  /api/course-study.php?action=notes&course_id=...&lesson_id=...
 *   POST /api/course-study.php?action=note_save
 *   POST /api/course-study.php?action=note_delete
 *   POST /api/course-study.php?action=ai_qa
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/CourseSystem.php';
require_once __DIR__ . '/../lib/MemberSystem.php';
require_once __DIR__ . '/../lib/CourseStudyTools.php';
require_once __DIR__ . '/../lib/AiCenter.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$member = function_exists('member_current') ? member_current() : null;
$memberId = $member ? (string)($member['id'] ?? '') : (is_logged_in() ? ('admin:' . (string)($_SESSION['admin_user'] ?? 'admin')) : '');
if ($memberId === '') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '请先登录后使用课内笔记与 AI 助教'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = (string)file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) $body = $_POST;
$action = (string)($_GET['action'] ?? ($body['action'] ?? 'notes'));
$courseId = trim((string)($_GET['course_id'] ?? ($body['course_id'] ?? '')));
$lessonId = trim((string)($_GET['lesson_id'] ?? ($body['lesson_id'] ?? '')));

if ($action === 'notes') {
    if ($courseId === '') { http_response_code(400); echo json_encode(['ok' => false, 'error' => '缺少 course_id']); exit; }
    $kind = trim((string)($_GET['kind'] ?? ''));
    echo json_encode(['ok' => true, 'items' => lf_note_list($memberId, $courseId, $lessonId, $kind)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '需要 POST 请求'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'note_save') {
    $res = lf_note_save($memberId, $courseId, $lessonId, $body);
    http_response_code(!empty($res['ok']) ? 200 : 422);
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'note_delete') {
    $id = trim((string)($body['id'] ?? ''));
    $ok = $id !== '' && lf_note_delete($id, $memberId);
    http_response_code($ok ? 200 : 404);
    echo json_encode(['ok' => $ok], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'ai_qa') {
    $course = $courseId !== '' && function_exists('course_get') ? (course_get($courseId) ?: ['id' => $courseId, 'title' => $courseId]) : ['id' => $courseId, 'title' => '当前课程'];
    $lesson = ['id' => $lessonId, 'title' => (string)($body['lesson_title'] ?? '当前课时'), 'content' => (string)($body['lesson_content'] ?? '')];
    foreach ((array)($course['chapters'] ?? []) as $ch) {
        foreach ((array)($ch['lessons'] ?? []) as $ls) {
            if ((string)($ls['id'] ?? '') === $lessonId) { $lesson = $ls; break 2; }
        }
    }
    $res = lf_ai_tutor_answer($course, $lesson, (string)($body['question'] ?? ''), ['member_id' => $memberId]);
    http_response_code(!empty($res['ok']) ? 200 : 422);
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '未知 action'], JSON_UNESCAPED_UNICODE);
