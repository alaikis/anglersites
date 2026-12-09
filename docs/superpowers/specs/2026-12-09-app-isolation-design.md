---
impetus_change: app-isolation
role: technical-design
canonical_spec: openspec
---

# 设计文档：app-isolation（单机多应用部署目录隔离）

## 背景

单机多应用部署（多个 angaler-sites 实例共存）时数据/备份/日志/临时目录互相覆盖。核心问题在 `Update.php:97-117` 的目录派生：`dataDir` 派生自 `DB_PATH` 父目录，`BACKUP_DIR`/`TEMP_DIR`/`LOG_DIR` 默认值硬编码（顶层 `backups/`、`data/tmp`、`data/logs`），多实例共享同一组目录。

## 方案

### 1. APP_ID 实例标识

`Update::appId()` 读 `Env::get('APP_ID')`（trim，空串表示未设）。

### 2. 目录派生规则（显式 Env 优先，APP_ID 兜底，回退原路径）

```php
public static function appId(): string
{
    return trim((string) (Env::get('APP_ID') ?? ''));
}

public static function dataDir(): string
{
    $db = trim((string) (Env::get('DB_PATH') ?? ''));
    if ($db !== '') {
        $dir = dirname($db);
        return self::abs($dir === '.' ? 'data' : $dir, 'data');
    }
    $id = self::appId();
    return self::abs($id !== '' ? "data/{$id}" : 'data', 'data');
}

public static function tempDir(): string
{
    $explicit = trim((string) (Env::get('TEMP_DIR') ?? ''));
    if ($explicit !== '') return self::abs($explicit, 'data/tmp');
    $id = self::appId();
    return self::abs($id !== '' ? "data/{$id}/tmp" : 'data/tmp', 'data/tmp');
}

public static function logDir(): string
{
    $explicit = trim((string) (Env::get('LOG_DIR') ?? ''));
    if ($explicit !== '') return self::abs($explicit, 'data/logs');
    $id = self::appId();
    return self::abs($id !== '' ? "data/{$id}/logs" : 'data/logs', 'data/logs');
}

public static function backupDir(): string
{
    $explicit = trim((string) (Env::get('BACKUP_DIR') ?? ''));
    if ($explicit !== '') return self::abs($explicit, 'backups');
    $id = self::appId();
    return self::abs($id !== '' ? "data/{$id}/backups" : 'backups', 'backups');
}
```

**要点**：
- 显式 `DB_PATH`/`TEMP_DIR`/`LOG_DIR`/`BACKUP_DIR` 优先于派生（运维可手动指定任意路径）
- `DB_PATH` 显式设定时 `dataDir` 用其父目录（兼容绝对路径部署）
- `DB_PATH` 未设 + `APP_ID` 非空 → `data/{APP_ID}`（新实例隔离）
- `DB_PATH` 未设 + `APP_ID` 空 → `data`（老实例原路径）
- `backupDir` 新实例进 `data/{APP_ID}/backups`（不再顶层 `backups/`），老实例仍顶层 `backups/`

### 3. DB_PATH 派生（public/index.php + bin/*.php）

```php
$explicitDb = trim((string) (Env::get('DB_PATH') ?? ''));
$dbPath = $explicitDb !== '' ? $explicitDb
    : (trim((string) (Env::get('APP_ID') ?? '')) !== ''
        ? 'data/' . trim((string) Env::get('APP_ID')) . '/app.sqlite'
        : 'data/app.sqlite');
```

统一封装到 `Support.php` 的 `Env::dbPath()`（或 `Db::defaultPath()`），`public/index.php` + 5 个 bin 脚本 + `Migrator::open` 共用，避免各自硬编码。

### 4. 备份文件名隔离

`Update::apply` 备份名加 `APP_ID` 前缀：

```php
$id = self::appId();
$prefix = $id !== '' ? "code-{$id}-" : 'code-';
$backup = self::backupDir() . '/' . $prefix . $from . '-' . $stamp . '.zip';
```

### 5. 媒体目录

`MEDIA_MODE=local` 时媒体存 `dataDir()/media`（已随 `dataDir` 派生，无需额外改）。验证 `Admin.php` 媒体读写走 `Update::dataDir()` 或 `dataDir()` 即可。

## 兼容矩阵

| 场景 | APP_ID | DB_PATH | 结果 |
|---|---|---|---|
| 老实例 | 空 | 空 | `data/app.sqlite` + 顶层 `backups/`（原行为） |
| 新实例 A | vintedl | 空 | `data/vintedl/app.sqlite` + `data/vintedl/backups` |
| 新实例 B | shop | 空 | `data/shop/app.sqlite` + `data/shop/backups` |
| 显式 DB | 任意 | /custom/db.sqlite | `/custom/db.sqlite`，dataDir=`/custom` |
| 显式备份 | 任意 | 任意 | `BACKUP_DIR=/x` 优先 |

## 风险

| 风险 | 缓解 |
|---|---|
| 老实例误设 APP_ID | APP_ID 空时 100% 回退原路径；部署文档强调老实例勿设 |
| 显式 DB_PATH 绝对路径 + APP_ID | 显式 DB_PATH 优先（dataDir 用父目录），APP_ID 仅兜底 |
| backupDir 从顶层改 data/{APP_ID}/backups | 仅新实例（APP_ID 非空）生效；老实例不变 |
| bin/*.php 漏改 DB_PATH 派生 | 统一 `Env::dbPath()` 入口，测试覆盖 |
| `.env` 加载时机 | `Env::load` 在 `Db::init` 前，APP_ID/DB_PATH 均可用 |

## 测试策略

`tests/app_isolation_test.php`（无需真实 DB，仅验证路径派生字符串）：

| 用例 | 输入 | 断言 |
|---|---|---|
| 兼容 | APP_ID 空 + DB_PATH 空 | dataDir=`data`、backupDir=`backups`、dbPath=`data/app.sqlite` |
| 隔离 A | APP_ID=vintedl | dataDir=`data/vintedl`、backupDir=`data/vintedl/backups`、dbPath=`data/vintedl/app.sqlite` |
| 隔离 B | APP_ID=shop | 与 A 完全隔离 |
| 显式备份 | BACKUP_DIR=/x | backupDir=`/x`（优先派生） |
| 显式 DB | DB_PATH=/c/db.sqlite | dataDir=`/c` |
| 备份名 | APP_ID=vintedl | 备份名含 `code-vintedl-` 前缀 |
| bin 派生 | bin/*.php 调 `Env::dbPath()` | 与 index.php 一致 |

## 非目标

- 方案 A（tenant_id + 路由前缀）：另开 `tenant-prefix`
- 方案 B（容器部署脚本/文档）：C 完成后出 `docs/multi-deploy.md`
- 改 DB schema：无
- 目录权限/ACL：靠部署 chmod
