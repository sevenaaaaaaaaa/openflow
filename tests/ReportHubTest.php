<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../lib/ReportHub.php';

final class ReportHubTest extends TestCase
{
    /** @var string[] */
    private array $createdSlugs = [];
    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdSlugs as $slug) {
            $p = Database::query("SELECT id FROM rh_projects WHERE slug = ?", [$slug]);
            if ($p) {
                $pid = (int)$p[0]['id'];
                Database::execute("DELETE FROM rh_views WHERE project_id = ?", [$pid]);
                Database::execute("DELETE FROM rh_shares WHERE project_id = ?", [$pid]);
                Database::execute("DELETE FROM rh_versions WHERE project_id = ?", [$pid]);
                Database::execute("DELETE FROM rh_projects WHERE id = ?", [$pid]);
            }
            rh_rmtree(rh_root() . '/' . $slug);
            $trashGlob = glob(rh_root() . '/_trash/' . $slug . '-*') ?: [];
            foreach ($trashGlob as $td) {
                rh_rmtree($td);
            }
        }
        foreach ($this->tempFiles as $f) {
            if (is_file($f)) @unlink($f);
        }
    }

    private function slug(string $prefix): string
    {
        $s = $prefix . '-' . bin2hex(random_bytes(4));
        $this->createdSlugs[] = $s;
        return $s;
    }

    /** @param array<string,string> $entries */
    private function makeZip(array $entries): string
    {
        $path = sys_get_temp_dir() . '/of-rh-test-' . bin2hex(random_bytes(6)) . '.zip';
        $this->tempFiles[] = $path;
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return $path;
    }

    public function testSlugAndPathNormalization(): void
    {
        $this->assertTrue(rh_slug_ok('moodio-global-2026-11'));
        $this->assertFalse(rh_slug_ok('../evil'));
        $this->assertFalse(rh_slug_ok('_trash'));
        $this->assertFalse(rh_slug_ok('UPPER'));

        $this->assertSame('a/b/index.html', rh_normalize_rel('a/./b/index.html'));
        $this->assertNull(rh_normalize_rel('../secret.json'));
        $this->assertNull(rh_normalize_rel('/etc/passwd'));
        $this->assertNull(rh_normalize_rel('C:\\Windows\\win.ini'));

        $this->assertTrue(rh_ext_allowed('index.html'));
        $this->assertTrue(rh_ext_allowed('chart.svg'));
        $this->assertTrue(rh_ext_allowed('deck.pdf'));
        $this->assertFalse(rh_ext_allowed('shell.php'));
        $this->assertFalse(rh_ext_allowed('run.sh'));
    }

    public function testUnicodePathsAndPdfInZipArchive(): void
    {
        $slug = $this->slug('ut-cn-zip');
        rh_create_project($slug, '中文与PDF测试', '', 'members', 'tester', 'archive');

        $zipPath = $this->makeZip([
            'index.html' => '<!doctype html><title>中文项目</title><a href="00-总说明书/手册.md">doc</a>',
            '00-总说明书/手册.md' => "# 标题\n内容",
            '方案.pdf' => "%PDF-1.4\n%%EOF\n",
        ]);
        $r = rh_publish_zip($slug, $zipPath, 'cn+pdf', 'tester');
        $this->assertTrue($r['ok'], (string)($r['error'] ?? ''));
        $this->assertSame(3, $r['files']);
        $this->assertFileExists(rh_root() . '/' . $slug . '/1/00-总说明书/手册.md');
        $this->assertFileExists(rh_root() . '/' . $slug . '/1/方案.pdf');
    }

    public function testStaticFilesAndAutoDirectoryIndex(): void
    {
        $slug = $this->slug('ut-static');
        $c = rh_create_project($slug, '静态测试', '', 'members', 'tester', 'static', 'demo');
        $this->assertTrue($c['ok']);

        // 仅上传 csv -> 自动生成目录页 index.html
        $r = rh_publish_static_files($slug, [
            ['name' => 'metrics.csv', 'content' => "a,b\n1,2\n"],
        ], 'v1', 'tester');
        $this->assertTrue($r['ok']);
        $this->assertSame('index.html', $r['entry']);
        $this->assertSame(2, $r['files']);

        $idx = rh_root() . '/' . $slug . '/1/index.html';
        $this->assertFileExists($idx);
        $this->assertStringContainsString('metrics.csv', (string)file_get_contents($idx));

        // 拒绝 .php 上传
        $bad = rh_publish_static_files($slug, [
            ['name' => 'evil.php', 'content' => '<?php echo 1;'],
        ], 'bad', 'tester');
        $this->assertFalse($bad['ok']);
    }

    public function testZipExtractTopDirLiftAndSecurityRejections(): void
    {
        $slug = $this->slug('ut-zip');
        rh_create_project($slug, 'ZIP 测试', '', 'members', 'tester', 'archive');

        // 正常 zip（含单一顶层目录和 __MACOSX）
        $goodZip = $this->makeZip([
            'bundle/index.html' => '<html><title>OK</title><body>v1</body></html>',
            'bundle/app.js' => 'console.log(1);',
            '__MACOSX/bundle/._index.html' => 'junk',
            'bundle/.DS_Store' => 'junk',
        ]);
        $r = rh_publish_zip($slug, $goodZip, 'good', 'tester');
        $this->assertTrue($r['ok'], (string)($r['error'] ?? ''));
        $this->assertSame(1, $r['version']);
        $this->assertSame(2, $r['files']);
        $this->assertSame('index.html', $r['entry']);

        // 路径穿越 zip
        $travZip = $this->makeZip(['../evil.html' => 'bad']);
        $rTrav = rh_publish_zip($slug, $travZip, 'trav', 'tester');
        $this->assertFalse($rTrav['ok']);

        // 非法扩展名 zip
        $phpZip = $this->makeZip(['index.html' => 'ok', 'shell.php' => '<?php phpinfo();']);
        $rPhp = rh_publish_zip($slug, $phpZip, 'php', 'tester');
        $this->assertFalse($rPhp['ok']);

        // v1 依然是 active，未被破坏
        $p = rh_project($slug);
        $this->assertNotNull($p);
        $act = rh_active_version((int)$p['id']);
        $this->assertSame(1, (int)$act['version']);
    }

    public function testDynamicStateValidationAndRollback(): void
    {
        $slug = $this->slug('ut-dyn');
        $c = rh_create_project($slug, '动态周报', '', 'members', 'tester', 'dynamic');
        $this->assertTrue($c['ok']);

        $valid = [
            'title' => 'Moodio 周报',
            'updated' => '2026-12-04',
            'blocks' => [
                ['type' => 'kpi', 'label' => 'UV', 'value' => 235, 'delta' => -0.8],
                ['type' => 'text', 'md' => '本周新增…'],
                ['type' => 'table', 'columns' => ['渠道', '会话'], 'rows' => [['Direct', 2087]]],
                ['type' => 'chart', 'kind' => 'bars', 'data' => [['label' => 'Direct', 'value' => 2087]]],
                ['type' => 'filter', 'key' => 'channel', 'options' => ['全部', 'Direct', 'Referral']],
            ],
        ];
        $saved = rh_save_state($slug, $valid, 'v2', 'tester');
        $this->assertTrue($saved['ok']);
        $this->assertSame(2, $saved['version']);
        $this->assertSame('Moodio 周报', rh_get_state($slug)['title']);

        // 非法 block 返回 422 且不覆写
        $bad = rh_save_state($slug, ['title' => '坏', 'blocks' => [['type' => 'script']]], 'bad', 'tester');
        $this->assertFalse($bad['ok']);
        $this->assertSame(422, $bad['status']);
        $this->assertSame('Moodio 周报', rh_get_state($slug)['title']);

        // 软删后不再可见
        $this->assertTrue(rh_delete_project($slug));
        $this->assertNull(rh_project($slug));
    }
}
