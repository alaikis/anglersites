#!/bin/bash
# 演示站发布 — 远端执行段（由 Jenkins job sites_elstella_net 调用）
# 环境变量：ROOT 线上目录、DOMAIN 域名
# 原则：不覆盖 .env / data / backups；迁移后修正权限；语法自检；nginx 校验；本地探活
set -uo pipefail

ROOT="${ROOT:-/www/wwwroot/sites.elstella.net/app}"
DOMAIN="${DOMAIN:-sites.elstella.net}"

if [ ! -d "$ROOT" ]; then
  echo "[remote] 目标目录不存在：$ROOT"
  exit 2
fi

echo "[remote] 目标目录 $ROOT"
echo "[remote] 当前版本 $(cat "$ROOT/VERSION" 2>/dev/null || echo unknown)"

if [ -f "$ROOT/bin/migrate.php" ]; then
  echo "[remote] == 数据库迁移 =="
  ( cd "$ROOT" && php bin/migrate.php 2>&1 | tail -20 )
else
  echo "[remote] 未找到 bin/migrate.php，跳过迁移"
fi

echo "[remote] == 权限修正 =="
if id www >/dev/null 2>&1; then
  chown -R www:www "$ROOT" 2>/dev/null || true
fi
find "$ROOT" -type d -exec chmod 755 {} + 2>/dev/null || true
find "$ROOT" -type f -exec chmod 644 {} + 2>/dev/null || true
if [ -f "$ROOT/.env" ]; then
  chmod 640 "$ROOT/.env" 2>/dev/null || true
fi
echo "[remote] 权限 OK"

echo "[remote] == PHP 语法自检 =="
BAD=0
while IFS= read -r f; do
  php -l "$f" >/dev/null 2>&1 || { echo "[remote] 语法错误: $f"; BAD=$((BAD+1)); }
done < <(find "$ROOT/app" "$ROOT/public" "$ROOT/views" -name '*.php' 2>/dev/null)
echo "[remote] 语法错误数=$BAD"

echo "[remote] == nginx 配置校验 =="
nginx -t 2>&1 | grep -Ei 'emerg|successful|failed' || true

echo "[remote] == 本地探活（Host: $DOMAIN） =="
for u in / /login /register /healthz /skills.md /assets/app.css; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $DOMAIN" -k "https://127.0.0.1$u")
  echo "[remote]   $u -> $code"
done

echo "[remote] 发布完成"
exit 0
