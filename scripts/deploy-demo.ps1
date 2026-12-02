# 渔夫建站 / AnglerSites —— 演示站一键发布脚本
#
# 目标机：consumer.gusty.top -> 43.135.177.15（Debian + 宝塔 + nginx）
# 对外域名：sites.elstella.net（Cloudflare 代理 -> consumer.1986881.xyz -> 上机）
# 线上项目根：/www/wwwroot/sites.elstella.net/app
#
# 用法：
#   $env:DEMO_SSH_PASS = "***"     # 密码走环境变量，避免写进命令历史
#   powershell -ExecutionPolicy Bypass -File scripts\deploy-demo.ps1
#   powershell ... -File scripts\deploy-demo.ps1 -DryRun        # 只打包，不上传
#   powershell ... -File scripts\deploy-demo.ps1 -SkipBackup    # 不备份（不建议）
#
# 原则：
#   - 不覆盖线上 .env / data / backups（配置与用户数据留在线上）
#   - 覆盖前整目录备份到 /www/backup/sites-elstella-<ts>.tgz，可回滚
#   - 发布后跑 bin/migrate.php 并做 HTTP 探活
#   - 幂等，可重复执行

[CmdletBinding()]
param(
    [string]$SshHost = '43.135.177.15',
    [string]$SshUser = 'root',
    [string]$SshPass = $env:DEMO_SSH_PASS,
    [string]$RemoteRoot = '/www/wwwroot/sites.elstella.net/app',
    [string]$Domain = 'sites.elstella.net',
    [string]$Plink = 'plink.exe',
    [string]$Pscp = 'pscp.exe',
    [switch]$DryRun,
    [switch]$SkipBackup
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$ver = (Get-Content (Join-Path $repo 'VERSION') -Raw).Trim()
$pkgName = "anglersites-demo_${ver}_$stamp"
$stage = Join-Path $env:TEMP "anglersites-stage-$stamp"
$tarLocal = Join-Path $env:TEMP "$pkgName.tgz"
$remoteScriptLocal = Join-Path $env:TEMP "remote-deploy-$stamp.sh"

$excludeDirs = @('.git', 'data', 'backups', 'temp', '.github', 'tests', 'node_modules')
$excludeFiles = @('.env', '*.log', '*.sqlite', '*.sqlite-wal', '*.sqlite-shm')

function Say($msg) { Write-Host "[deploy] $msg" }

Say "版本 $ver，开始打包..."

# ---------- 1. 本地打包 ----------
if (Test-Path $stage) { Remove-Item $stage -Recurse -Force }
New-Item -ItemType Directory -Path $stage | Out-Null

$rcArgs = @($repo, $stage, '/E', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/R:1', '/W:1')
$rcArgs += '/XD'; $rcArgs += $excludeDirs
$rcArgs += '/XF'; $rcArgs += $excludeFiles
& robocopy @rcArgs | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy 失败，退出码 $LASTEXITCODE" }

Push-Location $stage
try {
    if (Test-Path $tarLocal) { Remove-Item $tarLocal -Force }
    & tar.exe -czf $tarLocal .
    if ($LASTEXITCODE -ne 0) { throw 'tar 打包失败' }
} finally { Pop-Location }

$sizeKb = [math]::Round((Get-Item $tarLocal).Length / 1KB)
Say "包体：$tarLocal（$sizeKb KB）"

if ($DryRun) {
    Say "DryRun：仅打包，未上传。目标 $SshUser@$SshHost : $RemoteRoot"
    return
}

if (-not $SshPass) { throw '缺少 SSH 密码：请设置环境变量 DEMO_SSH_PASS，或传 -SshPass' }

# ---------- 2. 生成远端脚本（单引号 here-string，逐项替换占位符） ----------
$remoteTemplate = @'
#!/bin/bash
set -uo pipefail
ROOT='{{ROOT}}'
PKG='/tmp/{{PKG}}'
DOMAIN='{{DOMAIN}}'
STAMP='{{STAMP}}'

echo "[remote] target=$ROOT"
[ -d "$ROOT" ] || { echo "[remote] 目标目录不存在，终止"; exit 2; }

{{BACKUP}}

echo "[remote] 解包覆盖程序文件（保留 .env / data / backups）"
tar xzf "$PKG" -C "$ROOT" --exclude='./.env' --exclude='./data/*' --exclude='./backups/*' || { echo "[remote] 解包失败"; exit 3; }

if [ -f "$ROOT/bin/migrate.php" ]; then
  echo "[remote] 数据库迁移"
  php "$ROOT/bin/migrate.php" 2>&1 | tail -12
fi

if id www >/dev/null 2>&1; then OWNER=www; chown -R www:www "$ROOT" 2>/dev/null; else OWNER=$(stat -c '%U' "$ROOT"); fi
find "$ROOT" -type d -exec chmod 755 {} + 2>/dev/null
find "$ROOT" -type f -exec chmod 644 {} + 2>/dev/null
if [ -f "$ROOT/.env" ]; then chown "$OWNER:$OWNER" "$ROOT/.env" 2>/dev/null; chmod 640 "$ROOT/.env"; fi

echo "[remote] PHP 语法自检"
BAD=0
while IFS= read -r f; do
  php -l "$f" >/dev/null 2>&1 || { echo "[remote] 语法错误: $f"; BAD=$((BAD+1)); }
done < <(find "$ROOT/app" "$ROOT/public" "$ROOT/views" -name '*.php' 2>/dev/null)
echo "[remote] 语法错误数=$BAD"

echo "[remote] nginx 配置校验"
nginx -t 2>&1 | grep -Ei 'emerg|successful|failed' || true

echo "[remote] 探活"
for u in / /login /register /healthz /skills.md /assets/app.css; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $DOMAIN" -k "https://127.0.0.1$u")
  echo "  $u -> $code"
done

echo "[remote] 线上版本 -> $(cat "$ROOT/VERSION" 2>/dev/null)"
rm -f "$PKG"
echo "[remote] done"
'@

if ($SkipBackup) {
    $backup = 'echo "[remote] 跳过备份（-SkipBackup）"'
} else {
    $backup = 'BK=/www/backup/sites-elstella-$STAMP.tgz; mkdir -p /www/backup; tar czf "$BK" -C "$(dirname "$ROOT")" "$(basename "$ROOT")" 2>/dev/null && echo "[remote] 备份 -> $BK ($(du -h "$BK" | cut -f1))"'
}

$remote = $remoteTemplate.Replace('{{ROOT}}', $RemoteRoot).Replace('{{PKG}}', "$pkgName.tgz").Replace('{{DOMAIN}}', $Domain).Replace('{{STAMP}}', $stamp).Replace('{{BACKUP}}', $backup)
$remote | Set-Content -Path $remoteScriptLocal -Encoding ascii

# ---------- 3. 上传 ----------
$pwArgs = @('-batch', '-pw', $SshPass)

Say "上传发布包与远端脚本..."
& $Pscp @pwArgs $tarLocal "${SshUser}@${SshHost}:/tmp/$pkgName.tgz"
if ($LASTEXITCODE -ne 0) { throw 'pscp 上传发布包失败（检查密码/连通性）' }

& $Pscp @pwArgs $remoteScriptLocal "${SshUser}@${SshHost}:/tmp/rd-$stamp.sh"
if ($LASTEXITCODE -ne 0) { throw 'pscp 上传远端脚本失败' }

# ---------- 4. 远端执行 ----------
Say "远端执行发布..."
& $Plink @pwArgs $SshUser@$SshHost "bash /tmp/rd-$stamp.sh; rc=`$?; rm -f /tmp/rd-$stamp.sh; exit `$rc"
$rc = $LASTEXITCODE

Remove-Item $stage -Recurse -Force -ErrorAction SilentlyContinue

if ($rc -ne 0) { throw "远端发布返回非 0（$rc），输出见上方；回滚包：/www/backup/sites-elstella-$stamp.tgz" }
Say "发布完成：https://$Domain/"
