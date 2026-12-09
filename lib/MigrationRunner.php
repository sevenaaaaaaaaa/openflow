<?php
declare(strict_types=1);
/**
 * MigrationRunner — Platform v3 版本化幂等数据库迁移器（解 B3）
 *
 * 同时兼容 SQLite（默认单机）与 PostgreSQL（生态完整版）：
 *  - 在宿主库维护 `schema_migrations(version, scope, description, applied_at)` 版本表
 *  - 支持核心内置迁移与插件注册迁移（`scope = 'core'` 或 `'plugin:{id}'`）
 *  - CLI 入口：`php bin/of migrate [status|up] [--dry-run] [--scope=core]`
 */

require_once __DIR__ . '/Database.php';

class MigrationRunner
{
    /** @var array<string, array{version:string,scope:string,description:string,up:callable}> */
    private static array $customMigrations = [];

    public static function reset(): void
    {
        self::$customMigrations = [];
    }

    /** 注册自定义或插件迁移（幂等按 version 排序执行） */
    public static function register(string $version, string $scope, string $description, callable $up): void
    {
        $v = trim($version);
        if ($v === '') {
            throw new \InvalidArgumentException('迁移版本号不能为空');
        }
        self::$customMigrations[$v] = [
            'version'     => $v,
            'scope'       => trim($scope) !== '' ? trim($scope) : 'core',
            'description' => $description,
            'up'          => $up,
        ];
    }

    public static function ensureTrackingTable(?PDO $pdo = null): void
    {
        $db = $pdo ?? Database::conn();
        $db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                scope TEXT NOT NULL DEFAULT \'core\',
                description TEXT NOT NULL DEFAULT \'\',
                applied_at TEXT NOT NULL
            )'
        );
    }

    /**
     * 核心内置版本化迁移清单（只增不改，确保升级幂等）。
     *
     * @return array<string, array{version:string,scope:string,description:string,up:callable}>
     */
    public static function builtInMigrations(): array
    {
        return [
            '20261208_001_core_baseline' => [
                'version'     => '20261208_001_core_baseline',
                'scope'       => 'core',
                'description' => '初始化 OpenFlow 核心表结构基线（Database::migrate）',
                'up'          => static function (PDO $db): void {
                    Database::migrate();
                },
            ],
            '20261208_002_platform_kv_store' => [
                'version'     => '20261208_002_platform_kv_store',
                'scope'       => 'core',
                'description' => '创建平台级 KV 存储表（platform_kv）用于替代高频并发 JSON 写入',
                'up'          => static function (PDO $db): void {
                    $db->exec(
                        'CREATE TABLE IF NOT EXISTS platform_kv (
                            ns TEXT NOT NULL,
                            k TEXT NOT NULL,
                            v TEXT NOT NULL,
                            updated_at TEXT NOT NULL,
                            PRIMARY KEY (ns, k)
                        )'
                    );
                },
            ],
            '20261208_003_plugin_migration_registry' => [
                'version'     => '20261208_003_plugin_migration_registry',
                'scope'       => 'core',
                'description' => '创建插件生命周期与版本审计表（plugin_lifecycle_log）',
                'up'          => static function (PDO $db): void {
                    $pk = Database::autoIncrementPk();
                    $db->exec(
                        "CREATE TABLE IF NOT EXISTS plugin_lifecycle_log (
                            id {$pk},
                            plugin_id TEXT NOT NULL,
                            action TEXT NOT NULL,
                            schema_version INTEGER NOT NULL DEFAULT 3,
                            actor TEXT NOT NULL DEFAULT 'system',
                            detail TEXT NOT NULL DEFAULT '',
                            created_at TEXT NOT NULL
                        )"
                    );
                    $db->exec('CREATE INDEX IF NOT EXISTS idx_plugin_lifecycle_pid ON plugin_lifecycle_log(plugin_id, created_at)');
                },
            ],
        ];
    }

    /**
     * 汇总全部迁移（内置 + 自定义），按 version 字典序排列。
     *
     * @return list<array{version:string,scope:string,description:string,up:callable}>
     */
    public static function allMigrations(?string $scope = null): array
    {
        $merged = array_merge(self::builtInMigrations(), self::$customMigrations);
        ksort($merged);
        if ($scope !== null && $scope !== '') {
            $merged = array_filter($merged, static fn(array $m): bool => $m['scope'] === $scope);
        }
        return array_values($merged);
    }

    /**
     * 查询迁移状态（已应用 vs 待执行）。
     *
     * @return array{driver:string,applied:list<array<string,string>>,pending:list<array{version:string,scope:string,description:string}>}
     */
    public static function status(?string $scope = null): array
    {
        $db = Database::conn();
        self::ensureTrackingTable($db);

        $rows = $db->query('SELECT version, scope, description, applied_at FROM schema_migrations ORDER BY version ASC')->fetchAll(PDO::FETCH_ASSOC);
        $appliedMap = [];
        $applied = [];
        foreach ($rows as $row) {
            $v = (string)($row['version'] ?? '');
            $s = (string)($row['scope'] ?? 'core');
            $appliedMap[$v] = true;
            if ($scope === null || $scope === '' || $s === $scope) {
                $applied[] = [
                    'version'     => $v,
                    'scope'       => $s,
                    'description' => (string)($row['description'] ?? ''),
                    'applied_at'  => (string)($row['applied_at'] ?? ''),
                ];
            }
        }

        $pending = [];
        foreach (self::allMigrations($scope) as $m) {
            if (!isset($appliedMap[$m['version']])) {
                $pending[] = [
                    'version'     => $m['version'],
                    'scope'       => $m['scope'],
                    'description' => $m['description'],
                ];
            }
        }

        return [
            'driver'  => Database::driver(),
            'applied' => $applied,
            'pending' => $pending,
        ];
    }

    /**
     * 幂等执行全部待运行迁移。
     *
     * @return array{ok:bool,driver:string,dry_run:bool,ran:list<string>,skipped:int,error?:string}
     */
    public static function up(?string $scope = null, bool $dryRun = false): array
    {
        $db = Database::conn();
        self::ensureTrackingTable($db);

        $st = self::status($scope);
        $pendingSet = [];
        foreach ($st['pending'] as $p) {
            $pendingSet[$p['version']] = true;
        }

        $all = self::allMigrations($scope);
        $ran = [];
        $skipped = count($all) - count($pendingSet);

        foreach ($all as $m) {
            if (!isset($pendingSet[$m['version']])) {
                continue;
            }
            if ($dryRun) {
                $ran[] = $m['version'];
                continue;
            }
            $startedTx = false;
            try {
                if (!$db->inTransaction()) {
                    $db->beginTransaction();
                    $startedTx = true;
                }
                call_user_func($m['up'], $db);
                $stmt = $db->prepare('INSERT INTO schema_migrations (version, scope, description, applied_at) VALUES (?, ?, ?, ?)');
                $stmt->execute([$m['version'], $m['scope'], $m['description'], gmdate('Y-m-d\TH:i:s\Z')]);
                if ($startedTx && $db->inTransaction()) {
                    $db->commit();
                }
                $ran[] = $m['version'];
            } catch (\Throwable $e) {
                if ($startedTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                return [
                    'ok'      => false,
                    'driver'  => Database::driver(),
                    'dry_run' => false,
                    'ran'     => $ran,
                    'skipped' => $skipped,
                    'error'   => "迁移 {$m['version']} 失败：" . $e->getMessage(),
                ];
            }
        }

        return [
            'ok'      => true,
            'driver'  => Database::driver(),
            'dry_run' => $dryRun,
            'ran'     => $ran,
            'skipped' => $skipped,
        ];
    }
}
