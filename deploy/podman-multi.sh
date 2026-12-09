#!/usr/bin/env bash
# 单机多应用部署：在同一台机器上跑多个 angaler-sites 实例（Podman 容器隔离）。
# 每个实例独立 APP_ID + 独立数据挂载点 + 独立域名/端口，目录物理隔离互不覆盖。
#
# 用法：
#   deploy/podman-multi.sh init <app-id> <domain> [port]   # 初始化新实例（建数据目录 + .env + 容器）
#   deploy/podman-multi.sh up <app-id>                     # 启动实例
#   deploy/podman-multi.sh logs <app-id>                    # 看日志
#   deploy/podman-multi.sh destroy <app-id>                 # 销毁实例（保留数据，可重建）
#
# 前置：本机装好 podman + 有 anglersites 基础镜像（podman build 或 pull）
# 数据：/opt/as-data-<app-id>/  （APP_ID 驱动，互不覆盖）
set -euo pipefail

BASE_IMG="${BASE_IMG:-localhost/anglersites:latest}"
DATA_ROOT="${DATA_ROOT:-/opt}"
WEB_ROOT="${WEB_ROOT:-/opt/web}"   # 代码同步目标（每实例独立代码目录）

cmd="${1:-}"; shift || true
app_id="${1:-}"; [ -n "$app_id" ] || { echo "用法: $0 init|up|logs|destroy <app-id> [domain] [port]"; exit 1; }
domain="${2:-}"; port="${3:-3000}"

data_dir="$DATA_ROOT/as-data-$app_id"
code_dir="$WEB_ROOT/$app_id"
container="anglersites-$app_id"

log() { echo "[multi] $*"; }

do_init() {
    local dom="$1" p="$2"
    [ -n "$dom" ] || { echo "X 需域名: $0 init <app-id> <domain> [port]"; exit 1; }
    log "初始化实例 $app_id（domain=$dom port=$p）"
    mkdir -p "$data_dir/data" "$data_dir/media" "$data_dir/logs" "$data_dir/backups" "$code_dir"
    # 生成 .env（APP_ID 驱动目录隔离）
    cat > "$data_dir/.env" <<EOF
APP_SECRET=change-me-$(openssl rand -hex 16 2>/dev/null || head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n')
APP_ID=$app_id
APP_URL=https://$dom
DB_PATH=data/app.sqlite
BACKUP_DIR=backups
EOF
    log "已生成 $data_dir/.env（APP_ID=$app_id）"
    log "数据目录: $data_dir （与实例 $app_id 绑定，互不覆盖）"
    log "下一步: 同步代码到 $code_dir，构建/拉取镜像，podman run"
}

do_up() {
    local dom="$1" p="$2"
    log "启动实例 $app_id"
    if ! podman exists "$container" 2>/dev/null; then
        podman run -d \
            --name "$container" \
            -p "$p:80" \
            -v "$code_dir:/app" \
            -v "$data_dir:/app/data" \
            -e "APP_ID=$app_id" \
            "$BASE_IMG"
    else
        podman start "$container"
    fi
    log "实例 $app_id 运行中（容器 $container，端口 $p）"
}

do_logs() {
    podman logs -f --tail 100 "$container"
}

do_destroy() {
    log "销毁实例 $app_id（保留数据 $data_dir）"
    podman rm -f "$container" 2>/dev/null || true
    log "数据保留在 $data_dir，重建容器时重新挂载即可"
}

case "$cmd" in
    init)    do_init "$domain" "$port" ;;
    up)      do_up "$domain" "$port" ;;
    logs)    do_logs ;;
    destroy) do_destroy ;;
    *) echo "未知命令: $cmd"; exit 1 ;;
esac
