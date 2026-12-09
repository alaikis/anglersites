# Design: app-isolation

## 现状

| 方法 | 位置 | 现状 | 问题 |
|---|---|---|---|
| `Update::dataDir()` | `Update.php:97` | `dirname(DB_PATH)` 或 `data` | 多实例 DB_PATH 同目录 → 共享 data/ |
| `Update::tempDir()` | `Update.php:104` | `Env::get('TEMP_DIR', 'data/tmp')` | 固定 data/tmp，多实例撞 |
| `Update::logDir()` | `Update.php:109` | `Env::get('LOG_DIR', 'data/logs')` | 固定 data/logs，多实例撞 |
| `Update::backupDir()` | `Update.php:114` | `Env::get('BACKUP_DIR', 'backups')` | 顶层 backups/，多实例覆盖 |
| 备份文件名 | `Update.php:377` | `code-{from}-{stamp}.zip` | 无实例标识，同目录撞名 |
| `public/index.php:60` | 启动 | `DB_PATH ?: 'data/app.sqlite'` | 无 APP_ID 派生 |

## 方案

### 1. APP_ID 派生规则

新增 `Update::appId()` 读 `Env::get('APP_ID')`（空串表示未设）：

```php
public static function appId(): string
{
    return trim((string) (Env::get('APP_ID') ?? ''));
}
```

目录派生（**显式 Env 优先，派生兜底**）：

```php
public static function dataDir(): string
{
    // 显式 DB_PATH 且其父目录非 '.' → 用父目录（兼容老实例绝对路径）
    $db = (string) (Env::get('DB_PATH') ?? '');
    if ($db !== '' && dirname($db) !== '.') {
        return self::abs($db === '.' ? 'data' : dirname($db), 'data');
    }
    $id = self::appId();
    return self::abs($id !== '' ? "data/{$id}" : 'data', 'data');
}

public static function tempDir(): string
{
    $explicit = (string) (Env::get('TEMP_DIR') ?? '');
    if ($explicit !== '') return self::abs($explicit, 'data/tmp');
    $id = self::appId();
    return self::abs($id !== '' ? "data/{$id}/tmp" : 'data/tmp', 'data/tmp');
}
// logDir / backupDir 同构
public static function backupDir(): string
{
    $explicit = (string) (Env::get('BACKUP_DIR') ?? '');
    if ($explicit !== '') return self::abs($explicit, 'backups');
    $id = self::appId();
    // 关键：多实例备份进 data/{APP_ID}/backups（不再顶层 backups/）
    return self::abs($id !== '' ? "data/{$id}/backups" : 'backups', 'backups');
}
```

### 2. DB_PATH 派生（public/index.php + bin/*.php）

```php
$explicitDb = (string) (Env::get('DB_PATH') ?? '');
if ($explicitDb === '') {
    $id = trim((string) (Env::get('APP_ID') ?? ''));
    $dbPath = $id !== '' ? "data/{$id}/app.sqlite" : 'data/app.sqlite';
} else {
    $dbPath = $explicitDb;
}
```

### 3. 备份文件名隔离

```php
$id = self::appId();
$prefix = $id !== '' ? "code-{$id}-" : 'code-';
$backup = self::backupDir() . '/' . $prefix . $from . '-' . $stamp . '.zip';
```

### 4. 媒体目录

`MEDIA_MODE=local` 时媒体存 `dataDir()/media`（已派生自 APP_ID，无需额外改）。

## 数据流

```
实例 A：.env APP_ID=vintedl
  → DB_PATH=data/vintedl/app.sqlite
  → dataDir=data/vintedl
  → backupDir=data/vintedl/backups
  → logDir=data/vintedl/logs
  → 备份 code-vintedl-1.0.0-{stamp}.zip

实例 B：.env APP_ID=shop
  → DB_PATH=data/shop/app.sqlite
  → backupDir=data/shop/backups
  → 备份 code-shop-1.0.0-{stamp}.zip

完全隔离，互不覆盖。
```

## 兼容矩阵

| 场景 | APP_ID | DB_PATH | 行为 |
|---|---|---|---|
| 老实例（未设 APP_ID） | 空 | 空 | `data/app.sqlite` + 顶层 `backups/`（原行为） |
| 新实例 A | vintedl | 空 | `data/vintedl/app.sqlite` + `data/vintedl/backups` |
| 新实例 B | shop | 空 | `data/shop/app.sqlite` + `data/shop/backups` |
| 显式覆盖 | 任意 | /custom/db.sqlite | 用 `/custom/db.sqlite`，dataDir=dirname(/custom) |
| 显式备份 | 任意 | 任意 | `BACKUP_DIR=/x` 优先于派生 |

## 风险

| 风险 | 缓解 |
|---|---|
| 老实例升级后 APP_ID 误设 | APP_ID 空时 100% 回退原路径，不破坏老实例 |
| 显式 DB_PATH 绝对路径 + APP_ID 同时设 | 显式 DB_PATH 优先（dataDir 用其父目录），APP_ID 仅兜底 |
| 备份目录从顶层 backups/ 移到 data/{APP_ID}/backups | 新实例才生效；老实例 APP_ID 空 → 仍顶层 backups/ |
| bin/*.php 漏改 | 统一 `Db::init` 入口派生，测试覆盖 |

## 测试

`tests/app_isolation_test.php`：
1. APP_ID 未设：dataDir=`data`、backupDir=`backups`、DB=`data/app.sqlite`（兼容）
2. APP_ID=vintedl：dataDir=`data/vintedl`、backupDir=`data/vintedl/backups`、DB=`data/vintedl/app.sqlite`
3. APP_ID=shop：完全隔离于 vintedl
4. 显式 BACKUP_DIR 优先于派生
5. 备份文件名含 APP_ID 前缀
6. bin/migrate.php 等 DB_PATH 派生同步
