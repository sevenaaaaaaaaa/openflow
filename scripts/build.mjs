/**
 * 前端构建：把 src/ 下的入口打包到 assets/ 原路径
 *
 * 设计约束（与站点资产纪律对齐）：
 *  - 产物写回**原路径** → HTML 引用不变、?v=OF_SHELL_VER 版本机制不变
 *  - 产物入库（运行时/服务器不需要 Node），CI 用 `git diff --exit-code` 防止忘记构建
 *  - format=iife：与原来的普通 <script> 完全等价，零 HTML 改动
 *  - V4：构建前自动校验前端版本同步（schema_version / frontend_compat ↔ 兼容矩阵）
 *      `npm run build` 一次性构建并校验；`npm run dev` / `--watch` 监听源码热重载
 *
 * 入口表：新增 TS/JS 迁移时，在 ENTRIES 里加一行即可。
 */
import { build, context } from 'esbuild';
import { statSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const WATCH = process.argv.includes('--watch') || process.argv.includes('-w');

const ENTRIES = [
  { in: 'src/shell/index.js', out: 'assets/site-shell.js' },
  { in: 'src/roles/switch.js', out: 'assets/role-switch.js' },
  { in: 'src/roles/content.ts', out: 'assets/role-content.js' },
];

/* V4 前端契约同步门禁：与 CI（scripts/check-frontend-sync.php）同一份逻辑 */
function checkFrontendSync() {
  const r = spawnSync('php', ['scripts/check-frontend-sync.php'], { cwd: ROOT, encoding: 'utf8' });
  if (r.error) {
    console.error('✗ 无法执行前端版本同步检查（需要 php）:', r.error.message);
    process.exit(1);
  }
  const out = (r.stdout || '').trim().split('\n');
  if (r.status !== 0) {
    console.error((r.stdout || '') + (r.stderr || ''));
    console.error('✗ 前端版本与契约矩阵不一致，已中止构建');
    process.exit(1);
  }
  console.log(`  ${out[out.length - 1] || '✓ 前端版本同步一致'}`);
}

/* banner 保持**确定性**（不含日期/commit）：否则每次提交都会让产物"过期"，
   让 CI 的 `git diff --exit-code` 校验失去意义。源码归属看 src/ 与 git 历史即可。 */
function optionsFor(e) {
  return {
    entryPoints: [e.in],
    outfile: e.out,
    bundle: true,
    format: 'iife',
    target: ['es2018'],
    charset: 'utf8',
    legalComments: 'none',
    banner: { js: `/*! ${e.out.split('/').pop()} · bundled from src/ by esbuild — 请勿手改；改 src/ 后运行 npm run build */` },
    minify: false,          // 先不压缩：便于线上排错与 diff 审阅
    sourcemap: false,
    metafile: true,
    logLevel: 'warning',
  };
}

checkFrontendSync();

if (WATCH) {
  const contexts = [];
  for (const e of ENTRIES) {
    const ctx = await context(optionsFor(e));
    await ctx.watch();
    contexts.push(ctx);
    console.log(`  👀 watch ${e.in} → ${e.out}`);
  }
  console.log('✓ 热重载已启动（Ctrl+C 退出）');
  process.on('SIGINT', async () => {
    await Promise.all(contexts.map((c) => c.dispose()));
    process.exit(0);
  });
} else {
  let total = 0;
  let inputs = 0;

  for (const e of ENTRIES) {
    const res = await build(optionsFor(e));
    const size = statSync(e.out).size;
    const n = Object.keys(res.metafile.inputs).length;
    total += size; inputs += n;
    console.log(`  ${e.out.padEnd(28)} ${(size / 1024).toFixed(1).padStart(7)} KB · 模块 ${n}`);
  }
  console.log(`✓ 共 ${ENTRIES.length} 个产物 · ${(total / 1024).toFixed(1)} KB · 输入模块 ${inputs}`);
}
