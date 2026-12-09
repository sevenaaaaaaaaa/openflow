<?php
declare(strict_types=1);
/**
 * PluginScaffolder — Platform v3 多语言插件脚手架与清单校验器
 *
 * 供 `bin/of plugin new` / `bin/of plugin validate` 与自动化测试复用：
 *  - 支持生成 php-inproc / client / service (python|ts) 四种标准 v3 骨架
 *  - 支持按 RFC-003 规范校验 openflow-plugin.json (v3) 与兼容校验 plugin.json (v2)
 */

require_once __DIR__ . '/PluginSystem.php';
require_once __DIR__ . '/CapabilityProvider.php';

class PluginScaffolder
{
    private const VALID_RUNTIMES   = ['service', 'client', 'php-inproc'];
    private const VALID_CATEGORIES = ['core_module', 'flow', 'studio', 'community'];
    private const VALID_AREAS      = ['', 'touch', 'insight', 'personalize', 'sales', 'studio', 'system'];
    private const KNOWN_PERMS      = [
        'hooks', 'config', 'log', 'data.read', 'data.write', 'http', 'cdp',
        'email', 'notify', 'schedule', 'api', 'menu', 'page', 'slot', 'asset',
        'block', 'cli', 'mcp', 'events.pub', 'events.sub', 'ai.proxy',
    ];

    /**
     * 生成 Platform v3 插件骨架目录。
     *
     * @param string $pluginId 插件 ID（^[a-z][a-z0-9_-]{1,62}$）
     * @param array{runtime?:string,lang?:string,area?:string,name?:string,author?:string,base_dir?:string} $opts
     * @return array{ok:bool,id?:string,runtime?:string,lang?:string,dir?:string,files?:list<string>,error?:string}
     */
    public static function scaffold(string $pluginId, array $opts = []): array
    {
        $pid = strtolower(trim($pluginId));
        if (!preg_match('/^[a-z][a-z0-9_-]{1,62}$/', $pid)) {
            return ['ok' => false, 'error' => '非法插件 ID（需以小写字母开头，仅含小写字母/数字/-/_，长度 2–63）'];
        }

        $lang = strtolower(trim((string)($opts['lang'] ?? '')));
        $runtime = strtolower(trim((string)($opts['runtime'] ?? '')));
        if ($runtime === '') {
            $runtime = in_array($lang, ['python', 'py', 'ts', 'typescript', 'node'], true) ? 'service' : 'php-inproc';
        }
        if (!in_array($runtime, self::VALID_RUNTIMES, true)) {
            return ['ok' => false, 'error' => '不支持的 runtime：' . $runtime . '（可选：service / client / php-inproc）'];
        }

        if ($runtime === 'service') {
            if ($lang === '' || $lang === 'py') {
                $lang = 'python';
            } elseif (in_array($lang, ['typescript', 'node', 'js'], true)) {
                $lang = 'ts';
            }
            if (!in_array($lang, ['python', 'ts'], true)) {
                return ['ok' => false, 'error' => 'service 运行时目前内置模板支持 --lang=python 或 --lang=ts'];
            }
        } else {
            $lang = 'php';
        }

        $area = strtolower(trim((string)($opts['area'] ?? ($runtime === 'client' ? 'studio' : 'insight'))));
        if (!in_array($area, self::VALID_AREAS, true)) {
            return ['ok' => false, 'error' => '无效的 mount.area：' . $area];
        }

        $baseDir = rtrim((string)($opts['base_dir'] ?? (dirname(__DIR__) . '/plugins')), '/');
        $targetDir = $baseDir . '/' . $pid;
        if (is_dir($targetDir)) {
            return ['ok' => false, 'error' => "插件目录已存在：{$targetDir}"];
        }
        if (!@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            return ['ok' => false, 'error' => "无法创建目录：{$targetDir}"];
        }

        $displayName = trim((string)($opts['name'] ?? ''));
        if ($displayName === '') {
            $displayName = ucwords(str_replace(['-', '_'], ' ', $pid));
        }
        $author = trim((string)($opts['author'] ?? 'Your Name')) ?: 'Your Name';
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $pid)));
        $sdkRoot = dirname(__DIR__) . '/sdk';
        $files = [];

        if ($runtime === 'service' && $lang === 'python') {
            $manifest = [
                'schema_version'     => 3,
                'id'                 => $pid,
                'name'               => $displayName,
                'version'            => '0.1.0',
                'author'             => $author,
                'license'            => 'MIT',
                'description'        => "{$displayName} — OpenFlow Platform v3 Python Service 插件",
                'category'           => 'community',
                'runtime'            => 'service',
                'enabled_by_default' => false,
                'mount'              => [
                    'area'  => $area,
                    'group' => '生态扩展',
                    'label' => $displayName,
                    'badge' => 'Service',
                    'sort'  => 80,
                    'subs'  => [
                        ['id' => 'console', 'label' => '控制台', 'ui' => 'embedded', 'path' => "/svc/{$pid}/"],
                    ],
                ],
                'service'            => [
                    'health'           => '/api/health',
                    'default_upstream' => 'http://127.0.0.1:8710',
                    'compose_profile'  => $pid,
                    'auth_mode'        => 'forward_auth',
                ],
                'events'             => [
                    'subscribes'   => ['commerce.order.paid'],
                    'publishes'    => [],
                    'webhook_path' => '/api/openflow/events',
                ],
                'permissions'        => ['menu', 'page', 'events.sub', 'api'],
            ];
            self::writeJson($targetDir . '/openflow-plugin.json', $manifest);
            $files[] = 'openflow-plugin.json';

            $sdkSrc = (string)@file_get_contents($sdkRoot . '/python/openflow_sdk.py');
            file_put_contents($targetDir . '/openflow_sdk.py', $sdkSrc);
            $files[] = 'openflow_sdk.py';

            $srvSrc = (string)@file_get_contents($sdkRoot . '/python/template_service/server.py');
            $srvSrc = str_replace('hello-python-service', $pid, $srvSrc);
            $srvSrc = str_replace('Hello Python Service', $displayName, $srvSrc);
            file_put_contents($targetDir . '/server.py', $srvSrc);
            $files[] = 'server.py';

            $dockerfile = "FROM python:3.12-slim\nWORKDIR /app\nCOPY openflow_sdk.py server.py /app/\nENV PORT=8710\nEXPOSE 8710\nCMD [\"python3\", \"/app/server.py\"]\n";
            file_put_contents($targetDir . '/Dockerfile', $dockerfile);
            $files[] = 'Dockerfile';
        } elseif ($runtime === 'service' && $lang === 'ts') {
            $manifest = [
                'schema_version'     => 3,
                'id'                 => $pid,
                'name'               => $displayName,
                'version'            => '0.1.0',
                'author'             => $author,
                'license'            => 'MIT',
                'description'        => "{$displayName} — OpenFlow Platform v3 TypeScript Service 插件",
                'category'           => 'community',
                'runtime'            => 'service',
                'enabled_by_default' => false,
                'mount'              => [
                    'area'  => $area,
                    'group' => '生态扩展',
                    'label' => $displayName,
                    'badge' => 'Service',
                    'sort'  => 85,
                    'subs'  => [
                        ['id' => 'console', 'label' => '控制台', 'ui' => 'embedded', 'path' => "/svc/{$pid}/"],
                    ],
                ],
                'service'            => [
                    'health'           => '/api/health',
                    'default_upstream' => 'http://127.0.0.1:8720',
                    'compose_profile'  => $pid,
                    'auth_mode'        => 'forward_auth',
                ],
                'events'             => [
                    'subscribes'   => ['landing.form.submitted'],
                    'publishes'    => [],
                    'webhook_path' => '/api/openflow/events',
                ],
                'permissions'        => ['menu', 'page', 'events.sub', 'api'],
            ];
            self::writeJson($targetDir . '/openflow-plugin.json', $manifest);
            $files[] = 'openflow-plugin.json';

            $sdkSrc = (string)@file_get_contents($sdkRoot . '/typescript/openflow-sdk.ts');
            file_put_contents($targetDir . '/openflow-sdk.ts', $sdkSrc);
            $files[] = 'openflow-sdk.ts';

            $srvSrc = (string)@file_get_contents($sdkRoot . '/typescript/template-service/server.ts');
            $srvSrc = str_replace("'../openflow-sdk.ts'", "'./openflow-sdk.ts'", $srvSrc);
            $srvSrc = str_replace('hello-ts-service', $pid, $srvSrc);
            $srvSrc = str_replace('Hello TypeScript Service', $displayName, $srvSrc);
            file_put_contents($targetDir . '/server.ts', $srvSrc);
            $files[] = 'server.ts';

            $pkg = [
                'name'    => 'openflow-plugin-' . $pid,
                'version' => '0.1.0',
                'private' => true,
                'type'    => 'module',
                'engines' => ['node' => '>=22.18.0'],
                'scripts' => ['start' => 'node server.ts'],
            ];
            self::writeJson($targetDir . '/package.json', $pkg);
            $files[] = 'package.json';

            $dockerfile = "FROM node:22-alpine\nWORKDIR /app\nCOPY openflow-sdk.ts server.ts package.json /app/\nENV PORT=8720\nEXPOSE 8720\nCMD [\"node\", \"/app/server.ts\"]\n";
            file_put_contents($targetDir . '/Dockerfile', $dockerfile);
            $files[] = 'Dockerfile';
        } elseif ($runtime === 'client') {
            $scheme = preg_replace('/[^a-z0-9]/', '', $pid) ?: 'ofclient';
            $manifest = [
                'schema_version'     => 3,
                'id'                 => $pid,
                'name'               => $displayName,
                'version'            => '0.1.0',
                'author'             => $author,
                'license'            => 'MIT',
                'description'        => "{$displayName} — OpenFlow Platform v3 桌面/浏览器连接器",
                'category'           => 'studio',
                'runtime'            => 'client',
                'enabled_by_default' => false,
                'mount'              => [
                    'area'  => $area,
                    'group' => '桌面连接器',
                    'label' => $displayName,
                    'badge' => 'Studio',
                    'sort'  => 95,
                ],
                'client'             => [
                    'scheme' => $scheme,
                    'scopes' => ['item.write', 'status.read'],
                ],
                'events'             => [
                    'publishes' => ['connector.item.synced'],
                ],
                'permissions'        => ['config', 'log', 'api', 'menu', 'page', 'events.pub'],
            ];
            self::writeJson($targetDir . '/openflow-plugin.json', $manifest);
            $files[] = 'openflow-plugin.json';

            $phpSrc = (string)@file_get_contents($sdkRoot . '/php/template-client/plugin.php');
            $phpSrc = str_replace('HelloClientConnector', $studly, $phpSrc);
            $phpSrc = str_replace('hello-client-connector', $pid, $phpSrc);
            $phpSrc = str_replace("const URI_SCHEME = 'myclient';", "const URI_SCHEME = '{$scheme}';", $phpSrc);
            $phpSrc = str_replace('Client 连接器示例', $displayName, $phpSrc);
            $phpSrc = str_replace('Hello Client Connector', $displayName, $phpSrc);
            file_put_contents($targetDir . '/plugin.php', $phpSrc);
            $files[] = 'plugin.php';
        } else {
            // php-inproc
            $toolPrefix = preg_replace('/[^a-z0-9_]/', '_', $pid);
            $manifest = [
                'schema_version'     => 3,
                'id'                 => $pid,
                'name'               => $displayName,
                'version'            => '0.1.0',
                'author'             => $author,
                'license'            => 'MIT',
                'description'        => "{$displayName} — OpenFlow Platform v3 同进程 PHP 插件",
                'category'           => 'community',
                'runtime'            => 'php-inproc',
                'enabled_by_default' => false,
                'mount'              => [
                    'area'  => $area,
                    'group' => '生态扩展',
                    'label' => $displayName,
                    'badge' => 'PHP',
                    'sort'  => 90,
                ],
                'events'             => [
                    'subscribes' => ['content.draft.created'],
                    'publishes'  => ['hello.ping.sent'],
                ],
                'permissions'        => ['hooks', 'config', 'log', 'api', 'menu', 'page', 'events.pub', 'events.sub', 'mcp'],
            ];
            self::writeJson($targetDir . '/openflow-plugin.json', $manifest);
            $files[] = 'openflow-plugin.json';

            $phpSrc = (string)@file_get_contents($sdkRoot . '/php/template-inproc/plugin.php');
            $phpSrc = str_replace('HelloPhpInproc', $studly, $phpSrc);
            $phpSrc = str_replace('hello-php-inproc', $pid, $phpSrc);
            $phpSrc = str_replace('hello_inproc_notes', $toolPrefix . '_notes', $phpSrc);
            $phpSrc = str_replace('PHP 同进程示例', $displayName, $phpSrc);
            $phpSrc = str_replace('Hello PHP Inproc', $displayName, $phpSrc);
            $phpSrc = str_replace("'area'  => 'insight'", "'area'  => '{$area}'", $phpSrc);
            file_put_contents($targetDir . '/plugin.php', $phpSrc);
            $files[] = 'plugin.php';
        }

        return [
            'ok'      => true,
            'id'      => $pid,
            'runtime' => $runtime,
            'lang'    => $lang,
            'dir'     => $targetDir,
            'files'   => $files,
        ];
    }

    /**
     * 校验插件目录与清单是否符合 Platform v3 规范（同时兼容校验 v2 plugin.json）。
     *
     * @return array{ok:bool,schema_version:int,id:string,runtime:string,manifest:string,errors:list<string>,warnings:list<string>}
     */
    public static function validate(string $path): array
    {
        $errors = [];
        $warnings = [];
        $dir = is_file($path) ? dirname($path) : rtrim($path, '/');

        if (!is_dir($dir)) {
            return [
                'ok' => false, 'schema_version' => 0, 'id' => '', 'runtime' => '',
                'manifest' => '', 'errors' => ["插件目录不存在：{$dir}"], 'warnings' => [],
            ];
        }

        $v3 = $dir . '/openflow-plugin.json';
        $v2 = $dir . '/plugin.json';
        $manifestFile = is_file($v3) ? $v3 : (is_file($v2) ? $v2 : '');
        if ($manifestFile === '') {
            return [
                'ok' => false, 'schema_version' => 0, 'id' => '', 'runtime' => '',
                'manifest' => '', 'errors' => ['未找到 openflow-plugin.json 或 plugin.json'], 'warnings' => [],
            ];
        }

        $raw = (string)file_get_contents($manifestFile);
        $meta = json_decode($raw, true);
        if (!is_array($meta)) {
            return [
                'ok' => false, 'schema_version' => 0, 'id' => '', 'runtime' => '',
                'manifest' => basename($manifestFile), 'errors' => ['清单不是合法 JSON 对象'], 'warnings' => [],
            ];
        }

        $isV3 = basename($manifestFile) === 'openflow-plugin.json' || (int)($meta['schema_version'] ?? 0) === 3;
        $schemaVer = $isV3 ? (int)($meta['schema_version'] ?? 0) : 2;
        $id = (string)($meta['id'] ?? '');
        $runtime = strtolower(trim((string)($meta['runtime'] ?? 'php-inproc')));

        if ($isV3 && $schemaVer !== 3) {
            $errors[] = 'openflow-plugin.json 必须声明整数 "schema_version": 3';
        }
        if ($id === '' || !preg_match('/^[a-z][a-z0-9_-]{1,62}$/', $id)) {
            $errors[] = '字段 id 不合法（需匹配 ^[a-z][a-z0-9_-]{1,62}$）';
        } elseif (basename($dir) !== $id) {
            $errors[] = "清单 id「{$id}」与目录名「" . basename($dir) . "」不一致";
        }
        if (trim((string)($meta['name'] ?? '')) === '') {
            $errors[] = '缺少非空字段 name';
        }
        $version = (string)($meta['version'] ?? '');
        if ($version === '' || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+([+-][0-9A-Za-z.-]+)?$/', $version)) {
            $errors[] = "字段 version「{$version}」不符合 SemVer 规范（如 1.0.0）";
        }

        if (!in_array($runtime, self::VALID_RUNTIMES, true)) {
            $errors[] = "字段 runtime「{$runtime}」非法（仅允许 service / client / php-inproc）";
        }

        $category = strtolower(trim((string)($meta['category'] ?? 'community')));
        if (!in_array($category, self::VALID_CATEGORIES, true)) {
            $errors[] = "字段 category「{$category}」非法（仅允许 core_module / flow / studio / community）";
        }

        // Permissions 校验
        if ($isV3) {
            if (!isset($meta['permissions']) || !is_array($meta['permissions']) || $meta['permissions'] === []) {
                $errors[] = 'Platform v3 清单必须显式声明非空 permissions 数组';
            } else {
                foreach ($meta['permissions'] as $perm) {
                    $p = strtolower(trim((string)$perm));
                    if (!in_array($p, self::KNOWN_PERMS, true)) {
                        $errors[] = "未知权限声明：{$p}";
                    }
                }
            }
        }

        // Mount 区域与子页路径校验（拦截 /p/ 前缀与 ProDeck 撞车）
        if (isset($meta['mount'])) {
            if (!is_array($meta['mount'])) {
                $errors[] = '字段 mount 必须是 JSON 对象';
            } else {
                $area = strtolower(trim((string)($meta['mount']['area'] ?? '')));
                if (!in_array($area, self::VALID_AREAS, true)) {
                    $errors[] = "mount.area「{$area}」非法";
                }
                foreach ((array)($meta['mount']['subs'] ?? []) as $sub) {
                    if (!is_array($sub)) continue;
                    $subPath = (string)($sub['path'] ?? '');
                    if ($subPath !== '' && preg_match('#^/p/#', $subPath)) {
                        $errors[] = "mount.subs 路径「{$subPath}」使用了已禁用的 /p/ 前缀（与 ProDeck 项目空间冲突），请改用 /svc/{$id}/";
                    }
                }
            }
        }

        // 运行时特定契约校验
        if ($runtime === 'php-inproc') {
            $entry = $dir . '/plugin.php';
            if (!is_file($entry)) {
                $errors[] = 'runtime=php-inproc 必须包含入口文件 plugin.php';
            } else {
                $code = (string)file_get_contents($entry);
                if (!str_contains($code, 'declare(strict_types=1)')) {
                    $warnings[] = '建议在 plugin.php 顶部添加 declare(strict_types=1);';
                }
            }
        } elseif ($runtime === 'service') {
            $svc = $meta['service'] ?? null;
            if (!is_array($svc)) {
                $errors[] = 'runtime=service 必须声明 service 对象（含 health 与 default_upstream）';
            } else {
                $health = (string)($svc['health'] ?? '');
                $upstream = (string)($svc['default_upstream'] ?? '');
                if ($health === '' || !str_starts_with($health, '/')) {
                    $errors[] = 'service.health 必须是以 / 开头的路径（如 /api/health）';
                }
                if ($upstream === '' || !preg_match('#^https?://#i', $upstream)) {
                    $errors[] = 'service.default_upstream 必须是 http:// 或 https:// 地址';
                }
            }
        }

        // CapabilityProvider 能力槽校验
        if (isset($meta['provides'])) {
            if (!is_array($meta['provides'])) {
                $errors[] = '字段 provides 必须是数组';
            } else {
                foreach ($meta['provides'] as $slot) {
                    $s = (string)$slot;
                    if (!isset(CapabilityProvider::SLOTS[$s])) {
                        $errors[] = "provides 声明了未知的能力槽：{$s}";
                    }
                }
            }
        }

        if ($category === 'community' && !empty($meta['enabled_by_default'])) {
            $warnings[] = '社区/第三方插件建议将 enabled_by_default 设为 false（安装后由管理员手动启用）';
        }

        return [
            'ok'             => $errors === [],
            'schema_version' => $schemaVer,
            'id'             => $id,
            'runtime'        => $runtime,
            'manifest'       => basename($manifestFile),
            'errors'         => $errors,
            'warnings'       => $warnings,
        ];
    }

    /**
     * 将旧版 v2 `plugin.json` 平滑升级为 Platform v3 `openflow-plugin.json`（不删除旧文件，便于回滚）。
     *
     * @return array{ok:bool,dry_run:bool,id?:string,target?:string,manifest?:array<string,mixed>,validation?:array<string,mixed>,error?:string}
     */
    public static function migrateV2ToV3(string $pluginDir, bool $dryRun = false): array
    {
        $dir = is_file($pluginDir) ? dirname($pluginDir) : rtrim($pluginDir, '/');
        if (!is_dir($dir)) {
            return ['ok' => false, 'dry_run' => $dryRun, 'error' => "插件目录不存在：{$dir}"];
        }
        $v3File = $dir . '/openflow-plugin.json';
        if (is_file($v3File)) {
            $val = self::validate($dir);
            return [
                'ok'         => $val['ok'],
                'dry_run'    => $dryRun,
                'id'         => $val['id'],
                'target'     => $v3File,
                'validation' => $val,
                'error'      => $val['ok'] ? '已是 v3 清单（openflow-plugin.json 已存在）' : implode('；', $val['errors']),
            ];
        }
        $v2File = $dir . '/plugin.json';
        if (!is_file($v2File)) {
            return ['ok' => false, 'dry_run' => $dryRun, 'error' => "未找到可迁移的 plugin.json：{$dir}"];
        }
        $raw = json_decode((string)file_get_contents($v2File), true);
        if (!is_array($raw)) {
            return ['ok' => false, 'dry_run' => $dryRun, 'error' => 'plugin.json 不是合法 JSON 对象'];
        }

        $id = strtolower(trim((string)($raw['id'] ?? basename($dir))));
        $version = trim((string)($raw['version'] ?? '1.0.0'));
        if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+/', $version)) {
            $version = '1.0.0';
        }
        $perms = [];
        if (isset($raw['permissions']) && is_array($raw['permissions'])) {
            foreach ($raw['permissions'] as $p) {
                $p = strtolower(trim((string)$p));
                if (in_array($p, self::KNOWN_PERMS, true)) {
                    $perms[] = $p;
                }
            }
        }
        if ($perms === []) {
            // 扫描 plugin.php 启发式补齐最小必需权限（保持零破坏）
            $code = is_file($dir . '/plugin.php') ? (string)file_get_contents($dir . '/plugin.php') : '';
            $perms = ['hooks', 'config', 'log'];
            if (str_contains($code, 'register_api')) $perms[] = 'api';
            if (str_contains($code, 'register_admin_menu')) $perms[] = 'menu';
            if (str_contains($code, 'register_admin_page')) $perms[] = 'page';
            if (str_contains($code, 'register_front_slot') || str_contains($code, 'register_slot')) $perms[] = 'slot';
            if (str_contains($code, 'register_mcp_tool')) $perms[] = 'mcp';
            if (str_contains($code, 'EventBus::publish')) $perms[] = 'events.pub';
            if (str_contains($code, 'EventBus::subscribe')) $perms[] = 'events.sub';
        }
        $perms = array_values(array_unique($perms));

        $v3 = [
            'schema_version'     => 3,
            'id'                 => $id,
            'name'               => trim((string)($raw['name'] ?? ucwords(str_replace(['-', '_'], ' ', $id)))),
            'version'            => $version,
            'author'             => (string)($raw['author'] ?? 'OpenFlow Community'),
            'license'            => (string)($raw['license'] ?? 'MIT'),
            'description'        => (string)($raw['description'] ?? ''),
            'category'           => in_array((string)($raw['category'] ?? ''), self::VALID_CATEGORIES, true) ? (string)$raw['category'] : 'community',
            'runtime'            => in_array((string)($raw['runtime'] ?? ''), self::VALID_RUNTIMES, true) ? (string)$raw['runtime'] : 'php-inproc',
            'enabled_by_default' => (bool)($raw['enabled_by_default'] ?? false),
            'permissions'        => $perms,
            'migrated_from_v2'   => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        if (!empty($raw['deprecated'])) {
            $v3['deprecated'] = true;
            if (!empty($raw['deprecated_message'])) {
                $v3['deprecated_message'] = (string)$raw['deprecated_message'];
            }
        }
        if (isset($raw['mount']) && is_array($raw['mount'])) {
            $v3['mount'] = $raw['mount'];
        }
        if (isset($raw['provides']) && is_array($raw['provides'])) {
            $v3['provides'] = $raw['provides'];
        }

        if (!$dryRun) {
            self::writeJson($v3File, $v3);
        }
        $validation = $dryRun ? ['ok' => true, 'errors' => [], 'warnings' => []] : self::validate($dir);

        return [
            'ok'         => (bool)$validation['ok'],
            'dry_run'    => $dryRun,
            'id'         => $id,
            'target'     => $v3File,
            'manifest'   => $v3,
            'validation' => $validation,
        ];
    }

    /** @param array<string,mixed> $data */
    private static function writeJson(string $file, array $data): void
    {
        file_put_contents(
            $file,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }
}
