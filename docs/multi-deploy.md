# 单机多应用部署（目录隔离）

一台机器跑多个渔夫建站（angaler-sites）实例，数据/备份/日志/媒体互不覆盖。

## 隔离机制

每个实例在 `.env` 设 `APP_ID`（实例标识，如 `vintedl`/`shop`），目录自动派生：

| 目录 | APP_ID 未设（老实例） | APP_ID=vintedl | APP_ID=shop |
|---|---|---|---|
| 数据库 | `data/app.sqlite` | `data/vintedl/app.sqlite` | `data/shop/app.sqlite` |
| 数据目录 | `data/` | `data/vintedl/` | `data/shop/` |
| 临时 | `data/tmp` | `data/vintedl/tmp` | `data/shop/tmp` |
| 日志 | `data/logs` | `data/vintedl/logs` | `data/shop/logs` |
| 备份 | `backups/` | `data/vintedl/backups` | `data/shop/backups` |
| 媒体 | `data/media` | `data/vintedl/media` | `data/shop/media` |

备份文件名加 `APP_ID` 前缀（`code-vintedl-1.0.0-{stamp}.zip`），即使同目录不撞名。

## 部署多实例

每个实例独立代码目录 + 独立 `.env`：

```
/opt/cms-vintedl/    # 实例 A 代码
  .env                # APP_ID=vintedl
  data/vintedl/       # 数据隔离
/opt/cms-shop/        # 实例 B 代码
  .env                # APP_ID=shop
  data/shop/          # 数据隔离
```

`.env` 设 `APP_ID` 即可，无需改代码。各实例可用不同域名/端口，靠 `SiteContext::byHost` 路由。

## 显式覆盖

需要自定义路径时显式设（优先于 APP_ID 派生）：

```
DB_PATH=/var/lib/cms-vintedl/app.sqlite
BACKUP_DIR=/var/backups/vintedl
LOG_DIR=/var/log/cms-vintedl
TEMP_DIR=/tmp/cms-vintedl
```

## 兼容老实例

未设 `APP_ID` 的老实例 100% 回退原路径（`data/app.sqlite` + 顶层 `backups/` + `data/tmp`/`data/logs`），升级零影响。

## 三种部署形态

| 形态 | 隔离方式 | 适用 |
|---|---|---|
| 路径前缀多租户 | 同实例 `tenant_id` 逻辑隔离 | 多租户 SaaS（另开变更） |
| 容器隔离 | 每实例独立 Podman/Docker 容器 + 独立 APP_ID | 完全物理隔离（推荐生产） |
| 独立 DB 文件 | 同代码多 `.env` 各设 APP_ID | 轻量单机多实例 |
