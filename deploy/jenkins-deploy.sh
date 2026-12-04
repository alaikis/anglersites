#!/bin/bash
# 演示站发布 — Jenkins 侧编排（job: sites_elstella_net）
# 源码：git@github.com:alaikis/anglersites.git (*/main)
# 目标：ansible inventory 组 consumer，主机目录 /www/wwwroot/sites.elstella.net/app
# 原则：
#   1) 先只读预检：inventory 组解析、组内主机数下限、ping 全绿，任一不满足立即中止
#   2) 先整目录备份到 /www/backup，可回滚
#   3) 同步排除 .env / data / backups，线上配置与用户数据不动
#   4) 远端脚本非零退出即中止（迁移失败 rc=4 会原样透传）
#   5) 探活非 2xx/3xx、线上版本与本地不一致，同样判失败
#   6) 幂等，可重复执行
#
# 环境变量：
#   TARGET_GROUP   ansible 组名，默认 consumer
#   REQ_HOSTS_MIN  组内主机数下限，默认 1
#   WORKSPACE      Jenkins 工作区，不设则取 pwd
#
# 退出码：0 成功 / 5 预检或 inventory 不满足 / 6 主机不可达 / 7 目标目录缺失 /
#         8 探活失败 / 9 版本不一致 / 11 备份失败 / 12 同步失败 / 13 下发失败 /
#         其它非零透传远端脚本（迁移失败为 4）
set -uo pipefail

ROOT="/www/wwwroot/sites.elstella.net/app"
DOMAIN="sites.elstella.net"
STAMP="$(date +%Y%m%d_%H%M%S)"
BACKUP="/www/backup/sites-elstella-${STAMP}.tgz"
LOCAL_VERSION="$(cat VERSION 2>/dev/null | tr -d '[:space:]')"
TARGET_GROUP="${TARGET_GROUP:-consumer}"
REQ_HOSTS_MIN="${REQ_HOSTS_MIN:-1}"
WS="${WORKSPACE:-$(pwd)}"

FAIL_PREFLIGHT=5
FAIL_UNREACHABLE=6
FAIL_NO_TARGET=7
FAIL_PROBE=8
FAIL_VERSION=9

die() {
    local code="$1"
    shift
    echo "X $*" >&2
    echo "==================================================" >&2
    echo "发布中止（exit ${code}），线上保持上一版本" >&2
    echo "==================================================" >&2
    exit "$code"
}

echo "=================================================="
echo "发布 ${DOMAIN}  本地版本 ${LOCAL_VERSION}"
echo "工作区 ${WS}"
echo "目标组 ${TARGET_GROUP}（主机数下限 ${REQ_HOSTS_MIN}）"
echo "=================================================="

echo "== 1. 预检：inventory 与连通性（只读，不改线上） =="

command -v ansible >/dev/null 2>&1 || die "$FAIL_PREFLIGHT" "找不到 ansible 命令，无法发布"

echo "-- ansible-inventory --graph ${TARGET_GROUP}"
ansible-inventory --graph "${TARGET_GROUP}" 2>&1 | sed 's/^/   /'

GROUP_HOSTS="$(ansible "${TARGET_GROUP}" --list-hosts 2>/dev/null | sed -n '/hosts (/,$p' | tail -n +2 | awk 'NF' | wc -l | tr -d '[:space:]')"
GROUP_HOSTS="${GROUP_HOSTS:-0}"
echo "-- 组 ${TARGET_GROUP} 解析到主机数：${GROUP_HOSTS}"
[ "${GROUP_HOSTS}" -ge "${REQ_HOSTS_MIN}" ] || die "$FAIL_PREFLIGHT" "组 ${TARGET_GROUP} 主机数为 ${GROUP_HOSTS}，低于下限 ${REQ_HOSTS_MIN}（inventory 选错组或未加载）"

echo "-- ansible ${TARGET_GROUP} -m ping"
PING_OUT="$(ansible "${TARGET_GROUP}" -m ping -o 2>&1)"
PING_RC=$?
printf '%s\n' "${PING_OUT}" | sed 's/^/   /'
[ "${PING_RC}" -eq 0 ] || die "$FAIL_UNREACHABLE" "ping 返回 ${PING_RC}，存在不可达主机"
PING_OK="$(printf '%s\n' "${PING_OUT}" | grep -c 'SUCCESS' || true)"
echo "-- ping 成功 ${PING_OK} / ${GROUP_HOSTS} 台"
[ "${PING_OK}" -ge "${GROUP_HOSTS}" ] || die "$FAIL_UNREACHABLE" "仅有 ${PING_OK} 台可达，少于组内 ${GROUP_HOSTS} 台"

echo "-- 目标目录检查"
TARGET_CHECK="$(ansible "${TARGET_GROUP}" -m shell -a "test -d ${ROOT} && echo TARGET_OK || echo TARGET_MISSING" 2>&1)"
TARGET_RC=$?
printf '%s\n' "${TARGET_CHECK}" | sed 's/^/   /'
[ "${TARGET_RC}" -eq 0 ] || die "$FAIL_NO_TARGET" "目标目录检查返回 ${TARGET_RC}"
printf '%s\n' "${TARGET_CHECK}" | grep -q 'TARGET_MISSING' && die "$FAIL_NO_TARGET" "目标目录 ${ROOT} 不存在"

echo "== 2. 备份当前线上目录 =="
ansible "${TARGET_GROUP}" -m shell -a "mkdir -p /www/backup && tar czf ${BACKUP} -C /www/wwwroot/sites.elstella.net app 2>/dev/null; ls -lh ${BACKUP}"
[ $? -eq 0 ] || die 11 "备份失败，未继续发布"

echo "== 3. 同步程序文件（排除 .env / data / backups / .git 等） =="
ansible "${TARGET_GROUP}" -m synchronize -a "src=${WS}/ dest=${ROOT}/ mode=push delete=no rsync_opts=--exclude=.env,--exclude=data/,--exclude=backups/,--exclude=.git/,--exclude=tests/,--exclude=temp/,--exclude=.github/,--exclude=.impetus.yaml,--exclude=openspec/,--exclude=*.log"
[ $? -eq 0 ] || die 12 "文件同步失败"

echo "== 4. 下发远端执行脚本 =="
ansible "${TARGET_GROUP}" -m copy -a "src=${WS}/deploy/remote-post-deploy.sh dest=/tmp/remote-post-deploy.sh mode=0755"
[ $? -eq 0 ] || die 13 "远端脚本下发失败"

echo "== 5. 远端收尾：迁移 / 权限 / 语法 / nginx / 机内探活 =="
ansible "${TARGET_GROUP}" -m shell -a "ROOT=${ROOT} DOMAIN=${DOMAIN} bash /tmp/remote-post-deploy.sh"
REMOTE_RC=$?
if [ "${REMOTE_RC}" -ne 0 ]; then
    die "$REMOTE_RC" "远端收尾失败（rc=${REMOTE_RC}），迁移或自检未通过"
fi

echo "== 6. 公网探活（在目标机执行，Jenkins 主机出口 443 被阻断） =="
PROBE_OUT="$(ansible "${TARGET_GROUP}" -m shell -a "for u in / /login /register /healthz /assets/app.css; do code=\$(curl -s -m 10 -o /dev/null -w '%{http_code}' https://${DOMAIN}\$u); echo \"  https://${DOMAIN}\$u -> \$code\"; done" 2>&1)"
PROBE_RC=$?
printf '%s\n' "${PROBE_OUT}" | sed 's/^/   /'
[ "${PROBE_RC}" -eq 0 ] || die "$FAIL_PROBE" "探活命令返回 ${PROBE_RC}"
BAD_CODE="$(printf '%s\n' "${PROBE_OUT}" | grep -oE '-> [0-9]{3}' | awk '{print $2}' | grep -vE '^(2|3)[0-9]{2}$' | head -3 || true)"
if [ -n "${BAD_CODE}" ]; then
    die "$FAIL_PROBE" "探活存在非 2xx/3xx 状态：$(printf '%s' "${BAD_CODE}" | tr '\n' ' ')"
fi

echo "== 7. 线上版本核对 =="
VER_OUT="$(ansible "${TARGET_GROUP}" -m shell -a "cat ${ROOT}/VERSION 2>/dev/null; echo ---; ls -1 ${ROOT} | head -20" 2>&1)"
printf '%s\n' "${VER_OUT}" | sed 's/^/   /'
REMOTE_VERSION="$(printf '%s\n' "${VER_OUT}" | grep -oE '^[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
echo "-- 本地 ${LOCAL_VERSION} / 线上 ${REMOTE_VERSION}"
if [ -n "${LOCAL_VERSION}" ] && [ -n "${REMOTE_VERSION}" ] && [ "${LOCAL_VERSION}" != "${REMOTE_VERSION}" ]; then
    die "$FAIL_VERSION" "线上版本 ${REMOTE_VERSION} 与本地 ${LOCAL_VERSION} 不一致"
fi

echo "=================================================="
echo "发布完成：备份 ${BACKUP}，版本 ${LOCAL_VERSION}"
echo "=================================================="
exit 0
