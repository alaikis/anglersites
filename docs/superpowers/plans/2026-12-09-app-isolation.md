# app-isolation 实现计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 单机多应用部署目录隔离——APP_ID 实例标识驱动数据/备份/日志/临时/媒体目录派生，多部署互不覆盖；兼容老实例（APP_ID 空回退原路径）。

**Architecture:** 纯路径/目录逻辑，无 DB schema 变更。`Update.php` 四个目录方法（dataDir/tempDir/logDir/backupDir）加 APP_ID 派生（显式 Env 优先，APP_ID 兜底，回退原路径）；`public/index.php` + 5 个 `bin/*.php` 的 DB_PATH 派生统一封装到 `Support.php` 的 `Env::dbPath()`；备份文件名加 APP_ID 前缀。

**Tech Stack:** PHP 8（零第三方依赖），SQLite。

**Spec:** `docs/superpowers/specs/2026-12-09-app-isolation-design.md`

## Global Constraints

- 显式 Env（DB_PATH/TEMP_DIR/LOG_DIR/BACKUP_DIR）优先于 APP_ID 派生
- APP_ID 空 → 100% 回退原路径（data/、backups/、data/app.sqlite），老实例零影响
- 不改 DB schema、不动 `.env` 加载机制
- 备份文件名含 APP_ID 前缀（APP_ID 空时 `code-{version}-{stamp}.zip`，非空时 `code-{APP_ID}-{version}-{stamp}.zip`）
- 中文注释（项目约定）

## Review Focus

- 显式 DB_PATH 绝对路径 + APP_ID 同时设时，dataDir 必须用 DB_PATH 父目录（不撞 APP_ID）
- 老实例（APP_ID 空）升级后路径必须与改前完全一致（回归零影响）
- bin/*.php 漏改 DB_PATH 派生会导致 CLI 与 Web 入口 DB 不一致
- backupDir 从顶层 `backups/` 移到 `data/{APP_ID}/backups` 仅新实例生效，老实例不变

---

### Task 1: Support.php 加 Env::dbPath() + appId() 辅助

**Files:**
- Modify: `app/Support.php`（`Env` 类内加方法）

- [ ] **Step 1: 加 `Env::dbPath()`**

```php
/** DB 路径派生：显式 DB_PATH 优先；否则 APP_ID → data/{APP_ID}/app.sqlite；空 → data/app.sqlite */
public static function dbPath(): string
{
    $explicit = trim((string) (self::get('DB_PATH') ?? ''));
    if ($explicit !== '') return $explicit;
    $id = trim((string) (self::get('APP_ID') ?? ''));
    return $id !== '' ? "data/{$id}/app.sqlite" : 'data/app.sqlite';
}

/** 实例标识（APP_ID，trim；空表示未设） */
public static function appId(): string
{
    return trim((string) (self::get('APP_ID') ?? ''));
}
```

- [ ] **Step 2: 验证**

Run: `php -l app/Support.php`
Expected: 无语法错误

### Task 2: Update.php 目录派生加 APP_ID

**Files:**
- Modify: `app/Update.php:97-117`（dataDir/tempDir/logDir/backupDir）+ `:377`（备份文件名）

- [ ] **Step 1: 改四个目录方法**

按 design.md 方案 2 的派生逻辑改写 `dataDir`/`tempDir`/`logDir`/`backupDir`，用 `Env::appId()` 与 `Env::get('DB_PATH')`。

- [ ] **Step 2: 改备份文件名**

`Update::apply` 的 `$backup` 路径加 APP_ID 前缀（`code-{APP_ID}-` / `code-`）。

- [ ] **Step 3: 验证**

Run: `php -l app/Update.php`
Expected: 无语法错误

### Task 3: public/index.php + bin/*.php DB_PATH 派生

**Files:**
- Modify: `public/index.php:60`、`bin/backup.php`、`bin/compliance.php`、`bin/remap-ids.php`、`bin/response.php`、`bin/variant.php`、`bin/migrate.php`

- [ ] **Step 1: 统一用 `Env::dbPath()`**

各入口 `$dbPath = Env::dbPath();`（替代 `Env::get('DB_PATH') ?: 'data/app.sqlite'` 硬编码）。

- [ ] **Step 2: 验证**

Run: `php -l public/index.php bin/backup.php bin/compliance.php bin/remap-ids.php bin/response.php bin/variant.php bin/migrate.php`
Expected: 全部无语法错误

### Task 4: 测试 tests/app_isolation_test.php

**Files:**
- Create: `tests/app_isolation_test.php`

- [ ] **Step 1: 写路径派生断言**

7 个用例（design.md 测试策略表）：兼容/隔离 A/隔离 B/显式备份/显式 DB/备份名/bin 派生。

- [ ] **Step 2: 跑测试**

Run: `php tests/app_isolation_test.php`
Expected: 全部通过（退出码 0）

### Task 5: 文档 docs/multi-deploy.md

**Files:**
- Create: `docs/multi-deploy.md`

- [ ] **Step 1: 写部署说明**

单机多应用部署：.env 设 APP_ID + 各实例独立目录；兼容老实例；显式覆盖。

- [ ] **Step 2: 验证**

文档存在且内容完整。

---

## 提交策略

按 Impetus 约定（`executing-plans`）：不在每个 task 后 commit。全部 task 完成并通过 Implementation Review Window 后，做一次 build commit。

Commit message（候选，issue_id=null）：

```
feat(isolation): 单机多应用部署目录隔离（APP_ID 驱动）

APP_ID 实例标识驱动数据/备份/日志/临时/媒体目录派生自 data/{APP_ID}/，
多部署互不覆盖。显式 DB_PATH/TEMP_DIR/LOG_DIR/BACKUP_DIR 优先于派生；
APP_ID 空回退原路径（老实例零影响）。备份文件名加 APP_ID 前缀。
纯路径逻辑，无 DB schema 变更。
```
