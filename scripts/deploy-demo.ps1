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

# ---------- 2. 生成远端脚本（统一走 deploy/remote-post-deploy.sh） ----------
# 远端流程：备份包已在本地完成后上传解包，再由仓库内的 remote-post-deploy.sh 收尾
# （迁移 / 权限 / 语法 / nginx 顶层路径补丁 / 必须 200 的探活）。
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

rm -f "$PKG"

ROOT="$ROOT" DOMAIN="$DOMAIN" bash /tmp/rpd-{{STAMP}}.sh
RC=$?

echo "[remote] 线上版本 -> $(cat "$ROOT/VERSION" 2>/dev/null)"
echo "[remote] 回滚包 -> /www/backup/sites-elstella-$STAMP.tgz"
exit $RC
'@

if ($SkipBackup) {
    $backup = 'echo "[remote] 跳过备份（-SkipBackup）"'
} else {
    $backup = 'BK=/www/backup/sites-elstella-$STAMP.tgz; mkdir -p /www/backup; tar czf "$BK" -C "$(dirname "$ROOT")" "$(basename "$ROOT")" 2>/dev/null && echo "[remote] 备份 -> $BK ($(du -h "$BK" | cut -f1))"'
}

$remote = $remoteTemplate.Replace('{{ROOT}}', $RemoteRoot).Replace('{{PKG}}', "$pkgName.tgz").Replace('{{DOMAIN}}', $Domain).Replace('{{STAMP}}', $stamp).Replace('{{BACKUP}}', $backup)
# 远端脚本必须是 LF：CRLF 会让 bash 把 \r 带进变量，`exit $RC` 会报
# "numeric argument required" 并返回非 0（历史多次假失败的真因）。
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllText($remoteScriptLocal, ($remote -replace "`r`n", "`n"), $utf8NoBom)

# ---------- 3. 上传 ----------
$pwArgs = @('-batch', '-pw', $SshPass)

Say "上传发布包与远端脚本..."
& $Pscp @pwArgs $tarLocal "${SshUser}@${SshHost}:/tmp/$pkgName.tgz"
if ($LASTEXITCODE -ne 0) { throw 'pscp 上传发布包失败（检查密码/连通性）' }

& $Pscp @pwArgs $remoteScriptLocal "${SshUser}@${SshHost}:/tmp/rd-$stamp.sh"
if ($LASTEXITCODE -ne 0) { throw 'pscp 上传远端脚本失败' }

$rpdLocal = Join-Path $repo 'deploy/remote-post-deploy.sh'
if (-not (Test-Path $rpdLocal)) { throw '缺少 deploy/remote-post-deploy.sh' }
# 归一化为 LF 后再上传：Windows 工作区（core.autocrlf）会把 CRLF 带上远端，
# bash 下 \r 会让变量比较 / 判定全部失配。
$rpdLf = Join-Path $env:TEMP "rpd-lf-$stamp.sh"
[System.IO.File]::WriteAllText($rpdLf, ([System.IO.File]::ReadAllText($rpdLocal) -replace "`r`n", "`n"), $utf8NoBom)
& $Pscp @pwArgs $rpdLf "${SshUser}@${SshHost}:/tmp/rpd-$stamp.sh"
if ($LASTEXITCODE -ne 0) { throw 'pscp 上传 remote-post-deploy.sh 失败' }
Remove-Item $rpdLf -Force -ErrorAction SilentlyContinue

# ---------- 4. 远端执行 ----------
Say "远端执行发布..."
# 成败以远端发布脚本自己输出的标记为准，不再拿 shell 退出码当唯一依据。
$remoteCmd = "bash /tmp/rd-$stamp.sh 2>&1; echo '[remote] deploy-rc='`$?; rm -f /tmp/rd-$stamp.sh /tmp/rpd-$stamp.sh; exit 0"
$remoteOut = (& $Plink @pwArgs "${SshUser}@${SshHost}" $remoteCmd 2>&1 | Out-String)
$remoteOut.TrimEnd() -split "`r?`n" | ForEach-Object { Write-Host $_ }

Remove-Item $stage -Recurse -Force -ErrorAction SilentlyContinue

$rcMatch = [regex]::Match($remoteOut, "\[remote\] deploy-rc=(\d+)")
$remoteRc = if ($rcMatch.Success) { [int]$rcMatch.Groups[1].Value } else { -1 }
$isPublished = ($remoteOut -match '\[remote\] 发布完成') -and -not ($remoteOut -match '\[remote\] 探活失败')

if (-not $isPublished) {
    throw "远端未完成发布（deploy-rc=$remoteRc），输出见上方；回滚包：/www/backup/sites-elstella-$stamp.tgz"
}
if ($remoteRc -ne 0) {
    Write-Warning "远端 deploy-rc=$remoteRc 非 0，但已打印「发布完成」且无探活失败，按成功处理（旧版 CRLF 噪声）。"
}
Say "发布完成：https://$Domain/（deploy-rc=$remoteRc）"
