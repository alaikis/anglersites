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

MIG_RC=0
MIG_LOG=""
if [ -f "$ROOT/bin/migrate.php" ]; then
  echo "[remote] == 数据库迁移（失败即中止发布） =="
  MIG_LOG="/tmp/anglersites-migrate-$(date +%Y%m%d%H%M%S).log"
  # 不能写成 `php bin/migrate.php | tail -20`：管道拿到的是 tail 的退出码，迁移失败会被吞掉。
  # 先落日志再 tail，rc 直接取 php 的；--if-pending 让无新迁移时秒退，--verify 顺带自检 AI 内核关键表。
  ( cd "$ROOT" && php bin/migrate.php --if-pending --verify ) >"$MIG_LOG" 2>&1 || MIG_RC=$?
  tail -30 "$MIG_LOG" 2>/dev/null || true
  if [ "$MIG_RC" -ne 0 ]; then
    echo "[remote] 迁移未通过（rc=$MIG_RC），发布中止：程序文件已同步，但库结构没跟上"
    echo "[remote] 完整日志：$MIG_LOG"
    echo "[remote] 处置：修好迁移脚本或库之后再重跑构建；必要时用发布前备份还原代码"
    exit 4
  fi
  echo "[remote] 迁移 OK（含关键表自检）"
else
  echo "[remote] 未找到 bin/migrate.php，跳过迁移"
fi

# ==== 主键 shortuuid 存量迁移（一次性、幂等；失败即中止发布）====
# 代码已切 shortuuid，但线上库可能仍是旧 ULID 数据；此处把存量主键+外键迁移为 shortuuid。
# 脚本自带：迁移前备份到 data/backup/、foreign_key_check 非空即回滚、成功后写标记（已迁移则跳过）。
if [ -f "$ROOT/bin/remap-ids.php" ]; then
  echo "[remote] == 主键 shortuuid 迁移（备份+校验，失败即中止） =="
  REMAP_LOG="/tmp/anglersites-remap-$(date +%Y%m%d%H%M%S).log"
  REMAP_RC=0
  ( cd "$ROOT" && php bin/remap-ids.php ) >"$REMAP_LOG" 2>&1 || REMAP_RC=$?
  tail -30 "$REMAP_LOG" 2>/dev/null || true
  if [ "$REMAP_RC" -ne 0 ]; then
    echo "[remote] shortuuid 迁移未通过（rc=$REMAP_RC），发布中止；迁移前备份在 data/backup/"
    echo "[remote] 完整日志：$REMAP_LOG"
    exit 6
  fi
  echo "[remote] shortuuid 迁移 OK（已迁移则跳过）"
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

echo "[remote] == nginx 顶层路径放行（extension 片段） =="
# 根因（2026-12-03 实测）：vhost 兜底是 try_files $uri $uri/ /index.php，站点根没有 index.php，
#   所以未命中 extension 白名单正则的 /mcp /skills.md /docs /sitemap.xml 会落到不存在的
#   /index.php，由 nginx 直接吐 404，根本不进 PHP。
# 修法：片段装进 extension/<DOMAIN>/ 目录（vhost 已 include 该目录），显式 fastcgi_pass 到应用入口。
#   不再往 vhost 的 server{} 里插 location —— 旧按“第一个 ^} 行”插定位的写法会把补丁塞进
#   `location ~ .*\.(js|css)?$ { ... }` 内部，既不生效又埋雷。
SNIPPET="$ROOT/deploy/nginx-paths.conf"
MARK="GENERATED-BY-ANGLERSITES"
VHOST="/www/server/panel/vhost/nginx/${DOMAIN}.conf"
EXTDIR="/www/server/panel/vhost/nginx/extension/${DOMAIN}"
TARGET="$EXTDIR/anglersites-paths.conf"
# PHP 版本必须跟 vhost 里 include 的 enable-php-XX.conf 对齐（该站是 85）。
# 不能直接取 `ls /tmp/php-cgi-*.sock | head -1`：本机同时有 81 与 85 两个池，取到 81 会跑错版本。
PHP_VER="$(grep -o 'enable-php-[0-9]\+\.conf' "$VHOST" 2>/dev/null | head -1 | grep -o '[0-9]\+')"
PHP_VER="${PHP_VER:-85}"
PHP_SOCK="/tmp/php-cgi-${PHP_VER}.sock"
if [ ! -S "$PHP_SOCK" ]; then
  echo "[remote] 警告：$PHP_SOCK 不存在，改用现有 socket"
  PHP_SOCK="$(ls /tmp/php-cgi-*.sock 2>/dev/null | tail -1)"
  PHP_SOCK="${PHP_SOCK:-/tmp/php-cgi-85.sock}"
fi
DOC_ROOT="$ROOT/public"

# 1) 清理旧版脚本插进 vhost 的标记块（幂等；插错位置的残留会一直留在配置里）
if [ -f "$VHOST" ] && grep -q "GENERATED-BY-ANGLERSITES BEGIN" "$VHOST" 2>/dev/null; then
  cp -a "$VHOST" "$VHOST.bak.$(date +%Y%m%d%H%M%S)"
  awk '
    /GENERATED-BY-ANGLERSITES BEGIN/ { skip = 1; next }
    skip && /GENERATED-BY-ANGLERSITES END/ { skip = 0; next }
    !skip { print }
  ' "$VHOST" > "$VHOST.marvis-tmp" && mv "$VHOST.marvis-tmp" "$VHOST"
  echo "[remote] 已清理 vhost 中的旧补丁块"
fi

# 2) 安装 extension 片段（幂等覆盖），nginx -t 不通过则删片段回滚
if [ ! -f "$SNIPPET" ]; then
  echo "[remote] 未找到 $SNIPPET，跳过"
elif [ ! -d "/www/server/panel/vhost/nginx/extension" ]; then
  echo "[remote] 本机无 extension 目录，跳过（请手工按 deploy/nginx-paths.conf 添加）"
else
  mkdir -p "$EXTDIR"
  [ -f "$TARGET" ] && cp -a "$TARGET" "$TARGET.bak.$(date +%Y%m%d%H%M%S)"
  sed -e "s#__PHP_SOCK__#$PHP_SOCK#g" -e "s#__DOC_ROOT__#$DOC_ROOT#g" "$SNIPPET" > "$TARGET"
  chmod 600 "$TARGET"
  echo "[remote] 片段已写入 $TARGET（php_sock=$PHP_SOCK）"
  if nginx -t >/dev/null 2>&1; then
    if nginx -s reload >/dev/null 2>&1; then
      echo "[remote] nginx 已 reload"
    else
      echo "[remote] 片段写入成功但 reload 失败，请手工检查 nginx 进程"
    fi
  else
    echo "[remote] nginx -t 未通过，已删除片段并恢复配置"
    nginx -t 2>&1 | tail -3
    rm -f "$TARGET"
    nginx -s reload >/dev/null 2>&1 || true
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
