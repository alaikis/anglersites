#!/usr/bin/env bash
# 本地验证脚本：全量 PHP 语法检查 + 起内置服务器跑专项与端到端测试
# 用法：bash scripts/verify.sh [port]
set -u

cd "$(dirname "$0")/.." || exit 1
PORT="${1:-${PORT:-8100}}"
BASE="http://127.0.0.1:${PORT}"
FAIL=0

echo "== 1/3 PHP 语法检查 =="
if command -v php >/dev/null 2>&1; then
  # 只认真正的语法错误，忽略 PHP startup 阶段的扩展加载警告
  LINT_BAD=$(find app views public bin tests -name '*.php' -print0 2>/dev/null | xargs -0 -n1 php -l 2>&1 | grep -Ei 'parse error|errors parsing' || true)
  if [ -n "$LINT_BAD" ]; then
    echo "$LINT_BAD"
    FAIL=1
  else
    echo "lint ok"
  fi
else
  echo "php not found"
  exit 1
fi

echo "== 2/3 迁移 =="
php bin/migrate.php >/dev/null 2>&1 && echo "migrate ok" || echo "migrate skipped"

echo "== 3/3 启动内置服务器 ${BASE} 并跑测试 =="
php -S "127.0.0.1:${PORT}" -t public public/index.php >/dev/null 2>&1 &
SRV=$!
cleanup() { kill "$SRV" >/dev/null 2>&1 || true; }
trap cleanup EXIT INT TERM

for i in 1 2 3 4 5 6 7 8 9 10; do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${BASE}/healthz" >/dev/null 2>&1; then
    break
  fi
  sleep 1
done

echo "-- 专项：entry_page_test --"
php tests/entry_page_test.php "${BASE}" || FAIL=1
echo "-- 基线：e2e --"
php tests/e2e.php "${BASE}" || FAIL=1

if [ "$FAIL" -eq 0 ]; then
  echo "VERIFY PASSED"
else
  echo "VERIFY FAILED"
fi
exit "$FAIL"
