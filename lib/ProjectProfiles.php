<?php
declare(strict_types=1);
/**
 * ProjectProfiles —— 多项目档案与完全隔离配置中心
 *
 * 每个项目拥有独立目录 `DATA_DIR/profiles/{project_id}/`：
 *   - `config.json`（chmod 0600，存独立域名、语种、CMS 驱动与密钥、AI/分析/Webhook 凭据，项目间零串扰）
 *   - `docs/*.md`（项目独立文档库：品牌定位、写作规范、渠道策略、SOP，供人与外部强 Agent 共读）
 *
 * 开源产品默认仅初始化一个干净的 `default`（默认站点）档案；
 * 具体业务项目与凭据全部作为运行时数据保存在 `DATA_DIR/profiles/`（gitignored），绝不硬编码进仓库。
 *
 * 切换档案 = 切换当前全局活动项目（Session + Cookie `of_project_id`），
 * MFlow 内容看板/分发矩阵/排期日历、Sanity 草稿发布台及外部 Agent MCP 工具自动按项目隔离。
 */

require_once __DIR__ . '/ContentPlaybooks.php';

if (!function_exists('project_profile_safe_id')) {

    function project_profile_safe_id(string $id): string {
        $clean = strtolower(trim($id));
        $clean = (string)preg_replace('/[^a-z0-9_-]+/', '-', $clean);
        $clean = trim($clean, '-_');
        return substr($clean, 0, 48);
    }

    function project_profiles_root(): string {
        return DATA_DIR . '/profiles';
    }

    function project_profiles_index_file(): string {
        return project_profiles_root() . '/index.json';
    }

    function project_profile_dir(string $id): string {
        $safe = project_profile_safe_id($id) ?: 'default';
        return project_profiles_root() . '/' . $safe;
    }

    function project_profile_config_file(string $id): string {
        return project_profile_dir($id) . '/config.json';
    }

    function project_profile_docs_dir(string $id): string {
        return project_profile_dir($id) . '/docs';
    }

    /**
     * 开源产品默认空站点模板（仅在首次访问且索引不存在时初始化；绝不含私有站点或客户端配置）
     *
     * @return array<string,array<string,mixed>>
     */
    function project_profiles_defaults(): array {
        $now = date('c');
        $siteDomain = defined('SITE_URL') && is_string(SITE_URL) ? rtrim(SITE_URL, '/') : '';
        return [
            'default' => [
                'id'          => 'default',
                'name'        => '默认站点',
                'tagline'     => 'OpenFlow 默认主站项目档案（可在「系统 → 项目档案」中自由新建多项目隔离环境）',
                'domain'      => $siteDomain,
                'languages'   => ['zh', 'en'],
                'cms'         => [
                    'driver'                => 'openflow_local',
                    'project_id'            => '',
                    'dataset'               => 'production',
                    'api_version'           => '2025-02-19',
                    'token'                 => '',
                    'doc_types'             => ['article'],
                    'studio_url'            => '',
                    'forbidden_project_ids' => [],
                ],
                'analytics'   => ['ga4_id' => '', 'gsc_site' => $siteDomain !== '' ? ($siteDomain . '/') : ''],
                'webhooks'    => ['notify_url' => '', 'secret' => ''],
                'brand_voice' => '清晰、务实、可核验。',
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
        ];
    }

    /**
     * 确保项目档案索引已初始化（仅当 index.json 尚不存在时创建默认 `default` 档案；绝不覆盖已有运行时项目）
     */
    function project_profiles_ensure(): void {
        $root = project_profiles_root();
        $idxFile = project_profiles_index_file();
        if (is_file($idxFile)) return;

        @mkdir($root, 0750, true);
        $defaults = project_profiles_defaults();
        $index = [];
        foreach ($defaults as $id => $cfg) {
            $dir = project_profile_dir($id);
            @mkdir($dir . '/docs', 0750, true);
            $cfgFile = project_profile_config_file($id);
            if (!is_file($cfgFile)) {
                file_put_contents($cfgFile, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
                @chmod($cfgFile, 0600);
            }
            $overviewDoc = $dir . '/docs/overview.md';
            if (!is_file($overviewDoc)) {
                $md = "# {$cfg['name']} 项目档案\n\n"
                    . "- **站点域名**：" . ($cfg['domain'] ?: '（待配置）') . "\n"
                    . "- **CMS 驱动**：`{$cfg['cms']['driver']}`\n"
                    . "- **目标语种**：" . implode(', ', (array)$cfg['languages']) . "\n"
                    . "- **品牌语调**：{$cfg['brand_voice']}\n\n"
                    . "> 本目录为 `{$id}` 项目的完全隔离文档空间，配置与密钥与其他项目零共享。\n";
                file_put_contents($overviewDoc, $md, LOCK_EX);
            }
            foreach (content_playbooks_catalog($cfg) as $docSlug => $docMd) {
                $docPath = $dir . '/docs/' . $docSlug . '.md';
                if (!is_file($docPath)) {
                    file_put_contents($docPath, $docMd, LOCK_EX);
                }
            }
            $index[$id] = [
                'id'         => $id,
                'name'       => $cfg['name'],
                'tagline'    => $cfg['tagline'],
                'domain'     => $cfg['domain'],
                'cms_driver' => $cfg['cms']['driver'],
                'created_at' => $cfg['created_at'],
            ];
        }
        file_put_contents($idxFile, json_encode($index, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /**
     * 为指定项目幂等注入 MFlow 标准内容规范包（6 篇：红线/故事线/Blog/Features/QA/Anti-Bugs）
     * 默认不覆盖已编辑文档，除非 `$overwrite = true`。
     *
     * @return array{ok:bool,project_id?:string,created?:list<string>,skipped?:list<string>,error?:string}
     */
    function project_profile_seed_playbooks(string $projectId, bool $overwrite = false): array {
        $prof = project_profile_get($projectId);
        if ($prof === null) {
            return ['ok' => false, 'error' => 'project_not_found'];
        }
        $safe = (string)$prof['id'];
        $dir = project_profile_docs_dir($safe);
        @mkdir($dir, 0750, true);

        $created = [];
        $skipped = [];
        foreach (content_playbooks_catalog($prof) as $slug => $md) {
            $fp = $dir . '/' . $slug . '.md';
            if (is_file($fp) && !$overwrite) {
                $skipped[] = $slug;
                continue;
            }
            file_put_contents($fp, $md, LOCK_EX);
            $created[] = $slug;
        }
        return ['ok' => true, 'project_id' => $safe, 'created' => $created, 'skipped' => $skipped];
    }

    /**
     * 列出全部项目档案摘要
     *
     * @return list<array<string,mixed>>
     */
    function project_profile_list(): array {
        project_profiles_ensure();
        $raw = json_decode((string)@file_get_contents(project_profiles_index_file()), true);
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $id => $meta) {
            if (!is_array($meta)) continue;
            $full = project_profile_get((string)$id);
            if ($full !== null) {
                $out[] = [
                    'id'          => (string)$full['id'],
                    'name'        => (string)$full['name'],
                    'tagline'     => (string)($full['tagline'] ?? ''),
                    'domain'      => (string)($full['domain'] ?? ''),
                    'cms_driver'  => (string)($full['cms']['driver'] ?? 'openflow_local'),
                    'cms_ready'   => (($full['cms']['driver'] ?? '') === 'sanity')
                        ? (!empty($full['cms']['project_id']) && !empty($full['cms']['token']))
                        : true,
                    'languages'   => (array)($full['languages'] ?? ['zh']),
                    'docs_count'  => count(project_doc_list((string)$id)),
                    'updated_at'  => (string)($full['updated_at'] ?? ''),
                ];
            }
        }
        return $out;
    }

    /**
     * 读取指定项目的完整隔离配置（含独立 CMS / Analytics / Webhook 配置）
     *
     * @return array<string,mixed>|null
     */
    function project_profile_get(string $id): ?array {
        project_profiles_ensure();
        $safe = project_profile_safe_id($id);
        if ($safe === '') return null;
        $file = project_profile_config_file($safe);
        if (!is_file($file)) return null;
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * 新建一个完全隔离的项目档案
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,profile?:array<string,mixed>,error?:string}
     */
    function project_profile_create(array $in): array {
        project_profiles_ensure();
        $id = project_profile_safe_id((string)($in['id'] ?? $in['slug'] ?? ''));
        $name = trim((string)($in['name'] ?? ''));
        if ($id === '' || $name === '') {
            return ['ok' => false, 'error' => '需要合法的项目 ID（字母/数字/短横线）与名称'];
        }
        if (is_file(project_profile_config_file($id))) {
            return ['ok' => false, 'error' => '项目档案已存在: ' . $id];
        }

        $now = date('c');
        $driver = in_array((string)($in['cms_driver'] ?? 'openflow_local'), ['openflow_local', 'sanity'], true)
            ? (string)($in['cms_driver'] ?? 'openflow_local')
            : 'openflow_local';
        $langs = is_array($in['languages'] ?? null) && $in['languages']
            ? array_values(array_unique(array_map('strval', $in['languages'])))
            : ['zh', 'en'];

        $cfg = [
            'id'          => $id,
            'name'        => $name,
            'tagline'     => trim((string)($in['tagline'] ?? '')),
            'domain'      => rtrim(trim((string)($in['domain'] ?? '')), '/'),
            'languages'   => $langs,
            'cms'         => [
                'driver'      => $driver,
                'project_id'  => trim((string)($in['sanity_project_id'] ?? '')),
                'dataset'     => trim((string)($in['sanity_dataset'] ?? 'production')) ?: 'production',
                'api_version' => trim((string)($in['sanity_api_version'] ?? '2025-01-01')) ?: '2025-01-01',
                'token'       => trim((string)($in['sanity_token'] ?? '')),
                'doc_types'   => $driver === 'sanity' ? ['blog', 'news', 'compositePage'] : ['article'],
                'studio_url'  => trim((string)($in['studio_url'] ?? '')),
            ],
            'analytics'   => ['ga4_id' => '', 'gsc_site' => ''],
            'webhooks'    => ['notify_url' => '', 'secret' => ''],
            'brand_voice' => trim((string)($in['brand_voice'] ?? '')),
            'created_at'  => $now,
            'updated_at'  => $now,
        ];
        // V5：workspace 邀请开通时，项目档案同步携带租户 / 人群包 / 隔离边界元数据
        if (trim((string)($in['workspace_id'] ?? '')) !== '') {
            $cfg['workspace_id'] = trim((string)$in['workspace_id']);
        }
        if (trim((string)($in['persona_pack'] ?? '')) !== '') {
            $cfg['persona_pack'] = trim((string)$in['persona_pack']);
        }
        if (is_array($in['isolation'] ?? null)) {
            $cfg['isolation'] = $in['isolation'];
        }

        $dir = project_profile_dir($id);
        @mkdir($dir . '/docs', 0750, true);
        $cfgFile = project_profile_config_file($id);
        file_put_contents($cfgFile, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        @chmod($cfgFile, 0600);
        file_put_contents($dir . '/docs/overview.md', "# {$name} 项目档案\n\n- **域名**：{$cfg['domain']}\n- **CMS**：`{$driver}`\n", LOCK_EX);

        $idx = json_decode((string)@file_get_contents(project_profiles_index_file()), true);
        if (!is_array($idx)) $idx = [];
        $idx[$id] = ['id' => $id, 'name' => $name, 'tagline' => $cfg['tagline'], 'domain' => $cfg['domain'], 'cms_driver' => $driver, 'created_at' => $now];
        if (!empty($cfg['workspace_id'])) $idx[$id]['workspace_id'] = (string)$cfg['workspace_id'];
        if (!empty($cfg['persona_pack'])) $idx[$id]['persona_pack'] = (string)$cfg['persona_pack'];
        file_put_contents(project_profiles_index_file(), json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);

        return ['ok' => true, 'profile' => $cfg];
    }

    /**
     * 更新指定项目的隔离配置（留空密钥字段自动保留原值，绝不跨项目污染）
     *
     * @param array<string,mixed> $patch
     * @return array{ok:bool,profile?:array<string,mixed>,error?:string}
     */
    function project_profile_save(string $id, array $patch): array {
        $cur = project_profile_get($id);
        if ($cur === null) return ['ok' => false, 'error' => 'project_not_found'];
        $safe = (string)$cur['id'];

        foreach (['name', 'tagline', 'domain', 'brand_voice', 'workspace_id', 'persona_pack'] as $k) {
            if (array_key_exists($k, $patch)) $cur[$k] = trim((string)$patch[$k]);
        }
        if (is_array($patch['isolation'] ?? null)) $cur['isolation'] = $patch['isolation'];
        if (array_key_exists('languages', $patch)) {
            $langs = is_array($patch['languages'])
                ? $patch['languages']
                : array_filter(array_map('trim', explode(',', (string)$patch['languages'])));
            if ($langs) $cur['languages'] = array_values(array_unique(array_map('strval', $langs)));
        }
        if (is_array($patch['cms'] ?? null)) {
            $cms = is_array($cur['cms'] ?? null) ? $cur['cms'] : [];
            foreach ($patch['cms'] as $ck => $cv) {
                if ($ck === 'token' && trim((string)$cv) === '') continue; // 留空保原密钥
                if ($ck === 'doc_types' || $ck === 'forbidden_project_ids') {
                    $arr = is_array($cv) ? $cv : array_filter(array_map('trim', explode(',', (string)$cv)));
                    $cms[$ck] = array_values(array_unique(array_map('strval', $arr)));
                    continue;
                }
                $cms[$ck] = is_string($cv) ? trim($cv) : $cv;
            }
            $cur['cms'] = $cms;
        }
        if (is_array($patch['analytics'] ?? null)) {
            $cur['analytics'] = array_merge((array)($cur['analytics'] ?? []), $patch['analytics']);
        }
        if (is_array($patch['webhooks'] ?? null)) {
            $wh = (array)($cur['webhooks'] ?? []);
            foreach ($patch['webhooks'] as $wk => $wv) {
                if ($wk === 'secret' && trim((string)$wv) === '') continue;
                $wh[$wk] = is_string($wv) ? trim($wv) : $wv;
            }
            $cur['webhooks'] = $wh;
        }
        $cur['updated_at'] = date('c');

        $cfgFile = project_profile_config_file($safe);
        file_put_contents($cfgFile, json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        @chmod($cfgFile, 0600);

        $idx = json_decode((string)@file_get_contents(project_profiles_index_file()), true);
        if (is_array($idx) && isset($idx[$safe])) {
            $idx[$safe]['name'] = $cur['name'];
            $idx[$safe]['tagline'] = $cur['tagline'] ?? '';
            $idx[$safe]['domain'] = $cur['domain'] ?? '';
            $idx[$safe]['cms_driver'] = $cur['cms']['driver'] ?? 'openflow_local';
            file_put_contents(project_profiles_index_file(), json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        }

        return ['ok' => true, 'profile' => $cur];
    }

    /**
     * 读取当前全局活动项目 ID（优先级：显式参数 > Session > Cookie > 索引首个项目 > default）
     */
    function project_profile_active_id(?string $override = null): string {
        project_profiles_ensure();
        $cand = $override !== null ? $override : (string)($_SESSION['of_project_id'] ?? ($_COOKIE['of_project_id'] ?? ''));
        $safe = project_profile_safe_id($cand);
        if ($safe !== '' && is_file(project_profile_config_file($safe))) {
            return $safe;
        }
        $idx = json_decode((string)@file_get_contents(project_profiles_index_file()), true);
        if (is_array($idx)) {
            foreach (array_keys($idx) as $firstId) {
                $fid = project_profile_safe_id((string)$firstId);
                if ($fid !== '' && is_file(project_profile_config_file($fid))) return $fid;
            }
        }
        return 'default';
    }

    /**
     * 读取当前活动项目的完整隔离档案
     *
     * @return array<string,mixed>
     */
    function project_profile_active(?string $override = null): array {
        $id = project_profile_active_id($override);
        return project_profile_get($id) ?? project_profiles_defaults()['default'];
    }

    /**
     * 切换当前活动项目档案（写 Session + 1 年 Cookie）
     *
     * @return array{ok:bool,project_id?:string,profile?:array<string,mixed>,error?:string}
     */
    function project_profile_switch(string $id): array {
        $prof = project_profile_get($id);
        if ($prof === null) return ['ok' => false, 'error' => 'project_not_found'];
        $safe = (string)$prof['id'];
        $_SESSION['of_project_id'] = $safe;
        $_COOKIE['of_project_id'] = $safe;
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie('of_project_id', $safe, time() + 86400 * 365, '/', '', !empty($_SERVER['HTTPS']), false);
        }
        return ['ok' => true, 'project_id' => $safe, 'profile' => $prof];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 项目隔离文档库（DATA_DIR/profiles/{project_id}/docs/*.md）
    // ═══════════════════════════════════════════════════════════════════════

    /** @return list<array{slug:string,title:string,bytes:int,updated_at:string}> */
    function project_doc_list(string $projectId): array {
        $dir = project_profile_docs_dir($projectId);
        if (!is_dir($dir)) return [];
        $out = [];
        foreach (glob($dir . '/*.md') ?: [] as $fp) {
            $slug = basename($fp, '.md');
            $firstLine = '';
            $fh = @fopen($fp, 'rb');
            if ($fh) {
                $firstLine = trim((string)fgets($fh));
                fclose($fh);
            }
            $title = str_starts_with($firstLine, '#') ? trim(ltrim($firstLine, '#')) : $slug;
            $out[] = [
                'slug'       => $slug,
                'title'      => $title ?: $slug,
                'bytes'      => (int)@filesize($fp),
                'updated_at' => date('Y-m-d H:i:s', (int)@filemtime($fp)),
            ];
        }
        usort($out, fn(array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']));
        return $out;
    }

    /** @return array{slug:string,title:string,content:string,updated_at:string}|null */
    function project_doc_get(string $projectId, string $slug): ?array {
        $safeSlug = project_profile_safe_id($slug);
        if ($safeSlug === '') return null;
        $fp = project_profile_docs_dir($projectId) . '/' . $safeSlug . '.md';
        if (!is_file($fp)) return null;
        $content = (string)file_get_contents($fp);
        $first = trim((string)strtok($content, "\n"));
        $title = str_starts_with($first, '#') ? trim(ltrim($first, '#')) : $safeSlug;
        return [
            'slug'       => $safeSlug,
            'title'      => $title ?: $safeSlug,
            'content'    => $content,
            'updated_at' => date('Y-m-d H:i:s', (int)@filemtime($fp)),
        ];
    }

    /** @return array{ok:bool,slug?:string,error?:string} */
    function project_doc_save(string $projectId, string $slug, string $content): array {
        if (project_profile_get($projectId) === null) return ['ok' => false, 'error' => 'project_not_found'];
        $safeSlug = project_profile_safe_id($slug);
        if ($safeSlug === '') return ['ok' => false, 'error' => 'invalid_doc_slug'];
        $dir = project_profile_docs_dir($projectId);
        @mkdir($dir, 0750, true);
        file_put_contents($dir . '/' . $safeSlug . '.md', $content, LOCK_EX);
        return ['ok' => true, 'slug' => $safeSlug];
    }
}
