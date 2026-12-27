<?php
declare(strict_types=1);
/**
 * V5 5 条 E2E Golden Journey 测试公共辅助
 * 每个 persona_*_e2e_test.php 在独立临时数据目录里：邀请开码 → 兑换开通隔离 workspace → 真实无人值守跑通该人群包闭环。
 */

if (!function_exists('e2e_ok')) {
    function e2e_ok(bool $cond, string $label): void
    {
        $GLOBALS['e2e_pass'] = (int)($GLOBALS['e2e_pass'] ?? 0) + ($cond ? 1 : 0);
        $GLOBALS['e2e_fail'] = (int)($GLOBALS['e2e_fail'] ?? 0) + ($cond ? 0 : 1);
        echo ($cond ? '  [PASS] ' : '  [FAIL] ') . $label . "\n";
    }

    function e2e_rrmdir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f instanceof SplFileInfo) {
                if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname());
                else @unlink($f->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * 启动主进程测试环境（临时数据目录 + config + V5 库）
     *
     * @return array{tmp:string,data:string,upload:string,root:string}
     */
    function e2e_boot(string $tag): array
    {
        $root = dirname(__DIR__);
        $tmp = sys_get_temp_dir() . '/of_e2e_' . $tag . '_' . bin2hex(random_bytes(4));
        $data = $tmp . '/data';
        $upload = $tmp . '/uploads';
        @mkdir($data, 0755, true);
        @mkdir($upload, 0755, true);
        putenv('OF_DATA_DIR=' . $data);
        putenv('OF_UPLOAD_DIR=' . $upload);
        unset($_SERVER['OF_ENV']);
        $_SERVER['HTTP_HOST'] = 'example.test';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['REQUEST_URI'] = '/studio';
        require_once $root . '/admin/config.php';
        restore_exception_handler();
        require_once $root . '/lib/InviteWorkspace.php';
        require_once $root . '/lib/PersonaPacks.php';
        require_once $root . '/lib/WorkspaceTenancy.php';
        require_once $root . '/lib/LaunchTelemetry.php';
        return ['tmp' => $tmp, 'data' => $data, 'upload' => $upload, 'root' => $root];
    }

    /**
     * 走真实邀请链路：生成邀请码 → 兑换 → 隔离工作空间 + 演示数据 + 首条 telemetry
     *
     * @return array<string,mixed>
     */
    function e2e_open_workspace(string $packId, string $email, string $ownerName, string $workspaceName): array
    {
        $inv = invite_create([
            'persona_pack' => $packId,
            'label'        => 'E2E ' . $packId,
            'email'        => $email,
            'max_uses'     => 1,
            'expires_days' => 14,
            'created_by'   => 'e2e',
        ]);
        $code = (string)($inv['invite']['code'] ?? '');
        $red = invite_redeem($code, [
            'name'           => $ownerName,
            'email'          => $email,
            'password'       => 'Passw0rd!',
            'workspace_name' => $workspaceName,
        ]);
        $ws = is_array($red['workspace'] ?? null) ? $red['workspace'] : [];
        return [
            'invite' => $inv,
            'code'   => $code,
            'redeem' => $red,
            'ws'     => $ws,
            'ws_id'  => (string)($ws['id'] ?? ''),
            'token'  => (string)($red['access_token'] ?? ''),
            'tenant' => workspace_tenant_dir((string)($ws['id'] ?? '')),
        ];
    }

    /**
     * 以真实工作空间会话（独立进程 + session 文件）执行一段业务代码，返回 JSON 结果。
     * 子进程启动时 admin/config.php 会按 of_workspace_id + token 把 DATA_DIR 切到 tenant。
     *
     * 代码里可用变量：$root, $wsId, $result（数组，自增填写）
     *
     * @param array<string,string> $extraEnv
     * @return array<string,mixed>
     */
    function e2e_ws_exec(string $root, string $dataDir, string $uploadDir, string $wsId, string $token, string $ownerUsername, string $ownerName, string $body, array $extraEnv = []): array
    {
        $script = sys_get_temp_dir() . '/of-e2e-ws-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
        $header = "<?php\ndeclare(strict_types=1);\n"
            . "\$sessDir = sys_get_temp_dir() . '/of-e2e-sess-' . getmypid() . '-' . bin2hex(random_bytes(4));\n"
            . "@mkdir(\$sessDir, 0700, true);\n"
            . "ini_set('session.save_path', \$sessDir);\n"
            . "\$sid = 'ofe2e' . bin2hex(random_bytes(6));\n"
            . "\$_COOKIE['PHPSESSID'] = \$sid;\n"
            . "\$__sess = '';\n"
            . "foreach ([\n"
            . "  'admin_login' => true,\n"
            . "  'admin_user' => " . var_export($ownerUsername, true) . ",\n"
            . "  'admin_role' => 'admin',\n"
            . "  'admin_name' => " . var_export($ownerName, true) . ",\n"
            . "  'of_workspace_id' => " . var_export($wsId, true) . ",\n"
            . "  'of_workspace_token' => " . var_export($token, true) . ",\n"
            . "] as \$__k => \$__v) { \$__sess .= \$__k . '|' . serialize(\$__v); }\n"
            . "file_put_contents(\$sessDir . '/sess_' . \$sid, \$__sess);\n"
            . "register_shutdown_function(static function () use (\$sessDir): void { foreach (glob(\$sessDir . '/*') ?: [] as \$__f) @unlink(\$__f); @rmdir(\$sessDir); });\n"
            . "\$_SERVER['HTTP_HOST'] = 'localhost';\n"
            . "\$_SERVER['REQUEST_METHOD'] = 'GET';\n"
            . "\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';\n"
            . "\$_SERVER['REQUEST_URI'] = '/studio';\n"
            . "require_once " . var_export($root . '/admin/config.php', true) . ";\n"
            . "restore_exception_handler();\n"
            . "\$root = " . var_export($root, true) . ";\n"
            . "\$wsId = " . var_export($wsId, true) . ";\n"
            . "\$result = [\n"
            . "  'DATA_DIR' => DATA_DIR,\n"
            . "  'UPLOAD_DIR' => UPLOAD_DIR,\n"
            . "  'OF_WORKSPACE_ID' => defined('OF_WORKSPACE_ID') ? OF_WORKSPACE_ID : '',\n"
            . "];\n"
            . "try {\n";
        $footer = "\n} catch (\\Throwable \$__e) {\n"
            . "  echo \"\\n__OF_E2E_EXCEPTION__\" . get_class(\$__e) . ': ' . \$__e->getMessage() . ' @ ' . \$__e->getFile() . ':' . \$__e->getLine() . \"\\n\";\n"
            . "  exit(2);\n"
            . "}\n"
            . "echo \"\\n__OF_E2E_JSON__\" . json_encode(\$result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . \"\\n\";\n";
        file_put_contents($script, $header . $body . $footer);

        $env = getenv();
        if (!is_array($env)) $env = [];
        $env['OF_DATA_DIR'] = $dataDir;
        $env['OF_UPLOAD_DIR'] = $uploadDir;
        unset($env['OF_MULTI_TENANT'], $env['OF_TENANT_ROOT']);
        foreach ($extraEnv as $k => $v) $env[$k] = $v;

        $descr = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, $script], $descr, $pipes, $root, $env);
        $out = '';
        $err = '';
        if (is_resource($proc)) {
            $out = (string)stream_get_contents($pipes[1]);
            $err = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
        } else {
            $code = -1;
        }
        @unlink($script);

        $pos = strrpos($out, '__OF_E2E_JSON__');
        if ($pos === false) {
            throw new RuntimeException('workspace child failed (code ' . $code . '): ' . trim($out . "\n" . $err . "\n" . $code));
        }
        $json = substr($out, $pos + strlen('__OF_E2E_JSON__'));
        $decoded = json_decode(trim($json), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('workspace child returned invalid JSON: ' . $json . ' / ' . $err);
        }
        return $decoded;
    }

    function e2e_finish(string $tmpDir): void
    {
        $pass = (int)($GLOBALS['e2e_pass'] ?? 0);
        $fail = (int)($GLOBALS['e2e_fail'] ?? 0);
        e2e_rrmdir($tmpDir);
        echo "\nPassed: {$pass}, Failed: {$fail}\n";
        exit($fail > 0 ? 1 : 0);
    }
}
