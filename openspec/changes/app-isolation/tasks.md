# Tasks: app-isolation

## Update.php 目录派生
- [x] `Update::appId()`：读 `Env::get('APP_ID')`（trim，空返回 ''）→ 实际封装到 `Env::appId()`
- [x] `Update::dataDir()`：显式 DB_PATH 父目录优先；否则 APP_ID → `data/{APP_ID}`，空 → `data`
- [x] `Update::tempDir()`：显式 TEMP_DIR 优先；否则 APP_ID → `data/{APP_ID}/tmp`，空 → `data/tmp`
- [x] `Update::logDir()`：显式 LOG_DIR 优先；否则 APP_ID → `data/{APP_ID}/logs`，空 → `data/logs`
- [x] `Update::backupDir()`：显式 BACKUP_DIR 优先；否则 APP_ID → `data/{APP_ID}/backups`，空 → 顶层 `backups`
- [x] `Update::apply` 备份文件名：APP_ID 非空加 `code-{APP_ID}-` 前缀；`pruneBackups` 仅清本实例前缀

## DB_PATH 派生
- [x] `Env::dbPath()` + `Env::appId()` 封装到 `Support.php`
- [x] `public/index.php`：DB_PATH 显式优先；否则 APP_ID → `data/{APP_ID}/app.sqlite`，空 → `data/app.sqlite`
- [x] `bin/backup.php` / `compliance.php` / `remap-ids.php` / `response.php` / `variant.php`：统一 `Env::dbPath()`
- [x] `Migrator::resolveDbPath`：改 `Env::dbPath()`

## 媒体目录
- [x] `MEDIA_MODE=local` 媒体路径派生自 `dataDir()`（随 dataDir 隔离，已验证）

## 测试
- [x] `tests/app_isolation_test.php`：
  - [x] APP_ID 未设 → 原路径（data / backups / data/app.sqlite）
  - [x] APP_ID=vintedl → data/vintedl + data/vintedl/backups + data/vintedl/app.sqlite
  - [x] APP_ID=shop → 与 vintedl 隔离
  - [x] 显式 BACKUP_DIR/TEMP_DIR/LOG_DIR/DB_PATH 优先于派生
  - [x] 备份文件名含 APP_ID 前缀
  - [x] 18/18 通过
- [x] `php -l` 全部改动文件（7 文件）
- [x] `tests/migrate_test.php` 34/34 + `shortuuid_migrate_test.php` 9/9 回归通过

## 文档
- [x] `docs/multi-deploy.md`：单机多应用部署说明（APP_ID + 目录隔离矩阵 + 显式覆盖 + 兼容 + 三形态）
