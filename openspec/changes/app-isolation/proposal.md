# Proposal: app-isolation

## Problem

单机多应用部署（多个 angaler-sites 实例共存）时，数据/备份/日志/临时目录互相覆盖：

1. **数据目录共享**：`Update::dataDir()` 派生自 `DB_PATH` 父目录，多实例 `DB_PATH=data/app_a.sqlite` 与 `data/app_b.sqlite` 时 `dataDir()` 都返回 `data/`，`data/media`、`data/logs`、`data/tmp` 全撞
2. **备份覆盖**：`BACKUP_DIR` 默认顶层 `backups/`，实例 A 备份 `code-1.0.0-{stamp}.zip`，实例 B 同名备份覆盖 A 的
3. **日志互串**：`LOG_DIR` 默认 `data/logs`，多实例写同一日志文件
4. **临时文件冲突**：`TEMP_DIR` 默认 `data/tmp`，更新器 zip 下载/解压互串

对外「单机多应用部署」承诺（方案 A 路径前缀 / B 容器隔离 / C 独立 DB）的前提是**目录物理隔离**，当前不满足。

## Goals

1. **APP_ID 实例标识**：`.env` 加 `APP_ID`（如 `vintedl`/`shop`），所有目录默认派生自 `data/{APP_ID}/`
2. **目录派生规则**：
   - `DB_PATH` 默认 `data/{APP_ID}/app.sqlite`（APP_ID 空 → `data/app.sqlite` 兼容老实例）
   - `dataDir()` → `data/{APP_ID}`（不再共享顶层 `data/`）
   - `tempDir()` → `data/{APP_ID}/tmp`
   - `logDir()` → `data/{APP_ID}/logs`
   - `backupDir()` → `data/{APP_ID}/backups`（不再顶层 `backups/`）
   - 媒体目录 → `data/{APP_ID}/media`
3. **备份文件名隔离**：加 `APP_ID` 前缀 `code-{APP_ID}-{version}-{stamp}.zip`，即使同目录不撞
4. **向后兼容**：`APP_ID` 未设（老实例）→ 全部回退原路径（`data/app.sqlite` + 顶层 `backups/` + `data/tmp`/`data/logs`），零影响
5. **显式覆盖仍有效**：`.env` 显式设 `DB_PATH`/`BACKUP_DIR`/`TEMP_DIR`/`LOG_DIR` 时优先于派生规则（运维可手动指定任意路径）

## Non-Goals

- 不做方案 A（路径前缀多租户，`tenant_id` 列 + 路由前缀）——另开变更 `tenant-prefix`
- 不做方案 B（容器隔离部署脚本/文档）——C 完成后 B 零代码，出文档即可
- 不改 `sites`/`domains` 表 schema（纯路径/目录逻辑，无迁移）
- 不动 `.env` 加载机制（`Env::load` 不变）
- 不做目录权限隔离（仍靠部署时 chmod，不引入 ACL）

## Scope

- `app/Update.php:97-117`：`dataDir`/`tempDir`/`logDir`/`backupDir` 派生逻辑加 APP_ID
- `public/index.php:60`：`DB_PATH` 默认 `data/{APP_ID}/app.sqlite`
- `bin/backup.php`/`compliance.php`/`remap-ids.php`/`response.php`/`variant.php`：DB_PATH 派生同步
- `Update::apply` 备份文件名加 APP_ID 前缀
- 媒体目录（`MEDIA_MODE=local` 时）派生自 `dataDir()`
- 测试：`tests/app_isolation_test.php`（APP_ID 设/未设两种路径派生 + 备份文件名隔离 + 显式覆盖优先）

## Success

- `.env` 设 `APP_ID=vintedl` → `data/vintedl/app.sqlite` + `data/vintedl/backups/` + `data/vintedl/logs/`，与 `APP_ID=shop` 完全隔离
- `.env` 不设 `APP_ID`（老实例）→ 原 `data/app.sqlite` + 顶层 `backups/`，行为不变
- 显式 `BACKUP_DIR=/custom/backup` → 覆盖派生，用 `/custom/backup`
- 多实例同机部署，备份/日志/媒体/临时文件互不覆盖
