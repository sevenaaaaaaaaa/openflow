<?php
declare(strict_types=1);
/**
 * 二期 4 · 知识库进写作链路契约测试
 *
 *   php tests/knowledge_writing_chain_test.php
 *
 * 验：知识库检索与带出处上下文可用；编辑器 AI / 创作台 / MCP 都能引用知识库；
 *     use_kb=0 可关闭；MCP 工具登记为只读。
 */

$tmp = sys_get_temp_dir() . '/of-kbwrite-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/knowledge', 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/KnowledgeSystem.php';
require_once __DIR__ . '/../lib/McpTools.php';
require_once __DIR__ . '/../lib/McpGuard.php';

echo "=== 知识库进写作链路 ===\n";

// ── 1. 知识库本身可用 ──
knowledge_upsert([
    'id' => 'kb_1', 'title' => '一人公司增长手册', 'category' => '增长',
    'content' => '一人公司做增长的核心是：先定一个可复用的获客动作，再用内容矩阵放大。',
]);
knowledge_upsert([
    'id' => 'kb_2', 'title' => '内容矩阵打法', 'category' => '内容',
    'content' => '内容矩阵不是多平台复制，而是同一选题按形态重做：长文、口播、幻灯片、短视频。',
]);
$docs = knowledge_search('内容矩阵', 5);
ok(is_array($docs) && count($docs) >= 1, '关键词检索能命中知识库');
$cited = knowledge_build_context_cited('内容矩阵怎么打', 3);
ok(($cited['context'] ?? '') !== '' && count((array)($cited['sources'] ?? [])) >= 1, '带出处的上下文可用');
ok(str_contains((string)$cited['context'], '[1]'), '上下文带来源编号');

// ── 2. 编辑器 AI 引用知识库 ──
$ai = (string)file_get_contents(__DIR__ . '/../api/ai-article.php');
ok(str_contains($ai, 'knowledge_build_context_cited'), '编辑器 AI 引用知识库');
ok(str_contains($ai, "use_kb"), '编辑器 AI 支持 use_kb=0 关闭');
ok(str_contains($ai, "'sources' => " . '$kbSources'), '编辑器 AI 返回出处');

// ── 3. 创作台引用知识库 ──
$cr = (string)file_get_contents(__DIR__ . '/../api/create.php');
ok(str_contains($cr, 'knowledge_build_context_cited') && str_contains($cr, '$kbCtx'), '创作台引用知识库');
foreach (['create_outline', 'create_column', 'create_script', 'create_slides'] as $feat) {
    ok(str_contains($cr, $feat), "创作台保留 {$feat} 能力");
}
ok(substr_count($cr, '$kbCtx,') >= 3, '大纲 / 成文 / 脚本 / 幻灯片都注入知识库上下文');
ok(substr_count($cr, "'sources' => " . '$kbSources') >= 3, '创作台各形态返回出处');

// ── 4. MCP 工具 ──
$tools = mcp_tools();
$names = array_column($tools, 'name');
ok(in_array('knowledge_search', $names, true), 'MCP 暴露 knowledge_search');
$meta = mcp_tool_meta();
ok(($meta['knowledge_search'][0] ?? '') === 'read', 'knowledge_search 登记为只读');
$server = (string)file_get_contents(__DIR__ . '/../mcp-server.php');
ok(str_contains($server, "case 'knowledge_search':"), 'MCP server 实现该工具');
ok(str_contains($server, 'knowledge_search_semantic'), '优先走语义检索');

echo "\n结果：" . $pass . " 通过，" . $fail . " 失败\n";
exit($fail > 0 ? 1 : 0);
