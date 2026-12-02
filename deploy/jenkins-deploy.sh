#!/bin/bash
# 演示站发布 — Jenkins 侧编排（job: sites_elstella_net）
# 源码：git@github.com:alaikis/anglersites.git (*/main)
# 目标：consumer 主机 /www/wwwroot/sites.elstella.net/app
# 原则：
#   1) 先整目录备份到 /www/backup，可回滚
#   2) 同步时排除 .env / data / backups，线上配置与用户数据不动
#   3) 迁移、权限、语法自检、nginx 校验、探活全部在远端脚本里做
#   4) 幂等，可重复执行
set -uo pipefail

ROOT="/www/wwwroot/sites.elstella.net/app"
DOMAIN="sites.elstella.net"
STAMP="$(date +%Y%m%d_%H%M%S)"
BACKUP="/www/backup/sites-elstella-${STAMP}.tgz"
LOCAL_VERSION="$(cat VERSION 2>/dev/null | tr -d '[:space:]')"

echo "=================================================="
echo "发布 sites.elstella.net  本地版本 ${LOCAL_VERSION}"
echo "工作区 ${WORKSPACE:-$(pwd)}"
echo "=================================================="

echo "== 1. 预检 =="
ansible consumer -m shell -a "test -d ${ROOT} && echo TARGET_OK || echo TARGET_MISSING"
ansible consumer -m shell -a "php -v | head -1; id www >/dev/null 2>&1 && echo USER_WWW || echo NO_USER_WWW"

echo "== 2. 备份当前线上目录 =="
ansible consumer -m shell -a "mkdir -p /www/backup && tar czf ${BACKUP} -C /www/wwwroot/sites.elstella.net app 2>/dev/null; ls -lh ${BACKUP}"

echo "== 3. 同步程序文件（排除 .env / data / backups / .git / tests / temp） =="
ansible consumer -m synchronize -a "src=${WORKSPACE:-$(pwd)}/ dest=${ROOT}/ mode=push delete=no rsync_opts=--exclude=.env,--exclude=data/,--exclude=backups/,--exclude=.git/,--exclude=tests/,--exclude=temp/,--exclude=.github/,--exclude=.impetus.yaml,--exclude=openspec/,--exclude=*.log"

echo "== 4. 下发远端执行脚本 =="
ansible consumer -m copy -a "src=${WORKSPACE:-$(pwd)}/deploy/remote-post-deploy.sh dest=/tmp/remote-post-deploy.sh mode=0755"

echo "== 5. 远端收尾：迁移 / 权限 / 语法 / nginx / 探活 =="
ansible consumer -m shell -a "ROOT=${ROOT} DOMAIN=${DOMAIN} bash /tmp/remote-post-deploy.sh"

echo "== 6. 公网探活（在目标机执行：Jenkins 主机出口到公网 443 被阻断） =="
ansible consumer -m shell -a "for u in / /login /register /healthz /assets/app.css; do code=\$(curl -s -m 10 -o /dev/null -w '%{http_code}' https://${DOMAIN}\$u); echo \"  https://${DOMAIN}\$u -> \$code\"; done"

echo "== 7. 线上版本 =="
ansible consumer -m shell -a "cat ${ROOT}/VERSION 2>/dev/null; ls -1 ${ROOT} | head -20"

echo "=================================================="
echo "发布完成：备份 ${BACKUP}，本地版本 ${LOCAL_VERSION}"
echo "=================================================="
