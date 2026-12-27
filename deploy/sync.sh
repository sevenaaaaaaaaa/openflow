#!/usr/bin/env bash
# OpenFlow 双轨同步（唯一入口）：
#   GitHub 轨 = 干净代码：gitleaks 扫描 → git add -A（.gitignore 已排除草稿/数据/密钥）→ commit → push origin main
#   服务器轨 = 完整内容：调用 scripts/deploy.py（逐文件 scp + md5 核验 + 远端备份 + 清缓存 / R2 / CF purge）
#                       从工作区上传，所以被 gitignore 但服务器需要的文件（如 assets/images/nav-sites/）可显式传入
#
# 用法：
#   bash deploy/sync.sh [-m "feat: xxx"] [文件或目录...]    # 提交推送 + 部署（自动包含相对 origin/main 的改动文件）
#   bash deploy/sync.sh --dry-run [文件...]                  # 只看计划：不提交、不推送、deploy.py --dry-run（不上传/不清缓存）
#   bash deploy/sync.sh --server-only [文件或目录...]        # 跳过 git，只同步服务器（不给文件则用相对 origin/main 的改动）
#   bash deploy/sync.sh --ci ...                             # 先跑 scripts/ci.sh --fast 质量门禁
#   ops/（gitignored）若非空，另行 rsync --update 到 OF_DEPLOY_OPS_ROOT（Web 根之外，不删远端）
#   透传给 deploy.py：--with-data <data/文件>  --no-r2  --no-purge  --no-cache  --from-git <REF>
#
# 旧命令照常可用：python3 scripts/deploy.py <文件...> / --rollback <时间戳>
# 安全约定：不使用 --delete（deploy.py 只增改不删）；data/ 默认不上传（服务器为源）。
set -euo pipefail
cd "$(dirname "$0")/.."

# 本地凭据（gitignored）：R2_KEY / R2_SECRET / R2_ENDPOINT / R2_BUCKET、CF_TOKEN 等
# 真实环境变量优先于 .env（便于通过 Tailscale 临时覆盖 OF_DEPLOY_HOST 等，不修改本地 .env）
if [ -f .env ]; then
  _keep_host="${OF_DEPLOY_HOST:-}"; _keep_port="${OF_DEPLOY_PORT:-}"; _keep_user="${OF_DEPLOY_USER:-}"
  _keep_root="${OF_DEPLOY_ROOT:-}"; _keep_ops="${OF_DEPLOY_OPS_ROOT:-}"; _keep_bind="${OF_DEPLOY_BIND_ADDR:-}"
  set -a; . ./.env; set +a
  [ -n "$_keep_host" ] && OF_DEPLOY_HOST="$_keep_host"
  [ -n "$_keep_port" ] && OF_DEPLOY_PORT="$_keep_port"
  [ -n "$_keep_user" ] && OF_DEPLOY_USER="$_keep_user"
  [ -n "$_keep_root" ] && OF_DEPLOY_ROOT="$_keep_root"
  [ -n "$_keep_ops" ] && OF_DEPLOY_OPS_ROOT="$_keep_ops"
  [ -n "$_keep_bind" ] && OF_DEPLOY_BIND_ADDR="$_keep_bind"
  export OF_DEPLOY_HOST OF_DEPLOY_PORT OF_DEPLOY_USER OF_DEPLOY_ROOT OF_DEPLOY_OPS_ROOT OF_DEPLOY_BIND_ADDR
  unset _keep_host _keep_port _keep_user _keep_root _keep_ops _keep_bind
fi

# macOS 钥匙串兜底：仓库根没有 .env 时从 Keychain 取部署凭据（真实环境变量优先）。
# 写入：security add-generic-password -U -a CF_TOKEN -s openflow-deploy -w <值>（R2_* 同理）
if [ "$(uname -s)" = "Darwin" ] && command -v security >/dev/null 2>&1; then
  kc() { security find-generic-password -a "$1" -s openflow-deploy -w 2>/dev/null || true; }
  [ -n "${CF_TOKEN:-}" ]    || CF_TOKEN="$(kc CF_TOKEN)"
  [ -n "${OF_CF_ZONE:-}" ]  || OF_CF_ZONE="$(kc OF_CF_ZONE)"
  [ -n "${R2_ENDPOINT:-}" ] || R2_ENDPOINT="$(kc R2_ENDPOINT)"
  [ -n "${R2_KEY:-}" ]      || R2_KEY="$(kc R2_KEY)"
  [ -n "${R2_SECRET:-}" ]   || R2_SECRET="$(kc R2_SECRET)"
  [ -n "${R2_BUCKET:-}" ]   || R2_BUCKET="$(kc R2_BUCKET)"
  export CF_TOKEN OF_CF_ZONE R2_ENDPOINT R2_KEY R2_SECRET R2_BUCKET
fi

GITLEAKS="${GITLEAKS:-$HOME/.local/bin/gitleaks}"
BRANCH=main
MSG=""
DRY=0
SERVER_ONLY=0
RUN_CI=0
PASS=()      # 透传给 deploy.py 的参数
ARGS=()      # 用户显式给出的文件/目录

usage() { sed -n '2,16p' "$0" | sed 's/^# \{0,1\}//'; }
step()  { printf '\n\033[1;36m═══ %s ═══\033[0m\n' "$*"; }
die()   { printf '\033[1;31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

# push 容错：GitHub 直连偶发超时（2026-11-22 实测一次 75s 后失败，重试即成功）。
# OF_GIT_PROXY=http://127.0.0.1:7890 可走代理；OF_GIT_PUSH_RETRIES / OF_GIT_PUSH_DELAY 可调。
git_push() {
  local attempt=1 max="${OF_GIT_PUSH_RETRIES:-3}" wait="${OF_GIT_PUSH_DELAY:-3}"
  local -a proxy=()
  [ -n "${OF_GIT_PROXY:-}" ] && proxy=(-c "http.proxy=${OF_GIT_PROXY}")
  while [ "$attempt" -le "$max" ]; do
    if GIT_TERMINAL_PROMPT=0 git ${proxy[@]+"${proxy[@]}"} \
         -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=45 \
         push origin "$BRANCH"; then
      return 0
    fi
    [ "$attempt" -eq "$max" ] && break
    printf '\033[1;33m⚠ push 第 %d/%d 次失败（网络抖动？），%ds 后重试…\033[0m\n' "$attempt" "$max" "$wait"
    sleep "$wait"
    wait=$((wait * 2))
    attempt=$((attempt + 1))
  done
  return 1
}

while [ $# -gt 0 ]; do
  case "$1" in
    -m|--message) MSG="${2:?-m 需要提交信息}"; shift 2 ;;
    --dry-run)     DRY=1; shift ;;
    --server-only) SERVER_ONLY=1; shift ;;
    --ci)          RUN_CI=1; shift ;;
    --no-r2|--no-purge|--no-cache) PASS+=("$1"); shift ;;
    --with-data|--from-git) PASS+=("$1" "${2:?$1 需要参数}"); shift 2 ;;
    -h|--help)     usage; exit 0 ;;
    --)            shift; ARGS+=("$@"); break ;;
    -*)            die "未知参数：$1（--help 查看用法）" ;;
    *)             ARGS+=("$1"); shift ;;
  esac
done
[ -n "$MSG" ] || MSG="chore: sync $(date '+%Y-%m-%d %H:%M')"

leaks_in_worktree() {
  # 已跟踪文件的未暂存 + 已暂存改动，以及未跟踪（且未被忽略）的新文件
  local rc=0 f
  "$GITLEAKS" git --pre-commit --redact --no-banner . || rc=1
  "$GITLEAKS" git --pre-commit --staged --redact --no-banner . || rc=1
  while IFS= read -r -d '' f; do
    "$GITLEAKS" dir --redact --no-banner "$f" >/dev/null 2>&1 || { echo "  ✗ 疑似密钥：$f"; rc=1; }
  done < <(git ls-files -o --exclude-standard -z)
  return $rc
}

# 自动部署清单：相对 origin/main 改动（含已提交未推送 + 工作区）的文件 + 未跟踪新文件，按 deploy.py 白名单过滤
auto_files() {
  local base
  base="$(git rev-parse --verify -q "origin/$BRANCH" || true)"
  [ -n "$base" ] || return 0
  { git diff --name-only --diff-filter=ACMRT "$base"; git ls-files -o --exclude-standard; } \
    | sort -u \
    | python3 -c '
import sys
sys.path.insert(0, "scripts")
from deploy import is_deployable
from pathlib import Path
for line in sys.stdin:
    rel = line.strip()
    if rel and Path(rel).is_file() and is_deployable(rel)[0]:
        print(rel)
'
}

# 显式参数：目录展开为文件（跳过 .DS_Store）
explicit_files() {
  local a
  for a in ${ARGS[@]+"${ARGS[@]}"}; do
    a="${a#./}"; a="${a%/}"
    if [ -d "$a" ]; then
      find "$a" -type f ! -name .DS_Store | sort
    else
      echo "$a"
    fi
  done
}

# ─── 1. 质量门禁（可选）───
if [ "$RUN_CI" = 1 ]; then
  step "1/4 质量门禁 scripts/ci.sh --fast"
  bash scripts/ci.sh --fast || die "质量门禁未通过，已中止"
fi

# 部署清单必须在 push 之前算（push 后 origin/main 前移，差异就没了）
FILES=()
while IFS= read -r f; do [ -n "$f" ] && FILES+=("$f"); done < <({ explicit_files; auto_files; } | awk '!seen[$0]++')

# Deploys (including --server-only, which also ships code to production) only from main;
# --dry-run is allowed anywhere (warn only)
cur="$(git rev-parse --abbrev-ref HEAD)"
if [ "$cur" != "$BRANCH" ]; then
  [ "$DRY" = 1 ] || die "当前分支 ${cur}，部署只允许从 ${BRANCH} 进行；功能分支请先合并"
  printf '\033[1;33m⚠ 当前分支 %s，非 %s（dry-run 仅预览）\033[0m\n' "${cur}" "${BRANCH}"
fi

if [ "$SERVER_ONLY" = 0 ]; then
  [ -x "$GITLEAKS" ] || die "找不到 gitleaks：$GITLEAKS"

  # ─── 2. gitleaks ───
  step "2/4 gitleaks 扫描未提交改动"
  leaks_in_worktree || die "发现疑似密钥，已中止（误报把 fingerprint 加入 .gitleaksignore；真密钥改为读环境变量）"
  echo "✓ 未发现泄露"

  # ─── 3. git 提交 + 推送 ───
  step "3/4 GitHub：commit + push origin $BRANCH"
  if [ "$DRY" = 1 ]; then
    echo "（dry-run）将提交的改动："
    git status --short | head -40
    echo "（dry-run）将推送的提交："
    git --no-pager log --oneline "origin/$BRANCH..HEAD" 2>/dev/null | head -20 || true
  else
    if [ -n "$(git status --porcelain)" ]; then
      git add -A
      if ! "$GITLEAKS" git --pre-commit --staged --redact --no-banner . ; then
        git reset -q   # 只撤销暂存，不动工作区文件
        die "暂存内容中发现疑似密钥，已撤销暂存并中止"
      fi
      git commit -m "$MSG"
    else
      echo "无未提交改动（跳过 commit）"
    fi
    if [ -n "$(git rev-list "origin/$BRANCH..HEAD" 2>/dev/null)" ]; then
      git_push || die "push 失败（已重试 ${OF_GIT_PUSH_RETRIES:-3} 次），未部署服务器；修好后可 --server-only 补同步，或设 OF_GIT_PROXY 走代理"
    else
      echo "与 origin/$BRANCH 一致（无需 push）"
    fi
  fi
else
  step "跳过 GitHub 轨（--server-only）"
fi

# ─── ops/ 工作区：使用工具的产物，只进服务器（Web 根之外），不进 GitHub ───
# Separate from deploy.py on purpose: its whitelist targets the web root, ops/ must never be web-reachable.
OPS_HOST="${OF_DEPLOY_HOST:-}"
OPS_PORT="${OF_DEPLOY_PORT:-22}"
OPS_USER="${OF_DEPLOY_USER:-}"
OPS_REMOTE="${OF_DEPLOY_OPS_ROOT:-}"
sync_ops() {
  [ -d ops ] && [ -n "$(find ops -mindepth 1 ! -name .DS_Store -print -quit)" ] || return 0
  [ -n "$OPS_HOST" ] && [ -n "$OPS_USER" ] && [ -n "$OPS_REMOTE" ] \
    || die "ops/ 同步需要 OF_DEPLOY_HOST / OF_DEPLOY_USER / OF_DEPLOY_OPS_ROOT（先跑 python3 scripts/deploy.py --init-env 一次；勿提交 .env）"
  step "ops/ → ${OPS_REMOTE}/（--update，只增不删）"
  local dry=(); [ "$DRY" = 1 ] && dry=(-n -v)
  local ssh_bind=""
  [ -n "${OF_DEPLOY_BIND_ADDR:-}" ] && ssh_bind=" -o BindAddress=${OF_DEPLOY_BIND_ADDR}"
  rsync -az --update ${dry[@]+"${dry[@]}"} --exclude=.DS_Store \
    --rsync-path="mkdir -p ${OPS_REMOTE} && rsync" \
    -e "ssh -p ${OPS_PORT} -o StrictHostKeyChecking=no -o ConnectTimeout=10 -o BatchMode=yes${ssh_bind}" \
    ops/ "${OPS_USER}@${OPS_HOST}:${OPS_REMOTE}/" || die "ops/ 同步失败：${OPS_REMOTE}/"
}
sync_ops

# ─── 4. 服务器同步（deploy.py：备份 → scp 暂存 → sudo install → md5 核验 → 清缓存 → R2 → CF purge）───
step "4/4 服务器同步（scripts/deploy.py）"
DEPLOY_ARGS=(${PASS[@]+"${PASS[@]}"})
[ "$DRY" = 1 ] && DEPLOY_ARGS=(--dry-run ${DEPLOY_ARGS[@]+"${DEPLOY_ARGS[@]}"})
if [ ${#FILES[@]} -eq 0 ] && [[ " ${PASS[*]-} " != *" --from-git "* ]]; then
  echo "没有需要部署的文件（可显式传入路径，或 --from-git HEAD）"
  exit 0
fi
python3 scripts/deploy.py ${DEPLOY_ARGS[@]+"${DEPLOY_ARGS[@]}"} -- ${FILES[@]+"${FILES[@]}"}

step "完成 ✅"
