<?php
declare(strict_types=1);
/**
 * DevEnvironment — V4 本地全栈开发态（bin/of dev 与后台控制中心共用）
 *
 * 单命令计划 / 拉起本地 PHP Server + 隔离沙箱（OF_DATA_DIR / OF_UPLOAD_DIR）+ 演示数据 +
 * 可选 Docker Compose Profile（只拉起某一个外部 Flow 服务）+ 实时前端热重载。
 */

if (!function_exists('of_dev_root')) {
    function of_dev_root(): string
    {
        return dirname(__DIR__);
    }

    /** @return array<string,string> 可用 compose profile => 说明 */
    function of_dev_profiles(): array
    {
        $out = [];
        $compose = @file_get_contents(of_dev_root() . '/docker-compose.yml');
        if (is_string($compose) && preg_match_all('/profiles:\s*\[([^\]]+)\]/', $compose, $m)) {
            foreach ($m[1] as $line) {
                if (preg_match_all('/"([a-z0-9_-]+)"/i', $line, $names)) {
                    foreach ($names[1] as $name) {
                        $out[$name] = $out[$name] ?? ('Docker Compose profile · ' . $name);
                    }
                }
            }
        }
        foreach (['mflow', 'websflow', 'inflow', 'userloop', 'payflow', 'learnflow', 'flow-all'] as $p) {
            if (!isset($out[$p])) $out[$p] = 'Docker Compose profile · ' . $p;
        }
        ksort($out);
        return $out;
    }

    function of_dev_bin_exists(string $bin): bool
    {
        if ($bin === '' || !preg_match('/^[a-z0-9_.-]+$/i', $bin)) return false;
        if (!function_exists('exec')) return false;
        $out = [];
        $code = 1;
        @exec('command -v ' . $bin . ' 2>/dev/null', $out, $code);
        return $code === 0;
    }

    /** 解析命令行参数（支持 --k=v 与 --k v） */
    function of_dev_parse_args(array $tokens): array
    {
        $opts = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $tok = (string)$tokens[$i];
            if (!str_starts_with($tok, '--')) continue;
            $body = substr($tok, 2);
            if (str_contains($body, '=')) {
                [$k, $v] = explode('=', $body, 2);
                $opts[str_replace('-', '_', $k)] = $v;
            } else {
                $next = $tokens[$i + 1] ?? null;
                $key = str_replace('-', '_', $body);
                if ($next !== null && !str_starts_with((string)$next, '--')) {
                    $opts[$key] = (string)$next;
                    $i++;
                } else {
                    $opts[$key] = true;
                }
            }
        }
        return $opts;
    }

    /**
     * 生成完整本地开发计划（纯读，无副作用）
     *
     * @return array<string,mixed>
     */
    function of_dev_plan(array $opts = []): array
    {
        $root = of_dev_root();
        $errors = [];
        $host = trim((string)($opts['host'] ?? '127.0.0.1'));
        if ($host === '' || !preg_match('/^[A-Za-z0-9_.:-]+$/', $host)) {
            $errors[] = 'host 不合法';
            $host = '127.0.0.1';
        }
        $portRaw = $opts['port'] ?? 8080;
        $port = is_numeric($portRaw) ? (int)$portRaw : 8080;
        if ($port < 1 || $port > 65535) {
            $errors[] = 'port 需在 1–65535 之间';
            $port = 8080;
        }
        $sandboxOpt = trim((string)($opts['sandbox'] ?? '.of-dev'));
        if ($sandboxOpt === '') $sandboxOpt = '.of-dev';
        if (str_contains($sandboxOpt, '..')) {
            $errors[] = 'sandbox 路径不允许包含 ..';
            $sandboxOpt = '.of-dev';
        }
        $sandbox = str_starts_with($sandboxOpt, '/') ? rtrim($sandboxOpt, '/') : rtrim($root . '/' . ltrim($sandboxOpt, '/'), '/');
        $dataDir = $sandbox . '/data';
        $uploadDir = $sandbox . '/uploads';
        $url = 'http://' . $host . ':' . $port;
        $profiles = of_dev_profiles();
        $profile = trim((string)($opts['profile'] ?? ''));
        $profileValid = true;
        if ($profile !== '' && !isset($profiles[$profile])) {
            $profileValid = false;
            $errors[] = '未知 Docker Compose profile：' . $profile . '（可选：' . implode(' / ', array_keys($profiles)) . '）';
        }
        $withDocker = !empty($opts['with_docker']) || !empty($opts['docker']);
        $wantWatch = !array_key_exists('watch', $opts) || !empty($opts['watch']);
        if (!empty($opts['no_watch'])) $wantWatch = false;
        $dryRun = !empty($opts['dry_run']) || !empty($opts['check']);
        $serve = !$dryRun && empty($opts['no_serve']);

        $q = static fn(string $v): string => escapeshellarg($v);
        $envPrefix = 'OF_DATA_DIR=' . $q($dataDir) . ' OF_UPLOAD_DIR=' . $q($uploadDir) . ' OF_ENV=dev SITE_URL=' . $q($url);
        $serverCommand = $envPrefix . ' php -S ' . $q($host . ':' . $port) . ' -t ' . $q($root) . ' ' . $q($root . '/router.php');
        $seedCommand = $envPrefix . ' php ' . $q($root . '/bin/demo-data.php') . (!empty($opts['force']) ? ' --force' : '');
        $nodeModules = is_dir($root . '/node_modules');
        $watchEnabled = $wantWatch && $nodeModules && is_file($root . '/scripts/build.mjs');
        $watchCommand = $nodeModules
            ? 'node ' . $q($root . '/scripts/build.mjs') . ' --watch'
            : 'npm install && node scripts/build.mjs --watch';
        $dockerCommand = $profile !== '' ? 'docker compose --profile ' . $q($profile) . ' up -d' : '';

        $contractsOk = true;
        $contractErrors = [];
        if (function_exists('flow_pack_validate_all')) {
            $v = flow_pack_validate_all();
            $contractsOk = !empty($v['ok']);
            $contractErrors = (array)($v['errors'] ?? []);
        }
        $frontendOk = true;
        if (function_exists('flow_pack_frontend_sync_check')) {
            $fe = flow_pack_frontend_sync_check();
            $frontendOk = !empty($fe['ok']);
        }
        $phpVer = PHP_VERSION;
        $phpOk = version_compare($phpVer, '8.1.0', '>=');
        if (!$phpOk) $errors[] = '需要 PHP >= 8.1，当前 ' . $phpVer;
        if (!is_file($root . '/router.php')) $errors[] = 'router.php 不存在';
        if (!is_file($root . '/bin/demo-data.php')) $errors[] = 'bin/demo-data.php 不存在';
        if ($withDocker && $profile === '') $errors[] = '启用 --with-docker 时必须同时指定 --profile=<flow>';
        if ($withDocker && $profile !== '' && !of_dev_bin_exists('docker')) $errors[] = '未检测到 docker 命令，无法启用 --with-docker';

        $seeded = is_file($sandbox . '/.seeded');
        return [
            'ok'              => $errors === [],
            'dry_run'         => $dryRun,
            'serve'           => $serve,
            'host'            => $host,
            'port'            => $port,
            'url'             => $url,
            'admin_url'       => $url . '/console',
            'login_url'       => $url . '/login',
            'flow_center_url' => $url . '/flow-family',
            'sandbox'         => $sandbox,
            'sandbox_exists'  => is_dir($sandbox),
            'seeded'          => $seeded,
            'data_dir'        => $dataDir,
            'upload_dir'      => $uploadDir,
            'profile'         => $profile,
            'profile_valid'   => $profileValid,
            'profiles'        => $profiles,
            'with_docker'     => $withDocker,
            'docker_command'  => $dockerCommand,
            'docker_available'=> $withDocker ? of_dev_bin_exists('docker') : of_dev_bin_exists('docker'),
            'watch_enabled'   => $watchEnabled,
            'watch_command'   => $watchCommand,
            'server_command'  => $serverCommand,
            'seed_command'    => $seedCommand,
            'commands'        => [
                'seed'   => $seedCommand,
                'server' => $serverCommand,
                'watch'  => $watchCommand,
                'docker' => $dockerCommand,
            ],
            'checks'          => [
                'php'            => $phpOk,
                'php_version'    => $phpVer,
                'router'         => is_file($root . '/router.php'),
                'demo_script'    => is_file($root . '/bin/demo-data.php'),
                'node_modules'   => $nodeModules,
                'node'           => of_dev_bin_exists('node'),
                'docker'         => of_dev_bin_exists('docker'),
                'contracts_ok'   => $contractsOk,
                'frontend_ok'    => $frontendOk,
                'contract_errors'=> $contractErrors,
            ],
            'steps'           => [
                '1) 创建隔离沙箱（SQLite / JSON 全部落在 ' . $sandbox . '，不污染仓库 data/）',
                '2) 运行 bin/demo-data.php 预置演示数据（文章 / Skill / CDP 访客 / 资料）',
                '3) 启动 PHP Server：' . $url . '（后台 ' . $url . '/console）',
                $profile !== '' ? '4) 可选 Docker Compose：' . ($dockerCommand !== '' ? $dockerCommand : '未选择 profile') : '4) 可选 Docker Compose：传 --profile=<flow> --with-docker 拉起外部 Flow 服务',
                $watchEnabled ? '5) 前端热重载：node scripts/build.mjs --watch' : '5) 前端热重载：安装 node_modules 后自动启用（当前未安装或已关闭）',
            ],
            'errors'          => $errors,
        ];
    }

    /** 创建隔离沙箱目录与 dev 计划文件 */
    function of_dev_prepare(array $plan): array
    {
        $sandbox = (string)($plan['sandbox'] ?? '');
        if ($sandbox === '') return ['ok' => false, 'error' => '缺少 sandbox 路径'];
        foreach ([$sandbox, $sandbox . '/data', $sandbox . '/uploads'] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0755, true)) {
                return ['ok' => false, 'error' => '无法创建沙箱目录：' . $d];
            }
        }
        $ok = @file_put_contents(
            $sandbox . '/dev.json',
            json_encode([
                'created_at' => date('c'),
                'host'       => $plan['host'] ?? '127.0.0.1',
                'port'       => $plan['port'] ?? 8080,
                'url'        => $plan['url'] ?? '',
                'sandbox'    => $sandbox,
                'data_dir'   => $plan['data_dir'] ?? '',
                'upload_dir' => $plan['upload_dir'] ?? '',
                'profile'    => $plan['profile'] ?? '',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        ) !== false;
        return ['ok' => $ok, 'sandbox' => $sandbox, 'error' => $ok ? '' : '无法写入 dev.json'];
    }

    /** 在沙箱内执行演示数据预置（子进程隔离 OF_DATA_DIR） */
    function of_dev_seed(array $plan, bool $force = false): array
    {
        $sandbox = (string)($plan['sandbox'] ?? '');
        if ($sandbox === '') return ['ok' => false, 'error' => '缺少 sandbox 路径'];
        if (is_file($sandbox . '/.seeded') && !$force) {
            return ['ok' => true, 'skipped' => true, 'exit_code' => 0, 'output' => '演示数据已存在，跳过（--force 可重置）'];
        }
        $cmd = (string)($plan['seed_command'] ?? '');
        if ($force) $cmd .= ' --force';
        if ($cmd === '') return ['ok' => false, 'error' => '缺少 seed_command'];
        $root = of_dev_root();
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($cmd, $descriptors, $pipes, $root);
        if (!is_resource($proc)) return ['ok' => false, 'error' => '无法启动 demo-data.php'];
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $output = trim((string)$stdout . ((string)$stderr !== '' ? "\n" . (string)$stderr : ''));
        if ($code === 0) {
            @file_put_contents($sandbox . '/.seeded', date('c') . "\n");
        }
        return [
            'ok'        => $code === 0,
            'skipped'   => false,
            'exit_code' => $code,
            'output'    => $output,
            'error'     => $code === 0 ? '' : ('demo-data.php 退出码 ' . $code),
        ];
    }
}
