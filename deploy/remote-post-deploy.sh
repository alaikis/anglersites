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
# 注意：该机 php-cli.ini 加载了 Xdebug + ionCube，直接 php -l 会 segfault（rc=139）造成全量误报。
# 关闭 CLI 侧 opcache 与 xdebug 后再 lint，结果才可信。
PHP_LINT="php -d opcache.enable_cli=0 -d xdebug.mode=off -l"
BAD=0
while IFS= read -r f; do
  out=$($PHP_LINT "$f" 2>&1) || { rc=$?; echo "[remote] 语法错误($rc): $f"; echo "[remote]   $(echo "$out" | tail -1)"; BAD=$((BAD+1)); }
done < <(find "$ROOT/app" "$ROOT/public" "$ROOT/views" -name '*.php' 2>/dev/null)
echo "[remote] 语法错误数=$BAD"
if [ "$BAD" -ne 0 ]; then
  echo "[remote] 警告：存在语法错误，服务可能异常，请回滚备份"
fi

echo "[remote] == nginx 缺失路径补丁 =="
# 线上顶层路径是白名单转发：/mcp /skills.md /docs 不进 PHP，直接吃 nginx 404。
# 这里按 deploy/nginx-paths.conf 幂等补精确 location，改前备份、nginx -t 不通过自动回滚。
SNIPPET="$ROOT/deploy/nginx-paths.conf"
MARK="GENERATED-BY-ANGLERSITES"
VHOST="/www/server/panel/vhost/nginx/${DOMAIN}.conf"
if [ ! -f "$SNIPPET" ]; then
  echo "[remote] 未找到 $SNIPPET，跳过"
elif [ ! -f "$VHOST" ]; then
  echo "[remote] 未找到 vhost $VHOST，跳过（若面板路径不同，请手工按 deploy/nginx-paths.conf 添加）"
elif grep -q "$MARK" "$VHOST" 2>/dev/null; then
  echo "[remote] 补丁已在 $VHOST，跳过"
else
  BK="$VHOST.bak.$(date +%Y%m%d%H%M%S)"
  if cp -a "$VHOST" "$BK"; then
    TMP=$(mktemp)
    awk -v snippet="$SNIPPET" -v mark="$MARK" '
      BEGIN { done = 0 }
      {
        if (!done && $0 ~ /^}/) {
          print "    # " mark " BEGIN"
          while ((getline line < snippet) > 0) print "    " line
          close(snippet)
          print "    # " mark " END"
          done = 1
        }
        print
      }' "$VHOST" > "$TMP"
    if [ -s "$TMP" ] && cp "$TMP" "$VHOST"; then
      if nginx -t >/dev/null 2>&1; then
        if nginx -s reload >/dev/null 2>&1; then
          echo "[remote] 补丁已生效并 reload（备份 $BK）"
        else
          echo "[remote] 补丁写入成功但 reload 失败，请手工检查后端进程"
        fi
      else
        echo "[remote] nginx -t 未通过，已回滚 $BK"
        nginx -t 2>&1 | tail -3
        cp -a "$BK" "$VHOST"
      fi
    else
      echo "[remote] 生成补丁失败，已跳过（备份 $BK）"
    fi
    rm -f "$TMP"
  else
    echo "[remote] 备份失败，放弃改配置"
  fi
fi

echo "[remote] == nginx 配置校验 =="
nginx -t 2>&1 | grep -Ei 'emerg|successful|failed' || true

echo "[remote] == 本地探活（Host: $DOMAIN） =="
FAIL=0
# 必须 200 的：前端控制器接管的关键路径
for u in /healthz /mcp /skills.md /docs; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $DOMAIN" -k "https://127.0.0.1$u")
  echo "[remote]   $u -> $code"
  [ "$code" = "200" ] || FAIL=$((FAIL+1))
done
# 仅记录，不作为发布门槛的
for u in / /login /register /assets/app.css; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $DOMAIN" -k "https://127.0.0.1$u")
  echo "[remote]   $u -> $code"
done

if [ "$FAIL" -ne 0 ]; then
  echo "[remote] 探活失败 $FAIL 项：参考 deploy/nginx-paths.conf 检查顶层路径转发"
  exit 3
fi

echo "[remote] 发布完成"
exit 0
